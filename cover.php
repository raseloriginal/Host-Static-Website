<?php
// Serves a cover image. Hidden sites' covers are only visible to the admin.
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/lib/gallery.php';

$name = (string)($_GET['name'] ?? '');
$path = preg_match(NAME_REGEX, $name) ? gallery_cover_path($name) : null;
if ($path && empty(gallery_load()[$name]['public'])) {
    session_name(SESSION_NAME);
    session_start();
    if (empty($_SESSION['authenticated'])) $path = null;
}
if (!$path) { http_response_code(404); exit; }

$ext = pathinfo($path, PATHINFO_EXTENSION);
header('Content-Type: image/' . ($ext === 'jpg' ? 'jpeg' : $ext));
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
readfile($path);
