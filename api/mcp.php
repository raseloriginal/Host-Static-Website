<?php
// ── HostSW MCP endpoint (Streamable HTTP, JSON responses) ─────
// Lets Claude (claude.ai custom connector, Claude Desktop, Claude Code)
// build and host static websites directly on this server.
//
// Connector URL:  https://YOUR-DOMAIN/api/mcp.php?key=YOUR_MCP_KEY
// or header:      Authorization: Bearer YOUR_MCP_KEY

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/deploy_helper.php';
require_once dirname(__DIR__) . '/lib/render.php';
require_once dirname(__DIR__) . '/lib/gallery.php';

const MCP_PROTOCOL  = '2025-06-18';
const MCP_MAX_FILES = 500;

header('Content-Type: application/json');
header('Cache-Control: no-store');

function mcp_send(?array $payload, int $status = 200): void {
    http_response_code($status);
    if ($payload !== null) echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function mcp_error($id, int $code, string $msg, int $status = 200): void {
    mcp_send(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]], $status);
}

// ── Auth ──────────────────────────────────────────────────────
if (MCP_API_KEY === '') {
    mcp_error(null, -32001, 'MCP is disabled: set MCP_API_KEY (config/mcp_key.txt or HOSTSW_MCP_KEY env).', 503);
}
$auth  = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$given = preg_match('/^Bearer\s+(.+)$/i', $auth, $m) ? trim($m[1]) : (string)($_GET['key'] ?? '');
if ($given === '' || !hash_equals(MCP_API_KEY, $given)) {
    // 403, not 401: a 401 makes MCP clients start an OAuth flow we don't offer.
    mcp_error(null, -32001, 'Forbidden: missing or wrong key (add ?key=YOUR_MCP_KEY to the URL).', 403);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    mcp_send(null, 405);
}

$req = json_decode(file_get_contents('php://input'), true);
if (!is_array($req) || ($req['jsonrpc'] ?? '') !== '2.0' || !isset($req['method'])) {
    mcp_error(null, -32700, 'Invalid JSON-RPC request', 400);
}
$id     = $req['id'] ?? null;
$method = $req['method'];
$params = $req['params'] ?? [];

// Notifications (no id) get 202 with no body.
if (!array_key_exists('id', $req)) mcp_send(null, 202);

// ── Tool definitions ──────────────────────────────────────────
$name_prop = ['type' => 'string', 'description' => 'Site slug: lowercase letters, numbers, hyphens (max 50). Served at /websites/<name>/'];
$file_item = [
    'type' => 'object',
    'properties' => [
        'path'     => ['type' => 'string', 'description' => 'Relative path, e.g. index.html, css/style.css, img/logo.png'],
        'content'  => ['type' => 'string'],
        'encoding' => ['type' => 'string', 'enum' => ['utf8', 'base64'], 'default' => 'utf8'],
    ],
    'required' => ['path', 'content'],
];
$tools = [
    [
        'name' => 'deploy_site',
        'description' => 'Create or fully replace a static website and publish it live. Must include index.html. Returns the public URL. Allowed: static files only (html, css, js, images, fonts, media, json, etc.).',
        'inputSchema' => [
            'type' => 'object',
            'properties' => [
                'name'        => $name_prop,
                'files'       => ['type' => 'array', 'items' => $file_item, 'minItems' => 1],
                'title'       => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'overwrite'   => ['type' => 'boolean', 'default' => false, 'description' => 'Replace the site if it already exists.'],
            ],
            'required' => ['name', 'files'],
        ],
    ],
    [
        'name' => 'write_file',
        'description' => 'Create or overwrite a single file inside an existing site (for small edits).',
        'inputSchema' => [
            'type' => 'object',
            'properties' => ['name' => $name_prop] + $file_item['properties'],
            'required' => ['name', 'path', 'content'],
        ],
    ],
    [
        'name' => 'read_file',
        'description' => 'Read a text file from a site.',
        'inputSchema' => [
            'type' => 'object',
            'properties' => ['name' => $name_prop, 'path' => ['type' => 'string']],
            'required' => ['name', 'path'],
        ],
    ],
    [
        'name' => 'list_files',
        'description' => 'List the files of a site.',
        'inputSchema' => ['type' => 'object', 'properties' => ['name' => $name_prop], 'required' => ['name']],
    ],
    [
        'name' => 'list_sites',
        'description' => 'List all hosted websites with their URLs.',
        'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
    ],
    [
        'name' => 'delete_site',
        'description' => 'Permanently delete a hosted website.',
        'inputSchema' => ['type' => 'object', 'properties' => ['name' => $name_prop], 'required' => ['name']],
    ],
];

