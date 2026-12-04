<?php
/*
 * TNB customer CSV (same columns as "6160 SHAH ALAM.csv") into opc_new. Pass the file name: ?file=6130 PETALING JAYA.csv
 *   ?step=stage    loads the CSV as-is into staging table cust_csv_stage (text columns)
 *   ?step=analyze  counts: valid locations, inside the Shah Alam boundaries, meters already in opc_new
 *   ?step=import   adds meters not yet in opc_new that lie inside the 4 LV boundaries (existing meters are not touched)
 * Only answers requests made from this machine.
 */
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
set_time_limit(0);
ob_start(); include(__DIR__ . '/../services/connection.php'); ob_end_clean();
$db = $con->conDB;
$file = isset($_GET['file']) ? basename($_GET['file']) : '';
if (!preg_match('/^[\w .()-]+\.csv$/i', $file)) exit("FAILED pass ?file=<name>.csv (a CSV in the synergy folder)\n");
$csv = realpath(__DIR__ . '/../' . $file);
$fileSql = pg_escape_literal($db, $file);
function q($db, $label, $sql) {
    $t = microtime(true); $r = @pg_query($db, $sql);
    if (!$r) exit("FAILED $label: " . pg_last_error($db) . "\n");
    printf("ok     %s: %d rows (%.1fs)\n", $label, pg_affected_rows($r), microtime(true) - $t); return $r;
}
function one($db, $sql) { $r = pg_query($db, $sql); return $r ? pg_fetch_result($r, 0, 0) : 'ERR ' . pg_last_error($db); }
$COLS = array('meter_number', 'ca_number', 'bp_name', 'installation_id', 'material', 'premise_id', 'ba_number', 'station', 'state',
              'voltage_level_code', 'voltage_level', 'installation_type', 'rate_category', 'address', 'coordinates', 'mr_unit',
              'connection_object', 'adid', 'premise_type_desc', 'move_in_date', 'move_out_date', 'zzprojid');
$step = isset($_GET['step']) ? $_GET['step'] : '';

if ($step === 'stage') {
    if (!$csv) exit("FAILED $file not found next to index.php\n");
    $fh = fopen($csv, 'r');
    $head = fgetcsv($fh);
    $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', $head[0]);
    if ($head !== $COLS) exit("FAILED the columns are not the expected ones: " . implode(',', $head) . "\n");
    q($db, 'staging table', 'DROP TABLE IF EXISTS public.cust_csv_stage');
    q($db, 'staging table', 'CREATE TABLE public.cust_csv_stage (line int, ' . implode(' text, ', $COLS) . ' text)');
    // pg_copy_from wants tab-separated lines; values are cleaned of tabs, newlines and backslashes
    $batch = array(); $n = 0; $bad = 0; $line = 1;
    $flush = function () use ($db, &$batch) { if ($batch && !pg_copy_from($db, 'public.cust_csv_stage', $batch, "\t", '\\N')) exit('FAILED copy: ' . pg_last_error($db) . "\n"); $batch = array(); };
    while (($row = fgetcsv($fh)) !== false) {
        $line++;
        if (count($row) === 1 && trim($row[0]) === '') continue;
        if (count($row) !== count($COLS)) { $bad++; continue; }
        $vals = array_map(function ($v) {
            $v = trim(str_replace(array("\t", "\r", "\n", '\\'), array(' ', ' ', ' ', '/'), $v));
            if (preg_match('/^="(.*)"$/', $v, $m)) $v = $m[1];          // Excel-style ="4000..." text values
            return $v === '' ? '\\N' : $v;
        }, $row);
        $batch[] = $line . "\t" . implode("\t", $vals) . "\n"; $n++;
        if (count($batch) >= 5000) $flush();
    }
    $flush(); fclose($fh);
    echo "ok     staged $n rows" . ($bad ? ", skipped $bad rows with the wrong number of fields" : '') . "\n";
    exit;
}

