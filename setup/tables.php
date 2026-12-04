<?php
/*
 * Checklist of every table and view in the database. Untick what you do not need and press
 * "Remove unticked"; those are dropped (with anything that depends on them). Tables the app
 * needs cannot be unticked. Only answers requests made from the server itself.
 */
if (!in_array($_SERVER['REMOTE_ADDR'], array('127.0.0.1', '::1'))) { http_response_code(403); exit('local only'); }
session_start();
if (empty($_SESSION['tables_token'])) $_SESSION['tables_token'] = bin2hex(random_bytes(16));
$token = $_SESSION['tables_token'];
set_time_limit(0);
ob_start(); include(__DIR__ . '/../services/connection.php'); ob_end_clean();
$db = $con->conDB;

$REQUIRED = array(
    'demand_point' => 'Demand points you add and edit',
    'device_id_tracker' => 'Next Device ID number (ASB6180dmd…)',
    'lv_boundary' => 'LV boundary base layer',
    'opc_new' => 'Customers',
    'tbl_users' => 'Sign-in accounts',
    'spatial_ref_sys' => 'PostGIS coordinate systems',
);
function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function objects($db) {
    $r = pg_query($db, "SELECT c.relname AS name, c.relkind::text AS kind, pg_total_relation_size(c.oid) AS bytes,
                               (SELECT string_agg(DISTINCT g.type, ', ') FROM public.geometry_columns g WHERE g.f_table_name = c.relname AND g.f_table_schema = 'public') AS geom
                        FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                        LEFT JOIN pg_depend d ON d.objid = c.oid AND d.deptype = 'e'
                        WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm') AND d.objid IS NULL
                          AND c.relname NOT IN ('geometry_columns', 'geography_columns')
                        ORDER BY c.relname");
    return pg_fetch_all($r) ?: array();
}
function exact_count($db, $name) {
    $r = @pg_query($db, 'SELECT count(*) FROM public.' . pg_escape_identifier($db, $name));
    return $r ? (int) pg_fetch_result($r, 0, 0) : null;
}

$result = array();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['token']) || !hash_equals($token, $_POST['token'])) { http_response_code(400); exit('The page expired. Reload it and try again.'); }
    $keep = isset($_POST['keep']) ? (array) $_POST['keep'] : array();
    $all = array();
    foreach (objects($db) as $o) $all[$o['name']] = $o['kind'];
    foreach ($all as $name => $kind) {
        if (isset($REQUIRED[$name]) || in_array($name, $keep, true)) continue;
        $what = $kind === 'v' ? 'VIEW' : ($kind === 'm' ? 'MATERIALIZED VIEW' : 'TABLE');
        // something dropped earlier with CASCADE may already have taken this one with it
        $still = pg_fetch_result(pg_query_params($db, "SELECT to_regclass($1) IS NOT NULL", array('public.' . pg_escape_identifier($db, $name))), 0, 0) === 't';
        if (!$still) { $result[] = array($name, 'already removed with a table it depended on'); continue; }
        $ok = @pg_query($db, "DROP $what IF EXISTS public." . pg_escape_identifier($db, $name) . ' CASCADE');
        $result[] = array($name, $ok ? 'removed' : 'NOT removed: ' . pg_last_error($db));
    }
}

$objs = objects($db);
$required = array(); $others = array();
foreach ($objs as $o) {
    $o['rows'] = $o['kind'] === 'v' ? null : exact_count($db, $o['name']);
    if (isset($REQUIRED[$o['name']])) $required[] = $o; else $others[] = $o;
}
function size($b) { $u = array('B', 'kB', 'MB', 'GB'); $i = 0; while ($b >= 1024 && $i < 3) { $b /= 1024; $i++; } return ($i ? number_format($b, 1) : $b) . ' ' . $u[$i]; }
function kindText($k) { return $k === 'v' ? 'view' : ($k === 'm' ? 'materialized view' : 'table'); }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Database tables | <?php echo h($con->database); ?></title>
<link href="https://fonts.googleapis.com/css2?family=Barlow:wght@400;500;600&family=Barlow+Semi+Condensed:wght@500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="../css/app.css?v=1">
<style>
  body { background: var(--wash); }
  .page { max-width: 980px; margin: 0 auto; padding: 32px 20px 120px; }
  h1 { font-size: 30px; } .lead { color: var(--ink-2); margin: 6px 0 24px; max-width: 70ch; }
  h2 { font-size: 20px; margin: 28px 0 8px; display: flex; align-items: baseline; gap: 12px; }
  h2 .tools { margin-left: auto; font-family: var(--body); font-size: 14px; font-weight: 400; display: flex; gap: 6px; }
  table { width: 100%; border-collapse: collapse; background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius); overflow: hidden; }
  th, td { text-align: left; padding: 8px 12px; border-top: 1px solid var(--line); vertical-align: middle; }
  thead th { border-top: 0; background: var(--wash); font-size: 13px; font-weight: 500; color: var(--ink-2); }
  td.num, th.num { text-align: right; font-variant-numeric: tabular-nums; }
  td.check { width: 40px; } td.check input { width: 17px; height: 17px; accent-color: var(--ink); }
  tr.off td { background: var(--red-wash); } tr.off td.name { text-decoration: line-through; text-decoration-color: var(--red); }
  .name { font-weight: 500; } .muted { color: var(--ink-3); }
  label.rowlabel { display: block; cursor: pointer; }
  .bar { position: fixed; left: 0; right: 0; bottom: 0; background: var(--surface); border-top: 1px solid var(--line); box-shadow: 0 -4px 16px rgba(26,27,46,.08); }
  .bar .in { max-width: 980px; margin: 0 auto; padding: 12px 20px; display: flex; align-items: center; gap: 14px; }
  .bar .in span { flex: 1; color: var(--ink-2); }
  .done { background: var(--surface); border: 1px solid var(--line); border-left: 4px solid var(--green); border-radius: var(--radius); padding: 12px 16px; margin-bottom: 8px; }
  .done ul { margin: 6px 0 0; padding-left: 18px; }
  dialog ul { max-height: 280px; overflow: auto; margin: 10px 0 0; padding-left: 18px; color: var(--ink); }
