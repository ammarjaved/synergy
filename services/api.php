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
    $u = row($db, 'SELECT id, user_name, password, role, active FROM public.tbl_users WHERE lower(user_name) = lower($1) LIMIT 1', array($name));
    $stored = $u ? (string) $u['password'] : '';
    $hashed = strpos($stored, '$2y$') === 0 || strpos($stored, '$argon2') === 0;
    $good = $u && ($hashed ? password_verify($pass, $stored) : ($stored !== '' && hash_equals($stored, $pass)));
    if (!$good) fail('Wrong username or password.', 401);
    if ($u['active'] !== 't') fail('This account is switched off. Ask an admin to switch it back on.', 403);
    if (!$hashed || password_needs_rehash($stored, PASSWORD_DEFAULT))   // store old plain-text passwords as hashes from now on
        q($db, 'UPDATE public.tbl_users SET password = $1 WHERE id = $2', array(password_hash($pass, PASSWORD_DEFAULT), $u['id']));
    session_regenerate_id(true);
    $_SESSION['logedin'] = $u['user_name'];
    $_SESSION['user_id'] = $u['id'];
    $_SESSION['role'] = $u['role'];
    out(array('ok' => true));
}
if ($action === 'signup') fail('Accounts are created by an admin. Ask your admin for a login.', 403);
if ($action === 'logout') {
    $_SESSION = array(); session_destroy();
    header('Location: ../login/loginform.php'); exit;
}

if (!$uid) fail('Your session has ended. Sign in again.', 401);
$me = row($db, 'SELECT id, user_name, role, active FROM public.tbl_users WHERE id = $1', array($uid));
if (!$me || $me['active'] !== 't') { $_SESSION = array(); session_destroy(); fail('Your account is switched off. Ask an admin.', 401); }
$_SESSION['role'] = $me['role'];
$isAdmin = $me['role'] === 'admin';
session_write_close();   // do not hold the session lock while querying
function need_admin() { global $isAdmin; if (!$isAdmin) fail('Only an admin can do that.', 403); }
function valid_date($v) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)); }

function may_edit($db, $pid) {
    global $isAdmin, $uid;
    $p = row($db, 'SELECT d.p_id, d.device_id, d.user_id, coalesce(u.user_name, \'an unknown user\') AS owner
                   FROM public.demand_point d LEFT JOIN public.tbl_users u ON u.id = d.user_id WHERE d.p_id = $1', array((int) $pid));
    if (!$p) fail('That demand point no longer exists.', 404);
    if (!$isAdmin && (int) $p['user_id'] !== (int) $uid) fail('This point was added by ' . $p['owner'] . '. Only they or an admin can change it.', 403);
    return $p;
}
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
                 'comment', comment, 'has_meter', coalesce(meter_no, '') <> '',
                 'added_by', coalesce(u.user_name, 'unknown user'),
                 'can_edit', $1::boolean OR d.user_id = $2))), '[]'::json) AS f
            FROM public.demand_point d LEFT JOIN public.tbl_users u ON u.id = d.user_id
            WHERE d.geom IS NOT NULL", array($isAdmin ? 't' : 'f', $uid));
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
    $cur = may_edit($db, $pid);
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
                   WHERE p_id = $9 RETURNING $DP_COLS",
             array($status, $dbop, $remarks, $house, $street, $tranx, $meter === '' ? null : $meter, $comment, $pid));
    foreach ($meters as $m) q($db, 'UPDATE public.opc_new SET device_id = $1 WHERE device_no = $2', array($cur['device_id'], $m));
    pg_query($db, 'COMMIT');
    out(array('ok' => true, 'point' => $r, 'linked_meters' => count($meters)));

