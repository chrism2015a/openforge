<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Register — <?= htmlspecialchars(Settings::get('app_name', 'OpenForge')) ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
</head>
<body class="auth-body">
<div class="auth-card">
  <h1>Create account</h1>
  <?php if (!empty($error)): ?><div class="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="post" action="/register">
    <label>Username <input type="text" name="username" required autofocus minlength="3" maxlength="32"></label>
    <label>Email (optional) <input type="email" name="email"></label>
    <label>Password <input type="password" name="password" required minlength="6" autocomplete="new-password"></label>
    <button type="submit" class="btn btn-primary btn-block">Register</button>
  </form>
  <p class="muted center">Already have an account? <a href="/login">Sign in</a></p>
</div>
</body>
</html>