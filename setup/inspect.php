<?php
// Temporary read-only schema inspector (local requests only). Safe to remove.
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
include(__DIR__.'/../services/connection.php');
$f = rtrim(sys_get_temp_dir(), '/\\') . '/malaysia-singapore-brunei-latest.osm.pbf';
clearstatcache();
$qs = array(
 "NEW" => "SELECT device_no FROM opc_new WHERE source_file IS NOT NULL ORDER BY id LIMIT 1"
);
foreach ($qs as $k => $q) {
  $r = @pg_query($q);
  if (!$r) { echo "$k ERROR ".pg_last_error()."\n"; continue; }
  while ($row = pg_fetch_row($r)) echo "$k ".$row[0]."\n";
}
