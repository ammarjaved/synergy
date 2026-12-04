<?php
session_start();
if (isset($_SESSION['logedin'])) { header('Location: ../index.php'); exit; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Create account | Aerosynergy</title>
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
    <h1>Create account</h1>
    <p class="lead">Each account sees and edits its own demand points.</p>
    <form id="signupForm">
      <label class="field"><span>Username</span><input class="input" name="name" autocomplete="username" maxlength="100" required autofocus></label>
      <label class="field"><span>Email (optional)</span><input class="input" type="email" name="email" autocomplete="email" maxlength="100"></label>
      <label class="field"><span>Password</span><input class="input" type="password" name="password" autocomplete="new-password" maxlength="20" required></label>
      <label class="field"><span>Repeat password</span><input class="input" type="password" name="cpassword" autocomplete="new-password" maxlength="20" required></label>
      <div class="auth-error" id="err" role="alert" hidden></div>
      <button class="btn btn-primary" type="submit" id="go">Create account</button>
    </form>
    <p class="alt">Already have an account? <a href="loginform.php">Sign in</a></p>
  </main>
  <?php include(__DIR__ . '/_art.php'); ?>
</div>
<script>
document.getElementById('signupForm').addEventListener('submit', function (e) {
  e.preventDefault();
  var err = document.getElementById('err'), go = document.getElementById('go');
  err.hidden = true; go.disabled = true;
  fetch('../services/api.php?action=signup', { method: 'POST', body: new FormData(this), credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (d) { if (d.ok) { location.href = 'loginform.php'; return; } throw new Error(d.error); })
    .catch(function (x) { err.textContent = x.message || 'Could not reach the server. Try again.'; err.hidden = false; go.disabled = false; });
});
</script>
</body>
</html>
