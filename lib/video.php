<?php
// ============================================================
//  HostSW Video – core library (projects, media, commands, jobs)
//  Used by: api/video.php (editor UI), api/mcp.php (Claude), bin/worker.php
//  All positions are normalized 0–1 relative to the output frame.
// ============================================================

require_once dirname(__DIR__) . '/config/config.php';

define('PROJECTS_DIR', ROOT_DIR . '/projects');
define('JOBS_DIR',     ROOT_DIR . '/jobs');

const VP_EXT = [
    'video' => ['mp4', 'mov', 'm4v', 'webm', 'mkv', 'avi', '3gp'],
    'audio' => ['mp3', 'wav', 'm4a', 'aac', 'ogg', 'flac', 'opus'],
    'image' => ['png', 'jpg', 'jpeg', 'webp', 'gif', 'bmp'],
];
const VP_ASPECTS     = ['16:9', '9:16', '1:1', '4:5'];
const VP_FITS        = ['blur', 'contain', 'cover'];
const VP_MOTIONS     = ['none', 'zoom_in', 'zoom_out', 'pan_left', 'pan_right', 'pan_up', 'pan_down'];
const VP_TRANSITIONS = ['none', 'fade', 'flash', 'zoom', 'slide_left', 'slide_right', 'slide_up', 'slide_down'];
const VP_FILTERS     = ['none', 'vivid', 'warm', 'cool', 'bw', 'cinematic', 'vintage'];
const VP_TEXT_ANIMS  = ['none', 'fade', 'pop', 'slide_up', 'typewriter'];
const VP_SFX         = ['click', 'pop', 'whoosh', 'ding', 'swipe', 'bass', 'success', 'typing'];
const VP_CAPTION_PRESETS = [
    'clean'    => ['size' => 0.04,  'color' => '#ffffff', 'bg' => '#000000b3', 'y' => 0.85, 'mode' => 'line',  'words' => 3, 'anim' => 'fade',  'uppercase' => false, 'stroke' => false],
    'viral'    => ['size' => 0.065, 'color' => '#ffe14d', 'bg' => '',          'y' => 0.68, 'mode' => 'words', 'words' => 2, 'anim' => 'pop',   'uppercase' => true,  'stroke' => true],
    'subtitle' => ['size' => 0.042, 'color' => '#ffffff', 'bg' => '',          'y' => 0.86, 'mode' => 'line',  'words' => 3, 'anim' => 'none',  'uppercase' => false, 'stroke' => true],
    'boxed'    => ['size' => 0.05,  'color' => '#111111', 'bg' => '#ffffffee', 'y' => 0.8,  'mode' => 'line',  'words' => 3, 'anim' => 'pop',   'uppercase' => false, 'stroke' => false],
    'karaoke'  => ['size' => 0.065, 'color' => '#ffffff', 'bg' => '#7c3aedee', 'y' => 0.7,  'mode' => 'words', 'words' => 1, 'anim' => 'pop',   'uppercase' => true,  'stroke' => false],
];
const VP_COLLECTIONS = ['clips' => 'c', 'overlays' => 'o', 'zooms' => 'z', 'highlights' => 'h', 'blurs' => 'b', 'captions' => 'k', 'audio' => 'a'];
const VP_HL_TYPES    = ['box', 'ring', 'spotlight', 'ripple', 'arrow'];

class VPError extends Exception {}

// ── Binaries & process helpers ─────────────────────────────────
function vp_ffmpeg(): string  { return env('FFMPEG', 'ffmpeg'); }
function vp_ffprobe(): string { return env('FFPROBE', 'ffprobe'); }
function vp_php_cli(): string {
    if ($p = env('PHP_CLI')) return $p;
    if (DIRECTORY_SEPARATOR === '\\') return PHP_BINDIR . '\\php.exe';
    $v = PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    return is_executable($v) ? $v : 'php';
}
function vp_font(): string {
    if ($f = env('FONT_FILE')) return $f;
    foreach (['/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', 'C:/Windows/Fonts/arialbd.ttf'] as $f) if (is_file($f)) return $f;
    throw new VPError('No font found: set FONT_FILE in .env');
}

/** Run a command (array form, no shell). Returns [exit_code, stdout, stderr]. */
function vp_run(array $cmd, ?string $cwd = null, ?array $env = null): array {
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env === null ? null : $env + getenv());
    if (!is_resource($p)) throw new VPError('Could not start ' . $cmd[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), $out, $err];
}

/** Start a detached background process that survives the web request. */
function vp_spawn(array $cmd, string $log): void {
    $q = implode(' ', array_map('escapeshellarg', $cmd));
    if (DIRECTORY_SEPARATOR === '\\') {
        pclose(popen('start /B "" ' . $q . ' > ' . escapeshellarg($log) . ' 2>&1', 'r'));
    } else {
        exec('nohup setsid ' . $q . ' > ' . escapeshellarg($log) . ' 2>&1 < /dev/null &');
    }
}

// ── Names & paths ─────────────────────────────────────────────
function vp_name(string $name): string {
    $name = strtolower(trim($name));
    if (!preg_match(NAME_REGEX, $name)) throw new VPError('Invalid project name. Use lowercase letters, numbers, hyphens (max 50).');
    return $name;
}
function vp_dir(string $name, bool $must_exist = true): string {
    $d = PROJECTS_DIR . '/' . vp_name($name);
    if ($must_exist && !is_dir($d)) throw new VPError("Project \"{$name}\" not found.");
    return $d;
}
function vp_kind(string $file): ?string {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    foreach (VP_EXT as $k => $exts) if (in_array($ext, $exts, true)) return $k;
    return null;
}
/** Validate "raw/x.mp4" or "final/y.mp4"; returns the clean relative path. */
function vp_rel(string $rel): string {
    $rel = str_replace('\\', '/', trim($rel));
    if (!preg_match('#^(raw|final)/([A-Za-z0-9][A-Za-z0-9._ ()-]{0,150})$#', $rel, $m) || str_contains($m[2], '..') || !vp_kind($m[2])) {
        throw new VPError("Invalid file path \"{$rel}\". Use raw/<file> or final/<file>.");
    }
    return $rel;
}
function vp_abs(string $project, string $rel, bool $must_exist = true): string {
    $f = vp_dir($project) . '/' . vp_rel($rel);
    if ($must_exist && !is_file($f)) throw new VPError("File \"{$rel}\" not found in project \"{$project}\".");
    return $f;
}
function vp_safe_filename(string $n): string {
    $n = preg_replace('/[^A-Za-z0-9._ ()-]+/', '-', basename(str_replace('\\', '/', $n)));
    $n = ltrim(preg_replace('/-+/', '-', $n), '.- ');
    return substr($n, -120) ?: 'file';
}

// ── Projects ──────────────────────────────────────────────────
function vp_dims(array $p): array {
    $s = (int)($p['resolution'] ?? 1080) >= 1080 ? 1080 : 720;
    return match ($p['aspect'] ?? '16:9') {
        '9:16' => [$s, intdiv($s * 16, 9)],
        '1:1'  => [$s, $s],
        '4:5'  => [$s, intdiv($s * 5, 4)],
        default => [intdiv($s * 16, 9), $s],
    };
}

