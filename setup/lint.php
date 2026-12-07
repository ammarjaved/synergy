<?php
/* php -l on the app's PHP files. Local requests only. */
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
$root = realpath(__DIR__ . '/..');
$bin = 'D:/xampp/php/php.exe';
foreach (array('index.php', 'dashboard.php', 'users.php', 'partials/page_start.php', 'services/api.php', 'services/tiles.php', 'login/loginform.php', 'login/signup.php') as $f) {
    $p = proc_open(array($bin, '-l', "$root/$f"), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    $o = trim(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2])); proc_close($p);
    echo (strpos($o, 'No syntax errors') !== false ? 'ok      ' : 'ERROR   ') . "$f" . (strpos($o, 'No syntax errors') !== false ? '' : ": $o") . "\n";
}