case 'point_move':
    $lng = num('lng'); $lat = num('lat');
    $r = row($db, "UPDATE public.demand_point SET geom = ST_SetSRID(ST_MakePoint($1, $2), 4326)
                   WHERE p_id = $3 RETURNING $DP_COLS", array($lng, $lat, may_edit($db, p('p_id'))['p_id']));
    if (!$r) fail('That demand point no longer exists.', 404);
    out(array('ok' => true, 'point' => $r));

case 'point_delete':
    $r = row($db, 'DELETE FROM public.demand_point WHERE p_id = $1 RETURNING p_id, device_id', array(may_edit($db, p('p_id'))['p_id']));
    if (!$r) fail('That demand point no longer exists.', 404);
    out(array('ok' => true, 'deleted' => $r));

case 'point_find':
    $col = p('by') === 'meter' ? 'meter_no' : 'device_id';
    $r = row($db, "SELECT $DP_COLS FROM public.demand_point WHERE $col = $1 AND geom IS NOT NULL LIMIT 1", array(p('q')));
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
        $r = rows($db, "SELECT DISTINCT $col AS t FROM public.demand_point WHERE $col ILIKE $1 ORDER BY 1 LIMIT 8", array(like($term)));
    }
    out(array_map(function ($x) { return $x['t']; }, $r));

