<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Admin — <?= htmlspecialchars(Settings::get('app_name', 'OpenForge')) ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
</head>
<body class="admin-body">
<header class="admin-header">
  <h1>Admin Panel</h1>
  <a href="/" class="btn">← Back to chat</a>
</header>

<div class="admin-grid">
  <section class="card" id="users">
    <h2>Users</h2>
    <table class="table">
      <tr><th>User</th><th>Role</th><th>Tokens used / limit</th><th>Active</th><th>Actions</th></tr>
      <?php foreach ($users as $u): ?>
      <tr>
        <td><?= htmlspecialchars($u['username']) ?></td>
        <td><?= htmlspecialchars($u['role']) ?></td>
        <td>
          <?= number_format($u['token_used']) ?>
          <form method="post" action="/admin/users/<?= $u['id'] ?>/limit" class="inline-form">
            <input type="number" name="token_limit" value="<?= (int)$u['token_limit'] ?>" min="0" title="Token limit (0 = unlimited)">
            <button class="btn btn-small" type="submit">Set</button>
          </form>
          <small class="muted">(0 = unlimited)</small>
        </td>
        <td><?= $u['active'] ? '✅' : '❌' ?></td>
        <td>
          <?php if ((int)$u['id'] !== 1): ?>
          <form method="post" action="/admin/users/<?= $u['id'] ?>/toggle" class="inline-form"><button class="btn btn-small"><?= $u['active'] ? 'Disable' : 'Enable' ?></button></form>
          <form method="post" action="/admin/users/<?= $u['id'] ?>/delete" class="inline-form" onsubmit="return confirm('Delete user?')"><button class="btn btn-small btn-danger">Delete</button></form>
          <?php else: ?><span class="muted">protected</span><?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
  </section>

  <section class="card" id="settings">
    <h2>General Settings</h2>
    <form method="post" action="/admin/settings" class="form-grid">
      <label>App name <input type="text" name="app_name" value="<?= htmlspecialchars(Settings::get('app_name')) ?>"></label>
      <label>Default model <input type="text" name="default_model" value="<?= htmlspecialchars(Settings::get('default_model')) ?>"></label>
      <label>System prompt <textarea name="system_prompt" rows="2"><?= htmlspecialchars(Settings::get('system_prompt')) ?></textarea></label>
      <label>OpenAI base URL <input type="text" name="openai_base_url" value="<?= htmlspecialchars(Settings::get('openai_base_url', 'https://api.openai.com/v1')) ?>"></label>
      <label>OpenAI API key <input type="password" name="openai_api_key" value="<?= htmlspecialchars(Settings::get('openai_api_key')) ?>"></label>
      <label>SearXNG URL <input type="text" name="searxng_url" value="<?= htmlspecialchars(Settings::get('searxng_url')) ?>" placeholder="http://localhost:8080"></label>
      <label>ComfyUI URL <input type="text" name="comfyui_url" value="<?= htmlspecialchars(Settings::get('comfyui_url')) ?>" placeholder="http://localhost:8188"></label>
      <label class="full">ComfyUI workflow (API-format JSON)
        <textarea name="comfyui_workflow" rows="10" class="mono" placeholder='{"3":{"class_type":"KSampler","inputs":{"text":"{{prompt}}", ...}}}'><?= htmlspecialchars(Settings::get('comfyui_workflow')) ?></textarea>
        <span class="muted">Paste a workflow exported from ComfyUI in <b>API format</b> (Developer mode → Save API format). Supported placeholders: <code>{{prompt}}</code>, <code>{{negative}}</code>, <code>{{width}}</code>, <code>{{height}}</code>, <code>{{steps}}</code>, <code>{{seed}}</code>. If none are present the workflow runs as-is.</span>
      </label>
      <label class="full">Custom CSS <textarea name="custom_css" rows="4" placeholder="Injected into the chat UI"><?= htmlspecialchars(Settings::get('custom_css')) ?></textarea></label>
      <button class="btn btn-primary" type="submit">Save settings</button>
    </form>
  </section>

  <section class="card" id="mcp">
    <h2>MCP Servers</h2>
    <p class="muted">Connect Model Context Protocol servers (Streamable HTTP). Their tools become available in the chat tool toggles as <code>mcp:&lt;serverId&gt;</code>.</p>
    <table class="table" id="mcpTable">
      <tr><th>Name</th><th>URL</th><th>Enabled</th><th>Status</th><th>Actions</th></tr>
      <?php foreach ($mcp_servers ?? [] as $s): ?>
      <tr>
        <td><?= htmlspecialchars($s['name']) ?></td>
        <td class="mono"><?= htmlspecialchars($s['base_url']) ?></td>
        <td><?= $s['enabled'] ? '✅' : '❌' ?></td>
        <td><small><?= htmlspecialchars((string)$s['last_status']) ?></small></td>
        <td>
          <button class="btn btn-small" onclick="testMcpServer(<?= (int)$s['id'] ?>)">Test</button>
          <form method="post" action="/admin/mcp/<?= $s['id'] ?>/toggle" class="inline-form"><button class="btn btn-small"><?= $s['enabled'] ? 'Disable' : 'Enable' ?></button></form>
          <form method="post" action="/admin/mcp/<?= $s['id'] ?>/delete" class="inline-form" onsubmit="return confirm('Delete MCP server?')"><button class="btn btn-small btn-danger">Delete</button></form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    <form class="form-grid" id="mcpForm" onsubmit="return saveMcpServer(event)">
      <label>Name <input type="text" name="name" required placeholder="My MCP server"></label>
      <label>URL <input type="text" name="base_url" required placeholder="http://localhost:3000/mcp"></label>
      <label>API key (optional) <input type="password" name="api_key"></label>
      <button class="btn btn-primary" type="submit">Add server</button>
    </form>
    <div id="mcpResult" class="muted"></div>
  </section>

  <section class="card" id="appearance">
    <h2>Appearance (logo / thinking icon / favicon)</h2>
    <p class="muted">Upload PNG, SVG, WebP or ICO (max 5 MB). The thinking icon is shown while the model is responding.</p>
    <form method="post" action="/admin/upload" enctype="multipart/form-data" class="upload-row">
      <select name="kind">
        <option value="logo">Logo</option>
        <option value="thinking_icon">Thinking icon</option>
        <option value="favicon">Favicon</option>
        <option value="background">Background image</option>
      </select>
      <input type="file" name="asset" accept="image/*" required>
      <button class="btn btn-primary" type="submit">Upload</button>
    </form>
    <div class="asset-preview">
      <?php foreach (['logo' => 'Logo', 'thinking_icon' => 'Thinking icon', 'favicon' => 'Favicon'] as $k => $label): ?>
        <?php if ($path = Settings::get($k)): ?>
        <div><small class="muted"><?= $label ?></small><br><img src="<?= htmlspecialchars($path) ?>" class="preview-img" alt="<?= $label ?>"></div>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="card" id="usage">
    <h2>Token Usage</h2>
    <table class="table">
      <tr><th>User</th><th>Model</th><th>Tokens</th></tr>
      <?php foreach ($usage as $row): ?>
      <tr><td><?= htmlspecialchars($row['username']) ?></td><td><?= htmlspecialchars((string)$row['model']) ?></td><td><?= number_format((int)$row['total']) ?></td></tr>
      <?php endforeach; ?>
    </table>
  </section>
</div>
<script>
async function saveMcpServer(e) {
  e.preventDefault();
  const f = document.getElementById('mcpForm');
  const res = await fetch('/admin/mcp', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(Object.fromEntries(new FormData(f)))
  });
  const data = await res.json();
  document.getElementById('mcpResult').textContent = data.ok ? 'Saved — reloading…' : (data.error || 'Failed');
  if (data.ok) setTimeout(() => location.reload(), 500);
  return false;
}
async function testMcpServer(id) {
  const el = document.getElementById('mcpResult');
  el.textContent = 'Testing…';
  const res = await fetch(`/admin/mcp/${id}/test`, { method: 'POST' });
  const data = await res.json();
  el.textContent = data.ok ? data.status : ('Error: ' + data.error);
  if (data.ok) setTimeout(() => location.reload(), 800);
}
</script>
</body>
</html>