// ── Video editor tools ────────────────────────────────────────
$proj_prop = ['type' => 'string', 'description' => 'Video project name (lowercase, numbers, hyphens).'];
$file_prop = ['type' => 'string', 'description' => 'File inside the project, e.g. "raw/screen.mp4" or "final/demo.mp4".'];
$cmd_help = implode("\n", array_map(fn($k, $v) => "- {$k}: {$v}", array_keys(VP_COMMANDS), VP_COMMANDS));
$obj = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass()] + ($req ? ['required' => $req] : []);
$tools = array_merge($tools, [
    ['name' => 'list_projects', 'description' => 'List video editor projects (name, aspect, duration, file counts).', 'inputSchema' => $obj([])],
    ['name' => 'create_project', 'description' => 'Create an empty video project with raw/ and final/ folders.',
     'inputSchema' => $obj(['project' => $proj_prop, 'aspect' => ['type' => 'string', 'enum' => VP_ASPECTS, 'default' => '16:9']], ['project'])],
    ['name' => 'list_project_files', 'description' => 'List uploaded footage/images/audio in raw/ and finished videos in final/.', 'inputSchema' => $obj(['project' => $proj_prop], ['project'])],
    ['name' => 'get_media_info', 'description' => 'Duration (s), width, height, fps, has_audio of a project file.', 'inputSchema' => $obj(['project' => $proj_prop, 'file' => $file_prop], ['project', 'file'])],
    ['name' => 'get_frames',
     'description' => 'Return frames as images you can look at (≈768px wide, max 8). With "file": frames of that source file at source times. Without "file": frames of the edited timeline at timeline times, composited with all edits exactly as the render will look — use this to check your edits before rendering.',
     'inputSchema' => $obj(['project' => $proj_prop, 'file' => $file_prop, 'times' => ['type' => 'array', 'items' => ['type' => 'number'], 'maxItems' => 8],
                            'width' => ['type' => 'integer', 'default' => 768], 'effects' => ['type' => 'boolean', 'default' => true, 'description' => 'Timeline mode only: false = without effects.']], ['project', 'times'])],
    ['name' => 'get_contact_sheet', 'description' => 'One grid image of frames spread across a whole video, each labeled #n and its timestamp. Best first look at footage.',
     'inputSchema' => $obj(['project' => $proj_prop, 'file' => $file_prop, 'count' => ['type' => 'integer', 'default' => 16, 'minimum' => 2, 'maximum' => 36]], ['project', 'file'])],
    ['name' => 'get_transcript', 'description' => 'Timestamped speech-to-text of a file (needs WHISPER_API_KEY in the server .env; cached).',
     'inputSchema' => $obj(['project' => $proj_prop, 'file' => $file_prop, 'refresh' => ['type' => 'boolean', 'default' => false]], ['project', 'file'])],
    ['name' => 'read_project', 'description' => 'Read project.json (all edits) plus a timeline summary with each clip\'s start/end on the timeline.', 'inputSchema' => $obj(['project' => $proj_prop], ['project'])],
    ['name' => 'edit_project',
     'description' => "Apply edit commands to project.json, in order, all-or-nothing. These are the same commands the editor UI buttons use.\n"
        . "Times in seconds; timeline time unless noted. ALL positions/sizes are normalized 0–1 of the output frame (x left→right, y top→bottom). "
        . "Blur/highlight/zoom coordinates refer to the un-zoomed frame (they move with the zoom); overlays and captions are fixed on screen. "
        . "Render order: blur → highlights → zoom → overlays → captions.\nCommands:\n" . $cmd_help,
     'inputSchema' => $obj(['project' => $proj_prop, 'commands' => ['type' => 'array', 'minItems' => 1, 'items' => $obj(['command' => ['type' => 'string', 'enum' => array_keys(VP_COMMANDS)], 'args' => ['type' => 'object']], ['command'])]], ['project', 'commands'])],
    ['name' => 'write_project', 'description' => 'Replace the whole project.json (validated; unknown fields dropped). Prefer edit_project for normal edits.',
     'inputSchema' => $obj(['project' => $proj_prop, 'data' => ['type' => 'object']], ['project', 'data'])],
    ['name' => 'render', 'description' => 'Render the project to MP4 in the background on the server (works while the user is offline). Output goes to final/. quality "draft" = fast 720p check, "final" = 1080p. Returns a job_id.',
     'inputSchema' => $obj(['project' => $proj_prop, 'quality' => ['type' => 'string', 'enum' => ['final', 'draft'], 'default' => 'final']], ['project'])],
    ['name' => 'render_status', 'description' => 'Status of a render job: queued | running (progress %, eta_seconds) | done (output file) | error | cancelled.', 'inputSchema' => $obj(['job_id' => ['type' => 'string']], ['job_id'])],
    ['name' => 'cancel_render', 'description' => 'Cancel a queued or running render.', 'inputSchema' => $obj(['job_id' => ['type' => 'string']], ['job_id'])],
    ['name' => 'get_capabilities', 'description' => 'READ THIS FIRST when editing video: every command, effect, transition, motion, look filter, caption preset, sound effect, and a playbook for viral short videos.', 'inputSchema' => $obj([])],
    ['name' => 'build_video',
     'description' => 'Make a whole video in ONE call from a list of media: clips in order, transitions, Ken Burns motion on images, blurred-background fill, on-screen titles, captions, music, caption style. Then use edit_project for zooms/highlights/sfx and render.',
     'inputSchema' => $obj(['project' => $proj_prop, 'items' => ['type' => 'array', 'minItems' => 1, 'items' => $obj(['src' => ['type' => 'string'], 'duration' => ['type' => 'number'], 'in' => ['type' => 'number'], 'out' => ['type' => 'number'], 'text' => ['type' => 'string'], 'caption' => ['type' => 'string']], ['src'])],
         'transition' => ['type' => 'string', 'enum' => VP_TRANSITIONS, 'default' => 'fade'], 'motion' => ['type' => 'string', 'default' => 'auto'], 'fit' => ['type' => 'string', 'enum' => VP_FITS, 'default' => 'blur'],
         'music' => ['type' => 'string', 'description' => 'raw/<audio file>'], 'music_volume' => ['type' => 'number', 'default' => 0.35],
         'caption_preset' => ['type' => 'string', 'enum' => array_keys(VP_CAPTION_PRESETS)], 'text_anim' => ['type' => 'string', 'enum' => VP_TEXT_ANIMS, 'default' => 'pop'],
         'replace' => ['type' => 'boolean', 'default' => true]], ['project', 'items'])],
    ['name' => 'import_media', 'description' => 'Put a file into the project\'s raw/ folder from a public URL (images, stock video, music) or from base64 data (e.g. an image you generated). Max ~25 MB for base64.',
     'inputSchema' => $obj(['project' => $proj_prop, 'url' => ['type' => 'string'], 'data_base64' => ['type' => 'string'], 'filename' => ['type' => 'string', 'description' => 'e.g. logo.png (required with data_base64)']], ['project'])],
    ['name' => 'auto_captions', 'description' => 'Create captions automatically from the speech in the timeline\'s video clips (uses get_transcript; needs WHISPER_API_KEY). Optional caption preset, e.g. "viral" for word-by-word pop captions.',
     'inputSchema' => $obj(['project' => $proj_prop, 'preset' => ['type' => 'string', 'enum' => array_keys(VP_CAPTION_PRESETS)], 'replace' => ['type' => 'boolean', 'default' => true]], ['project'])],
    ['name' => 'text_to_speech', 'description' => 'AI voice-over / commentary (free edge-tts neural voices, Bangla + English + more). Speaks the text into an MP3 in raw/ and, when "start" is given, places it on the timeline as an audio track at that second. Use for narration; time it with read_project, keep each call under ~5000 chars, and put lines at the right moments with several calls. Lower music volume so the voice is clear.',
     'inputSchema' => $obj(['project' => $proj_prop, 'text' => ['type' => 'string'],
         'voice' => ['type' => 'string', 'enum' => array_keys(VP_VOICES), 'default' => 'bn-BD-NabanitaNeural', 'description' => json_encode(VP_VOICES, JSON_UNESCAPED_UNICODE)],
         'rate' => ['type' => 'integer', 'default' => 0, 'minimum' => -50, 'maximum' => 100, 'description' => 'Speaking speed change in percent (-50 slower … +100 faster).'],
         'start' => ['type' => 'number', 'description' => 'Timeline second to start speaking. Omit to only generate the file.'],
         'volume' => ['type' => 'number', 'default' => 1], 'filename' => ['type' => 'string', 'description' => 'e.g. intro-voice (no extension needed)']], ['project', 'text'])],
    ['name' => 'duplicate_project', 'description' => 'Copy a project (files + edits) under a new name — e.g. to make a 16:9 and a 9:16 version.', 'inputSchema' => $obj(['project' => $proj_prop, 'new_name' => ['type' => 'string']], ['project', 'new_name'])],
]);

