/* HostSW Video – browser preview compositor.
 * Mirrors lib/render.php: same geometry, same order
 *   clip (fit → motion → transition) → look filter → blur → highlights → zoom → overlays → captions → progress bar
 * Everything is drawn in output pixels (W×H) and scaled to the canvas.
 */
(function () {
  'use strict';
  const RIPPLE_FRAMES = 15;
  const FONT = '"Noto Sans", "Noto Sans Bengali", "Noto Color Emoji", "Apple Color Emoji", "Segoe UI Emoji", sans-serif';
  const LOOK_CSS = { none: '', vivid: 'saturate(1.35) contrast(1.08)', warm: 'sepia(0.22) saturate(1.15)', cool: 'hue-rotate(-10deg) saturate(1.05) brightness(1.02)',
                     bw: 'grayscale(1) contrast(1.1)', cinematic: 'contrast(1.12) saturate(0.85)', vintage: 'sepia(0.45) contrast(0.92) brightness(1.04)' };

  function dims(p) {
    const s = (p.resolution || 1080) >= 1080 ? 1080 : 720;
    if (p.aspect === '9:16') return [s, Math.floor(s * 16 / 9)];
    if (p.aspect === '1:1') return [s, s];
    if (p.aspect === '4:5') return [s, Math.floor(s * 5 / 4)];
    return [Math.floor(s * 16 / 9), s];
  }
  const clipLen = c => c.type === 'image' ? (+c.duration || 3) : Math.max(0, c.out - c.in) / Math.max(0.25, c.speed || 1);
  function timeline(p) {
    let t = 0; const items = [];
    for (const c of p.clips) { const l = clipLen(c); items.push({ clip: c, start: t, end: t + l }); t += l; }
    return { items, total: t };
  }
  function clipAt(p, t) {
    const tl = timeline(p);
    for (const it of tl.items) if (t < it.end) return it;
    return tl.items[tl.items.length - 1] || null;
  }
  const clamp01 = v => Math.max(0, Math.min(1, v));
  const smooth = p => { p = clamp01(p); return p * p * (3 - 2 * p); };
  function zoomAt(zooms, t) {
    let z = 1, cx = 0.5, cy = 0.5;
    for (const zz of zooms) {
      const s = zz.start, e = zz.end, r = Math.max(0.0001, Math.min(zz.ease, (e - s) / 2));
      if (t < s || t > e) continue;
      z += (zz.scale - 1) * smooth(Math.min((t - s) / r, (e - t) / r));
      const q = zz.x2 !== undefined ? smooth((t - s - r) / Math.max(0.001, e - s - 2 * r)) : 0;
      cx = zz.x + ((zz.x2 ?? zz.x) - zz.x) * q;
      cy = zz.y + ((zz.y2 ?? zz.y) - zz.y) * q;
    }
    return [z, cx, cy];
  }
  const active = (s, e, t) => t >= s && t <= e;
  /** Alpha/scale/offset of an animated element at local time lt (matches the $png() helper in render.php). */
  function animState(anim, lt, dur, fadeOut = true) {
    const A = Math.min(0.3, dur / 3);
    let a = 1, s = 1, dy = 0;
    if (anim === 'pop') { s = lt < A ? 0.5 + 0.5 * lt / A + 0.18 * Math.sin(Math.PI * lt / A) : 1; a = clamp01(lt / Math.min(0.15, dur / 3)); }
    else if (anim === 'fade' || anim === 'slide_up') { a = clamp01(lt / A); if (anim === 'slide_up') dy = 0.05 * (1 - smooth(lt / A)); }
    if (anim !== 'none' && fadeOut) a = Math.min(a, clamp01((dur - lt) / 0.2));
    return { a, s, dy };
  }
  function geom(h, W, H) {
    const x = h.x * W, y = h.y * H, w = h.w * W, hh = h.h * H;
    return { x, y, w, h: hh, cx: x + w / 2, cy: y + hh / 2, th: Math.max(3, Math.round(H * 0.006)) };
  }
  function arrowPoints(h, W, H) {
    const g = geom(h, W, H), a = (h.angle ?? 135) * Math.PI / 180, dx = Math.cos(a), dy = Math.sin(a);
    const tx = Math.abs(dx) > 1e-6 ? (g.w / 2) / Math.abs(dx) : Infinity, ty = Math.abs(dy) > 1e-6 ? (g.h / 2) / Math.abs(dy) : Infinity;
    const edge = Math.min(tx, ty) + g.th * 2;
    const tip = [g.cx + dx * edge, g.cy + dy * edge], len = H * 0.14, head = H * 0.035;
    const tail = [tip[0] + dx * len, tip[1] + dy * len];
    const bx = tip[0] + dx * head * 1.4, by = tip[1] + dy * head * 1.4;
    return [tip, tail, [bx - dy * head, by + dx * head], [bx + dy * head, by - dx * head]];
  }
  function rippleSize(h, W, H) { const g = geom(h, W, H); return 2 * Math.ceil(Math.max(H * 0.05, Math.max(g.w, g.h) * 0.9)) + 8; }
  function roundRect(ctx, x, y, w, h, r) {
    r = Math.max(0, Math.min(r, w / 2, h / 2));
    ctx.moveTo(x + r, y); ctx.arcTo(x + w, y, x + w, y + h, r); ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r); ctx.arcTo(x, y, x + w, y, r); ctx.closePath();
  }
  function line(ctx, a, b) { ctx.beginPath(); ctx.moveTo(a[0], a[1]); ctx.lineTo(b[0], b[1]); ctx.stroke(); }

  function drawHighlight(ctx, h, t, W, H, fps) {
    const g = geom(h, W, H), th = g.th;
    ctx.save();
    ctx.strokeStyle = ctx.fillStyle = h.color;
    if (h.type !== 'ripple') ctx.globalAlpha = animState('fade', t - h.start, h.end - h.start).a;
    switch (h.type) {
      case 'box': { const pad = th * 1.5 + th / 2; ctx.lineWidth = th; ctx.strokeRect(g.x - pad, g.y - pad, g.w + 2 * pad, g.h + 2 * pad); break; }
      case 'ring': ctx.lineWidth = th; ctx.beginPath(); ctx.ellipse(g.cx, g.cy, g.w * 0.65 + th / 2, g.h * 0.65 + th / 2, 0, 0, Math.PI * 2); ctx.stroke(); break;
      case 'spotlight': {
        const pad = th * 2, x1 = g.x - pad, y1 = g.y - pad, x2 = g.x + g.w + pad, y2 = g.y + g.h + pad;
        const rad = Math.min(Math.floor(Math.min(g.w, g.h)) / 4 + pad, (x2 - x1) / 2, (y2 - y1) / 2);
        ctx.fillStyle = `rgba(0,0,0,${h.dim ?? 0.6})`;
        ctx.beginPath(); ctx.rect(0, 0, W, H); roundRect(ctx, x1, y1, x2 - x1, y2 - y1, rad); ctx.fill('evenodd');
        break;
      }
      case 'ripple': {
        const f = Math.floor((t - h.start) * fps) % RIPPLE_FRAMES, p = f / (RIPPLE_FRAMES - 1);
        const S = rippleSize(h, W, H), r = (S - 8) / 2 * (0.25 + 0.75 * p);
        ctx.globalAlpha = 1 - p; ctx.lineWidth = th;
        ctx.beginPath(); ctx.arc(g.cx, g.cy, r + th / 2, 0, Math.PI * 2); ctx.stroke();
        break;
      }
      case 'arrow': {
        const [tip, tail, w1, w2] = arrowPoints(h, W, H), mid = [(w1[0] + w2[0]) / 2, (w1[1] + w2[1]) / 2];
        ctx.strokeStyle = 'rgba(0,0,0,0.53)'; ctx.lineWidth = th * 2 + 4; line(ctx, tail, mid);
        ctx.strokeStyle = h.color; ctx.lineWidth = th * 2; line(ctx, tail, mid);
        ctx.beginPath(); ctx.moveTo(...tip); ctx.lineTo(...w1); ctx.lineTo(...w2); ctx.closePath(); ctx.fill();
        break;
      }
    }
    ctx.restore();
  }

  // ── Text (same rules as vr_fit_font + Pango word-char wrap) ──
  function fitFont(text, fs, maxW) {
    const longest = Math.max(1, ...String(text).split(/\s+/).map(w => [...w].length));
    return Math.max(8, Math.min(fs, Math.floor(maxW / (0.66 * longest))));
  }
  function wrapLines(ctx, text, maxW) {
    const out = [];
    for (const para of String(text).split('\n')) {
      let line = '';
      for (const word of para.split(/\s+/).filter(Boolean)) {
        const test = line ? line + ' ' + word : word;
        if (!line || ctx.measureText(test).width <= maxW) line = test; else { out.push(line); line = word; }
      }
      out.push(line);
    }
    return out;
  }
  /** Draw a text block centered at (cx, cy). visibleWords limits typewriter reveal (layout of full text kept). */
  function drawText(ctx, text, fs0, color, bg, stroke, cx, cy, maxW, st = { a: 1, s: 1, dy: 0 }, visibleWords = Infinity, H = 1080) {
    const fs = fitFont(text, fs0, maxW);
    ctx.save();
    ctx.globalAlpha *= st.a;
    ctx.translate(cx, cy + st.dy * H); ctx.scale(st.s, st.s);
    ctx.font = `700 ${fs}px ${FONT}`;
    ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    const lines = wrapLines(ctx, text, maxW), lh = fs * 1.362;
    const tw = Math.max(...lines.map(l => ctx.measureText(l).width)), th = (lines.length - 1) * lh + fs * 0.95;
    const y0 = -th / 2 + fs * 0.475;
    if (bg) {
      const pad = Math.round(fs * 0.3);
      ctx.fillStyle = bg; ctx.beginPath(); roundRect(ctx, -tw / 2 - pad, -th / 2 - pad, tw + 2 * pad, th + 2 * pad, Math.round(fs * 0.25)); ctx.fill();
    }
    let shown = 0;
    lines.forEach((l, i) => {
      const words = l.split(' ');
      let txt = l;
      if (visibleWords !== Infinity) { const k = Math.max(0, Math.min(words.length, visibleWords - shown)); shown += words.length; txt = words.slice(0, k).join(' '); if (!txt) return; }
      const lw = ctx.measureText(l).width, x = visibleWords === Infinity ? 0 : -lw / 2 + ctx.measureText(txt).width / 2;
      if (stroke && !bg) { ctx.lineWidth = Math.max(2, Math.round(fs / 14)) * 2; ctx.strokeStyle = '#000'; ctx.lineJoin = 'round'; ctx.strokeText(txt, x, y0 + i * lh); }
      ctx.fillStyle = color; ctx.fillText(txt, x, y0 + i * lh);
    });
    ctx.restore();
  }
  function wordChunks(text, per, s, e) {
    const words = String(text).trim().split(/\s+/), chunks = [];
    for (let i = 0; i < words.length; i += per) chunks.push(words.slice(i, i + per).join(' '));
    const lens = chunks.map(c => [...c].length + 3), tot = lens.reduce((a, b) => a + b, 0) || 1;
    let t = s; return chunks.map((c, i) => { const d = (e - s) * lens[i] / tot, r = [c, t, t + d]; t += d; return r; });
  }

  function fitRect(sw, sh, W, H, fit) {
    const s = fit === 'cover' ? Math.max(W / sw, H / sh) : Math.min(W / sw, H / sh);
    const w = sw * s, h = sh * s;
    return [(W - w) / 2, (H - h) / 2, w, h];
  }

  const canFilter = (() => { try { const c = document.createElement('canvas').getContext('2d'); c.filter = 'blur(2px)'; return c.filter === 'blur(2px)'; } catch (e) { return false; } })();
  const cv = {};
  const layer = (name, w, h) => { const c = cv[name] = cv[name] || document.createElement('canvas'); if (c.width !== w || c.height !== h) { c.width = w; c.height = h; } return c; };

  /** Render the clip frame (fit → motion → transition) into ctx (W×H space). */
  function drawClip(b, el, c, lt, len, W, H, k, bg, look) {
    const sw = el && (el.videoWidth || el.naturalWidth), sh = el && (el.videoHeight || el.naturalHeight);
    const fc = layer('clip', Math.round(W * k), Math.round(H * k)), f = fc.getContext('2d');
    f.setTransform(k, 0, 0, k, 0, 0);
    f.fillStyle = bg; f.fillRect(0, 0, W, H);
    if (sw && sh) {
      try {
        if (c.fit === 'blur') {
          f.save(); if (canFilter) f.filter = `blur(${40 * k}px) brightness(0.93) saturate(1.15)`;
          f.drawImage(el, ...fitRect(sw, sh, W, H, 'cover')); f.restore();
          if (!canFilter) { f.fillStyle = 'rgba(0,0,0,.35)'; f.fillRect(0, 0, W, H); }
        }
        f.drawImage(el, ...fitRect(sw, sh, W, H, c.fit === 'cover' ? 'cover' : 'contain'));
      } catch (e) { /* not ready */ }
    }
    // motion
    let Z = 1, ox = 0.5, oy = 0.5;
    const p = Math.min(1, lt / Math.max(0.1, len));
    switch (c.motion) {
      case 'zoom_in': Z = 1 + 0.12 * p; break;
      case 'zoom_out': Z = 1 + 0.12 * (1 - p); break;
      case 'pan_left': Z = 1.12; ox = 1 - p; break;
      case 'pan_right': Z = 1.12; ox = p; break;
      case 'pan_up': Z = 1.12; oy = 1 - p; break;
      case 'pan_down': Z = 1.12; oy = p; break;
    }
    // transition-in
    const D = Math.min(c.transition_duration || 0.4, len / 2), q = Math.min(1, lt / D), E = smooth(q);
    let alpha = 1, flash = 0, tx = 0, ty = 0;
    switch (c.transition) {
      case 'fade': alpha = q; break;
      case 'flash': flash = 1 - q; break;
      case 'zoom': Z *= 1 + 0.3 * Math.pow(1 - q, 2); break;
      case 'slide_left': tx = W * (1 - E); break;
      case 'slide_right': tx = -W * (1 - E); break;
      case 'slide_up': ty = H * (1 - E); break;
      case 'slide_down': ty = -H * (1 - E); break;
    }
    b.save();
    b.fillStyle = bg; b.fillRect(0, 0, W, H);
    if (canFilter && look) b.filter = look;
    b.globalAlpha = alpha;
    const dw = W * Z, dh = H * Z;
    b.drawImage(fc, 0, 0, fc.width, fc.height, tx - (dw - W) * ox, ty - (dh - H) * oy, dw, dh);
    b.restore();
    if (flash > 0) { b.fillStyle = `rgba(255,255,255,${flash})`; b.fillRect(0, 0, W, H); }
  }

  /**
   * Draw the composited frame at timeline time t.
   * src(clip) → HTMLVideoElement|HTMLImageElement|null for the current clip
   * img(path) → loaded HTMLImageElement|null for image overlays
   * opts.noZoom → show un-zoomed frame (while placing blur/highlight/zoom)
   */
  function draw(canvas, p, t, src, img, opts = {}) {
    const [W, H] = dims(p), fps = p.fps || 30;
    const k = canvas.width / W;
    const base = layer('base', canvas.width, canvas.height), b = base.getContext('2d');
    b.setTransform(k, 0, 0, k, 0, 0);
    const tl = timeline(p), at = clipAt(p, t);
    if (at) drawClip(b, src(at.clip), at.clip, t - at.start, at.end - at.start, W, H, k, p.background || '#000', LOOK_CSS[p.filter] || '');
    else { b.fillStyle = p.background || '#000'; b.fillRect(0, 0, W, H); }
    // blur
    for (const bl of p.blurs) {
      if (!active(bl.start, bl.end, t)) continue;
      const x = Math.round(bl.x * W), y = Math.round(bl.y * H);
      const w = Math.max(2, Math.round(Math.min(bl.w, 1 - bl.x) * W)), h = Math.max(2, Math.round(Math.min(bl.h, 1 - bl.y) * H));
      const pw = Math.max(1, Math.round(w * k)), ph = Math.max(1, Math.round(h * k));
      if (canFilter) {
        const tmp = layer('blur', pw, ph), tc = tmp.getContext('2d');
        tc.clearRect(0, 0, pw, ph); tc.filter = `blur(${bl.strength * k}px)`;
        tc.drawImage(base, x * k, y * k, pw, ph, 0, 0, pw, ph); tc.filter = 'none';
        b.drawImage(tmp, 0, 0, pw, ph, x, y, w, h);
      } else {
        const s = Math.max(1, Math.round(bl.strength * k / 2)), tmp = layer('blur', Math.max(1, Math.round(pw / s)), Math.max(1, Math.round(ph / s)));
        tmp.getContext('2d').drawImage(base, x * k, y * k, pw, ph, 0, 0, tmp.width, tmp.height);
        b.drawImage(tmp, 0, 0, tmp.width, tmp.height, x, y, w, h);
      }
    }
    for (const h of p.highlights) if (active(h.start, h.end, t)) drawHighlight(b, h, t, W, H, fps);

    // zoom
    const ctx = canvas.getContext('2d');
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    const [z, cx, cy] = opts.noZoom ? [1, 0.5, 0.5] : zoomAt(p.zooms, t);
    const cw = W / z, ch = H / z;
    const sx = Math.max(0, Math.min(W - cw, cx * W - cw / 2)), sy = Math.max(0, Math.min(H - ch, cy * H - ch / 2));
    ctx.drawImage(base, sx * k, sy * k, cw * k, ch * k, 0, 0, canvas.width, canvas.height);
    ctx.setTransform(k, 0, 0, k, 0, 0);

    // overlays
    const maxW = W * 0.9;
    for (const o of p.overlays) {
      if (!active(o.start, o.end, t)) continue;
      const lt = t - o.start, dur = o.end - o.start;
      if (o.type === 'image') {
        const im = img(o.src);
        if (im && im.naturalWidth) {
          const st = animState(o.anim || 'none', lt, dur), w = Math.max(2, 2 * Math.round(o.w * W / 2)) * st.s, h = w * im.naturalHeight / im.naturalWidth;
          ctx.save(); ctx.globalAlpha = st.a; ctx.drawImage(im, Math.round(o.x * W), Math.round(o.y * H) + st.dy * H, w, h); ctx.restore();
        }
        continue;
      }
      const fs = Math.max(8, Math.round(o.size * H));
      if (o.anim === 'typewriter') {
        const nw = String(o.text).trim().split(/\s+/).length, steps = Math.min(nw, 24);
        const step = Math.min(0.18, dur * 0.6 / Math.max(1, steps)), kk = Math.min(steps, Math.floor(lt / step) + 1);
        drawText(ctx, o.text, fs, o.color, o.bg, o.stroke, W * o.x, H * o.y, maxW, undefined, Math.ceil(kk * nw / steps), H);
      } else drawText(ctx, o.text, fs, o.color, o.bg, o.stroke, W * o.x, H * o.y, maxW, animState(o.anim || 'none', lt, dur), Infinity, H);
    }
    // captions
    const cs = p.caption_style, cfs = Math.max(8, Math.round(cs.size * H));
    for (const c of p.captions) {
      if (!active(c.start, c.end, t)) continue;
      const text = cs.uppercase ? String(c.text).toUpperCase() : c.text;
      const chunks = cs.mode === 'words' ? wordChunks(text, cs.words || 2, c.start, c.end) : [[text, c.start, c.end]];
      chunks.forEach(([tx, s, e], j) => {
        if (!active(s, e, t)) return;
        drawText(ctx, tx, cfs, cs.color, cs.bg, cs.stroke || !cs.bg, W / 2, H * cs.y, maxW, animState(cs.anim, t - s, e - s, j === chunks.length - 1), Infinity, H);
      });
    }
    // progress bar
    const pb = p.progress_bar;
    if (pb && pb.enabled && tl.total > 0) {
      const bh = Math.max(2, Math.round(pb.height * H));
      ctx.fillStyle = pb.color; ctx.fillRect(0, pb.position === 'top' ? 0 : H - bh, Math.max(1, W * t / tl.total), bh);
    }
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    return { W, H, k };
  }

  window.VPreview = { dims, timeline, clipAt, clipLen, zoomAt, draw, geom, LOOK_CSS };
})();
