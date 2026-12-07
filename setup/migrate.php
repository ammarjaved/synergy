<?php
/* Runs every .sql file in setup/migrations, in name order (each file is safe to run again). Local requests only. */
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
ob_start(); include(__DIR__ . '/../services/connection.php'); ob_end_clean();
$db = $con->conDB;
$files = glob(__DIR__ . '/migrations/*.sql'); sort($files);
foreach ($files as $f) {
    $r = @pg_query($db, file_get_contents($f));
    echo ($r ? 'ok      ' : 'FAILED  ') . basename($f) . ($r ? '' : ': ' . pg_last_error($db)) . "\n";
    if (!$r) exit;
}
$r = pg_query($db, "SELECT id, user_name, role, active, length(password) > 20 AS hashed FROM public.tbl_users ORDER BY id");
while ($u = pg_fetch_assoc($r)) echo "user    {$u['id']} {$u['user_name']} role={$u['role']} active={$u['active']} hashed={$u['hashed']}\n";
