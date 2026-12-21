<?php
// ============================================================
//  HostSW Video – ffmpeg renderer
//  Pipeline: 1) each clip → normalized segment (speed, fit, Ken Burns motion, transition-in, audio)
//            2) concat segments → base.mkv
//            3) effects on the timeline + audio mix → final/<name>.mp4
//  Effect order (the browser preview uses the same order):
//    look filter → blur → highlights → zoom → overlays (text/image) → captions → progress bar
//  Text is drawn with Pango (correct Bengali shaping, emoji, mixed scripts) into PNGs, then animated.
//  Single-frame previews (vr_still) run the SAME graph with the frame's timestamp set to t.
// ============================================================

require_once __DIR__ . '/video.php';

const VR_FILTER_FF = [
    'none' => '', 'vivid' => 'eq=saturation=1.35:contrast=1.08',
    'warm' => 'colorbalance=rs=0.08:gs=0.02:bs=-0.08,eq=saturation=1.1',
    'cool' => 'colorbalance=rs=-0.06:gs=0:bs=0.08,eq=saturation=1.05',
    'bw' => 'hue=s=0,eq=contrast=1.1',
    'cinematic' => 'eq=contrast=1.12:saturation=0.85,colorbalance=rs=-0.04:bs=0.05:rh=0.06:bh=-0.04',
    'vintage' => 'curves=preset=vintage',
];
const VR_TEXT_FONT = 'Noto Sans Bold';   // Pango falls back to Noto Sans Bengali / Noto Color Emoji automatically

/** ffmpeg 7+ replaced -filter_complex_script with -/filter_complex; older builds only know the former. */
function vr_graph_opt(): string {
    static $opt = null;
    if ($opt === null) {
        [, $out] = vp_run([vp_ffmpeg(), '-version']);
        $opt = preg_match('/version\D*(\d+)/', (string)$out, $m) && (int)$m[1] >= 7 ? '-/filter_complex' : '-filter_complex_script';
    }
    return $opt;
}

function vr_col(string $hex): string {
    $h = ltrim($hex, '#');
    $a = strlen($h) === 8 ? round(hexdec(substr($h, 6, 2)) / 255, 3) : 1;
    return '0x' . substr($h, 0, 6) . '@' . $a;
}
function vr_rgba($im, string $hex, float $alphaMul = 1.0): int {
    $h = ltrim($hex, '#');
    $a = strlen($h) === 8 ? hexdec(substr($h, 6, 2)) / 255 : 1;
    return imagecolorallocatealpha($im, hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2)),
                                   (int)round(127 - 127 * $a * $alphaMul));
}
function vr_f(float $v): string { $s = rtrim(rtrim(sprintf('%.4f', $v), '0'), '.'); return ($s === '' || $s === '-0') ? '0' : $s; }
function vr_rmdir(string $d): void {
    if (!is_dir($d)) return;
    foreach (array_diff(scandir($d), ['.', '..']) as $f) is_dir("$d/$f") ? vr_rmdir("$d/$f") : unlink("$d/$f");
    rmdir($d);
}
function vr_smooth(float $p): float { $p = max(0, min(1, $p)); return $p * $p * (3 - 2 * $p); }
/** ffmpeg expression for smoothstep(clip(x,0,1)). */
function vr_sm(string $x): string { $q = "clip($x,0,1)"; return "($q*$q*(3-2*$q))"; }

