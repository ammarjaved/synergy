<?php
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
$dirs = glob('C:/Program Files/QGIS*/bin'); $bin = end($dirs); $root = dirname($bin);
$pbf = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'malaysia-singapore-brunei-latest.osm.pbf';
$env = array('SYSTEMROOT' => getenv('SYSTEMROOT'), 'TEMP' => sys_get_temp_dir(), 'TMP' => sys_get_temp_dir(),
             'PATH' => str_replace('/', '\\', $bin) . ';' . str_replace('/', '\\', "$root/apps/qgis/bin") . ';' . getenv('PATH'),
             'GDAL_DATA' => "$root/share/gdal", 'PROJ_LIB' => "$root/share/proj", 'GDAL_DRIVER_PATH' => "$root/apps/gdal/lib/gdalplugins");
function run($cmd, $env) { $p = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, sys_get_temp_dir(), $env);
  $o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); $c = proc_close($p); return "exit $c\n$o"; }
echo "bin=$bin\nshare/gdal exists=" . (is_dir("$root/share/gdal") ? 'y' : 'n') . " osmconf=" . (file_exists("$root/share/gdal/osmconf.ini") ? 'y' : 'n') . "\n";
foreach (glob("$root/apps/gdal*/share/gdal/osmconf.ini") ?: array() as $g) echo "found osmconf: $g\n";
foreach (glob("$root/share/gdal*/osmconf.ini") ?: array() as $g) echo "found osmconf: $g\n";
echo "pbf size=" . filesize($pbf) . "\n";
$v = run(array("$bin/ogrinfo.exe", '--version'), $env); echo $v;
$f = run(array("$bin/ogrinfo.exe", '--formats'), $env); echo "formats exit/lines: " . substr($f, 0, 8) . ' ' . substr_count($f, "\n") . "\n";
foreach (preg_split('/\n/', $f) as $l) if (stripos($l, 'osm') !== false || stripos($l, 'postgres') !== false) echo "  $l\n";
echo substr(run(array("$bin/ogrinfo.exe", '-ro', '-so', $pbf), $env), 0, 1500);
