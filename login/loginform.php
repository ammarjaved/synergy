<?php
session_start();
if (isset($_SESSION['logedin'])) { header('Location: ../index.php'); exit; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in | Aerosynergy</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Barlow:wght@400;500;600&family=Barlow+Semi+Condensed:wght@500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../css/app.css?v=1">
<link rel="stylesheet" href="../css/auth.css?v=1">
</head>
<body>
<div class="auth">
  <main class="auth-form">
    <img src="../imgs/logo.png" alt="Aerosynergy Solutions">
    <h1>Sign in</h1>
    <p class="lead">Use your Aerosynergy account to open the demand point map.</p>
    <form id="loginForm">
      <label class="field"><span>Username</span><input class="input" name="username" autocomplete="username" required autofocus></label>
      <label class="field"><span>Password</span><input class="input" type="password" name="password" autocomplete="current-password" required></label>
      <div class="auth-error" id="err" role="alert" hidden></div>
      <button class="btn btn-primary" type="submit" id="go">Sign in</button>
    </form>
  </main>
  <?php include(__DIR__ . '/_art.php'); ?>
</div>
<script>
document.getElementById('loginForm').addEventListener('submit', function (e) {
  e.preventDefault();
  var err = document.getElementById('err'), go = document.getElementById('go');
  err.hidden = true; go.disabled = true;
  fetch('../services/api.php?action=login', { method: 'POST', body: new FormData(this), credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (d) { if (d.ok) { location.href = '../index.php'; return; } throw new Error(d.error); })
    .catch(function (x) { err.textContent = x.message || 'Could not reach the server. Try again.'; err.hidden = false; go.disabled = false; });
});
</script>
</body>
</html>