// ── Clip chain: fit → motion → transition-in (local time t) ───
function vr_clip_chain(array $c, int $W, int $H, string $bg, float $len, string $in, string $out, string $tag): string {
    $bgc = vr_col($bg);
    $fit = $c['fit'] ?? 'contain';
    if ($fit === 'blur') {
        $s = "{$in}split[{$tag}a][{$tag}b];[{$tag}a]scale={$W}:{$H}:force_original_aspect_ratio=increase,crop={$W}:{$H},gblur=sigma=40,eq=brightness=-0.07:saturation=1.15[{$tag}bg];"
           . "[{$tag}b]scale={$W}:{$H}:force_original_aspect_ratio=decrease:force_divisible_by=2[{$tag}fg];[{$tag}bg][{$tag}fg]overlay=(W-w)/2:(H-h)/2,setsar=1";
    } elseif ($fit === 'cover') {
        $s = "{$in}scale={$W}:{$H}:force_original_aspect_ratio=increase,crop={$W}:{$H},setsar=1";
    } else {
        $s = "{$in}scale={$W}:{$H}:force_original_aspect_ratio=decrease:force_divisible_by=2,pad={$W}:{$H}:(ow-iw)/2:(oh-ih)/2:color={$bgc},setsar=1";
    }
    $m = $c['motion'] ?? 'none';
    if ($m !== 'none') {
        $p = 'min(1,t/' . vr_f(max(0.1, $len)) . ')';
        $Z = match ($m) { 'zoom_in' => "1+0.12*$p", 'zoom_out' => "1+0.12*(1-$p)", default => '1.12' };
        $x = match ($m) { 'pan_left' => "(iw-$W)*(1-$p)", 'pan_right' => "(iw-$W)*$p", default => "(iw-$W)/2" };
        $y = match ($m) { 'pan_up' => "(ih-$H)*(1-$p)", 'pan_down' => "(ih-$H)*$p", default => "(ih-$H)/2" };
        $s .= ",scale=w='2*trunc($W*($Z)/2)':h='2*trunc($H*($Z)/2)':eval=frame,crop=$W:$H:x='$x':y='$y'";
    }
    $tr = $c['transition'] ?? 'none';
    if ($tr !== 'none') {
        $D = vr_f(min((float)($c['transition_duration'] ?? 0.4), $len / 2));
        $E = vr_sm("t/$D");
        $s .= match ($tr) {
            'fade'        => ",fade=t=in:st=0:d=$D:color=$bgc",
            'flash'       => ",fade=t=in:st=0:d=$D:color=white",
            'zoom'        => ",scale=w='2*trunc($W*(1+0.3*pow(1-min(1,t/$D),2))/2)':h='2*trunc($H*(1+0.3*pow(1-min(1,t/$D),2))/2)':eval=frame,crop=$W:$H:(iw-$W)/2:(ih-$H)/2",
            'slide_left'  => ",pad=" . (2 * $W) . ":$H:$W:0:color=$bgc,crop=$W:$H:x='$W*$E':y=0",
            'slide_right' => ",pad=" . (2 * $W) . ":$H:0:0:color=$bgc,crop=$W:$H:x='$W*(1-$E)':y=0",
            'slide_up'    => ",pad=$W:" . (2 * $H) . ":0:$H:color=$bgc,crop=$W:$H:x=0:y='$H*$E'",
            'slide_down'  => ",pad=$W:" . (2 * $H) . ":0:0:color=$bgc,crop=$W:$H:x=0:y='$H*(1-$E)'",
            default => '',
        };
    }
    return $s . $out;
}

function vr_atempo(float $s): string {
    $f = [];
    while ($s > 2.0) { $f[] = 'atempo=2'; $s /= 2; }
    while ($s < 0.5) { $f[] = 'atempo=0.5'; $s /= 0.5; }
    if (abs($s - 1) > 1e-3) $f[] = 'atempo=' . vr_f($s);
    return $f ? implode(',', $f) . ',' : '';
}

// ── Zoom (timeline) ───────────────────────────────────────────
function vr_zoom_parts(array $z): array {
    $r = min((float)$z['ease'], ((float)$z['end'] - (float)$z['start']) / 2);
    return [(float)$z['start'], (float)$z['end'], max(0.0001, $r)];
}
function vr_zoom_expr(array $zooms): array {
    $zs = []; $cx = '0.5'; $cy = '0.5';
    foreach (array_reverse($zooms) as $zz) {
        [$s, $e, $r] = vr_zoom_parts($zz);
        [$S, $Ee, $R] = [vr_f($s), vr_f($e), vr_f($r)];
        $zs[] = '(' . vr_f($zz['scale'] - 1) . ")*between(t,$S,$Ee)*" . vr_sm("min((t-$S)/$R,($Ee-t)/$R)");
        $span = vr_f(max(0.001, $e - $s - 2 * $r));
        $q = isset($zz['x2']) ? vr_sm("(t-$S-$R)/$span") : '0';
        $cx = "if(between(t,$S,$Ee)," . vr_f($zz['x']) . '+(' . vr_f(($zz['x2'] ?? $zz['x']) - $zz['x']) . ")*$q,$cx)";
        $cy = "if(between(t,$S,$Ee)," . vr_f($zz['y']) . '+(' . vr_f(($zz['y2'] ?? $zz['y']) - $zz['y']) . ")*$q,$cy)";
    }
    return ['1+' . implode('+', $zs), $cx, $cy];
}

