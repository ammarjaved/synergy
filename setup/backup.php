<?php
/*
 * Plain-SQL backup of the gis database into ../_backup/, for restoring on an older PostgreSQL (12+)
 * with psql. Only answers requests made from this machine.
 */
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
set_time_limit(0);
ob_start(); include(__DIR__ . '/../services/connection.php'); ob_end_clean();
$bin = 'D:/Program Files/PostgreSQL/18/bin/pg_dump.exe';
if (!file_exists($bin)) exit("FAILED pg_dump.exe not found\n");
$out = realpath(__DIR__ . '/../_backup') . DIRECTORY_SEPARATOR . 'gis_raw.sql';
$env = array('PGPASSWORD' => $con->password, 'SYSTEMROOT' => getenv('SYSTEMROOT'), 'PATH' => getenv('PATH'));
$t = microtime(true);
$p = proc_open(array($bin, '-h', $con->hostname, '-p', $con->port, '-U', $con->username, '-d', $con->database,
                     '--format=plain', '--no-owner', '--no-privileges', '--encoding=UTF8', '--file=' . $out),
               array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
$o = stream_get_contents($pipes[1]); $e = stream_get_contents($pipes[2]); $code = proc_close($p);
printf("%s pg_dump exit %d (%.0fs), %s bytes\n%s%s", $code === 0 ? 'ok' : 'FAILED', $code, microtime(true) - $t,
       file_exists($out) ? number_format(filesize($out)) : '0', $o, $e);