function vp_default_project(string $name, string $aspect = '16:9'): array {
    return [
        'version' => 1, 'name' => $name, 'aspect' => $aspect, 'resolution' => 1080, 'fps' => 30,
        'background' => '#000000', 'master_volume' => 1, 'filter' => 'none',
        'progress_bar' => ['enabled' => false, 'color' => '#ffffff', 'height' => 0.008, 'position' => 'bottom'],
        'caption_style' => VP_CAPTION_PRESETS['clean'],
        'clips' => [], 'overlays' => [], 'zooms' => [], 'highlights' => [], 'blurs' => [], 'captions' => [], 'audio' => [],
        'updated_at' => date('c'),
    ];
}

function vp_create_project(string $name, string $aspect = '16:9'): array {
    $name = vp_name($name);
    if (!in_array($aspect, VP_ASPECTS, true)) throw new VPError('aspect must be one of ' . implode(', ', VP_ASPECTS));
    $d = vp_dir($name, false);
    if (is_dir($d)) throw new VPError("Project \"{$name}\" already exists.");
    foreach (['raw', 'final', '.cache'] as $sub) mkdir("$d/$sub", 0775, true);
    vp_save($name, vp_default_project($name, $aspect));
    return vp_load($name);
}

function vp_list_projects(): array {
    $out = [];
    if (!is_dir(PROJECTS_DIR)) return $out;
    foreach (scandir(PROJECTS_DIR) as $n) {
        if ($n[0] === '.' || !preg_match(NAME_REGEX, $n) || !is_file(PROJECTS_DIR . "/$n/project.json")) continue;
        $p = vp_load($n);
        [, $total] = vp_timeline($p);
        $out[] = ['name' => $n, 'aspect' => $p['aspect'], 'duration' => round($total, 2), 'clips' => count($p['clips']),
                  'raw_files' => count(vp_dir_files("$n", 'raw')), 'final_files' => count(vp_dir_files($n, 'final')),
                  'updated_at' => $p['updated_at'] ?? null];
    }
    usort($out, fn($a, $b) => strcmp($b['updated_at'] ?? '', $a['updated_at'] ?? ''));
    return $out;
}

function vp_dir_files(string $project, string $sub): array {
    $d = vp_dir($project) . '/' . $sub;
    $out = [];
    foreach (is_dir($d) ? scandir($d) : [] as $f) {
        if ($f[0] === '.' || !is_file("$d/$f") || !vp_kind($f)) continue;
        $out[] = ['path' => "$sub/$f", 'kind' => vp_kind($f), 'size' => filesize("$d/$f"), 'modified' => date('c', filemtime("$d/$f")),
                  'has_proxy' => is_file(vp_dir($project) . "/.cache/proxy/$f.mp4")];
    }
    usort($out, fn($a, $b) => strcmp($b['modified'], $a['modified']));
    return $out;
}

function vp_list_files(string $project): array {
    return ['project' => vp_name($project), 'raw' => vp_dir_files($project, 'raw'), 'final' => vp_dir_files($project, 'final')];
}

function vp_load(string $name): array {
    $f = vp_dir($name) . '/project.json';
    $p = is_file($f) ? json_decode(file_get_contents($f), true) : null;
    if (!is_array($p)) throw new VPError("project.json of \"{$name}\" is missing or invalid.");
    return array_merge(vp_default_project($name), $p);
}

