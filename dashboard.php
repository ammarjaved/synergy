<?php
$pageTitle = 'Dashboard'; $page = 'dashboard';
include __DIR__ . '/partials/page_start.php';
?>
  <div class="page-head">
    <div>
      <h1>Dashboard</h1>
      <p id="todayLine">Demand points added by <?php echo $isAdmin ? 'each user' : 'you'; ?>.</p>
    </div>
  </div>

  <form class="filter" id="filter">
    <label><span>From</span><input class="input" type="date" id="from" required></label>
    <label><span>To</span><input class="input" type="date" id="to" required></label>
    <button class="btn btn-primary" type="submit">Show</button>
    <div class="presets" role="group" aria-label="Quick dates">
      <button class="btn" type="button" data-preset="today">Today</button>
      <button class="btn" type="button" data-preset="yesterday">Yesterday</button>
      <button class="btn" type="button" data-preset="7">Last 7 days</button>
      <button class="btn" type="button" data-preset="30">Last 30 days</button>
      <button class="btn" type="button" data-preset="month">This month</button>
    </div>
  </form>

  <div class="stats" aria-live="polite">
    <div class="stat lead">
      <div class="n" id="sRange">–</div>
      <div class="l" id="sRangeLabel">Demand points added</div>
      <div class="split"><span><i class="dot indigo"></i><b id="sRangeYes">–</b> with meter</span><span><i class="dot red"></i><b id="sRangeNo">–</b> without</span></div>
    </div>
    <div class="stat"><div class="n" id="sToday">–</div><div class="l">Added today</div><div class="s" id="sTodayDate"></div></div>
    <div class="stat"><div class="n" id="sTotal">–</div><div class="l">Demand points in total</div><div class="s" id="sTotalMeter"></div></div>
    <div class="stat" id="usersStat"<?php echo $isAdmin ? '' : ' hidden'; ?>><div class="n" id="sUsers">–</div><div class="l">Users</div><div class="s" id="sUsersSub"></div></div>
  </div>

  <div class="two">
    <section class="panel-box">
      <h2><?php echo $isAdmin ? 'By user' : 'Your work'; ?></h2>
      <table class="tbl">
        <thead><tr><th>User</th><th class="num" id="thRange">Selected dates</th><th class="num">With meter</th><th class="num">Today</th><th class="num">All time</th><th>Last added</th></tr></thead>
        <tbody id="userRows"><tr class="empty-row"><td colspan="6">Loading…</td></tr></tbody>
        <tfoot id="userFoot"></tfoot>
      </table>
    </section>
    <section class="panel-box">
      <h2>By day</h2>
      <table class="tbl">
        <thead><tr><th>Date</th><th class="num">Added</th></tr></thead>
        <tbody id="dayRows"></tbody>
      </table>
    </section>
  </div>