// ── Helpers ───────────────────────────────────────────────────
class ToolError extends Exception {}

function need_site(array $a, bool $must_exist = true): string {
    $name = strtolower(trim((string)($a['name'] ?? '')));
    if (!valid_name($name)) throw new ToolError('Invalid name. Use lowercase letters, numbers, hyphens (max 50).');
    if ($must_exist && !is_dir(website_path($name))) throw new ToolError("Website \"{$name}\" not found.");
    return $name;
}

/** Validate a file path inside a site; returns the clean relative path. */
function clean_path(string $path): string {
    $p = sanitize_zip_path(preg_replace('#^(\./)+#', '', trim($path)));
    if ($p === null || $p === '' || str_ends_with($p, '/')) throw new ToolError("Invalid path \"{$path}\".");
    foreach (explode('/', $p) as $seg) {
        if ($seg === '' || $seg[0] === '.') throw new ToolError("Invalid path \"{$path}\" (empty or hidden segment).");
    }
    $ext = strtolower(pathinfo($p, PATHINFO_EXTENSION));
    if ($ext === '' || !in_array($ext, ALLOWED_EXTENSIONS, true) || $ext === 'htaccess') {
        throw new ToolError("File type not allowed: \"{$p}\".");
    }
    return $p;
}

function decode_content(array $f): string {
    $c = (string)($f['content'] ?? '');
    if (($f['encoding'] ?? 'utf8') === 'base64') {
        $c = base64_decode($c, true);
        if ($c === false) throw new ToolError("Invalid base64 for \"{$f['path']}\".");
    }
    return $c;
}

