<?php
// ── Stream project media (login required) ────────────────────
// GET ?project=&path=raw/x.mp4[&proxy=1][&download=1]
// On the server nginx sends the file itself (X_ACCEL=1 in .env, internal /projects/ location),
// which supports Range requests for video seeking. Locally PHP streams it.
require_once __DIR__ . '/auth_check.php';
require_once dirname(__DIR__) . '/lib/video.php';

require_auth();
session_write_close();

try {
    $project = vp_name((string)($_GET['project'] ?? ''));
    $rel = vp_rel((string)($_GET['path'] ?? ''));
    $file = vp_abs($project, $rel);
    $sub = $rel;
    if (!empty($_GET['proxy']) && is_file($px = vp_dir($project) . '/.cache/proxy/' . basename($rel) . '.mp4')) {
        $file = $px;
        $sub = '.cache/proxy/' . basename($rel) . '.mp4';
    }
} catch (VPError $e) {
    http_response_code(404);
    exit;
}

$mime = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
    'mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm', 'mkv' => 'video/x-matroska',
    'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'm4a', 'aac' => 'audio/mp4', 'ogg', 'opus' => 'audio/ogg', 'flac' => 'audio/flac',
    'png' => 'image/png', 'jpg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'bmp' => 'image/bmp',
    default => 'application/octet-stream',
};
header('Content-Type: ' . $mime);
header('Cache-Control: private, max-age=300');
if (!empty($_GET['download'])) header('Content-Disposition: attachment; filename="' . basename($rel) . '"');

if (env('X_ACCEL') === '1') {
    header('X-Accel-Redirect: /projects/' . $project . '/' . implode('/', array_map('rawurlencode', explode('/', $sub))));
    exit;
}

// PHP fallback with Range support
$size = filesize($file); $start = 0; $end = $size - 1;
header('Accept-Ranges: bytes');
if (preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'] ?? '', $m)) {
    if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); }
    else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
    if ($start > $end) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}
header('Content-Length: ' . ($end - $start + 1));
set_time_limit(0);
$fh = fopen($file, 'rb');
fseek($fh, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($fh) && !connection_aborted()) {
    $buf = fread($fh, min(1 << 20, $left));
    echo $buf; flush();
    $left -= strlen($buf);
}
fclose($fh);