</main>
<div class="toasts" id="toasts" aria-live="polite" style="position:fixed"></div>
<script>
(function () {
  var $ = function (id) { return document.getElementById(id); };
  var fmt = new Intl.NumberFormat('en-MY');
  var today = null;
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
  function parse(s) { var p = s.split('-'); return new Date(+p[0], p[1] - 1, +p[2]); }
  function nice(s, withYear) { return parse(s).toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: withYear === false ? undefined : 'numeric' }); }
  function cell(row, text, cls) { var td = document.createElement('td'); td.textContent = text; if (cls) td.className = cls; row.appendChild(td); return td; }
  function toast(msg) { var el = document.createElement('div'); el.className = 'toast error'; el.textContent = msg; $('toasts').appendChild(el); setTimeout(function () { el.remove(); }, 6000); }

  function load(from, to) {
    var url = 'services/api.php?action=dashboard' + (from ? '&from=' + from + '&to=' + to : '');
    fetch(url, { credentials: 'same-origin' }).then(function (r) {
      if (r.status === 401) { location.href = 'login/loginform.php'; throw new Error('Signed out'); }
      return r.json();
    }).then(function (d) {
      if (!d.ok) throw new Error(d.error);
      today = d.today;
      $('from').value = d.from; $('to').value = d.to;
      var single = d.from === d.to;
      var label = single ? (d.from === d.today ? 'today' : nice(d.from)) : nice(d.from) + ' to ' + nice(d.to);
      $('todayLine').textContent = 'Today is ' + nice(d.today) + '.';
      var t = d.totals;
      $('sRange').textContent = fmt.format(t.in_range);
      $('sRangeLabel').textContent = 'Demand points added ' + (single && d.from === d.today ? 'today' : (single ? 'on ' : '') + label);
      $('sRangeYes').textContent = fmt.format(t.in_range_with_meter);
      $('sRangeNo').textContent = fmt.format(t.in_range - t.in_range_with_meter);
      $('sToday').textContent = fmt.format(t.today);
      $('sTodayDate').textContent = nice(d.today);
      $('sTotal').textContent = fmt.format(t.points);
      $('sTotalMeter').textContent = fmt.format(t.with_meter) + ' with meter, ' + fmt.format(t.points - t.with_meter) + ' without';
      if (d.is_admin) { $('sUsers').textContent = fmt.format(t.users); $('sUsersSub').textContent = fmt.format(t.active_users) + ' active, ' + fmt.format(t.admins) + (t.admins === 1 ? ' admin' : ' admins'); }
      $('thRange').textContent = single ? (d.from === d.today ? 'Selected (today)' : nice(d.from, false)) : 'Selected dates';

      var body = $('userRows'); body.innerHTML = '';
      var sum = { in_range: 0, in_range_with_meter: 0, today: 0, total: 0 };
      d.users.forEach(function (u) {
        var tr = document.createElement('tr');
        if (u.active !== 't') tr.className = 'off';
        var name = cell(tr, u.user_name);
        if (u.role === 'admin') { var b = document.createElement('span'); b.className = 'badge'; b.textContent = 'admin'; name.appendChild(b); }
        if (u.active !== 't') { var o = document.createElement('span'); o.className = 'badge off'; o.textContent = 'switched off'; name.appendChild(o); }
        cell(tr, fmt.format(+u.in_range), 'num'); cell(tr, fmt.format(+u.in_range_with_meter), 'num');
        cell(tr, fmt.format(+u.today), 'num'); cell(tr, fmt.format(+u.total), 'num'); cell(tr, u.last_added || '–');
        ['in_range', 'in_range_with_meter', 'today', 'total'].forEach(function (k) { sum[k] += +u[k]; });
        body.appendChild(tr);
      });
      if (!d.users.length) body.innerHTML = '<tr class="empty-row"><td colspan="6">No users yet.</td></tr>';
      var foot = $('userFoot'); foot.innerHTML = '';
      if (d.users.length > 1) {
        var tr = document.createElement('tr');
        cell(tr, 'All users'); cell(tr, fmt.format(sum.in_range), 'num'); cell(tr, fmt.format(sum.in_range_with_meter), 'num');
        cell(tr, fmt.format(sum.today), 'num'); cell(tr, fmt.format(sum.total), 'num'); cell(tr, '');
        foot.appendChild(tr);
      }

      var days = $('dayRows'); days.innerHTML = '';
      d.days.slice().reverse().forEach(function (x) {
        var tr = document.createElement('tr');
        cell(tr, nice(x.day) + (x.day === d.today ? ' (today)' : '')); cell(tr, fmt.format(+x.points), 'num');
        days.appendChild(tr);
      });
      if (!d.days.length) days.innerHTML = '<tr class="empty-row"><td colspan="2">Pick a range of a year or less to see each day.</td></tr>';
      markPreset(d.from, d.to);
    }).catch(function (e) { if (e.message !== 'Signed out') toast(e.message || 'Could not load the dashboard.'); });
  }

  function range(preset) {
    var t = parse(today), f = new Date(t), e = new Date(t);
    if (preset === 'yesterday') { f.setDate(t.getDate() - 1); e = new Date(f); }
    else if (preset === '7') f.setDate(t.getDate() - 6);
    else if (preset === '30') f.setDate(t.getDate() - 29);
    else if (preset === 'month') f.setDate(1);
    return [iso(f), iso(e)];
  }
  function markPreset(from, to) {
    document.querySelectorAll('[data-preset]').forEach(function (b) { var r = range(b.dataset.preset); b.setAttribute('aria-pressed', String(r[0] === from && r[1] === to)); });
  }
  document.querySelectorAll('[data-preset]').forEach(function (b) {
    b.addEventListener('click', function () { var r = range(b.dataset.preset); load(r[0], r[1]); });
  });
  $('filter').addEventListener('submit', function (e) { e.preventDefault(); load($('from').value, $('to').value); });
  load();
})();
</script>
</body>
</html>
