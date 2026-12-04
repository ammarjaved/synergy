<?php
/*
 * One-time database setup for the Synergy demand point app. Safe to run again.
 *   - adds the user_id and comment columns the app needs on demand_point
 *   - seeds device_id_tracker so new demand points get Device IDs ASB6180dmd1, 2, 3 ...
 *   - imports setup/lv_boundary_utm47n.geojson (from LV_Boundary_20240325.shp, EPSG:32647)
 *     into table lv_boundary, transformed to EPSG:4326
 * Only answers requests made from the server itself (http://localhost/synergy/setup/install.php).
 */
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
set_time_limit(300);
include(__DIR__ . '/../services/connection.php');
$db = $con->conDB;

function run($db, $label, $sql, $params = array()) {
    $r = @pg_query_params($db, $sql, $params);
    if (!$r) { echo "FAILED  $label: " . pg_last_error($db) . "\n"; return false; }
    echo "ok      $label\n";
    return $r;
}
function one($db, $sql) { $r = pg_query($db, $sql); $row = pg_fetch_row($r); return $row[0]; }

run($db, 'demand_point.user_id column', 'ALTER TABLE public.demand_point ADD COLUMN IF NOT EXISTS user_id integer');
run($db, 'demand_point.comment column', 'ALTER TABLE public.demand_point ADD COLUMN IF NOT EXISTS comment varchar(255)');
run($db, 'demand_point user index', 'CREATE INDEX IF NOT EXISTS demand_point_user_id_idx ON public.demand_point (user_id)');

run($db, 'Device ID tracker row for demand_point',
    "INSERT INTO public.device_id_tracker (object_name, device_id_prefix, last_object_count)
     SELECT 'demand_point', 'ASB6180dmd', 0
     WHERE NOT EXISTS (SELECT 1 FROM public.device_id_tracker WHERE object_name = 'demand_point')");

run($db, 'lv_boundary table',
    "CREATE TABLE IF NOT EXISTS public.lv_boundary (
        gid serial PRIMARY KEY,
        objectid integer,
        lv_code integer,
        lv_name varchar(50),
        state varchar(50),
        no_pe varchar(10),
        luas_km integer,
        no_bcrm varchar(10),
        road_km double precision,
        geom geometry(MultiPolygon, 4326)
     )");
run($db, 'lv_boundary spatial index', 'CREATE INDEX IF NOT EXISTS lv_boundary_geom_idx ON public.lv_boundary USING gist (geom)');

if ((int) one($db, 'SELECT count(*) FROM public.lv_boundary') === 0) {
    $fc = json_decode(file_get_contents(__DIR__ . '/lv_boundary_utm47n.geojson'), true);
    pg_query($db, 'BEGIN');
    $n = 0; $bad = 0;
    foreach ($fc['features'] as $f) {
        $p = $f['properties'];
        $r = @pg_query_params($db,
            "INSERT INTO public.lv_boundary (objectid, lv_code, lv_name, state, no_pe, luas_km, no_bcrm, road_km, geom)
             VALUES ($1, $2, $3, $4, $5, $6, $7, $8,
               ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_Transform(ST_SetSRID(ST_GeomFromGeoJSON($9), 32647), 4326)), 3)))",
            array($p['OBJECTID'], $p['LV_CODE'], $p['LV_NAME'], $p['STATE'], $p['No_PE'],
                  $p['Luas_KM'] === '' ? null : $p['Luas_KM'], $p['No_BCRM'],
                  $p['Road_km'] === '' ? null : $p['Road_km'], json_encode($f['geometry'])));
        if ($r) { $n++; } else { $bad++; echo "FAILED  boundary " . $p['LV_NAME'] . ': ' . pg_last_error($db) . "\n"; break; }
    }
    pg_query($db, $bad ? 'ROLLBACK' : 'COMMIT');
    echo ($bad ? 'FAILED ' : 'ok     ') . " imported $n boundaries\n";
    pg_query($db, 'ANALYZE public.lv_boundary');
} else {
    echo "skip    lv_boundary already has rows\n";
}

echo "\n";
echo 'lv_boundary: ' . one($db, "SELECT count(*) || ' rows, SRID ' || min(ST_SRID(geom)) || ', extent ' || ST_Extent(geom)::text || ', invalid ' || count(*) FILTER (WHERE NOT ST_IsValid(geom)) FROM public.lv_boundary") . "\n";
echo 'tracker:     ' . one($db, "SELECT row_to_json(t)::text FROM public.device_id_tracker t WHERE object_name = 'demand_point'") . "\n";
echo 'demand_point columns: ' . one($db, "SELECT string_agg(column_name, ', ' ORDER BY ordinal_position) FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'demand_point'") . "\n";