// ── Highlight graphics (GD) ───────────────────────────────────
function vr_hl_geom(array $h, int $W, int $H): array {
    $x = $h['x'] * $W; $y = $h['y'] * $H; $w = $h['w'] * $W; $hh = $h['h'] * $H;
    $th = max(3, (int)round($H * 0.006));
    return ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $hh, 'cx' => $x + $w / 2, 'cy' => $y + $hh / 2, 'th' => $th];
}
function vr_canvas(int $w, int $h) {
    $im = imagecreatetruecolor($w, $h);
    imagesavealpha($im, true); imagealphablending($im, false);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    return $im;
}
function vr_highlight_png(array $h, int $W, int $H, string $file): void {
    $g = vr_hl_geom($h, $W, $H);
    $im = vr_canvas($W, $H);
    $col = vr_rgba($im, $h['color']);
    $th = $g['th'];
    switch ($h['type']) {
        case 'box':
            $pad = $th * 1.5;
            for ($i = 0; $i < $th; $i++) imagerectangle($im, (int)($g['x'] - $pad - $i), (int)($g['y'] - $pad - $i), (int)($g['x'] + $g['w'] + $pad + $i), (int)($g['y'] + $g['h'] + $pad + $i), $col);
            break;
        case 'ring':
            for ($i = 0; $i < $th; $i++) imageellipse($im, (int)$g['cx'], (int)$g['cy'], (int)($g['w'] * 1.3 + 2 * $i), (int)($g['h'] * 1.3 + 2 * $i), $col);
            break;
        case 'spotlight':
            imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, (int)round(127 - 127 * $h['dim'])));
            $clear = imagecolorallocatealpha($im, 0, 0, 0, 127);
            $pad = $th * 2; $rad = (int)min($g['w'], $g['h']) / 4 + $pad;
            [$x1, $y1, $x2, $y2] = [(int)($g['x'] - $pad), (int)($g['y'] - $pad), (int)($g['x'] + $g['w'] + $pad), (int)($g['y'] + $g['h'] + $pad)];
            $rad = (int)min($rad, ($x2 - $x1) / 2, ($y2 - $y1) / 2);
            vr_round_rect($im, $x1, $y1, $x2, $y2, $rad, $clear);
            break;
        case 'arrow':
            [$tip, $tail, $wing1, $wing2] = vr_arrow_points($h, $W, $H);
            imagealphablending($im, true);
            $dark = imagecolorallocatealpha($im, 0, 0, 0, 60);
            foreach ([[$dark, $th * 2 + 4], [$col, $th * 2]] as [$c, $t]) {
                imagesetthickness($im, (int)$t);
                imageline($im, (int)$tail[0], (int)$tail[1], (int)(($wing1[0] + $wing2[0]) / 2), (int)(($wing1[1] + $wing2[1]) / 2), $c);
            }
            imagesetthickness($im, 1);
            imagefilledpolygon($im, [(int)$tip[0], (int)$tip[1], (int)$wing1[0], (int)$wing1[1], (int)$wing2[0], (int)$wing2[1]], $col);
            break;
    }
    imagepng($im, $file);
    imagedestroy($im);
}
function vr_round_rect($im, int $x1, int $y1, int $x2, int $y2, int $r, int $col): void {
    $r = max(0, min($r, intdiv($x2 - $x1, 2), intdiv($y2 - $y1, 2)));
    imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $col);
    imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $col);
    if ($r > 0) foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy]) imagefilledellipse($im, $cx, $cy, 2 * $r, 2 * $r, $col);
}
function vr_arrow_points(array $h, int $W, int $H): array {
    $g = vr_hl_geom($h, $W, $H);
    $a = deg2rad($h['angle'] ?? 135); $dx = cos($a); $dy = sin($a);
    $tx = abs($dx) > 1e-6 ? ($g['w'] / 2) / abs($dx) : INF; $ty = abs($dy) > 1e-6 ? ($g['h'] / 2) / abs($dy) : INF;
    $edge = min($tx, $ty) + $g['th'] * 2;
    $tip = [$g['cx'] + $dx * $edge, $g['cy'] + $dy * $edge];
    $len = $H * 0.14; $head = $H * 0.035;
    $tail = [$tip[0] + $dx * $len, $tip[1] + $dy * $len];
    $bx = $tip[0] + $dx * $head * 1.4; $by = $tip[1] + $dy * $head * 1.4;
    return [$tip, $tail, [$bx - $dy * $head, $by + $dx * $head], [$bx + $dy * $head, $by - $dx * $head]];
}
const VR_RIPPLE_FRAMES = 15;
function vr_ripple_size(array $h, int $W, int $H): int {
    $g = vr_hl_geom($h, $W, $H);
    return (int)(2 * ceil(max($H * 0.05, max($g['w'], $g['h']) * 0.9)) + 8);
}
function vr_ripple_pngs(array $h, int $W, int $H, string $prefix, ?int $only = null): void {
    $S = vr_ripple_size($h, $W, $H); $th = vr_hl_geom($h, $W, $H)['th'];
    for ($f = 0; $f < VR_RIPPLE_FRAMES; $f++) {
        if ($only !== null && $f !== $only) continue;
        $p = $f / (VR_RIPPLE_FRAMES - 1);
        $im = vr_canvas($S, $S);
        $col = vr_rgba($im, $h['color'], 1 - $p);
        $r = ($S - 8) / 2 * (0.25 + 0.75 * $p);
        for ($i = 0; $i < $th; $i++) imageellipse($im, intdiv($S, 2), intdiv($S, 2), (int)(2 * $r + $i * 2), (int)(2 * $r + $i * 2), $col);
        imagepng($im, sprintf('%s_%02d.png', $prefix, $f));
        imagedestroy($im);
    }
}

// ── Text → PNG (Pango) ────────────────────────────────────────
/**
 * Render text to a trimmed PNG with optional rounded box or outline.
 * $reveal = number of visible words (typewriter); $bbox carries the full-text trim box between calls.
 * Returns [file, width, height].
 */
