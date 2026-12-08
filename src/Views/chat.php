<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars(Settings::get('app_name', 'OpenForge')) ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<?php if ($favicon = Settings::get('favicon')): ?><link rel="icon" href="<?= htmlspecialchars($favicon) ?>"><?php endif; ?>
<?php if ($customCss = Settings::get('custom_css')): ?><style><?= $customCss ?></style><?php endif; ?>
</head>
<body class="chat-body<?= Settings::get('theme', 'dark') === 'light' ? ' theme-light' : '' ?>">
<aside class="sidebar" id="sidebar">
  <div class="sidebar-header">
    <?php if ($logo = Settings::get('logo')): ?>
      <img src="<?= htmlspecialchars($logo) ?>" class="sidebar-logo" alt="logo">
    <?php else: ?>
      <span class="sidebar-title"><?= htmlspecialchars(Settings::get('app_name', 'OpenForge')) ?></span>
    <?php endif; ?>
  </div>
  <button class="btn btn-primary btn-block" id="newChatBtn">+ New chat</button>
  <div class="conv-list" id="convList">
    <?php foreach ($conversations as $c): ?>
      <div class="conv-item" data-id="<?= $c['id'] ?>">
        <span class="conv-title"><?= htmlspecialchars($c['title']) ?></span>
        <button class="conv-delete" title="Delete">&times;</button>
      </div>
    <?php endforeach; ?>
  </div>
  <div class="sidebar-footer">
    <div class="user-chip">
      <span><?= htmlspecialchars($user['username']) ?></span>
      <?php if ($user['role'] === 'admin'): ?><a href="/admin" class="btn btn-small">Admin</a><?php endif; ?>
      <a href="/logout" class="btn btn-small">Logout</a>
    </div>
    <div class="token-meter" title="Tokens used">
      <?php $limit = (int)$user['token_limit']; $used = (int)$user['token_used']; ?>
      <?php if ($limit > 0): $pct = min(100, round($used / $limit * 100)); ?>
        <div class="token-bar"><div class="token-fill" style="width:<?= $pct ?>%"></div></div>
        <small class="muted"><?= number_format($used) ?> / <?= number_format($limit) ?> tokens</small>
      <?php else: ?>
        <small class="muted"><?= number_format($used) ?> tokens used (unlimited)</small>
      <?php endif; ?>
    </div>
  </div>
</aside>

<main class="main">
  <header class="topbar">
    <button class="btn btn-small" id="sidebarToggle">☰</button>
    <select id="modelSelect" title="Model">
      <option value=""><?= htmlspecialchars(Settings::get('default_model', 'gpt-4o-mini')) ?> (default)</option>
    </select>
    <div class="tool-toggles" title="Tools">
      <label><input type="checkbox" data-tool="web_search" checked> 🔍 Web</label>
      <label><input type="checkbox" data-tool="generate_image"> 🎨 Image</label>
      <label><input type="checkbox" data-tool="comfyui_workflow"> 🧩 ComfyUI</label>
    </div>
    <label class="stream-toggle"><input type="checkbox" id="streamToggle" checked> Stream</label>
  </header>

  <div class="messages" id="messages">
    <div class="welcome" id="welcome">
      <?php if ($logo = Settings::get('logo')): ?>
        <img src="<?= htmlspecialchars($logo) ?>" class="welcome-logo" alt="">
      <?php endif; ?>
      <h2><?= htmlspecialchars(Settings::get('app_name', 'OpenForge')) ?></h2>
      <p class="muted">How can I help you today?</p>
    </div>
  </div>

  <div class="composer">
    <textarea id="input" placeholder="Message… (Enter to send, Shift+Enter for newline)" rows="1"></textarea>
    <button class="btn btn-primary" id="sendBtn" title="Send">➤</button>
  </div>
</main>

<script>
window.APP = {
  userId: <?= (int)$user['id'] ?>,
  isAdmin: <?= $user['role'] === 'admin' ? 'true' : 'false' ?>,
  thinkingIcon: <?= json_encode(Settings::get('thinking_icon')) ?>,
  providers: <?= json_encode(array_map(fn($p) => [
      'name' => $p['name'], 'base_url' => $p['base_url'], 'models' => $p['models']
  ], $providers ?? [])) ?>
};
</script>
<script src="/assets/js/app.js"></script>
</body>
</html>