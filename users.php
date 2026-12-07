<?php
$pageTitle = 'Users'; $page = 'users';
include __DIR__ . '/partials/page_start.php';
if (!$isAdmin) { echo '<div class="page-head"><div><h1>Users</h1><p>Only an admin can manage users.</p></div></div></main></body></html>'; exit; }
?>
  <div class="page-head">
    <div>
      <h1>Users</h1>
      <p>Only admins can create accounts. Each user sees and edits their own demand points.</p>
    </div>
  </div>

  <div class="two">
    <section class="panel-box">
      <h2>All users</h2>
      <table class="tbl">
        <thead><tr><th>Username</th><th>Email</th><th>Role</th><th class="num">Points</th><th>Created</th><th></th></tr></thead>
        <tbody id="rows"><tr class="empty-row"><td colspan="6">Loading…</td></tr></tbody>
      </table>
    </section>

    <form class="create" id="createForm" autocomplete="off">
      <h2>Create a user</h2>
      <label class="field"><span>Username</span><input class="input" name="user_name" required pattern="[A-Za-z0-9._\-]{3,50}" maxlength="50" autocomplete="off"></label>
      <div class="note">3 to 50 letters, numbers, dots, dashes or underscores.</div>
      <label class="field"><span>Email (optional)</span><input class="input" type="email" name="email" maxlength="100" autocomplete="off"></label>
      <label class="field"><span>Password</span>
        <span class="pw"><input class="input" name="password" id="newPw" type="text" minlength="8" required autocomplete="new-password"><button class="btn" type="button" id="genPw">Generate</button></span>
      </label>
      <div class="note">At least 8 characters. Give it to the user; they can't see it again here.</div>
      <label class="field"><span>Role</span>
        <select class="input" name="role"><option value="user">User: maps demand points</option><option value="admin">Admin: also manages users</option></select>
      </label>
      <div class="form-error" id="createErr" hidden></div>
      <div class="form-ok" id="createOk" hidden></div>
      <div class="actions"><button class="btn btn-primary grow" type="submit">Create user</button></div>
    </form>
  </div>
</main>

<dialog id="pwDlg">
  <form method="dialog" id="pwForm">
    <h3 id="pwTitle">Set a new password</h3>
    <p>The user signs in with this password from now on.</p>
    <label class="field"><span>New password</span>
      <span class="pw"><input class="input" id="pwInput" type="text" minlength="8" required autocomplete="new-password"><button class="btn" type="button" id="pwGen">Generate</button></span>
    </label>
    <div class="form-error" id="pwErr" hidden></div>
    <div class="actions" style="justify-content:flex-end">
      <button class="btn" type="button" id="pwCancel">Cancel</button>
      <button class="btn btn-primary" type="submit">Save password</button>
    </div>
  </form>
</dialog>
<div class="toasts" id="toasts" aria-live="polite" style="position:fixed"></div>