function vr_fit_font(string $text, int $fs, int $maxW): int {
    // Shrink so the longest word fits on one line (never break inside a word). Same rule in video-preview.js.
    $longest = 0;
    foreach (preg_split('/\s+/u', $text) ?: [] as $w) $longest = max($longest, mb_strlen($w));
    return max(8, (int)min($fs, floor($maxW / (0.66 * max(1, $longest)))));
}
function vr_text_png(string $work, string $text, int $fs, string $color, string $bg, bool $stroke, int $maxW, ?int $reveal = null, ?array &$bbox = null): array {
    $fs = vr_fit_font($text, $fs, $maxW);
    $key = md5(json_encode([$text, $fs, $color, $bg, $stroke, $maxW, $reveal]));
    $file = "$work/tx-$key.png";
    $render = function (string $fg) use ($text, $fs, $maxW, $reveal, $work, $key): string {
        if ($reveal === null) $markup = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES);
        else {
            $parts = preg_split('/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
            $markup = ''; $w = 0; $hidden = false;
            foreach ($parts as $pt) {
                if ($pt !== '' && !preg_match('/^\s+$/u', $pt) && ++$w > $reveal && !$hidden) { $markup .= '<span alpha="1">'; $hidden = true; }
                $markup .= htmlspecialchars($pt, ENT_XML1 | ENT_QUOTES);
            }
            if ($hidden) $markup .= '</span>';
        }
        $out = "$work/raw-$key-" . substr($fg, 1) . '.png';
        // Text goes in as a UTF-8 file (not argv) and the locale is forced to UTF-8: with LANG=C/POSIX, pango-view
        // fails on Bengali with "Invalid byte sequence in conversion input".
        $in = substr($out, 0, -4) . '.txt';
        file_put_contents($in, $markup);
        [$code, , $err] = vp_run(['pango-view', '--no-display', '-q', '--dpi=72', '--font=' . VR_TEXT_FONT . " $fs", '--background=transparent',
            "--foreground=$fg", '--align=center', "--width=$maxW", '--wrap=word-char', '--margin=0', '--antialias=gray', '--hinting=none',
            '--markup', '-o', $out, $in], null, ['LANG' => 'C.UTF-8', 'LC_ALL' => 'C.UTF-8']);
        @unlink($in);
        if ($code !== 0 || !is_file($out)) throw new VPError('Text render failed (is pango-view installed?): ' . trim($err));
        return $out;
    };
    $src = imagecreatefrompng($render(substr($color, 0, 7)));
    if ($bbox === null) {   // trim box from alpha
        [$w, $h] = [imagesx($src), imagesy($src)];
        $x1 = $w; $y1 = $h; $x2 = -1; $y2 = -1;
        for ($y = 0; $y < $h; $y += 1) for ($x = 0; $x < $w; $x += 2) {
            if (((imagecolorat($src, $x, $y) >> 24) & 0x7F) < 120) { if ($x < $x1) $x1 = $x; if ($x > $x2) $x2 = $x; if ($y < $y1) $y1 = $y; if ($y > $y2) $y2 = $y; }
        }
        if ($x2 < 0) { $x1 = $y1 = 0; $x2 = 1; $y2 = 1; }
        $bbox = [max(0, $x1 - 2), max(0, $y1 - 2), min($w - 1, $x2 + 2), min($h - 1, $y2 + 2)];
    }
    [$x1, $y1, $x2, $y2] = $bbox;
    $tw = $x2 - $x1 + 1; $th = $y2 - $y1 + 1;
    $pad = $bg !== '' ? (int)round($fs * 0.3) : ($stroke ? max(2, (int)round($fs / 14)) + 1 : 0);
    $out = vr_canvas($tw + 2 * $pad, $th + 2 * $pad);
    if ($bg !== '') vr_round_rect($out, 0, 0, $tw + 2 * $pad - 1, $th + 2 * $pad - 1, (int)round($fs * 0.25), vr_rgba($out, $bg));
    imagealphablending($out, true);
    if ($stroke && $bg === '') {
        $blk = imagecreatefrompng($render('#000000'));
        $r = max(2, (int)round($fs / 14));
        for ($a = 0; $a < 360; $a += 22.5) imagecopy($out, $blk, (int)round($pad + $r * cos(deg2rad($a))), (int)round($pad + $r * sin(deg2rad($a))), $x1, $y1, $tw, $th);
        imagedestroy($blk);
    }
    imagecopy($out, $src, $pad, $pad, $x1, $y1, $tw, $th);
    imagesavealpha($out, true);
    imagepng($out, $file);
    [$ow, $oh] = [imagesx($out), imagesy($out)];
    imagedestroy($out); imagedestroy($src);
    return [$file, $ow, $oh];
}

/** Split caption text into word chunks with durations proportional to their length. */
function vr_word_chunks(string $text, int $per, float $s, float $e): array {
    $words = preg_split('/\s+/u', trim($text)) ?: [];
    $chunks = array_map(fn($c) => implode(' ', $c), array_chunk($words, max(1, $per)));
    $lens = array_map(fn($c) => mb_strlen($c) + 3, $chunks);
    $tot = array_sum($lens) ?: 1; $t = $s; $out = [];
    foreach ($chunks as $i => $c) { $d = ($e - $s) * $lens[$i] / $tot; $out[] = [$c, $t, $t + $d]; $t += $d; }
    return $out;
}

