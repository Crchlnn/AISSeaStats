/* AISSeaStats — admin page helpers (zone map, confirmations). */
(function () {
  'use strict';

  Array.prototype.forEach.call(document.querySelectorAll('form.confirm'), function (f) {
    f.addEventListener('submit', function (e) {
      if (!window.confirm(f.getAttribute('data-confirm'))) { e.preventDefault(); }
    });
  });

  // Dialogs of the admin page (1.2.1: transmitters by kind).
  Array.prototype.forEach.call(document.querySelectorAll('[data-open]'), function (b) {
    b.addEventListener('click', function () {
      var d = document.getElementById(b.getAttribute('data-open'));
      if (d && !d.open) { d.showModal(); }
    });
  });
  Array.prototype.forEach.call(document.querySelectorAll('[data-close]'), function (b) {
    b.addEventListener('click', function () { document.getElementById(b.getAttribute('data-close')).close(); });
  });
  Array.prototype.forEach.call(document.querySelectorAll('dialog'), function (d) {
    d.addEventListener('click', function (e) { if (e.target === d) { d.close(); } }); // click on the backdrop
  });

  // Leaflet tooltips take HTML: zone names are escaped (1.1.6).
  function escHtml(v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  var el = document.getElementById('zone-map');
  if (!el || typeof L === 'undefined') { return; }
  var lat = parseFloat(el.getAttribute('data-lat'));
  var lon = parseFloat(el.getAttribute('data-lon'));
  var zones = [];
  try { zones = JSON.parse(el.getAttribute('data-zones')) || []; } catch (e) { zones = []; }
  var map = L.map(el, { scrollWheelZoom: false });
  L.tileLayer(el.getAttribute('data-tiles'), { maxZoom: 18, attribution: el.getAttribute('data-attribution') }).addTo(map);
  var accent = getComputedStyle(document.documentElement).getPropertyValue('--series-1').trim() || '#2a78d6';
  var st = getComputedStyle(document.documentElement).getPropertyValue('--series-2').trim() || '#eb6834';
  var bounds = null;
  function extend(b) { bounds = bounds ? bounds.extend(b) : L.latLngBounds(b.getSouthWest ? [b.getSouthWest(), b.getNorthEast()] : [b, b]); }
  if (!isNaN(lat) && !isNaN(lon)) {
    L.circleMarker([lat, lon], { radius: 6, color: '#fff', weight: 2, fillColor: st, fillOpacity: 1 }).addTo(map);
    extend(L.latLng(lat, lon).toBounds(20000));
  }
  zones.forEach(function (z) {
    var center = L.latLng(Number(z.lat), Number(z.lon));
    var radius = Number(z.radius_nm) * 1852;
    L.circle(center, { radius: radius, color: accent, weight: 2, fillOpacity: 0.12 })
      .bindTooltip(escHtml(z.name), { permanent: true, direction: 'center' }).addTo(map);
    extend(center.toBounds(radius * 2));
  });
  if (bounds) { map.fitBounds(bounds, { padding: [30, 30], maxZoom: 12 }); }
  else { map.setView([48.5, 3], 5); }

  var preview = null;
  map.on('click', function (e) {
    document.getElementById('zone_lat').value = e.latlng.lat.toFixed(5);
    document.getElementById('zone_lon').value = e.latlng.lng.toFixed(5);
    var r = parseFloat(document.getElementById('zone_radius').value.replace(',', '.')) || 2;
    if (preview) { map.removeLayer(preview); }
    preview = L.circle(e.latlng, { radius: r * 1852, color: st, weight: 2, dashArray: '4 4', fillOpacity: 0.08 }).addTo(map);
    document.getElementById('zone_name').focus();
  });
})();

/* Destination dictionary: add rows, and start a row from destinations already received. */
(function () {
  'use strict';
  var rows = document.getElementById('dest-rows');
  if (!rows) { return; }
  function addRow(from) {
    var last = rows.querySelector('.dest-row:last-child');
    var row = last.cloneNode(true);
    Array.prototype.forEach.call(row.querySelectorAll('input'), function (i) { i.value = ''; });
    var empty = last.querySelector('input').value === '' && last.querySelectorAll('input')[1].value === '';
    var target = empty ? last : rows.appendChild(row);
    if (from) { target.querySelector('input').value = from; }
    target.querySelectorAll('input')[from ? 1 : 0].focus();
  }
  document.getElementById('dest-add').addEventListener('click', function () { addRow(''); });
  Array.prototype.forEach.call(document.querySelectorAll('.dest-use'), function (b) {
    b.addEventListener('click', function () {
      addRow(b.getAttribute('data-variants'));
      document.getElementById('destinations').scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
  });
})();

// 1.3.1: a form sent from a card comes back to that card (the page is drawn again after each save), with its
// message in the card. The address keeps its query (?lang=), so the language chosen in the menu stays.
(function () {
  'use strict';
  Array.prototype.forEach.call(document.querySelectorAll('main form[method="post"]'), function (f) {
    var card = f.closest('section.card[id]');
    if (card) { f.setAttribute('action', location.pathname + location.search + '#' + card.id); }
  });
  var flash = document.getElementById('flash');
  var card = location.hash.length > 1 ? document.getElementById(location.hash.slice(1)) : null;
  if (!flash || !flash.children.length || !card || !card.matches('section.card')) { return; }
  var head = card.querySelector(':scope > .card-head') || card.querySelector(':scope > h2');
  var at = head ? head.nextSibling : card.firstChild;
  while (flash.firstChild) { card.insertBefore(flash.firstChild, at); }
  card.scrollIntoView({ block: 'start' });
})();

// 1.3.4: the data analysis opens by itself when the page was asked for it; closing it drops the request from the
// address, so reloading the page does not open it again.
(function () {
  'use strict';
  var d = document.querySelector('dialog[data-autoopen]');
  if (!d) { return; }
  if (!d.open) { d.showModal(); }
  d.addEventListener('close', function () {
    var u = new URL(location.href);
    ['analyse', 'far', 'named'].forEach(function (k) { u.searchParams.delete(k); });
    history.replaceState(null, '', u.pathname + u.search + u.hash);
  });
})();
