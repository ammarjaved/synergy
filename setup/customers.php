<?php
/*
 * Customer data setup. Run the steps in order from this machine:
 *   customers.php?step=drop_old   drops the old empty customer tables
 *   customers.php?step=restore    restores table opc_new from ../opc_new.sql (pg_dump custom format)
 *   customers.php?step=prepare    tidies opc_new: geometry from gps_coordinate, device_id link column, indexes
 *   customers.php?step=status     shows what is there
 * Only answers requests made from the server itself.
 */
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
set_time_limit(0);
ignore_user_abort(true);
ob_start(); include(__DIR__ . '/../services/connection.php'); ob_end_clean();
$db = $con->conDB;
$step = isset($_GET['step']) ? $_GET['step'] : 'status';

function run($db, $label, $sql) {
    $t = microtime(true);
    $r = @pg_query($db, $sql);
    printf("%-7s %s (%.1fs)%s\n", $r ? 'ok' : 'FAILED', $label, microtime(true) - $t, $r ? '' : ': ' . pg_last_error($db));
    flush();
    return $r;
}
function one($db, $sql) { $r = @pg_query($db, $sql); if (!$r) return null; $row = pg_fetch_row($r); return $row ? $row[0] : null; }
function exists($db, $t) { return one($db, "SELECT to_regclass('public.$t') IS NOT NULL") === 't'; }

if ($step === 'drop_old') {
    foreach (array('bangi_customer', 'bangi_east_customer', 'bangi_east_customer_copy', 'customer') as $t) {
        if (!exists($db, $t)) { echo "skip    $t is already gone\n"; continue; }
        $n = one($db, "SELECT count(*) FROM public.\"$t\"");
        run($db, "drop $t ($n rows)", "DROP TABLE public.\"$t\"");
    }
    exit;
}

if ($step === 'restore') {
    if (exists($db, 'opc_new')) { echo "skip    opc_new already exists (" . one($db, 'SELECT count(*) FROM public.opc_new') . " rows)\n"; exit; }
    $bin = null;
    foreach (array('D:/Program Files/PostgreSQL/18/bin', 'C:/Program Files/PostgreSQL/18/bin') as $d) if (file_exists("$d/pg_restore.exe")) { $bin = "$d/pg_restore.exe"; break; }
    if (!$bin) exit("FAILED  pg_restore.exe not found\n");
    $dump = realpath(__DIR__ . '/../opc_new.sql');
    if (!$dump) exit("FAILED  opc_new.sql not found next to index.php\n");
    $env = array('PGPASSWORD' => $con->password, 'SYSTEMROOT' => getenv('SYSTEMROOT'), 'PATH' => getenv('PATH'));

    // table of contents, without the 11 unrelated large objects (BLOBs) in the dump
    $p = proc_open(array($bin, '-l', $dump), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
    $toc = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); proc_close($p);
    if (trim($toc) === '') exit("FAILED  could not read the dump: $err\n");
    $keep = array();
    foreach (preg_split('/\r?\n/', $toc) as $line) if ($line !== '' && $line[0] !== ';' && !preg_match('/\bBLOBS?\b/', $line)) $keep[] = $line;
    $list = tempnam(sys_get_temp_dir(), 'opc');
    file_put_contents($list, implode("\n", $keep) . "\n");
    echo "        restoring " . count($keep) . " items: opc_new table, its id sequence and data (3.5M rows, takes a few minutes)\n"; flush();

    $t = microtime(true);
    $p = proc_open(array($bin, '-h', $con->hostname, '-p', $con->port, '-U', $con->username, '-d', $con->database,
                         '--no-owner', '--no-privileges', '--exit-on-error', '-L', $list, $dump),
                   array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $env);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); $code = proc_close($p);
    unlink($list);
    printf("%-7s pg_restore exit %d (%.0fs)\n%s%s", $code === 0 ? 'ok' : 'FAILED', $code, microtime(true) - $t, $out, $err);
    if (exists($db, 'opc_new')) echo "        opc_new rows: " . one($db, 'SELECT count(*) FROM public.opc_new') . "\n";
    exit;
}

if ($step === 'prepare') {
    if (!exists($db, 'opc_new')) exit("FAILED  restore opc_new first\n");
    run($db, 'add geom and device_id columns',
        "ALTER TABLE public.opc_new ADD COLUMN IF NOT EXISTS geom geometry(Point, 4326), ADD COLUMN IF NOT EXISTS device_id varchar(20)");
    // gps_coordinate is 'lat/lng' text; a few rows have it the other way round, some are blank or out of range
    run($db, 'trim padded text and build points from gps_coordinate', "
        UPDATE public.opc_new SET
          state = trim(state), station_description = trim(station_description), address = trim(address),
          rate_category = trim(rate_category), device_no = trim(device_no), device_cat = trim(device_cat),
          gps_coordinate = trim(gps_coordinate),
          geom = CASE
            WHEN trim(gps_coordinate) !~ '^-?[0-9]+(\\.[0-9]+)?/-?[0-9]+(\\.[0-9]+)?$' THEN NULL
            WHEN split_part(trim(gps_coordinate), '/', 1)::float8 BETWEEN 0.5 AND 8 AND split_part(trim(gps_coordinate), '/', 2)::float8 BETWEEN 99 AND 120
              THEN ST_SetSRID(ST_MakePoint(split_part(trim(gps_coordinate), '/', 2)::float8, split_part(trim(gps_coordinate), '/', 1)::float8), 4326)
            WHEN split_part(trim(gps_coordinate), '/', 2)::float8 BETWEEN 0.5 AND 8 AND split_part(trim(gps_coordinate), '/', 1)::float8 BETWEEN 99 AND 120
              THEN ST_SetSRID(ST_MakePoint(split_part(trim(gps_coordinate), '/', 1)::float8, split_part(trim(gps_coordinate), '/', 2)::float8), 4326)
            ELSE NULL END");
    if (one($db, "SELECT count(*) FROM pg_constraint WHERE conrelid = 'public.opc_new'::regclass AND contype = 'p'") === '0')
        run($db, 'primary key on id', 'ALTER TABLE public.opc_new ADD PRIMARY KEY (id)');
    run($db, 'spatial index', 'CREATE INDEX IF NOT EXISTS opc_new_geom_idx ON public.opc_new USING gist (geom)');
    run($db, 'meter number index', 'CREATE INDEX IF NOT EXISTS opc_new_device_no_idx ON public.opc_new (device_no text_pattern_ops)');
    run($db, 'demand point link index', 'CREATE INDEX IF NOT EXISTS opc_new_device_id_idx ON public.opc_new (device_id)');
    run($db, 'cluster rows by location', 'CLUSTER public.opc_new USING opc_new_geom_idx');
    run($db, 'analyze', 'ANALYZE public.opc_new');
    $step = 'status';
}

if ($step === 'status') {
    foreach (array('bangi_customer', 'bangi_east_customer', 'bangi_east_customer_copy', 'customer', 'opc_new') as $t)
        echo str_pad($t, 26) . (exists($db, $t) ? 'present' : 'gone') . "\n";
    if (exists($db, 'opc_new')) {
        echo "\n" . one($db, "SELECT count(*) || ' customers, ' || count(geom) || ' with a location, ' || (count(*) - count(geom)) || ' without; '
                               || count(DISTINCT device_no) || ' distinct meter numbers; extent ' || coalesce(ST_Extent(geom)::text, '-') FROM public.opc_new") . "\n";
        echo one($db, "SELECT pg_size_pretty(pg_total_relation_size('public.opc_new'))") . " on disk\n";
    }
}
