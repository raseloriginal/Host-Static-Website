<?php
// Generates the built-in sound-effect library (lib/sfx/*.wav). Run once on the server:  php bin/make_sfx.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/lib/video.php';
$dir = ROOT_DIR . '/lib/sfx';
if (!is_dir($dir)) mkdir($dir, 0775, true);
$sfx = [
    'click'   => ['-f', 'lavfi', '-i', 'sine=f=1800:d=0.06', '-f', 'lavfi', '-i', 'anoisesrc=d=0.06:a=0.4', '-filter_complex', '[0][1]amix=2,highpass=f=1200,afade=t=out:st=0:d=0.06,volume=2'],
    'pop'     => ['-f', 'lavfi', '-i', "aevalsrc='sin(2*PI*(300+2500*t)*t)*exp(-28*t)':s=48000:d=0.15", '-af', 'volume=1.6'],
    'whoosh'  => ['-f', 'lavfi', '-i', 'anoisesrc=c=pink:d=0.7:a=0.9', '-af', 'bandpass=f=900:width_type=o:w=2,afade=t=in:d=0.35,afade=t=out:st=0.35:d=0.35,volume=2.2'],
    'ding'    => ['-f', 'lavfi', '-i', "aevalsrc='0.6*sin(2*PI*1320*t)*exp(-4*t)+0.3*sin(2*PI*2640*t)*exp(-6*t)':s=48000:d=1.4"],
    'swipe'   => ['-f', 'lavfi', '-i', 'anoisesrc=c=white:d=0.25:a=0.7', '-af', 'highpass=f=2500,afade=t=in:d=0.08,afade=t=out:st=0.1:d=0.15'],
    'bass'    => ['-f', 'lavfi', '-i', "aevalsrc='0.9*sin(2*PI*(70-30*t)*t)*exp(-2.5*t)':s=48000:d=1.2"],
    'success' => ['-f', 'lavfi', '-i', "aevalsrc='0.5*sin(2*PI*880*t)*exp(-6*t)*lt(t,0.18)+0.5*sin(2*PI*1318.5*(t-0.15))*exp(-4*(t-0.15))*gte(t,0.15)':s=48000:d=1.2"],
    'typing'  => ['-f', 'lavfi', '-i', "aevalsrc='random(0)*0.6*exp(-60*mod(t,0.11))':s=48000:d=1.1", '-af', 'highpass=f=1500'],
];
foreach ($sfx as $name => $args) {
    [$code, , $err] = vp_run(array_merge([vp_ffmpeg(), '-y', '-v', 'error'], $args, ['-ac', '2', '-ar', '48000', "$dir/$name.wav"]));
    echo $name, ' ', $code === 0 ? 'ok' : 'FAILED ' . trim($err), "\n";
}
