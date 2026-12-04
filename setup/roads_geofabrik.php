<?php
/*
 * Roads from OpenStreetMap via the Geofabrik extract (more reliable than the public Overpass servers).
 *   1. downloads malaysia-singapore-brunei-latest.osm.pbf into the PHP temp folder (skipped if a fresh copy is there)
 *   2. QGIS's ogr2ogr loads the road lines inside the Petaling Jaya / Shah Alam box into table roads_osm
 *   3. builds public.roads clipped to lv_boundary
 * Progress goes to roads_geofabrik.log next to this file. Only answers requests made from this machine.
 */
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
set_time_limit(0);
ignore_user_abort(true);
ob_start(); include(__DIR__ . '/../services/connection.php'); ob_end_clean();
$db = $con->conDB;
$log = __DIR__ . '/roads_geofabrik.log';
file_put_contents($log, '');
function say($m) { global $log; file_put_contents($log, date('H:i:s') . "  $m\n", FILE_APPEND); }
function sql($db, $label, $q) {
    $t = microtime(true); $r = @pg_query($db, $q);
    if (!$r) { say("FAILED $label: " . pg_last_error($db)); exit; }
    say(sprintf('ok     %s: %d rows (%.0fs)', $label, pg_affected_rows($r), microtime(true) - $t)); return $r;
}

// 1. download
$pbf = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'malaysia-singapore-brunei-latest.osm.pbf';
if (!file_exists($pbf) || filemtime($pbf) < time() - 86400 || filesize($pbf) < 50000000) {
    say('       downloading the Malaysia OpenStreetMap extract from Geofabrik (about 200 MB)');
    $t = microtime(true);
    $fh = fopen($pbf . '.part', 'wb');
    $ch = curl_init('https://download.geofabrik.de/asia/malaysia-singapore-brunei-latest.osm.pbf');
    curl_setopt_array($ch, array(CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 30, CURLOPT_TIMEOUT => 3600,
                                 CURLOPT_USERAGENT => 'Aerosynergy demand point app (one-off road import)'));
    $ok = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch); fclose($fh);
    if (!$ok || $code !== 200) { @unlink($pbf . '.part'); say("FAILED download: HTTP $code $err"); exit; }
    @unlink($pbf); rename($pbf . '.part', $pbf);
    say(sprintf('ok     downloaded %.0f MB (%.0fs)', filesize($pbf) / 1048576, microtime(true) - $t));
} else {
    say(sprintf('ok     using the copy downloaded earlier today (%.0f MB)', filesize($pbf) / 1048576));
}

// 2. ogr2ogr (from QGIS) -> roads_osm
$dirs = array_merge(glob('C:/Program Files/QGIS*/bin') ?: array(), glob('D:/Program Files/QGIS*/bin') ?: array());
if (!$dirs) { say('FAILED QGIS ogr2ogr not found'); exit; }
$bin = end($dirs); $root = dirname($bin);
$env = array('PGPASSWORD' => $con->password, 'SYSTEMROOT' => getenv('SYSTEMROOT'), 'TEMP' => sys_get_temp_dir(), 'TMP' => sys_get_temp_dir(),
             'PATH' => str_replace('/', '\\', $bin) . ';' . getenv('PATH'),
             // QGIS keeps GDAL's data (osmconf.ini for the OSM driver) under apps/gdal
             'GDAL_DATA' => is_dir("$root/apps/gdal/share/gdal") ? "$root/apps/gdal/share/gdal" : "$root/share/gdal",
             'PROJ_LIB' => "$root/share/proj", 'PROJ_DATA' => "$root/share/proj",
             'OSM_USE_CUSTOM_INDEXING' => 'YES', 'OSM_MAX_TMPFILE_SIZE' => '1024');
$types = array('motorway', 'motorway_link', 'trunk', 'trunk_link', 'primary', 'primary_link', 'secondary', 'secondary_link', 'tertiary', 'tertiary_link',
               'unclassified', 'residential', 'living_street', 'service', 'road');