function put_file(string $root, string $rel, string $data): void {
    $full = $root . '/' . $rel;
    $dir  = dirname($full);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) throw new ToolError("Could not create folder for \"{$rel}\".");
    if (file_put_contents($full, $data) === false) throw new ToolError("Failed to write \"{$rel}\".");
}

function write_meta(string $dest, string $name, string $title, string $description): array {
    $meta = ['title' => $title ?: $name, 'description' => $description, 'deployed_at' => time(), 'size_bytes' => dir_size($dest)];
    file_put_contents($dest . '/.hostsw_meta.json', json_encode($meta, JSON_PRETTY_PRINT));
    return $meta;
}

function read_meta(string $name): array {
    $f = website_path($name) . '/.hostsw_meta.json';
    return is_file($f) ? (json_decode(file_get_contents($f), true) ?? []) : [];
}

function site_files(string $name): array {
    $root = website_path($name);
    $out  = [];
    $it   = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
        if ($rel[0] === '.') continue;
        $out[] = ['path' => $rel, 'size' => $f->getSize()];
    }
    usort($out, fn($a, $b) => strcmp($a['path'], $b['path']));
    return $out;
}

// ── Tool implementations ──────────────────────────────────────
function tool_deploy_site(array $a): array {
    $name  = need_site($a, false);
    $dest  = website_path($name);
    $exists = is_dir($dest);
    if ($exists && empty($a['overwrite'])) throw new ToolError("Website \"{$name}\" already exists. Pass overwrite=true to replace it.");

    $files = $a['files'] ?? null;
    if (!is_array($files) || !$files) throw new ToolError('files must be a non-empty array.');
    if (count($files) > MCP_MAX_FILES) throw new ToolError('Too many files (max ' . MCP_MAX_FILES . ').');

    $prepared = [];
    $total = 0;
    foreach ($files as $f) {
        if (!is_array($f)) throw new ToolError('Each file must be an object.');
        $rel  = clean_path((string)($f['path'] ?? ''));
        $data = decode_content($f);
        $total += strlen($data);
        $prepared[$rel] = $data;
    }
    if ($total > MAX_UPLOAD_BYTES) throw new ToolError('Total size exceeds ' . format_bytes(MAX_UPLOAD_BYTES) . '.');
    if (!isset($prepared['index.html'])) throw new ToolError('index.html is required at the site root.');

    $old = $exists ? read_meta($name) : [];
    $tmp = TEMP_DIR . '/' . uniqid('mcp_', true);
    try {
        foreach ($prepared as $rel => $data) put_file($tmp, $rel, $data);
        if ($exists && !rrmdir($dest)) throw new ToolError('Failed to remove the old site.');
        if (!rename($tmp, $dest)) throw new ToolError('Failed to publish the site.');
    } finally {
        if (is_dir($tmp)) rrmdir($tmp);
    }
    $meta = write_meta($dest, $name, (string)($a['title'] ?? $old['title'] ?? ''), (string)($a['description'] ?? $old['description'] ?? ''));
    return ['message' => $exists ? 'Website replaced.' : 'Website deployed.', 'name' => $name, 'url' => website_url($name),
            'files' => count($prepared), 'size' => format_bytes($meta['size_bytes'])];
}

