<?php
/*
 * JSON API for the Synergy demand point app.
 * Every query is parameterised and every action except login/signup needs a signed-in session.
 * Usage: services/api.php?action=<name>
 */
session_start();
$uid  = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
$user = isset($_SESSION['logedin']) ? $_SESSION['logedin'] : null;
$action = isset($_REQUEST['action']) ? $_REQUEST['action'] : '';

ob_start();
include(__DIR__ . '/connection.php');
ob_end_clean();
$db = $con->conDB;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function out($data, $code = 200) { http_response_code($code); echo json_encode($data); exit; }
function fail($msg, $code = 400) { out(array('ok' => false, 'error' => $msg), $code); }
function p($k, $d = '') { return isset($_REQUEST[$k]) ? trim((string) $_REQUEST[$k]) : $d; }
function q($db, $sql, $params = array()) {
    $r = @pg_query_params($db, $sql, $params);
    if (!$r) { error_log('synergy api: ' . pg_last_error($db)); fail('The database rejected that request.', 500); }
    return $r;
}
function rows($db, $sql, $params = array()) { $r = pg_fetch_all(q($db, $sql, $params)); return $r ? $r : array(); }
function row($db, $sql, $params = array()) { $r = pg_fetch_assoc(q($db, $sql, $params)); return $r ? $r : null; }
function like($s) { return '%' . addcslashes($s, '%_\\') . '%'; }
function split_address($a) {
    // opc_new keeps one address field, e.g. "A-05-17, JALAN CHERAS PRIMA TAMAN CHERAS PRIMA"
    $a = trim(preg_replace('/\s+/', ' ', (string) $a));
    $house = ''; $street = $a;
    if (preg_match('/^([^,]{1,50}),\s*(.+)$/', $a, $m) && preg_match('/\d/', $m[1])) { $house = trim($m[1]); $street = trim($m[2]); }
    return array('house_no' => substr($house, 0, 50), 'street' => substr($street, 0, 100));
}
function num($k) { $v = p($k); if (!is_numeric($v)) fail("Missing or invalid $k."); return (float) $v; }

/* ---------- account ---------- */
if ($action === 'login') {
    $name = p('username'); $pass = isset($_POST['password']) ? (string) $_POST['password'] : '';
    $u = row($db, 'SELECT id, user_name, password FROM public.tbl_users WHERE user_name = $1 LIMIT 1', array($name));
    if (!$u || !hash_equals((string) $u['password'], $pass)) fail('Wrong username or password.', 401);
    session_regenerate_id(true);
    $_SESSION['logedin'] = $u['user_name'];
    $_SESSION['user_id'] = $u['id'];
    out(array('ok' => true));
}
if ($action === 'signup') {
    $name = p('name'); $email = p('email');
    $pass = isset($_POST['password']) ? (string) $_POST['password'] : '';
    $pass2 = isset($_POST['cpassword']) ? (string) $_POST['cpassword'] : '';
    if ($name === '' || $pass === '') fail('Enter a username and a password.');
    if ($pass !== $pass2) fail('The two passwords do not match.');
    if (strlen($pass) > 20) fail('Use a password of 20 characters or fewer.');
    if (row($db, 'SELECT 1 FROM public.tbl_users WHERE user_name = $1', array($name))) fail('That username is already taken.');
    q($db, 'INSERT INTO public.tbl_users (user_name, email, password) VALUES ($1, $2, $3)', array($name, $email === '' ? null : $email, $pass));
    out(array('ok' => true));
}
if ($action === 'logout') {
    $_SESSION = array(); session_destroy();
    header('Location: ../login/loginform.php'); exit;
}

if (!$uid) fail('Your session has ended. Sign in again.', 401);
session_write_close();   // do not hold the session lock while querying

$DP_COLS = "p_id, device_id, status, db_oper, remarks, house_no, str_name, dist_tranx, meter_no, comment,
            ST_X(geom) AS lng, ST_Y(geom) AS lat";

switch ($action) {

/* ---------- demand points ---------- */
case 'points':
    $r = row($db, "SELECT coalesce(json_agg(json_build_object(
              'type', 'Feature', 'id', p_id, 'geometry', ST_AsGeoJSON(geom, 7)::json,
              'properties', json_build_object(
                 'p_id', p_id, 'device_id', device_id, 'status', status, 'db_oper', db_oper, 'remarks', remarks,
                 'house_no', house_no, 'str_name', str_name, 'dist_tranx', dist_tranx, 'meter_no', meter_no,
                 'comment', comment, 'has_meter', coalesce(meter_no, '') <> ''))), '[]'::json) AS f
            FROM public.demand_point WHERE user_id = $1 AND geom IS NOT NULL", array($uid));
    echo '{"type":"FeatureCollection","features":' . $r['f'] . '}'; exit;

