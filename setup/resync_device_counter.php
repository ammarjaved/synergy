<?php
/*
 * Sets the demand point Device ID counter to the highest number already in use
 * (0 when there are no demand points), so the next new point gets the next free number.
 * Only answers requests made from the server itself.
 */
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
header('Content-Type: text/plain; charset=utf-8');
include(__DIR__ . '/../services/connection.php');
$r = pg_query($con->conDB,
    "UPDATE public.device_id_tracker t
        SET last_object_count = coalesce((SELECT max(substr(d.device_id, length(t.device_id_prefix) + 1)::int)
                                          FROM public.demand_point d
                                          WHERE d.device_id ~ ('^' || t.device_id_prefix || '[0-9]+$')), 0)
      WHERE t.object_name = 'demand_point'
  RETURNING device_id_prefix, last_object_count");
$row = $r ? pg_fetch_assoc($r) : null;
echo $row ? "Counter set to {$row['last_object_count']}. Next Device ID: {$row['device_id_prefix']}" . ($row['last_object_count'] + 1) . "\n"
          : 'FAILED ' . pg_last_error($con->conDB) . "\n";