</style>
</head>
<body>
<form class="page" method="post" id="f">
  <input type="hidden" name="token" value="<?php echo h($token); ?>">
  <h1>Tables in <?php echo h($con->database); ?></h1>
  <p class="lead">Every table is ticked. Untick the ones you don't need and press <b>Remove unticked</b>. Removing a table deletes it and its data for good, along with any view built on it.</p>

  <?php if ($result): ?>
  <div class="done"><b>Done.</b>
    <ul><?php foreach ($result as $r) echo '<li>' . h($r[0]) . ': ' . h($r[1]) . '</li>'; ?></ul>
  </div>
  <?php endif; ?>

  <h2>Needed by the app <span class="muted" style="font-size:14px;font-weight:400"><?php echo count($required); ?>, always kept</span></h2>
  <table>
    <thead><tr><th></th><th>Name</th><th>What it holds</th><th>Geometry</th><th class="num">Rows</th><th class="num">Size</th></tr></thead>
    <tbody>
    <?php foreach ($required as $o): ?>
      <tr><td class="check"><input type="checkbox" checked disabled aria-label="<?php echo h($o['name']); ?> is always kept"></td>
        <td class="name"><?php echo h($o['name']); ?></td><td><?php echo h($REQUIRED[$o['name']]); ?></td>
        <td class="muted"><?php echo h($o['geom'] ?: '-'); ?></td>
        <td class="num"><?php echo $o['rows'] === null ? '-' : number_format($o['rows']); ?></td><td class="num"><?php echo size($o['bytes']); ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>

  <h2>Everything else <span class="muted" style="font-size:14px;font-weight:400"><?php echo count($others); ?></span>
    <span class="tools"><button class="btn" type="button" id="all">Tick all</button><button class="btn" type="button" id="none">Untick all</button></span></h2>
  <?php if (!$others): ?><p class="muted">Nothing else is left in the database.</p><?php else: ?>
  <table>
    <thead><tr><th></th><th>Name</th><th>Type</th><th>Geometry</th><th class="num">Rows</th><th class="num">Size</th></tr></thead>
    <tbody>
    <?php foreach ($others as $o): $id = 'k_' . md5($o['name']); ?>
      <tr><td class="check"><input type="checkbox" name="keep[]" value="<?php echo h($o['name']); ?>" id="<?php echo $id; ?>" checked></td>
        <td class="name"><label class="rowlabel" for="<?php echo $id; ?>"><?php echo h($o['name']); ?></label></td>
        <td class="muted"><?php echo kindText($o['kind']); ?></td>
        <td class="muted"><?php echo h($o['geom'] ?: '-'); ?></td>
        <td class="num"><?php echo $o['rows'] === null ? '-' : number_format($o['rows']); ?></td><td class="num"><?php echo size($o['bytes']); ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>

  <div class="bar"><div class="in">
    <span id="summary">Nothing unticked.</span>
    <button class="btn btn-solid-danger" type="button" id="go" disabled>Remove unticked</button>
  </div></div>

  <dialog id="dlg">
    <h3 id="dlgTitle"></h3>
    <p>These are deleted for good, with their data and any view built on them:</p>
    <ul id="dlgList"></ul>
    <div class="actions" style="justify-content:flex-end">
      <button class="btn" type="button" id="no">Keep them</button>
      <button class="btn btn-solid-danger" type="submit" id="yes">Remove</button>
    </div>
  </dialog>
</form>
<script>
(function () {
  var boxes = [].slice.call(document.querySelectorAll('input[name="keep[]"]'));
  function off() { return boxes.filter(function (b) { return !b.checked; }); }
  function refresh() {
    boxes.forEach(function (b) { b.closest('tr').classList.toggle('off', !b.checked); });
    var n = off().length;
    document.getElementById('summary').textContent = n ? n + (n === 1 ? ' table unticked' : ' tables unticked') + ' and will be removed.' : 'Nothing unticked.';
    document.getElementById('go').disabled = !n;
  }
  boxes.forEach(function (b) { b.addEventListener('change', refresh); });
  var all = document.getElementById('all'), none = document.getElementById('none');
  if (all) all.onclick = function () { boxes.forEach(function (b) { b.checked = true; }); refresh(); };
  if (none) none.onclick = function () { boxes.forEach(function (b) { b.checked = false; }); refresh(); };
  var dlg = document.getElementById('dlg');
  document.getElementById('go').onclick = function () {
    var list = document.getElementById('dlgList'); list.innerHTML = '';
    off().forEach(function (b) { var li = document.createElement('li'); li.textContent = b.value; list.appendChild(li); });
    document.getElementById('dlgTitle').textContent = 'Remove ' + off().length + (off().length === 1 ? ' table?' : ' tables?');
    dlg.showModal();
  };
  document.getElementById('no').onclick = function () { dlg.close(); };
  refresh();
})();
</script>
</body>
</html>