case 'point_add':
    $lng = num('lng'); $lat = num('lat');
    if ($lng < -180 || $lng > 180 || $lat < -90 || $lat > 90) fail('That location is outside the map.');
    $line = p('line');
    if ($line !== '') {
        // snap onto the drawn line (closed back to its start, as the original app did)
        $g = json_decode($line, true);
        if (!$g || !isset($g['type']) || $g['type'] !== 'LineString' || count($g['coordinates']) < 2) fail('The snap line is not valid.');
        $s = row($db, "WITH l AS (SELECT ST_SetSRID(ST_GeomFromGeoJSON($1), 4326) AS g)
                       SELECT ST_X(c) AS lng, ST_Y(c) AS lat FROM (
                         SELECT ST_ClosestPoint(ST_AddPoint(l.g, ST_StartPoint(l.g)), ST_SetSRID(ST_MakePoint($2, $3), 4326)) AS c FROM l) t",
                 array(json_encode($g), $lng, $lat));
        $lng = (float) $s['lng']; $lat = (float) $s['lat'];
    }
    pg_query($db, 'BEGIN');
    $r = row($db, "INSERT INTO public.demand_point (geom, user_id) VALUES (ST_SetSRID(ST_MakePoint($1, $2), 4326), $3)
                   RETURNING $DP_COLS", array($lng, $lat, $uid));
    if ((string) $r['device_id'] === '') {
        // The database trigger that numbers new points is switched off here, so take the next
        // Device ID from device_id_tracker ourselves (the row lock keeps numbers unique).
        $t = row($db, "UPDATE public.device_id_tracker SET last_object_count = coalesce(last_object_count, 0) + 1
                       WHERE object_name = 'demand_point' RETURNING device_id_prefix || last_object_count AS device_id");
        if (!$t || (string) $t['device_id'] === '') { pg_query($db, 'ROLLBACK'); fail('No Device ID prefix is set up for demand points (device_id_tracker).', 500); }
        $r = row($db, "UPDATE public.demand_point SET device_id = $1 WHERE p_id = $2 RETURNING $DP_COLS", array($t['device_id'], $r['p_id']));
    }
    pg_query($db, 'COMMIT');
    out(array('ok' => true, 'point' => $r));

case 'point_save':
    $pid = (int) p('p_id');
    $cur = row($db, 'SELECT p_id, device_id FROM public.demand_point WHERE p_id = $1 AND user_id = $2', array($pid, $uid));
    if (!$cur) fail('That demand point no longer exists.', 404);
    $status = p('status'); $dbop = p('db_oper'); $remarks = p('remarks');
    $house = p('house_no'); $street = p('str_name'); $tranx = p('dist_tranx'); $comment = p('comment');
    $meters = array_values(array_filter(array_map('trim', explode(',', p('meter_no'))), 'strlen'));
    $meter = count($meters) ? $meters[0] : '';
    if ($meter !== '' && strlen($meter) < 4) fail('Enter the full meter number (at least 4 characters).');
    foreach (array('status' => array($status, 17), 'DB operation' => array($dbop, 10), 'remarks' => array($remarks, 100),
                   'house no' => array($house, 50), 'street' => array($street, 100), 'distribution transformer' => array($tranx, 20),
                   'meter no' => array($meter, 50), 'comment' => array($comment, 255)) as $label => $v) {
        if (strlen($v[0]) > $v[1]) fail("Shorten the $label to $v[1] characters or fewer.");
    }
    if ($meter !== '' && row($db, 'SELECT 1 FROM public.demand_point WHERE meter_no = $1 AND p_id <> $2 LIMIT 1', array($meter, $pid)))
        fail('Meter ' . $meter . ' is already on another demand point.', 409);

    // meter numbers from an uploaded CSV (first column, first row is a header)
    if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
        $fh = fopen($_FILES['file']['tmp_name'], 'r');
        fgetcsv($fh);
        while (($line = fgetcsv($fh)) !== false) { if (isset($line[0]) && trim($line[0]) !== '') $meters[] = trim($line[0]); }
        fclose($fh);
    }
    $meters = array_values(array_unique($meters));

    // house no / street come from the customer record when the meter is known there
    if ($meter !== '') {
        $c = row($db, 'SELECT address FROM public.opc_new WHERE device_no = $1 LIMIT 1', array($meter));
        if ($c && trim((string) $c['address']) !== '') {
            $sa = split_address($c['address']);
            if ($sa['house_no'] !== '') $house = $sa['house_no'];
            if ($sa['street'] !== '') $street = $sa['street'];
        }
    }
    pg_query($db, 'BEGIN');
    $r = row($db, "UPDATE public.demand_point SET status = $1, db_oper = $2, remarks = $3, house_no = $4, str_name = $5,
                          dist_tranx = $6, meter_no = $7, comment = $8
                   WHERE p_id = $9 AND user_id = $10 RETURNING $DP_COLS",
             array($status, $dbop, $remarks, $house, $street, $tranx, $meter === '' ? null : $meter, $comment, $pid, $uid));
    foreach ($meters as $m) q($db, 'UPDATE public.opc_new SET device_id = $1 WHERE device_no = $2', array($cur['device_id'], $m));
    pg_query($db, 'COMMIT');
    out(array('ok' => true, 'point' => $r, 'linked_meters' => count($meters)));

case 'point_move':
    $lng = num('lng'); $lat = num('lat');
    $r = row($db, "UPDATE public.demand_point SET geom = ST_SetSRID(ST_MakePoint($1, $2), 4326)
                   WHERE p_id = $3 AND user_id = $4 RETURNING $DP_COLS", array($lng, $lat, (int) p('p_id'), $uid));
    if (!$r) fail('That demand point no longer exists.', 404);
    out(array('ok' => true, 'point' => $r));

case 'point_delete':
    $r = row($db, 'DELETE FROM public.demand_point WHERE p_id = $1 AND user_id = $2 RETURNING p_id, device_id', array((int) p('p_id'), $uid));
    if (!$r) fail('That demand point no longer exists.', 404);
    out(array('ok' => true, 'deleted' => $r));

case 'point_find':
    $col = p('by') === 'meter' ? 'meter_no' : 'device_id';
    $r = row($db, "SELECT $DP_COLS FROM public.demand_point WHERE $col = $1 AND user_id = $2 AND geom IS NOT NULL LIMIT 1", array(p('q'), $uid));
    if (!$r) fail('No demand point matches "' . p('q') . '".', 404);
    out(array('ok' => true, 'point' => $r));

case 'meter_check':
    $m = p('meter'); $pid = (int) p('p_id');
    if ($m === '') out(array('ok' => true, 'meter' => '', 'available' => true, 'customer' => null));
    $taken = row($db, 'SELECT device_id FROM public.demand_point WHERE meter_no = $1 AND p_id <> $2 LIMIT 1', array($m, $pid));
    $c = row($db, 'SELECT address FROM public.opc_new WHERE device_no = $1 LIMIT 1', array($m));
    out(array('ok' => true, 'meter' => $m, 'available' => !$taken, 'taken_by' => $taken ? $taken['device_id'] : null,
              'customer' => $c ? split_address($c['address']) : null));

/* ---------- search suggestions ---------- */
case 'suggest':
    $term = p('q'); $by = p('by');
    if (strlen($term) < 2) out(array());
    if ($by === 'customer') {
        // prefix match so the device_no index is used on 3.5M rows
        $r = rows($db, "SELECT DISTINCT device_no AS t FROM public.opc_new WHERE device_no LIKE $1 ORDER BY 1 LIMIT 8",
                  array(addcslashes($term, '%_\\') . '%'));
    } else {
        $col = $by === 'meter' ? 'meter_no' : 'device_id';
        $r = rows($db, "SELECT DISTINCT $col AS t FROM public.demand_point WHERE $col ILIKE $1 AND user_id = $2 ORDER BY 1 LIMIT 8", array(like($term), $uid));
    }
    out(array_map(function ($x) { return $x['t']; }, $r));

/* ---------- customers ---------- */
case 'customer':
    if (p('id') !== '') { $where = 'c.id = $1'; $arg = (int) p('id'); }
    else { $where = 'c.device_no = $1'; $arg = p('q'); }
    $r = row($db, "SELECT (to_jsonb(c) - 'geom')::text AS props, ST_X(c.geom) AS lng, ST_Y(c.geom) AS lat
                   FROM public.opc_new c WHERE $where LIMIT 1", array($arg));
    if (!$r) fail(p('id') !== '' ? 'That customer no longer exists.' : 'No customer has meter "' . p('q') . '".', 404);
    out(array('ok' => true, 'customer' => json_decode($r['props'], true),
              'lng' => $r['lng'] === null ? null : (float) $r['lng'], 'lat' => $r['lat'] === null ? null : (float) $r['lat']));

case 'summary':
    $r = row($db, "SELECT (SELECT count(*) FROM public.demand_point WHERE user_id = $1) AS points,
                          (SELECT count(*) FROM public.demand_point WHERE user_id = $1 AND coalesce(meter_no, '') <> '') AS with_meter,
                          (SELECT greatest(reltuples, 0)::bigint FROM pg_class WHERE oid = 'public.opc_new'::regclass) AS customers,
                          (SELECT count(*) FROM public.lv_boundary) AS boundaries", array($uid));
    out(array('ok' => true) + array_map('intval', $r));
}
fail('Unknown action.', 404);
