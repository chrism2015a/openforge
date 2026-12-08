<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sign in — <?= htmlspecialchars(Settings::get('app_name', 'OpenForge')) ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<?php if ($logo = Settings::get('logo')): ?><link rel="icon" href="<?= htmlspecialchars($logo) ?>"><?php endif; ?>
</head>
<body class="auth-body">
<div class="auth-card">
  <?php if ($logo = Settings::get('logo')): ?>
    <img src="<?= htmlspecialchars($logo) ?>" class="auth-logo" alt="logo">
  <?php else: ?>
    <div class="auth-logo auth-logo-text"><?= htmlspecialchars(Settings::get('app_name', 'OpenForge')) ?></div>
  <?php endif; ?>
  <h1>Sign in</h1>
  <?php if (!empty($error)): ?><div class="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="post" action="/login">
    <label>Username <input type="text" name="username" required autofocus autocomplete="username"></label>
    <label>Password <input type="password" name="password" required autocomplete="current-password"></label>
    <button type="submit" class="btn btn-primary btn-block">Sign in</button>
  </form>
  <p class="muted center">No account? <a href="/register">Register</a></p>
</div>
</body>
</html>