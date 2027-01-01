<?php
// ── Public gallery settings ──────────────────────────────────
// Which sites are public, plus their cover images. Kept outside websites/
// so that redeploying a site never resets these. Sites are hidden by default.

const GALLERY_DIR   = ROOT_DIR . '/data';
const GALLERY_FILE  = GALLERY_DIR . '/gallery.json';
const COVER_DIR     = GALLERY_DIR . '/covers';

function gallery_init(): bool {
    if (!is_dir(COVER_DIR) && !@mkdir(COVER_DIR, 0755, true)) return false;
    if (!is_file(GALLERY_DIR . '/.htaccess')) @file_put_contents(GALLERY_DIR . '/.htaccess', "Require all denied\n");
    return true;
}

function gallery_load(): array {
    if (!is_file(GALLERY_FILE)) return [];
    return json_decode((string)file_get_contents(GALLERY_FILE), true) ?: [];
}

/** Read-modify-write under a lock. */
function gallery_update(callable $fn): bool {
    if (!gallery_init()) return false;
    $lock = fopen(GALLERY_DIR . '/gallery.lock', 'c');
    if (!$lock) return false;
    flock($lock, LOCK_EX);
    $data = $fn(gallery_load());
    $ok = file_put_contents(GALLERY_FILE, json_encode((object)$data, JSON_PRETTY_PRINT)) !== false;
    flock($lock, LOCK_UN);
    fclose($lock);
    return $ok;
}

function gallery_cover_path(string $name): ?string {
    foreach (['webp', 'jpg', 'png'] as $ext) {
        if (is_file(COVER_DIR . "/{$name}.{$ext}")) return COVER_DIR . "/{$name}.{$ext}";
    }
    return null;
}

function gallery_cover_url(string $name): ?string {
    $p = gallery_cover_path($name);
    return $p ? 'cover.php?name=' . rawurlencode($name) . '&v=' . filemtime($p) : null;
}

function gallery_forget(string $name): void {
    if ($p = gallery_cover_path($name)) @unlink($p);
    if (!isset(gallery_load()[$name])) return;
    gallery_update(function ($d) use ($name) { unset($d[$name]); return $d; });
}

function gallery_rename(string $old, string $new): void {
    if ($p = gallery_cover_path($old)) @rename($p, COVER_DIR . "/{$new}." . pathinfo($p, PATHINFO_EXTENSION));
    if (!isset(gallery_load()[$old])) return;
    gallery_update(function ($d) use ($old, $new) { $d[$new] = $d[$old]; unset($d[$old]); return $d; });
}
