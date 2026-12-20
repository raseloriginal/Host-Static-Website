<?php
// ── Video editor API (session login) ─────────────────────────
// Every edit goes through vp_edit() — the same command layer the MCP tools use.
require_once __DIR__ . '/auth_check.php';
require_once dirname(__DIR__) . '/lib/render.php';

require_auth();
$action = $_GET['action'] ?? '';
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
// CSRF guard: browsers cannot send this custom header cross-site without a CORS preflight.
if ($isPost && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'hostsw') json_response(['success' => false, 'error' => 'Bad request'], 400);
session_write_close(); // don't block parallel requests (uploads, polling)

$in = $isPost && str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')
    ? (json_decode(file_get_contents('php://input'), true) ?: []) : array_merge($_GET, $_POST);
$project = (string)($in['project'] ?? '');
$post = function () use ($isPost) { if (!$isPost) throw new VPError('POST required'); };

function catalog(): array {
    return ['commands' => VP_COMMANDS, 'aspects' => VP_ASPECTS, 'fits' => VP_FITS, 'motions' => VP_MOTIONS, 'transitions' => VP_TRANSITIONS,
            'filters' => VP_FILTERS, 'text_anims' => VP_TEXT_ANIMS, 'sfx' => VP_SFX, 'voices' => VP_VOICES, 'caption_presets' => VP_CAPTION_PRESETS, 'highlights' => VP_HL_TYPES];
}

function project_payload(string $project, ?array $p = null): array {
    $p ??= vp_load($project);
    try { $p = vp_validate($project, $p); } catch (VPError $e) { /* show as stored; the next edit reports the problem */ }
    [$tl, $total] = vp_timeline($p);
    $media = [];
    $files = vp_list_files($project);
    foreach ($files['raw'] as $f) {
        try { $media[$f['path']] = vp_media_info(vp_abs($project, $f['path'])); } catch (VPError $e) { $media[$f['path']] = null; }
    }
    return ['success' => true, 'project' => $p, 'duration' => round($total, 3), 'dims' => vp_dims($p),
            'files' => $files, 'media' => $media, 'jobs' => vp_jobs_for($project, 6)];
}

