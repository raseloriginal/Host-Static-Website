/* HostSW Studio — editor UI.
 * Every change is a command sent to api/video.php?action=edit — the same command layer the MCP tools use.
 */
(function () {
  'use strict';
  const $ = s => document.querySelector(s);
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const fmt = t => { t = Math.max(0, t || 0); return `${Math.floor(t / 60)}:${(t % 60).toFixed(1).padStart(4, '0')}`; };
  const fmtS = s => s < 60 ? `${Math.round(s)}s` : `${Math.floor(s / 60)}m ${Math.round(s % 60)}s`;
  const r3 = v => Math.round(v * 1000) / 1000;
  const bytes = b => b >= 1e9 ? (b / 1e9).toFixed(2) + ' GB' : b >= 1e6 ? (b / 1e6).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1e3)) + ' KB';
  const base = s => String(s).replace(/^(raw|final)\//, '');

  // ── Icons ─────────────────────────────────────────────────
  const P = {
    back: '<path d="M15 18l-6-6 6-6"/>', chev: '<path d="M6 9l6 6 6-6"/>', undo: '<path d="M9 14L4 9l5-5"/><path d="M4 9h11a5 5 0 010 10h-3"/>',
    redo: '<path d="M15 14l5-5-5-5"/><path d="M20 9H9a5 5 0 000 10h3"/>', export: '<path d="M12 3v12"/><path d="M7 8l5-5 5 5"/><path d="M5 21h14"/>',
    play: '<path d="M7 4.5v15l12.5-7.5z" fill="currentColor" stroke="none"/>', pause: '<rect x="6" y="4.5" width="4" height="15" rx="1" fill="currentColor" stroke="none"/><rect x="14" y="4.5" width="4" height="15" rx="1" fill="currentColor" stroke="none"/>',
    split: '<circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M20 4L8.1 15.9M14.5 14.5L20 20M8.1 8.1L12 12"/>', scissors: '<circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M20 4L8.1 15.9M14.5 14.5L20 20M8.1 8.1L12 12"/>',
    target: '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="3"/>', plus: '<path d="M12 5v14M5 12h14"/>', minus: '<path d="M5 12h14"/>',
    media: '<rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="M21 15l-5-5L5 21"/>', text: '<path d="M4 7V5h16v2M9 19h6M12 5v14"/>',
    sparkle: '<path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/><path d="M19 15l.7 2.3L22 18l-2.3.7L19 21l-.7-2.3L16 18l2.3-.7z"/>',
    music: '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>', palette: '<circle cx="12" cy="12" r="9"/><circle cx="8" cy="10" r="1.3"/><circle cx="12" cy="7.5" r="1.3"/><circle cx="16" cy="10" r="1.3"/><path d="M12 21a3 3 0 010-6h2a3 3 0 003-3"/>',
    upload: '<path d="M12 16V4"/><path d="M7 9l5-5 5 5"/><path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3"/>', link: '<path d="M10 13a5 5 0 007 0l3-3a5 5 0 00-7-7l-1 1"/><path d="M14 11a5 5 0 00-7 0l-3 3a5 5 0 007 7l1-1"/>',
    video: '<rect x="2" y="5" width="14" height="14" rx="2"/><path d="M16 10l6-3v10l-6-3z"/>', image: '<rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="M21 15l-5-5L5 21"/>',
    audio: '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>', trash: '<path d="M3 6h18M8 6V4h8v2M6 6l1 14h10l1-14"/>',
    x: '<path d="M18 6L6 18M6 6l12 12"/>', check: '<path d="M20 6L9 17l-5-5"/>', alert: '<circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/>', info: '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
    zoom: '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3M11 8v6M8 11h6"/>', box: '<rect x="4" y="6" width="16" height="12" rx="2"/>', ring: '<ellipse cx="12" cy="12" rx="9" ry="7"/>',
    spot: '<circle cx="12" cy="12" r="4"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M5 19l2-2M17 7l2-2"/>', ripple: '<circle cx="12" cy="12" r="2"/><circle cx="12" cy="12" r="6" opacity=".6"/><circle cx="12" cy="12" r="10" opacity=".3"/>',
    arrow: '<path d="M5 19L19 5M19 5h-8M19 5v8"/>', blur: '<path d="M12 3s6 6.5 6 11a6 6 0 01-12 0c0-4.5 6-11 6-11z"/>', caption: '<rect x="3" y="5" width="18" height="14" rx="3"/><path d="M7 12h4M13 12h4M7 15h7"/>',
    title: '<path d="M4 6h16M8 6v12M16 6v12"/>', step: '<rect x="3" y="7" width="18" height="10" rx="5"/><path d="M9 12h6"/>', wand: '<path d="M15 4V2M15 16v-2M8 9h2M20 9h2M17.8 11.8l1.4 1.4M17.8 6.2l1.4-1.4M12.2 6.2l-1.4-1.4M3 21l9-9"/>',
    copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 012-2h10"/>', dl: '<path d="M12 4v12"/><path d="M7 11l5 5 5-5"/><path d="M5 20h14"/>',
    bolt: '<path d="M13 2L4 14h7l-1 8 9-12h-7z"/>', hd: '<rect x="2" y="5" width="20" height="14" rx="3"/><path d="M7 9v6M7 12h4M11 9v6M15 9h1.5a3 3 0 010 6H15z"/>',
    clip: '<rect x="2" y="6" width="20" height="12" rx="2"/><path d="M7 6v12M17 6v12"/>', speed: '<path d="M12 14l4-4"/><path d="M3.3 17a9 9 0 1117.4 0"/>', mute: '<path d="M11 5L6 9H2v6h4l5 4zM23 9l-6 6M17 9l6 6"/>', vol: '<path d="M11 5L6 9H2v6h4l5 4zM15.5 8.5a5 5 0 010 7M19 5a9 9 0 010 14"/>',
    left: '<path d="M15 18l-6-6 6-6"/>', right: '<path d="M9 18l6-6-6-6"/>', dots: '<circle cx="5" cy="12" r="1.5"/><circle cx="12" cy="12" r="1.5"/><circle cx="19" cy="12" r="1.5"/>', mic: '<rect x="9" y="2" width="6" height="12" rx="3"/><path d="M5 10a7 7 0 0014 0M12 17v5"/>',
  };
  const ic = n => `<svg viewBox="0 0 24 24" aria-hidden="true">${P[n] || ''}</svg>`;
  const paintIcons = (root = document) => root.querySelectorAll('[data-icon]').forEach(el => { if (!el.firstChild) el.innerHTML = ic(el.dataset.icon); });

  // ── State ─────────────────────────────────────────────────
  const S = { name: null, p: null, total: 0, files: { raw: [], final: [] }, media: {}, jobs: [], projects: [], cat: null,
              t: 0, playing: false, sel: null, undo: [], redo: [], markA: null, markB: null, panMode: false,
              tab: 'media', pps: null, pick: null, uploads: [], loading: false };
  const canvas = $('#preview');
  const vid = document.createElement('video');
  vid.playsInline = true; vid.preload = 'auto'; vid.setAttribute('playsinline', '');
  const imgCache = {}, audioEls = {};

  // ── API ───────────────────────────────────────────────────
  let inflight = 0;
  const load = d => { inflight = Math.max(0, inflight + d); $('#loadbar').classList.toggle('on', inflight > 0); };
  async function api(action, data, post) {
    const opt = { headers: { 'X-Requested-With': 'hostsw' } };
    let url = 'api/video.php?action=' + action;
    if (data instanceof FormData) { opt.method = 'POST'; opt.body = data; }
    else if (post) { opt.method = 'POST'; opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(data); }
    else if (data) url += '&' + new URLSearchParams(data);
    load(1);
    try {
      const r = await fetch(url, opt);
      if (r.status === 401) { location.href = 'index.php'; throw new Error('Session expired — please log in again.'); }
      const j = await r.json().catch(() => ({ success: false, error: `Server error (${r.status})` }));
      if (!j.success) throw new Error(j.error || 'Request failed');
      return j;
    } finally { load(-1); }
  }
  const mediaUrl = (path, extra = {}) => 'api/media.php?' + new URLSearchParams({ project: S.name, path, ...extra });
  const thumbUrl = (path, w = 320) => 'api/video.php?' + new URLSearchParams({ action: 'thumb', project: S.name, path, w });

  function toast(msg, kind = 'ok', ms) {
    const el = document.createElement('div');
    el.className = 've-toast ' + kind;
    el.innerHTML = ic(kind === 'err' ? 'alert' : kind === 'info' ? 'info' : 'check') + `<span>${esc(msg)}</span>`;
    $('#toasts').append(el);
    setTimeout(() => { el.classList.add('out'); setTimeout(() => el.remove(), 260); }, ms || (kind === 'err' ? 5500 : 2400));
  }
  async function guard(fn, btn) {
    if (btn) btn.classList.add('busy');
    try { return await fn(); } catch (e) { toast(e.message, 'err'); } finally { if (btn) btn.classList.remove('busy'); }
  }

  // ── Sheets (modal) ────────────────────────────────────────
  let sheetResolve = null;
  function sheet(html, onMount) {
    $('#sheetBody').innerHTML = html; paintIcons($('#sheetBody'));
    $('#sheet').hidden = false;
    if (onMount) onMount($('#sheetBody'));
    return new Promise(res => { sheetResolve = res; });
  }
  function closeSheet(v) { $('#sheet').hidden = true; if (sheetResolve) { const r = sheetResolve; sheetResolve = null; r(v); } }
  $('#sheet').addEventListener('click', e => { if (e.target.id === 'sheet') closeSheet(null); });
  addEventListener('keydown', e => { if (e.key === 'Escape' && !$('#sheet').hidden) closeSheet(null); });
  function confirmSheet(title, msg, okLabel = 'Delete', danger = true) {
    return sheet(`<h2>${esc(title)}</h2><p>${esc(msg)}</p><div class="ve-row"><button class="ve-btn" data-x="0">Cancel</button>
      <button class="ve-btn ${danger ? 've-btn-danger' : 've-btn-primary'}" data-x="1">${esc(okLabel)}</button></div>`,
      b => b.addEventListener('click', e => { const x = e.target.closest('[data-x]'); if (x) closeSheet(x.dataset.x === '1'); }));
  }
  function promptSheet(title, msg, placeholder = '', value = '', okLabel = 'OK', type = 'text') {
    return sheet(`<h2>${esc(title)}</h2>${msg ? `<p>${esc(msg)}</p>` : ''}<form><input type="${type}" name="v" placeholder="${esc(placeholder)}" value="${esc(value)}" autocomplete="off" style="margin-bottom:12px">
      <div class="ve-row"><button type="button" class="ve-btn" data-x="0">Cancel</button><button class="ve-btn ve-btn-primary">${esc(okLabel)}</button></div></form>`,
      b => { const f = b.querySelector('form'); setTimeout(() => f.v.focus(), 50);
             f.addEventListener('submit', e => { e.preventDefault(); closeSheet(f.v.value.trim()); });
             b.querySelector('[data-x]').addEventListener('click', () => closeSheet(null)); });
  }

  // ── Commands (single command layer) ───────────────────────
  async function run(commands, { undo = true, btn } = {}) {
    if (!S.name) return;
    const before = JSON.stringify(S.p);
    return guard(async () => {
      const j = await api('edit', { project: S.name, commands }, true);
      if (undo) { S.undo.push(before); if (S.undo.length > 60) S.undo.shift(); S.redo = []; }
      apply(j);
      return j.results;
    }, btn);
  }
  const cmd = (command, args = {}, opt) => run([{ command, args }], opt).then(r => r && r[0]);
  async function undoRedo(fromStack, toStack, label) {
    const prev = fromStack.pop(); if (!prev) return;
    const now = JSON.stringify(S.p);
    await guard(async () => { apply(await api('write_project', { project: S.name, data: JSON.parse(prev) }, true)); toStack.push(now); toast(label, 'info', 1200); });
    syncHeader();
  }

  // ── Projects ──────────────────────────────────────────────
  async function loadProjects(select) {
    const j = await api('list_projects');
    S.projects = j.projects; S.cat = j.catalog;
    const want = select || decodeURIComponent(location.hash.slice(1)) || (j.projects[0] && j.projects[0].name);
    if (want && j.projects.some(p => p.name === want)) await openProject(want);
    else { S.name = null; S.p = null; renderAll(); if (!j.projects.length) newProject(); }
  }
  async function openProject(name) {
    pause();
    S.name = name; S.undo = []; S.redo = []; S.sel = null; S.t = 0; S.markA = S.markB = null; S.pps = null; S.pick = null;
    history.replaceState(null, '', '#' + name);
    Object.values(audioEls).forEach(a => a.pause());
    S.loading = true; renderStage();
    await guard(async () => apply(await api('project', { project: name })));
    S.loading = false; renderStage();
  }
  function projectsSheet() {
    const cards = S.projects.map(p => `<div class="ve-proj-card${p.name === S.name ? ' cur' : ''}" data-open="${esc(p.name)}">
      <div class="cv" style="${p.cover && p.cover_kind !== 'audio' ? `background-image:url('api/video.php?${new URLSearchParams({ action: 'thumb', project: p.name, path: p.cover, w: 160 })}')` : ''}"></div>
      <div><b>${esc(p.name)}</b><small>${p.aspect} · ${fmt(p.duration)} · ${p.clips} clips · ${p.final_files} exports</small></div>
      <button class="ve-ib ve-ib-sm" data-more="${esc(p.name)}" aria-label="More">${ic('dots')}</button></div>`).join('');
    sheet(`<h2>Projects</h2><p>${S.projects.length} project${S.projects.length === 1 ? '' : 's'}</p>
      <button class="ve-btn ve-btn-primary ve-btn-block" data-new style="margin-bottom:12px">${ic('plus')} New project</button>
      <div class="ve-list">${cards || '<div class="ve-empty-note">No projects yet</div>'}</div>`, b => b.addEventListener('click', async e => {
        const more = e.target.closest('[data-more]'), open = e.target.closest('[data-open]');
        if (e.target.closest('[data-new]')) { closeSheet(); newProject(); }
        else if (more) { e.stopPropagation(); closeSheet(); projectMenu(more.dataset.more); }
        else if (open) { closeSheet(); if (open.dataset.open !== S.name) openProject(open.dataset.open); }
      }));
  }
  async function projectMenu(name) {
    const a = await sheet(`<h2>${esc(name)}</h2><p>Project actions</p><div class="ve-acts">
      <button class="ve-act" data-a="dup">${ic('copy')} Duplicate (e.g. for another aspect ratio)</button>
      <button class="ve-act danger" data-a="del">${ic('trash')} Delete project…</button></div>`,
      b => b.addEventListener('click', e => { const x = e.target.closest('[data-a]'); if (x) closeSheet(x.dataset.a); }));
    if (a === 'dup') {
      const nn = await promptSheet('Duplicate project', 'Name for the copy', 'my-video-16x9', name + '-copy', 'Duplicate');
      if (nn) guard(async () => { await api('duplicate_project', { project: name, new_name: nn.toLowerCase() }, true); toast('Project duplicated'); await loadProjects(nn.toLowerCase()); });
    }
    if (a === 'del') {
      const c = await promptSheet('Delete project', `This permanently deletes "${name}", its uploads and exports. Type the name to confirm.`, name, '', 'Delete forever');
      if (c === name) guard(async () => { await api('delete_project', { project: name, confirm: c }, true); toast('Project deleted'); location.hash = ''; await loadProjects(); });
      else if (c !== null) toast('Name did not match — nothing deleted', 'info');
    }
  }
  async function newProject() {
    let aspect = '9:16';
    const tiles = ['9:16', '4:5', '1:1', '16:9'].map(a => { const [w, h] = a.split(':'); return `<button type="button" class="ve-tile${a === aspect ? ' on' : ''}" data-asp="${a}">
      <span class="ve-aspect" style="height:${Math.round(30 * h / w)}px;max-height:44px;width:${Math.round(Math.min(30, 44 * w / h))}px"></span><b>${a}</b>
      <small>${{ '9:16': 'Reels · TikTok · Shorts', '4:5': 'Instagram feed', '1:1': 'Square post', '16:9': 'YouTube · tutorials' }[a]}</small></button>`; }).join('');
    const name = await sheet(`<h2>New project</h2><p>Pick a format — you can change it later.</p><form>
      <input type="text" name="n" placeholder="project-name" autocomplete="off" style="margin-bottom:12px">
      <div class="ve-grid4" style="margin-bottom:14px">${tiles}</div>
      <button class="ve-btn ve-btn-primary ve-btn-block">${ic('plus')} Create project</button></form>`, b => {
        const f = b.querySelector('form');
        setTimeout(() => f.n.focus(), 60);
        b.querySelectorAll('[data-asp]').forEach(t => t.addEventListener('click', () => { aspect = t.dataset.asp; b.querySelectorAll('[data-asp]').forEach(x => x.classList.toggle('on', x === t)); }));
        f.addEventListener('submit', e => { e.preventDefault(); closeSheet(f.n.value.trim().toLowerCase().replace(/[^a-z0-9-]+/g, '-').replace(/^-+|-+$/g, '')); });
      });
    if (!name) return;
    await guard(async () => { await api('create_project', { name, aspect }, true); toast('Project created'); await loadProjects(name); setTab('media'); });
  }

  function apply(j) {
    S.p = j.project; S.total = j.duration; S.files = j.files; S.media = j.media || {};
    mergeJobs(j.jobs || []);
    S.fileIndex = Object.fromEntries([...S.files.raw, ...S.files.final].map(f => [f.path, f]));
    if (S.sel && !findItem(S.sel.id)) S.sel = null;
    S.t = Math.min(S.t, Math.max(0, S.total - 0.01));
    vid.dataset.clip = '';
    const pr = S.projects.find(p => p.name === S.name);
    if (pr) { pr.duration = S.total; pr.aspect = S.p.aspect; pr.clips = S.p.clips.length; pr.final_files = S.files.final.length; }
    renderAll();
    seek(S.t);
    pollJobs();
  }
  function mergeJobs(list) {
    const m = Object.fromEntries(S.jobs.map(j => [j.id, j]));
    list.forEach(j => m[j.id] = Object.assign(m[j.id] || {}, j));
    S.jobs = Object.values(m).sort((a, b) => b.id.localeCompare(a.id)).slice(0, 12);
  }
  function findItem(id) {
    if (!S.p) return null;
    for (const col of ['clips', 'overlays', 'zooms', 'highlights', 'blurs', 'captions', 'audio']) {
      const it = S.p[col].find(x => x.id === id); if (it) return { col, it };
    }
    return null;
  }

  // ── Player ────────────────────────────────────────────────
  function img(path) {
    if (!imgCache[path]) { const im = new Image(); im.onload = () => draw(); im.src = mediaUrl(path); imgCache[path] = im; }
    return imgCache[path];
  }
  function clipUrl(c) { const f = S.fileIndex[c.src]; return mediaUrl(c.src, f && f.has_proxy ? { proxy: 1 } : {}); }
  function frameSrc(c) { return c.type === 'image' ? img(c.src) : (vid.dataset.clip === c.id && vid.readyState >= 2 ? vid : null); }
  function loadVideo(c, srcTime) {
    return new Promise(resolve => {
      const url = clipUrl(c);
      const go = () => {
        vid.dataset.clip = c.id;
        vid.muted = !!c.muted;
        vid.volume = Math.min(1, (c.volume ?? 1) * (S.p.master_volume ?? 1));
        vid.playbackRate = c.speed || 1;
        if (Math.abs(vid.currentTime - srcTime) < 0.02 && vid.readyState >= 2) return resolve();
        const done = () => { vid.removeEventListener('seeked', done); resolve(); };
        vid.addEventListener('seeked', done);
        setTimeout(done, 3000);
        vid.currentTime = srcTime;
      };
      if (vid.dataset.src !== url) { vid.dataset.src = url; vid.src = url; vid.addEventListener('loadeddata', go, { once: true }); vid.load(); }
      else go();
    });
  }
  async function seek(t) {
    if (!S.p) return;
    S.t = Math.max(0, Math.min(t, Math.max(0, S.total - 0.001)));
    $('#serverFrame').hidden = true;
    const at = VPreview.clipAt(S.p, S.t);
    if (at && at.clip.type === 'video') { if (!S.playing) vid.pause(); await loadVideo(at.clip, at.clip.in + (S.t - at.start) * (at.clip.speed || 1)); }
    syncAudio(); draw();
  }
  function play() {
    if (!S.p || !S.p.clips.length) return;
    if (S.t >= S.total - 0.05) S.t = 0;
    Object.values(audioEls).forEach(a => { const pr = a.play(); if (pr) pr.then(() => a.pause()).catch(() => {}); });   // iOS unlock
    S.playing = true; S.played = true; syncPlayIcons();
    const at = VPreview.clipAt(S.p, S.t);
    S.last = performance.now();
    if (at.clip.type === 'video') loadVideo(at.clip, at.clip.in + (S.t - at.start) * (at.clip.speed || 1)).then(() => S.playing && vid.play().catch(() => {}));
    requestAnimationFrame(tick);
  }
  function pause() { S.playing = false; vid.pause(); Object.values(audioEls).forEach(a => a.pause()); syncPlayIcons(); }
  function syncPlayIcons() {
    $('#playBtn').innerHTML = ic(S.playing ? 'pause' : 'play');
    $('#bigPlay').classList.toggle('hide', S.playing || S.played || !S.p || !S.p.clips.length);
  }
  function tick(now) {
    if (!S.playing) return;
    const at = VPreview.clipAt(S.p, S.t), dt = (now - S.last) / 1000; S.last = now;
    if (at.clip.type === 'video') {
      if (vid.dataset.clip === at.clip.id && !vid.seeking && vid.readyState >= 2) {
        S.t = at.start + (vid.currentTime - at.clip.in) / (at.clip.speed || 1);
        if (vid.currentTime >= at.clip.out - 0.03 || vid.ended) next(at.end);
      }
    } else { S.t += dt; if (S.t >= at.end) next(at.end); }
    syncAudio(); draw(); followHead();
    requestAnimationFrame(tick);
  }
  function next(t) {
    if (t >= S.total - 0.02) { pause(); S.t = S.total - 0.001; return; }
    S.t = t + 0.001;
    const nx = VPreview.clipAt(S.p, S.t);
    if (nx.clip.type === 'video') loadVideo(nx.clip, nx.clip.in).then(() => S.playing && vid.play().catch(() => {}));
    else vid.pause();
  }
  function syncAudio() {
    if (!S.p) return;
    for (const a of S.p.audio) {
      let el = audioEls[a.id];
      if (!el || el.dataset.src !== a.src) { el = audioEls[a.id] = new Audio(mediaUrl(a.src)); el.dataset.src = a.src; el.preload = 'auto'; }
      const local = S.t - a.start, on = S.playing && !a.muted && local >= 0 && local < a.out - a.in;
      el.volume = Math.min(1, a.volume * (S.p.master_volume ?? 1));
      if (on) {
        const target = a.in + local;
        if (el.paused) { el.currentTime = target; el.play().catch(() => {}); }
        else if (Math.abs(el.currentTime - target) > 0.3) el.currentTime = target;
      } else if (!el.paused) el.pause();
    }
    for (const id in audioEls) if (!S.p.audio.some(a => a.id === id)) { audioEls[id].pause(); delete audioEls[id]; }
  }

  const PRE_ZOOM = ['highlights', 'blurs', 'zooms'];
  function draw() {
    if (!S.p) return;
    const noZoom = !!(S.sel && PRE_ZOOM.includes(S.sel.col) && !S.playing);
    VPreview.draw(canvas, S.p, S.t, frameSrc, img, { noZoom });
    drawSelection();
    $('#timeLabel').innerHTML = `${fmt(S.t)} <i>/ ${fmt(S.total)}</i>`;
    $('#tlHead').style.left = (S.t * pps()) + 'px';
    const hint = $('#stageHint');
    hint.hidden = !noZoom && !(S.sel && ['overlays'].includes(S.sel.col) && !S.playing);
    hint.innerHTML = `<span>${S.panMode ? 'Tap where the zoom should pan to' : noZoom ? 'Drag on the video to place · zoom shown off while placing' : 'Tap the video to move the text'}</span>`;
  }
  function drawSelection() {
    const s = S.sel && findItem(S.sel.id); if (!s || S.playing || !['overlays', 'zooms', 'highlights', 'blurs'].includes(s.col)) return;
    const [W, H] = VPreview.dims(S.p), k = canvas.width / W, ctx = canvas.getContext('2d'), it = s.it;
    ctx.save(); ctx.setLineDash([7, 5]); ctx.strokeStyle = '#fff'; ctx.lineWidth = 2; ctx.shadowColor = '#000'; ctx.shadowBlur = 4;
    if ('w' in it && 'h' in it) ctx.strokeRect(it.x * W * k, it.y * H * k, it.w * W * k, it.h * H * k);
    else { ctx.beginPath(); ctx.arc(it.x * W * k, it.y * H * k, 12, 0, Math.PI * 2); ctx.stroke(); }
    if (s.col === 'zooms') {
      const cw = W / it.scale * k, ch = H / it.scale * k;
      ctx.strokeRect(it.x * W * k - cw / 2, it.y * H * k - ch / 2, cw, ch);
      if (it.x2 !== undefined) { ctx.beginPath(); ctx.moveTo(it.x * W * k, it.y * H * k); ctx.lineTo(it.x2 * W * k, it.y2 * H * k); ctx.stroke(); }
    }
    ctx.restore();
  }
  function sizeStage() {
    const area = $('#stageArea'), box = $('#stageBox'), [W, H] = S.p ? VPreview.dims(S.p) : [1080, 1920];
    const aw = area.clientWidth, ah = area.clientHeight;
    if (!aw || !ah) return;
    const scale = Math.min(aw / W, ah / H), w = Math.floor(W * scale), h = Math.floor(H * scale);
    box.style.width = w + 'px'; box.style.height = h + 'px';
    const res = Math.min(1, (w * (devicePixelRatio || 1)) / W, 1280 / Math.max(W, H));
    canvas.width = Math.round(W * res); canvas.height = Math.round(H * res);
    draw();
  }

  // ── Canvas placement (drag / tap) ─────────────────────────
  let drag = null;
  const normPt = e => { const r = canvas.getBoundingClientRect(); return [Math.max(0, Math.min(1, (e.clientX - r.left) / r.width)), Math.max(0, Math.min(1, (e.clientY - r.top) / r.height))]; };
  canvas.addEventListener('pointerdown', e => {
    const s = S.sel && findItem(S.sel.id);
    if (!s || !['overlays', 'zooms', 'highlights', 'blurs'].includes(s.col)) { if (S.p && S.p.clips.length) (S.playing ? pause : play)(); return; }
    pause(); canvas.setPointerCapture(e.pointerId);
    drag = { s, a: normPt(e), b: normPt(e), orig: { ...s.it } };
  });
  canvas.addEventListener('pointermove', e => { if (!drag) return; drag.b = normPt(e); previewDrag(); draw(); });
  canvas.addEventListener('pointerup', () => {
    if (!drag) return;
    const { s, orig } = drag; previewDrag(); drag = null;
    const fields = {};
    for (const k of ['x', 'y', 'w', 'h', 'x2', 'y2']) if (s.it[k] !== undefined && s.it[k] !== orig[k]) fields[k] = r3(s.it[k]);
    S.panMode = false;
    if (Object.keys(fields).length) cmd('update', { id: s.it.id, ...fields });
  });
  function previewDrag() {
    const { s, a, b, orig } = drag, it = s.it;
    const moved = Math.hypot(b[0] - a[0], b[1] - a[1]) > 0.015;
    if (s.col === 'zooms' && S.panMode) { it.x2 = b[0]; it.y2 = b[1]; return; }
    if ('w' in it && 'h' in it) {
      if (moved) { it.x = Math.min(a[0], b[0]); it.y = Math.min(a[1], b[1]); it.w = Math.max(0.01, Math.abs(b[0] - a[0])); it.h = Math.max(0.01, Math.abs(b[1] - a[1])); }
      else { it.x = Math.max(0, b[0] - orig.w / 2); it.y = Math.max(0, b[1] - orig.h / 2); }
    } else { it.x = b[0]; it.y = b[1]; }
  }

  // ── Timeline ──────────────────────────────────────────────
  const tlEl = $('#timeline');
  function pps() {
    if (!S.pps) S.pps = Math.max(12, (tlEl.clientWidth - 60) / Math.max(1, S.total || 10));
    return S.pps;
  }
  const FX_COL = { overlays: '#60a5fa', zooms: '#a78bfa', highlights: '#fbbf24', blurs: '#94a3b8', captions: '#34d399', audio: '#f472b6' };
  function renderTimeline() {
    const k = pps(), T = S.total || 0, w = Math.max(tlEl.clientWidth, T * k + 60);
    $('#tlInner').style.width = w + 'px';
    const step = k > 80 ? 0.5 : k > 30 ? 1 : k > 12 ? 5 : 10;
    let r = '';
    for (let t = 0; t <= T + 0.001; t += step) {
      const major = Math.abs(t / (step * 2) - Math.round(t / (step * 2))) < 1e-6;
      r += `<i style="left:${t * k}px;height:${major ? 7 : 4}px"></i>` + (major ? `<span style="left:${t * k}px">${t >= 60 ? fmt(t).replace(/\.\d$/, '') : t.toFixed(t % 1 ? 1 : 0) + 's'}</span>` : '');
    }
    $('#tlRuler').innerHTML = r;
    if (!S.p) { $('#tlClips').innerHTML = $('#tlFx').innerHTML = ''; return; }
    const tl = VPreview.timeline(S.p).items;
    $('#tlClips').innerHTML = tl.map(({ clip: c, start, end }) => `<div class="ve-tl-clip${S.sel && S.sel.id === c.id ? ' sel' : ''}" data-id="${c.id}"
        style="left:${start * k}px;width:${Math.max(4, (end - start) * k - 2)}px;background-image:url('${esc(thumbUrl(c.src, 160))}')">
        ${c.transition && c.transition !== 'none' ? `<span class="tr">${ic('sparkle')}</span>` : ''}${c.speed && c.speed !== 1 ? `<b class="sp">${c.speed}×</b>` : ''}
        <span>${esc(base(c.src))}</span></div>`).join('');
    const rows = [];
    ['overlays', 'captions', 'zooms', 'highlights', 'blurs', 'audio'].forEach((col, row) => {
      for (const it of S.p[col]) {
        const s = it.start, e = col === 'audio' ? it.start + (it.out - it.in) : it.end;
        rows.push(`<div class="ve-tl-bar${S.sel && S.sel.id === it.id ? ' sel' : ''}" data-id="${it.id}" style="left:${s * k}px;width:${Math.max(4, (Math.min(e, T) - s) * k)}px;top:${row * 5.5}px;background:${FX_COL[col]}"></div>`);
      }
    });
    [['A', S.markA], ['B', S.markB]].forEach(([l, m]) => { if (m !== null) rows.push(`<div class="ve-tl-mark" style="left:${m * k}px;top:-50px"><b>${l}</b></div>`); });
    $('#tlFx').innerHTML = rows.join('');
  }
  function followHead() {
    const x = S.t * pps(), vw = tlEl.clientWidth;
    if (x < tlEl.scrollLeft + 20 || x > tlEl.scrollLeft + vw - 60) tlEl.scrollLeft = x - vw * 0.3;
  }
  (function timelineInput() {
    let down = null;
    const tAt = e => { const r = $('#tlInner').getBoundingClientRect(); return Math.max(0, Math.min(S.total, (e.clientX - r.left) / pps())); };
    tlEl.addEventListener('pointerdown', e => {
      if (!S.p) return;
      const onRuler = e.target.closest('#tlRuler');
      down = { x: e.clientX, y: e.clientY, ruler: !!onRuler, moved: false, id: e.pointerId };
      if (onRuler) { tlEl.setPointerCapture(e.pointerId); pause(); seek(tAt(e)); }
    });
    tlEl.addEventListener('pointermove', e => {
      if (!down) return;
      if (Math.abs(e.clientX - down.x) > 6) down.moved = true;
      if (down.ruler) { S.t = tAt(e); draw(); }
    });
    tlEl.addEventListener('pointerup', e => {
      if (!down) return;
      const d = down; down = null;
      if (d.ruler) { seek(tAt(e)); return; }
      if (d.moved) return;   // that was a scroll
      const hit = e.target.closest('[data-id]');
      pause();
      if (hit) { selectItem(hit.dataset.id, true); seek(Math.max(tAt(e), findItem(hit.dataset.id)?.it.start ?? 0)); }
      else seek(tAt(e));
    });
    tlEl.addEventListener('pointercancel', () => { down = null; });
    $('#tlIn').addEventListener('click', () => { S.pps = pps() * 1.6; renderTimeline(); draw(); followHead(); });
    $('#tlOut').addEventListener('click', () => { S.pps = Math.max(4, pps() / 1.6); renderTimeline(); draw(); });
  })();

  // ── Selection & tabs ──────────────────────────────────────
  const TAB_FOR = { clips: 'edit', overlays: 'text', captions: 'text', zooms: 'fx', highlights: 'fx', blurs: 'fx', audio: 'audio' };
  function selectItem(id, switchTab) {
    const s = findItem(id); if (!s) return;
    S.sel = { id, col: s.col }; S.panMode = false;
    if (s.col === 'overlays' && s.it.type === 'image') { if (switchTab) setTab('fx', true); }
    else if (switchTab) setTab(TAB_FOR[s.col], true);
    if (s.it.start !== undefined && s.col !== 'audio' && (S.t < s.it.start || S.t > (s.it.end ?? Infinity))) seek(s.it.start + 0.01);
    renderPanel(); renderTimeline(); draw();
  }
  function setTab(tab, keepSel) {
    S.tab = tab;
    document.querySelectorAll('#dock button').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
    if (!keepSel && S.sel && TAB_FOR[S.sel.col] !== tab) { S.sel = null; S.panMode = false; draw(); renderTimeline(); }
    renderPanel();
    $('#panel').scrollTop = 0;
  }
  $('#dock').addEventListener('click', e => { const b = e.target.closest('[data-tab]'); if (b) setTab(b.dataset.tab); });

  // ── Controls (inspector building blocks) ──────────────────
  const COLORS = ['#ffffff', '#111111', '#ffe14d', '#ff5a36', '#f43f5e', '#ec4899', '#8b5cf6', '#38bdf8', '#22c55e'];
  const BGS = ['', '#000000b3', '#ffffffee', '#ff5a36ee', '#8b5cf6ee', '#22c55eee', '#111111ee'];
  // scope: "item:<id>" | "set" | "cs" (caption_style) | "pb" (progress_bar)
  const slider = (scope, k, label, min, max, step, v, unit = '') => `<div class="ve-ctl"><label>${label}<output>${+(+v).toFixed(3)}${unit}</output></label>
    <input type="range" data-s="${scope}" data-k="${k}" data-t="num" data-u="${unit}" min="${min}" max="${max}" step="${step}" value="${v}" style="--p:${((v - min) / (max - min)) * 100}%"></div>`;
  const seg = (scope, k, label, opts, v) => `<div class="ve-ctl">${label ? `<label>${label}</label>` : ''}<div class="ve-seg">${opts.map(o => {
    const [val, lab] = Array.isArray(o) ? o : [o, o];
    return `<button type="button" data-s="${scope}" data-k="${k}" data-v="${esc(JSON.stringify(val))}" class="${JSON.stringify(val) === JSON.stringify(v) ? 'on' : ''}">${esc(lab)}</button>`; }).join('')}</div></div>`;
  const swatch = (scope, k, label, list, v) => `<div class="ve-ctl"><label>${label}</label><div class="ve-sw">${list.map(c =>
    `<button type="button" data-s="${scope}" data-k="${k}" data-v="${esc(JSON.stringify(c))}" class="${c === '' ? 'none' : ''}${c === v ? ' on' : ''}" style="${c ? `background:${c}` : ''}" aria-label="${c || 'none'}"></button>`).join('')}
    <input type="color" data-s="${scope}" data-k="${k}" data-t="str" value="${esc((v || '#ffffff').slice(0, 7))}" aria-label="Custom color"></div></div>`;
  const toggle = (scope, k, label, v) => `<label class="ve-toggle"><span>${label}</span><input type="checkbox" data-s="${scope}" data-k="${k}" data-t="bool" ${v ? 'checked' : ''}><i></i></label>`;
  const textIn = (scope, k, label, v, multi) => `<div class="ve-ctl"><label>${label}</label>${multi
    ? `<textarea data-s="${scope}" data-k="${k}" data-t="str">${esc(v)}</textarea>` : `<input type="text" data-s="${scope}" data-k="${k}" data-t="str" value="${esc(v)}">`}</div>`;
  const timeBtns = id => `<div class="ve-timebtns"><button class="ve-btn" data-do="startHere" data-id="${id}">⇤ Start here</button><button class="ve-btn" data-do="endHere" data-id="${id}">End here ⇥</button></div>`;

  function commit(scope, k, v) {
    if (scope.startsWith('item:')) return cmd('update', { id: scope.slice(5), [k]: v });
    if (scope === 'set') return cmd('set_settings', { [k]: v });
    if (scope === 'cs') return cmd('set_settings', { caption_style: { [k]: v } });
    if (scope === 'pb') return cmd('set_settings', { progress_bar: { [k]: v } });
  }
  function localSet(scope, k, v) {
    if (scope.startsWith('item:')) { const s = findItem(scope.slice(5)); if (s) s.it[k] = v; }
    else if (scope === 'set') S.p[k] = v;
    else if (scope === 'cs') S.p.caption_style[k] = v;
    else if (scope === 'pb') S.p.progress_bar[k] = v;
  }
  const panel = $('#panel');
  panel.addEventListener('input', e => {
    const el = e.target; if (!el.dataset.s || el.type !== 'range') return;
    const v = +el.value; el.style.setProperty('--p', ((v - el.min) / (el.max - el.min)) * 100 + '%');
    el.closest('.ve-ctl').querySelector('output').textContent = +v.toFixed(3) + (el.dataset.u || '');
    localSet(el.dataset.s, el.dataset.k, v); draw();
  });
  panel.addEventListener('change', e => {
    const el = e.target; if (!el.dataset.s) return;
    const v = el.dataset.t === 'num' ? +el.value : el.dataset.t === 'bool' ? el.checked : el.value;
    commit(el.dataset.s, el.dataset.k, v);
  });
  panel.addEventListener('click', e => {
    const b = e.target.closest('button[data-s][data-v]');
    if (b) { commit(b.dataset.s, b.dataset.k, JSON.parse(b.dataset.v)); return; }
    const d = e.target.closest('[data-do]');
    if (d) doAction(d.dataset.do, d, e);
  });

  async function doAction(a, el, e) {
    const id = el.dataset.id, s = id && findItem(id);
    switch (a) {
      case 'upload': $('#fileInput').click(); break;
      case 'importUrl': {
        const url = await promptSheet('Import from link', 'Paste a direct link to a video, image or audio file.', 'https://…/clip.mp4', '', 'Import', 'url');
        if (url) guard(async () => { const j = await api('import_url', { project: S.name, url }, true); apply(j); toast('Imported ' + base(j.imported.path)); });
        break;
      }
      case 'tts': ttsSheet(el); break;
      case 'media': mediaMenu(el.closest('[data-path]').dataset.path); break;
      case 'pickStart': S.pick = []; renderPanel(); toast('Tap media in the order you want them', 'info'); break;
      case 'pickCancel': S.pick = null; renderPanel(); break;
      case 'pickBuild': autoBuild(); break;
      case 'sel': selectItem(id, false); break;
      case 'deselect': S.sel = null; S.panMode = false; renderPanel(); renderTimeline(); draw(); break;
      case 'startHere': cmd('update', { id, start: r3(S.t), end: r3(Math.max(S.t + 0.3, (s.it.end ?? S.t + 2))) }); break;
      case 'endHere': S.t > s.it.start ? cmd('update', { id, end: r3(S.t) }) : toast('The playhead is before the start', 'err'); break;
      case 'remove': cmd('remove', { id }).then(() => { S.sel = null; renderPanel(); }); break;
      case 'split': splitHere(); break;
      case 'markA': S.markA = r3(S.t); renderPanel(); renderTimeline(); break;
      case 'markB': S.markB = r3(S.t); renderPanel(); renderTimeline(); break;
      case 'cutAB': {
        const [a1, b1] = [Math.min(S.markA, S.markB), Math.max(S.markA, S.markB)];
        const r = await cmd('cut', { start: a1, end: b1 }, { btn: el });
        if (r) { S.markA = S.markB = null; seek(a1); toast(`Removed ${r.removed_seconds}s`); }
        break;
      }
      case 'trimIn': case 'trimOut': {
        const it = VPreview.timeline(S.p).items.find(x => x.clip.id === id);
        if (!it || S.t < it.start || S.t > it.end) return toast('Move the playhead inside this clip first', 'err');
        const st = r3(s.it.in + (S.t - it.start) * (s.it.speed || 1));
        cmd('trim', { id, [a === 'trimIn' ? 'in' : 'out']: st });
        break;
      }
      case 'move': { const i = S.p.clips.findIndex(c => c.id === id); cmd('move_clip', { id, index: i + (+el.dataset.dir) }); break; }
      case 'delClip': if (await confirmSheet('Remove clip?', 'The clip is removed from the timeline; later items shift left. The file stays in Media.', 'Remove')) cmd('delete_clip', { id }); break;
      case 'mute': cmd('mute', { id, muted: !s.it.muted }); break;
      case 'allClips': {
        const c = findItem(id).it;
        cmd('style_clips', { transition: c.transition, transition_duration: c.transition_duration, motion: c.motion, fit: c.fit }).then(r => r && toast(`Applied to ${r.styled} clips`));
        break;
      }
      case 'add': addEffect(el.dataset.kind, el); break;
      case 'preset': cmd('apply_caption_preset', { preset: el.dataset.p }).then(r => r && toast('Caption style: ' + el.dataset.p)); break;
      case 'autoCap': {
        const r = await guard(async () => { const j = await api('auto_captions', { project: S.name, preset: S.p.caption_style.mode === 'words' ? null : null }, true); apply(j); return j; }, el);
        if (r) toast(`${r.captions_added} captions added`);
        break;
      }
      case 'pan': S.panMode = !S.panMode; renderPanel(); draw(); break;
      case 'sfx': cmd('add_sfx', { name: el.dataset.n, start: r3(S.t) }).then(r => r && toast(`Added “${el.dataset.n}” at ${fmt(S.t)}`)); break;
      case 'muteAll': cmd('mute', { muted: el.dataset.v === '1' }); break;
      case 'render': startRender(el.dataset.q, el); break;
      case 'cancelJob': guard(async () => { const j = await api('cancel_job', { id }, true); mergeJobs([j.job]); renderPanel(); toast('Cancelling…', 'info'); }); break;
      case 'delFinal':
        if (await confirmSheet('Delete this export?', base(el.dataset.path) + ' will be deleted permanently.'))
          guard(async () => { apply(await api('delete_file', { project: S.name, path: el.dataset.path }, true)); toast('Export deleted'); });
        break;
      case 'newProject': newProject(); break;
      case 'clipSel': selectItem(id, false); seek(VPreview.timeline(S.p).items.find(x => x.clip.id === id).start + 0.01); break;
    }
  }

  // ── Panels ────────────────────────────────────────────────
  function renderAll() { syncHeader(); renderStage(); renderTimeline(); renderPanel(); syncPlayIcons(); }
  function syncHeader() {
    $('#projName').textContent = S.name || 'Projects';
    $('#projMeta').textContent = S.p ? `${S.p.aspect} · ${fmt(S.total)}` : '';
    $('#undoBtn').disabled = !S.undo.length; $('#redoBtn').disabled = !S.redo.length;
    $('#exportBtn').disabled = !S.p || !S.p.clips.length;
    const live = S.jobs.some(j => j.type === 'render' && ['queued', 'running'].includes(j.status));
    const exp = document.querySelector('#dock [data-tab=export]');
    let dot = exp.querySelector('.dot');
    if (live && !dot) { dot = document.createElement('i'); dot.className = 'dot'; exp.append(dot); } else if (!live && dot) dot.remove();
  }
  function renderStage() {
    $('#stageSkel').hidden = !S.loading;
    const empty = !S.loading && (!S.p || !S.p.clips.length);
    $('#emptyHint').hidden = !empty;
    $('#emptyHint').innerHTML = !S.p ? `<b>No project open</b><span>Create one to start editing.</span><button class="ve-btn ve-btn-primary" id="emptyNew">${ic('plus')} New project</button>`
      : `<b>Your timeline is empty</b><span>Upload footage, then tap a file → “Add to timeline”.<br>Or use ✨ Auto-build to make a whole video at once.</span>`;
    const en = $('#emptyNew'); if (en) en.onclick = newProject;
    sizeStage(); syncPlayIcons();
  }
  function renderPanel() {
    if (!S.p) { panel.innerHTML = `<div class="ve-empty-note" style="margin-top:20px">Open or create a project to start.<br><br><button class="ve-btn ve-btn-primary" data-do="newProject">${ic('plus')} New project</button></div>`; return; }
    panel.innerHTML = ({ media: pMedia, edit: pEdit, text: pText, fx: pFx, audio: pAudio, style: pStyle, export: pExport })[S.tab]();
    paintIcons(panel);
    syncHeader();
  }

  // Media
  function pMedia() {
    const used = new Set([...S.p.clips, ...S.p.overlays, ...S.p.audio].map(x => x.src));
    const proc = new Set(S.jobs.filter(j => j.type === 'proxy' && ['queued', 'running'].includes(j.status)).map(j => j.params?.file));
    const files = S.files.raw.filter(f => !/^raw\/sfx-/.test(f.path));
    const up = S.uploads.map(u => `<div class="ve-up${u.state === 'done' ? ' done' : u.state === 'err' ? ' err' : ''}" data-up="${u.id}">
      <div class="ve-up-th" style="${u.thumb ? `background-image:url('${u.thumb}')` : ''}"></div>
      <div class="ve-up-body"><div class="ve-up-name">${esc(u.name)}</div><div class="ve-up-meta">${esc(u.meta)}</div><div class="ve-bar"><i style="width:${u.pct}%"></i></div></div>
      ${u.state === 'up' ? `<button class="ve-ib ve-ib-sm" data-cancel-up="${u.id}" aria-label="Cancel">${ic('x')}</button>` : ''}</div>`).join('');
    const pick = S.pick;
    const grid = files.map(f => {
      const info = S.media[f.path], n = pick ? pick.indexOf(f.path) : -1;
      return `<div class="ve-media${n >= 0 ? ' picked' : ''}" data-path="${esc(f.path)}" data-do="media">
        <div class="ve-media-th" style="${f.kind !== 'audio' ? `background-image:url('${esc(thumbUrl(f.path))}')` : ''}">${f.kind === 'audio' ? ic('audio') : ''}
          <span class="ve-media-kind">${ic(f.kind)}</span>${used.has(f.path) ? '<span class="ve-media-used">IN USE</span>' : ''}
          ${info && info.duration ? `<span class="ve-media-dur">${fmt(info.duration)}</span>` : ''}${n >= 0 ? `<span class="num">${n + 1}</span>` : ''}
          ${proc.has(f.path) ? '<span class="proc"></span>' : ''}</div>
        <div class="ve-media-name">${esc(base(f.path))}<small>${info ? [info.width ? info.width + '×' + info.height : '', bytes(f.size)].filter(Boolean).join(' · ') : bytes(f.size)}</small></div></div>`;
    }).join('');
    return `<div class="ve-drop" id="drop" data-do="upload"><div class="ve-drop-ic">${ic('upload')}</div><div><b>Upload media</b><small>Tap to choose or drop files · video, images, music</small></div></div>
      <div class="ve-row" style="margin-top:8px"><button class="ve-btn" data-do="importUrl">${ic('link')} Import link</button>
        ${pick ? `<button class="ve-btn" data-do="pickCancel">Cancel</button><button class="ve-btn ve-btn-primary" data-do="pickBuild" ${pick.length ? '' : 'disabled'}>${ic('wand')} Build (${pick.length})</button>`
               : `<button class="ve-btn ve-btn-primary" data-do="pickStart" ${files.some(f => f.kind !== 'audio') ? '' : 'disabled'}>${ic('wand')} Auto-build</button>`}</div>
      ${up}
      <div class="ve-sec">Library · ${files.length}</div>
      ${files.length ? `<div class="ve-grid2">${grid}</div>` : '<div class="ve-empty-note">Nothing uploaded yet</div>'}`;
  }
  async function ttsSheet(btn) {
    const voices = Object.entries(S.cat?.voices || {}).map(([k, v]) => `<option value="${k}">${esc(v)}</option>`).join('');
    const v = await sheet(`<h2>AI voice-over</h2><p>Type or paste the script (Bangla or English). It is spoken and added at ${fmt(S.t)}.</p>
      <form><textarea name="t" rows="5" placeholder="এখানে স্ক্রিপ্ট লিখুন…" style="width:100%;margin-bottom:10px"></textarea>
      <select name="v" style="margin-bottom:10px">${voices}</select>
      <label class="ve-muted" style="font-size:12px">Speed <output>0%</output></label><input type="range" name="r" min="-40" max="60" step="5" value="0" style="margin-bottom:12px">
      <div class="ve-row"><button type="button" class="ve-btn" data-x="0">Cancel</button><button class="ve-btn ve-btn-primary">Generate</button></div></form>`,
      b => { const f = b.querySelector('form'); setTimeout(() => f.t.focus(), 50);
             f.r.addEventListener('input', () => f.querySelector('output').textContent = (f.r.value > 0 ? '+' : '') + f.r.value + '%');
             f.addEventListener('submit', e => { e.preventDefault(); if (f.t.value.trim()) closeSheet({ text: f.t.value.trim(), voice: f.v.value, rate: +f.r.value }); });
             b.querySelector('[data-x]').addEventListener('click', () => closeSheet(null)); });
    if (!v) return;
    const r = await guard(async () => { const j = await api('tts', { project: S.name, ...v, start: r3(S.t) }, true); apply(j); return j; }, btn);
    if (r) toast(`Voice added · ${fmt(r.tts.duration)}`);
  }
  async function mediaMenu(path) {
    if (S.pick) {
      const f = S.fileIndex[path];
      if (f.kind === 'audio') return toast('Pick videos or images (music is chosen next)', 'info');
      const i = S.pick.indexOf(path); i >= 0 ? S.pick.splice(i, 1) : S.pick.push(path); renderPanel(); return;
    }
    const f = S.fileIndex[path], info = S.media[path] || {};
    const acts = [];
    if (f.kind !== 'audio') acts.push(['clip', 'clip', 'Add to timeline', 'at the end']);
    if (f.kind === 'image') acts.push(['overlay', 'image', 'Add as overlay', 'logo / sticker at the playhead']);
    if (f.kind !== 'image') acts.push(['audio', 'music', 'Add as audio', 'music or voice-over from the playhead']);
    acts.push(['open', 'link', 'Open original', '']);
    const a = await sheet(`<h2 style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${esc(base(path))}</h2>
      <p>${[f.kind, info.duration ? fmt(info.duration) : '', info.width ? info.width + '×' + info.height : '', bytes(f.size)].filter(Boolean).join(' · ')}</p>
      <div class="ve-acts">${acts.map(([k, i, l, d]) => `<button class="ve-act" data-a="${k}">${ic(i)}<span><b>${l}</b>${d ? `<br><small class="ve-muted">${d}</small>` : ''}</span></button>`).join('')}
      <button class="ve-act danger" data-a="del">${ic('trash')} Delete file</button></div>`,
      b => b.addEventListener('click', e => { const x = e.target.closest('[data-a]'); if (x) closeSheet(x.dataset.a); }));
    if (a === 'clip') { const r = await cmd('add_clip', { src: path }); if (r) { toast('Added to timeline'); S.pps = null; renderTimeline(); seek(VPreview.timeline(S.p).items.find(x => x.clip.id === r.id).start + 0.01); } }
    if (a === 'overlay') { const r = await cmd('add_overlay', { type: 'image', src: path, start: r3(S.t), end: r3(Math.min(S.total || 3, S.t + 3)), x: 0.68, y: 0.06, w: 0.26, anim: 'pop' }); if (r) selectItem(r.id, true); }
    if (a === 'audio') { const r = await cmd('add_audio', { src: path, start: r3(S.t), volume: f.kind === 'audio' ? 0.4 : 1 }); if (r) selectItem(r.id, true); }
    if (a === 'open') window.open(mediaUrl(path), '_blank');
    if (a === 'del') {
      if (await confirmSheet('Delete file?', base(path) + ' will be deleted permanently from this project.'))
        guard(async () => { apply(await api('delete_file', { project: S.name, path }, true)); toast('File deleted'); });
    }
  }
  async function autoBuild() {
    const music = S.files.raw.filter(f => f.kind === 'audio' && !/sfx-/.test(f.path));
    let opt = { transition: 'fade', caption_preset: 'viral', music: music[0]?.path || '' };
    const chips = (k, list) => `<div class="ve-seg" data-k="${k}">${list.map(([v, l]) => `<button type="button" data-v="${esc(v)}" class="${opt[k] === v ? 'on' : ''}">${esc(l)}</button>`).join('')}</div>`;
    const ok = await sheet(`<h2>Auto-build video</h2><p>${S.pick.length} items in order · transitions, motion on images, blurred fill, captions and music are set up for you.</p>
      <div class="ve-ctl"><label>Transition</label>${chips('transition', [['fade', 'Fade'], ['zoom', 'Zoom'], ['slide_left', 'Slide'], ['flash', 'Flash'], ['none', 'Cut']])}</div>
      <div class="ve-ctl"><label>Caption style</label>${chips('caption_preset', [['viral', 'Viral'], ['clean', 'Clean'], ['karaoke', 'Karaoke'], ['subtitle', 'Subtitle']])}</div>
      <div class="ve-ctl"><label>Music</label>${chips('music', [['', 'None'], ...music.map(m => [m.path, base(m.path)])])}</div>
      <label class="ve-toggle"><span>Replace the current timeline</span><input type="checkbox" id="abReplace" checked><i></i></label>
      <button class="ve-btn ve-btn-primary ve-btn-block" data-go style="margin-top:12px">${ic('wand')} Build video</button>`, b => {
        b.addEventListener('click', e => {
          const c = e.target.closest('.ve-seg button');
          if (c) { const k = c.parentElement.dataset.k; opt[k] = c.dataset.v; c.parentElement.querySelectorAll('button').forEach(x => x.classList.toggle('on', x === c)); }
          if (e.target.closest('[data-go]')) closeSheet({ ...opt, replace: b.querySelector('#abReplace').checked });
        });
      });
    if (!ok) return;
    const items = S.pick.map(src => ({ src }));
    const r = await cmd('build_sequence', { items, transition: ok.transition, caption_preset: ok.caption_preset, replace: ok.replace, ...(ok.music ? { music: ok.music } : {}) });
    if (r) { S.pick = null; S.pps = null; toast(`Built ${r.clips} clips · ${fmt(r.duration)}`); renderAll(); seek(0); }
  }

  // Edit (clips)
  function pEdit() {
    const tl = VPreview.timeline(S.p).items;
    const s = S.sel && S.sel.col === 'clips' ? findItem(S.sel.id) : null;
    let insp = '';
    if (s) {
      const c = s.it, sc = 'item:' + c.id, i = S.p.clips.indexOf(c);
      insp = `<div class="ve-insp"><div class="ve-insp-head"><span class="ve-li-ic" style="background-image:url('${esc(thumbUrl(c.src, 120))}')"></span>
        <b>${esc(base(c.src))}</b><button class="ve-ib ve-ib-sm" data-do="deselect" aria-label="Close">${ic('x')}</button></div>
        ${c.type === 'video' ? `<div class="ve-timebtns"><button class="ve-btn" data-do="trimIn" data-id="${c.id}">⇤ Trim start here</button><button class="ve-btn" data-do="trimOut" data-id="${c.id}">Trim end here ⇥</button></div>
          ${seg(sc, 'speed', 'Speed', [[0.5, '0.5×'], [1, '1×'], [1.5, '1.5×'], [2, '2×'], [3, '3×']], c.speed)}`
        : slider(sc, 'duration', 'Duration', 0.5, 15, 0.1, c.duration, 's')}
        ${seg(sc, 'fit', 'Frame fill', [['blur', 'Blur fill'], ['contain', 'Fit'], ['cover', 'Crop fill']], c.fit)}
        ${seg(sc, 'motion', 'Motion (Ken Burns)', [['none', 'None'], ['zoom_in', 'Zoom in'], ['zoom_out', 'Zoom out'], ['pan_left', '← Pan'], ['pan_right', 'Pan →'], ['pan_up', '↑ Pan']], c.motion)}
        ${seg(sc, 'transition', 'Transition in', [['none', 'Cut'], ['fade', 'Fade'], ['zoom', 'Zoom'], ['flash', 'Flash'], ['slide_left', 'Slide ←'], ['slide_up', 'Slide ↑']], c.transition)}
        ${c.transition !== 'none' ? slider(sc, 'transition_duration', 'Transition length', 0.1, 1.5, 0.05, c.transition_duration, 's') : ''}
        ${c.type === 'video' ? slider(sc, 'volume', 'Clip volume', 0, 2, 0.05, c.volume) + toggle(sc, 'muted', 'Mute this clip', c.muted) : ''}
        <div class="ve-row" style="margin-top:10px"><button class="ve-btn" data-do="move" data-dir="-1" data-id="${c.id}" ${i ? '' : 'disabled'}>${ic('left')}</button>
          <button class="ve-btn" data-do="move" data-dir="1" data-id="${c.id}" ${i < S.p.clips.length - 1 ? '' : 'disabled'}>${ic('right')}</button>
          <button class="ve-btn" data-do="allClips" data-id="${c.id}" title="Use this fill, motion and transition on every clip">Apply to all</button>
          <button class="ve-btn ve-btn-danger" data-do="delClip" data-id="${c.id}">${ic('trash')}</button></div></div>`;
    }
    const canCut = S.markA !== null && S.markB !== null && S.markA !== S.markB;
    return `${insp}<div class="ve-h"><h3>Clips</h3><small>${tl.length} · ${fmt(S.total)}</small></div>
      <div class="ve-grid4" style="margin-bottom:6px">
        <button class="ve-tile" data-do="split">${ic('split')}<b>Split</b></button>
        <button class="ve-tile${S.markA !== null ? ' on' : ''}" data-do="markA"><b>A</b><small>${S.markA !== null ? fmt(S.markA) : 'mark start'}</small></button>
        <button class="ve-tile${S.markB !== null ? ' on' : ''}" data-do="markB"><b>B</b><small>${S.markB !== null ? fmt(S.markB) : 'mark end'}</small></button>
        <button class="ve-tile" data-do="cutAB" ${canCut ? '' : 'disabled style="opacity:.4"'}>${ic('trash')}<b>Cut A–B</b></button></div>
      <div class="ve-list">${tl.map(({ clip: c, start, end }, i) => `<div class="ve-li${S.sel && S.sel.id === c.id ? ' sel' : ''}" data-do="clipSel" data-id="${c.id}">
        <span class="ve-li-ic" style="background-image:url('${esc(thumbUrl(c.src, 120))}')"></span>
        <div class="ve-li-main"><div class="ve-li-title">${i + 1}. ${esc(base(c.src))}</div>
        <div class="ve-li-sub">${fmt(start)} – ${fmt(end)}${c.speed && c.speed !== 1 ? ` · ${c.speed}×` : ''}${c.transition !== 'none' ? ' · ' + c.transition.replace('_', ' ') : ''}${c.motion !== 'none' ? ' · ' + c.motion.replace('_', ' ') : ''}${c.muted ? ' · muted' : ''}</div></div></div>`).join('')
        || '<div class="ve-empty-note">No clips yet — add them from Media</div>'}</div>`;
  }
  function splitHere() { cmd('split', { time: r3(S.t) }).then(r => r && toast('Split at ' + fmt(S.t))); }

  // Text
  function pText() {
    const s = S.sel && (S.sel.col === 'captions' || (S.sel.col === 'overlays' && findItem(S.sel.id)?.it.type === 'text')) ? findItem(S.sel.id) : null;
    let insp = '';
    if (s) {
      const it = s.it, sc = 'item:' + it.id;
      insp = `<div class="ve-insp"><div class="ve-insp-head"><span class="ve-li-ic" style="background:${s.col === 'captions' ? '#34d39933' : '#60a5fa33'}">${ic(s.col === 'captions' ? 'caption' : 'text')}</span>
        <b>${s.col === 'captions' ? 'Caption' : 'Text'} · ${fmt(it.start)}–${fmt(it.end)}</b><button class="ve-ib ve-ib-sm" data-do="deselect">${ic('x')}</button></div>
        ${textIn(sc, 'text', 'Text (Bengali, English, emoji 👍)', it.text, true)}${timeBtns(it.id)}
        ${s.col === 'overlays' ? `${seg(sc, 'anim', 'Animation', [['none', 'None'], ['pop', 'Pop'], ['fade', 'Fade'], ['slide_up', 'Slide up'], ['typewriter', 'Typewriter']], it.anim)}
          ${slider(sc, 'size', 'Size', 0.02, 0.15, 0.005, it.size)}${swatch(sc, 'color', 'Text color', COLORS, it.color)}${swatch(sc, 'bg', 'Background', BGS, it.bg)}
          ${it.bg ? '' : toggle(sc, 'stroke', 'Outline', it.stroke)}<p class="ve-small ve-muted">Tip: tap the video to move this text.</p>`
          : '<p class="ve-small ve-muted">Caption look is shared by all captions — change it under “Caption style”.</p>'}
        <button class="ve-btn ve-btn-danger ve-btn-block" data-do="remove" data-id="${it.id}" style="margin-top:8px">${ic('trash')} Delete</button></div>`;
    }
    const cs = S.p.caption_style;
    const presets = Object.entries(S.cat?.caption_presets || {}).map(([k, v]) => `<button class="ve-tile ve-cap-preset${JSON.stringify(v) === JSON.stringify(cs) ? ' on' : ''}" data-do="preset" data-p="${k}">
      <span class="smp" style="color:${v.color};background:${v.bg || 'transparent'};${v.stroke && !v.bg ? 'text-shadow:0 0 2px #000,0 0 2px #000,0 0 3px #000' : ''};${v.uppercase ? 'text-transform:uppercase' : ''}">${k === 'karaoke' ? 'Wow' : 'Aa text'}</span><small>${k}</small></button>`).join('');
    const items = [...S.p.overlays.filter(o => o.type === 'text').map(it => ({ col: 'overlays', it })), ...S.p.captions.map(it => ({ col: 'captions', it }))].sort((a, b) => a.it.start - b.it.start);
    return `${insp}<div class="ve-grid4">
        <button class="ve-tile" data-do="add" data-kind="title">${ic('title')}<b>Title</b></button>
        <button class="ve-tile" data-do="add" data-kind="text">${ic('text')}<b>Text</b></button>
        <button class="ve-tile" data-do="add" data-kind="step">${ic('step')}<b>Step label</b></button>
        <button class="ve-tile" data-do="add" data-kind="caption">${ic('caption')}<b>Caption</b></button></div>
      <button class="ve-btn ve-btn-block" data-do="autoCap" style="margin-top:8px">${ic('mic')} Auto captions from speech (AI)</button>
      <div class="ve-sec">Caption style</div><div class="ve-grid3">${presets}</div>
      ${slider('cs', 'size', 'Caption size', 0.02, 0.12, 0.005, cs.size)}${slider('cs', 'y', 'Caption position (top → bottom)', 0.1, 0.95, 0.01, cs.y)}
      ${seg('cs', 'mode', 'Show', [['line', 'Full line'], ['words', 'Word by word']], cs.mode)}
      ${cs.mode === 'words' ? seg('cs', 'words', 'Words at a time', [1, 2, 3, 4], cs.words) : ''}
      ${seg('cs', 'anim', 'Animation', [['none', 'None'], ['pop', 'Pop'], ['fade', 'Fade'], ['slide_up', 'Slide up']], cs.anim)}
      ${swatch('cs', 'color', 'Caption color', COLORS, cs.color)}${swatch('cs', 'bg', 'Caption background', BGS, cs.bg)}${toggle('cs', 'uppercase', 'UPPERCASE', cs.uppercase)}
      <div class="ve-sec">On the timeline · ${items.length}</div>
      <div class="ve-list">${items.map(({ col, it }) => `<div class="ve-li${S.sel && S.sel.id === it.id ? ' sel' : ''}" data-do="sel" data-id="${it.id}">
        <span class="ve-li-ic" style="background:${col === 'captions' ? '#34d39926' : '#60a5fa26'}">${ic(col === 'captions' ? 'caption' : 'text')}</span>
        <div class="ve-li-main"><div class="ve-li-title">${esc(it.text)}</div><div class="ve-li-sub">${fmt(it.start)} – ${fmt(it.end)}${it.anim && it.anim !== 'none' ? ' · ' + it.anim : ''}</div></div></div>`).join('') || '<div class="ve-empty-note">No text yet</div>'}</div>`;
  }

  // Effects
  const FX_TILES = [['zoom', 'zoom', 'Zoom', 'smooth push-in'], ['box', 'box', 'Box', 'outline a button'], ['ring', 'ring', 'Ring', 'circle highlight'], ['spotlight', 'spot', 'Spotlight', 'dim the rest'],
                    ['ripple', 'ripple', 'Click', 'tap ripple'], ['arrow', 'arrow', 'Arrow', 'point at it'], ['blur', 'blur', 'Blur', 'hide private info']];
  function pFx() {
    const s = S.sel && (['zooms', 'highlights', 'blurs'].includes(S.sel.col) || (S.sel.col === 'overlays' && findItem(S.sel.id)?.it.type === 'image')) ? findItem(S.sel.id) : null;
    let insp = '';
    if (s) {
      const it = s.it, sc = 'item:' + it.id;
      const name = s.col === 'zooms' ? 'Zoom' : s.col === 'blurs' ? 'Blur' : s.col === 'overlays' ? 'Image overlay' : it.type[0].toUpperCase() + it.type.slice(1);
      let body = '';
      if (s.col === 'zooms') body = `${slider(sc, 'scale', 'Zoom amount', 1.1, 4, 0.05, it.scale, '×')}${slider(sc, 'ease', 'Ease in/out', 0, 2, 0.05, it.ease, 's')}
        <button class="ve-btn ve-btn-block${S.panMode ? ' ve-btn-primary' : ''}" data-do="pan">${S.panMode ? 'Now tap the video…' : 'Set pan target (camera moves while zoomed)'}</button>`;
      if (s.col === 'highlights') body = `${seg(sc, 'type', 'Type', [['box', 'Box'], ['ring', 'Ring'], ['spotlight', 'Spotlight'], ['ripple', 'Click'], ['arrow', 'Arrow']], it.type)}
        ${it.type !== 'spotlight' ? swatch(sc, 'color', 'Color', COLORS, it.color) : slider(sc, 'dim', 'Dim', 0.1, 0.95, 0.05, it.dim)}
        ${it.type === 'arrow' ? slider(sc, 'angle', 'Arrow direction', -180, 180, 5, it.angle, '°') : ''}`;
      if (s.col === 'blurs') body = slider(sc, 'strength', 'Blur strength', 2, 80, 1, it.strength);
      if (s.col === 'overlays') body = `${slider(sc, 'w', 'Width', 0.05, 1, 0.01, it.w)}${seg(sc, 'anim', 'Animation', [['none', 'None'], ['pop', 'Pop'], ['fade', 'Fade'], ['slide_up', 'Slide up']], it.anim)}`;
      insp = `<div class="ve-insp"><div class="ve-insp-head"><span class="ve-li-ic" style="background:#a78bfa26">${ic(s.col === 'zooms' ? 'zoom' : s.col === 'blurs' ? 'blur' : s.col === 'overlays' ? 'image' : { box: 'box', ring: 'ring', spotlight: 'spot', ripple: 'ripple', arrow: 'arrow' }[it.type])}</span>
        <b>${name} · ${fmt(it.start)}–${fmt(it.end)}</b><button class="ve-ib ve-ib-sm" data-do="deselect">${ic('x')}</button></div>
        <p class="ve-small ve-muted" style="margin:0 0 6px">${s.col === 'overlays' ? 'Tap the video to place the image (top-left corner).' : 'Drag on the video to draw the area.'}</p>
        ${timeBtns(it.id)}${body}
        <button class="ve-btn ve-btn-danger ve-btn-block" data-do="remove" data-id="${it.id}" style="margin-top:8px">${ic('trash')} Delete</button></div>`;
    }
    const items = [...S.p.zooms.map(it => ({ col: 'zooms', it })), ...S.p.highlights.map(it => ({ col: 'highlights', it })), ...S.p.blurs.map(it => ({ col: 'blurs', it })),
                   ...S.p.overlays.filter(o => o.type === 'image').map(it => ({ col: 'overlays', it }))].sort((a, b) => a.it.start - b.it.start);
    const label = ({ col, it }) => col === 'zooms' ? `Zoom ${it.scale}×` : col === 'blurs' ? 'Blur' : col === 'overlays' ? 'Image · ' + base(it.src) : it.type[0].toUpperCase() + it.type.slice(1);
    return `${insp}<div class="ve-grid4">${FX_TILES.map(([k, i, l, d]) => `<button class="ve-tile" data-do="add" data-kind="${k}">${ic(i)}<b>${l}</b><small>${d}</small></button>`).join('')}</div>
      <div class="ve-sec">On the timeline · ${items.length}</div>
      <div class="ve-list">${items.map(x => `<div class="ve-li${S.sel && S.sel.id === x.it.id ? ' sel' : ''}" data-do="sel" data-id="${x.it.id}">
        <span class="ve-li-ic" style="background:${FX_COL[x.col]}26">${ic(x.col === 'zooms' ? 'zoom' : x.col === 'blurs' ? 'blur' : x.col === 'overlays' ? 'image' : 'sparkle')}</span>
        <div class="ve-li-main"><div class="ve-li-title">${esc(label(x))}</div><div class="ve-li-sub">${fmt(x.it.start)} – ${fmt(x.it.end)}</div></div></div>`).join('') || '<div class="ve-empty-note">Add a zoom, highlight or blur at the playhead</div>'}</div>`;
  }
  async function addEffect(kind, btn) {
    const t = r3(S.t), end = r3(Math.min(Math.max(t + 0.5, S.total), t + (kind === 'title' ? 2.5 : 3)));
    const w = { start: t, end };
    const map = {
      title: ['add_overlay', { type: 'text', text: 'Your hook here', x: 0.5, y: 0.2, size: 0.075, color: '#ffffff', bg: '', stroke: true, anim: 'pop' }],
      text: ['add_overlay', { type: 'text', text: 'Text', x: 0.5, y: 0.5, size: 0.055, color: '#ffffff', bg: '#000000b3', anim: 'fade' }],
      step: ['add_overlay', { type: 'text', text: 'STEP 1', x: 0.82, y: 0.08, size: 0.03, color: '#ffffff', bg: '#8b5cf6ee', anim: 'pop' }],
      caption: ['add_caption', { text: 'Caption' }],
      zoom: ['add_zoom', { x: 0.5, y: 0.5, scale: 1.6, ease: 0.4 }],
      blur: ['add_blur', { x: 0.3, y: 0.45, w: 0.4, h: 0.08 }],
    };
    const [c, args] = map[kind] || ['add_highlight', { type: kind, x: 0.4, y: 0.45, w: 0.2, h: 0.08, ...(kind === 'spotlight' ? { dim: 0.6 } : { color: '#ffe14d' }) }];
    const r = await cmd(c, { ...w, ...args }, { btn });
    if (r) { selectItem(r.id, false); toast(kind === 'caption' || ['title', 'text', 'step'].includes(kind) ? 'Added — edit the text below' : 'Added — drag on the video to place it', 'info'); }
  }

  // Audio
  function pAudio() {
    const s = S.sel && S.sel.col === 'audio' ? findItem(S.sel.id) : null;
    let insp = '';
    if (s) {
      const a = s.it, sc = 'item:' + a.id;
      insp = `<div class="ve-insp"><div class="ve-insp-head"><span class="ve-li-ic" style="background:#f472b626">${ic('music')}</span><b>${esc(base(a.src))}</b>
        <button class="ve-ib ve-ib-sm" data-do="deselect">${ic('x')}</button></div>
        ${slider(sc, 'volume', 'Volume', 0, 2, 0.05, a.volume)}${slider(sc, 'start', 'Starts at', 0, Math.max(1, S.total), 0.05, a.start, 's')}
        ${toggle(sc, 'muted', 'Mute', a.muted)}
        <div class="ve-row"><button class="ve-btn" data-do="startHere" data-id="${a.id}">Start at playhead</button><button class="ve-btn ve-btn-danger" data-do="remove" data-id="${a.id}">${ic('trash')} Remove</button></div></div>`;
    }
    const sfx = (S.cat?.sfx || []).map(n => `<button class="ve-tile" data-do="sfx" data-n="${n}" style="min-height:54px"><b>${n}</b></button>`).join('');
    return `${insp}${slider('set', 'master_volume', 'Master volume', 0, 2, 0.05, S.p.master_volume)}
      <div class="ve-row"><button class="ve-btn" data-do="muteAll" data-v="1">${ic('mute')} Mute clips</button><button class="ve-btn" data-do="muteAll" data-v="0">${ic('vol')} Unmute clips</button></div>
      <div class="ve-sec">AI voice-over</div>
      <button class="ve-btn ve-btn-primary" data-do="tts" style="width:100%">${ic('mic')} Text → speech at playhead</button>
      <div class="ve-sec">Sound effects · added at the playhead</div><div class="ve-grid4">${sfx}</div>
      <div class="ve-sec">Tracks · ${S.p.audio.length}</div>
      <div class="ve-list">${S.p.audio.map(a => `<div class="ve-li${S.sel && S.sel.id === a.id ? ' sel' : ''}" data-do="sel" data-id="${a.id}">
        <span class="ve-li-ic" style="background:#f472b626">${ic('music')}</span><div class="ve-li-main"><div class="ve-li-title">${esc(base(a.src))}</div>
        <div class="ve-li-sub">${fmt(a.start)} – ${fmt(a.start + a.out - a.in)} · ${Math.round(a.volume * 100)}%${a.muted ? ' · muted' : ''}</div></div></div>`).join('') || '<div class="ve-empty-note">Add music from Media → “Add as audio”</div>'}</div>`;
  }

  // Style
  function pStyle() {
    const p = S.p, pb = p.progress_bar;
    let snap = '';
    try { const c = document.createElement('canvas'); c.width = 120; c.height = Math.round(120 * canvas.height / canvas.width); c.getContext('2d').drawImage(canvas, 0, 0, c.width, c.height); snap = c.toDataURL('image/jpeg', 0.7); } catch (e) { /* tainted */ }
    const looks = (S.cat?.filters || ['none']).map(f => `<button type="button" class="ve-tile${p.filter === f ? ' on' : ''}" data-s="set" data-k="filter" data-v='"${f}"' style="padding:6px;min-height:0">
      <span class="ve-look" style="background-image:url('${snap}');filter:${VPreview.LOOK_CSS[f] || 'none'}"></span><small>${f}</small></button>`).join('');
    const asp = ['9:16', '4:5', '1:1', '16:9'].map(a => { const [w, h] = a.split(':'); return `<button type="button" class="ve-tile${p.aspect === a ? ' on' : ''}" data-s="set" data-k="aspect" data-v='"${a}"'>
      <span class="ve-aspect" style="height:${Math.min(40, Math.round(26 * h / w))}px;width:${Math.round(Math.min(26, 40 * w / h))}px"></span><b>${a}</b></button>`; }).join('');
    return `<div class="ve-sec" style="margin-top:0">Format</div><div class="ve-grid4">${asp}</div>
      <div class="ve-sec">Look</div><div class="ve-grid4">${looks}</div>
      <div class="ve-sec">Progress bar</div>${toggle('pb', 'enabled', 'Show a progress bar (keeps viewers watching)', pb.enabled)}
      ${pb.enabled ? `${swatch('pb', 'color', 'Color', COLORS, pb.color)}${seg('pb', 'position', 'Position', [['top', 'Top'], ['bottom', 'Bottom']], pb.position)}${slider('pb', 'height', 'Thickness', 0.003, 0.02, 0.001, pb.height)}` : ''}
      <div class="ve-sec">Output</div>${seg('set', 'resolution', 'Resolution', [[1080, '1080p'], [720, '720p']], p.resolution)}${seg('set', 'fps', 'Frame rate', [24, 25, 30, 60], p.fps)}
      ${swatch('set', 'background', 'Background (behind “Fit” clips)', ['#000000', '#ffffff', '#111827', '#8b5cf6', '#ff5a36'], p.background)}`;
  }

  // Export
  function ring(pct) {
    const r = 27, c = 2 * Math.PI * r;
    return `<div class="ve-ring"><svg viewBox="0 0 64 64"><defs><linearGradient id="vegrad" x1="0" x2="1"><stop offset="0" stop-color="#8b5cf6"/><stop offset="1" stop-color="#ec4899"/></linearGradient></defs>
      <circle class="bg" cx="32" cy="32" r="${r}"/><circle class="fg" cx="32" cy="32" r="${r}" stroke-dasharray="${c}" stroke-dashoffset="${c * (1 - pct / 100)}"/></svg><span>${Math.round(pct)}%</span></div>`;
  }
  function pExport() {
    const jobs = S.jobs.filter(j => j.type === 'render' && j.project === S.name);
    const live = jobs.filter(j => ['queued', 'running'].includes(j.status));
    const recent = jobs.filter(j => ['error', 'cancelled'].includes(j.status)).slice(0, 1);
    const jobHtml = [...live, ...recent].map(j => `<div class="ve-job">${ring(j.status === 'queued' ? 0 : j.progress)}
      <div class="ve-job-body"><b>${j.status === 'queued' ? 'Waiting in queue…' : j.status === 'running' ? 'Rendering' : j.status === 'cancelled' ? 'Cancelled' : 'Render failed'}
        ${j.params?.quality === 'draft' ? '<span class="ve-badge draft">DRAFT</span>' : '<span class="ve-badge">HD</span>'}</b>
        <small>${j.status === 'running' ? `${esc(j.stage)}${j.eta_seconds ? ` · about ${fmtS(j.eta_seconds)} left` : ''}` : j.error ? esc(j.error.slice(0, 220)) : ''}</small>
        ${['queued', 'running'].includes(j.status) ? `<div class="ve-small ve-muted" style="margin-top:4px">Runs on the server — you can close this page.</div>` : ''}</div>
      ${['queued', 'running'].includes(j.status) ? `<button class="ve-ib ve-ib-sm" data-do="cancelJob" data-id="${j.id}" aria-label="Cancel">${ic('x')}</button>` : ''}</div>`).join('');
    const finals = S.files.final.map(f => `<div class="ve-final"><video controls playsinline preload="none" poster="${esc(thumbUrl(f.path, 640))}" src="${esc(mediaUrl(f.path))}"></video>
      <div class="ve-final-meta"><div><b>${esc(base(f.path))} ${/-draft\.mp4$/.test(f.path) ? '<span class="ve-badge draft">DRAFT</span>' : ''}</b><small>${bytes(f.size)} · ${new Date(f.modified).toLocaleString()}</small></div>
      <a class="ve-ib ve-ib-sm" href="${esc(mediaUrl(f.path, { download: 1 }))}" aria-label="Download">${ic('dl')}</a>
      <button class="ve-ib ve-ib-sm" data-do="delFinal" data-path="${esc(f.path)}" aria-label="Delete">${ic('trash')}</button></div></div>`).join('');
    const [W, H] = VPreview.dims(S.p);
    return `<div class="ve-exp-opts">
        <button class="ve-exp-opt" data-do="render" data-q="draft" ${S.p.clips.length ? '' : 'disabled'}>${ic('bolt')}<b>Quick draft</b><small>720p · fastest · to check timing</small></button>
        <button class="ve-exp-opt hd" data-do="render" data-q="final" ${S.p.clips.length ? '' : 'disabled'}>${ic('hd')}<b>Export HD</b><small>${S.p.resolution === 1080 ? `${W}×${H}` : '720p'} · ${S.p.fps} fps · MP4</small></button></div>
      ${jobHtml}<div class="ve-sec">Exports · ${S.files.final.length}</div>
      <div class="ve-list" style="gap:12px">${finals || '<div class="ve-empty-note">Your finished videos appear here</div>'}</div>`;
  }
  async function startRender(q, btn) {
    pause();
    await guard(async () => {
      const j = await api('render', { project: S.name, quality: q }, true);
      mergeJobs([j.job]); setTab('export'); pollJobs();
      toast(q === 'draft' ? 'Draft render started' : 'HD render started — it keeps going if you close the page', 'info', 4000);
    }, btn);
  }
  let pollTimer = null;
  function pollJobs() {
    clearTimeout(pollTimer);
    const live = S.jobs.filter(j => ['queued', 'running'].includes(j.status));
    syncHeader();
    if (!live.length) return;
    pollTimer = setTimeout(async () => {
      const name = S.name; let finished = null, proxyDone = false;
      for (const j of live) {
        try {
          const nj = (await api('job', { id: j.id })).job;
          Object.assign(j, nj);
          if (!['queued', 'running'].includes(nj.status)) { if (nj.type === 'render') finished = nj; else proxyDone = true; }
        } catch (e) { /* keep polling */ }
      }
      if (name !== S.name) return;
      if (finished) {
        if (finished.status === 'done') { toast(`Export ready · ${fmtS(finished.seconds || 0)}`, 'ok', 5000); navigator.vibrate && navigator.vibrate([60, 40, 60]); notify('Your video is ready', base(finished.output)); }
        else if (finished.status === 'error') toast('Render failed: ' + finished.error, 'err');
      }
      if (finished || proxyDone) apply(await api('project', { project: S.name }));
      else { if (S.tab === 'export') renderPanel(); pollJobs(); }
    }, 2500);
  }
  function notify(title, body) {
    if (document.visibilityState === 'visible' || !('Notification' in window)) return;
    if (Notification.permission === 'granted') new Notification(title, { body });
  }

  // ── Upload (resumable, offset-based chunks) ───────────────
  const CHUNK = 8 * 1024 * 1024;
  $('#fileInput').addEventListener('change', e => { const files = [...e.target.files]; e.target.value = ''; queueUploads(files); });
  document.addEventListener('dragover', e => { if (S.tab === 'media') { e.preventDefault(); $('#drop')?.classList.add('over'); } });
  document.addEventListener('dragleave', e => { if (!e.relatedTarget) $('#drop')?.classList.remove('over'); });
  document.addEventListener('drop', e => { if (S.tab !== 'media') return; e.preventDefault(); $('#drop')?.classList.remove('over'); queueUploads([...e.dataTransfer.files]); });
  panel.addEventListener('click', e => { const c = e.target.closest('[data-cancel-up]'); if (c) { const u = S.uploads.find(x => x.id === c.dataset.cancelUp); if (u) u.cancel = true; } });
  let uploading = false;
  function queueUploads(files) {
    if (!S.name) return toast('Create or open a project first', 'err');
    if ('Notification' in window && Notification.permission === 'default') Notification.requestPermission().catch(() => {});
    for (const f of files) {
      const u = { id: Math.random().toString(36).slice(2, 10), file: f, name: f.name, pct: 0, meta: `Waiting · ${bytes(f.size)}`, state: 'wait', thumb: '' };
      if (f.type.startsWith('image/')) u.thumb = URL.createObjectURL(f);
      S.uploads.push(u);
    }
    if (S.tab !== 'media') setTab('media'); else renderPanel();
    if (!uploading) pump();
  }
  function paintUpload(u) {
    const el = panel.querySelector(`[data-up="${u.id}"]`); if (!el) return;
    el.querySelector('.ve-up-meta').textContent = u.meta; el.querySelector('.ve-bar i').style.width = u.pct + '%';
    el.classList.toggle('done', u.state === 'done'); el.classList.toggle('err', u.state === 'err');
  }
  async function pump() {
    uploading = true;
    let u;
    while ((u = S.uploads.find(x => x.state === 'wait'))) {
      u.state = 'up'; renderPanel();
      const f = u.file, uid = u.id + Date.now().toString(36), t0 = performance.now();
      try {
        for (let off = 0; off < f.size || off === 0; off += CHUNK) {
          if (u.cancel) throw new Error('Cancelled');
          const last = off + CHUNK >= f.size;
          const fd = new FormData();
          Object.entries({ project: S.name, name: f.name, size: f.size, offset: off, upload_id: uid, last: last ? 1 : '' }).forEach(([k, v]) => fd.append(k, v));
          fd.append('chunk', f.slice(off, off + CHUNK), 'chunk');
          let j;
          for (let tries = 0; ; tries++) {
            try { j = await api('upload', fd); break; }
            catch (err) { if (tries >= 4 || u.cancel || /not allowed|too large|could not be read/i.test(err.message)) throw err; u.meta = `Connection issue — retrying (${tries + 1})…`; paintUpload(u); await new Promise(r => setTimeout(r, 1500 * (tries + 1))); }
          }
          const done = Math.min(f.size, off + CHUNK), sec = (performance.now() - t0) / 1000, rate = done / Math.max(0.2, sec);
          u.pct = Math.round(done / f.size * 100);
          u.meta = last ? 'Processing…' : `${bytes(done)} of ${bytes(f.size)} · ${bytes(rate)}/s · ${fmtS((f.size - done) / rate)} left`;
          paintUpload(u);
          if (last) { u.state = 'done'; u.pct = 100; u.meta = j.info?.kind === 'video' ? 'Uploaded · preparing preview copy…' : 'Uploaded'; if (j.job) mergeJobs([j.job]); }
          if (last) break;
        }
      } catch (err) {
        u.state = 'err'; u.meta = err.message === 'Cancelled' ? 'Cancelled' : 'Failed: ' + err.message;
        if (err.message !== 'Cancelled') toast(f.name + ': ' + err.message, 'err');
      }
      paintUpload(u);
    }
    uploading = false;
    if (S.name) await guard(async () => apply(await api('project', { project: S.name })));
    setTimeout(() => { S.uploads = S.uploads.filter(x => x.state === 'up' || x.state === 'wait'); if (S.tab === 'media') renderPanel(); }, 4000);
  }

  // ── Global controls ───────────────────────────────────────
  $('#playBtn').addEventListener('click', () => S.playing ? pause() : play());
  $('#bigPlay').addEventListener('click', e => { e.stopPropagation(); play(); });
  $('#splitBtn').addEventListener('click', splitHere);
  $('#undoBtn').addEventListener('click', () => undoRedo(S.undo, S.redo, 'Undone'));
  $('#redoBtn').addEventListener('click', () => undoRedo(S.redo, S.undo, 'Redone'));
  $('#exportBtn').addEventListener('click', () => setTab('export'));
  $('#projBtn').addEventListener('click', projectsSheet);
  $('#exactBtn').addEventListener('click', () => {
    if (!S.p || !S.p.clips.length) return;
    pause();
    const im = $('#serverFrame'), btn = $('#exactBtn'); btn.classList.add('busy'); load(1);
    im.onload = () => { im.hidden = false; btn.classList.remove('busy'); load(-1); toast('Exact server frame — tap it to close', 'info'); };
    im.onerror = () => { btn.classList.remove('busy'); load(-1); toast('Could not render this frame', 'err'); };
    im.src = 'api/video.php?' + new URLSearchParams({ action: 'still', project: S.name, t: S.t.toFixed(3), w: Math.min(1080, canvas.width * 1.5 | 0) });
  });
  $('#serverFrame').addEventListener('click', () => $('#serverFrame').hidden = true);
  vid.addEventListener('seeked', () => { if (!S.playing) draw(); });
  vid.addEventListener('loadeddata', () => { if (!S.playing) draw(); });
  addEventListener('resize', () => { S.pps = null; sizeStage(); renderTimeline(); });
  addEventListener('keydown', e => {
    if (/INPUT|TEXTAREA|SELECT/.test(e.target.tagName) || !$('#sheet').hidden) return;
    const mod = e.ctrlKey || e.metaKey;
    if (e.code === 'Space') { e.preventDefault(); S.playing ? pause() : play(); }
    else if (mod && e.key.toLowerCase() === 'z') { e.preventDefault(); e.shiftKey ? undoRedo(S.redo, S.undo, 'Redone') : undoRedo(S.undo, S.redo, 'Undone'); }
    else if (e.key === 's' && !mod) splitHere();
    else if ((e.key === 'Delete' || e.key === 'Backspace') && S.sel) { e.preventDefault(); S.sel.col === 'clips' ? cmd('delete_clip', { id: S.sel.id }) : cmd('remove', { id: S.sel.id }); }
    else if (e.key === 'ArrowLeft') { pause(); seek(S.t - (e.shiftKey ? 1 : 1 / (S.p?.fps || 30))); }
    else if (e.key === 'ArrowRight') { pause(); seek(S.t + (e.shiftKey ? 1 : 1 / (S.p?.fps || 30))); }
  });
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') pollJobs(); });

  paintIcons();
  document.fonts && document.fonts.ready.then(() => draw());
  renderAll();
  loadProjects().catch(e => toast(e.message, 'err'));
})();
