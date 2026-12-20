<?php
require_once __DIR__ . '/config/config.php';
ini_set('session.cookie_httponly', 1);
session_name(SESSION_NAME);
if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['authenticated'])) { header('Location: index.php'); exit; }
$v = 5;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
  <meta name="theme-color" content="#0b0b10">
  <title>Studio – HostSW</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Noto+Sans:wght@700&family=Noto+Sans+Bengali:wght@700&display=swap">
  <link rel="stylesheet" href="assets/css/video-editor.css?v=<?= $v ?>">
</head>
<body class="ve">
<div id="loadbar" class="ve-loadbar"></div>

<header class="ve-top">
  <a href="dashboard.php" class="ve-ib" aria-label="Back to dashboard" data-icon="back"></a>
  <button id="projBtn" class="ve-proj" aria-label="Projects">
    <span class="ve-proj-name" id="projName">Projects</span>
    <span class="ve-proj-meta" id="projMeta"></span>
    <span data-icon="chev"></span>
  </button>
  <span class="ve-spacer"></span>
  <button id="undoBtn" class="ve-ib" title="Undo (Ctrl+Z)" data-icon="undo" disabled></button>
  <button id="redoBtn" class="ve-ib" title="Redo (Ctrl+Shift+Z)" data-icon="redo" disabled></button>
  <button id="exportBtn" class="ve-cta"><span data-icon="export"></span><span>Export</span></button>
</header>

<main class="ve-main">
  <section class="ve-stage">
    <div class="ve-stage-area" id="stageArea">
      <div id="stageBox" class="ve-stage-box">
        <canvas id="preview"></canvas>
        <img id="serverFrame" class="ve-server-frame" alt="" hidden>
        <div id="stageHint" class="ve-stage-hint" hidden></div>
        <div id="stageSkel" class="ve-skel" hidden></div>
        <div id="emptyHint" class="ve-empty" hidden></div>
        <button id="bigPlay" class="ve-bigplay" aria-label="Play" data-icon="play"></button>
      </div>
    </div>
    <div class="ve-transport">
      <button id="playBtn" class="ve-ib ve-ib-solid" aria-label="Play / pause" data-icon="play"></button>
      <span id="timeLabel" class="ve-time">0:00.0 <i>/ 0:00.0</i></span>
      <span class="ve-spacer"></span>
      <button id="splitBtn" class="ve-pill" title="Split at playhead (S)"><span data-icon="split"></span>Split</button>
      <button id="exactBtn" class="ve-pill" title="Show this frame exactly as the server renders it"><span data-icon="target"></span>Exact</button>
    </div>
  </section>

  <section class="ve-tlwrap">
    <div id="timeline" class="ve-timeline">
      <div id="tlInner" class="ve-tl-inner">
        <div id="tlRuler" class="ve-tl-ruler"></div>
        <div id="tlClips" class="ve-tl-clips"></div>
        <div id="tlFx" class="ve-tl-fx"></div>
        <div id="tlHead" class="ve-tl-head"><i></i></div>
      </div>
    </div>
    <div class="ve-tl-zoom">
      <button id="tlOut" class="ve-ib ve-ib-sm" aria-label="Zoom timeline out" data-icon="minus"></button>
      <button id="tlIn" class="ve-ib ve-ib-sm" aria-label="Zoom timeline in" data-icon="plus"></button>
    </div>
  </section>

  <section class="ve-panel" id="panel" aria-live="polite"></section>
</main>

<nav class="ve-dock" id="dock">
  <button data-tab="media" class="active"><span data-icon="media"></span><b>Media</b></button>
  <button data-tab="edit"><span data-icon="scissors"></span><b>Edit</b></button>
  <button data-tab="text"><span data-icon="text"></span><b>Text</b></button>
  <button data-tab="fx"><span data-icon="sparkle"></span><b>Effects</b></button>
  <button data-tab="audio"><span data-icon="music"></span><b>Audio</b></button>
  <button data-tab="style"><span data-icon="palette"></span><b>Style</b></button>
  <button data-tab="export"><span data-icon="export"></span><b>Export</b></button>
</nav>

<div id="sheet" class="ve-sheet" hidden><div class="ve-sheet-card" role="dialog" aria-modal="true"><div class="ve-sheet-grip"></div><div id="sheetBody"></div></div></div>
<div id="toasts" class="ve-toasts"></div>
<input id="fileInput" type="file" multiple accept="video/*,audio/*,image/*" hidden>

<script src="assets/js/video-preview.js?v=<?= $v ?>"></script>
<script src="assets/js/video-editor.js?v=<?= $v ?>"></script>
</body>
</html>