try {
    switch ($action) {
        case 'list_projects':
            $list = vp_list_projects();
            foreach ($list as &$pr) {   // cover = first clip
                $p = vp_load($pr['name']);
                $pr['cover'] = $p['clips'][0]['src'] ?? null;
                $pr['cover_kind'] = $pr['cover'] ? vp_kind($pr['cover']) : null;
            }
            json_response(['success' => true, 'projects' => $list, 'catalog' => catalog()]);

        case 'create_project':
            $post();
            vp_create_project((string)($in['name'] ?? ''), (string)($in['aspect'] ?? '9:16'));
            json_response(project_payload(vp_name($in['name'])));

        case 'duplicate_project':
            $post();
            vp_duplicate_project($project, (string)($in['new_name'] ?? ''));
            json_response(project_payload(vp_name($in['new_name'])));

        case 'delete_project':
            $post();
            if (($in['confirm'] ?? '') !== $project) throw new VPError('Type the project name to confirm.');
            vp_delete_project($project);
            json_response(['success' => true]);

        case 'project':
            json_response(project_payload($project));

        case 'edit':
            $post();
            [$p, $results] = vp_edit($project, (array)($in['commands'] ?? []));
            json_response(['results' => $results] + project_payload($project, $p));

        case 'write_project':
            $post();
            json_response(project_payload($project, vp_write_project($project, (array)($in['data'] ?? []))));

        case 'upload':
            // Resumable chunked upload: fields project, name, size, offset, upload_id + file "chunk".
            // Each chunk is written at its byte offset, so a retried chunk can never duplicate data.
            $post();
            $dir = vp_dir($project) . '/raw';
            $name = vp_safe_filename((string)($in['name'] ?? ''));
            if (!vp_kind($name)) throw new VPError('File type not allowed. Use video (mp4/mov/webm), audio (mp3/wav/m4a) or image (png/jpg/webp).');
            $uid = preg_replace('/[^a-z0-9]/i', '', (string)($in['upload_id'] ?? '')) ?: throw new VPError('upload_id missing');
            $size = (int)($in['size'] ?? 0); $offset = (int)($in['offset'] ?? 0);
            if ($size <= 0 || $size > MAX_UPLOAD_BYTES * 8) throw new VPError('File is empty or too large (max ' . format_bytes(MAX_UPLOAD_BYTES * 8) . ').');
            $chunk = $_FILES['chunk'] ?? null;
            if (!$chunk || $chunk['error'] !== UPLOAD_ERR_OK) throw new VPError('Chunk upload failed (code ' . ($chunk['error'] ?? '?') . ').');
            $part = vp_dir($project) . "/.cache/upload-$uid.part";
            foreach (glob(vp_dir($project) . '/.cache/upload-*.part') ?: [] as $old) if (filemtime($old) < time() - 86400) @unlink($old);
            $fh = fopen($part, 'c');
            flock($fh, LOCK_EX); fseek($fh, $offset);
            $data = file_get_contents($chunk['tmp_name']);
            if ($offset + strlen($data) > $size) throw new VPError('Chunk beyond file size.');
            fwrite($fh, $data); fflush($fh);
            $have = fstat($fh)['size'];
            flock($fh, LOCK_UN); fclose($fh);
            if (empty($in['last'])) json_response(['success' => true, 'received' => $offset + strlen($data)]);
            if ($have !== $size) throw new VPError("Upload incomplete ($have of $size bytes). Please retry.");
            $base = pathinfo($name, PATHINFO_FILENAME); $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            for ($n = 2, $final = "$base.$ext"; is_file("$dir/$final"); $n++) $final = "$base-$n.$ext";
            rename($part, "$dir/$final");
            try { $info = vp_media_info("$dir/$final"); }
            catch (VPError $e) { unlink("$dir/$final"); throw new VPError('This file could not be read as media.'); }
            $job = $info['kind'] === 'video' ? vp_job_start('proxy', $project, ['file' => "raw/$final"]) : null;
            json_response(['success' => true, 'path' => "raw/$final", 'info' => $info, 'job' => $job]);

        case 'import_url':
            $post();
            $r = vp_import($project, (string)($in['filename'] ?? ''), (string)($in['url'] ?? ''));
            json_response(['imported' => $r] + project_payload($project));

        case 'delete_file':
            $post();
            $rel = vp_rel((string)($in['path'] ?? ''));
            $p = vp_load($project);
            foreach (['clips', 'overlays', 'audio'] as $col) foreach ($p[$col] as $it) {
                if (($it['src'] ?? '') === $rel) throw new VPError("\"{$rel}\" is used in the timeline. Remove it there first.");
            }
            unlink(vp_abs($project, $rel));
            @unlink(vp_dir($project) . '/.cache/proxy/' . basename($rel) . '.mp4');
            json_response(project_payload($project));

        case 'auto_captions':
            $post();
            $r = vp_auto_captions($project, (bool)($in['replace'] ?? true), $in['preset'] ?? null);
            json_response(['captions_added' => $r['captions_added']] + project_payload($project, $r['project']));

        case 'tts':
            $post();
            $r = vp_tts($project, (string)($in['text'] ?? ''), (string)($in['voice'] ?? 'bn-BD-NabanitaNeural'), (int)($in['rate'] ?? 0),
                        isset($in['start']) ? (float)$in['start'] : null, (float)($in['volume'] ?? 1), (string)($in['filename'] ?? ''));
            json_response(['tts' => ['path' => $r['path'], 'duration' => $r['duration']]] + project_payload($project, $r['project'] ?? null));

        case 'render':
            $post();
            if (!vp_load($project)['clips']) throw new VPError('Add at least one clip first.');
            $q = ($in['quality'] ?? 'final') === 'draft' ? 'draft' : 'final';
            json_response(['success' => true, 'job' => vp_job_start('render', $project, ['quality' => $q])]);

        case 'cancel_job':
            $post();
            json_response(['success' => true, 'job' => vp_job_cancel((string)($in['id'] ?? ''))]);

        case 'job':
            json_response(['success' => true, 'job' => vp_job_get((string)($in['id'] ?? ''))]);

        case 'thumb':
            $f = vp_thumb($project, (string)($in['path'] ?? ''), min(640, max(80, (int)($in['w'] ?? 320))));
            header('Content-Type: image/jpeg');
            header('Cache-Control: private, max-age=86400');
            readfile($f);
            exit;

        case 'still':
            $jpg = vr_still($project, (float)($in['t'] ?? 0), ($in['effects'] ?? '1') !== '0', min(1280, max(160, (int)($in['w'] ?? 768))));
            header('Content-Type: image/jpeg');
            header('Cache-Control: no-store');
            echo $jpg;
            exit;

        default:
            throw new VPError('Unknown action');
    }
} catch (VPError $e) {
    json_response(['success' => false, 'error' => $e->getMessage()], 400);
}