function tool_write_file(array $a): array {
    $name = need_site($a);
    $rel  = clean_path((string)($a['path'] ?? ''));
    put_file(website_path($name), $rel, decode_content($a));
    $old = read_meta($name);
    write_meta(website_path($name), $name, $old['title'] ?? '', $old['description'] ?? '');
    return ['message' => "Saved {$rel}.", 'url' => website_url($name) . $rel];
}

function tool_read_file(array $a): array {
    $name = need_site($a);
    $rel  = clean_path((string)($a['path'] ?? ''));
    $full = website_path($name) . '/' . $rel;
    if (!is_file($full)) throw new ToolError("File \"{$rel}\" not found.");
    if (filesize($full) > 2 * 1024 * 1024) throw new ToolError('File too large to read (max 2 MB).');
    $data = file_get_contents($full);
    if (!mb_check_encoding($data, 'UTF-8')) return ['path' => $rel, 'encoding' => 'base64', 'content' => base64_encode($data)];
    return ['path' => $rel, 'content' => $data];
}

function tool_list_files(array $a): array {
    $name = need_site($a);
    return ['name' => $name, 'url' => website_url($name), 'files' => site_files($name)];
}

function tool_list_sites(array $a): array {
    $sites = [];
    foreach (array_diff(scandir(WEBSITES_DIR), ['.', '..']) as $name) {
        if (!is_dir(website_path($name)) || !valid_name($name)) continue;
        $meta = read_meta($name);
        $sites[] = ['name' => $name, 'title' => $meta['title'] ?? $name, 'url' => website_url($name),
                    'deployed_at' => isset($meta['deployed_at']) ? date('Y-m-d H:i', $meta['deployed_at']) : null];
    }
    return ['websites' => $sites];
}

