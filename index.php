<?php
// ── Public gallery: only sites the admin switched on ─────────
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/lib/gallery.php';

$sites = [];
foreach (gallery_load() as $name => $g) {
    $name = (string)$name;
    $dir = WEBSITES_DIR . '/' . $name;
    if (empty($g['public']) || !preg_match(NAME_REGEX, $name) || !is_file("$dir/index.html")) continue;
    $meta = is_file("$dir/.hostsw_meta.json") ? (json_decode((string)file_get_contents("$dir/.hostsw_meta.json"), true) ?: []) : [];
    $sites[] = [
        'title' => ($meta['title'] ?? '') ?: $name,
        'desc'  => $meta['description'] ?? '',
        'url'   => BASE_URL . "/websites/$name/",
        'cover' => gallery_cover_url($name),
        'time'  => (int)($meta['deployed_at'] ?? filemtime($dir)),
    ];
}
usort($sites, fn($a, $b) => $b['time'] <=> $a['time']);
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Projects – HostSW</title>
  <meta name="description" content="Websites, apps and games built and hosted on HostSW.">
  <style>
    :root { color-scheme: dark; }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { background: #0d0e14; color: #f1f2f8; font-family: system-ui, -apple-system, 'Noto Sans Bengali', sans-serif; line-height: 1.5; }
    .wrap { max-width: 1120px; margin: 0 auto; padding: 2.5rem 1rem 4rem; }
    header { text-align: center; margin-bottom: 2rem; }
    h1 { font-size: clamp(1.8rem, 6vw, 2.6rem); }
    .sub { color: #9ca3c0; }
    #q { margin-top: 1.25rem; width: min(420px, 100%); padding: .75rem 1rem; border-radius: 12px; border: 1px solid #ffffff1a; background: #1a1c27; color: inherit; font: inherit; }
    .grid { display: grid; gap: 1.25rem; grid-template-columns: repeat(auto-fill, minmax(min(300px, 100%), 1fr)); }
    .card { display: block; background: #1e2030; border: 1px solid #ffffff12; border-radius: 16px; overflow: hidden; color: inherit; text-decoration: none; transition: transform .2s, border-color .2s; }
    .card:hover, .card:focus-visible { transform: translateY(-4px); border-color: #6c63ff; }
    .thumb { position: relative; aspect-ratio: 16 / 10; overflow: hidden; background: linear-gradient(135deg, #2b2d4a, #4b3f8f); display: grid; place-items: center; font-size: 2.5rem; font-weight: 700; }
    .thumb img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; object-position: top; }
    .thumb iframe { position: absolute; top: 0; left: 0; width: 1280px; height: 800px; border: 0; transform-origin: 0 0; pointer-events: none; background: #fff; }
    .info { padding: .9rem 1rem 1.1rem; }
    .info h2 { font-size: 1.05rem; }
    .info p { color: #9ca3c0; font-size: .875rem; }
    .empty { text-align: center; color: #9ca3c0; padding: 3rem 0; }
    [hidden] { display: none !important; }
  </style>
</head>
<body>
<div class="wrap">
  <header>
    <h1>Things I've built</h1>
    <p class="sub"><?= count($sites) ?> <?= count($sites) === 1 ? 'project' : 'projects' ?> · tap one to open it</p>
    <?php if (count($sites) > 6): ?><input type="search" id="q" placeholder="Search projects…" aria-label="Search projects"><?php endif; ?>
  </header>

  <?php if (!$sites): ?>
    <p class="empty">Nothing to show yet.</p>
  <?php else: ?>
  <main class="grid">
    <?php foreach ($sites as $s): ?>
    <a class="card" href="<?= $h($s['url']) ?>" target="_blank" rel="noopener">
      <div class="thumb" <?= $s['cover'] ? '' : 'data-preview="' . $h($s['url']) . '"' ?>>
        <?php if ($s['cover']): ?><img src="<?= $h($s['cover']) ?>" alt="" loading="lazy">
        <?php else: ?><span><?= $h(mb_substr($s['title'], 0, 1)) ?></span><?php endif; ?>
      </div>
      <div class="info">
        <h2><?= $h($s['title']) ?></h2>
        <?php if ($s['desc']): ?><p><?= $h($s['desc']) ?></p><?php endif; ?>
      </div>
    </a>
    <?php endforeach; ?>
  </main>
  <?php endif; ?>
</div>
<script>
// Sites without a cover image get a live mini preview, loaded only while on screen
// (keeps phones from running many games at once).
const fit = (box) => { const f = box.querySelector('iframe'); if (f) f.style.transform = `scale(${box.clientWidth / 1280})`; };
const io = new IntersectionObserver((entries) => entries.forEach(({ target, isIntersecting }) => {
  const frame = target.querySelector('iframe');
  if (isIntersecting && !frame) {
    const f = document.createElement('iframe');
    f.src = target.dataset.preview;
    f.tabIndex = -1;
    f.setAttribute('aria-hidden', 'true');
    f.setAttribute('sandbox', 'allow-scripts allow-same-origin');
    f.setAttribute('scrolling', 'no');
    target.appendChild(f);
    fit(target);
  } else if (!isIntersecting && frame) frame.remove();
}));
document.querySelectorAll('[data-preview]').forEach((el) => io.observe(el));
addEventListener('resize', () => document.querySelectorAll('[data-preview]').forEach(fit));

document.getElementById('q')?.addEventListener('input', (e) => {
  const q = e.target.value.toLowerCase();
  document.querySelectorAll('.card').forEach((c) => c.hidden = !c.textContent.toLowerCase().includes(q));
});
</script>
</body>
</html>
