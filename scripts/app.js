/* Synergy demand point app: MapLibre GL JS front end. Data comes from services/api.php and services/tiles.php. */
(function () {
  'use strict';

  var API = 'services/api.php';
  var TILES = new URL('services/tiles.php', location.href).href;
  var HOME_BOUNDS = [[101.473, 2.976], [101.670, 3.197]];   // extent of lv_boundary: Petaling Jaya and Shah Alam
  var EMPTY = { type: 'FeatureCollection', features: [] };
  var $ = function (id) { return document.getElementById(id); };

  var state = { mode: 'select', selected: null, snapLine: null, drawing: [], points: EMPTY, customers: 0, base: 'sat' };

  /* ---------- helpers ---------- */
  function api(action, params, post) {
    var url = API + '?action=' + encodeURIComponent(action);
    var opt = { credentials: 'same-origin' };
    if (post) {
      opt.method = 'POST';
      if (params instanceof FormData) { opt.body = params; }
      else { var fd = new FormData(); Object.keys(params || {}).forEach(function (k) { fd.append(k, params[k]); }); opt.body = fd; }
    } else {
      Object.keys(params || {}).forEach(function (k) { url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); });
    }
    return fetch(url, opt).then(function (res) {
      if (res.status === 401 && action !== 'login') { location.href = 'login/loginform.php'; throw new Error('Signed out'); }
      return res.json().catch(function () { throw new Error('The server sent an unreadable reply.'); }).then(function (data) {
        if (!res.ok || (data && data.ok === false)) throw new Error((data && data.error) || 'Something went wrong on the server.');
        return data;
      });
    });
  }
  function toast(msg, isError) {
    var el = document.createElement('div');
    el.className = 'toast' + (isError ? ' error' : '');
    el.textContent = msg;
    $('toasts').appendChild(el);
    setTimeout(function () { el.remove(); }, isError ? 7000 : 3500);
  }
  function oops(err) { if (err && err.message !== 'Signed out') toast(err.message || String(err), true); }
  function debounce(fn, ms) { var t; return function () { var a = arguments, c = this; clearTimeout(t); t = setTimeout(function () { fn.apply(c, a); }, ms); }; }
  function coordText(lng, lat) {
    return Math.abs(lat).toFixed(5) + '° ' + (lat >= 0 ? 'N' : 'S') + ', ' + Math.abs(lng).toFixed(5) + '° ' + (lng >= 0 ? 'E' : 'W');
  }
  function store(key, value) {
    try { if (value === undefined) return JSON.parse(localStorage.getItem(key)); localStorage.setItem(key, JSON.stringify(value)); } catch (e) { return null; }
  }
  function confirmDelete(title, text) {
    return new Promise(function (resolve) {
      var dlg = $('confirmDlg');
      $('confirmTitle').textContent = title; $('confirmText').textContent = text;
      function done(v) { $('confirmYes').onclick = $('confirmNo').onclick = dlg.oncancel = null; dlg.close(); resolve(v); }
      $('confirmYes').onclick = function () { done(true); };
      $('confirmNo').onclick = function () { done(false); };
      dlg.oncancel = function () { done(false); };
      dlg.showModal();
    });
  }

  /* ---------- map ---------- */
  // road width at a given zoom, by class: [major, minor] widths are interpolated between
  function ROAD_W(minor, major) {
    return ['match', ['get', 'highway'],
      ['motorway', 'trunk'], major,
      ['primary', 'secondary', 'motorway_link', 'trunk_link'], major * 0.8,
      ['primary_link', 'secondary_link', 'tertiary', 'tertiary_link'], major * 0.6,
      ['service'], minor * 0.6,
      minor];
  }
  var ROAD_COLOR = ['match', ['get', 'highway'],
    ['motorway', 'motorway_link', 'trunk', 'trunk_link'], '#ff9a4d',
    ['primary', 'primary_link', 'secondary', 'secondary_link'], '#ffd36b',
    '#ffffff'];
  var GROUP_RADIUS = ['interpolate', ['linear'], ['sqrt', ['get', 'n']], 1, 1.2, 6, 2.6, 20, 4.2];   // grouped customers
  var saved = store('synergy.view.pjsa');
  var mapOptions = {
    container: 'map',
    attributionControl: { compact: true },
    maxZoom: 21,
    style: {
      version: 8,
      glyphs: 'https://demotiles.maplibre.org/font/{fontstack}/{range}.pbf',
      sources: {
        sat: { type: 'raster', tileSize: 256, maxzoom: 19, attribution: 'Imagery &copy; Esri, Maxar, Earthstar Geographics',
               tiles: ['https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}'] },
        osm: { type: 'raster', tileSize: 256, maxzoom: 19, attribution: '&copy; OpenStreetMap contributors',
               tiles: ['https://tile.openstreetmap.org/{z}/{x}/{y}.png'] },
        boundary: { type: 'vector', minzoom: 0, maxzoom: 15, tiles: [TILES + '?l=lv_boundary&z={z}&x={x}&y={y}'] },
        roads: { type: 'vector', minzoom: 10, maxzoom: 15, attribution: 'Roads &copy; OpenStreetMap contributors',
                 tiles: [TILES + '?l=roads&z={z}&x={x}&y={y}'] },
        customer: { type: 'vector', minzoom: 11, maxzoom: 16, tiles: [TILES + '?l=customer&z={z}&x={x}&y={y}'] },
        dp: { type: 'geojson', data: EMPTY },
        sel: { type: 'geojson', data: EMPTY },
        snap: { type: 'geojson', data: EMPTY }
      },
      layers: [
        { id: 'sat', type: 'raster', source: 'sat' },
        { id: 'osm', type: 'raster', source: 'osm', layout: { visibility: 'none' } },
        { id: 'roads-casing', type: 'line', source: 'roads', 'source-layer': 'roads',
          layout: { 'line-join': 'round', 'line-cap': 'round' },
          paint: { 'line-color': 'rgba(16,17,31,0.55)', 'line-width': ['interpolate', ['exponential', 1.6], ['zoom'], 10, ROAD_W(0.6, 1.6), 18, ROAD_W(5, 14)] } },
        { id: 'roads', type: 'line', source: 'roads', 'source-layer': 'roads',
          layout: { 'line-join': 'round', 'line-cap': 'round' },
          paint: { 'line-color': ROAD_COLOR,
                   'line-width': ['interpolate', ['exponential', 1.6], ['zoom'], 10, ROAD_W(0.3, 1), 18, ROAD_W(3, 10)] } },
        // zoom 11-14: grouped dots sized by how many customers they hold; zoom 15+: one dot per customer
        { id: 'customer', type: 'circle', source: 'customer', 'source-layer': 'customer', minzoom: 11,
          paint: { 'circle-color': '#178a5b',
                   'circle-opacity': ['case', ['has', 'n'], 0.75, 1],
                   // blue ring: linked to a demand point; amber ring: moved by hand
                   'circle-stroke-color': ['case', ['==', ['get', 'linked'], true], '#4651c4', ['==', ['get', 'moved'], true], '#f0a202', '#ffffff'],
                   'circle-stroke-width': ['case', ['any', ['==', ['get', 'linked'], true], ['==', ['get', 'moved'], true]], 2, ['has', 'n'], 0.6, 1],
                   'circle-radius': ['interpolate', ['linear'], ['zoom'],
                     11, ['case', ['has', 'n'], GROUP_RADIUS, 3],
                     15, ['case', ['has', 'n'], GROUP_RADIUS, 3],
                     18, ['case', ['has', 'n'], GROUP_RADIUS, 6]] } },
        { id: 'boundary-casing', type: 'line', source: 'boundary', 'source-layer': 'lv_boundary',
          layout: { 'line-join': 'round' },
          paint: { 'line-color': '#10111f', 'line-opacity': 0.55, 'line-width': ['interpolate', ['linear'], ['zoom'], 5, 1.6, 12, 4.5] } },
        { id: 'boundary-line', type: 'line', source: 'boundary', 'source-layer': 'lv_boundary',
          layout: { 'line-join': 'round' },
          paint: { 'line-color': '#ffffff', 'line-width': ['interpolate', ['linear'], ['zoom'], 5, 0.7, 12, 2] } },
        { id: 'boundary-label', type: 'symbol', source: 'boundary', 'source-layer': 'lv_boundary_label', minzoom: 5,
          layout: { 'text-field': ['format', ['get', 'lv_name'], {}, '\n', {}, ['to-string', ['get', 'lv_code']], { 'font-scale': 0.78 }],
                    'text-font': ['Noto Sans Regular'], 'text-max-width': 9, 'symbol-avoid-edges': true, 'text-padding': 6,
                    'text-size': ['interpolate', ['linear'], ['zoom'], 5, 10, 9, 13, 14, 16] },
          paint: { 'text-color': '#ffffff', 'text-halo-color': 'rgba(16,17,31,0.85)', 'text-halo-width': 1.6 } },
        { id: 'roads-label', type: 'symbol', source: 'roads', 'source-layer': 'roads', minzoom: 15,
          filter: ['any', ['has', 'name'], ['has', 'ref']],
          layout: { 'symbol-placement': 'line', 'text-field': ['coalesce', ['get', 'name'], ['get', 'ref']], 'text-font': ['Noto Sans Regular'],
                    'text-size': ['interpolate', ['linear'], ['zoom'], 15, 10.5, 18, 13], 'symbol-spacing': 320, 'text-max-angle': 30 },
          paint: { 'text-color': '#1a1b2e', 'text-halo-color': 'rgba(255,255,255,0.92)', 'text-halo-width': 1.6 } },
        { id: 'snap-line', type: 'line', source: 'snap', filter: ['==', ['geometry-type'], 'LineString'],
          layout: { 'line-cap': 'round', 'line-join': 'round' },
          paint: { 'line-color': '#f0a202', 'line-width': 3, 'line-dasharray': [1.5, 1.5] } },
        { id: 'snap-vertex', type: 'circle', source: 'snap', filter: ['==', ['geometry-type'], 'Point'],
          paint: { 'circle-radius': 4, 'circle-color': '#ffffff', 'circle-stroke-color': '#f0a202', 'circle-stroke-width': 2.5 } },
        { id: 'dp-no', type: 'circle', source: 'dp', filter: ['!', ['get', 'has_meter']], paint: dpPaint('#d81f2a') },
        { id: 'dp-yes', type: 'circle', source: 'dp', filter: ['get', 'has_meter'], paint: dpPaint('#4651c4') },
        { id: 'dp-selected', type: 'circle', source: 'sel',
          paint: { 'circle-radius': ['interpolate', ['linear'], ['zoom'], 5, 8, 12, 11, 18, 15], 'circle-color': 'rgba(240,162,2,0.18)',
                   'circle-stroke-color': '#f0a202', 'circle-stroke-width': 3 } },
        { id: 'dp-label', type: 'symbol', source: 'dp', minzoom: 16.5,
          layout: { 'text-field': ['get', 'device_id'], 'text-font': ['Noto Sans Regular'], 'text-size': 12, 'text-offset': [0, 1.3], 'text-anchor': 'top' },
          paint: { 'text-color': '#ffffff', 'text-halo-color': 'rgba(16,17,31,0.85)', 'text-halo-width': 1.5 } }
      ]
    }
  };
  if (saved && saved.center) { mapOptions.center = saved.center; mapOptions.zoom = saved.zoom; }
  else { mapOptions.bounds = HOME_BOUNDS; mapOptions.fitBoundsOptions = { padding: 30 }; }
  var map = new maplibregl.Map(mapOptions);

  function dpPaint(color) {
    return { 'circle-color': color, 'circle-stroke-color': '#ffffff', 'circle-stroke-width': 1.6,
             'circle-radius': ['interpolate', ['linear'], ['zoom'], 5, 3.5, 12, 5.5, 18, 8.5] };
  }
  map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'bottom-right');
  map.addControl(new maplibregl.ScaleControl({ maxWidth: 110 }), 'bottom-right');
  map.on('moveend', function () { var c = map.getCenter(); store('synergy.view.pjsa', { center: [c.lng, c.lat], zoom: map.getZoom() }); });

  var LAYER_GROUPS = { roads: ['roads-casing', 'roads', 'roads-label'], boundary: ['boundary-casing', 'boundary-line'], labels: ['boundary-label'], dpNo: ['dp-no'], dpYes: ['dp-yes'], customer: ['customer'] };
  document.querySelectorAll('[data-layer]').forEach(function (box) {
    box.addEventListener('change', function () {
      LAYER_GROUPS[box.dataset.layer].forEach(function (id) { map.setLayoutProperty(id, 'visibility', box.checked ? 'visible' : 'none'); });
    });
  });
  document.querySelectorAll('input[name="base"]').forEach(function (radio) {
    radio.addEventListener('change', function () { if (radio.checked) setBase(radio.value); });
  });
  function setBase(base) {
    state.base = base; store('synergy.base', base);
    var sat = base === 'sat';
    map.setLayoutProperty('sat', 'visibility', sat ? 'visible' : 'none');
    map.setLayoutProperty('osm', 'visibility', sat ? 'none' : 'visible');
    map.setPaintProperty('boundary-line', 'line-color', sat ? '#ffffff' : '#343da0');
    map.setPaintProperty('roads-casing', 'line-opacity', sat ? 1 : 0.35);
    map.setPaintProperty('boundary-casing', 'line-color', sat ? '#10111f' : '#ffffff');
    map.setPaintProperty('boundary-casing', 'line-opacity', sat ? 0.55 : 0.9);
    ['boundary-label', 'dp-label'].forEach(function (id) {
      map.setPaintProperty(id, 'text-color', sat ? '#ffffff' : '#1a1b2e');
      map.setPaintProperty(id, 'text-halo-color', sat ? 'rgba(16,17,31,0.85)' : 'rgba(255,255,255,0.9)');
    });
  }

  /* ---------- modes ---------- */
  var HINTS = {
    add: function () { return state.snapLine ? 'Click the map to add a demand point. It will snap onto your line.' : 'Click the map where the new demand point belongs.'; },
    line: function () { return 'Click each corner of the snap line. Double-click the last corner to finish.'; },
    move: function () { return 'Click the new location for ' + (state.selected ? state.selected.device_id : 'the point') + '. Press Esc to cancel.'; },
    custmove: function () { return 'Click where meter ' + (cust ? cust.device_no : '') + ' belongs, or drag its green marker. Press Esc to stop.'; }
  };
  function setMode(mode) {
    if (state.mode === 'line' && mode !== 'line') { state.drawing = []; }
    state.mode = mode;
    renderSnap();
    document.querySelectorAll('.tool[data-mode]').forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.mode === mode)); });
    var c = map.getContainer().classList;
    ['map-add', 'map-line', 'map-move', 'map-custmove'].forEach(function (k) { c.remove(k); });
    if (mode !== 'select') c.add('map-' + mode);
    if (mode === 'line') map.doubleClickZoom.disable(); else map.doubleClickZoom.enable();
    var hint = $('hint');
    if (HINTS[mode]) { hint.textContent = HINTS[mode](); hint.hidden = false; } else { hint.hidden = true; }
  }
  document.querySelectorAll('.tool[data-mode]').forEach(function (b) {
    b.addEventListener('click', function () { setMode(state.mode === b.dataset.mode ? 'select' : b.dataset.mode); });
  });
  $('btnClearLine').addEventListener('click', function () { state.snapLine = null; state.drawing = []; setMode(state.mode === 'line' ? 'select' : state.mode); toast('Snap line removed'); });
  document.addEventListener('keydown', function (e) {
    var typing = /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName);
    if (e.key === 'Escape' && !$('confirmDlg').open) { setMode('select'); return; }
    if (typing || e.ctrlKey || e.metaKey || e.altKey) return;
    if (e.key === 'Enter' && state.mode === 'line') { finishLine(); return; }
    var k = e.key.toLowerCase();
    if (k === 's') setMode('select'); else if (k === 'a') setMode('add'); else if (k === 'l') setMode('line');
  });

  function renderSnap() {
    if (!map.getSource('snap')) return;
    var feats = [];
    var coords = state.mode === 'line' ? state.drawing : (state.snapLine || []);
    if (coords.length >= 2) feats.push({ type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates: coords } });
    coords.forEach(function (c) { feats.push({ type: 'Feature', properties: {}, geometry: { type: 'Point', coordinates: c } }); });
    map.getSource('snap').setData({ type: 'FeatureCollection', features: feats });
    $('btnClearLine').hidden = !state.snapLine;
  }
  function finishLine() {
    var pts = state.drawing.filter(function (c, i, a) {       // a double-click adds its corner twice
      if (!i) return true;
      var p = map.project(c), q = map.project(a[i - 1]);
      return Math.abs(p.x - q.x) > 2 || Math.abs(p.y - q.y) > 2;
    });
    if (pts.length < 2) { toast('A snap line needs at least two corners.', true); return; }
    state.snapLine = pts; state.drawing = [];
    setMode('add');
    toast('Snap line set. New points snap onto it.');
  }

  /* ---------- demand points ---------- */
  function loadPoints() {
    return api('points').then(function (fc) {
      state.points = fc;
      map.getSource('dp').setData(fc);
      var yes = fc.features.filter(function (f) { return f.properties.has_meter; }).length;
      $('cntYes').textContent = yes; $('cntNo').textContent = fc.features.length - yes;
      if (state.selected) {
        var f = findPoint(state.selected.p_id);
        if (f) markSelected(f); else clearSelection();
      }
      return fc;
    });
  }
  function findPoint(pid) {
    for (var i = 0; i < state.points.features.length; i++) if (String(state.points.features[i].properties.p_id) === String(pid)) return state.points.features[i];
    return null;
  }
  function markSelected(f) {
    map.getSource('sel').setData({ type: 'FeatureCollection', features: [{ type: 'Feature', properties: {}, geometry: f.geometry }] });
    $('dpWhere').textContent = coordText(f.geometry.coordinates[0], f.geometry.coordinates[1]);
    $('dpTag').className = 'tag ' + (f.properties.has_meter ? 'has-meter' : 'no-meter');
  }
  function setSelect(el, value) {
    value = value || '';
    if (!Array.prototype.some.call(el.options, function (o) { return o.value === value; })) el.add(new Option(value, value));
    el.value = value;
  }
  function selectPoint(pid, focusMeter) {
    var f = findPoint(pid);
    if (!f) return;
    var p = f.properties;
    state.selected = p;
    $('dpEmpty').hidden = true; $('dpForm').hidden = false;
    $('dpPanel').classList.remove('collapsed');
    $('dpDevice').textContent = p.device_id || 'No Device ID';
    $('f_pid').value = p.p_id;
    $('f_meter').value = p.meter_no || '';
    setSelect($('f_status'), p.status); setSelect($('f_dbop'), p.db_oper);
    $('f_house').value = p.house_no || ''; $('f_street').value = p.str_name || ''; $('f_tranx').value = p.dist_tranx || '';
    $('f_remarks').value = p.remarks || ''; $('f_comment').value = p.comment || ''; $('f_file').value = '';
    meterNote('Several meters on one point? Separate them with commas.');
    // everyone sees every point; only the person who added it (or an admin) can change it
    var editable = p.can_edit !== false;
    $('dpOwner').textContent = 'Added by ' + (p.added_by || 'unknown user') + (editable ? '' : '. Only they or an admin can change it.');
    $('dpForm').querySelectorAll('input, select, textarea').forEach(function (el) { if (el.type !== 'hidden') el.disabled = !editable; });
    $('btnSave').hidden = $('btnMove').hidden = $('btnDelete').hidden = !editable;
    if (!editable) meterNote('');
    markSelected(f);
    if (focusMeter && editable) $('f_meter').focus();
  }
  function clearSelection() {
    state.selected = null;
    map.getSource('sel').setData(EMPTY);
    $('dpForm').hidden = true; $('dpEmpty').hidden = false;
  }
  function meterNote(text, cls) { var n = $('meterNote'); n.textContent = text; n.className = 'note' + (cls ? ' ' + cls : ''); }

  function addPoint(lngLat) {
    var params = { lng: lngLat.lng, lat: lngLat.lat };
    if (state.snapLine) params.line = JSON.stringify({ type: 'LineString', coordinates: state.snapLine });
    setMode('select');
    api('point_add', params, true).then(function (r) {
      return loadPoints().then(function () {
        selectPoint(r.point.p_id, true);
        $('f_dbop').value = 'insert';
        toast('Added ' + r.point.device_id + '. Fill in its details and save.');
      });
    }).catch(oops);
  }
  function movePoint(lngLat) {
    var p = state.selected; setMode('select');
    if (!p) return;
    api('point_move', { p_id: p.p_id, lng: lngLat.lng, lat: lngLat.lat }, true).then(function () {
      return loadPoints().then(function () { toast('Moved ' + p.device_id); });
    }).catch(oops);
  }

  $('f_meter').addEventListener('input', debounce(function () {
    var first = $('f_meter').value.split(',')[0].trim();
    if (!first) { meterNote('Several meters on one point? Separate them with commas.'); return; }
    if (first.length < 4) { meterNote('Keep typing: a meter number has at least 4 characters.'); return; }
    api('meter_check', { meter: first, p_id: $('f_pid').value }).then(function (r) {
      if ($('f_meter').value.split(',')[0].trim() !== r.meter) return;
      if (!r.available) { meterNote('Meter ' + r.meter + ' is already on ' + r.taken_by + '.', 'bad'); return; }
      if (r.customer) {
        if (r.customer.house_no) $('f_house').value = r.customer.house_no;
        if (r.customer.street) $('f_street').value = r.customer.street;
        meterNote('Meter is free. House no and street filled from the customer record.', 'good');
      } else { meterNote('Meter is free to use.', 'good'); }
    }).catch(oops);
  }, 350));

  $('dpForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = $('btnSave'); btn.disabled = true;
    api('point_save', new FormData($('dpForm')), true).then(function (r) {
      return loadPoints().then(function () {
        selectPoint(r.point.p_id);
        toast('Saved ' + r.point.device_id + (r.linked_meters > 1 ? ' and linked ' + r.linked_meters + ' meters' : ''));
      });
    }).catch(function (err) { meterNote(err.message, 'bad'); oops(err); }).then(function () { btn.disabled = false; });
  });
  $('btnMove').addEventListener('click', function () { if (state.selected && state.selected.can_edit !== false) setMode('move'); });
  $('btnDelete').addEventListener('click', function () {
    var p = state.selected; if (!p) return;
    confirmDelete('Delete ' + (p.device_id || 'this point') + '?', 'The demand point and its details are removed for good.').then(function (yes) {
      if (!yes) return;
      return api('point_delete', { p_id: p.p_id }, true).then(function () {
        clearSelection();
        return loadPoints().then(function () { toast('Deleted ' + p.device_id); });
      });
    }).catch(oops);
  });

  /* ---------- search ---------- */
  function suggest(input, list, by) {
    input.addEventListener('input', debounce(function () {
      var term = input.value.trim();
      if (term.length < 2) { list.innerHTML = ''; return; }
      api('suggest', { by: typeof by === 'function' ? by() : by, q: term }).then(function (items) {
        list.innerHTML = '';
        items.forEach(function (t) { var o = document.createElement('option'); o.value = t; list.appendChild(o); });
      }).catch(function () {});
    }, 250));
  }
  suggest($('dpSearchQ'), $('dpSuggest'), function () { return $('dpSearchBy').value; });
  suggest($('custQ'), $('custSuggest'), 'customer');

  $('dpSearch').addEventListener('submit', function (e) {
    e.preventDefault();
    var term = $('dpSearchQ').value.trim(); if (!term) return;
    api('point_find', { by: $('dpSearchBy').value, q: term }).then(function (r) {
      map.flyTo({ center: [+r.point.lng, +r.point.lat], zoom: Math.max(map.getZoom(), 17) });
      selectPoint(r.point.p_id);
    }).catch(oops);
  });

  /* ---------- customers ---------- */
  var custMarker = null;
  function custEmptyText() {
    $('custEmpty').innerHTML = state.customers
      ? '<strong>No customer selected</strong>Search by meter no, or zoom in close and click a green customer dot on the map.'
      : '<strong>No customer records yet</strong>Once customers are loaded into the opc_new table they show on the map as green dots, and you can find them here by meter no.';
  }
  function openCustomers(open) {
    $('custPanel').hidden = !open;
    $('btnCustomers').setAttribute('aria-pressed', String(open));
    map.resize();
  }
  var CUSTOMER_FIELDS = {
    device_no: 'Meter no', device_id: 'Demand point', customer_name: 'Customer name', ca_number: 'CA number',
    address: 'Address', premise_type: 'Premise type', premise_id: 'Premise id', installation: 'Installation',
    mr_unit: 'MR unit', connection_object: 'Connection object', move_in_date: 'Moved in', source_file: 'Added from',
    moved_by: 'Position moved by', moved_at: 'Position moved on',
    station: 'Station', station_description: 'Station name', state: 'State', gps_coordinate: 'GPS',
    voltage_level: 'Voltage level', rate_category: 'Rate category', installation_type: 'Installation type',
    logical_device_no: 'Logical device no', device_cat: 'Meter type', id: 'Record id'
  };
  function showCustomer(params) {
    return api('customer', params).then(function (r) {
      openCustomers(true);
      var dl = $('custKv'); dl.innerHTML = '';
      var keys = Object.keys(CUSTOMER_FIELDS).filter(function (k) { return k in r.customer; })
        .concat(Object.keys(r.customer).filter(function (k) { return !(k in CUSTOMER_FIELDS); }));
      keys.forEach(function (k) {
        var v = r.customer[k];
        if (v === null || String(v).trim() === '') return;
        var dt = document.createElement('dt'), dd = document.createElement('dd');
        var label = CUSTOMER_FIELDS[k] || k.replace(/_/g, ' '); dt.textContent = label.charAt(0).toUpperCase() + label.slice(1);
        dd.textContent = k === 'moved_at' ? String(v).replace('T', ' ').slice(0, 16) : String(v).trim(); dl.appendChild(dt); dl.appendChild(dd);
      });
      dl.hidden = false; $('custEmpty').hidden = true;
      $('custPick').hidden = true;
      if (custMarker) { custMarker.remove(); custMarker = null; }
      cust = { id: r.customer.id, device_no: r.customer.device_no, lng: r.lng, lat: r.lat };
      moveBar(false);
      $('custActions').hidden = r.lng === null;
      $('custRestore').hidden = r.moved_m === null;
      $('custMovedNote').hidden = r.moved_m === null;
      if (r.moved_m !== null) $('custMovedNote').textContent = 'Moved ' + r.moved_m + ' m from its original position' + (r.customer.moved_by ? ' by ' + r.customer.moved_by : '') + '.';
      if (r.lng !== null && r.lat !== null) {
        var el = document.createElement('div'); el.className = 'cust-marker'; el.title = 'Drag to move this customer';
        custMarker = new maplibregl.Marker({ element: el, draggable: true }).setLngLat([r.lng, r.lat]).addTo(map);
        custMarker.on('dragend', function () { moveBar(true); });
        if (params.q !== undefined) map.flyTo({ center: [r.lng, r.lat], zoom: Math.max(map.getZoom(), 18) });
      }
    });
  }

  /* ---------- moving customers (to separate overlapping points) ---------- */
  var cust = null;
  function metresBetween(a, b) {
    var R = 6371000, toRad = Math.PI / 180, dLat = (b[1] - a[1]) * toRad, dLng = (b[0] - a[0]) * toRad;
    var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a[1] * toRad) * Math.cos(b[1] * toRad) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
    return 2 * R * Math.asin(Math.sqrt(h));
  }
  function moveBar(show) {
    var bar = $('custMoveBar');
    if (!show || !cust || !custMarker) { bar.hidden = true; return; }
    var p = custMarker.getLngLat();
    $('custMoveText').textContent = 'New position, ' + metresBetween([cust.lng, cust.lat], [p.lng, p.lat]).toFixed(1) + ' m from where it was. Save it?';
    bar.hidden = false;
  }
  function refreshCustomers() {
    // new tile URLs so the browser fetches fresh customer tiles
    map.getSource('customer').setTiles([TILES + '?l=customer&z={z}&x={x}&y={y}&v=' + Date.now()]);
  }
  $('custMoveBtn').addEventListener('click', function () { setMode(state.mode === 'custmove' ? 'select' : 'custmove'); });
  $('custMoveCancel').addEventListener('click', function () {
    if (custMarker && cust) custMarker.setLngLat([cust.lng, cust.lat]);
    moveBar(false); if (state.mode === 'custmove') setMode('select');
  });
  $('custMoveSave').addEventListener('click', function () {
    if (!cust || !custMarker) return;
    var p = custMarker.getLngLat(), btn = $('custMoveSave'); btn.disabled = true;
    api('customer_move', { id: cust.id, lng: p.lng, lat: p.lat }, true).then(function (r) {
      if (state.mode === 'custmove') setMode('select');
      refreshCustomers();
      toast('Moved meter ' + r.customer.device_no + ' (' + r.customer.moved_m + ' m from its original position)');
      return showCustomer({ id: cust.id });
    }).catch(oops).then(function () { btn.disabled = false; });
  });
  $('custRestore').addEventListener('click', function () {
    if (!cust) return;
    api('customer_restore', { id: cust.id }, true).then(function (r) {
      refreshCustomers();
      toast('Meter ' + r.customer.device_no + ' is back at its original position');
      return showCustomer({ id: cust.id });
    }).catch(oops);
  });
  // several customers under the click: list them to pick one
  function pickCustomer(ids) {
    return api('customers_at', { ids: ids.join(',') }).then(function (r) {
      openCustomers(true);
      var list = $('custPickList'); list.innerHTML = '';
      $('custPickTitle').textContent = r.customers.length + ' customers here. Pick one:';
      r.customers.forEach(function (c) {
        var b = document.createElement('button'); b.type = 'button'; b.className = 'pick';
        var t = document.createElement('b'); t.textContent = c.device_no + (c.moved === 't' ? ' (moved)' : ''); b.appendChild(t);
        var s = document.createElement('span'); s.textContent = [c.customer_name, c.address].filter(Boolean).join(', ') || 'No address'; b.appendChild(s);
        b.onclick = function () { showCustomer({ id: c.id }).catch(oops); };
        list.appendChild(b);
      });
      $('custPick').hidden = false; $('custKv').hidden = true; $('custEmpty').hidden = true; $('custActions').hidden = true; moveBar(false);
    });
  }
  $('btnCustomers').addEventListener('click', function () { openCustomers($('custPanel').hidden); });
  $('custClose').addEventListener('click', function () { $('custMoveCancel').click(); openCustomers(false); });
  $('custSearch').addEventListener('submit', function (e) {
    e.preventDefault();
    var term = $('custQ').value.trim(); if (!term) return;
    showCustomer({ q: term }).catch(oops);
  });

  /* ---------- map clicks ---------- */
  map.on('click', function (e) {
    if (state.mode === 'add') return addPoint(e.lngLat);
    if (state.mode === 'move') return movePoint(e.lngLat);
    if (state.mode === 'line') { state.drawing.push([e.lngLat.lng, e.lngLat.lat]); renderSnap(); return; }
    if (state.mode === 'custmove') { if (custMarker) { custMarker.setLngLat(e.lngLat); moveBar(true); } return; }
    var box = [[e.point.x - 7, e.point.y - 7], [e.point.x + 7, e.point.y + 7]];
    var hits = map.queryRenderedFeatures(box, { layers: ['dp-no', 'dp-yes'] });
    if (hits.length) { selectPoint(hits[0].properties.p_id); return; }
    hits = map.queryRenderedFeatures(box, { layers: ['customer'] });
    if (!hits.length) return;
    if (hits[0].properties.id !== undefined) {
      var ids = []; hits.forEach(function (h) { if (h.properties.id !== undefined && ids.indexOf(h.properties.id) < 0) ids.push(h.properties.id); });
      (ids.length > 1 ? pickCustomer(ids.slice(0, 50)) : showCustomer({ id: ids[0] })).catch(oops);
      return;
    }
    // a group of customers: zoom in until they show one by one
    map.flyTo({ center: hits[0].geometry.coordinates, zoom: Math.max(15.5, map.getZoom() + 2) });
  });
  map.on('dblclick', function (e) { if (state.mode === 'line') { e.preventDefault(); finishLine(); } });
  ['dp-no', 'dp-yes', 'customer'].forEach(function (id) {
    map.on('mouseenter', id, function () { if (state.mode === 'select') map.getCanvas().style.cursor = 'pointer'; });
    map.on('mouseleave', id, function () { map.getCanvas().style.cursor = ''; });
  });

  /* ---------- small-screen toggles ---------- */
  $('dpToggle').addEventListener('click', function () { $('dpPanel').classList.toggle('collapsed'); });
  $('layers').querySelector('h3').addEventListener('click', function () { $('layers').classList.toggle('open'); });

  /* ---------- start ---------- */
  map.on('load', function () {
    var base = store('synergy.base');
    if (base === 'osm') { document.querySelector('input[name="base"][value="osm"]').checked = true; setBase('osm'); }
    loadPoints().then(function (fc) {
      if (!saved && fc.features.length) {
        var b = new maplibregl.LngLatBounds();
        fc.features.forEach(function (f) { b.extend(f.geometry.coordinates); });
        map.fitBounds(b, { padding: 80, maxZoom: 16, duration: 0 });
      }
    }).catch(oops);
    api('summary').then(function (s) { state.customers = s.customers; custEmptyText(); }).catch(oops);
  });
  custEmptyText();
  window.synergyMap = map;   // handy for debugging in the browser console
})();
