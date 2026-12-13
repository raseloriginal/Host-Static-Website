<?php
// ── HostSW MCP endpoint (Streamable HTTP, JSON responses) ─────
// Lets Claude (claude.ai custom connector, Claude Desktop, Claude Code)
// build and host static websites directly on this server.
//
// Connector URL:  https://YOUR-DOMAIN/api/mcp.php?key=YOUR_MCP_KEY
// or header:      Authorization: Bearer YOUR_MCP_KEY

require_once __DIR__ . '/auth_check.php';
require_once __DIR__ . '/deploy_helper.php';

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
    return ['message' => "Website \"{$name}\" deleted."];
}

// ── Dispatch ──────────────────────────────────────────────────
switch ($method) {
    case 'initialize':
        mcp_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
            'protocolVersion' => is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : MCP_PROTOCOL,
            'capabilities'    => ['tools' => new stdClass()],
            'serverInfo'      => ['name' => 'hostsw', 'version' => '1.0.0'],
            'instructions'    => 'HostSW hosts static websites. Build the site as files (index.html required) and call deploy_site; share the returned URL.',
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
        } catch (ToolError $e) {
            $result = ['error' => $e->getMessage()];
            $isError = true;
        }
        mcp_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
            'content' => [['type' => 'text', 'text' => json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
            'isError' => $isError,
        ]]);
    default:
        mcp_error($id, -32601, "Method not found: {$method}");
}