$cmd = array("$bin/ogr2ogr.exe", '-f', 'PostgreSQL',
             'PG:host=' . $con->hostname . ' port=' . $con->port . ' dbname=' . $con->database . ' user=' . $con->username,
             $pbf, 'lines', '-overwrite', '-nln', 'roads_osm', '-nlt', 'LINESTRING', '-lco', 'GEOMETRY_NAME=geom', '-lco', 'SPATIAL_INDEX=NONE',
             '-t_srs', 'EPSG:4326', '-spat', '101.468', '2.970', '101.675', '3.202',
             '-where', "highway IN ('" . implode("','", $types) . "')", '--config', 'PG_USE_COPY', 'YES');
say('       extracting roads with ' . basename($root) . ' ogr2ogr (reads the whole file, a few minutes)');
$t = microtime(true);
$p = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, sys_get_temp_dir(), $env);
$out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); $code = proc_close($p);
$errShort = trim(implode("\n", array_slice(preg_split('/\r?\n/', trim($out . "\n" . $err)), -6)));
if ($code !== 0) { say("FAILED ogr2ogr exit $code: $errShort"); exit; }
say(sprintf('ok     ogr2ogr finished (%.0fs)%s', microtime(true) - $t, $errShort !== '' ? ": $errShort" : ''));

// 3. clip to the boundaries
$tag = function ($k) { return "nullif(substring(r.other_tags from '\"$k\"=>\"([^\"]*)\"'), '')"; };
sql($db, 'drop the old roads table', 'DROP TABLE IF EXISTS public.roads');
sql($db, 'clip roads to the LV boundaries', "
    CREATE TABLE public.roads AS
    WITH area AS (SELECT ST_Union(geom) AS g FROM public.lv_boundary)
    SELECT DISTINCT ON (r.osm_id) r.osm_id::bigint AS osm_id, r.highway, r.name, {$tag('ref')} AS ref, {$tag('oneway')} AS oneway,
           {$tag('maxspeed')} AS maxspeed, {$tag('lanes')} AS lanes,
           ST_Multi(ST_CollectionExtract(CASE WHEN ST_Within(r.geom, area.g) THEN r.geom ELSE ST_Intersection(r.geom, area.g) END, 2))::geometry(MultiLineString, 4326) AS geom
    FROM public.roads_osm r, area
    WHERE ST_Intersects(r.geom, area.g)
    ORDER BY r.osm_id");
sql($db, 'drop empty pieces', 'DELETE FROM public.roads WHERE geom IS NULL OR ST_IsEmpty(geom)');
sql($db, 'primary key', 'ALTER TABLE public.roads ADD PRIMARY KEY (osm_id)');
sql($db, 'spatial index', 'CREATE INDEX roads_geom_idx ON public.roads USING gist (geom)');
sql($db, 'road type index', 'CREATE INDEX roads_highway_idx ON public.roads (highway)');
sql($db, 'note the source', "COMMENT ON TABLE public.roads IS 'Roads from OpenStreetMap (c) OpenStreetMap contributors, ODbL. Geofabrik extract loaded " . date('Y-m-d') . ", clipped to lv_boundary.'");
sql($db, 'drop the staging table', 'DROP TABLE public.roads_osm');
sql($db, 'analyze', 'ANALYZE public.roads');
$r = pg_query($db, "SELECT highway, count(*), round(sum(ST_Length(geom::geography))/1000) FROM public.roads GROUP BY 1 ORDER BY 3 DESC");
$lines = array();
while ($row = pg_fetch_row($r)) $lines[] = str_pad($row[0], 16) . str_pad($row[1], 7, ' ', STR_PAD_LEFT) . ' roads ' . str_pad($row[2], 6, ' ', STR_PAD_LEFT) . ' km';
say("DONE\n" . implode("\n", $lines));