function tool_delete_site(array $a): array {
    $name = need_site($a);
    if (!rrmdir(website_path($name))) throw new ToolError('Failed to delete website.');
    gallery_forget($name);
    return ['message' => "Website \"{$name}\" deleted."];
}

// ── Video tool implementations ────────────────────────────────
function v_proj(array $a): string { return vp_name((string)($a['project'] ?? '')); }
function v_file(array $a): string { return vp_abs(v_proj($a), (string)($a['file'] ?? '')); }
function v_image(string $jpg): array { return ['type' => 'image', 'data' => base64_encode($jpg), 'mimeType' => 'image/jpeg']; }
function v_text($data): array { return ['type' => 'text', 'text' => is_string($data) ? $data : json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]; }
function v_summary(string $project, array $p): array {
    [$tl, $total] = vp_timeline($p);
    return ['duration' => round($total, 3), 'output_size' => implode('x', vp_dims($p)),
            'timeline' => array_map(fn($x) => ['id' => $x[0]['id'], 'src' => $x[0]['src'], 'start' => round($x[1], 3), 'end' => round($x[2], 3)], $tl),
            'editor_url' => BASE_URL . '/video.php#' . $project];
}

function tool_list_projects(array $a): array { return ['projects' => vp_list_projects(), 'editor_url' => BASE_URL . '/video.php']; }
function tool_create_project(array $a): array {
    $p = vp_create_project(v_proj($a), (string)($a['aspect'] ?? '16:9'));
    return ['message' => 'Project created. Upload files to raw/ in the editor.', 'project' => $p['name'], 'editor_url' => BASE_URL . '/video.php#' . $p['name']];
}
function tool_list_project_files(array $a): array { return vp_list_files(v_proj($a)); }
function tool_get_media_info(array $a): array { return vp_media_info(v_file($a)); }
function tool_get_frames(array $a): array {
    $project = v_proj($a);
    $times = array_slice(array_map('floatval', (array)($a['times'] ?? [])), 0, 8);
    if (!$times) throw new VPError('times must be a non-empty array of seconds.');
    $w = min(1280, max(160, (int)($a['width'] ?? 768)));
    $content = [];
    foreach ($times as $t) {
        $jpg = !empty($a['file']) ? vp_frame(v_file($a), $t, $w) : vr_still($project, $t, ($a['effects'] ?? true) !== false, $w);
        $content[] = v_text((!empty($a['file']) ? $a['file'] : 'timeline') . ' @ ' . $t . 's');
        $content[] = v_image($jpg);
    }
    return ['__content' => $content];
}
function tool_get_contact_sheet(array $a): array {
    $s = vp_contact_sheet(v_file($a), (int)($a['count'] ?? 16));
    return ['__content' => [v_text(['file' => $a['file'], 'grid' => "{$s['cols']}x{$s['rows']}", 'frame_times' => $s['times']]), v_image($s['jpeg'])]];
}
function tool_get_transcript(array $a): array { return vp_transcript(v_proj($a), (string)($a['file'] ?? ''), !empty($a['refresh'])); }
function tool_read_project(array $a): array {
    $project = v_proj($a); $p = vp_load($project);
    return ['project' => $p, 'summary' => v_summary($project, $p)];
}
function tool_edit_project(array $a): array {
    $project = v_proj($a);
    [$p, $results] = vp_edit($project, (array)($a['commands'] ?? []));
    return ['results' => $results, 'summary' => v_summary($project, $p)];
}
function tool_write_project(array $a): array {
    $project = v_proj($a);
    if (!is_array($a['data'] ?? null)) throw new VPError('data must be the project object.');
    $p = vp_write_project($project, $a['data']);
    return ['message' => 'Saved.', 'summary' => v_summary($project, $p)];
}
function tool_render(array $a): array {
    $project = v_proj($a);
    if (!vp_load($project)['clips']) throw new VPError('The project has no clips.');
    $job = vp_job_start('render', $project, ['quality' => ($a['quality'] ?? 'final') === 'draft' ? 'draft' : 'final']);
    return ['job_id' => $job['id'], 'status' => $job['status'], 'hint' => 'Poll render_status every ~20s. Output lands in final/.'];
}
function tool_cancel_render(array $a): array { $j = vp_job_cancel((string)($a['job_id'] ?? '')); return ['job_id' => $j['id'], 'status' => $j['status']]; }
function tool_get_capabilities(array $a): array {
    return [
        'coordinates' => 'All x/y/w/h are 0–1 of the output frame (x left→right, y top→bottom). Times in seconds on the timeline unless noted. Blur/highlight/zoom refer to the un-zoomed frame; overlays and captions stay fixed on screen.',
        'commands' => VP_COMMANDS,
        'aspects' => VP_ASPECTS, 'fits' => ['blur' => 'fill empty space with a blurred copy (best for 9:16 from landscape footage)', 'contain' => 'whole frame with bars', 'cover' => 'crop to fill'],
        'motions' => VP_MOTIONS, 'transitions' => VP_TRANSITIONS, 'look_filters' => VP_FILTERS, 'text_anims' => VP_TEXT_ANIMS,
        'highlights' => ['box', 'ring', 'spotlight (dims everything else)', 'ripple (click pulse, repeats)', 'arrow (angle = direction of the tail)'],
        'caption_presets' => VP_CAPTION_PRESETS, 'sfx' => VP_SFX,
        'voiceover' => 'text_to_speech makes AI narration (voices: ' . implode(', ', array_keys(VP_VOICES)) . '). Write the script, call it with start = timeline second; it returns the duration so you can chain the next line after it. Add matching add_caption lines for subtitles and keep music_volume ≤ 0.2 under speech.',
        'text' => 'Text and captions support Bengali, English and emoji in one line.',
        'workflow' => ['1 list_project_files', '2 get_contact_sheet / get_transcript to understand footage', '3 build_video (or edit_project add_clip…)', '4 edit_project: zooms, highlights, blur, sfx, text', '5 get_frames WITHOUT file to check the composited result at key times', '6 render quality=draft to check, then final', '7 render_status until done'],
        'viral_playbook' => [
            'Format: 9:16, 15–45 s, fit=blur for landscape sources.',
            'Hook in the first 1.5 s: big text overlay (anim pop, size 0.07–0.09, stroke) stating the payoff, plus a zoom or flash transition.',
            'Change something every 1.5–3 s: cut, zoom (scale 1.3–1.6, ease 0.3), motion on images, transition (zoom/slide/flash).',
            'Captions: apply_caption_preset viral (2 words at a time, pop, uppercase, yellow).',
            'Sound: music at 0.25–0.4 volume, add_sfx whoosh on transitions, pop on text, click on UI taps, ding/success on the payoff.',
            'Tutorials: ring/box + ripple + click sfx on every tap, zoom to where the action is, spotlight for the key button, blur private data, STEP labels.',
            'progress_bar enabled keeps viewers watching; filter vivid or cinematic for a polished look.',
            'End with a clear call to action text (follow / link / try it).',
        ],
    ];
}
function tool_build_video(array $a): array {
    $project = v_proj($a);
    $args = $a; unset($args['project']);
    [$p, $res] = vp_edit($project, [['command' => 'build_sequence', 'args' => $args]]);
    return ['result' => $res[0], 'summary' => v_summary($project, $p), 'next' => 'Check with get_frames (no file), add zooms/highlights/sfx with edit_project, then render.'];
}
function tool_import_media(array $a): array {
    $project = v_proj($a);
    if (!empty($a['data_base64'])) {
        if (strlen($a['data_base64']) > 34_000_000) throw new VPError('base64 too large (max ~25 MB); use url instead.');
        if (empty($a['filename'])) throw new VPError('filename is required with data_base64.');
        return vp_import($project, (string)$a['filename'], null, (string)$a['data_base64']);
    }
    if (empty($a['url'])) throw new VPError('Give url or data_base64.');
    return vp_import($project, (string)($a['filename'] ?? ''), (string)$a['url']);
}
function tool_auto_captions(array $a): array {
    $project = v_proj($a);
    $r = vp_auto_captions($project, ($a['replace'] ?? true) !== false, $a['preset'] ?? null);
    return ['captions_added' => $r['captions_added'], 'summary' => v_summary($project, $r['project'])];
}
function tool_text_to_speech(array $a): array {
    $project = v_proj($a);
    $r = vp_tts($project, (string)($a['text'] ?? ''), (string)($a['voice'] ?? 'bn-BD-NabanitaNeural'), (int)($a['rate'] ?? 0),
                isset($a['start']) ? (float)$a['start'] : null, (float)($a['volume'] ?? 1), (string)($a['filename'] ?? ''));
    $out = ['file' => $r['path'], 'duration_seconds' => $r['duration'], 'voice' => $r['voice']];
    if (isset($r['project'])) $out += ['placed_on_timeline_at' => $r['added_at'], 'ends_at' => round($r['added_at'] + $r['duration'], 2), 'summary' => v_summary($project, $r['project'])];
    else $out['next'] = 'Not on the timeline yet: edit_project add_audio {src, start}.';
    return $out;
}
function tool_duplicate_project(array $a): array {
    $p = vp_duplicate_project(v_proj($a), (string)($a['new_name'] ?? ''));
    return ['message' => 'Project copied.', 'project' => $p['name'], 'editor_url' => BASE_URL . '/video.php#' . $p['name']];
}
function tool_render_status(array $a): array {
    $j = vp_job_get((string)($a['job_id'] ?? ''));
    $out = ['job_id' => $j['id'], 'type' => $j['type'], 'project' => $j['project'], 'status' => $j['status'], 'progress' => $j['progress'], 'stage' => $j['stage'], 'eta_seconds' => $j['eta_seconds'] ?? null];
    if ($j['status'] === 'done' && $j['output']) {
        $out['output'] = $j['output'];
        $out['watch_in_editor'] = BASE_URL . '/video.php#' . $j['project'];
    }
    if ($j['error']) $out['error'] = $j['error'];
    return $out;
}