function vp_save(string $name, array $p): void {
    $f = vp_dir($name) . '/project.json';
    $p['name'] = $name;
    $p['updated_at'] = date('c');
    $tmp = $f . '.tmp' . getmypid();
    file_put_contents($tmp, json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    rename($tmp, $f);
}

/** Locked read-modify-write. $fn receives the project and returns [newProject, result]. */
function vp_mutate(string $name, callable $fn): array {
    $lock = fopen(vp_dir($name) . '/.cache/lock', 'c');
    flock($lock, LOCK_EX);
    try {
        [$p, $res] = $fn(vp_load($name));
        vp_save($name, vp_validate($name, $p));
        return [vp_load($name), $res];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// ── Media info ────────────────────────────────────────────────
function vp_media_info(string $abs): array {
    $cache = dirname($abs, 2) . '/.cache/info-' . md5(basename(dirname($abs)) . '/' . basename($abs) . filemtime($abs) . filesize($abs)) . '.json';
    if (is_file($cache)) return json_decode(file_get_contents($cache), true);
    [$code, $out, $err] = vp_run([vp_ffprobe(), '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $abs]);
    $j = json_decode($out, true);
    if ($code !== 0 || !$j) throw new VPError('ffprobe failed: ' . trim($err));
    $kind = vp_kind($abs);
    $info = ['file' => basename($abs), 'kind' => $kind, 'duration' => null, 'width' => null, 'height' => null, 'fps' => null,
             'has_audio' => false, 'has_video' => false, 'video_codec' => null, 'size' => filesize($abs)];
    foreach ($j['streams'] ?? [] as $s) {
        if ($s['codec_type'] === 'audio') $info['has_audio'] = true;
        if ($s['codec_type'] === 'video' && !$info['has_video'] && ($s['disposition']['attached_pic'] ?? 0) == 0) {
            $info['has_video'] = true;
            $info['video_codec'] = $s['codec_name'] ?? null;
            [$w, $h] = [(int)($s['width'] ?? 0), (int)($s['height'] ?? 0)];
            $rot = (int)($s['tags']['rotate'] ?? 0);
            foreach ($s['side_data_list'] ?? [] as $sd) if (isset($sd['rotation'])) $rot = (int)$sd['rotation'];
            if (abs($rot) % 180 === 90) [$w, $h] = [$h, $w];
            [$info['width'], $info['height']] = [$w, $h];
            if (preg_match('#^(\d+)/(\d+)$#', $s['avg_frame_rate'] ?? '', $m) && (int)$m[2] > 0) $info['fps'] = round($m[1] / $m[2], 3);
        }
    }
    $d = (float)($j['format']['duration'] ?? 0);
    $info['duration'] = ($kind === 'image') ? null : round($d, 3);
    if ($kind === 'image') { $info['has_video'] = true; $info['fps'] = null; }
    @file_put_contents($cache, json_encode($info));
    return $info;
}

// ── Timeline helpers ──────────────────────────────────────────
function vp_clip_len(array $c): float {
    return ($c['type'] ?? 'video') === 'image' ? (float)($c['duration'] ?? 3)
        : max(0, (float)$c['out'] - (float)$c['in']) / max(0.25, (float)($c['speed'] ?? 1));
}
/** Returns [[clip, start, end], ...], total duration. */
function vp_timeline(array $p): array {
    $t = 0.0; $out = [];
    foreach ($p['clips'] as $c) { $l = vp_clip_len($c); $out[] = [$c, $t, $t + $l]; $t += $l; }
    return [$out, $t];
}
function vp_new_id(array $p, string $prefix): string {
    $used = [];
    foreach (VP_COLLECTIONS as $col => $_) foreach ($p[$col] ?? [] as $it) $used[$it['id'] ?? ''] = 1;
    do { $id = $prefix . bin2hex(random_bytes(2)); } while (isset($used[$id]));
    return $id;
}
function vp_find(array $p, string $id): array {
    foreach (VP_COLLECTIONS as $col => $_) foreach ($p[$col] as $i => $it) if (($it['id'] ?? '') === $id) return [$col, $i];
    throw new VPError("No item with id \"{$id}\".");
}

// ── Validation / normalization ────────────────────────────────
function vp_num($v, float $min, float $max, float $def): float {
    return is_numeric($v) ? max($min, min($max, (float)$v)) : $def;
}
function vp_color($v, string $def): string {
    $v = is_string($v) ? trim($v) : '';
    if ($v === '' || $v === 'none' || $v === 'transparent') return $def === '' ? '' : $def;
    return preg_match('/^#([0-9a-f]{6}|[0-9a-f]{8})$/i', $v) ? strtolower($v) : $def;
}
function vp_window(array &$it): void {
    $it['start'] = round(vp_num($it['start'] ?? 0, 0, 86400, 0), 3);
    $it['end']   = round(vp_num($it['end'] ?? $it['start'] + 2, $it['start'] + 0.04, 86400, $it['start'] + 2), 3);
}
function vp_rect(array &$it, float $dw = 0.2, float $dh = 0.1): void {
    $it['x'] = round(vp_num($it['x'] ?? 0.4, 0, 1, 0.4), 4);
    $it['y'] = round(vp_num($it['y'] ?? 0.45, 0, 1, 0.45), 4);
    $it['w'] = round(vp_num($it['w'] ?? $dw, 0.005, 1, $dw), 4);
    $it['h'] = round(vp_num($it['h'] ?? $dh, 0.005, 1, $dh), 4);
}

function vp_validate(string $project, array $p): array {
    $base = vp_default_project($project);
    $p = array_merge($base, array_intersect_key($p, $base));
    if (!in_array($p['aspect'], VP_ASPECTS, true)) $p['aspect'] = '16:9';
    $p['resolution'] = (int)$p['resolution'] >= 1080 ? 1080 : 720;
    $p['fps'] = (int)vp_num($p['fps'], 10, 60, 30);
    $p['background'] = vp_color($p['background'], '#000000');
    $p['master_volume'] = vp_num($p['master_volume'], 0, 4, 1);
    $p['filter'] = in_array($p['filter'], VP_FILTERS, true) ? $p['filter'] : 'none';
    $pb = is_array($p['progress_bar']) ? $p['progress_bar'] : [];
    $p['progress_bar'] = ['enabled' => (bool)($pb['enabled'] ?? false), 'color' => vp_color($pb['color'] ?? null, '#ffffff'),
                          'height' => vp_num($pb['height'] ?? null, 0.002, 0.03, 0.008), 'position' => ($pb['position'] ?? '') === 'top' ? 'top' : 'bottom'];
    $cs = is_array($p['caption_style']) ? $p['caption_style'] : [];
    $p['caption_style'] = [
        'size' => vp_num($cs['size'] ?? null, 0.01, 0.2, 0.04), 'color' => vp_color($cs['color'] ?? null, '#ffffff'),
        'bg' => vp_color($cs['bg'] ?? null, ''), 'y' => vp_num($cs['y'] ?? null, 0.05, 0.98, 0.85),
        'mode' => ($cs['mode'] ?? '') === 'words' ? 'words' : 'line', 'words' => (int)vp_num($cs['words'] ?? 2, 1, 6, 2),
        'anim' => in_array($cs['anim'] ?? '', VP_TEXT_ANIMS, true) && ($cs['anim'] ?? '') !== 'typewriter' ? $cs['anim'] : 'fade',
        'uppercase' => (bool)($cs['uppercase'] ?? false), 'stroke' => (bool)($cs['stroke'] ?? false),
    ];
    $ids = [];
    foreach (VP_COLLECTIONS as $col => $prefix) {
        $items = [];
        foreach (is_array($p[$col]) ? $p[$col] : [] as $it) {
            if (!is_array($it)) continue;
            if (empty($it['id']) || !is_string($it['id']) || isset($ids[$it['id']]) || !preg_match('/^[a-z0-9_-]{1,32}$/i', $it['id'])) {
                $it['id'] = vp_new_id($p, $prefix);
            }
            $ids[$it['id']] = 1;
            $items[] = vp_validate_item($project, $col, $it);
        }
        $p[$col] = $items;
    }
    return $p;
}

function vp_validate_item(string $project, string $col, array $it): array {
    $need_src = function (array $it, array $kinds) use ($project): string {
        $rel = vp_rel((string)($it['src'] ?? ''));
        vp_abs($project, $rel);
        if (!in_array(vp_kind($rel), $kinds, true)) throw new VPError("\"{$rel}\" must be a " . implode('/', $kinds) . ' file.');
        return $rel;
    };
    switch ($col) {
        case 'clips':
            $it['src'] = $need_src($it, ['video', 'image']);
            $it['type'] = vp_kind($it['src']);
            $it['fit'] = in_array($it['fit'] ?? '', VP_FITS, true) ? $it['fit'] : 'contain';
            $it['volume'] = vp_num($it['volume'] ?? 1, 0, 4, 1);
            $it['muted'] = (bool)($it['muted'] ?? false);
            $it['motion'] = in_array($it['motion'] ?? '', VP_MOTIONS, true) ? $it['motion'] : 'none';
            $it['transition'] = in_array($it['transition'] ?? '', VP_TRANSITIONS, true) ? $it['transition'] : 'none';
            $it['transition_duration'] = round(vp_num($it['transition_duration'] ?? 0.4, 0.1, 2, 0.4), 2);
            if ($it['type'] === 'image') {
                $it['duration'] = round(vp_num($it['duration'] ?? 3, 0.1, 3600, 3), 3);
                unset($it['in'], $it['out'], $it['speed']);
            } else {
                $it['speed'] = round(vp_num($it['speed'] ?? 1, 0.25, 4, 1), 3);
                $len = (float)(vp_media_info(vp_abs($project, $it['src']))['duration'] ?? 0);
                $it['in']  = round(vp_num($it['in'] ?? 0, 0, max(0, $len - 0.04), 0), 3);
                $it['out'] = round(vp_num($it['out'] ?? $len, $it['in'] + 0.04, $len ?: 86400, $len), 3);
                unset($it['duration']);
            }
            break;
        case 'overlays':
            vp_window($it);
            $it['type'] = ($it['type'] ?? 'text') === 'image' ? 'image' : 'text';
            $it['x'] = round(vp_num($it['x'] ?? 0.5, 0, 1, 0.5), 4);
            $it['y'] = round(vp_num($it['y'] ?? 0.15, 0, 1, 0.15), 4);
            if ($it['type'] === 'image') {
                $it['src'] = $need_src($it, ['image']);
                $it['w'] = round(vp_num($it['w'] ?? 0.2, 0.01, 1, 0.2), 4);
                unset($it['text'], $it['size'], $it['color'], $it['bg']);
            } else {
                $it['text'] = mb_substr(trim((string)($it['text'] ?? '')), 0, 500) ?: 'Text';
                $it['size'] = vp_num($it['size'] ?? 0.06, 0.01, 0.3, 0.06);
                $it['color'] = vp_color($it['color'] ?? null, '#ffffff');
                $it['bg'] = vp_color($it['bg'] ?? '#00000099', '');
                $it['anim'] = in_array($it['anim'] ?? '', VP_TEXT_ANIMS, true) ? $it['anim'] : 'none';
                $it['stroke'] = (bool)($it['stroke'] ?? false);
                unset($it['src'], $it['w']);
            }
            break;
        case 'zooms':
            vp_window($it);
            $it['x'] = round(vp_num($it['x'] ?? 0.5, 0, 1, 0.5), 4);
            $it['y'] = round(vp_num($it['y'] ?? 0.5, 0, 1, 0.5), 4);
            $it['scale'] = vp_num($it['scale'] ?? 2, 1.05, 6, 2);
            $it['ease'] = vp_num($it['ease'] ?? 0.5, 0, 5, 0.5);
            if (isset($it['x2']) || isset($it['y2'])) {
                $it['x2'] = round(vp_num($it['x2'] ?? $it['x'], 0, 1, $it['x']), 4);
                $it['y2'] = round(vp_num($it['y2'] ?? $it['y'], 0, 1, $it['y']), 4);
            }
            break;
        case 'highlights':
            vp_window($it);
            $it['type'] = in_array($it['type'] ?? '', VP_HL_TYPES, true) ? $it['type'] : 'box';
            vp_rect($it, 0.15, 0.08);
            $it['color'] = vp_color($it['color'] ?? null, '#ffcc00');
            if ($it['type'] === 'spotlight') $it['dim'] = vp_num($it['dim'] ?? 0.6, 0.1, 0.95, 0.6);
            if ($it['type'] === 'arrow') $it['angle'] = vp_num($it['angle'] ?? 135, -360, 360, 135);
            break;
        case 'blurs':
            vp_window($it);
            vp_rect($it, 0.3, 0.08);
            $it['strength'] = vp_num($it['strength'] ?? 20, 2, 80, 20);
            break;
        case 'captions':
            vp_window($it);
            $it['text'] = mb_substr(trim((string)($it['text'] ?? '')), 0, 300) ?: '…';
            break;
        case 'audio':
            $it['src'] = $need_src($it, ['audio', 'video']);
            $it['start'] = round(vp_num($it['start'] ?? 0, 0, 86400, 0), 3);
            $len = (float)(vp_media_info(vp_abs($project, $it['src']))['duration'] ?? 0);
            $it['in'] = round(vp_num($it['in'] ?? 0, 0, max(0, $len - 0.04), 0), 3);
            $it['out'] = round(vp_num($it['out'] ?? $len, $it['in'] + 0.04, $len ?: 86400, $len), 3);
            $it['volume'] = vp_num($it['volume'] ?? 1, 0, 4, 1);
            $it['muted'] = (bool)($it['muted'] ?? false);
            break;
    }
    return $it;
}

// ── Command layer: the ONLY way edits happen (UI + MCP) ───────
const VP_COMMANDS = [
    'build_sequence' => 'FAST WAY TO MAKE A WHOLE VIDEO. items [{src, duration? (image s), in?, out? (video), text? (title on screen), caption?}], replace? (default true: clears timeline+effects), transition? (default fade), transition_duration?, motion? (auto|none|zoom_in|…; auto = Ken Burns on images), fit? (default blur), music? (raw/.. audio), music_volume? (default 0.35), caption_preset? (clean|viral|subtitle|boxed|karaoke), text_anim? (default pop)',
    'set_settings'  => 'aspect (16:9|9:16|1:1|4:5), resolution (720|1080), fps, background, master_volume, filter (none|vivid|warm|cool|bw|cinematic|vintage), progress_bar {enabled,color,height,position top|bottom}, caption_style {size,color,bg,y,mode line|words,words 1-6,anim none|fade|pop|slide_up,uppercase,stroke}',
    'apply_caption_preset' => 'preset (clean|viral|subtitle|boxed|karaoke) — sets caption_style in one go',
    'style_clips'   => 'ids? (default all clips), transition?, transition_duration?, motion?, fit?, speed? — style many clips at once',
    'add_clip'      => 'src (raw/..), index?, in?, out? (video, source seconds), duration? (image), volume?, muted?, fit? (blur|contain|cover, default blur), speed? (0.25–4, video), motion? (none|zoom_in|zoom_out|pan_left|pan_right|pan_up|pan_down), transition? (into this clip: none|fade|flash|zoom|slide_left|slide_right|slide_up|slide_down), transition_duration?',
    'add_sfx'       => 'name (' . 'click|pop|whoosh|ding|swipe|bass|success|typing' . '), start (timeline s), volume? — built-in sound effects',
    'split'         => 'time (timeline seconds) — splits the clip under that time into two',
    'trim'          => 'id, in?, out? (source seconds) or duration? (image clip)',
    'cut'           => 'start, end (timeline seconds) — removes that range; later items shift left',
    'delete_clip'   => 'id — removes the clip from the timeline (ripple: later items shift left)',
    'move_clip'     => 'id, index',
    'add_overlay'   => 'type (text|image), start, end, x, y (text: center; image: top-left), text? (Bengali + emoji OK), size? (fraction of height), color?, bg? (#rrggbbaa or "" for none), stroke? (outline when no bg), anim? (none|fade|pop|slide_up|typewriter), src?, w?',
    'add_zoom'      => 'start, end, x, y (zoom center), scale? (default 2), ease? (seconds, default 0.5), x2?, y2? (pan target)',
    'add_highlight' => 'type (box|ring|spotlight|ripple|arrow), start, end, x, y, w, h (rect, top-left), color?, dim? (spotlight), angle? (arrow: direction the tail points, degrees)',
    'add_blur'      => 'start, end, x, y, w, h, strength?',
    'add_caption'   => 'start, end, text',
    'add_audio'     => 'src, start? (timeline s), in?, out? (source s), volume?',
    'text_to_speech' => 'text (Bengali/English), start? (timeline s, default 0), voice? (default bn-BD-NabanitaNeural; also bn-BD-PradeepNeural, en-US-AriaNeural, en-US-GuyNeural…), rate? (-50…100 %), volume?, filename? — AI voice-over: speaks the text and adds it as an audio track. Returns duration_seconds and ends_at so you can chain the next line',
    'set_volume'    => 'id (clip or audio item), volume (0–4)',
    'mute'          => 'id? (omit = all clips), muted? (default true)',
    'update'        => 'id, ...fields to change on any item',
    'remove'        => 'id — remove any overlay/zoom/highlight/blur/caption/audio item (or clip)',
];

function vp_shift_after(array &$p, float $t0, float $t1): void {
    $d = $t1 - $t0;
    foreach (['overlays', 'zooms', 'highlights', 'blurs', 'captions'] as $col) {
        $keep = [];
        foreach ($p[$col] as $it) {
            if ($it['start'] >= $t0 && $it['end'] <= $t1) continue;           // fully inside → drop
            if ($it['start'] >= $t1) { $it['start'] -= $d; $it['end'] -= $d; }
            elseif ($it['end'] > $t0) { $it['end'] = max($it['start'] + 0.04, $it['end'] - min($d, $it['end'] - $t0)); }
            $keep[] = $it;
        }
        $p[$col] = $keep;
    }
    foreach ($p['audio'] as &$a) if ($a['start'] >= $t1) $a['start'] -= $d;
}

function vp_split_at(array &$p, float $t): ?int {
    [$tl] = vp_timeline($p);
    foreach ($tl as $i => [$c, $s, $e]) {
        if ($t <= $s + 0.02 || $t >= $e - 0.02) { if (abs($t - $s) <= 0.02) return $i; continue; }
        $a = $c; $b = $c; $b['id'] = vp_new_id($p, 'c');
        if ($c['type'] === 'image') { $a['duration'] = $t - $s; $b['duration'] = $e - $t; }
        else { $a['out'] = $c['in'] + ($t - $s) * ($c['speed'] ?? 1); $b['in'] = $a['out']; }
        $b['transition'] = 'none';   // the right half continues seamlessly
        array_splice($p['clips'], $i, 1, [$a, $b]);
        return $i + 1;
    }
    return null;
}

/** Apply one command. Returns [project, result]. */
function vp_apply(array $p, string $cmd, array $a): array {
    $item = function (string $col) use (&$p, $a) {
        $it = $a; unset($it['id']);
        $it['id'] = vp_new_id($p, VP_COLLECTIONS[$col]);
        $p[$col][] = $it;
        return ['id' => $it['id']];
    };
    switch ($cmd) {
        case 'set_settings':
            foreach (['aspect', 'resolution', 'fps', 'background', 'master_volume', 'filter', 'caption_style', 'progress_bar'] as $k) {
                if (!array_key_exists($k, $a)) continue;
                $p[$k] = in_array($k, ['caption_style', 'progress_bar'], true) ? array_merge($p[$k], (array)$a[$k]) : $a[$k];
            }
            if (isset($a['aspect']) && !in_array($a['aspect'], VP_ASPECTS, true)) throw new VPError('aspect must be one of ' . implode(', ', VP_ASPECTS));
            if (isset($a['filter']) && !in_array($a['filter'], VP_FILTERS, true)) throw new VPError('filter must be one of ' . implode(', ', VP_FILTERS));
            return [$p, ['ok' => true]];
        case 'apply_caption_preset':
            $pr = VP_CAPTION_PRESETS[$a['preset'] ?? ''] ?? throw new VPError('preset must be one of ' . implode(', ', array_keys(VP_CAPTION_PRESETS)));
            $p['caption_style'] = $pr;
            return [$p, ['ok' => true]];
        case 'style_clips':
            $ids = isset($a['ids']) ? (array)$a['ids'] : null;
            $n = 0;
            foreach ($p['clips'] as $i => &$c) {
                if ($ids !== null && !in_array($c['id'], $ids, true)) continue;
                foreach (['transition', 'transition_duration', 'motion', 'fit', 'speed'] as $k) {
                    if (!array_key_exists($k, $a)) continue;
                    if ($k === 'transition' && $i === 0 && $ids === null) continue;   // first clip: no transition from nothing
                    if ($k === 'motion' && $a[$k] === 'auto') { $c[$k] = ($c['type'] ?? '') === 'image' ? VP_AUTO_MOTION[$i % 4] : 'none'; continue; }
                    $c[$k] = $a[$k];
                }
                $n++;
            }
            unset($c);
            return [$p, ['styled' => $n]];
        case 'add_sfx':
            $name = (string)($a['name'] ?? '');
            if (!in_array($name, VP_SFX, true)) throw new VPError('name must be one of ' . implode(', ', VP_SFX));
            $src = vp_sfx_file($p['name'], $name);
            $id = vp_new_id($p, 'a');
            $p['audio'][] = ['id' => $id, 'src' => $src, 'start' => $a['start'] ?? 0, 'volume' => $a['volume'] ?? 0.9];
            return [$p, ['id' => $id, 'src' => $src]];
        case 'build_sequence':
            return vp_build_sequence($p, $a);
        case 'add_clip':
            $c = array_intersect_key($a, array_flip(['src', 'in', 'out', 'duration', 'volume', 'muted', 'fit', 'speed', 'motion', 'transition', 'transition_duration']));
            $c['fit'] ??= 'blur';
            $c['id'] = vp_new_id($p, 'c');
            $idx = isset($a['index']) ? max(0, min(count($p['clips']), (int)$a['index'])) : count($p['clips']);
            array_splice($p['clips'], $idx, 0, [$c]);
            return [$p, ['id' => $c['id'], 'index' => $idx]];
        case 'split':
            $i = vp_split_at($p, (float)($a['time'] ?? -1));
            if ($i === null) throw new VPError('No clip boundary can be made at that time.');
            return [$p, ['left' => $p['clips'][$i - 1]['id'] ?? null, 'right' => $p['clips'][$i]['id']]];
        case 'cut':
            $s = (float)($a['start'] ?? 0); $e = (float)($a['end'] ?? 0);
            if ($e <= $s) throw new VPError('cut needs end > start.');
            $i1 = vp_split_at($p, $s); $i2 = vp_split_at($p, $e);
            [$tl, $total] = vp_timeline($p);
            $p['clips'] = array_values(array_map(fn($x) => $x[0], array_filter($tl, fn($x) => !($x[1] >= $s - 0.02 && $x[2] <= $e + 0.02))));
            vp_shift_after($p, $s, min($e, $total));
            return [$p, ['removed_seconds' => round(min($e, $total) - $s, 3)]];
        case 'delete_clip':
            [$col, $i] = vp_find($p, (string)($a['id'] ?? ''));
            if ($col !== 'clips') throw new VPError('delete_clip needs a clip id; use remove for other items.');
            [$tl] = vp_timeline($p);
            array_splice($p['clips'], $i, 1);
            vp_shift_after($p, $tl[$i][1], $tl[$i][2]);
            return [$p, ['ok' => true]];
        case 'move_clip':
            [$col, $i] = vp_find($p, (string)($a['id'] ?? ''));
            if ($col !== 'clips') throw new VPError('move_clip needs a clip id.');
            $c = array_splice($p['clips'], $i, 1)[0];
            array_splice($p['clips'], max(0, min(count($p['clips']), (int)($a['index'] ?? 0))), 0, [$c]);
            return [$p, ['ok' => true]];
        case 'trim':
            [$col, $i] = vp_find($p, (string)($a['id'] ?? ''));
            if (!in_array($col, ['clips', 'audio'], true)) throw new VPError('trim works on clips and audio items.');
            foreach (['in', 'out', 'duration'] as $k) if (isset($a[$k])) $p[$col][$i][$k] = $a[$k];
            return [$p, ['ok' => true]];
        case 'add_overlay': case 'add_zoom': case 'add_highlight': case 'add_blur': case 'add_caption': case 'add_audio':
            $res = $item(['add_overlay' => 'overlays', 'add_zoom' => 'zooms', 'add_highlight' => 'highlights',
                          'add_blur' => 'blurs', 'add_caption' => 'captions', 'add_audio' => 'audio'][$cmd]);
            return [$p, $res];   // $item() must run before $p is read
        case 'set_volume':
            [$col, $i] = vp_find($p, (string)($a['id'] ?? ''));
            if (!in_array($col, ['clips', 'audio'], true)) throw new VPError('set_volume works on clips and audio items.');
            $p[$col][$i]['volume'] = $a['volume'] ?? 1;
            return [$p, ['ok' => true]];
        case 'mute':
            $m = (bool)($a['muted'] ?? true);
            if (empty($a['id'])) { foreach ($p['clips'] as &$c) $c['muted'] = $m; unset($c); }
            else { [$col, $i] = vp_find($p, (string)$a['id']); $p[$col][$i]['muted'] = $m; }
            return [$p, ['ok' => true]];
        case 'update':
            [$col, $i] = vp_find($p, (string)($a['id'] ?? ''));
            $fields = $a; unset($fields['id']);
            foreach ($fields as $k => $v) {
                if ($v === null) unset($p[$col][$i][$k]); else $p[$col][$i][$k] = $v;
            }
            return [$p, ['ok' => true]];
        case 'remove':
            [$col, $i] = vp_find($p, (string)($a['id'] ?? ''));
            array_splice($p[$col], $i, 1);
            return [$p, ['ok' => true]];
    }
    throw new VPError("Unknown command \"{$cmd}\". Commands: " . implode(', ', array_keys(VP_COMMANDS)));
}

const VP_AUTO_MOTION = ['zoom_in', 'pan_left', 'zoom_out', 'pan_right'];

/** Copy a built-in sound effect into raw/ (once) and return its project path. */
function vp_sfx_file(string $project, string $name): string {
    $lib = ROOT_DIR . "/lib/sfx/$name.wav";
    if (!is_file($lib)) throw new VPError("Sound effect \"$name\" is not installed (run php bin/make_sfx.php on the server).");
    $rel = "raw/sfx-$name.wav";
    $dest = vp_dir($project) . '/' . $rel;
    if (!is_file($dest)) copy($lib, $dest);
    return $rel;
}

/** Macro: turn a list of media into a finished timeline in one command (used by MCP and "Auto-build" in the UI). */
function vp_build_sequence(array $p, array $a): array {
    $items = $a['items'] ?? null;
    if (!is_array($items) || !$items) throw new VPError('items must be a non-empty array of {src, ...}.');
    if ($a['replace'] ?? true) foreach (['clips', 'overlays', 'zooms', 'highlights', 'blurs', 'captions', 'audio'] as $col) $p[$col] = [];
    $tr = $a['transition'] ?? 'fade';
    $motion = $a['motion'] ?? 'auto';
    $t = 0.0;
    foreach (array_values($p['clips']) as $c) $t += vp_clip_len($c);
    foreach (array_values($items) as $i => $it) {
        if (!is_array($it) || empty($it['src'])) throw new VPError("items[$i] needs src.");
        $src = vp_rel((string)$it['src']);
        $kind = vp_kind($src);
        if (!in_array($kind, ['video', 'image'], true)) throw new VPError("items[$i]: $src is not a video or image.");
        $c = ['id' => vp_new_id($p, 'c'), 'src' => $src, 'fit' => $a['fit'] ?? 'blur',
              'transition' => ($i === 0 && !count($p['clips'])) ? 'none' : $tr, 'transition_duration' => $a['transition_duration'] ?? 0.4,
              'motion' => $motion === 'auto' ? ($kind === 'image' ? VP_AUTO_MOTION[$i % 4] : 'none') : $motion];
        if ($kind === 'image') $c['duration'] = $it['duration'] ?? 3;
        else { if (isset($it['in'])) $c['in'] = $it['in']; if (isset($it['out'])) $c['out'] = $it['out']; if (isset($it['speed'])) $c['speed'] = $it['speed']; }
        $p['clips'][] = $c;
        $p = vp_validate($p['name'], $p);
        $len = vp_clip_len(end($p['clips']));
        if (!empty($it['text'])) {
            $p['overlays'][] = ['id' => vp_new_id($p, 'o'), 'type' => 'text', 'text' => $it['text'], 'start' => $t + 0.15, 'end' => $t + $len - 0.1,
                                'x' => 0.5, 'y' => 0.16, 'size' => 0.065, 'color' => '#ffffff', 'bg' => '', 'stroke' => true, 'anim' => $a['text_anim'] ?? 'pop'];
        }
        if (!empty($it['caption'])) $p['captions'][] = ['id' => vp_new_id($p, 'k'), 'text' => $it['caption'], 'start' => $t + 0.1, 'end' => $t + $len - 0.05];
        $t += $len;
    }
    if (!empty($a['music'])) {
        $p['audio'][] = ['id' => vp_new_id($p, 'a'), 'src' => vp_rel((string)$a['music']), 'start' => 0, 'volume' => $a['music_volume'] ?? 0.35];
    }
    if (!empty($a['caption_preset'])) [$p] = vp_apply($p, 'apply_caption_preset', ['preset' => $a['caption_preset']]);
    return [$p, ['clips' => count($p['clips']), 'duration' => round($t, 3)]];
}

/** Apply a list of {command, args} atomically to a project. */
function vp_edit(string $project, array $commands): array {
    return vp_mutate($project, function (array $p) use ($commands, $project) {
        $results = [];
        foreach ($commands as $n => $c) {
            if (!is_array($c) || !is_string($c['command'] ?? null)) throw new VPError("Command #{$n} must be {\"command\": ..., \"args\": {...}}.");
            try {
                $args = is_array($c['args'] ?? null) ? $c['args'] : [];
                if ($c['command'] === 'text_to_speech') {   // speak, then place the file as an audio track
                    $v = vp_tts_file($project, (string)($args['text'] ?? ''), (string)($args['voice'] ?? 'bn-BD-NabanitaNeural'), (int)($args['rate'] ?? 0), (string)($args['filename'] ?? ''));
                    $start = max(0.0, (float)($args['start'] ?? 0));
                    [$p, $r] = vp_apply($p, 'add_audio', ['src' => $v['path'], 'start' => $start, 'volume' => (float)($args['volume'] ?? 1)]);
                    $r += ['file' => $v['path'], 'duration_seconds' => $v['duration'], 'ends_at' => round($start + $v['duration'], 2), 'voice' => $v['voice']];
                } else {
                    [$p, $r] = vp_apply($p, $c['command'], $args);
                }
                $p = vp_validate($project, $p);   // normalize now so later commands see real in/out values
            } catch (VPError $e) {
                throw new VPError("Command #{$n} ({$c['command']}): " . $e->getMessage());
            }
            $results[] = ['command' => $c['command']] + $r;
        }
        return [$p, $results];
    });
}

function vp_write_project(string $project, array $p): array {
    return vp_mutate($project, fn() => [$p, null])[0];
}

// ── Frames & contact sheet ────────────────────────────────────
/** Extract one JPEG frame (bytes) at $t seconds from a media file. */
function vp_frame(string $abs, float $t, int $width = 768): string {
    $args = [vp_ffmpeg(), '-v', 'error'];
    if (vp_kind($abs) !== 'image') array_push($args, '-ss', sprintf('%.3f', max(0, $t)));
    array_push($args, '-i', $abs, '-frames:v', '1', '-vf', "scale={$width}:-2", '-q:v', '4', '-f', 'image2', '-c:v', 'mjpeg', 'pipe:1');
    [$code, $out, $err] = vp_run($args);
    if ($code !== 0 || $out === '') throw new VPError("Could not read a frame at {$t}s: " . trim($err));
    return $out;
}

function vp_contact_sheet(string $abs, int $n = 16, int $cols = 4, int $tile = 320): array {
    $info = vp_media_info($abs);
    $dur = (float)($info['duration'] ?? 0);
    if ($dur <= 0) throw new VPError('Not a video/audio file with a duration.');
    if (!$info['has_video']) throw new VPError('File has no video stream.');
    $n = max(2, min(36, $n));
    $times = []; $imgs = [];
    for ($i = 0; $i < $n; $i++) $times[] = round(($i + 0.5) * $dur / $n, 2);
    foreach ($times as $t) $imgs[] = imagecreatefromstring(vp_frame($abs, $t, $tile));
    $th = imagesy($imgs[0]); $rows = (int)ceil($n / $cols);
    $sheet = imagecreatetruecolor($cols * $tile, $rows * $th);
    $white = imagecolorallocate($sheet, 255, 255, 255); $black = imagecolorallocatealpha($sheet, 0, 0, 0, 40);
    foreach ($imgs as $i => $im) {
        $x = ($i % $cols) * $tile; $y = intdiv($i, $cols) * $th;
        imagecopy($sheet, $im, $x, $y, 0, 0, min($tile, imagesx($im)), min($th, imagesy($im)));
        $label = sprintf('#%d %s', $i + 1, vp_tc($times[$i]));
        imagefilledrectangle($sheet, $x, $y, $x + 8 * strlen($label) + 8, $y + 18, $black);
        imagestring($sheet, 4, $x + 4, $y + 1, $label, $white);
        imagedestroy($im);
    }
    ob_start(); imagejpeg($sheet, null, 72); $jpg = ob_get_clean();
    return ['times' => $times, 'jpeg' => $jpg, 'cols' => $cols, 'rows' => $rows];
}

function vp_tc(float $t): string { return sprintf('%d:%05.2f', intdiv((int)$t, 60), fmod($t, 60)); }

// ── Transcript (optional; plug WHISPER_API_KEY into .env) ─────
function vp_transcript(string $project, string $rel, bool $refresh = false): array {
    $abs = vp_abs($project, $rel);
    $cache = vp_dir($project) . '/.cache/transcript-' . md5($rel . filemtime($abs)) . '.json';
    if (!$refresh && is_file($cache)) return json_decode(file_get_contents($cache), true);
    $key = env('WHISPER_API_KEY');
    if ($key === '') {
        throw new VPError('Transcripts are not configured. Add WHISPER_API_KEY=... (OpenAI-compatible) to the .env file on the server; optional WHISPER_API_URL and WHISPER_MODEL.');
    }
    $mp3 = vp_dir($project) . '/.cache/tr-' . getmypid() . '.mp3';
    [$code, , $err] = vp_run([vp_ffmpeg(), '-y', '-v', 'error', '-i', $abs, '-vn', '-ac', '1', '-ar', '16000', '-b:a', '48k', $mp3]);
    if ($code !== 0) throw new VPError('Audio extraction failed: ' . trim($err));
    try {
        $ch = curl_init(env('WHISPER_API_URL', 'https://api.openai.com/v1/audio/transcriptions'));
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 600,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key],
            CURLOPT_POSTFIELDS => ['file' => new CURLFile($mp3, 'audio/mpeg', 'audio.mp3'), 'model' => env('WHISPER_MODEL', 'whisper-1'),
                                   'response_format' => 'verbose_json', 'timestamp_granularities[]' => 'segment'],
        ]);
        $res = curl_exec($ch); $status = curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch);
        curl_close($ch);
    } finally { @unlink($mp3); }
    $j = json_decode((string)$res, true);
    if ($status !== 200 || !is_array($j)) throw new VPError("Transcription API error ({$status}): " . ($cerr ?: mb_substr((string)$res, 0, 300)));
    $out = ['file' => $rel, 'language' => $j['language'] ?? null, 'text' => $j['text'] ?? '',
            'segments' => array_map(fn($s) => ['start' => round($s['start'], 2), 'end' => round($s['end'], 2), 'text' => trim($s['text'])], $j['segments'] ?? [])];
    file_put_contents($cache, json_encode($out, JSON_UNESCAPED_UNICODE));
    return $out;
}

// ── Background jobs (render, proxy) ───────────────────────────
function vp_job_file(string $id): string {
    if (!preg_match('/^[a-z0-9]{6,40}$/', $id)) throw new VPError('Invalid job id.');
    return JOBS_DIR . "/$id.json";
}
function vp_job_get(string $id): array {
    $f = vp_job_file($id);
    if (!is_file($f)) throw new VPError("Job \"{$id}\" not found.");
    $j = json_decode(file_get_contents($f), true);
    // A running job that has not reported for 10 minutes died (server restart, crash).
    if ($j['status'] === 'running' && time() - strtotime($j['updated_at'] ?? 'now') > 600) {
        $j['status'] = 'error'; $j['error'] = 'The render stopped unexpectedly (no progress for 10 minutes). Start it again.';
    }
    return $j;
}
function vp_job_cancel(string $id): array {
    $j = vp_job_get($id);
    if (in_array($j['status'], ['done', 'error', 'cancelled'], true)) return $j;
    $j['cancel'] = true;
    if ($j['status'] === 'queued') { $j['status'] = 'cancelled'; $j['stage'] = 'cancelled'; }
    vp_job_put($j);
    return $j;
}

// ── Thumbnails ───────────────────────────────────────────────
function vp_thumb(string $project, string $rel, int $w = 320): string {
    $abs = vp_abs($project, $rel);
    $cache = vp_dir($project) . '/.cache/thumb-' . md5($rel . filemtime($abs) . $w) . '.jpg';
    if (is_file($cache)) return $cache;
    $kind = vp_kind($abs);
    if ($kind === 'audio') throw new VPError('Audio has no thumbnail.');
    $t = $kind === 'video' ? min(1.0, (float)(vp_media_info($abs)['duration'] ?? 0) / 3) : 0;
    file_put_contents($cache, vp_frame($abs, $t, $w));
    return $cache;
}

// ── Import media from a URL (SSRF-guarded) ───────────────────
function vp_public_host(string $url): void {
    $u = parse_url($url);
    if (!in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true) || empty($u['host'])) throw new VPError('Only http(s) URLs are allowed.');
    $ips = gethostbynamel($u['host']) ?: [];
    if (!$ips) throw new VPError('Could not resolve ' . $u['host']);
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) throw new VPError('That address is not allowed.');
    }
}
function vp_import(string $project, string $filename, ?string $url = null, ?string $base64 = null): array {
    $dir = vp_dir($project) . '/raw';
    $name = vp_safe_filename($filename ?: basename(parse_url((string)$url, PHP_URL_PATH) ?: 'file'));
    if (!vp_kind($name)) throw new VPError('Give a filename with a media extension (mp4, mov, png, jpg, mp3, wav, …).');
    $base = pathinfo($name, PATHINFO_FILENAME); $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    for ($n = 2, $final = $name; is_file("$dir/$final"); $n++) $final = "$base-$n.$ext";
    $tmp = vp_dir($project) . '/.cache/import-' . bin2hex(random_bytes(4));
    try {
        if ($base64 !== null) {
            $data = base64_decode($base64, true);
            if ($data === false) throw new VPError('Invalid base64.');
            file_put_contents($tmp, $data);
        } else {
            $fh = fopen($tmp, 'w');
            for ($hop = 0; ; $hop++) {
                vp_public_host((string)$url);
                $ch = curl_init($url);
                curl_setopt_array($ch, [CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 600, CURLOPT_CONNECTTIMEOUT => 15,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'HostSW-Video/1.0',
                    CURLOPT_MAXFILESIZE => MAX_UPLOAD_BYTES * 4, CURLOPT_NOPROGRESS => false,
                    CURLOPT_XFERINFOFUNCTION => fn($c, $dt, $d) => $d > MAX_UPLOAD_BYTES * 4 ? 1 : 0]);
                curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $loc = curl_getinfo($ch, CURLINFO_REDIRECT_URL); $err = curl_error($ch);
                curl_close($ch);
                if ($code >= 300 && $code < 400 && $loc && $hop < 3) { ftruncate($fh, 0); rewind($fh); $url = $loc; continue; }
                if ($code !== 200) throw new VPError("Download failed (HTTP $code) $err");
                break;
            }
            fclose($fh);
        }
        rename($tmp, "$dir/$final");
    } finally { @unlink($tmp); }
    try { $info = vp_media_info("$dir/$final"); }
    catch (VPError $e) { unlink("$dir/$final"); throw new VPError('That file is not readable media: ' . $e->getMessage()); }
    if ($info['kind'] === 'video') vp_job_start('proxy', $project, ['file' => "raw/$final"]);
    return ['path' => "raw/$final", 'info' => $info];
}

