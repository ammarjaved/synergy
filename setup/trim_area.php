<?php
/*
 * Keeps only the Petaling Jaya and Shah Alam LV boundaries (North and South of each) and the
 * customers in opc_new that lie inside them; everything else in lv_boundary and opc_new is deleted.
 * Progress is written to trim_area.log next to this file. Only answers requests made from this machine.
 */
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
set_time_limit(0);
ignore_user_abort(true);
ob_start(); include(__DIR__ . '/../services/connection.php'); ob_end_clean();
$db = $con->conDB;
$log = __DIR__ . '/trim_area.log';
file_put_contents($log, '');
function say($m) { global $log; file_put_contents($log, date('H:i:s') . "  $m\n", FILE_APPEND); echo "$m\n"; flush(); }
function run($db, $label, $sql) {
    $t = microtime(true);
    $r = @pg_query($db, $sql);
    if (!$r) { say("FAILED $label: " . pg_last_error($db)); pg_query($db, 'ROLLBACK'); exit; }
    say(sprintf('ok     %s: %d rows (%.0fs)', $label, pg_affected_rows($r), microtime(true) - $t));
    return $r;
}
$KEEP = "('Petaling Jaya North', 'Petaling Jaya South', 'Shah Alam North', 'Shah Alam South')";

$n = (int) pg_fetch_result(pg_query($db, "SELECT count(*) FROM public.lv_boundary WHERE lv_name IN $KEEP"), 0, 0);
if ($n !== 4) { say("FAILED expected the 4 boundaries to keep, found $n. Nothing changed."); exit; }

run($db, 'begin', 'BEGIN');
run($db, 'delete other boundaries', "DELETE FROM public.lv_boundary WHERE lv_name NOT IN $KEEP");
// small pieces of the 4 areas make the inside/outside test fast
run($db, 'prepare area pieces', 'CREATE TEMP TABLE keep_area ON COMMIT DROP AS SELECT ST_Subdivide(geom, 128) AS g FROM public.lv_boundary');
run($db, 'index area pieces', 'CREATE INDEX ON keep_area USING gist (g)');
run($db, 'delete customers outside the areas or without a location',
    'DELETE FROM public.opc_new c WHERE c.geom IS NULL OR NOT EXISTS (SELECT 1 FROM keep_area k WHERE ST_Intersects(c.geom, k.g))');
run($db, 'commit', 'COMMIT');
run($db, 'reclaim disk space (opc_new)', 'VACUUM FULL ANALYZE public.opc_new');
run($db, 'reclaim disk space (lv_boundary)', 'VACUUM FULL ANALYZE public.lv_boundary');
$s = pg_fetch_row(pg_query($db, "SELECT (SELECT string_agg(lv_name, ', ' ORDER BY lv_name) FROM public.lv_boundary),
                                         (SELECT count(*) FROM public.opc_new),
                                         pg_size_pretty(pg_total_relation_size('public.opc_new')),
                                         (SELECT ST_Extent(geom)::text FROM public.lv_boundary)"));
say("DONE   boundaries: $s[0]");
say("       customers: $s[1] ($s[2] on disk); area extent $s[3]");
