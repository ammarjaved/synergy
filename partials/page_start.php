<?php
/* Shared start of the Dashboard and Users pages. Set $pageTitle and $page ('dashboard' or 'users') before including. */
session_start();
if (!isset($_SESSION['logedin'])) { header('Location: login/loginform.php'); exit; }
$userName = $_SESSION['logedin'];
$isAdmin = isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
session_write_close();
function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo h($pageTitle); ?> | Aerosynergy</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Barlow:wght@400;500;600&family=Barlow+Semi+Condensed:wght@500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="css/app.css?v=2">
<link rel="stylesheet" href="css/pages.css?v=3">
</head>
<body class="page">
<header class="topbar">
  <a class="topbar-brand" href="index.php"><img src="imgs/logo.png" alt="Aerosynergy Solutions"></a>
  <nav class="topbar-nav" aria-label="Main">
    <a href="index.php">Map</a>
    <a href="dashboard.php"<?php echo $page === 'dashboard' ? ' aria-current="page"' : ''; ?>>Dashboard</a>
    <?php if ($isAdmin): ?><a href="users.php"<?php echo $page === 'users' ? ' aria-current="page"' : ''; ?>>Users</a><?php endif; ?>
  </nav>
  <span class="topbar-user"><?php echo h($userName); ?><?php if ($isAdmin) echo ' <span class="badge">admin</span>'; ?></span>
  <a class="btn" href="services/api.php?action=logout">Sign out</a>
</header>
<main class="page-main">
