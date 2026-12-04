<?php
/*
 * Loads OpenStreetMap roads (fetched by the browser from the Overpass API) into table public.roads,
 * clipped to the LV boundaries. Steps, all POST:
 *   ?step=init     create or empty the roads_import staging table
 *   ?step=add      body: JSON array of {id, highway, name, ref, oneway, maxspeed, lanes, coords:[[lng,lat],...]}
 *   ?step=finish   clip to lv_boundary into public.roads, index it, drop the staging table
 *   ?step=fetch    (GET) download from Overpass on this machine and run all of the above; log in roads_import.log
 * Only answers requests made from this machine.
 */
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
set_time_limit(0);
ob_start(); include(__DIR__ . '/../services/connection.php'); ob_end_clean();
$db = $con->conDB;
function run($db, $label, $sql, $params = null) {
    $t = microtime(true);
    $r = $params === null ? @pg_query($db, $sql) : @pg_query_params($db, $sql, $params);
    if (!$r) { http_response_code(500); exit("FAILED $label: " . pg_last_error($db) . "\n"); }
    printf("ok     %s: %d rows (%.1fs)\n", $label, pg_affected_rows($r), microtime(true) - $t);
    return $r;
}
$step = isset($_GET['step']) ? $_GET['step'] : '';

if ($step === 'fetch') {
    // Download the roads here on this machine from the Overpass API, in 4 pieces, then load them.
    // Progress goes to roads_import.log next to this file.
    ignore_user_abort(true);
    ini_set('memory_limit', '1536M');
    $log = __DIR__ . '/roads_import.log';
    if (empty($_GET['from'])) file_put_contents($log, '');
    $say = function ($m) use ($log) { file_put_contents($log, date('H:i:s') . "  $m\n", FILE_APPEND); };
    if (!function_exists('curl_init')) { $say('FAILED the PHP curl extension is off (php.ini: extension=curl)'); exit; }
    $types = 'motorway|motorway_link|trunk|trunk_link|primary|primary_link|secondary|secondary_link|tertiary|tertiary_link|unclassified|residential|living_street|service|road';
    $S = 2.970; $W = 101.468; $N = 3.202; $E = 101.675; $mLat = ($S + $N) / 2; $mLng = ($W + $E) / 2;
    $boxes = array(array($S, $W, $mLat, $mLng), array($S, $mLng, $mLat, $E), array($mLat, $W, $N, $mLng), array($mLat, $mLng, $N, $E));
    $from = isset($_GET['from']) ? max(0, min(3, (int) $_GET['from'] - 1)) : 0;   // ?from=2 resumes at piece 2
    if ($from === 0) pg_query($db, 'DROP TABLE IF EXISTS public.roads_import');
    pg_query($db, 'CREATE TABLE IF NOT EXISTS public.roads_import (osm_id bigint PRIMARY KEY, highway text, name text, ref text, oneway text, maxspeed text, lanes text, geom geometry(LineString, 4326))');
    $total = 0;
    foreach ($boxes as $i => $b) {
        if ($i < $from) continue;
        $q = '[out:json][timeout:180];way["highway"~"^(' . $types . ')$"](' . implode(',', $b) . ');out tags geom;';
        // the public Overpass servers are often busy: try each mirror, then wait and go round again
        $servers = array('https://overpass-api.de/api/interpreter', 'https://overpass.kumi.systems/api/interpreter', 'https://overpass.private.coffee/api/interpreter');
        $data = null;
        for ($try = 0; $try < 15 && !$data; $try++) {
            $url = $servers[$try % count($servers)];
            if ($try >= count($servers)) sleep(min(60, 10 * ($try - count($servers) + 1)));
            $ch = curl_init($url);
            curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(array('data' => $q)),
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300, CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_USERAGENT => 'Aerosynergy demand point app (one-off road import)'));
            $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
            $d = ($code === 200 && $body !== false) ? json_decode($body, true, 512, JSON_BIGINT_AS_STRING) : null;
            if (isset($d['elements'])) { $data = $d; }
            else {
                $why = ($code === 200 && $body !== false) ? json_last_error_msg() . ', ' . strlen($body) . ' bytes, ends: ' . trim(preg_replace('/\s+/', ' ', substr($body, -300))) : trim(preg_replace('/\s+/', ' ', strip_tags(substr((string) $body, 0, 300))));
                $say('retry  piece ' . ($i + 1) . ': ' . parse_url($url, PHP_URL_HOST) . " answered HTTP $code $err, $why");
            }
            unset($body, $d);
        }
        if (!$data) { $say('FAILED piece ' . ($i + 1) . ': every Overpass server was busy or unreachable, try again later'); exit; }
        pg_query($db, 'BEGIN'); $n = 0;
        foreach ($data['elements'] as $e) {
            if ($e['type'] !== 'way' || empty($e['geometry']) || count($e['geometry']) < 2) continue;
            $t = isset($e['tags']) ? $e['tags'] : array();
            $g = function ($k) use ($t) { return isset($t[$k]) && $t[$k] !== '' ? substr($t[$k], 0, 200) : null; };
            $wkt = 'LINESTRING(' . implode(',', array_map(function ($p) { return $p['lon'] . ' ' . $p['lat']; }, $e['geometry'])) . ')';
            $r = @pg_query_params($db, 'INSERT INTO public.roads_import VALUES ($1, $2, $3, $4, $5, $6, $7, ST_GeomFromText($8, 4326)) ON CONFLICT (osm_id) DO NOTHING',
                array((string) $e['id'], $g('highway'), $g('name'), $g('ref'), $g('oneway'), $g('maxspeed'), $g('lanes'), $wkt));
            if ($r) $n += pg_affected_rows($r);
        }
        pg_query($db, 'COMMIT'); unset($data);
        $total += $n; $say('ok     piece ' . ($i + 1) . "/4: $n new roads");
    }
    $say("ok     downloaded $total roads; clipping to the boundaries");
    $_SERVER['REQUEST_METHOD'] = 'POST'; $step = 'finish';
    ob_start();
    register_shutdown_function(function () use ($log) { if (ob_get_level()) file_put_contents($log, ob_get_clean(), FILE_APPEND); });
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit("use POST\n"); }