// ── Effects graph ─────────────────────────────────────────────
/**
 * $still = null → time-based (video). $still = t → single frame at t (input frame has pts = t);
 * only items active at t are included, and animated overlays get their local time set explicitly.
 */
function vr_effects(array $p, string $project, int $W, int $H, string $work, string $in, array &$inputs, int $firstIdx, ?float $still, float $total): array {
    $fps = (int)$p['fps'];
    $g = []; $L = $in; $n = 0;
    $next = function () use (&$n) { return '[e' . ($n++) . ']'; };
    $active = fn(float $s, float $e) => $still === null || ($still >= $s && $still <= $e);
    $en = fn(float $s, float $e) => ":enable='between(t," . vr_f($s) . ',' . vr_f($e) . ")'";
    $addInput = function (array $args) use (&$inputs, $firstIdx) { $inputs[] = $args; return $firstIdx + count($inputs) - 1; };

    /** Overlay a PNG during [s,e] with an animation; ($cx,$cy) = center in px unless $topLeft. */
    $png = function (string $file, float $s, float $e, string $anim, string $x, string $y, bool $fadeOut = true) use (&$g, &$L, $next, $addInput, $still, $fps, $H) {
        $dur = max(0.04, $e - $s); $A = vr_f(min(0.3, $dur / 3));
        $k = $still === null ? $addInput(['-loop', '1', '-framerate', (string)$fps, '-t', vr_f($dur), '-i', $file]) : $addInput(['-i', $file]);
        $f = ['format=rgba'];
        if ($still !== null) $f[] = 'setpts=' . vr_f(max(0, $still - $s)) . '/TB';
        if ($anim === 'pop') {
            $f[] = "scale=w='2*trunc(iw*if(lt(t,$A),0.5+0.5*t/$A+0.18*sin(PI*t/$A),1)/2)':h=-2:eval=frame";
            $f[] = 'fade=t=in:st=0:d=' . vr_f(min(0.15, $dur / 3)) . ':alpha=1';
        } elseif ($anim === 'fade' || $anim === 'slide_up') {
            $f[] = "fade=t=in:st=0:d=$A:alpha=1";
        }
        if ($anim !== 'none' && $fadeOut) $f[] = 'fade=t=out:st=' . vr_f(max(0, $dur - 0.2)) . ':d=0.2:alpha=1';
        $f[] = 'setpts=PTS+' . vr_f($s) . '/TB';
        if ($anim === 'slide_up') $y = "($y)+" . (int)round($H * 0.05) . '*(1-' . vr_sm('(t-' . vr_f($s) . ")/$A") . ')';
        $lbl = '[p' . count($g) . ']'; $o = $next();
        $g[] = "[$k:v]" . implode(',', $f) . "$lbl;{$L}{$lbl}overlay=x='$x':y='$y':eof_action=" . ($still === null ? 'pass' : 'repeat') . $o;
        $L = $o;
    };

    // 0) look filter
    if (($ff = VR_FILTER_FF[$p['filter']] ?? '') !== '') { $o = $next(); $g[] = "{$L}{$ff}{$o}"; $L = $o; }

    // 1) blur
    foreach ($p['blurs'] as $i => $b) {
        if (!$active($b['start'], $b['end'])) continue;
        [$x, $y] = [(int)round($b['x'] * $W), (int)round($b['y'] * $H)];
        [$w, $h] = [max(2, (int)round(min($b['w'], 1 - $b['x']) * $W)), max(2, (int)round(min($b['h'], 1 - $b['y']) * $H))];
        $o = $next();
        $g[] = "{$L}split[bm$i][bs$i];[bs$i]crop={$w}:{$h}:{$x}:{$y},gblur=sigma=" . vr_f($b['strength']) . "[bb$i];[bm$i][bb$i]overlay={$x}:{$y}" . $en($b['start'], $b['end']) . $o;
        $L = $o;
    }

    // 2) highlights
    foreach ($p['highlights'] as $i => $h) {
        if (!$active($h['start'], $h['end'])) continue;
        $dur = $h['end'] - $h['start'];
        if ($h['type'] === 'ripple') {
            $S = vr_ripple_size($h, $W, $H); $c = vr_hl_geom($h, $W, $H);
            $pos = (int)round($c['cx'] - $S / 2) . ':' . (int)round($c['cy'] - $S / 2);
            $o = $next();
            if ($still === null) {
                vr_ripple_pngs($h, $W, $H, "$work/rp$i");
                $k = $addInput(['-loop', '1', '-framerate', (string)$fps, '-t', vr_f($dur), '-i', "rp{$i}_%02d.png"]);
                $g[] = "[$k:v]format=rgba,setpts=PTS+" . vr_f($h['start']) . "/TB[hl$i];{$L}[hl$i]overlay={$pos}:eof_action=pass" . $o;
            } else {
                $f = (int)floor(($still - $h['start']) * $fps) % VR_RIPPLE_FRAMES;
                vr_ripple_pngs($h, $W, $H, "$work/rp$i", $f);
                $k = $addInput(['-i', sprintf('rp%d_%02d.png', $i, $f)]);
                $g[] = "{$L}[$k:v]overlay={$pos}" . $o;
            }
            $L = $o;
        } else {
            vr_highlight_png($h, $W, $H, "$work/hl$i.png");
            $png("hl$i.png", $h['start'], $h['end'], 'fade', '0', '0');
        }
    }

    // 3) zoom (smooth: scale per frame + crop; no zoompan jitter)
    if ($p['zooms']) {
        [$z, $cx, $cy] = vr_zoom_expr($p['zooms']);
        $o = $next();
        $g[] = "{$L}scale=w='2*trunc($W*($z)/2)':h='2*trunc($H*($z)/2)':eval=frame,crop=$W:$H:x='clip(($cx)*iw-$W/2,0,iw-$W)':y='clip(($cy)*ih-$H/2,0,ih-$H)'" . $o;
        $L = $o;
    }

    // 4) overlays
    foreach ($p['overlays'] as $i => $ov) {
        if (!$active($ov['start'], $ov['end'])) continue;
        $anim = $ov['anim'] ?? 'none';
        if ($ov['type'] === 'image') {
            $abs = vp_abs($project, $ov['src']);
            $wpx = max(2, 2 * (int)round($ov['w'] * $W / 2));
            $tmp = "$work/img$i.png";
            vp_run([vp_ffmpeg(), '-y', '-v', 'error', '-i', $abs, '-frames:v', '1', '-vf', "scale=$wpx:-2", $tmp]);
            $png("img$i.png", $ov['start'], $ov['end'], $anim, (string)(int)round($ov['x'] * $W), (string)(int)round($ov['y'] * $H));
            continue;
        }
        $fs = max(8, (int)round($ov['size'] * $H));
        $cx = (int)round($ov['x'] * $W) . '-w/2'; $cy = (int)round($ov['y'] * $H) . '-h/2';
        if ($anim === 'typewriter') {
            $words = preg_split('/\s+/u', trim($ov['text'])) ?: [];
            $nw = count($words); $steps = min($nw, 24);
            $step = min(0.18, ($ov['end'] - $ov['start']) * 0.6 / max(1, $steps));
            $bbox = null;
            vr_text_png($work, $ov['text'], $fs, $ov['color'], $ov['bg'], $ov['stroke'], (int)($W * 0.9), $nw, $bbox);   // full text → bbox
            for ($k = 1; $k <= $steps; $k++) {
                $vis = (int)ceil($k * $nw / $steps);
                $s = $ov['start'] + ($k - 1) * $step; $e = $k === $steps ? $ov['end'] : $ov['start'] + $k * $step;
                if (!$active($s, $e)) continue;
                [$file] = vr_text_png($work, $ov['text'], $fs, $ov['color'], $ov['bg'], $ov['stroke'], (int)($W * 0.9), $vis, $bbox);
                $png(basename($file), $s, $e, 'none', $cx, $cy);
            }
            continue;
        }
        [$file] = vr_text_png($work, $ov['text'], $fs, $ov['color'], $ov['bg'], $ov['stroke'], (int)($W * 0.9));
        $png(basename($file), $ov['start'], $ov['end'], $anim, $cx, $cy);
    }

    // 5) captions
    $cs = $p['caption_style'];
    $fs = max(8, (int)round($cs['size'] * $H));
    foreach ($p['captions'] as $c) {
        if (!$active($c['start'], $c['end'])) continue;
        $text = $cs['uppercase'] ? mb_strtoupper($c['text']) : $c['text'];
        $chunks = $cs['mode'] === 'words' ? vr_word_chunks($text, $cs['words'], $c['start'], $c['end']) : [[$text, $c['start'], $c['end']]];
        foreach ($chunks as $j => [$tx, $s, $e]) {
            if (!$active($s, $e)) continue;
            [$file] = vr_text_png($work, $tx, $fs, $cs['color'], $cs['bg'], $cs['stroke'] || $cs['bg'] === '', (int)($W * 0.9));
            $png(basename($file), $s, $e, $cs['anim'], "$W/2-w/2", (int)round($cs['y'] * $H) . '-h/2', $j === count($chunks) - 1);
        }
    }

    // 6) progress bar
    $pb = $p['progress_bar'];
    if ($pb['enabled'] && $total > 0) {
        $bh = max(2, (int)round($pb['height'] * $H));
        $y = $pb['position'] === 'top' ? 0 : $H - $bh;
        $o = $next();
        $g[] = "{$L}drawbox=x=0:y=$y:w='max(1,$W*t/" . vr_f($total) . ")':h=$bh:color=" . vr_col($pb['color']) . ':t=fill' . $o;
        $L = $o;
    }
    return [$g, $L];
}

