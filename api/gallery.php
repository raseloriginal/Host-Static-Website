<?php
require_once __DIR__ . '/auth_check.php';
require_once dirname(__DIR__) . '/lib/gallery.php';
require_auth();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['success' => false, 'error' => 'Method not allowed'], 405);
}
if (!gallery_init()) {
    json_response(['success' => false, 'error' => 'Cannot create the data/ folder. Check folder permissions.'], 500);
}

$action = $_POST['action'] ?? '';
$public = ($_POST['public'] ?? '') === '1';

if ($action === 'all') {
    $names = array_filter(scandir(WEBSITES_DIR), fn($n) => valid_name($n) && is_dir(website_path($n)));
    $ok = gallery_update(function ($d) use ($names, $public) {
        foreach ($names as $n) $d[$n]['public'] = $public;
        return $d;
    });
    json_response(['success' => $ok, 'error' => $ok ? null : 'Could not save.'], $ok ? 200 : 500);
}

$name = strtolower(trim($_POST['name'] ?? ''));
if (!valid_name($name) || !is_dir(website_path($name))) {
    json_response(['success' => false, 'error' => 'Website not found.'], 404);
}

if ($action === 'visibility') {
    $ok = gallery_update(function ($d) use ($name, $public) { $d[$name]['public'] = $public; return $d; });
    json_response(['success' => $ok, 'error' => $ok ? null : 'Could not save.'], $ok ? 200 : 500);
}

if ($action === 'cover') {
    $f = $_FILES['cover'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK) json_response(['success' => false, 'error' => 'Image upload failed (it may be too large for the server).'], 400);
    if ($f['size'] > 5 * 1024 * 1024) json_response(['success' => false, 'error' => 'Image must be under 5 MB.'], 400);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['image/webp' => 'webp', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$mime] ?? null;
    if (!$ext) json_response(['success' => false, 'error' => 'Use a JPG, PNG or WEBP image.'], 400);
    if ($old = gallery_cover_path($name)) @unlink($old);
    if (!move_uploaded_file($f['tmp_name'], COVER_DIR . "/{$name}.{$ext}")) {
        json_response(['success' => false, 'error' => 'Could not save the image.'], 500);
    }
    json_response(['success' => true]);
}

json_response(['success' => false, 'error' => 'Invalid action.'], 400);