// ── Auto captions from speech (needs WHISPER_API_KEY) ────────
function vp_auto_captions(string $project, bool $replace = true, ?string $preset = null): array {
    $p = vp_load($project);
    [$tl] = vp_timeline($p);
    $cmds = [];
    if ($replace) foreach ($p['captions'] as $c) $cmds[] = ['command' => 'remove', 'args' => ['id' => $c['id']]];
    $n = 0;
    foreach ($tl as [$c, $s, $e]) {
        if ($c['type'] !== 'video' || $c['muted']) continue;
        if (!vp_media_info(vp_abs($project, $c['src']))['has_audio']) continue;
        $tr = vp_transcript($project, $c['src']);
        $sp = $c['speed'] ?? 1;
        foreach ($tr['segments'] as $seg) {
            if ($seg['end'] <= $c['in'] || $seg['start'] >= $c['out'] || trim($seg['text']) === '') continue;
            $a = $s + (max($seg['start'], $c['in']) - $c['in']) / $sp;
            $b = $s + (min($seg['end'], $c['out']) - $c['in']) / $sp;
            if ($b - $a < 0.2) continue;
            $cmds[] = ['command' => 'add_caption', 'args' => ['start' => round($a, 2), 'end' => round(min($b, $e), 2), 'text' => $seg['text']]];
            $n++;
        }
    }
    if ($preset) $cmds[] = ['command' => 'apply_caption_preset', 'args' => ['preset' => $preset]];
    if (!$n) throw new VPError('No speech found in the video clips on the timeline.');
    [$p2] = vp_edit($project, $cmds);
    return ['captions_added' => $n, 'project' => $p2];
}