if ($step === 'analyze') {
    q($db, 'parse locations', "ALTER TABLE public.cust_csv_stage ADD COLUMN IF NOT EXISTS geom geometry(Point, 4326)");
    q($db, 'parse locations', "UPDATE public.cust_csv_stage SET geom = CASE
          WHEN coordinates !~ '^-?[0-9]+(\\.[0-9]+)?/-?[0-9]+(\\.[0-9]+)?$' THEN NULL
          WHEN split_part(coordinates, '/', 1)::float8 BETWEEN 0.5 AND 8 AND split_part(coordinates, '/', 2)::float8 BETWEEN 99 AND 120
            THEN ST_SetSRID(ST_MakePoint(split_part(coordinates, '/', 2)::float8, split_part(coordinates, '/', 1)::float8), 4326)
          WHEN split_part(coordinates, '/', 2)::float8 BETWEEN 0.5 AND 8 AND split_part(coordinates, '/', 1)::float8 BETWEEN 99 AND 120
            THEN ST_SetSRID(ST_MakePoint(split_part(coordinates, '/', 1)::float8, split_part(coordinates, '/', 2)::float8), 4326)
          END");
    q($db, 'index', 'CREATE INDEX IF NOT EXISTS cust_csv_stage_meter ON public.cust_csv_stage (meter_number)');
    q($db, 'index', 'CREATE INDEX IF NOT EXISTS cust_csv_stage_geom ON public.cust_csv_stage USING gist (geom)');
    q($db, 'analyze', 'ANALYZE public.cust_csv_stage');
    $S = 'public.cust_csv_stage';
    echo "\nrows                         " . one($db, "SELECT count(*) FROM $S") . "\n";
    echo "distinct meter numbers       " . one($db, "SELECT count(DISTINCT meter_number) FROM $S") . "\n";
    echo "rows with no meter number    " . one($db, "SELECT count(*) FROM $S WHERE meter_number IS NULL") . "\n";
    echo "valid location               " . one($db, "SELECT count(geom) FROM $S") . "\n";
    echo "no / bad location            " . one($db, "SELECT count(*) - count(geom) FROM $S") . "\n";
    echo "inside Shah Alam North       " . one($db, "SELECT count(*) FROM $S s JOIN public.lv_boundary b ON ST_Intersects(s.geom, b.geom) WHERE b.lv_name = 'Shah Alam North'") . "\n";
    echo "inside Shah Alam South       " . one($db, "SELECT count(*) FROM $S s JOIN public.lv_boundary b ON ST_Intersects(s.geom, b.geom) WHERE b.lv_name = 'Shah Alam South'") . "\n";
    echo "inside Petaling Jaya N/S     " . one($db, "SELECT count(*) FROM $S s JOIN public.lv_boundary b ON ST_Intersects(s.geom, b.geom) WHERE b.lv_name LIKE 'Petaling%'") . "\n";
    echo "outside all 4 boundaries     " . one($db, "SELECT count(*) FROM $S s WHERE s.geom IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.lv_boundary b WHERE ST_Intersects(s.geom, b.geom))") . "\n";
    echo "meter already in opc_new     " . one($db, "SELECT count(DISTINCT s.meter_number) FROM $S s JOIN public.opc_new o ON o.device_no = s.meter_number") . "\n";
    echo "  ...same location (<20 m)   " . one($db, "SELECT count(DISTINCT s.meter_number) FROM $S s JOIN public.opc_new o ON o.device_no = s.meter_number WHERE ST_DWithin(s.geom::geography, o.geom::geography, 20)") . "\n";
    echo "new meters                   " . one($db, "SELECT count(DISTINCT s.meter_number) FROM $S s WHERE NOT EXISTS (SELECT 1 FROM public.opc_new o WHERE o.device_no = s.meter_number)") . "\n";
    echo "new meters inside Shah Alam  " . one($db, "SELECT count(DISTINCT s.meter_number) FROM $S s JOIN public.lv_boundary b ON ST_Intersects(s.geom, b.geom) AND b.lv_name LIKE 'Shah Alam%' WHERE NOT EXISTS (SELECT 1 FROM public.opc_new o WHERE o.device_no = s.meter_number)") . "\n";
    echo "opc_new in Shah Alam now     " . one($db, "SELECT count(DISTINCT o.id) FROM public.opc_new o JOIN public.lv_boundary b ON ST_Intersects(o.geom, b.geom) WHERE b.lv_name LIKE 'Shah Alam%'") . "\n";
    echo "  ...of those in the file    " . one($db, "SELECT count(DISTINCT o.id) FROM public.opc_new o JOIN public.lv_boundary b ON ST_Intersects(o.geom, b.geom) AND b.lv_name LIKE 'Shah Alam%' WHERE EXISTS (SELECT 1 FROM $S s WHERE s.meter_number = o.device_no)") . "\n";
    echo "\nopc_new stations in Shah Alam: " . one($db, "SELECT string_agg(st || ' x' || n, ', ') FROM (SELECT o.station || ' ' || coalesce(o.station_description, '') AS st, count(*) n FROM public.opc_new o JOIN public.lv_boundary b ON ST_Intersects(o.geom, b.geom) AND b.lv_name LIKE 'Shah Alam%' GROUP BY 1 ORDER BY 2 DESC LIMIT 6) t") . "\n";
    echo "file premise types (top): " . one($db, "SELECT string_agg(premise_type_desc || ' x' || n, '; ') FROM (SELECT premise_type_desc, count(*) n FROM $S GROUP BY 1 ORDER BY 2 DESC LIMIT 6) t") . "\n";
    echo "file move_out_date not 99991231: " . one($db, "SELECT count(*) FROM $S WHERE move_out_date IS DISTINCT FROM '99991231'") . "\n";
    exit;
}
if ($step === 'import') {
    // New meters only (meters already in opc_new are left alone), and only those inside the 4 LV boundaries.
    q($db, 'begin', 'BEGIN');
    q($db, 'extra customer columns', "ALTER TABLE public.opc_new
        ADD COLUMN IF NOT EXISTS ca_number text, ADD COLUMN IF NOT EXISTS customer_name text, ADD COLUMN IF NOT EXISTS premise_id text,
        ADD COLUMN IF NOT EXISTS premise_type text, ADD COLUMN IF NOT EXISTS mr_unit text, ADD COLUMN IF NOT EXISTS connection_object text,
        ADD COLUMN IF NOT EXISTS move_in_date date, ADD COLUMN IF NOT EXISTS source_file text");
    q($db, 'move the id counter past existing rows', "SELECT setval(pg_get_serial_sequence('public.opc_new', 'id'), (SELECT max(id) FROM public.opc_new))");
    $r = q($db, 'add new customers inside the LV boundaries', "
        INSERT INTO public.opc_new (state, station, station_description, installation, address, gps_coordinate, voltage_level, rate_category,
                                    device_no, device_cat, geom, ca_number, customer_name, premise_id, premise_type, mr_unit,
                                    connection_object, move_in_date, source_file)
        SELECT DISTINCT ON (s.meter_number)
               s.state, CASE WHEN s.ba_number ~ '^[0-9]+$' THEN s.ba_number::bigint END, s.station,
               CASE WHEN s.installation_id ~ '^[0-9]+$' THEN s.installation_id::bigint END, s.address, s.coordinates,
               CASE WHEN s.voltage_level_code ~ '^[0-9]+$' THEN s.voltage_level_code::float8 END, s.rate_category,
               s.meter_number, s.material, s.geom, s.ca_number, s.bp_name, s.premise_id, s.premise_type_desc, s.mr_unit,
               s.connection_object, CASE WHEN s.move_in_date ~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$' THEN s.move_in_date::date END,
               $fileSql
        FROM public.cust_csv_stage s
        WHERE s.geom IS NOT NULL
          AND EXISTS (SELECT 1 FROM public.lv_boundary b WHERE ST_Intersects(s.geom, b.geom))
          AND NOT EXISTS (SELECT 1 FROM public.opc_new o WHERE o.device_no = s.meter_number)
        ORDER BY s.meter_number, s.move_in_date DESC NULLS LAST");
    q($db, 'commit', 'COMMIT');
    q($db, 'analyze', 'ANALYZE public.opc_new');
    echo "\ncustomers now                " . one($db, 'SELECT count(*) FROM public.opc_new') . "\n";
    echo "added from the file          " . one($db, "SELECT count(*) FROM public.opc_new WHERE source_file = $fileSql") . "\n";
    $r = pg_query($db, "SELECT b.lv_name, count(DISTINCT o.id) AS total, count(DISTINCT o.id) FILTER (WHERE o.source_file = $fileSql) AS added
                        FROM public.lv_boundary b JOIN public.opc_new o ON ST_Intersects(o.geom, b.geom) GROUP BY 1 ORDER BY 1");
    while ($row = pg_fetch_row($r)) echo str_pad($row[0], 22) . str_pad($row[1], 8, ' ', STR_PAD_LEFT) . ' customers (' . $row[2] . " added)\n";
    echo "Shah Alam total (distinct)   " . one($db, "SELECT count(DISTINCT o.id) FROM public.opc_new o JOIN public.lv_boundary b ON ST_Intersects(o.geom, b.geom) WHERE b.lv_name LIKE 'Shah Alam%'") . "\n";
    echo "duplicate meter numbers      " . one($db, 'SELECT count(*) FROM (SELECT device_no FROM public.opc_new GROUP BY 1 HAVING count(*) > 1) t') . "\n";
    exit;
}
if ($step === 'cleanup') { q($db, 'drop staging table', 'DROP TABLE IF EXISTS public.cust_csv_stage'); exit; }
echo "unknown step\n";