// ── ffmpeg runner with progress + cancel ──────────────────────
function vr_ffmpeg(array $args, string $cwd, float $dur, ?callable $tick = null): void {
    $cmd = array_merge([vp_ffmpeg(), '-y', '-hide_banner', '-nostats', '-progress', 'pipe:1'], $args);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['file', "$cwd/ffmpeg.log", 'a']], $pipes, $cwd);
    if (!is_resource($proc)) throw new VPError('Could not start ffmpeg.');
    $cancelled = false;
    while (($line = fgets($pipes[1])) !== false) {
        if ($tick && str_starts_with($line, 'out_time_us=')) {
            $f = $dur > 0 ? min(1, max(0, (int)substr($line, 12) / 1e6 / $dur)) : 0;
            if ($tick($f) === false) { $cancelled = true; proc_terminate($proc, 9); break; }
        }
    }
    fclose($pipes[1]);
    $code = proc_close($proc);
    if ($cancelled) throw new VPError('Cancelled.');
    if ($code !== 0) {
        $log = @file_get_contents("$cwd/ffmpeg.log") ?: '';
        throw new VPError('ffmpeg failed: ' . trim(substr($log, -1500)));
    }
}

// ── Full render ───────────────────────────────────────────────
/** $progress(float 0..1, string stage) may return false to cancel. */
function vr_render(string $project, string $jobId, callable $progress, string $quality = 'final'): string {
    $p = vp_validate($project, vp_load($project));
    if (!$p['clips']) throw new VPError('The project has no clips on the timeline.');
    $draft = $quality === 'draft';
    if ($draft) $p['resolution'] = 720;
    [$W, $H] = vp_dims($p); $fps = (int)$p['fps'];
    [$tl, $total] = vp_timeline($p);
    $preset = $draft ? 'ultrafast' : 'veryfast';
    $work = vp_dir($project) . "/.cache/render-$jobId";
    vr_rmdir($work); mkdir($work, 0775, true);
    try {
        // 1) segments
        $list = '';
        foreach ($tl as $i => [$c, $s, $e]) {
            $len = $e - $s; $L = vr_f($len);
            $src = vp_abs($project, $c['src']);
            $info = vp_media_info($src);
            $speed = (float)($c['speed'] ?? 1);
            $useAudio = $c['type'] === 'video' && $info['has_audio'] && !$c['muted'] && $c['volume'] > 0;
            $args = $c['type'] === 'image'
                ? ['-loop', '1', '-framerate', (string)$fps, '-t', $L, '-i', $src]
                : ['-ss', vr_f($c['in']), '-t', vr_f($len * $speed), '-i', $src];
            if (!$useAudio) array_push($args, '-f', 'lavfi', '-t', $L, '-i', 'anullsrc=r=48000:cl=stereo');
            $fc = '[0:v]setpts=(PTS-STARTPTS)/' . vr_f($c['type'] === 'image' ? 1 : $speed) . '[s0];'
                . vr_clip_chain($c, $W, $H, $p['background'], $len, '[s0]', '[c0]', 'k') . ';'
                . "[c0]fps=$fps,format=yuv420p,tpad=stop_mode=clone:stop_duration=1[v];"
                . ($useAudio ? '[0:a]asetpts=PTS-STARTPTS,' . vr_atempo($speed) . 'aresample=48000,aformat=channel_layouts=stereo,volume=' . vr_f($c['volume']) . ',apad[a]' : '[1:a]anull[a]');
            array_push($args, '-filter_complex', $fc, '-map', '[v]', '-map', '[a]', '-t', $L,
                       '-c:v', 'libx264', '-preset', $preset, '-crf', $draft ? '24' : '18', '-c:a', 'pcm_s16le', "seg$i.mkv");
            $done = $s;
            vr_ffmpeg($args, $work, $len, fn($f) => $progress(0.45 * ($done + $f * $len) / $total, 'clip ' . ($i + 1) . ' of ' . count($tl)));
            $list .= "file 'seg$i.mkv'\n";
        }
        file_put_contents("$work/list.txt", $list);
        if ($progress(0.46, 'joining clips') === false) throw new VPError('Cancelled.');
        vr_ffmpeg(['-f', 'concat', '-safe', '0', '-i', 'list.txt', '-c', 'copy', 'base.mkv'], $work, 0);

        // 2) effects + audio
        $progress(0.47, 'preparing effects');
        $inputs = [];
        [$g, $vL] = vr_effects($p, $project, $W, $H, $work, '[0:v]', $inputs, 1, null, $total);
        $g[] = "{$vL}format=yuv420p[vout]";
        $mix = ['[0:a]'];
        foreach ($p['audio'] as $i => $a) {
            if ($a['muted'] || $a['volume'] <= 0 || $a['start'] >= $total) continue;
            $inputs[] = ['-i', vp_abs($project, $a['src'])];
            $k = count($inputs);
            $ms = (int)round($a['start'] * 1000);
            $g[] = "[$k:a]atrim=start=" . vr_f($a['in']) . ':end=' . vr_f($a['out']) . ',asetpts=PTS-STARTPTS,aresample=48000,aformat=channel_layouts=stereo,volume=' . vr_f($a['volume']) . ",adelay=delays={$ms}:all=1[ax$i]";
            $mix[] = "[ax$i]";
        }
        $g[] = count($mix) > 1
            ? implode('', $mix) . 'amix=inputs=' . count($mix) . ':duration=first:normalize=0:dropout_transition=0,volume=' . vr_f($p['master_volume']) . ',alimiter=limit=0.95[aout]'
            : '[0:a]volume=' . vr_f($p['master_volume']) . '[aout]';
        file_put_contents("$work/graph.txt", implode(";\n", $g));
        $args = ['-i', 'base.mkv'];
        foreach ($inputs as $in) array_push($args, ...$in);
        array_push($args, vr_graph_opt(), 'graph.txt', '-map', '[vout]', '-map', '[aout]', '-t', vr_f($total),
                   '-c:v', 'libx264', '-preset', $preset, '-crf', $draft ? '26' : '20', '-pix_fmt', 'yuv420p', '-r', (string)$fps,
                   '-c:a', 'aac', '-b:a', '160k', '-movflags', '+faststart', 'out.mp4');
        vr_ffmpeg($args, $work, $total, fn($f) => $progress(0.5 + 0.49 * $f, 'effects + audio'));

        $name = "$project-" . date('Ymd-His') . ($draft ? '-draft' : '') . '.mp4';
        $dest = vp_dir($project) . "/final/$name";
        if (!rename("$work/out.mp4", $dest)) throw new VPError('Could not move the render into final/.');
        return "final/$name";
    } finally {
        if (!env('KEEP_RENDER_TEMP')) vr_rmdir($work);
    }
}