<script>
(function () {
  var $ = function (id) { return document.getElementById(id); };
  var me = null;
  function api(action, data) {
    var opt = { credentials: 'same-origin' };
    if (data) { var f = new FormData(); Object.keys(data).forEach(function (k) { f.append(k, data[k]); }); opt.method = 'POST'; opt.body = f; }
    return fetch('services/api.php?action=' + action, opt).then(function (r) {
      if (r.status === 401) { location.href = 'login/loginform.php'; throw new Error('Signed out'); }
      return r.json();
    }).then(function (d) { if (!d.ok) throw new Error(d.error || 'Something went wrong.'); return d; });
  }
  function toast(msg, err) { var el = document.createElement('div'); el.className = 'toast' + (err ? ' error' : ''); el.textContent = msg; $('toasts').appendChild(el); setTimeout(function () { el.remove(); }, err ? 7000 : 3500); }
  function genPassword() {
    var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789', a = new Uint32Array(12), s = '';
    crypto.getRandomValues(a); a.forEach(function (n) { s += chars[n % chars.length]; }); return s;
  }
  function btn(label, cls, fn) { var b = document.createElement('button'); b.type = 'button'; b.className = 'btn' + (cls ? ' ' + cls : ''); b.textContent = label; b.onclick = fn; return b; }
  function badge(text, cls) { var b = document.createElement('span'); b.className = 'badge' + (cls ? ' ' + cls : ''); b.textContent = text; return b; }

  function load() {
    return api('users').then(function (d) {
      me = d.me;
      var body = $('rows'); body.innerHTML = '';
      d.users.forEach(function (u) {
        var tr = document.createElement('tr'), self = +u.id === me, on = u.active === 't';
        if (!on) tr.className = 'off';
        var td = document.createElement('td'); td.textContent = u.user_name;
        if (self) td.appendChild(badge('you', 'plain'));
        if (!on) td.appendChild(badge('switched off', 'off'));
        tr.appendChild(td);
        td = document.createElement('td'); td.textContent = u.email || '–'; tr.appendChild(td);
        td = document.createElement('td'); td.textContent = u.role === 'admin' ? 'Admin' : 'User'; tr.appendChild(td);
        td = document.createElement('td'); td.className = 'num'; td.textContent = Number(u.points).toLocaleString('en-MY'); tr.appendChild(td);
        td = document.createElement('td'); td.textContent = (u.created || '–') + (u.created_by ? ' by ' + u.created_by : ''); tr.appendChild(td);
        td = document.createElement('td'); var box = document.createElement('div'); box.className = 'actions';
        box.appendChild(btn('Password', '', function () { openPw(u); }));
        if (!self) {
          box.appendChild(btn(u.role === 'admin' ? 'Make user' : 'Make admin', '', function () {
            update(u, { role: u.role === 'admin' ? 'user' : 'admin' }, u.user_name + (u.role === 'admin' ? ' is now a user' : ' is now an admin'));
          }));
          box.appendChild(btn(on ? 'Switch off' : 'Switch on', on ? 'btn-danger' : '', function () {
            update(u, { active: on ? '0' : '1' }, u.user_name + (on ? ' is switched off and can no longer sign in' : ' can sign in again'));
          }));
        }
        td.appendChild(box); tr.appendChild(td);
        body.appendChild(tr);
      });
    }).catch(function (e) { if (e.message !== 'Signed out') toast(e.message, true); });
  }
  function update(u, changes, done) {
    changes.id = u.id;
    api('user_update', changes).then(function () { toast(done); load(); }).catch(function (e) { toast(e.message, true); });
  }

  // create
  $('genPw').onclick = function () { $('newPw').value = genPassword(); };
  $('createForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var f = e.target, data = { user_name: f.user_name.value.trim(), email: f.email.value.trim(), password: f.password.value, role: f.role.value };
    $('createErr').hidden = true; $('createOk').hidden = true;
    api('user_create', data).then(function (d) {
      $('createOk').textContent = 'Created ' + d.user.user_name + '. Password: ' + data.password + ' (copy it now; it is not shown again).';
      $('createOk').hidden = false;
      f.reset(); load();
    }).catch(function (err) { $('createErr').textContent = err.message; $('createErr').hidden = false; });
  });

  // reset password
  var pwUser = null;
  function openPw(u) { pwUser = u; $('pwTitle').textContent = 'New password for ' + u.user_name; $('pwInput').value = ''; $('pwErr').hidden = true; $('pwDlg').showModal(); $('pwInput').focus(); }
  $('pwGen').onclick = function () { $('pwInput').value = genPassword(); };
  $('pwCancel').onclick = function () { $('pwDlg').close(); };
  $('pwForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var pw = $('pwInput').value;
    api('user_update', { id: pwUser.id, password: pw }).then(function () {
      $('pwDlg').close(); toast('Password changed for ' + pwUser.user_name + '. New password: ' + pw);
    }).catch(function (err) { $('pwErr').textContent = err.message; $('pwErr').hidden = false; });
  });
  load();
})();
</script>
</body>
</html>