// ── Project copy / delete ────────────────────────────────────
function vp_duplicate_project(string $from, string $to): array {
    $src = vp_dir($from); $to = vp_name($to);
    if (is_dir(vp_dir($to, false))) throw new VPError("Project \"$to\" already exists.");
    $dst = vp_dir($to, false);
    foreach (['raw', 'final', '.cache'] as $sub) mkdir("$dst/$sub", 0775, true);
    foreach (glob("$src/raw/*") as $f) if (is_file($f)) copy($f, "$dst/raw/" . basename($f));
    foreach (glob("$src/.cache/info-*.json") as $f) copy($f, "$dst/.cache/" . basename($f));
    $p = vp_load($from); $p['name'] = $to;
    file_put_contents("$dst/project.json", json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    return vp_load($to);
}
function vp_delete_project(string $name): void {
    $d = vp_dir($name);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    rmdir($d);
}
function vp_job_put(array $job): void {
    $job['updated_at'] = date('c');
    $f = vp_job_file($job['id']);
    file_put_contents("$f.tmp", json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    rename("$f.tmp", $f);
}
function vp_job_start(string $type, string $project, array $params = []): array {
    if (!is_dir(JOBS_DIR)) mkdir(JOBS_DIR, 0775, true);
    $id = date('ymdHis') . bin2hex(random_bytes(3));
    $job = ['id' => $id, 'type' => $type, 'project' => vp_name($project), 'params' => $params, 'status' => 'queued',
            'progress' => 0, 'stage' => 'waiting for worker', 'output' => null, 'error' => null, 'created_at' => date('c')];
    vp_job_put($job);
    vp_spawn([vp_php_cli(), ROOT_DIR . '/bin/worker.php', $id], JOBS_DIR . "/$id.log");
    return $job;
}
function vp_jobs_for(string $project, int $limit = 10): array {
    $out = [];
    foreach (glob(JOBS_DIR . '/*.json') ?: [] as $f) {
        $j = json_decode(file_get_contents($f), true);
        if (($j['project'] ?? '') === $project) $out[] = $j;
    }
    usort($out, fn($a, $b) => strcmp($b['id'], $a['id']));
    return array_slice($out, 0, $limit);
}

// ── AI voice-over (free: edge-tts, Microsoft neural voices) ───
// Needs Python + `pip install edge-tts` on the server. Set PYTHON in .env if `python` isn't on the web server's PATH.
const VP_VOICES = [
    'bn-BD-NabanitaNeural' => 'Bangla (BD) · female',
    'bn-BD-PradeepNeural'  => 'Bangla (BD) · male',
    'bn-IN-TanishaaNeural' => 'Bangla (IN) · female',
    'bn-IN-BashkarNeural'  => 'Bangla (IN) · male',
    'en-US-AriaNeural'     => 'English (US) · female',
    'en-US-GuyNeural'      => 'English (US) · male',
    'en-US-AndrewNeural'   => 'English (US) · male, warm',
    'en-GB-SoniaNeural'    => 'English (UK) · female',
    'en-IN-NeerjaNeural'   => 'English (IN) · female',
    'hi-IN-SwaraNeural'    => 'Hindi · female',
];
function vp_python(): string {
    if ($p = env('PYTHON')) return $p;
    return DIRECTORY_SEPARATOR === '/' ? 'python3' : 'python';
}
/** Speak $text with edge-tts into raw/<name>.mp3; optionally put it on the timeline as an audio track. */
function vp_tts(string $project, string $text, string $voice = 'bn-BD-NabanitaNeural', int $rate = 0, ?float $start = null, float $volume = 1.0, string $filename = ''): array {
    $out = vp_tts_file($project, $text, $voice, $rate, $filename);
    if ($start !== null) {
        [$p] = vp_edit($project, [['command' => 'add_audio', 'args' => ['src' => $out['path'], 'start' => $start, 'volume' => $volume]]]);
        $out['added_at'] = $start; $out['project'] = $p;
    }
    return $out;
}
/** Generate the voice file only (no timeline edit, so it is safe to call while a project is locked). */
function vp_tts_file(string $project, string $text, string $voice = 'bn-BD-NabanitaNeural', int $rate = 0, string $filename = ''): array {
    $text = trim($text);
    if ($text === '') throw new VPError('Text is empty.');
    if (mb_strlen($text) > 5000) throw new VPError('Text too long (max 5000 characters per call). Split it into parts.');
    if (!isset(VP_VOICES[$voice]) && !preg_match('/^[a-z]{2,3}-[A-Z]{2}-[A-Za-z]+Neural$/', $voice)) throw new VPError('Invalid voice.');
    $rate = max(-50, min(100, $rate));
    $dir = vp_dir($project);
    $base = vp_safe_filename($filename ?: 'voice-' . date('His')); $base = preg_replace('/\.[A-Za-z0-9]+$/', '', $base) ?: 'voice';
    for ($n = 2, $final = "$base.mp3"; is_file("$dir/raw/$final"); $n++) $final = "$base-$n.mp3";
    $txt = "$dir/.cache/tts-" . bin2hex(random_bytes(4)) . '.txt'; $tmp = "$dir/.cache/tts-" . bin2hex(random_bytes(4)) . '.mp3';
    if (!is_dir("$dir/.cache")) mkdir("$dir/.cache", 0775, true);
    file_put_contents($txt, $text);   // via file: keeps Bengali intact on every OS (no argv encoding issues)
    try {
        [$code, , $err] = vp_run([vp_python(), '-m', 'edge_tts', '--file', $txt, '--voice', $voice, '--rate=' . ($rate >= 0 ? '+' : '') . $rate . '%', '--write-media', $tmp]);
        if ($code !== 0 || !is_file($tmp) || filesize($tmp) < 500) {
            $hint = str_contains($err, 'No module named') || $code === 9009 || $code === 127 ? ' Install it: pip install edge-tts (and set PYTHON in .env if needed).' : '';
            throw new VPError('Voice generation failed: ' . trim(substr($err, -300)) . $hint);
        }
        rename($tmp, "$dir/raw/$final");
    } finally { @unlink($txt); @unlink($tmp); }
    $info = vp_media_info("$dir/raw/$final");
    return ['path' => "raw/$final", 'duration' => $info['duration'], 'voice' => $voice];
}