/** One composited frame of the timeline at $t — exactly what the render will show. Returns JPEG bytes. */
function vr_still(string $project, float $t, bool $effects = true, int $width = 768): string {
    $p = vp_validate($project, vp_load($project));
    [$tl, $total] = vp_timeline($p);
    if (!$tl) throw new VPError('The project has no clips.');
    $t = max(0, min($total - 0.01, $t));
    foreach ($tl as [$c, $s, $e]) if ($t < $e) break;
    [$W, $H] = vp_dims($p);
    $lt = $t - $s;
    $work = vp_dir($project) . '/.cache/still-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($work, 0775, true);
    try {
        $args = ['-v', 'error'];
        if ($c['type'] === 'video') array_push($args, '-ss', vr_f($c['in'] + $lt * ($c['speed'] ?? 1)));
        array_push($args, '-i', vp_abs($project, $c['src']));
        $inputs = [];
        $g = ['[0:v]setpts=' . vr_f($lt) . '/TB[s0]', vr_clip_chain($c, $W, $H, $p['background'], $e - $s, '[s0]', '[c0]', 'k'),
              '[c0]setpts=PTS+' . vr_f($s) . '/TB,format=rgb24[base]'];
        $L = '[base]';
        if ($effects) { [$eg, $L] = vr_effects($p, $project, $W, $H, $work, '[base]', $inputs, 1, $t, $total); $g = array_merge($g, $eg); }
        $g[] = "{$L}scale={$width}:-2[out]";
        foreach ($inputs as $in) array_push($args, ...$in);
        file_put_contents("$work/graph.txt", implode(";\n", $g));
        array_push($args, vr_graph_opt(), 'graph.txt', '-map', '[out]', '-frames:v', '1', '-q:v', '4', '-f', 'image2', '-c:v', 'mjpeg', 'pipe:1');
        [$code, $out, $err] = vp_run(array_merge([vp_ffmpeg()], $args), $work);
        if ($code !== 0 || $out === '') throw new VPError('Frame render failed: ' . trim(substr($err, -800)));
        return $out;
    } finally {
        vr_rmdir($work);
    }
}

/** Small H.264 preview copy so every phone browser can play uploads (iPhone HEVC/MOV etc.). */
function vr_proxy(string $project, string $rel, callable $progress): string {
    $src = vp_abs($project, $rel);
    $info = vp_media_info($src);
    $dir = vp_dir($project) . '/.cache/proxy';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $dest = "$dir/" . basename($rel) . '.mp4';
    $args = ['-i', $src, '-vf', "scale='if(gte(iw,ih),-2,540)':'if(gte(iw,ih),540,-2)',format=yuv420p",
             '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '27', '-g', '30'];
    array_push($args, ...($info['has_audio'] ? ['-c:a', 'aac', '-b:a', '96k'] : ['-an']));
    array_push($args, '-movflags', '+faststart', "$dest.tmp.mp4");
    vr_ffmpeg($args, $dir, (float)$info['duration'], fn($f) => $progress($f, 'making preview copy'));
    rename("$dest.tmp.mp4", $dest);
    @unlink("$dir/ffmpeg.log");
    return $dest;
}