// ── Dispatch ──────────────────────────────────────────────────
switch ($method) {
    case 'initialize':
        mcp_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
            'protocolVersion' => is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : MCP_PROTOCOL,
            'capabilities'    => ['tools' => new stdClass()],
            'serverInfo'      => ['name' => 'hostsw', 'version' => '1.0.0'],
            'instructions'    => 'HostSW hosts static websites. Build the site as files (index.html required) and call deploy_site; share the returned URL. '
                               . 'It is also a video editor: projects/<name>/raw (uploads), final (renders), project.json (edits). '
                               . 'For video work call get_capabilities first. Workflow: list_project_files → get_contact_sheet / get_transcript → build_video or edit_project → get_frames (no file) to verify → render (draft, then final) → render_status until done.',
        ]]);
    case 'ping':
        mcp_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()]);
    case 'tools/list':
        mcp_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $tools]]);
    case 'tools/call':
        $fn = 'tool_' . ($params['name'] ?? '');
        if (!in_array($params['name'] ?? '', array_column($tools, 'name'), true)) {
            mcp_error($id, -32602, 'Unknown tool: ' . ($params['name'] ?? ''));
        }
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        try {
            $result = $fn($args);
            $isError = false;
        } catch (ToolError | VPError $e) {
            $result = ['error' => $e->getMessage()];
            $isError = true;
        }
        mcp_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
            'content' => $result['__content'] ?? [v_text($result)],
            'isError' => $isError,
        ]]);
    default:
        mcp_error($id, -32601, "Method not found: {$method}");
}