/* ---------- customers ---------- */
case 'customer':
    if (p('id') !== '') { $where = 'c.id = $1'; $arg = (int) p('id'); }
    else { $where = 'c.device_no = $1'; $arg = p('q'); }
    $r = row($db, "SELECT (to_jsonb(c) - 'geom' - 'geom_original')::text AS props, ST_X(c.geom) AS lng, ST_Y(c.geom) AS lat,
                          round(ST_Distance(c.geom::geography, c.geom_original::geography)::numeric, 1) AS moved_m
                   FROM public.opc_new c WHERE $where LIMIT 1", array($arg));
    if (!$r) fail(p('id') !== '' ? 'That customer no longer exists.' : 'No customer has meter "' . p('q') . '".', 404);
    out(array('ok' => true, 'customer' => json_decode($r['props'], true),
              'lng' => $r['lng'] === null ? null : (float) $r['lng'], 'lat' => $r['lat'] === null ? null : (float) $r['lat'],
              'moved_m' => $r['moved_m'] === null ? null : (float) $r['moved_m']));

case 'customers_at':
    // several customers can sit on (almost) the same spot: list them so one can be picked
    $ids = array_values(array_filter(array_map('intval', explode(',', p('ids')))));
    if (!$ids || count($ids) > 50) fail('Pick between 1 and 50 customers.');
    out(array('ok' => true, 'customers' => rows($db,
        "SELECT id, device_no, coalesce(customer_name, '') AS customer_name, coalesce(address, '') AS address, device_id, moved_at IS NOT NULL AS moved
         FROM public.opc_new WHERE id = ANY($1::int[]) ORDER BY address, device_no", array('{' . implode(',', $ids) . '}'))));

case 'customer_move':
    // keeps the position from before the first move in geom_original
    $id = (int) p('id'); $lng = num('lng'); $lat = num('lat');
    if ($lng < 99 || $lng > 120 || $lat < 0.5 || $lat > 8) fail('That location is outside Malaysia.');
    $r = row($db, "UPDATE public.opc_new SET geom_original = coalesce(geom_original, geom),
                          geom = ST_SetSRID(ST_MakePoint($2, $3), 4326), moved_by = $4, moved_at = now()
                   WHERE id = $1
                   RETURNING id, device_no, round(ST_Distance(geom::geography, geom_original::geography)::numeric, 1) AS moved_m",
             array($id, $lng, $lat, $me['user_name']));
    if (!$r) fail('That customer no longer exists.', 404);
    out(array('ok' => true, 'customer' => $r));

case 'customer_restore':
    // back to the original position
    $r = row($db, "UPDATE public.opc_new SET geom = geom_original, geom_original = NULL, moved_by = NULL, moved_at = NULL
                   WHERE id = $1 AND geom_original IS NOT NULL RETURNING id, device_no", array((int) p('id')));
    if (!$r) fail('That customer has not been moved.', 404);
    out(array('ok' => true, 'customer' => $r));

case 'summary':
    $r = row($db, "SELECT (SELECT count(*) FROM public.demand_point WHERE $1::int IS NOT NULL) AS points,
                          (SELECT count(*) FROM public.demand_point WHERE coalesce(meter_no, '') <> '') AS with_meter,
                          (SELECT greatest(reltuples, 0)::bigint FROM pg_class WHERE oid = 'public.opc_new'::regclass) AS customers,
                          (SELECT count(*) FROM public.lv_boundary) AS boundaries", array($uid));
    out(array('ok' => true) + array_map('intval', $r));
}
switch ($action) {

/* ---------- dashboard ---------- */
case 'dashboard':
    // from / to are inclusive calendar days (YYYY-MM-DD); default is today
    $today = row($db, 'SELECT current_date::text AS d')['d'];
    $from = p('from', $today); $to = p('to', $today);
    if (!valid_date($from) || !valid_date($to)) fail('Pick a valid start and end date.');
    if ($from > $to) { $t = $from; $from = $to; $to = $t; }
    // admins see everyone; other users see only their own points
    $scope = $isAdmin ? 'TRUE' : 'd.user_id = ' . (int) $uid;
    $tot = row($db, "SELECT count(*) AS points,
                            count(*) FILTER (WHERE coalesce(d.meter_no, '') <> '') AS with_meter,
                            count(*) FILTER (WHERE d.date_created >= current_date) AS today,
                            count(*) FILTER (WHERE d.date_created >= $1::date AND d.date_created < $2::date + 1) AS in_range,
                            count(*) FILTER (WHERE d.date_created >= $1::date AND d.date_created < $2::date + 1 AND coalesce(d.meter_no, '') <> '') AS in_range_with_meter
                     FROM public.demand_point d WHERE $scope", array($from, $to));
    $tot = array_map('intval', $tot);
    if ($isAdmin) {
        $u = row($db, 'SELECT count(*) AS users, count(*) FILTER (WHERE active) AS active_users, count(*) FILTER (WHERE role = \'admin\') AS admins FROM public.tbl_users');
        $tot += array_map('intval', $u);
    }
    $userFilter = $isAdmin ? '' : 'WHERE u.id = ' . (int) $uid;
    $rows = rows($db, "SELECT u.id, u.user_name, u.role, u.active,
                              count(d.p_id) AS total,
                              count(d.p_id) FILTER (WHERE d.date_created >= current_date) AS today,
                              count(d.p_id) FILTER (WHERE d.date_created >= $1::date AND d.date_created < $2::date + 1) AS in_range,
                              count(d.p_id) FILTER (WHERE d.date_created >= $1::date AND d.date_created < $2::date + 1 AND coalesce(d.meter_no, '') <> '') AS in_range_with_meter,
                              to_char(max(d.date_created), 'YYYY-MM-DD HH24:MI') AS last_added
                       FROM public.tbl_users u LEFT JOIN public.demand_point d ON d.user_id = u.id
                       $userFilter
                       GROUP BY u.id ORDER BY count(d.p_id) FILTER (WHERE d.date_created >= $1::date AND d.date_created < $2::date + 1) DESC, u.user_name",
                 array($from, $to));
    if ($isAdmin) {   // points with no (or a removed) user
        $orphan = row($db, "SELECT count(*) AS total, count(*) FILTER (WHERE date_created >= current_date) AS today,
                                   count(*) FILTER (WHERE date_created >= $1::date AND date_created < $2::date + 1) AS in_range,
                                   count(*) FILTER (WHERE date_created >= $1::date AND date_created < $2::date + 1 AND coalesce(meter_no, '') <> '') AS in_range_with_meter,
                                   to_char(max(date_created), 'YYYY-MM-DD HH24:MI') AS last_added
                            FROM public.demand_point d WHERE NOT EXISTS (SELECT 1 FROM public.tbl_users u WHERE u.id = d.user_id)", array($from, $to));
        if ((int) $orphan['total'] > 0) $rows[] = array('id' => null, 'user_name' => 'No user', 'role' => '', 'active' => 't') + $orphan;
    }
    // points per day in the range (for the daily list)
    $days = rows($db, "SELECT to_char(day, 'YYYY-MM-DD') AS day, count(d.p_id) AS points
                       FROM generate_series($1::date, $2::date, interval '1 day') AS day
                       LEFT JOIN public.demand_point d ON d.date_created >= day AND d.date_created < day + interval '1 day' AND $scope
                       GROUP BY day ORDER BY day", array($from, $to));
    out(array('ok' => true, 'today' => $today, 'from' => $from, 'to' => $to, 'is_admin' => $isAdmin,
              'totals' => $tot, 'users' => $rows, 'days' => count($days) <= 366 ? $days : array()));

/* ---------- users (admin only) ---------- */
case 'users':
    need_admin();
    out(array('ok' => true, 'me' => (int) $uid, 'users' => rows($db,
        "SELECT u.id, u.user_name, u.email, u.role, u.active, to_char(u.created_at, 'YYYY-MM-DD') AS created,
                c.user_name AS created_by, (SELECT count(*) FROM public.demand_point d WHERE d.user_id = u.id) AS points
         FROM public.tbl_users u LEFT JOIN public.tbl_users c ON c.id = u.created_by ORDER BY lower(u.user_name)")));

case 'user_create':
    need_admin();
    $name = p('user_name'); $email = p('email'); $role = p('role', 'user');
    $pass = isset($_POST['password']) ? (string) $_POST['password'] : '';
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $name)) fail('Use 3 to 50 letters, numbers, dots, dashes or underscores for the username.');
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('That email address does not look right.');
    if (strlen($pass) < 8) fail('Use a password of at least 8 characters.');
    if (!in_array($role, array('admin', 'user'), true)) fail('Pick a role.');
    if (row($db, 'SELECT 1 FROM public.tbl_users WHERE lower(user_name) = lower($1)', array($name))) fail('The username ' . $name . ' is already taken.', 409);
    $r = row($db, 'INSERT INTO public.tbl_users (user_name, email, password, role, active, created_by) VALUES ($1, $2, $3, $4, true, $5) RETURNING id, user_name',
             array($name, $email === '' ? null : $email, password_hash($pass, PASSWORD_DEFAULT), $role, $uid));
    out(array('ok' => true, 'user' => $r));

case 'user_update':
    need_admin();
    $id = (int) p('id');
    $u = row($db, 'SELECT id, user_name, role, active FROM public.tbl_users WHERE id = $1', array($id));
    if (!$u) fail('That user no longer exists.', 404);
    $sets = array(); $args = array();
    if (p('role') !== '') {
        if (!in_array(p('role'), array('admin', 'user'), true)) fail('Pick a role.');
        $sets[] = 'role'; $args[] = p('role');
    }
    if (p('active') !== '') { $sets[] = 'active'; $args[] = p('active') === '1' ? 't' : 'f'; }
    if (isset($_POST['email'])) {
        $email = p('email');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('That email address does not look right.');
        $sets[] = 'email'; $args[] = $email === '' ? null : $email;
    }
    if (isset($_POST['password']) && $_POST['password'] !== '') {
        if (strlen($_POST['password']) < 8) fail('Use a password of at least 8 characters.');
        $sets[] = 'password'; $args[] = password_hash((string) $_POST['password'], PASSWORD_DEFAULT);
    }
    if (!$sets) fail('Nothing to change.');
    $newRole = in_array('role', $sets) ? $args[array_search('role', $sets)] : $u['role'];
    $newActive = in_array('active', $sets) ? $args[array_search('active', $sets)] : $u['active'];
    if ($id === (int) $uid && ($newRole !== 'admin' || $newActive !== 't')) fail('You cannot remove your own admin rights or switch off your own account.');
    if ($u['role'] === 'admin' && ($newRole !== 'admin' || $newActive !== 't')) {
        $others = (int) row($db, "SELECT count(*) AS n FROM public.tbl_users WHERE role = 'admin' AND active AND id <> $1", array($id))['n'];
        if ($others === 0) fail('Keep at least one active admin.');
    }
    $assign = array(); foreach ($sets as $i => $col) $assign[] = "$col = $" . ($i + 1);
    $args[] = $id;
    q($db, 'UPDATE public.tbl_users SET ' . implode(', ', $assign) . ' WHERE id = $' . count($args), $args);
    out(array('ok' => true));
}
fail('Unknown action.', 404);
