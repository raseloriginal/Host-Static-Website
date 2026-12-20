<?php
// Background job worker (CLI). Started by vp_job_start(); runs one job, serialized by a lock
// so only one ffmpeg job runs at a time on the server. Keeps running if the user goes offline.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/lib/render.php';

set_time_limit(0);
ignore_user_abort(true);
$id = $argv[1] ?? '';
$job = vp_job_get($id);
if ($job['status'] === 'cancelled') exit;

$lock = fopen(JOBS_DIR . '/worker.lock', 'c');
flock($lock, LOCK_EX);
$job = vp_job_get($id);                       // re-read: may have been cancelled while waiting
if (!empty($job['cancel'])) { $job['status'] = 'cancelled'; vp_job_put($job); exit; }

$t0 = microtime(true); $last = 0.0;
$progress = function (float $f, string $stage) use (&$job, &$last, $id, $t0) {
    if (microtime(true) - $last < 1 && $f < 1) return true;
    $last = microtime(true);
    $disk = json_decode(@file_get_contents(vp_job_file($id)), true) ?: [];
    if (!empty($disk['cancel'])) return false;
    $job['progress'] = round($f * 100, 1);
    $job['stage'] = $stage;
    $el = microtime(true) - $t0;
    $job['eta_seconds'] = $f > 0.03 ? (int)round($el / $f * (1 - $f)) : null;
    vp_job_put($job);
    return true;
};

try {
    $job['status'] = 'running'; $job['started_at'] = date('c'); $job['stage'] = 'starting';
    vp_job_put($job);
    switch ($job['type']) {
        case 'render':
            $job['output'] = vr_render($job['project'], $id, $progress, $job['params']['quality'] ?? 'final');
            break;
        case 'proxy':
            vr_proxy($job['project'], $job['params']['file'], $progress);
            $job['output'] = $job['params']['file'];
            break;
        default:
            throw new VPError('Unknown job type ' . $job['type']);
    }
    $job['status'] = 'done'; $job['progress'] = 100; $job['stage'] = 'finished'; $job['eta_seconds'] = 0;
} catch (Throwable $e) {
    $cancelled = $e->getMessage() === 'Cancelled.';
    $job['status'] = $cancelled ? 'cancelled' : 'error';
    $job['error'] = $cancelled ? null : $e->getMessage();
    $job['stage'] = $cancelled ? 'cancelled' : 'failed';
}
$job['finished_at'] = date('c');
$job['seconds'] = (int)round(microtime(true) - $t0);
vp_job_put($job);
flock($lock, LOCK_UN);
@unlink(JOBS_DIR . "/$id.log");
