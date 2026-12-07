<?php
session_start();
if (!isset($_SESSION['logedin'])) {
    header('Location: login/loginform.php');
    exit;
}
$userName = $_SESSION['logedin'];
$isAdmin = isset($_SESSION['role']) && $_SESSION['role'] === 'admin';
$userId = (int) $_SESSION['user_id'];
session_write_close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Demand points | Aerosynergy</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Barlow:wght@400;500;600&family=Barlow+Semi+Condensed:wght@500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.css">
<link rel="stylesheet" href="css/app.css?v=2">
</head>
<body>
<div class="app">

  <!-- demand points -->
  <aside class="panel panel-left" id="dpPanel" aria-label="Demand points">
    <div class="brand">
      <img src="imgs/logo.png" alt="Aerosynergy Solutions">
      <span>Demand point<br>mapping</span>
      <button class="btn panel-toggle" id="dpToggle" type="button">Details</button>
    </div>
    <div class="panel-scroll">
      <form class="search" id="dpSearch" autocomplete="off">
        <select id="dpSearchBy" aria-label="Search by">
          <option value="device">Device ID</option>
          <option value="meter">Meter no</option>
        </select>
        <input id="dpSearchQ" list="dpSuggest" placeholder="Find a demand point" aria-label="Find a demand point">
        <button type="submit">Find</button>
        <datalist id="dpSuggest"></datalist>
      </form>

      <div class="counts" aria-live="polite">
        <div class="count"><b id="cntNo">0</b><i class="dot red"></i><span>without meter</span></div>
        <div class="count"><b id="cntYes">0</b><i class="dot indigo"></i><span>with meter</span></div>
      </div>

      <div class="empty" id="dpEmpty">
        <strong>No demand point selected</strong>
        Click a point on the map to see and edit its details, or choose Add point and click where the new one belongs.
      </div>

      <form id="dpForm" hidden autocomplete="off">
        <div class="tag" id="dpTag">
          <div class="id" id="dpDevice"></div>
          <div class="where" id="dpWhere"></div>
          <div class="where" id="dpOwner"></div>
        </div>
        <input type="hidden" name="p_id" id="f_pid">

        <label class="field"><span>Meter no</span>
          <input class="input" name="meter_no" id="f_meter" placeholder="Leave empty if there is no meter yet">
        </label>
        <div class="note" id="meterNote">Several meters on one point? Separate them with commas.</div>

        <div class="row2">
          <label class="field"><span>Status</span>
            <select class="input" name="status" id="f_status">
              <option value=""></option>
              <option>Existing</option><option>Abandoned</option><option>Inactive</option><option>Proposed</option>
              <option>Proposed Abandon</option><option>Proposed Remove</option><option>Proposed Replace</option>
              <option>Removed</option><option>Temporary</option>
            </select>
          </label>
          <label class="field"><span>DB operation</span>
            <select class="input" name="db_oper" id="f_dbop"><option value=""></option><option>insert</option></select>
          </label>
        </div>
        <div class="row2">
          <label class="field"><span>House no</span><input class="input" name="house_no" id="f_house" maxlength="50"></label>
          <label class="field"><span>Dist. transformer</span><input class="input" name="dist_tranx" id="f_tranx" maxlength="20"></label>
        </div>
        <label class="field"><span>Street</span><input class="input" name="str_name" id="f_street" maxlength="100"></label>
        <label class="field"><span>Remarks</span><input class="input" name="remarks" id="f_remarks" maxlength="100"></label>
        <label class="field"><span>Comment</span><textarea class="input" name="comment" id="f_comment" maxlength="255"></textarea></label>
        <label class="field"><span>Meter list (CSV, optional)</span>
          <input class="input" type="file" name="file" id="f_file" accept=".csv,text/csv">
        </label>
        <div class="note">One meter number per row, first row is a heading. Those customers are linked to this point.</div>

        <div class="actions">
          <button class="btn btn-primary grow" type="submit" id="btnSave">Save changes</button>
          <button class="btn" type="button" id="btnMove">Move</button>
          <button class="btn btn-danger" type="button" id="btnDelete">Delete</button>
        </div>
      </form>
    </div>
  </aside>

  <!-- map -->
  <main class="map-wrap">
    <div id="map"></div>

    <div class="rail" role="toolbar" aria-label="Map tools">
      <button class="tool" type="button" data-mode="select" aria-pressed="true" title="Select and edit points (S)">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"><path d="M4 2.5l11 6.2-4.9 1.3 2.9 5.4-2 1.1-2.9-5.4L4.6 15z"/></svg>
        <span class="t">Select</span></button>
      <button class="tool" type="button" data-mode="add" aria-pressed="false" title="Add a demand point (A)">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><path d="M10 18s5.5-5 5.5-9.2A5.5 5.5 0 004.5 8.8C4.5 13 10 18 10 18z" stroke-linejoin="round"/><path d="M10 6.3v5M7.5 8.8h5"/></svg>
        <span class="t">Add point</span></button>
      <hr>
      <button class="tool" type="button" data-mode="line" aria-pressed="false" title="Draw a line that new points snap onto (L)">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><path d="M4 15l5-8 3 4 4-6"/><circle cx="4" cy="15" r="1.6" fill="currentColor"/><circle cx="16" cy="5" r="1.6" fill="currentColor"/></svg>
        <span class="t">Snap line</span></button>
      <button class="tool" type="button" id="btnClearLine" hidden title="Remove the snap line">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><path d="M5 5l10 10M15 5L5 15"/></svg>
        <span class="t">Clear line</span></button>
    </div>

    <div class="hint" id="hint" hidden></div>

    <div class="topright">
      <button class="chip" type="button" id="btnCustomers" aria-pressed="false">Customers</button>
      <a class="chip" href="dashboard.php">Dashboard</a>
      <?php if ($isAdmin): ?><a class="chip" href="users.php">Users</a><?php endif; ?>
      <span class="chip" title="Signed in"><?php echo htmlspecialchars($userName); ?></span>
      <a class="chip" href="services/api.php?action=logout">Sign out</a>
    </div>

    <div class="layers" id="layers">
      <h3>Map layers</h3>
      <div class="seg" role="radiogroup" aria-label="Basemap">
        <label><input type="radio" name="base" value="sat" checked><span>Satellite</span></label>
        <label><input type="radio" name="base" value="osm"><span>Street</span></label>
      </div>
      <label class="layer"><input type="checkbox" data-layer="roads" checked><i class="swatch-line" style="border-top-color:#ffd36b;border-top-width:3px"></i>Roads</label>
      <label class="layer"><input type="checkbox" data-layer="boundary" checked><i class="swatch-line"></i>LV boundary</label>
      <label class="layer"><input type="checkbox" data-layer="labels" checked><i class="swatch-line" style="border-top-style:dotted"></i>Boundary names</label>
      <label class="layer"><input type="checkbox" data-layer="dpNo" checked><i class="dot red"></i>Points without meter</label>
      <label class="layer"><input type="checkbox" data-layer="dpYes" checked><i class="dot indigo"></i>Points with meter</label>
      <label class="layer"><input type="checkbox" data-layer="customer" checked><i class="dot green"></i>Customers<span class="muted">zoom 11+</span></label>
    </div>

    <div class="toasts" id="toasts" aria-live="polite"></div>
  </main>

  <!-- customers -->
  <aside class="panel panel-right" id="custPanel" aria-label="Customer details" hidden>
    <div class="panel-head">
      <h2 class="section-title">Customer details</h2>
      <button class="icon-btn" type="button" id="custClose" aria-label="Close customer details">&times;</button>
    </div>
    <div class="panel-scroll">
      <form class="search" id="custSearch" autocomplete="off" style="grid-template-columns:1fr auto">
        <input id="custQ" list="custSuggest" placeholder="Meter no" aria-label="Find a customer by meter no">
        <button type="submit">Find</button>
        <datalist id="custSuggest"></datalist>
      </form>
      <div class="empty" id="custEmpty"></div>
      <div id="custPick" hidden>
        <p class="pick-title" id="custPickTitle"></p>
        <div class="pick-list" id="custPickList"></div>
      </div>
      <div class="cust-actions" id="custActions" hidden>
        <div class="actions">
          <button class="btn" type="button" id="custMoveBtn" title="Click the map, or drag the green marker">Move</button>
          <button class="btn" type="button" id="custRestore" hidden>Put back</button>
        </div>
        <p class="note" id="custMovedNote" hidden></p>
        <div class="move-bar" id="custMoveBar" hidden>
          <span id="custMoveText"></span>
          <div class="actions">
            <button class="btn btn-primary" type="button" id="custMoveSave">Save position</button>
            <button class="btn" type="button" id="custMoveCancel">Cancel</button>
          </div>
        </div>
      </div>
      <dl class="kv" id="custKv" hidden></dl>
    </div>
  </aside>
</div>

<dialog id="confirmDlg">
  <h3 id="confirmTitle"></h3>
  <p id="confirmText"></p>
  <div class="actions" style="justify-content:flex-end">
    <button class="btn" type="button" id="confirmNo">Keep it</button>
    <button class="btn btn-solid-danger" type="button" id="confirmYes">Delete</button>
  </div>
</dialog>

<script>window.SYNERGY = { userId: <?php echo $userId; ?> };</script>
<script src="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.js"></script>
<script src="scripts/app.js?v=12"></script>
</body>
</html>
