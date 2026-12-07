<?php
/*
 * Vector tiles straight from PostGIS (replaces the GeoServer WMS layers).
 *   services/tiles.php?l=lv_boundary&z=&x=&y=   boundary outlines + one label point per boundary
 *   services/tiles.php?l=roads&z=&x=&y=         OpenStreetMap roads from public.roads (zoom 10+)
 *   services/tiles.php?l=customer&z=&x=&y=      customers from opc_new: grouped counts at zoom 11-14, single points from zoom 15
 */
session_start();
$ok = isset($_SESSION['user_id']);
session_write_close();
if (!$ok) { http_response_code(401); exit; }

$l = isset($_GET['l']) ? $_GET['l'] : '';
$z = isset($_GET['z']) ? (int) $_GET['z'] : -1;
$x = isset($_GET['x']) ? (int) $_GET['x'] : -1;
$y = isset($_GET['y']) ? (int) $_GET['y'] : -1;
if ($z < 0 || $z > 22 || $x < 0 || $y < 0 || $x >= (1 << $z) || $y >= (1 << $z)) { http_response_code(400); exit; }

// tile bounds in Web Mercator (EPSG:3857), computed here so this file also runs on PostGIS 2.4 - 3.0
$W = 20037508.342789244;
$size = 2 * $W / (1 << $z);
$minx = -$W + $x * $size; $maxx = $minx + $size;
$maxy = $W - $y * $size;  $miny = $maxy - $size;
function bounds($m) { global $minx, $miny, $maxx, $maxy, $size; $d = $size * $m; return array($minx - $d, $miny - $d, $maxx + $d, $maxy + $d); }
// $1-$4 tile, $5-$8 tile plus margin, $9 zoom
$ENV = "env AS (SELECT ST_MakeEnvelope($1::float8, $2::float8, $3::float8, $4::float8, 3857) AS e,
                       ST_Transform(ST_MakeEnvelope($5::float8, $6::float8, $7::float8, $8::float8, 3857), 4326) AS e4,
                       ST_Transform(ST_MakeEnvelope($1::float8, $2::float8, $3::float8, $4::float8, 3857), 4326) AS t4,
                       $9::int AS z)";

ob_start();
include(__DIR__ . '/connection.php');
ob_end_clean();
$db = $con->conDB;

if ($l === 'lv_boundary') {
    $margin = 0.03;
    $sql = "WITH $ENV,
      ln AS (SELECT b.gid, b.lv_name, b.state,
                    ST_AsMVTGeom(ST_Transform(ST_Boundary(b.geom), 3857), env.e, 4096, 64, true) AS geom
             FROM public.lv_boundary b, env WHERE b.geom && env.e4),
      -- one label per boundary; from zoom 10 one per boundary per tile, so a name is always on screen
      lb AS (SELECT b.gid, b.lv_name, b.state, b.lv_code,
                    ST_AsMVTGeom(ST_Transform(CASE WHEN $9::int >= 10 THEN ST_PointOnSurface(ST_Intersection(b.geom, env.t4))
                                                   ELSE ST_PointOnSurface(b.geom) END, 3857), env.e, 4096, 0, true) AS geom
             FROM public.lv_boundary b, env WHERE b.geom && env.t4)
      SELECT coalesce((SELECT ST_AsMVT(ln, 'lv_boundary', 4096, 'geom') FROM ln WHERE geom IS NOT NULL), ''::bytea) ||
             coalesce((SELECT ST_AsMVT(lb, 'lv_boundary_label', 4096, 'geom') FROM lb WHERE geom IS NOT NULL), ''::bytea) AS mvt";
    $maxAge = 3600;
} elseif ($l === 'customer') {
    if ($z < 11) { http_response_code(204); exit; }
    if ($z >= 15) {
        // one dot per customer; details are fetched on click
        $margin = 0.02;
        $sql = "WITH $ENV,
          c AS (SELECT c.id, (c.device_id IS NOT NULL) AS linked, (c.moved_at IS NOT NULL) AS moved,
                       ST_AsMVTGeom(ST_Transform(c.geom, 3857), env.e, 4096, 32, true) AS geom
                FROM public.opc_new c, env WHERE c.geom && env.e4)
          SELECT coalesce((SELECT ST_AsMVT(c, 'customer', 4096, 'geom') FROM c WHERE geom IS NOT NULL), ''::bytea) AS mvt";
    } else {
        // zoomed out: customers grouped into cells about 8 px across, with a count per cell
        $margin = 0;
        $sql = "WITH $ENV,
          p AS (SELECT ST_AsMVTGeom(ST_Transform(c.geom, 3857), env.e, 4096, 0, true) AS g
                FROM public.opc_new c, env WHERE c.geom && env.e4),
          c AS (SELECT count(*)::int AS n, ST_Centroid(ST_Collect(g)) AS geom
                FROM p WHERE g IS NOT NULL GROUP BY ST_SnapToGrid(g, 64, 64))
          SELECT coalesce((SELECT ST_AsMVT(c, 'customer', 4096, 'geom') FROM c), ''::bytea) AS mvt";
    }
    $maxAge = 60;
} elseif ($l === 'roads') {
    // OpenStreetMap roads in public.roads; minor roads only appear as you zoom in
    if ($z < 10) { http_response_code(204); exit; }
    $margin = 0.03;
    $sql = "WITH $ENV,
      r AS (SELECT r.osm_id, r.highway, r.name, r.ref, r.oneway,
                   ST_AsMVTGeom(ST_Transform(r.geom, 3857), env.e, 4096, 64, true) AS geom
            FROM public.roads r, env
            WHERE r.geom && env.e4
              AND (env.z >= 15
                   OR (env.z >= 13 AND r.highway NOT IN ('service'))
                   OR r.highway IN ('motorway', 'motorway_link', 'trunk', 'trunk_link', 'primary', 'primary_link', 'secondary', 'secondary_link')))
      SELECT coalesce((SELECT ST_AsMVT(r, 'roads', 4096, 'geom') FROM r WHERE geom IS NOT NULL), ''::bytea) AS mvt";
    $maxAge = 3600;
} else { http_response_code(404); exit; }

$r = @pg_query_params($db, $sql, array_merge(array($minx, $miny, $maxx, $maxy), bounds($margin), array($z)));
if (!$r) { error_log('synergy tiles: ' . pg_last_error($db)); http_response_code(500); exit; }
$tile = pg_unescape_bytea(pg_fetch_result($r, 0, 0));
if ($tile === '') { http_response_code(204); exit; }
header('Content-Type: application/vnd.mapbox-vector-tile');
header('Cache-Control: private, max-age=' . $maxAge);
header('Content-Length: ' . strlen($tile));
echo $tile;