if ($step === 'init') {
    run($db, 'staging table', 'DROP TABLE IF EXISTS public.roads_import');
    run($db, 'staging table', 'CREATE TABLE public.roads_import (osm_id bigint PRIMARY KEY, highway text, name text, ref text, oneway text,
                                  maxspeed text, lanes text, geom geometry(LineString, 4326))');
    exit;
}
if ($step === 'add') {
    $ways = json_decode(file_get_contents('php://input'), true);
    if (!is_array($ways)) { http_response_code(400); exit("bad JSON\n"); }
    pg_query($db, 'BEGIN');
    $n = 0;
    foreach ($ways as $w) {
        if (!isset($w['id'], $w['coords']) || count($w['coords']) < 2) continue;
        $wkt = 'LINESTRING(' . implode(',', array_map(function ($c) { return ((float) $c[0]) . ' ' . ((float) $c[1]); }, $w['coords'])) . ')';
        $f = function ($k) use ($w) { return isset($w[$k]) && $w[$k] !== '' ? substr((string) $w[$k], 0, 200) : null; };
        $r = @pg_query_params($db, 'INSERT INTO public.roads_import VALUES ($1, $2, $3, $4, $5, $6, $7, ST_GeomFromText($8, 4326)) ON CONFLICT (osm_id) DO NOTHING',
            array((string) $w['id'], $f('highway'), $f('name'), $f('ref'), $f('oneway'), $f('maxspeed'), $f('lanes'), $wkt));
        if (!$r) { pg_query($db, 'ROLLBACK'); http_response_code(500); exit('FAILED way ' . $w['id'] . ': ' . pg_last_error($db) . "\n"); }
        $n++;
    }
    pg_query($db, 'COMMIT');
    exit("ok     added $n ways\n");
}
if ($step === 'finish') {
    run($db, 'roads table', 'DROP TABLE IF EXISTS public.roads');
    run($db, 'clip roads to the LV boundaries', "
        CREATE TABLE public.roads AS
        WITH area AS (SELECT ST_Union(geom) AS g FROM public.lv_boundary)
        SELECT r.osm_id, r.highway, r.name, r.ref, r.oneway, r.maxspeed, r.lanes,
               ST_Multi(ST_CollectionExtract(CASE WHEN ST_Within(r.geom, area.g) THEN r.geom ELSE ST_Intersection(r.geom, area.g) END, 2))::geometry(MultiLineString, 4326) AS geom
        FROM public.roads_import r, area
        WHERE ST_Intersects(r.geom, area.g)");
    run($db, 'drop empty pieces', 'DELETE FROM public.roads WHERE geom IS NULL OR ST_IsEmpty(geom)');
    run($db, 'primary key', 'ALTER TABLE public.roads ADD PRIMARY KEY (osm_id)');
    run($db, 'spatial index', 'CREATE INDEX roads_geom_idx ON public.roads USING gist (geom)');
    run($db, 'road type index', 'CREATE INDEX roads_highway_idx ON public.roads (highway)');
    run($db, 'note the source', "COMMENT ON TABLE public.roads IS 'Roads from OpenStreetMap (c) OpenStreetMap contributors, ODbL. Loaded ' || now()::date || ' via Overpass API, clipped to lv_boundary.'");
    run($db, 'drop staging table', 'DROP TABLE public.roads_import');
    run($db, 'analyze', 'ANALYZE public.roads');
    $r = pg_query($db, "SELECT highway, count(*), round(sum(ST_Length(geom::geography))/1000) FROM public.roads GROUP BY 1 ORDER BY 3 DESC");
    while ($row = pg_fetch_row($r)) echo str_pad($row[0], 16) . str_pad($row[1], 8, ' ', STR_PAD_LEFT) . ' ways ' . str_pad($row[2], 6, ' ', STR_PAD_LEFT) . " km\n";
    if (isset($log)) { file_put_contents($log, ob_get_clean() . "DONE\n", FILE_APPEND); }
    exit;
}
http_response_code(404); echo "unknown step\n";
