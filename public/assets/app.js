/* AISSeaStats — statistics page. No framework, no build step. */
(function () {
  'use strict';

  var cfg = JSON.parse(document.getElementById('cfg').textContent);
  // One period drives the whole page; the vessel chart picks its granularity from it.
  var RANGES = {
    '2': { days: 2, period: 'hour' },
    '7': { days: 7, period: 'day' },
    '30': { days: 30, period: 'day' },
    '90': { days: 90, period: 'day' },
    '365': { days: 365, period: 'month', months: 12 },
    'all': { days: 3650, period: 'month', months: 0 }
  };
  var VIEW_KEY = 'aisseastats-view';
  // Rows per page of the Top vessels and Regulars cards are remembered; the page itself goes back to 1 on change.
  var PAGE_SIZES = [10, 20, 50, 100];
  // 1.3.1: the passage explorer goes through thousands of rows: bigger pages.
  var PX_SIZES = [50, 100, 500, 1000, 2000];
  var state = { range: '30', topBy: 'passages', topLimit: 10, regLimit: 10, pxLimit: 50, topPage: 0, regPage: 0, charts: {}, maps: {}, fitRange: null };
  try {
    var saved = JSON.parse(localStorage.getItem(VIEW_KEY) || '{}');
    if (saved && RANGES[saved.range]) { state.range = saved.range; }
    if (saved && /^(passages|days|length|speed|distance)$/.test(saved.topBy || '')) { state.topBy = saved.topBy; }
    if (saved && PAGE_SIZES.indexOf(saved.topLimit) >= 0) { state.topLimit = saved.topLimit; }
    if (saved && PAGE_SIZES.indexOf(saved.regLimit) >= 0) { state.regLimit = saved.regLimit; }
    if (saved && PX_SIZES.indexOf(saved.pxLimit) >= 0) { state.pxLimit = saved.pxLimit; }
  } catch (e) { /* storage unavailable: defaults */ }
  function saveView() {
    try {
      localStorage.setItem(VIEW_KEY, JSON.stringify({ range: state.range, topBy: state.topBy, topLimit: state.topLimit, regLimit: state.regLimit, pxLimit: state.pxLimit }));
    } catch (e) { /* ignore */ }
  }
  function range() { return RANGES[state.range]; }
  var NB = '\u00a0'; // keeps "12 NM", "2 h" on one line

  // ---------- helpers ----------
  function t(key, vars) {
    // Singular form "<key>.one" when the count is 1.
    if (vars && Number(String(vars.n).replace(/\D/g, '')) === 1 && cfg.i18n[key + '.one']) { key += '.one'; }
    var s = cfg.i18n[key] || key;
    if (vars) {
      Object.keys(vars).forEach(function (k) { s = s.split('{' + k + '}').join(vars[k]); });
    }
    return s;
  }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function $(id) { return document.getElementById(id); }
  var reqSeq = {}; // newest request number of each kind, see latest()
  function api(q, params) {
    var url = 'api.php?q=' + encodeURIComponent(q);
    Object.keys(params || {}).forEach(function (k) { url += '&' + k + '=' + encodeURIComponent(params[k]); });
    return fetch(url, { headers: { Accept: 'application/json' } }).then(function (r) {
      if (!r.ok) { throw new Error('HTTP ' + r.status); }
      return r.json();
    });
  }
  var locale = cfg.locale || 'en-GB'; // from lang/<code>.json "_locale" (1.3.0)
  var nf = new Intl.NumberFormat(locale);
  var nf1 = new Intl.NumberFormat(locale, { maximumFractionDigits: 1, minimumFractionDigits: 1 });
  function num(n) { return n == null ? '–' : nf.format(n); }
  function nm(v) {
    if (v == null || v === '') { return '–'; }
    v = Number(v);
    return nf1.format(v) + NB + 'NM';
  }
  function nmKm(v) {
    if (v == null || v === '') { return '–'; }
    return nm(v) + ' (' + nf.format(Math.round(Number(v) * 1.852)) + NB + 'km)';
  }
  function dtf(opts) { return new Intl.DateTimeFormat(locale, Object.assign({ timeZone: cfg.tz }, opts)); }
  var fmtDateTime = dtf({ day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
  var fmtDate = dtf({ day: '2-digit', month: 'short', year: 'numeric' });
  var fmtHour = dtf({ hour: '2-digit', minute: '2-digit' });
  var fmtDayShort = new Intl.DateTimeFormat(locale, { day: '2-digit', month: 'short', timeZone: 'UTC' });
  var fmtMonth = new Intl.DateTimeFormat(locale, { month: 'short', year: '2-digit', timeZone: 'UTC' });
  var fmtHourNum = dtf({ hour: '2-digit', hourCycle: 'h23' });
  var fmtDayMonth = dtf({ day: '2-digit', month: 'short' });
  function localHour(ts) { return parseInt(fmtHourNum.format(new Date(ts * 1000)), 10) % 24; }
  function ago(ts) {
    var s = Math.max(0, Math.floor(Date.now() / 1000) - ts);
    if (s < 60) { return t('time.seconds', { n: s }); }
    if (s < 3600) { return t('time.minutes', { n: Math.floor(s / 60) }); }
    if (s < 86400) { return t('time.hours', { n: Math.floor(s / 3600) }); }
    return t('time.days', { n: Math.floor(s / 86400) });
  }
  function flag(cc) {
    if (!cc || !/^[A-Z]{2}$/.test(cc)) { return ''; }
    return String.fromCodePoint(0x1F1E6 + cc.charCodeAt(0) - 65, 0x1F1E6 + cc.charCodeAt(1) - 65);
  }
  function css(name) { return getComputedStyle(document.documentElement).getPropertyValue(name).trim(); }
  function vname(v) { return v.name || ('MMSI ' + v.mmsi); }

  // AIS ship type code -> category key
  function typeCat(st, vclass) {
    st = Number(st || 0);
    if (vclass === 'SAR') { return 'sar_aircraft'; }
    if (vclass === 'EMRG') { return 'emergency'; }
    if (st >= 70 && st <= 79) { return 'cargo'; }
    if (st >= 80 && st <= 89) { return 'tanker'; }
    if (st >= 60 && st <= 69) { return 'passenger'; }
    if (st >= 40 && st <= 49) { return 'hsc'; }
    if (st === 30) { return 'fishing'; }
    if (st === 31 || st === 32 || st === 52) { return 'tug'; }
    if (st === 36) { return 'sailing'; }
    if (st === 37) { return 'pleasure'; }
    if (st === 35) { return 'military'; }
    if (st === 50) { return 'pilot'; }
    if (st === 51 || st === 55 || st === 58) { return 'authority'; }
    if (st === 33 || st === 34 || st === 53 || st === 54) { return 'service'; }
    if (st === 0) { return 'unknown'; }
    return 'other';
  }
  function typeLabel(st, vclass) { return t('type.' + typeCat(st, vclass)); }

  var TAG_ICONS = {
    emergency: 'M12 2 1 21h22L12 2zm1 15h-2v2h2v-2zm0-8h-2v6h2V9z',
    military: 'M12 2 4 5v6c0 5 3.4 9.7 8 11 4.6-1.3 8-6 8-11V5l-8-3z',
    authority: 'M12 1 3 5v6c0 5.5 3.8 10.7 9 12 5.2-1.3 9-6.5 9-12V5l-9-4zm-1 15-4-4 1.4-1.4L11 13.2l5.6-5.6L18 9l-7 7z',
    yacht: 'M12 2v14H4l8-14zm2 3 6 11h-6V5zM2 18h20l-2 4H4l-2-4z',
    hazmat: 'M12 2 2 12l10 10 10-10L12 2zm-1 5h2v6h-2V7zm0 8h2v2h-2v-2z',
    large: 'M3 17h18l-2 4H5l-2-4zm3-2V9h4V5h4v4h4v6H6z',
    rare_flag: 'M5 3v18h2v-7h9l1 2h4V5h-6l-1-2H5z',
    watchlist: 'M12 5C7 5 2.7 8.1 1 12.5 2.7 16.9 7 20 12 20s9.3-3.1 11-7.5C21.3 8.1 17 5 12 5zm0 12.5a5 5 0 1 1 0-10 5 5 0 0 1 0 10zm0-8a3 3 0 1 0 0 6 3 3 0 0 0 0-6z'
  };
  function tagChip(tag, n) {
    var d = TAG_ICONS[tag] || TAG_ICONS.watchlist;
    return '<span class="chip"><svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="' + d + '"/></svg>' +
      esc(t('tag.' + tag)) + (n != null ? ' <span class="n">' + num(n) + '</span>' : '') + '</span>';
  }
  function tagChips(tags) {
    if (!tags) { return ''; }
    return tags.split(',').filter(Boolean).map(function (x) { return tagChip(x); }).join('');
  }
  function zoneLabel(z) {
    if (z == null) { return '?'; }
    if (z === 'STATION') { return t('zone.station'); }
    // Compass sectors in full in routes ("Ouest → Ouest", 1.2.0): the one-letter "O" of French looked like a zero.
    var key = 'dirfull.' + z;
    return cfg.i18n[key] ? t(key) : z;
  }
  function vlink(v) {
    return '<button type="button" class="vlink" data-mmsi="' + esc(v.mmsi) + '">' + esc(vname(v)) + '</button>';
  }

  // ---------- Chart.js defaults ----------
  function chartTheme() {
    Chart.defaults.color = css('--text-2');
    Chart.defaults.borderColor = css('--grid');
    Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
    Chart.defaults.font.size = 12;
    Chart.defaults.plugins.tooltip.backgroundColor = css('--surface');
    Chart.defaults.plugins.tooltip.titleColor = css('--text');
    Chart.defaults.plugins.tooltip.bodyColor = css('--text-2');
    Chart.defaults.plugins.tooltip.borderColor = css('--border');
    Chart.defaults.plugins.tooltip.borderWidth = 1;
    Chart.defaults.plugins.tooltip.padding = 10;
    Chart.defaults.plugins.tooltip.boxPadding = 4;
    // No animations: some browsers left a re-created chart stuck on its first frame (blank bars).
    Chart.defaults.animation = false;
  }
  // Dashed line between 23:00 and 00:00 on the 48 h view, so the two days read apart.
  var midnightPlugin = {
    id: 'midnight',
    beforeDatasetsDraw: function (chart) {
      var idx = chart.$midnights || [];
      if (!idx.length) { return; }
      var x = chart.scales.x, area = chart.chartArea, ctx = chart.ctx;
      var step = x.getPixelForValue(1) - x.getPixelForValue(0);
      ctx.save();
      ctx.strokeStyle = css('--text-3');
      ctx.lineWidth = 1;
      ctx.setLineDash([4, 4]);
      idx.forEach(function (i) {
        var px = Math.round(x.getPixelForValue(i) - step / 2) + 0.5;
        ctx.beginPath(); ctx.moveTo(px, area.top); ctx.lineTo(px, area.bottom + 6); ctx.stroke();
      });
      ctx.restore();
    }
  };
  function makeChart(id, config) {
    config.options = Object.assign({ animation: false }, config.options);
    var existing = state.charts[id];
    if (existing && existing.config.type === config.type) {
      existing.data = config.data;
      existing.options = config.options;
      existing.update('none');
      return existing;
    }
    if (existing) { existing.destroy(); }
    config.plugins = (config.plugins || []).concat(id === 'chart-counts' ? [midnightPlugin, eventPlugin] : []);
    state.charts[id] = new Chart($(id), config);
    return state.charts[id];
  }

  // ---------- Status + KPIs ----------
  function renderSummary(s) {
    var st = $('status');
    if (!s.last_msg) {
      st.innerHTML = '<span class="dot warning"></span>' + esc(t('status.waiting'));
    } else {
      var age = Math.floor(Date.now() / 1000) - s.last_msg;
      var cls = age < 300 ? 'good' : (age < 3600 ? 'warning' : 'critical');
      var label = age < 300 ? t('status.live') : t('status.stale');
      st.innerHTML = '<span class="dot ' + cls + '"></span>' + esc(label) + ' · ' + esc(t('status.last', { ago: ago(s.last_msg) })) +
        ' · ' + esc(t('status.active', { n: num(s.active_now) }));
    }
    var rec = s.range_record;
    var tiles = [
      { label: t('kpi.today'), value: num(s.vessels.today), sub: t('kpi.new_today', { n: num(s.new_today) }) },
      { label: t('kpi.d7'), value: num(s.vessels.d7), sub: t('kpi.unique') },
      { label: t('kpi.d30'), value: num(s.vessels.d30), sub: t('kpi.unique') },
      { label: t('kpi.all'), value: num(s.vessels.all), sub: s.first_day ? t('kpi.since', { d: fmtDayShort.format(new Date(s.first_day + 'T00:00:00Z')) }) : '' },
      { label: t('kpi.msgs_today'), value: num(s.msgs_today), sub: t('kpi.messages') },
      { label: t('kpi.range'), value: s.range_today != null ? nm(s.range_today) : '–',
        sub: rec ? t('kpi.record', { d: nm(rec.max_dist_nm) }) : '' }
    ];
    $('kpis').innerHTML = tiles.map(function (k) {
      return '<div class="kpi"><div class="label">' + esc(k.label) + '</div><div class="value">' + esc(k.value) +
        '</div><div class="sub" title="' + esc(k.sub) + '">' + esc(k.sub) + '</div></div>';
    }).join('');
  }

  // ---------- Vessel counts ----------
  // Distance bands of the vessel chart (also the squares of a bar's vessel list; colours match .band-0 to .band-3 in app.css).
  function bandDefs(lim) {
    lim = lim || [20, 50];
    return [
      { label: '< ' + lim[0] + NB + 'NM', color: css('--series-1') },
      { label: lim[0] + '–' + lim[1] + NB + 'NM', color: css('--series-3') },
      { label: '≥ ' + lim[1] + NB + 'NM', color: css('--series-2') },
      { label: t('counts.band_unknown'), color: hexA(css('--text-3'), 0.45) }
    ];
  }
  function bandSquare(k, label) {
    return '<span class="band-sq band-' + k + '" role="img" aria-label="' + esc(label) + '" title="' + esc(label) + '"></span>';
  }

  function renderCounts(data) {
    var s = data.series;
    var narrow = $('chart-counts').parentNode.clientWidth < 620;
    var hourStep = narrow ? 6 : 3;
    var labels = s.map(function (p) {
      if (data.period === 'hour') { return fmtHour.format(new Date(p.t * 1000)); }
      if (data.period === 'month') { return fmtMonth.format(new Date(p.t + '-01T00:00:00Z')); }
      return fmtDayShort.format(new Date(p.t + 'T00:00:00Z'));
    });
    function barTitle(i) {
      var p = s[i];
      if (data.period === 'hour') {
        return fmtDateTime.format(new Date(p.t * 1000)) + ' – ' + fmtHour.format(new Date((p.t + 3600) * 1000));
      }
      if (data.period === 'month') { return new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(p.t + '-01T00:00:00Z')); }
      return new Intl.DateTimeFormat(locale, { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' }).format(new Date(p.t + 'T00:00:00Z'));
    }
    // Vessels stacked by distance band; the band of a vessel is its furthest position in that hour, day or month.
    var BANDS = bandDefs(data.bands);
    var rows = s.map(function (p) {
      var b = (p.bands || [p.vessels, 0, 0, 0]).slice();
      var sum = b[0] + b[1] + b[2] + b[3];
      if (p.vessels > sum) { b[3] += p.vessels - sum; } // hour not split yet: shown as "unknown"
      return b;
    });
    function total(i) { var b = rows[i]; return b[0] + b[1] + b[2] + b[3]; }
    var shown = BANDS.map(function (_, k) { return k === 0 || rows.some(function (b) { return b[k] > 0; }); });
    var order = [];
    shown.forEach(function (on, k) { if (on) { order.push(k); } });
    // Rounded top only on the highest non-empty segment of each bar; 2 px surface gap between segments.
    var topOf = rows.map(function (b) { var top = -1; order.forEach(function (k) { if (b[k] > 0) { top = k; } }); return top; });
    var surface = css('--surface');
    var datasets = order.map(function (k) {
      return {
        label: BANDS[k].label,
        bandIndex: k,
        data: rows.map(function (b) { return b[k]; }),
        backgroundColor: BANDS[k].color,
        hoverBackgroundColor: BANDS[k].color,
        borderColor: surface,
        borderWidth: function (ctx) { return topOf[ctx.dataIndex] === k ? 0 : { top: 2 }; },
        borderRadius: function (ctx) { return topOf[ctx.dataIndex] === k ? { topLeft: 4, topRight: 4 } : 0; },
        borderSkipped: 'bottom',
        maxBarThickness: 28,
        categoryPercentage: 0.86,
        barPercentage: 0.92,
        stack: 'v'
      };
    });
    // 1.3.3: the trend, a 7-day mean of the daily totals (computed by the server, without today nor days without any
    // message). Its own stack, so it is drawn over the bars, not added to them; a click on its legend hides it.
    var hasTrend = data.period === 'day' && s.some(function (p) { return p.trend != null; });
    if (hasTrend) {
      var trendColor = css('--text');
      datasets.push({
        type: 'line', label: t('counts.trend'), isTrend: true, stack: 'trend', order: -1,
        data: s.map(function (p) { return p.trend; }),
        borderColor: trendColor, backgroundColor: trendColor, borderWidth: 2, tension: 0.3,
        pointRadius: 0, pointHoverRadius: 3, pointHitRadius: 0, spanGaps: false
      });
    }
    makeChart('chart-counts', {
      type: 'bar',
      data: { labels: labels, datasets: datasets },
      options: {
        responsive: true, maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: {
            display: datasets.length > 1, position: 'top', align: 'end',
            labels: { boxWidth: 10, boxHeight: 10, usePointStyle: true, pointStyle: 'rectRounded', padding: 12,
              generateLabels: function (chart) {
                return Chart.defaults.plugins.legend.labels.generateLabels(chart).map(function (l) {
                  if (chart.data.datasets[l.datasetIndex].isTrend) { l.pointStyle = 'line'; l.lineWidth = 2; l.strokeStyle = l.fillStyle; }
                  return l;
                });
              } },
            // Bands stay visible (totals must add up); only the trend line can be hidden.
            onClick: function (e, item, legend) {
              if (legend.chart.data.datasets[item.datasetIndex].isTrend) { Chart.defaults.plugins.legend.onClick.call(this, e, item, legend); }
            }
          },
          tooltip: {
            filter: function (item) { return item.raw > 0 && !item.dataset.isTrend; },
            itemSort: function (a, b) { return b.datasetIndex - a.datasetIndex; },
            callbacks: {
              title: function (items) { return barTitle(items[0].dataIndex); },
              label: function (item) { return ' ' + t('counts.band_n', { b: item.dataset.label, n: num(item.raw) }); },
              afterBody: function (items) {
                var i = items.length ? items[0].dataIndex : 0;
                var p = s[i];
                var lines = [t('counts.vessels_n', { n: num(total(i)) }), t('counts.msgs_n', { n: num(p.msgs) })];
                if (p['new'] != null) { lines.push(t('counts.new_n', { n: num(p['new']) })); }
                if (p.range != null) { lines.push(t('counts.range_n', { d: nm(p.range) })); }
                if (hasTrend && p.trend != null && state.charts['chart-counts'].isDatasetVisible(datasets.length - 1)) {
                  lines.push(t('counts.trend_n', { n: nf1.format(p.trend) }));
                }
                return lines;
              }
            }
          }
        },
        scales: {
          x: data.period === 'hour' ? {
            // Every 3 h (6 h on a phone), and the date under each midnight: 00:00 / 29 sept.
            stacked: true,
            grid: { display: false },
            ticks: {
              autoSkip: false, maxRotation: 0,
              callback: function (value, index) {
                var p = s[index];
                if (!p) { return null; }
                var h = localHour(p.t);
                if (h % hourStep !== 0) { return null; }
                return h === 0 ? [this.getLabelForValue(value), fmtDayMonth.format(new Date(p.t * 1000))] : this.getLabelForValue(value);
              }
            }
          } : { stacked: true, grid: { display: false }, ticks: { maxRotation: 0, autoSkipPadding: 12 } },
          y: { stacked: true, beginAtZero: true, border: { display: false }, ticks: { precision: 0 }, title: { display: true, text: t('counts.axis') } }
        },
        // Click a bar to list the vessels of that hour, day or month.
        onClick: function (evt, elements) {
          if (!elements.length) { return; }
          var i = elements[0].index, p = s[i];
          if (!p || !total(i)) { return; }
          showList(data.period === 'hour' ? { by: 'hour', t: p.t } : { by: data.period, value: p.t }, barTitle(i));
        },
        onHover: function (evt, elements) {
          var ok = elements.length && total(elements[0].index) > 0;
          evt.native.target.style.cursor = ok ? 'pointer' : 'default';
        }
      }
    });
    var chart = state.charts['chart-counts'];
    chart.$midnights = data.period === 'hour' ? s.map(function (p, i) { return localHour(p.t) === 0 ? i : -1; }).filter(function (i) { return i > 0; }) : [];
    // Propagation days: a marker above the bar, and a line under the chart.
    var events = data.events || [];
    var byDay = {};
    events.forEach(function (e) { byDay[e.t] = true; });
    chart.$events = data.period === 'day' ? s.map(function (p, i) { return byDay[p.t] ? { i: i, total: total(i) } : null; }).filter(Boolean) : [];
    chart.$eventColor = css('--series-2');
    chart.draw();
    var sumAll = rows.reduce(function (a, b, i) { return a + total(i); }, 0);
    $('counts-note').textContent = sumAll === 0 ? t('counts.empty') : t('counts.note.' + data.period);
    var ev = $('counts-events');
    if (!events.length) {
      ev.hidden = true;
      ev.innerHTML = '';
    } else {
      ev.hidden = false;
      ev.innerHTML = '<span class="ev-mark" aria-hidden="true"></span><b>' + esc(t('prop.title')) + '</b> ' + events.map(function (e) {
        return esc(t('prop.item', {
          d: fmtDayShort.format(new Date(e.t + 'T00:00:00Z')), max: nm(e.max), n: num(e.far), th: nm(e.threshold), usual: nm(e.usual)
        }));
      }).join(' · ') + ' · <a href="https://dxinfocentre.com/tropo_eur.html" target="_blank" rel="noopener">' + esc(t('prop.forecast')) + '</a>';
    }
  }
  // Small triangle above the bar of a propagation day.
  var eventPlugin = {
    id: 'propagation',
    afterDatasetsDraw: function (chart) {
      var evs = chart.$events || [];
      if (!evs.length) { return; }
      var x = chart.scales.x, y = chart.scales.y, ctx = chart.ctx;
      ctx.save();
      ctx.fillStyle = chart.$eventColor;
      evs.forEach(function (e) {
        var px = x.getPixelForValue(e.i), py = y.getPixelForValue(e.total) - 6;
        ctx.beginPath(); ctx.moveTo(px - 5, py - 7); ctx.lineTo(px + 5, py - 7); ctx.lineTo(px, py); ctx.closePath(); ctx.fill();
      });
      ctx.restore();
    }
  };

  // ---------- Routes ----------
  function baseMap(el, opts) {
    var map = L.map(el, Object.assign({ scrollWheelZoom: false, attributionControl: true }, opts || {}));
    // OpenStreetMap refuses tile requests without a Referer; send our origin.
    L.tileLayer(cfg.tiles, { maxZoom: 18, attribution: cfg.attribution, referrerPolicy: 'strict-origin-when-cross-origin' }).addTo(map);
    return map;
  }
  function stationLatLng() {
    var s = cfg.station;
    return (s.lat != null && s.lon != null) ? [Number(s.lat), Number(s.lon)] : null;
  }
  // Arrow head on a path, sized in pixels (1.1.5): the same size at every zoom, so a short route on a river
  // is not hidden under its own arrow. Placed at 62 % of the path's length, pointing towards the exit.
  function arrowLatLngs(map, path, weight) {
    var pts = path.map(function (ll) { return map.latLngToLayerPoint(ll); });
    var cum = [0];
    for (var i = 1; i < pts.length; i++) { cum.push(cum[i - 1] + pts[i].distanceTo(pts[i - 1])); }
    var total = cum[cum.length - 1];
    if (total < 1) { return null; }
    function at(d) {
      d = Math.max(0, Math.min(total, d));
      var j = 1;
      while (j < pts.length - 1 && cum[j] < d) { j++; }
      var seg = cum[j] - cum[j - 1], f = seg > 0 ? (d - cum[j - 1]) / seg : 0;
      return L.point(pts[j - 1].x + (pts[j].x - pts[j - 1].x) * f, pts[j - 1].y + (pts[j].y - pts[j - 1].y) * f);
    }
    var size = Math.min(9 + weight * 1.5, total / 3);
    if (size < 4) { return null; }
    var mid = total * 0.62;
    var tip = at(mid + size * 0.6), back = at(mid - size * 0.6);
    var dx = tip.x - back.x, dy = tip.y - back.y, len = Math.sqrt(dx * dx + dy * dy) || 1;
    var ux = dx / len, uy = dy / len;
    var base = L.point(tip.x - ux * size, tip.y - uy * size);
    var half = size * 0.55;
    return [tip, L.point(base.x - uy * half, base.y + ux * half), L.point(base.x + uy * half, base.y - ux * half)]
      .map(function (p) { return map.layerPointToLatLng(p); });
  }
  function drawArrows() {
    var map = state.maps.routes;
    (state.maps.routeArrows || []).forEach(function (a) {
      var lls = arrowLatLngs(map, a.path, a.weight);
      if (lls) { a.poly.setLatLngs(lls); a.poly.setStyle({ opacity: 1, fillOpacity: 0.95 }); } else { a.poly.setStyle({ opacity: 0, fillOpacity: 0 }); }
    });
  }

  // ---------- TOP Routes: geographic area selection ----------
  // 1.3.2: for the logged-in admin only (it gives the box to set in AIS-catcher's community map), and its help shows
  // only while drawing, so the card stays as it was for visitors.
  function initRouteAreaSelection(map) {
    if (!cfg.isAdmin || map._areaSelectionInitialized) { return; }
    map._areaSelectionInitialized = true;

    var labels = {
      select: t('routes.area_select'),
      stop: t('routes.area_stop'),
      help: t('routes.area_help'),
      drawing: t('routes.area_drawing'),
      ready: t('routes.area_ready'),
      validated: t('routes.area_validated'),
      empty: t('routes.area_empty'),
      copy: t('routes.area_copy'),
      copied: t('routes.area_copied'),
      clear: t('routes.area_clear')
    };

    var mapElement = map.getContainer();
    var cardHead = $('routes-map').closest('.card').querySelector('.card-head');
    var tools = document.createElement('div');
    tools.className = 'route-area-tools';
    tools.innerHTML =
      '<button type="button" class="btn secondary" data-area-start>' + esc(labels.select) + '</button>' +
      '<button type="button" class="btn secondary" data-area-clear hidden>' + esc(labels.clear) + '</button>' +
      '<span class="route-area-status" data-area-status aria-live="polite" hidden></span>' +
      '<div class="route-area-result" data-area-result hidden>' +
        '<code data-area-coords></code>' +
        '<button type="button" class="btn secondary" data-area-copy>' + esc(labels.copy) + '</button>' +
      '</div>';
    cardHead.appendChild(tools);

    var startButton = tools.querySelector('[data-area-start]');
    var clearButton = tools.querySelector('[data-area-clear]');
    var status = tools.querySelector('[data-area-status]');
    var result = tools.querySelector('[data-area-result]');
    var coords = tools.querySelector('[data-area-coords]');
    var copyButton = tools.querySelector('[data-area-copy]');
    var selection = {
      active: false, start: null, rectangle: null, bounds: null,
      text: '', copyText: '', pointerId: null
    };

    function setStatus(message) { status.textContent = message; status.hidden = !message; }

    function stopMode() {
      selection.active = false;
      selection.start = null;
      selection.pointerId = null;
      map.dragging.enable();
      if (map.touchZoom) { map.touchZoom.enable(); }
      mapElement.classList.remove('route-area-drawing');
      mapElement.style.cursor = '';
      startButton.textContent = labels.select;
      startButton.classList.remove('on');
    }

    function clearSelection() {
      if (selection.rectangle) { map.removeLayer(selection.rectangle); }
      selection.rectangle = null;
      selection.start = null;
      selection.bounds = null;
      selection.text = '';
      selection.copyText = '';
      result.hidden = true;
      clearButton.hidden = true;
      setStatus('');
    }

    function startMode() {
      clearSelection();
      selection.active = true;
      map.dragging.disable();
      if (map.touchZoom) { map.touchZoom.disable(); }
      mapElement.classList.add('route-area-drawing');
      mapElement.style.cursor = 'crosshair';
      startButton.textContent = labels.stop;
      startButton.classList.add('on');
      setStatus(labels.help);
    }

    function updateRectangle(latlng) {
      if (!selection.start || !selection.rectangle) { return; }
      var dLat = Math.max(-4, Math.min(4, latlng.lat - selection.start.lat));
      var rawDLon = latlng.lng - selection.start.lng;
      var dLon = ((rawDLon + 540) % 360) - 180;
      dLon = Math.max(-4, Math.min(4, dLon));
      var endLat = Math.max(-90, Math.min(90, selection.start.lat + dLat));
      var endLon = selection.start.lng + dLon;
      var south = Math.min(selection.start.lat, endLat);
      var north = Math.max(selection.start.lat, endLat);
      var west = Math.min(selection.start.lng, endLon);
      var east = Math.max(selection.start.lng, endLon);
      selection.bounds = L.latLngBounds([south, west], [north, east]);
      selection.rectangle.setBounds(selection.bounds);
    }

    function beginRectangle(latlng) {
      selection.start = latlng;
      if (selection.rectangle) { map.removeLayer(selection.rectangle); }
      selection.rectangle = L.rectangle([latlng, latlng], {
        color: css('--accent'), weight: 2, fillColor: css('--accent'),
        fillOpacity: 0.15, dashArray: '6 4', interactive: false
      }).addTo(map);
      selection.bounds = L.latLngBounds(latlng, latlng);
      setStatus(labels.ready);
    }

    function finishSelection() {
      if (!selection.rectangle || !selection.bounds) {
        setStatus(labels.empty);
        return false;
      }
      var b = selection.bounds;
      var values = {
        west: b.getWest(), south: b.getSouth(),
        east: b.getEast(), north: b.getNorth()
      };
      selection.text = 'west=' + values.west.toFixed(6) +
        ', south=' + values.south.toFixed(6) +
        ', east=' + values.east.toFixed(6) +
        ', north=' + values.north.toFixed(6);
      selection.copyText = [
        values.west.toFixed(6), values.south.toFixed(6),
        values.east.toFixed(6), values.north.toFixed(6)
      ].join(',');
      coords.textContent = selection.text;
      result.hidden = false;
      clearButton.hidden = false;
      setStatus(labels.validated);
      stopMode();
      return true;
    }

    // Desktop: retain the original Leaflet mouse interaction.
    function onMouseDown(e) {
      if (!selection.active || !e.originalEvent || e.originalEvent.button !== 0) { return; }
      beginRectangle(e.latlng);
      if (e.originalEvent.preventDefault) { e.originalEvent.preventDefault(); }
    }
    function onMouseMove(e) {
      if (selection.active && selection.start) { updateRectangle(e.latlng); }
    }
    function onMouseUp() {
      if (selection.active && selection.start) { setStatus(labels.ready); }
    }
    function onContextMenu(e) {
      if (!selection.active) { return; }
      if (e.originalEvent && e.originalEvent.preventDefault) { e.originalEvent.preventDefault(); }
      finishSelection();
    }

    // Touch: use Pointer Events so one-finger drawing works on modern phones/tablets.
    function pointerLatLng(e) {
      var point = map.mouseEventToContainerPoint(e);
      return map.containerPointToLatLng(point);
    }
    function onPointerDown(e) {
      if (!selection.active || e.pointerType !== 'touch' || selection.pointerId !== null) { return; }
      e.preventDefault();
      selection.pointerId = e.pointerId;
      beginRectangle(pointerLatLng(e));
      if (mapElement.setPointerCapture) {
        try { mapElement.setPointerCapture(e.pointerId); } catch (ignore) {}
      }
    }
    function onPointerMove(e) {
      if (!selection.active || e.pointerType !== 'touch' || e.pointerId !== selection.pointerId || !selection.start) { return; }
      e.preventDefault();
      updateRectangle(pointerLatLng(e));
    }
    function onPointerUp(e) {
      if (e.pointerType !== 'touch' || e.pointerId !== selection.pointerId) { return; }
      e.preventDefault();
      updateRectangle(pointerLatLng(e));
      selection.pointerId = null;
      finishSelection();
    }
    function onPointerCancel(e) {
      if (e.pointerId !== selection.pointerId) { return; }
      selection.pointerId = null;
      selection.start = null;
      if (selection.rectangle) {
        map.removeLayer(selection.rectangle);
        selection.rectangle = null;
      }
      selection.bounds = null;
      setStatus(labels.drawing);
    }

    map.on('mousedown', onMouseDown);
    map.on('mousemove', onMouseMove);
    map.on('mouseup', onMouseUp);
    map.on('contextmenu', onContextMenu);
    mapElement.addEventListener('pointerdown', onPointerDown, { passive: false });
    mapElement.addEventListener('pointermove', onPointerMove, { passive: false });
    mapElement.addEventListener('pointerup', onPointerUp, { passive: false });
    mapElement.addEventListener('pointercancel', onPointerCancel, { passive: false });

    startButton.addEventListener('click', function () {
      if (selection.active) { stopMode(); setStatus(selection.text ? labels.validated : ''); }
      else { startMode(); }
    });
    clearButton.addEventListener('click', function () {
      stopMode();
      clearSelection();
    });
    copyButton.addEventListener('click', function () {
      if (!selection.copyText) { return; }
      var copied = function () { setStatus(labels.copied); };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(selection.copyText).then(copied).catch(function () {
          setStatus(selection.text);
        });
      } else {
        var input = document.createElement('textarea');
        input.value = selection.copyText;
        document.body.appendChild(input);
        input.select();
        try { document.execCommand('copy'); copied(); } catch (e) { setStatus(selection.text); }
        document.body.removeChild(input);
      }
    });
  }

  function renderRoutes(data) {
    var el = $('routes-map');
    var color = css('--route-1');
    if (!state.maps.routes) {
      state.maps.routes = baseMap(el);
      state.maps.routesLayer = L.layerGroup().addTo(state.maps.routes);
      state.maps.routes.on('zoomend', drawArrows);
      initRouteAreaSelection(state.maps.routes);
    }
    var map = state.maps.routes;
    var layer = state.maps.routesLayer;
    layer.clearLayers();
    var st = stationLatLng();
    var bounds = [];
    if (st) {
      L.circleMarker(st, { radius: 6, color: css('--surface'), weight: 2, fillColor: css('--series-2'), fillOpacity: 1 })
        .bindTooltip(esc(cfg.station.name)).addTo(layer);
      bounds.push(st);
    }
    var routes = data.routes || [];
    var max = routes.length ? Number(routes[0].passages) : 1;
    var lines = [];
    state.maps.routeArrows = [];
    // Least used routes first, so the busiest are drawn on top.
    routes.slice().reverse().forEach(function (r) {
      var i = routes.indexOf(r);
      // The route's most typical real track when positions are still kept, else a straight line entry → exit.
      var path = (r.path && r.path.length > 1) ? r.path : [[Number(r.from_lat), Number(r.from_lon)], [Number(r.to_lat), Number(r.to_lon)]];
      var w = 2 + 4 * (Number(r.passages) / max);
      var op = 0.95 - i * 0.06;
      var line = L.polyline(path, { color: color, weight: w, opacity: op, lineCap: 'round', lineJoin: 'round', smoothFactor: 1.5 })
        .bindTooltip(esc(zoneLabel(r.from)) + ' → ' + esc(zoneLabel(r.to)) + ' · ' + esc(t('routes.passages_n', { n: num(r.passages) })), { sticky: true });
      line.addTo(layer);
      // Outlined in the background colour so the arrow stands out on its own line.
      var poly = L.polygon([path[0], path[0], path[0]], { color: css('--surface'), weight: 1.5, fillColor: color, fillOpacity: 0.95, interactive: false }).addTo(layer);
      state.maps.routeArrows.push({ path: path, weight: w, poly: poly });
      line.arrow = poly;
      L.circleMarker(path[0], { radius: 3, color: color, weight: 1, fillColor: css('--surface'), fillOpacity: 1, interactive: false }).addTo(layer);
      lines[i] = line;
      bounds = bounds.concat(path);
    });
    // Re-centre only when the period changes, not on the automatic refresh (keeps the user's zoom).
    if (state.fitRange !== state.range) {
      state.fitRange = state.range;
      if (bounds.length > 1) {
        map.fitBounds(bounds, { padding: [24, 24], maxZoom: 11 });
      } else if (st) {
        map.setView(st, 9);
      } else {
        map.setView([48.5, 3], 5);
      }
    }
    drawArrows();
    setTimeout(function () { map.invalidateSize(); drawArrows(); }, 50);

    var list = $('routes-list');
    if (!routes.length) {
      list.innerHTML = '<li class="empty">' + esc(t('routes.empty')) + '</li>';
    } else {
      list.innerHTML = routes.map(function (r, i) {
        return '<li data-i="' + i + '" class="clickable" tabindex="0" role="button" data-list="route" data-from="' + esc(r.from) + '" data-to="' + esc(r.to) + '"' +
          ' data-title="' + esc(zoneLabel(r.from) + ' → ' + zoneLabel(r.to)) + '"><span class="route-name">' + esc(zoneLabel(r.from)) + '<span class="arrow">→</span>' +
          esc(zoneLabel(r.to)) + '</span><span class="val">' + esc(t('routes.passages_n', { n: num(r.passages) })) +
          ' · ' + esc(t('routes.vessels_n', { n: num(r.vessels) })) + '</span></li>';
      }).join('');
      Array.prototype.forEach.call(list.querySelectorAll('li[data-i]'), function (li) {
        var line = lines[Number(li.getAttribute('data-i'))];
        li.addEventListener('mouseenter', function () {
          line.setStyle({ color: css('--series-2') }); line.bringToFront();
          if (line.arrow) { line.arrow.setStyle({ fillColor: css('--series-2') }); line.arrow.bringToFront(); }
        });
        li.addEventListener('mouseleave', function () {
          line.setStyle({ color: color });
          if (line.arrow) { line.arrow.setStyle({ fillColor: color }); }
        });
      });
    }
    var dest = data.destinations || [];
    $('dest-list').innerHTML = dest.length ? dest.map(function (d) {
      return '<li class="clickable" tabindex="0" role="button" data-list="dest" data-value="' + esc(d.dkey) + '" data-title="' + esc(d.destination) + '">' +
        '<span>' + esc(d.destination) + '</span><span class="val">' + esc(t('routes.vessels_n', { n: num(d.vessels) })) + '</span></li>';
    }).join('') : '<li class="empty">' + esc(t('routes.no_dest')) + '</li>';
  }

  // ---------- Paging (Top vessels, Regulars) ----------
  // Rows per page and previous / next; hidden while everything fits on the smallest page.
  // sizes: page sizes offered (PAGE_SIZES by default). 1.3.1: the first row shown can be typed in, to jump to it.
  function renderPager(id, data, go, sizes) {
    var el = $(id);
    sizes = sizes || PAGE_SIZES;
    var total = data.total || 0, limit = data.limit || sizes[0], page = data.page || 0;
    if (total <= sizes[0]) { el.hidden = true; el.innerHTML = ''; return; }
    var last = Math.max(0, Math.ceil(total / limit) - 1);
    var a = page * limit + 1, b = Math.min(total, (page + 1) * limit);
    var pos = t('pager.range', { a: '\u0000', b: num(b), n: num(total) }).split('\u0000');
    el.hidden = false;
    el.innerHTML = '<div class="seg small" role="group" aria-label="' + esc(t('pager.per_page')) + '">' + sizes.map(function (n) {
      return '<button type="button" data-size="' + n + '" class="' + (n === limit ? 'on' : '') + '" aria-pressed="' + (n === limit) + '">' + num(n) + '</button>';
    }).join('') + '</div>' +
      '<div class="pager-nav"><button type="button" class="icon-btn" data-page="' + (page - 1) + '"' + (page <= 0 ? ' disabled' : '') +
      ' aria-label="' + esc(t('pager.prev')) + '">‹</button>' +
      '<span class="pager-pos">' + esc(pos[0]) + '<input type="number" class="pager-jump" min="1" max="' + total + '" value="' + a + '" inputmode="numeric" aria-label="' +
      esc(t('pager.jump')) + '" title="' + esc(t('pager.jump')) + '">' + esc(pos[1] || '') + '</span>' +
      '<button type="button" class="icon-btn" data-page="' + (page + 1) + '"' + (page >= last ? ' disabled' : '') +
      ' aria-label="' + esc(t('pager.next')) + '">›</button></div>';
    var jump = el.querySelector('.pager-jump');
    jump.style.width = (String(total).length + 3) + 'ch'; // set from script: the page's security policy refuses inline styles
    function bringCardBack() {
      // From the bottom of a long page, bring the card's title back on screen so the new page starts in view.
      var card = el.closest('.card');
      if (card && card.getBoundingClientRect().top < parseFloat(getComputedStyle(card).scrollMarginTop || '0')) { card.scrollIntoView({ block: 'start' }); }
    }
    jump.addEventListener('change', function () {
      var row = Math.round(Number(jump.value));
      if (!isFinite(row) || row < 1) { jump.value = a; return; }
      var pg = Math.min(last, Math.floor((Math.min(row, total) - 1) / limit));
      if (pg !== page) { bringCardBack(); go(pg, limit); } else { jump.value = a; }
    });
    jump.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); jump.blur(); } });
    el.onclick = function (e) {
      var btn = e.target.closest('button');
      if (!btn || btn.disabled) { return; }
      bringCardBack();
      if (btn.hasAttribute('data-size')) {
        var n = Number(btn.getAttribute('data-size'));
        if (n !== limit) { go(Math.floor(page * limit / n), n); } // keep the first row shown on screen
      } else {
        go(Math.max(0, Math.min(last, Number(btn.getAttribute('data-page')))), limit);
      }
    };
  }

  // ---------- Top vessels ----------
  function renderTop(data) {
    var tbody = $('top-table').querySelector('tbody');
    state.topPage = data.page || 0;
    renderPager('top-pager', data, function (page, limit) { state.topPage = page; state.topLimit = limit; saveView(); loadTop(); });
    if (!data.rows.length) {
      tbody.innerHTML = '<tr><td class="empty">' + esc(t('top.empty')) + '</td></tr>';
      return;
    }
    var first = (data.page || 0) * (data.limit || 0);
    tbody.innerHTML = data.rows.map(function (v, i) {
      var val;
      switch (data.by) {
        case 'days': val = t('top.days_n', { n: num(v.value) }); break;
        case 'length': val = num(v.value) + NB + 'm'; break;
        case 'speed': val = nf1.format(v.value) + NB + 'kn'; break;
        case 'distance': val = nm(v.value); break;
        default: val = t('top.passages_n', { n: num(v.value) });
      }
      return '<tr><td class="rank-n">' + (first + i + 1) + '</td><td>' + '<span class="flag" title="' + esc(v.country || '') + '">' +
        flag(v.country) + '</span>' + vlink(v) + '<span class="type">' + esc(typeLabel(v.shiptype, v.vclass)) +
        (v.length_m ? ' · ' + num(v.length_m) + NB + 'm' : '') + '</span></td><td class="r">' + esc(val) + '</td></tr>';
    }).join('');
  }

  // ---------- Remarkable ----------
  // The tags above the list are filters (1.2.0, issue #4): one click shows only that kind of vessel, a second
  // click shows them all again. The counts stay those of all interesting vessels.
  function renderRemarkable(data) {
    var c = data.counts || {};
    var on = data.tag || '';
    var keys = Object.keys(c).sort(function (a, b) { return c[b] - c[a]; });
    $('remarkable-counts').innerHTML = keys.map(function (k) {
      var d = TAG_ICONS[k] || TAG_ICONS.watchlist;
      var pressed = k === on;
      return '<button type="button" class="chip chip-filter' + (pressed ? ' on' : '') + (on && !pressed ? ' off' : '') + '" data-tag="' + esc(k) + '" aria-pressed="' + pressed + '"' +
        ' title="' + esc(pressed ? t('remarkable.filter_all') : t('remarkable.filter_only')) + '"><svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="' + d + '"/></svg>' +
        esc(t('tag.' + k)) + ' <span class="n">' + num(c[k]) + '</span></button>';
    }).join('');
    var list = $('remarkable-list');
    if (!data.rows.length) {
      list.innerHTML = '<li class="empty">' + esc(t(on ? 'remarkable.empty_tag' : 'remarkable.empty')) + '</li>';
      return;
    }
    list.innerHTML = data.rows.map(function (v) {
      return '<li><div><span class="flag">' + flag(v.country) + '</span>' + vlink(v) + '<span class="type">' +
        esc(typeLabel(v.shiptype, v.vclass)) + (v.length_m ? ' · ' + num(v.length_m) + NB + 'm' : '') + '</span></div>' +
        '<div class="when">' + esc(fmtDateTime.format(new Date(v.start_ts * 1000))) + '</div>' +
        '<div class="chips">' + tagChips(v.tags) + '</div></li>';
    }).join('');
  }

  // ---------- Fleet ----------
  // HTML bars rather than a chart: labels stay readable on a phone and every row opens its vessel list.
  function bars(el, rows) {
    if (!rows.length) {
      el.innerHTML = '<li class="empty">' + esc(t('top.empty')) + '</li>';
      return;
    }
    var max = Math.max.apply(null, rows.map(function (r) { return r.n; }));
    el.innerHTML = rows.map(function (r) {
      return '<li><button type="button" class="bar-row" data-list="' + r.kind + '" data-value="' + esc(r.value) + '" data-title="' + esc(r.title) + '">' +
        '<span class="bar-label">' + (r.flag ? '<span class="bar-flag" aria-hidden="true">' + r.flag + '</span>' : '') + esc(r.label) + '</span>' +
        '<span class="bar-track"><span class="bar-fill"></span></span>' +
        '<span class="bar-n">' + num(r.n) + '</span></button></li>';
    }).join('');
    Array.prototype.forEach.call(el.querySelectorAll('.bar-fill'), function (f, i) {
      f.style.width = Math.max(2, rows[i].n / max * 100) + '%'; // CSSOM, allowed by the CSP
    });
  }
  var regionNames = null;
  try { regionNames = new Intl.DisplayNames([locale], { type: 'region' }); } catch (e) { regionNames = null; }
  function countryName(cc) {
    try { return (regionNames && regionNames.of(cc)) || cc; } catch (e) { return cc; }
  }
  function renderFleet(data) {
    var cats = {};
    data.types.forEach(function (r) {
      var k = typeCat(r.shiptype, null);
      cats[k] = (cats[k] || 0) + Number(r.vessels);
    });
    bars($('fleet-types'), Object.keys(cats).map(function (k) {
      return { kind: 'type', value: k, label: t('type.' + k), title: t('type.' + k), n: cats[k] };
    }).sort(function (a, b) { return b.n - a.n; }));
    bars($('fleet-flags'), data.flags.map(function (f) {
      var name = countryName(f.country);
      return { kind: 'flag', value: f.country, label: name, title: flag(f.country) + ' ' + name, flag: flag(f.country), n: Number(f.vessels) };
    }));
    renderMix(data, cats);
  }

  // ---------- Fleet composition (1.3.1): flags and types of the vessels seen over the period, as donuts ----------
  var MIX_FLAG_COLORS = ['#2a78d6', '#eb6834', '#1baf7a', '#d9a11e', '#8a63c9', '#d660a8', '#3fa7a3', '#c8463a'];
  var MIX_OTHERS = '#9a998f', MIX_UNKNOWN = '#c9c8c0';
  function renderMix(data, cats) {
    var total = Object.keys(cats).reduce(function (x, k) { return x + cats[k]; }, 0);
    $('mix-note').textContent = total ? t('mix.note', { n: num(total), period: periodLabel() }) : '';
    var flags = data.flags.slice(0, 8).map(function (f, i) {
      var name = countryName(f.country);
      return { label: flag(f.country) + ' ' + name, n: Number(f.vessels), color: MIX_FLAG_COLORS[i], list: { by: 'flag', value: f.country }, title: flag(f.country) + ' ' + name };
    });
    var shown = flags.reduce(function (x, f) { return x + f.n; }, 0);
    var flagged = data.flagged != null ? Number(data.flagged) : shown;
    if (flagged - shown > 0) { flags.push({ label: t('mix.others'), n: flagged - shown, color: MIX_OTHERS }); }
    if (total - flagged > 0) { flags.push({ label: t('mix.no_flag'), n: total - flagged, color: MIX_UNKNOWN }); }
    var types = Object.keys(cats).map(function (k) {
      return { label: t('type.' + k), n: cats[k], color: TYPE_COLORS[k] || TYPE_COLORS.other, list: { by: 'type', value: k }, title: t('type.' + k) };
    }).sort(function (a, b) { return b.n - a.n; });
    donut('chart-mix-flags', flags);
    donut('chart-mix-types', types);
  }
  function donut(id, rows) {
    var sum = rows.reduce(function (x, r) { return x + r.n; }, 0);
    makeChart(id, {
      type: 'doughnut',
      data: {
        labels: rows.map(function (r) { return r.label; }),
        datasets: [{ data: rows.map(function (r) { return r.n; }), backgroundColor: rows.map(function (r) { return r.color; }),
          borderColor: css('--surface'), borderWidth: 2, hoverOffset: 6 }]
      },
      options: {
        responsive: true, maintainAspectRatio: false, cutout: '58%',
        plugins: {
          legend: { position: window.innerWidth < 600 ? 'bottom' : 'right', labels: { boxWidth: 10, boxHeight: 10, padding: 6, font: { size: 11 } } },
          tooltip: { callbacks: { label: function (c) {
            return ' ' + c.label + ': ' + num(c.raw) + ' (' + Math.round(c.raw * 100 / (sum || 1)) + NB + '%)';
          } } }
        },
        // A slice opens the list of its vessels, like the bars of the Fleet card ("Others" has no list).
        onClick: function (e, els) {
          var r = els.length ? rows[els[0].index] : null;
          if (r && r.list) { showList({ by: r.list.by, value: r.list.value, days: range().days }, r.title); }
        },
        onHover: function (e, els) {
          var r = els.length ? rows[els[0].index] : null;
          e.native.target.style.cursor = r && r.list ? 'pointer' : 'default';
        }
      }
    });
  }

  // ---------- Traffic density (heatmap of tracks) ----------
  // Same colours as .density-ramp in app.css.
  var DENSITY_GRADIENT = { 0.2: '#3987e5', 0.45: '#19b37f', 0.7: '#f2c230', 1: '#f0551e' };
  var fmtDayLong = new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
  // Radius in pixels of a cell of about 1.1 km at the current zoom, so the heat keeps its real size.
  function densityRadius(map) {
    var lat = map.getCenter().lat;
    var mPerPx = 40075016.686 * Math.cos(lat * Math.PI / 180) / Math.pow(2, map.getZoom() + 8);
    var r = 1100 / mPerPx;
    return Math.max(5, Math.min(48, r * 1.25)); // a little wider than a cell: neighbouring cells merge into a lane
  }
  // Range by direction drawn on the density map (1.1.4): for each 10° sector, the furthest position of the period
  // (solid) and the all-time record (dashed), as a stepped outline around the station, like the range chart.
  function destPoint(lat, lon, bearingDeg, nmDist) {
    var R = 3440.065, d = nmDist / R, b = bearingDeg * Math.PI / 180;
    var p1 = lat * Math.PI / 180, l1 = lon * Math.PI / 180;
    var p2 = Math.asin(Math.sin(p1) * Math.cos(d) + Math.cos(p1) * Math.sin(d) * Math.cos(b));
    var l2 = l1 + Math.atan2(Math.sin(b) * Math.sin(d) * Math.cos(p1), Math.cos(d) - Math.sin(p1) * Math.sin(p2));
    return [p2 * 180 / Math.PI, ((l2 * 180 / Math.PI) + 540) % 360 - 180];
  }
  function rangeOutline(st, values) {
    var pts = [];
    for (var i = 0; i < 36; i++) {
      var d = Number(values[i]) || 0;
      // Arc of the sector at its range (every 2°), so a long range reads as a wedge, not a spike.
      for (var a = i * 10; a <= i * 10 + 10; a += 2) { pts.push(d > 0 ? destPoint(st[0], st[1], a, d) : st); }
    }
    return pts;
  }
  function drawDensityRange() {
    var g = state.maps.densityRange;
    var st = stationLatLng();
    if (!g || !st || !last.polar) { return; }
    g.period.clearLayers();
    g.all.clearLayers();
    var c1 = css('--series-1'), c3 = css('--text-2');
    if (Math.max.apply(null, last.polar.period || [0]) > 0) {
      L.polygon(rangeOutline(st, last.polar.period), { color: c1, weight: 2, fillColor: c1, fillOpacity: 0.06, interactive: false }).addTo(g.period);
    }
    if (Math.max.apply(null, last.polar.all || [0]) > 0) {
      L.polygon(rangeOutline(st, last.polar.all), { color: c3, weight: 1.5, dashArray: '5 5', fill: false, interactive: false }).addTo(g.all);
    }
  }

  // 1.3.0: the heat layer cannot draw on a map without size (hidden tab, folded card); it is drawn again when shown.
  if (window.L && L.HeatLayer && L.HeatLayer.prototype._redraw) {
    var heatRedraw = L.HeatLayer.prototype._redraw;
    L.HeatLayer.prototype._redraw = function () {
      if (this._map && !this._map.getContainer().offsetWidth) { this._frame = null; return; }
      return heatRedraw.apply(this, arguments);
    };
  }
  function distNm(a, b) {
    var r = Math.PI / 180, dLat = (b[0] - a[0]) * r, dLon = (b[1] - a[1]) * r;
    var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(a[0] * r) * Math.cos(b[0] * r) * Math.sin(dLon / 2) * Math.sin(dLon / 2);
    return 2 * 3440.065 * Math.asin(Math.min(1, Math.sqrt(h)));
  }
  // 1.3.1: the cells framed. A few cells far away (a wrong position kept before the checks of 1.2.2) zoomed the
  // map out to a whole sea: cells beyond the station's best range ever (+25 %) are left out, then those beyond
  // 1.5 × the distance of the nearest 95 %. A roaming station has no fixed range: all cells are framed.
  function densityFrame(cells, st) {
    var pts = cells.map(function (c) { return [c[0], c[1]]; });
    if (!st || cfg.station.roaming || pts.length < 5) { return pts; }
    var best = last.polar && last.polar.all ? Math.max.apply(null, last.polar.all.map(Number)) : 0;
    var d = pts.map(function (p) { return distNm(st, p); });
    if (best > 0) {
      var keep = pts.filter(function (p, i) { return d[i] <= best * 1.25 + 2; });
      if (keep.length) { d = d.filter(function (x) { return x <= best * 1.25 + 2; }); pts = keep; }
    }
    var sorted = d.slice().sort(function (x, y) { return x - y; });
    var limit = Math.max(sorted[Math.floor(0.95 * (sorted.length - 1))] * 1.5, 5);
    return pts.filter(function (p, i) { return d[i] <= limit; });
  }
  function renderDensity(data) {
    var el = $('density-map');
    if (typeof L.heatLayer !== 'function') { return; }
    // 1.3.0: a hidden map (other tab, folded card) has no size and the heat layer cannot draw: drawn when shown.
    if (!el.offsetWidth) { state.pendingDensity = data; return; }
    state.pendingDensity = null;
    if (!state.maps.density) {
      state.maps.density = baseMap(el, { maxZoom: 13, zoomSnap: 0.5 });
      state.maps.densityStation = L.layerGroup().addTo(state.maps.density);
      state.maps.densityHeat = L.heatLayer([], { minOpacity: 0.35, maxZoom: 13, max: 1, gradient: DENSITY_GRADIENT }).addTo(state.maps.density);
      // Range outlines, each one can be hidden from the map's layer control.
      state.maps.densityRange = { period: L.layerGroup().addTo(state.maps.density), all: L.layerGroup().addTo(state.maps.density) };
      var overlays = {};
      overlays[esc(t('density.range_period'))] = state.maps.densityRange.period;
      overlays[esc(t('density.range_all'))] = state.maps.densityRange.all;
      L.control.layers(null, overlays, { collapsed: window.innerWidth < 600, position: 'topright' }).addTo(state.maps.density);
      state.maps.density.on('zoomend', function () {
        var r = densityRadius(state.maps.density);
        state.maps.densityHeat.setOptions({ radius: r, blur: r * 0.85 });
      });
    }
    var map = state.maps.density;
    var cells = data.cells || [];
    // Logarithmic intensity: quiet lanes stay visible next to a busy port.
    var lmax = Math.log(1 + (data.max || 1));
    var pts = cells.map(function (c) { return [c[0], c[1], Math.log(1 + c[2]) / lmax]; });
    state.maps.densityStation.clearLayers();
    var st = stationLatLng();
    if (st) {
      L.circleMarker(st, { radius: 6, color: css('--surface'), weight: 2, fillColor: css('--series-2'), fillOpacity: 1 })
        .bindTooltip(esc(cfg.station.name)).addTo(state.maps.densityStation);
    }
    if (state.densityRange !== state.range) {
      state.densityRange = state.range;
      map.invalidateSize(); // the card may have just been laid out: frame with the real map size
      // Frame the busiest areas (the first 2,000, sorted by the server), not the odd far-away cell.
      var b = densityFrame(cells.slice(0, 2000), st);
      if (st) { b.push(st); }
      if (!cells.length && st && last.polar && last.polar.period) { b = b.concat(rangeOutline(st, last.polar.period)); }
      if (b.length > 1) { map.fitBounds(b, { padding: [16, 16], maxZoom: 11 }); } else if (st) { map.setView(st, 9); } else { map.setView([48.5, 3], 5); }
    }
    var r = densityRadius(map);
    state.maps.densityHeat.setOptions({ radius: r, blur: r * 0.85 });
    state.maps.densityHeat.setLatLngs(pts);
    drawDensityRange();
    setTimeout(function () { map.invalidateSize(); }, 50);
    var note = cells.length ? t('density.note', { n: num(cells.length) }) : t('density.empty');
    // After an update the worker first goes through the positions already kept: say how far it is.
    if (data.computed_until && data.computed_until < Date.now() / 1000 - 2 * 3600) {
      note = t('density.catching_up', { d: fmtDateTime.format(new Date(data.computed_until * 1000)) }) + (cells.length ? ' ' + note : '');
    }
    var since = range().days != null ? new Date(Date.now() - (range().days - 1) * 86400000).toISOString().slice(0, 10) : '0000-00-00';
    if (cells.length && data.first_day && data.first_day > since) {
      note += ' ' + t('density.since', { d: fmtDayLong.format(new Date(data.first_day + 'T00:00:00Z')) });
    }
    if (data.truncated) { note += ' ' + t('density.truncated'); }
    $('density-note').textContent = note;
  }

  // ---------- Range polar ----------
  // Date (with year) and, when known, time of a range record; older records only have their day.
  var fmtRecTime = dtf({ day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  var fmtRecDay = new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
  function recordWhen(r) {
    return r.ts ? fmtRecTime.format(new Date(r.ts * 1000)) : fmtRecDay.format(new Date(r.day + 'T00:00:00Z'));
  }
  function renderPolar(data) {
    var labels = [];
    for (var i = 0; i < 36; i++) {
      var deg = i * 10;
      labels.push(deg % 90 === 0 ? t('dir.' + ['N', 'E', 'S', 'W'][deg / 90]) : (deg % 30 === 0 ? deg + '°' : ''));
    }
    var c1 = css('--series-1');
    makeChart('chart-polar', {
      type: 'radar',
      data: {
        labels: labels,
        datasets: [
          { label: t('range.period'), data: data.period, borderColor: c1, backgroundColor: hexA(c1, 0.18), borderWidth: 2, pointRadius: 0, pointHoverRadius: 5, fill: true },
          { label: t('range.all'), data: data.all, borderColor: css('--text-3'), borderDash: [4, 4], borderWidth: 1.5, pointRadius: 0, pointHoverRadius: 4, fill: false }
        ]
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        plugins: {
          legend: { position: 'bottom', labels: { boxWidth: 12, boxHeight: 2 } },
          tooltip: { callbacks: {
            title: function (items) { return t('range.sector', { a: items[0].dataIndex * 10, b: items[0].dataIndex * 10 + 10 }); },
            label: function (i) { return ' ' + i.dataset.label + ' : ' + nmKm(i.raw); },
            // Who set the record and when; said once when the period's record is the all-time one.
            afterLabel: function (i) {
              var recs = i.datasetIndex === 0 ? data.period_rec : data.all_rec;
              var r = recs && recs[i.dataIndex];
              if (!r || !(i.raw > 0)) { return ''; }
              var p = data.period_rec && data.period_rec[i.dataIndex];
              if (i.datasetIndex === 1 && p && p.mmsi === r.mmsi && p.day === r.day && data.period[i.dataIndex] === i.raw) { return ''; }
              return '   ' + vname(r) + ' · ' + recordWhen(r);
            }
          } }
        },
        scales: { r: { beginAtZero: true, angleLines: { color: css('--grid') }, grid: { color: css('--grid') },
          pointLabels: { color: css('--text-2'), font: { size: 12, weight: '600' } },
          ticks: { backdropColor: 'transparent', color: css('--text-3'), callback: function (v) { return v + NB + 'NM'; } } } }
      }
    });
    var maxP = Math.max.apply(null, data.period);
    $('range-note').textContent = maxP > 0 ? t('range.note', { d: nmKm(maxP) }) : t('range.empty');
    var far = data.furthest || [];
    $('furthest-list').innerHTML = far.length ? far.map(function (v) {
      return '<li><span class="rank-main"><span class="flag">' + flag(v.country) + '</span>' + vlink(v) +
        '<span class="type">' + esc((v.ts ? fmtDateTime.format(new Date(v.ts * 1000)) : (v.day ? fmtDayShort.format(new Date(v.day + 'T00:00:00Z')) : '')) +
          (v.dir ? ' · ' + t('dir.' + v.dir) : '')) + '</span></span>' +
        '<span class="val">' + esc(nm(v.dist)) + '</span></li>';
    }).join('') : '<li class="empty">' + esc(t('range.empty')) + '</li>';
  }

  // ---------- Durations ----------
  function dur(sec) {
    sec = Math.max(0, Number(sec) || 0);
    if (sec < 3600) { return t('time.minutes', { n: Math.max(1, Math.round(sec / 60)) }); }
    if (sec < 3 * 3600 && Math.round(sec / 60) % 60 !== 0) {
      var m = Math.round(sec / 60);
      return t('dur.hm', { h: Math.floor(m / 60), m: String(m % 60).padStart(2, '0') });
    }
    if (sec < 48 * 3600) { return t('time.hours', { n: Math.round(sec / 3600) }); }
    return t('dur.days', { n: nf1.format(sec / 86400) });
  }

  // ---------- Regulars (time between passages) ----------
  function renderRegulars(data) {
    var tbody = $('regulars-table').querySelector('tbody');
    var rows = data.rows || [];
    state.regPage = data.page || 0;
    renderPager('regulars-pager', data, function (page, limit) { state.regPage = page; state.regLimit = limit; saveView(); loadRegulars(); });
    if (!rows.length) {
      tbody.innerHTML = '<tr><td class="empty">' + esc(t('reg.empty')) + '</td></tr>';
      return;
    }
    var first = (data.page || 0) * (data.limit || 0);
    tbody.innerHTML = rows.map(function (v, i) {
      return '<tr><td class="rank-n">' + (first + i + 1) + '</td><td><span class="flag" title="' + esc(v.country || '') + '">' + flag(v.country) + '</span>' +
        vlink(v) + '<span class="type">' + esc(typeLabel(v.shiptype, v.vclass)) + ' · ' + esc(t('top.passages_n', { n: num(v.passages) })) + '</span></td>' +
        '<td class="r"><span class="reg-every">' + esc(t('reg.every', { d: dur(v.avg) })) + '</span>' +
        '<span class="type">' + esc(t('reg.spread', { d: dur(v.sd) })) + '</span></td></tr>';
    }).join('');
  }

  // ---------- Busiest hours (weekday x hour) ----------
  var WEEKDAYS = [];
  (function () {
    var f = new Intl.DateTimeFormat(locale, { weekday: 'short', timeZone: 'UTC' });
    var fl = new Intl.DateTimeFormat(locale, { weekday: 'long', timeZone: 'UTC' });
    for (var d = 0; d < 7; d++) {
      var date = new Date(Date.UTC(2024, 0, 1 + d)); // 1 Jan 2024 was a Monday
      WEEKDAYS.push({ s: f.format(date).replace(/\.$/, ''), l: fl.format(date) });
    }
  })();
  function hh(h) { return String(h).padStart(2, '0') + ':00'; }
  function renderHeatmap(data) {
    var el = $('heatmap');
    var max = data.max || 0;
    if (!data.hours || max <= 0) {
      el.innerHTML = '<p class="empty">' + esc(t('heat.empty')) + '</p>';
      $('heatmap-note').textContent = '';
      return;
    }
    var html = '<div class="hm-row hm-head"><span></span>';
    for (var h = 0; h < 24; h++) { html += '<span class="hm-h' + (h % 6 === 0 ? ' major' : (h % 3 === 0 ? ' minor' : '')) + '">' + (h % 3 === 0 ? h : '') + '</span>'; }
    html += '</div>';
    var best = null, low = null;
    data.cells.forEach(function (row, d) {
      html += '<div class="hm-row"><span class="hm-day" title="' + esc(WEEKDAYS[d].l) + '">' + esc(WEEKDAYS[d].s) + '</span>';
      row.forEach(function (v, h) {
        var tip = WEEKDAYS[d].l + ' ' + hh(h) + '–' + hh((h + 1) % 24) + ' · ' + (v == null ? t('heat.nodata') : t('heat.avg', { n: nf1.format(v) }));
        html += '<span class="hm-cell' + (v == null ? ' nodata' : '') + '" data-v="' + (v == null ? '' : v) + '" title="' + esc(tip) + '" aria-label="' + esc(tip) + '"></span>';
        if (v != null) {
          if (!best || v > best.v) { best = { v: v, d: d, h: h }; }
          if (!low || v < low.v) { low = { v: v, d: d, h: h }; }
        }
      });
      html += '</div>';
    });
    html += '<div class="hm-legend"><span>' + esc(t('heat.less')) + '</span>';
    for (var k = 1; k <= 5; k++) { html += '<span class="hm-cell" data-v="' + (max * k / 5) + '"></span>'; }
    html += '<span>' + esc(t('heat.more', { n: nf1.format(max) })) + '</span></div>';
    el.innerHTML = html;
    var accent = css('--series-1');
    Array.prototype.forEach.call(el.querySelectorAll('.hm-cell[data-v]'), function (c) {
      var v = c.getAttribute('data-v');
      if (v === '') { return; }
      c.style.backgroundColor = hexA(accent, 0.1 + 0.9 * Math.min(1, Number(v) / max)); // CSSOM, allowed by the CSP
    });
    $('heatmap-note').textContent = t('heat.note', {
      days: num(data.days),
      best: WEEKDAYS[best.d].l + ' ' + hh(best.h), bv: nf1.format(best.v),
      low: WEEKDAYS[low.d].l + ' ' + hh(low.h), lv: nf1.format(low.v)
    });
  }

  // ---------- Station reception (uptime) ----------
  var fmtDayWeek = new Intl.DateTimeFormat(locale, { weekday: 'short', day: '2-digit', month: 'short', timeZone: 'UTC' });
  function renderUptime(data) {
    var el = $('uptime');
    var strip = data.strip || [];
    var labels = { ok: t('up.ok'), none: t('up.none'), now: t('up.now'), before: t('up.before'), future: '', skip: '' };
    var html = '<div class="up-row up-head"><span></span>';
    for (var h = 0; h < 24; h++) { html += '<span class="up-h">' + (h % 6 === 0 ? h : '') + '</span>'; }
    html += '</div>';
    strip.forEach(function (r) {
      var date = new Date(r.day + 'T00:00:00Z');
      var day = fmtDayWeek.format(date);
      html += '<div class="up-row"><span class="up-day" title="' + esc(day) + '">' + esc(fmtDayShort.format(date)) + '</span>';
      r.cells.forEach(function (c, h) {
        var tip = labels[c] ? day + ' ' + hh(h) + ' · ' + labels[c] : '';
        html += '<span class="up-cell ' + c + '"' + (tip ? ' title="' + esc(tip) + '" aria-label="' + esc(tip) + '"' : ' aria-hidden="true"') + '></span>';
      });
      html += '</div>';
    });
    html += '<div class="up-legend"><span class="up-cell ok"></span>' + esc(t('up.ok')) + '<span class="up-cell none"></span>' + esc(t('up.none')) +
      '<span class="up-cell before"></span>' + esc(t('up.before')) + '</div>';
    el.innerHTML = html;
    var sum = $('uptime-summary');
    if (data.uptime == null) {
      sum.textContent = t('up.waiting');
    } else {
      sum.textContent = t('up.summary', { p: nf1.format(data.uptime), period: periodLabel() }) + ' · ' +
        (data.gaps_total ? t('up.gaps', { n: num(data.gaps_total), d: dur(data.longest * 3600) }) : t('up.nogap'));
    }
    var gl = $('uptime-gaps');
    gl.innerHTML = (data.gaps || []).map(function (g) {
      return '<li><span>' + esc(fmtDateTime.format(new Date(g.from * 1000)) + ' → ' + fmtDateTime.format(new Date(g.to * 1000))) + '</span>' +
        '<span class="val">' + esc(dur(g.hours * 3600)) + '</span></li>';
    }).join('');
    gl.hidden = !(data.gaps || []).length;
  }
  function hexA(hex, a) {
    var m = /^#?([0-9a-f]{6})$/i.exec(hex);
    if (!m) { return hex; }
    var n = parseInt(m[1], 16);
    return 'rgba(' + (n >> 16) + ',' + ((n >> 8) & 255) + ',' + (n & 255) + ',' + a + ')';
  }

  // ---------- Vessel dialog ----------
  var SILHOUETTE = '<svg viewBox="0 0 120 60" aria-hidden="true"><path fill="currentColor" d="M8 38h104l-12 16H22z"/><path fill="currentColor" opacity=".55" d="M34 22h40v14H34zM78 28h14v8H78zM44 10h8v12h-8z"/><path d="M4 58c6 0 6-3 12-3s6 3 12 3 6-3 12-3 6 3 12 3 6-3 12-3 6 3 12 3 6-3 12-3 6 3 12 3 6-3 12-3" fill="none" stroke="currentColor" stroke-width="2" opacity=".5"/></svg>';

  function openVessel(mmsi) {
    var dlg = $('vessel-dialog');
    var body = $('vd-body');
    body.setAttribute('data-mmsi', String(mmsi));
    body.innerHTML = '<p class="muted">' + esc(t('status.loading')) + '</p>';
    if (!dlg.open) { dlg.showModal(); }
    api('vessel', { mmsi: mmsi }).then(function (v) {
      if (body.getAttribute('data-mmsi') !== String(mmsi)) { return; } // another vessel was opened meanwhile
      var photo = '<div class="vd-photo-wait">' + SILHOUETTE + '</div>';
      var credit = '<div class="vd-credit" id="vd-credit">' + esc(t('vessel.photo_loading')) + '</div>';
      var facts = [
        ['MMSI', v.mmsi],
        [t('vessel.imo'), v.imo],
        [t('vessel.eni'), v.eni],
        [t('vessel.callsign'), v.callsign],
        [t('vessel.type'), typeLabel(v.shiptype, v.vclass) + (v.shiptype ? ' (' + v.shiptype + ')' : '')],
        [t('vessel.class'), v.vclass ? t('class.' + v.vclass) : null],
        [t('vessel.flag'), v.country ? flag(v.country) + ' ' + v.country : null],
        [t('vessel.size'), v.length_m ? v.length_m + ' × ' + (v.beam_m || '?') + ' m' : null],
        [t('vessel.draught'), v.draught_m ? nf1.format(v.draught_m) + ' m' : null],
        [t('vessel.destination'), v.destination ? v.destination + (v.destination_name ? ' (' + v.destination_name + ')' : '') : v.destination],
        [t('vessel.first_seen'), fmtDate.format(new Date(v.first_seen * 1000))],
        [t('vessel.last_seen'), fmtDateTime.format(new Date(v.last_seen * 1000)) + ' (' + ago(v.last_seen) + ')'],
        [t('vessel.passages'), num(v.passages) + ' · ' + t('top.days_n', { n: num(v.days_seen) })],
        [t('vessel.gaps'), v.gaps ? t('vessel.gaps_val', { avg: dur(v.gaps.avg), min: dur(v.gaps.min), max: dur(v.gaps.max) }) : null],
        [t('vessel.max_dist'), nmKm(v.max_dist_nm)],
        [t('vessel.max_speed'), v.max_speed_kn != null ? nf1.format(v.max_speed_kn) + ' kn' : null],
        [t('vessel.msgs'), num(v.msgs)]
      ].filter(function (f) { return f[1] != null && f[1] !== '' && f[1] !== 0; });
      var passages = (v.recent_passages || []).map(function (p) {
        var route = Number(p.closed) ? esc(zoneLabel(p.entry_zone)) + ' → ' + esc(zoneLabel(p.exit_zone)) : esc(t('vessel.ongoing'));
        return '<li>' + esc(fmtDateTime.format(new Date(p.start_ts * 1000))) + ' · ' + route +
          (p.max_dist_nm != null ? ' · ' + esc(nm(p.max_dist_nm)) : '') + '</li>';
      }).join('');
      body.innerHTML =
        '<div class="vd-head"><div><h2 id="vd-title"><span class="flag">' + flag(v.country) + '</span>' + esc(vname(v)) + '</h2>' +
        '<div class="chips vd-tags"></div></div>' +
        '<button type="button" class="icon-btn" id="vd-close" aria-label="' + esc(t('vessel.close')) + '">✕</button></div>' +
        '<div class="vd-grid"><div><div class="vd-photo">' + photo + '</div>' + credit + '</div>' +
        '<div><dl class="facts">' + facts.map(function (f) { return '<dt>' + esc(f[0]) + '</dt><dd>' + esc(f[1]) + '</dd>'; }).join('') + '</dl>' +
        (v.name ? '' : '<p class="muted small vd-noname">' + esc(t(v.vclass === 'B' ? 'vessel.no_name_b' : 'vessel.no_name')) + '</p>') + '</div></div>' +
        (v.trace && v.trace.length ? '<div class="vd-map" id="vd-map"></div>' : '<p class="muted small">' + esc(t('vessel.no_trace')) + '</p>') +
        (passages ? '<div class="vd-passages"><h3 class="sub">' + esc(t('vessel.recent')) + '</h3><ul>' + passages + '</ul></div>' : '') +
        '<div class="vd-links"><span class="muted">' + esc(t('vessel.more')) + '</span>' +
        '<a href="' + esc(v.links.aiscatcher) + '" target="_blank" rel="noopener">aiscatcher.org</a>' +
        '<a href="' + esc(v.links.vesselfinder) + '" target="_blank" rel="noopener">VesselFinder</a>' +
        '<a href="' + esc(v.links.shipspotting) + '" target="_blank" rel="noopener">' + esc(t('vessel.shipspotting')) + '</a></div>';
      body.querySelector('.vd-tags').innerHTML = tagChips(v.tags);
      loadPhoto(v);
      $('vd-close').addEventListener('click', function () { dlg.close(); });
      if (v.trace && v.trace.length) {
        var map = baseMap($('vd-map'), { zoomControl: true });
        var pts = v.trace.map(function (p) { return [p[0], p[1]]; });
        L.polyline(pts, { color: css('--series-1'), weight: 3, opacity: 0.9 }).addTo(map);
        var last = pts[pts.length - 1];
        L.circleMarker(last, { radius: 6, color: css('--surface'), weight: 2, fillColor: css('--series-1'), fillOpacity: 1 })
          .bindTooltip(esc(t('vessel.last_pos', { d: fmtDateTime.format(new Date(v.trace[v.trace.length - 1][2] * 1000)) }))).addTo(map);
        var st = stationLatLng();
        if (st) { L.circleMarker(st, { radius: 5, color: css('--surface'), weight: 2, fillColor: css('--series-2'), fillOpacity: 1 }).bindTooltip(esc(cfg.station.name)).addTo(map); }
        map.fitBounds(pts.length > 1 ? pts : [last, last], { padding: [20, 20], maxZoom: 13 });
        setTimeout(function () { map.invalidateSize(); }, 60);
      }
    }).catch(function () {
      body.innerHTML = '<p>' + esc(t('error.load')) + '</p><button type="button" class="btn secondary" id="vd-close">' + esc(t('vessel.close')) + '</button>';
      $('vd-close').addEventListener('click', function () { dlg.close(); });
    });
  }
  // Photo after the card is open: the free sources can take a few seconds the first time.
  function loadPhoto(v) {
    api('photo', { mmsi: v.mmsi }).then(function (d) {
      var box = document.querySelector('#vd-body .vd-photo');
      var cr = $('vd-credit');
      if (!box || !cr || String(v.mmsi) !== String(($('vd-body').getAttribute('data-mmsi')))) { return; }
      var p = d.photo;
      var add = cfg.isAdmin ? ' <a href="admin.php?photo_mmsi=' + encodeURIComponent(v.mmsi) + '#photos">' + esc(p ? t('vessel.photo_replace') : t('vessel.photo_add')) + '</a>' : '';
      if (!p) {
        cr.innerHTML = esc(v.imo ? t('vessel.no_photo') : t('vessel.no_photo_imo')) + add;
        return;
      }
      var img = '<img src="' + esc(p.thumb) + '" alt="' + esc(vname(v)) + '" loading="lazy">';
      box.innerHTML = p.page ? '<a href="' + esc(p.page) + '" target="_blank" rel="noopener">' + img + '</a>' : img;
      var who = p.source === 'local'
        ? t('vessel.photo_local', { a: p.author || t('vessel.photo_station') })
        : t('vessel.photo_credit', { a: p.author || '?', l: p.license || '?' }) + ' · ' + (p.source === 'wikidata' ? 'Wikidata / Wikimedia Commons' : 'Wikimedia Commons');
      cr.innerHTML = esc(who) + add;
    }).catch(function () {
      var cr = $('vd-credit');
      if (cr) { cr.textContent = t('vessel.no_photo_error'); }
    });
  }

  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('.vlink') : null;
    if (b) { openVessel(b.getAttribute('data-mmsi')); return; }
    var l = e.target.closest ? e.target.closest('[data-list]') : null;
    if (l) { openList(l); }
  });
  document.addEventListener('keydown', function (e) {
    if ((e.key === 'Enter' || e.key === ' ') && e.target.matches && e.target.matches('[data-list][role="button"]')) {
      e.preventDefault();
      openList(e.target);
    }
  });

  // ---------- Vessel list (a type, a flag, a route, a destination) ----------
  function periodLabel() { return t('range.label.' + state.range); }
  function openList(el) {
    var kind = el.getAttribute('data-list');
    var params = { by: kind, days: range().days };
    if (kind === 'route' || kind === 'link') {
      params.from = el.getAttribute('data-from');
      params.to = el.getAttribute('data-to');
    } else {
      params.value = el.getAttribute('data-value');
    }
    if (el.getAttribute('data-type')) { params.type = el.getAttribute('data-type'); }
    showList(params, el.getAttribute('data-title'));
  }
  // Lists for one bar of the vessel chart (an hour, a day or a month) carry their own time span.
  var TIME_LISTS = { hour: 1, day: 1, month: 1 };
  var listReq = 0;
  function showList(params, title, keep) {
    var dlg = $('list-dialog');
    var body = $('ld-body');
    var kind = params.by;
    var timed = TIME_LISTS[kind] === 1;
    var req = ++listReq;
    // Changing the sort or the band keeps the list on screen (dimmed) until the new one arrives.
    if (keep) { body.classList.add('is-loading'); } else { body.innerHTML = '<p class="muted">' + esc(t('status.loading')) + '</p>'; }
    if (!dlg.open) { dlg.showModal(); }
    api('list', params).then(function (d) {
      if (req !== listReq) { return; } // a newer request is on its way
      body.classList.remove('is-loading');
      var rows = d.rows || [];
      // A bar of the vessel chart: a square per vessel for its distance band, and the totals per band.
      var bands = d.bands ? bandDefs(d.limits) : null;
      var band = d.band != null ? d.band : null;
      var sub = timed ? t('list.subtitle_bar', { n: num(rows.length) }) : t('list.subtitle', { n: num(rows.length), p: periodLabel() });
      if (bands && band !== null) { sub += ' · ' + bands[band].label; }
      var head = '<div class="vd-head"><div><h2 id="ld-title">' + esc(title) + '</h2>' +
        '<p class="muted small">' + esc(sub) + '</p></div>' +
        '<button type="button" class="icon-btn ld-close" aria-label="' + esc(t('vessel.close')) + '">✕</button></div>';
      var legend = '';
      if (bands) {
        // Each band is a filter: click to show only that band, click again to show them all.
        legend = '<div class="ld-tools"><ul class="band-legend" aria-label="' + esc(t('list.bands')) + '">' + bands.map(function (b, k) {
          if (!(k === 0 || d.bands[k] > 0)) { return ''; }
          var on = band === k;
          return '<li><button type="button" class="band-filter' + (on ? ' on' : '') + (band !== null && !on ? ' off' : '') + '" data-band="' + k + '" aria-pressed="' + on + '"' +
            ' title="' + esc(on ? t('list.band_all') : t('list.band_only')) + '">' + bandSquare(k, b.label) + '<span>' + esc(b.label) + '</span> <strong>' + esc(num(d.bands[k])) + '</strong></button></li>';
        }).join('') + '</ul>' +
          '<div class="seg small" role="group" aria-label="' + esc(t('list.sort')) + '">' +
          '<button type="button" data-sort="default" class="' + (d.sort !== 'dist' ? 'on' : '') + '">' + esc(t(kind === 'hour' ? 'list.sort_name' : 'list.sort_msgs')) + '</button>' +
          '<button type="button" data-sort="dist" class="' + (d.sort === 'dist' ? 'on' : '') + '">' + esc(t('list.sort_dist')) + '</button></div></div>';
      }
      var table = rows.length ? '<table class="table"><tbody>' + rows.map(function (v) {
        var right = kind === 'route' ? t('top.passages_n', { n: num(v.passages) })
          : (v.msgs != null ? t('counts.msgs_n', { n: num(v.msgs) }) : fmtDateTime.format(new Date(v.last_seen * 1000)));
        var sq = bands ? bandSquare(v.band, bands[v.band] ? bands[v.band].label : '') : '';
        // Distance rounded down here, so that 19.96 NM reads 19.9 next to its "< 20 NM" square.
        return '<tr><td>' + sq + '<span class="flag" title="' + esc(v.country || '') + '">' + flag(v.country) + '</span>' + vlink(v) +
          '<span class="type">' + esc(typeLabel(v.shiptype, v.vclass)) + (v.length_m ? ' · ' + num(v.length_m) + NB + 'm' : '') +
          (bands && v.dist != null ? ' · ' + nm(Math.floor(v.dist * 10) / 10) : '') + '</span></td>' +
          '<td class="r">' + esc(right) + '</td></tr>';
      }).join('') + '</tbody></table>' : '<p class="empty">' + esc(t('top.empty')) + '</p>';
      body.innerHTML = head + legend + table + (d.truncated ? '<p class="muted small">' + esc(t('list.truncated')) + '</p>' : '');
      body.querySelector('.ld-close').addEventListener('click', function () { dlg.close(); });
      if (bands) {
        body.querySelector('.ld-tools').addEventListener('click', function (e) {
          var b = e.target.closest('button');
          if (!b) { return; }
          var next = Object.assign({}, params);
          if (b.hasAttribute('data-sort')) {
            if (b.getAttribute('data-sort') === 'dist') { next.sort = 'dist'; } else { delete next.sort; }
          } else {
            var k = Number(b.getAttribute('data-band'));
            if (band === k) { delete next.band; } else { next.band = k; }
          }
          showList(next, title, true);
        });
      }
    }).catch(function () {
      if (req !== listReq) { return; }
      body.classList.remove('is-loading');
      body.innerHTML = '<p>' + esc(t('error.load')) + '</p><button type="button" class="btn secondary ld-close">' + esc(t('vessel.close')) + '</button>';
      body.querySelector('.ld-close').addEventListener('click', function () { dlg.close(); });
    });
  }
  $('list-dialog').addEventListener('click', function (e) {
    if (e.target === this) { this.close(); }
  });
  $('vessel-dialog').addEventListener('click', function (e) {
    if (e.target === this) { this.close(); } // click on backdrop
  });

  // ---------- Search ----------
  var searchTimer = null;
  $('search').addEventListener('input', function () {
    var q = this.value.trim();
    clearTimeout(searchTimer);
    var ul = $('search-results');
    if (q.length < 2) { ul.hidden = true; return; }
    searchTimer = setTimeout(function () {
      api('search', { s: q }).then(latest('search', function (rows) {
        ul.innerHTML = rows.length ? rows.map(function (v) {
          return '<li><button type="button" class="vlink-search" data-mmsi="' + esc(v.mmsi) + '"><span>' + flag(v.country) + ' ' +
            esc(vname(v)) + '</span><span class="muted small">' + esc(v.mmsi) + '</span></button></li>';
        }).join('') : '<li class="empty">' + esc(t('search.none')) + '</li>';
        ul.hidden = false;
      })).catch(function () { ul.hidden = true; });
    }, 250);
  });
  $('search-results').addEventListener('click', function (e) {
    var b = e.target.closest('.vlink-search');
    if (b) { this.hidden = true; openVessel(b.getAttribute('data-mmsi')); }
  });
  document.addEventListener('click', function (e) {
    if (!e.target.closest('.search')) { $('search-results').hidden = true; }
  });

  // ---------- Controls ----------
  function segment(id, attr, onChange) {
    var root = $(id);
    root.addEventListener('click', function (e) {
      var b = e.target.closest('button');
      if (!b) { return; }
      Array.prototype.forEach.call(root.querySelectorAll('button'), function (x) { x.classList.toggle('on', x === b); });
      onChange(b.getAttribute(attr));
    });
  }
  function markOn(id, attr, value) {
    Array.prototype.forEach.call($(id).querySelectorAll('button'), function (x) { x.classList.toggle('on', x.getAttribute(attr) === value); });
  }
  markOn('range', 'data-range', state.range);
  markOn('top-by', 'data-by', state.topBy);
  segment('range', 'data-range', function (v) { state.range = v; state.topPage = 0; state.regPage = 0; saveView(); loadCounts(); loadPeriodWidgets(); });
  segment('top-by', 'data-by', function (v) { state.topBy = v; state.topPage = 0; saveView(); loadTop(); });

  $('theme-toggle').addEventListener('click', function () {
    var root = document.documentElement;
    var dark = root.getAttribute('data-theme') === 'dark' ||
      (!root.getAttribute('data-theme') && window.matchMedia('(prefers-color-scheme: dark)').matches);
    var next = dark ? 'light' : 'dark';
    root.setAttribute('data-theme', next);
    try { localStorage.setItem('aisseastats-theme', next); } catch (e) { /* ignore */ }
    rerender();
  });
  window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', rerender);

  // ---------- Records (1.2.0) ----------
  var REC_ICONS = { furthest: '📡', largest: '📏', fastest: '💨', rarest_flag: '🏳️', busiest_day: '📈', longest_stay: '⏳', first: '🥇' };
  function loadRecords() {
    api('records').then(renderRecords).catch(fail('records'));
  }
  function renderRecords(d) {
    var ul = $('records');
    var dayFmt = function (day) { return fmtDate.format(new Date(day + 'T12:00:00Z')); };
    var items = Object.keys(REC_ICONS).map(function (k) {
      var r = d[k];
      if (!r) { return ''; }
      var value, who = '', when = '';
      switch (k) {
        case 'furthest':
          value = nmKm(r.dist);
          when = r.ts ? fmtDateTime.format(new Date(r.ts * 1000)) : dayFmt(r.day);
          break;
        case 'largest':
          value = num(r.length_m) + NB + 'm' + (r.beam_m ? ' × ' + num(r.beam_m) + NB + 'm' : '');
          when = r.ts ? t('rec.last_seen', { d: fmtDate.format(new Date(r.ts * 1000)) }) : '';
          break;
        case 'fastest':
          value = nf1.format(r.speed) + NB + 'kn';
          when = r.ts ? fmtDateTime.format(new Date(r.ts * 1000)) : ''; // unknown for speeds recorded before 1.2.2
          break;
        case 'rarest_flag':
          value = flag(r.country) + ' ' + countryName(r.country) + ' (' + t('rec.vessels', { n: num(r.n) }) + ')';
          break;
        case 'busiest_day':
          value = t('rec.vessels', { n: num(r.n) });
          when = dayFmt(r.day);
          break;
        case 'longest_stay': value = duration(r.secs); when = fmtDate.format(new Date(r.ts * 1000)); break;
        case 'first': value = ''; when = fmtDateTime.format(new Date(r.ts * 1000)); break;
      }
      if (r.mmsi) { who = (k === 'rarest_flag' ? esc(t('rec.latest')) + ' ' : (r.country ? flag(r.country) + ' ' : '')) + vlink(r); }
      if (k === 'busiest_day') {
        who = '<button type="button" class="rec-link" data-list="day" data-value="' + esc(r.day) + '" data-title="' + esc(dayFmt(r.day)) + '">' +
          esc(t('rec.see_vessels')) + '</button>';
      }
      return '<li><span class="rec-icon" aria-hidden="true">' + REC_ICONS[k] + '</span><div class="rec-body">' +
        '<div class="rec-label">' + esc(t('rec.' + k)) + '</div>' +
        '<div class="rec-value">' + (value ? '<strong>' + esc(value) + '</strong>' : '') + (who ? (value ? ' · ' : '') + '<span class="rec-who">' + who + '</span>' : '') + '</div>' +
        (when ? '<div class="rec-when muted small">' + esc(when) + '</div>' : '') + '</div></li>';
    }).join('');
    ul.innerHTML = items || '<li class="muted">' + esc(t('rec.none')) + '</li>';
    $('records-since').textContent = d.since ? t('rec.since', { d: fmtDate.format(new Date(d.since * 1000)) }) : '';
  }
  function duration(s) {
    s = Number(s) || 0;
    if (s < 3600) { return t('time.minutes', { n: Math.max(1, Math.round(s / 60)) }); }
    if (s < 172800) { return Math.floor(s / 3600) + NB + 'h' + NB + String(Math.floor(s % 3600 / 60)).padStart(2, '0'); }
    return t('time.days', { n: nf1.format(s / 86400) });
  }

  // ---------- Signal and distance (1.2.0) ----------
  var DIRS = ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'];
  function loadSignal() {
    api('signal', { days: range().days }).then(latest('signal', function (d) { last.signal = d; renderSignal(d); })).catch(fail('signal'));
  }
  function renderSignal(d) {
    if (state.charts.signal) { state.charts.signal.destroy(); delete state.charts.signal; }
    var note = $('signal-note');
    if (!d.bins.length) {
      note.textContent = t('sig.none');
      $('chart-signal').parentNode.hidden = true; // no empty chart area
      return;
    }
    $('chart-signal').parentNode.hidden = false;
    var sec = $('signal-sector').value;
    var sets = [{
      label: t('sig.all_dirs'), data: d.bins.map(function (b) { return { x: b.d, y: b.avg, n: b.n, beyond: !!b.beyond }; }),
      borderColor: css('--series-1'), backgroundColor: css('--series-1'), borderWidth: 2.5, pointRadius: 0, pointHitRadius: 8, tension: 0.25
    }];
    if (sec !== '') {
      sets.push({
        label: t('dir.' + DIRS[sec]), data: (d.sectors[sec] || []).map(function (b) { return { x: b.d, y: b.avg, n: b.n, beyond: !!b.beyond }; }),
        borderColor: css('--series-2'), backgroundColor: css('--series-2'), borderWidth: 2, pointRadius: 2, pointHitRadius: 8, tension: 0.25
      });
    }
    var maxD = d.bins[d.bins.length - 1].d;
    state.charts.signal = new Chart($('chart-signal'), {
      type: 'line',
      data: { datasets: sets },
      options: {
        responsive: true, maintainAspectRatio: false, parsing: true,
        interaction: { mode: 'nearest', axis: 'x', intersect: false },
        scales: {
          x: { type: 'linear', min: 0, suggestedMax: maxD + 1, title: { display: true, text: t('sig.x') }, grid: { display: false } },
          y: { title: { display: true, text: t('sig.y') } }
        },
        plugins: {
          legend: { display: sec !== '', labels: { boxWidth: 12, boxHeight: 2 } },
          tooltip: {
            callbacks: {
              title: function (items) {
                var x = items[0].raw.x;
                return items[0].raw.beyond ? '≥' + NB + nf.format(x - 1) + NB + 'NM' : nf.format(x - 1) + '–' + nf.format(x + 1) + NB + 'NM';
              },
              label: function (c) { return c.dataset.label + ' : ' + nf1.format(c.raw.y) + NB + 'dB (' + t('sig.msgs', { n: num(c.raw.n) }) + ')'; }
            }
          }
        }
      }
    });
    var total = d.bins.reduce(function (a, b) { return a + b.n; }, 0);
    var lastBin = d.bins[d.bins.length - 1];
    note.textContent = t(lastBin.beyond ? 'sig.note_beyond' : 'sig.note', { n: num(total), d: nm(lastBin.beyond ? maxD - 1 : maxD + 1) });
  }

  // ---------- Constellation (1.2.0): destinations (A) and ports network (B) ----------
  var TYPE_COLORS = {
    cargo: '#3a9a4a', tanker: '#c8463a', passenger: '#22a3dd', hsc: '#d9a11e', fishing: '#c27a3c', tug: '#3fa7a3',
    sailing: '#8a63c9', pleasure: '#d660a8', military: '#5b6b3a', pilot: '#e08a1e', authority: '#1f3f8f', service: '#7d8a96',
    unknown: '#9a998f', other: '#9a998f', sar_aircraft: '#e04f4f', emergency: '#e04f4f'
  };
  var DEST_COLOR = '#5b63c9';
  var constState = { mode: 'dest', top: 20, req: 0, data: null };
  function loadConstellation() {
    var req = ++constState.req;
    api('constellation', { mode: constState.mode, top: constState.top, days: range().days }).then(latest('constellation', function (d) {
      if (req !== constState.req) { return; }
      constState.data = d;
      renderConstellation(d);
    })).catch(fail('constellation'));
  }
  function svgEl(name, attrs) {
    var e = document.createElementNS('http://www.w3.org/2000/svg', name);
    Object.keys(attrs || {}).forEach(function (k) { e.setAttribute(k, attrs[k]); });
    return e;
  }
  function shade(hex, f) {
    // f > 0 lightens towards white, f < 0 darkens towards black.
    var n = parseInt(hex.slice(1), 16), c = [n >> 16, (n >> 8) & 255, n & 255];
    return '#' + c.map(function (v) {
      v = f > 0 ? v + (255 - v) * f : v * (1 + f);
      return ('0' + Math.round(v).toString(16)).slice(-2);
    }).join('');
  }
  // Small force layout: springs on links, repulsion and no overlap between bubbles, optional pull to a target
  // place (ring of destinations) or to the centre. Deterministic, computed at once (no animation).
  function layout(nodes, links, W, H, pad, charge, gravity) {
    var i, j, it;
    for (it = 0; it < 320; it++) {
      var alpha = 1 - it / 320;
      links.forEach(function (l) {
        var a = l.a, b = l.b, dx = b.x - a.x, dy = b.y - a.y, d = Math.sqrt(dx * dx + dy * dy) || 1;
        var k = (d - l.len) / d * 0.08 * alpha;
        if (!a.fixed) { a.x += dx * k; a.y += dy * k; }
        if (!b.fixed) { b.x -= dx * k; b.y -= dy * k; }
      });
      for (i = 0; i < nodes.length; i++) {
        for (j = i + 1; j < nodes.length; j++) {
          var p = nodes[i], q = nodes[j], ex = q.x - p.x, ey = q.y - p.y, dd = Math.sqrt(ex * ex + ey * ey) || 0.01;
          var min = p.r + q.r + pad + (p.label || q.label ? 6 : 0);
          var push = dd < min ? (min - dd) / dd * 0.5 : (p.repel && q.repel ? charge * alpha / (dd * dd * dd) : 0);
          if (!push) { continue; }
          var px = ex * push, py = ey * push;
          if (p.fixed) { q.x += px * 2; q.y += py * 2; } else if (q.fixed) { p.x -= px * 2; p.y -= py * 2; } else { p.x -= px; p.y -= py; q.x += px; q.y += py; }
        }
      }
      nodes.forEach(function (n) {
        if (n.fixed) { return; }
        var tx = n.tx != null ? n.tx : W / 2, ty = n.ty != null ? n.ty : H / 2, g = n.tx != null ? 0.06 : gravity;
        n.x += (tx - n.x) * g;
        n.y += (ty - n.y) * g;
        n.x = Math.max(n.r + 4, Math.min(W - n.r - 4, n.x));
        n.y = Math.max(n.r + 4, Math.min(H - n.r - 4, n.y));
      });
    }
  }
  function renderConstellation(d) {
    var box = $('constellation');
    var W = Math.max(300, box.clientWidth || 600);
    var H = Math.round(Math.max(360, Math.min(620, W * (W < 600 ? 1.05 : 0.62))));
    var small = W < 600;
    var ports = d.mode === 'ports';
    var nodes = d.nodes || [];
    var hint = $('const-hint'), note = $('const-note'), legend = $('const-legend'), list = $('const-list');
    hint.textContent = t(ports ? 'const.hint_ports' : 'const.hint_dest');
    box.innerHTML = '';
    list.innerHTML = '';
    legend.innerHTML = '';
    if (!nodes.length) {
      box.classList.add('empty');
      box.innerHTML = '<p class="muted">' + esc(t(ports ? 'const.none_ports' : 'const.none_dest')) + '</p>';
      note.textContent = '';
      return;
    }
    box.classList.remove('empty');
    var svg = svgEl('svg', { viewBox: '0 0 ' + W + ' ' + H, width: W, height: H, class: 'const-svg' });
    var defs = svgEl('defs');
    svg.appendChild(defs);
    var grads = {};
    function glossy(color) {
      if (grads[color]) { return grads[color]; }
      var id = 'cg' + Object.keys(grads).length;
      var g = svgEl('radialGradient', { id: id, cx: '50%', cy: '50%', r: '60%', fx: '32%', fy: '28%' });
      [[0, shade(color, 0.65)], [0.5, color], [1, shade(color, -0.35)]].forEach(function (s) {
        g.appendChild(svgEl('stop', { offset: s[0], 'stop-color': s[1] }));
      });
      defs.appendChild(g);
      grads[color] = 'url(#' + id + ')';
      return grads[color];
    }
    var shadow = svgEl('filter', { id: 'cshadow', x: '-50%', y: '-50%', width: '200%', height: '200%' });
    shadow.appendChild(svgEl('feDropShadow', { dx: 0, dy: 2, stdDeviation: 2.5, 'flood-color': '#000', 'flood-opacity': 0.28 }));
    defs.appendChild(shadow);
    var arrow = svgEl('marker', { id: 'carrow', viewBox: '0 0 10 10', refX: 9, refY: 5, markerWidth: 9, markerHeight: 9, orient: 'auto-start-reverse', markerUnits: 'userSpaceOnUse' });
    arrow.appendChild(svgEl('path', { d: 'M0,1 L10,5 L0,9 z', fill: css('--text-3') }));
    defs.appendChild(arrow);

    var max = nodes.reduce(function (m, n) { return Math.max(m, n.n); }, 1);
    var rMax = small ? 20 : 30, rMin = small ? 6 : 8;
    var accent = css('--accent');
    var simNodes = [], simLinks = [], byKey = {};
    var cx = W / 2, cy = H / 2;
    var total = 0;
    nodes.forEach(function (n) { total += n.n; });
    if (!ports) {
      var station = { key: '_station', x: cx, y: cy, r: small ? 18 : 24, fixed: true, color: accent, label: cfg.station.name || 'AIS' };
      simNodes.push(station);
      var ring = Math.min(W, H) * (small ? 0.3 : 0.32);
      // Wide screens: an ellipse uses the width of the card.
      var sx = small ? 1 : Math.min(1.6, Math.max(1, W / H * 0.85));
      nodes.forEach(function (n, i) {
        var ang = -Math.PI / 2 + i * 2 * Math.PI / nodes.length;
        var r = rMin + (rMax - rMin) * Math.sqrt(n.n / max);
        var dn = { key: n.key, d: n, x: cx + Math.cos(ang) * ring * sx, y: cy + Math.sin(ang) * ring, tx: cx + Math.cos(ang) * ring * sx,
          ty: cy + Math.sin(ang) * ring, r: r, color: DEST_COLOR, label: n.label, repel: true };
        simNodes.push(dn);
        simLinks.push({ a: station, b: dn, len: ring * (1 + (sx - 1) * Math.abs(Math.cos(ang))), n: n.n });
        var types = n.types.slice(0, nodes.length > 10 || small ? 3 : 5);
        var tmax = n.types[0] ? n.types[0].n : 1;
        types.forEach(function (ty, k) {
          var spread = (k - (types.length - 1) / 2) * (small ? 0.22 : 0.18);
          var dist = ring + r + (small ? 22 : 34);
          var tn = { key: n.key + '|' + ty.cat, d: ty, parent: n, x: cx + Math.cos(ang + spread) * dist * sx, y: cy + Math.sin(ang + spread) * dist,
            tx: cx + Math.cos(ang + spread) * (dist + (sx - 1) * ring) , ty: cy + Math.sin(ang + spread) * dist, r: (small ? 3 : 4) + (small ? 6 : 9) * Math.sqrt(ty.n / tmax),
            color: TYPE_COLORS[ty.cat] || TYPE_COLORS.other };
          simNodes.push(tn);
          simLinks.push({ a: dn, b: tn, len: r + tn.r + (small ? 10 : 16), n: ty.n, type: true });
        });
      });
    } else {
      var ringP = Math.min(W, H) * 0.36;
      nodes.forEach(function (n, i) {
        var ang = -Math.PI / 2 + i * 2 * Math.PI / nodes.length;
        var pn = { key: n.key, d: n, x: cx + Math.cos(ang) * ringP * (i % 2 ? 0.7 : 1), y: cy + Math.sin(ang) * ringP * (i % 2 ? 0.7 : 1),
          r: rMin + (rMax - rMin) * Math.sqrt(n.n / max), color: DEST_COLOR, label: n.label, repel: true };
        byKey[n.key] = pn;
        simNodes.push(pn);
      });
      (d.links || []).forEach(function (l) {
        if (byKey[l.from] && byKey[l.to]) { simLinks.push({ a: byKey[l.from], b: byKey[l.to], len: small ? 90 : 150, n: l.n, dir: true }); }
      });
    }
    layout(simNodes, simLinks, W, H, small ? 3 : 6, ports ? (small ? 4000 : 12000) : 900, ports ? 0.005 : 0.012);

    // Links first, under the bubbles.
    var lmax = simLinks.reduce(function (m, l) { return Math.max(m, l.n); }, 1);
    var gl = svgEl('g', { class: 'const-links' });
    simLinks.forEach(function (l) {
      var a = l.a, b = l.b, w = (l.type ? 0.8 : 1.2) + (l.type ? 3 : 6) * l.n / lmax;
      var el;
      if (l.dir) {
        // Curved, so that A→B and B→A stay apart; the arrow stops at the bubble's edge.
        var dx = b.x - a.x, dy = b.y - a.y, len = Math.sqrt(dx * dx + dy * dy) || 1;
        var mx = (a.x + b.x) / 2 - dy / len * len * 0.15, my = (a.y + b.y) / 2 + dx / len * len * 0.15;
        var ex = b.x - mx, ey = b.y - my, el2 = Math.sqrt(ex * ex + ey * ey) || 1;
        var tx = b.x - ex / el2 * (b.r + 2), ty = b.y - ey / el2 * (b.r + 2);
        el = svgEl('path', { d: 'M' + a.x.toFixed(1) + ',' + a.y.toFixed(1) + ' Q' + mx.toFixed(1) + ',' + my.toFixed(1) + ' ' + tx.toFixed(1) + ',' + ty.toFixed(1),
          fill: 'none', stroke: css('--text-3'), 'stroke-width': w.toFixed(1), 'stroke-opacity': 0.55, 'marker-end': 'url(#carrow)', class: 'const-link',
          'data-list': 'link', 'data-from': a.key, 'data-to': b.key, 'data-title': a.d.label + ' → ' + b.d.label, tabindex: 0, role: 'button',
          'aria-label': t('const.link_aria', { a: a.d.label, b: b.d.label, n: num(l.n) }) });
        var tt = svgEl('title');
        tt.textContent = t('const.link_aria', { a: a.d.label, b: b.d.label, n: num(l.n) });
        el.appendChild(tt);
        // Wider invisible stroke: easier to hover and tap.
        var hit = svgEl('path', { d: el.getAttribute('d'), fill: 'none', stroke: 'transparent', 'stroke-width': 12 });
        var g2 = svgEl('g', { class: 'const-linkhit' });
        g2.appendChild(hit);
        g2.appendChild(el);
        gl.appendChild(g2);
        return;
      }
      el = svgEl('line', { x1: a.x.toFixed(1), y1: a.y.toFixed(1), x2: b.x.toFixed(1), y2: b.y.toFixed(1),
        stroke: l.type ? b.color : css('--text-3'), 'stroke-width': w.toFixed(1), 'stroke-opacity': l.type ? 0.6 : 0.35 });
      gl.appendChild(el);
    });
    svg.appendChild(gl);

    var gn = svgEl('g', { class: 'const-nodes' });
    simNodes.forEach(function (n) {
      var g = svgEl('g', { class: 'const-node' + (n.key === '_station' ? ' station' : '') });
      var title = '';
      if (n.key === '_station') {
        title = n.label;
      } else if (n.parent) {
        title = n.parent.label + ' · ' + t('type.' + n.d.cat) + ' : ' + t('rec.vessels', { n: num(n.d.n) });
        g.setAttribute('data-list', 'dest');
        g.setAttribute('data-value', n.parent.key);
        g.setAttribute('data-type', n.d.cat);
        g.setAttribute('data-title', n.parent.label + ' · ' + t('type.' + n.d.cat));
      } else {
        title = n.d.label + ' : ' + t('rec.vessels', { n: num(n.d.n) }) + (total ? ' (' + Math.round(n.d.n * 100 / total) + NB + '%)' : '') +
          (n.d.written && n.d.written.length ? ' · ' + t('const.written', { w: n.d.written.join(', ') }) : '');
        // 1.2.2: a port of the network lists the vessels of its destination history, as many as the node counts.
        g.setAttribute('data-list', ports ? 'port' : 'dest');
        g.setAttribute('data-value', n.d.key);
        g.setAttribute('data-title', n.d.label);
      }
      if (g.hasAttribute('data-list')) {
        g.setAttribute('tabindex', '0');
        g.setAttribute('role', 'button');
        g.setAttribute('aria-label', title);
      }
      var tt = svgEl('title');
      tt.textContent = title;
      g.appendChild(tt);
      g.appendChild(svgEl('circle', { cx: n.x.toFixed(1), cy: n.y.toFixed(1), r: n.r.toFixed(1), fill: glossy(n.color), filter: 'url(#cshadow)' }));
      // Specular highlight: the "relief" of the bubble.
      if (n.r >= 6) {
        g.appendChild(svgEl('ellipse', { cx: (n.x - n.r * 0.3).toFixed(1), cy: (n.y - n.r * 0.38).toFixed(1), rx: (n.r * 0.42).toFixed(1),
          ry: (n.r * 0.24).toFixed(1), fill: '#fff', 'fill-opacity': 0.35, transform: 'rotate(-25 ' + (n.x - n.r * 0.3).toFixed(1) + ' ' + (n.y - n.r * 0.38).toFixed(1) + ')' }));
      }
      if (n.label) {
        // Label outside the bubble, on the side away from the centre.
        var right = n.key === '_station' ? null : n.x >= cx;
        var txt = svgEl('text', {
          x: (right === null ? n.x : n.x + (right ? 1 : -1) * (n.r + 4)).toFixed(1),
          y: (right === null ? n.y + n.r + 14 : n.y + 4).toFixed(1),
          'text-anchor': right === null ? 'middle' : (right ? 'start' : 'end'), class: 'const-label' + (right === null ? ' station' : '')
        });
        // Fit the label in the drawing (about 6.7 px per character at 12 px): long names near the edges of a phone
        // screen were cut off.
        var lx = Number(txt.getAttribute('x'));
        var room = right === null ? W : (right ? W - lx : lx) - 4;
        var maxCh = Math.max(4, Math.min(small ? 14 : 18, Math.floor(room / 6.7)));
        txt.textContent = n.label.length > maxCh ? n.label.slice(0, maxCh - 1) + '…' : n.label;
        txt.setAttribute('data-full', n.label);
        g.appendChild(txt);
      }
      gn.appendChild(g);
    });
    svg.appendChild(gn);
    // Labels above every bubble (with their halo), so a small type bubble never hides a name.
    var glab = svgEl('g', { class: 'const-labels', 'aria-hidden': 'true' });
    Array.prototype.forEach.call(gn.querySelectorAll('text.const-label'), function (el) { glab.appendChild(el); });
    svg.appendChild(glab);
    box.appendChild(svg);
    // Second pass with the real text widths: shorten any label still running past the edge of the drawing.
    Array.prototype.forEach.call(svg.querySelectorAll('text.const-label'), function (el) {
      var full = el.textContent, len = full.length;
      var fits = function () {
        var bb = el.getBBox();
        return bb.x >= 0 && bb.x + bb.width <= W;
      };
      while (len > 3 && !fits()) {
        len--;
        el.textContent = full.slice(0, len).replace(/[…\s]+$/, '') + '…';
      }
      el.setAttribute('data-short', el.textContent);
    });
    constZoom(box, svg, W, H);

    // Legend of the vessel types shown, and the accessible list.
    if (!ports) {
      var seen = {};
      simNodes.forEach(function (n) { if (n.parent) { seen[n.d.cat] = 1; } });
      legend.innerHTML = Object.keys(seen).map(function (c) {
        return '<li><svg width="12" height="12" aria-hidden="true"><circle cx="6" cy="6" r="5.5" fill="' + (TYPE_COLORS[c] || TYPE_COLORS.other) + '"/></svg>' + esc(t('type.' + c)) + '</li>';
      }).join('');
      list.innerHTML = nodes.map(function (n) {
        return '<li class="clickable" tabindex="0" role="button" data-list="dest" data-value="' + esc(n.key) + '" data-title="' + esc(n.label) + '">' +
          '<span class="route-name">' + esc(n.label) + (n.written && n.written.length ? ' <span class="muted small">(' + esc(n.written.join(', ')) + ')</span>' : '') + '</span><span class="val">' + esc(t('rec.vessels', { n: num(n.n) })) + ' · ' +
          esc(n.types.slice(0, 4).map(function (ty) { return t('type.' + ty.cat) + ' ' + num(ty.n); }).join(', ')) + '</span></li>';
      }).join('');
      var parts = [t('const.note_dest', { n: num(total) })];
      if (d.others) { parts.push(t('const.others', { n: num(d.others) })); }
      if (d.unknown) { parts.push(t('const.unknown', { n: num(d.unknown) })); }
      note.textContent = parts.join(' · ');
    } else {
      list.innerHTML = (d.links || []).map(function (l) {
        var a = byKey[l.from], b = byKey[l.to];
        if (!a || !b) { return ''; }
        return '<li class="clickable" tabindex="0" role="button" data-list="link" data-from="' + esc(l.from) + '" data-to="' + esc(l.to) + '" data-title="' + esc(a.d.label + ' → ' + b.d.label) + '">' +
          '<span class="route-name">' + esc(a.d.label) + '<span class="arrow">→</span>' + esc(b.d.label) + '</span><span class="val">' + esc(t('rec.vessels', { n: num(l.n) })) + '</span></li>';
      }).join('');
      note.textContent = d.since ? t('const.since', { d: fmtDate.format(new Date(d.since * 1000)) }) + (d.others ? ' · ' + t('const.others', { n: num(d.others) }) : '') : '';
    }
  }
  function constSeg(id, attr, apply) {
    $(id).addEventListener('click', function (e) {
      var b = e.target.closest('button');
      if (!b) { return; }
      Array.prototype.forEach.call(this.querySelectorAll('button'), function (x) {
        x.classList.toggle('on', x === b);
        x.setAttribute('aria-pressed', String(x === b));
      });
      apply(b.getAttribute(attr));
      loadConstellation();
    });
  }
  constSeg('const-mode', 'data-mode', function (v) { constState.mode = v === 'ports' ? 'ports' : 'dest'; });
  constSeg('const-top', 'data-top', function (v) { constState.top = Number(v) || 20; });
  $('signal-sector').addEventListener('change', function () { if (last.signal) { renderSignal(last.signal); } });
  // Zoom (1.2.0, tester's request): buttons, double click / double tap, Ctrl + wheel or trackpad pinch, two-finger pinch
  // on a phone; drag to move once zoomed. The page still scrolls normally over the drawing when it is not zoomed.
  function constZoom(box, svg, W, H) {
    var v = { k: 1, x: 0, y: 0 }, MAXK = 6;
    var labels = svg.querySelectorAll('text.const-label');
    var bar = document.createElement('div');
    bar.className = 'const-zoom';
    bar.innerHTML = '<button type="button" data-z="in" aria-label="' + esc(t('const.zoom_in')) + '" title="' + esc(t('const.zoom_in')) + '">+</button>' +
      '<button type="button" data-z="out" aria-label="' + esc(t('const.zoom_out')) + '" title="' + esc(t('const.zoom_out')) + '">−</button>' +
      '<button type="button" data-z="reset" aria-label="' + esc(t('const.zoom_reset')) + '" title="' + esc(t('const.zoom_reset')) + '">⟲</button>';
    box.appendChild(bar);
    function apply() {
      v.k = Math.min(MAXK, Math.max(1, v.k));
      var w = W / v.k, h = H / v.k;
      v.x = Math.min(W - w, Math.max(0, v.x));
      v.y = Math.min(H - h, Math.max(0, v.y));
      svg.setAttribute('viewBox', v.x.toFixed(1) + ' ' + v.y.toFixed(1) + ' ' + w.toFixed(1) + ' ' + h.toFixed(1));
      var zoomed = v.k > 1.01;
      svg.classList.toggle('zoomed', zoomed);
      // Zoomed in, names are shown in full: there is room, and one can move to read them.
      // Names keep the same size on screen at every zoom (CSSOM styles, allowed by the page's CSP).
      Array.prototype.forEach.call(labels, function (l) {
        l.textContent = (zoomed ? l.getAttribute('data-full') : l.getAttribute('data-short')) || l.textContent;
        l.style.fontSize = zoomed ? (12 / v.k).toFixed(2) + 'px' : '';
        l.style.strokeWidth = zoomed ? (3 / v.k).toFixed(2) + 'px' : '';
      });
      bar.querySelector('[data-z="out"]').disabled = !zoomed;
      bar.querySelector('[data-z="reset"]').disabled = !zoomed;
      bar.querySelector('[data-z="in"]').disabled = v.k >= MAXK - 0.01;
    }
    function toUser(cx, cy) {
      var r = svg.getBoundingClientRect();
      return { x: v.x + (cx - r.left) / r.width * (W / v.k), y: v.y + (cy - r.top) / r.height * (H / v.k) };
    }
    function zoomAt(f, p) {
      var nk = Math.min(MAXK, Math.max(1, v.k * f));
      v.x = p.x - (p.x - v.x) * v.k / nk;
      v.y = p.y - (p.y - v.y) * v.k / nk;
      v.k = nk;
      apply();
    }
    bar.addEventListener('click', function (e) {
      var b = e.target.closest('button');
      if (!b) { return; }
      var c = { x: v.x + W / v.k / 2, y: v.y + H / v.k / 2 };
      var z = b.getAttribute('data-z');
      if (z === 'in') { zoomAt(1.6, c); } else if (z === 'out') { zoomAt(1 / 1.6, c); } else { v = { k: 1, x: 0, y: 0 }; apply(); }
    });
    svg.addEventListener('wheel', function (e) {
      if (!e.ctrlKey && !e.metaKey) { return; } // a plain wheel scrolls the page
      e.preventDefault();
      zoomAt(Math.exp(-e.deltaY * 0.01), toUser(e.clientX, e.clientY));
    }, { passive: false });
    svg.addEventListener('dblclick', function (e) {
      if (e.target.closest('[data-list]')) { return; }
      e.preventDefault();
      zoomAt(e.shiftKey ? 1 / 2 : 2, toUser(e.clientX, e.clientY));
    });
    var ptrs = {}, start = null, moved = false;
    svg.addEventListener('pointerdown', function (e) {
      ptrs[e.pointerId] = { x: e.clientX, y: e.clientY };
      var ids = Object.keys(ptrs);
      moved = false;
      if (ids.length === 2) {
        var a = ptrs[ids[0]], b = ptrs[ids[1]];
        start = { d: Math.hypot(a.x - b.x, a.y - b.y) || 1, k: v.k };
      } else {
        start = { x: e.clientX, y: e.clientY, vx: v.x, vy: v.y };
      }
    });
    svg.addEventListener('pointermove', function (e) {
      if (!ptrs[e.pointerId] || !start) { return; }
      ptrs[e.pointerId] = { x: e.clientX, y: e.clientY };
      var ids = Object.keys(ptrs), r = svg.getBoundingClientRect();
      if (ids.length === 2 && start.d) {
        var a = ptrs[ids[0]], b = ptrs[ids[1]];
        zoomAt((Math.hypot(a.x - b.x, a.y - b.y) || 1) / start.d * start.k / v.k, toUser((a.x + b.x) / 2, (a.y + b.y) / 2));
        moved = true;
      } else if (ids.length === 1 && v.k > 1.01 && start.vx != null) {
        var dx = e.clientX - start.x, dy = e.clientY - start.y;
        if (Math.abs(dx) + Math.abs(dy) > 4) { moved = true; }
        v.x = start.vx - dx / r.width * (W / v.k);
        v.y = start.vy - dy / r.height * (H / v.k);
        apply();
      }
    });
    function up(e) {
      delete ptrs[e.pointerId];
      start = null; // after a pinch, the finger left does not pan from a stale point
    }
    svg.addEventListener('pointerup', up);
    svg.addEventListener('pointercancel', up);
    svg.addEventListener('pointerleave', up);
    // A drag or a pinch is not a click on the bubble under the finger.
    svg.addEventListener('click', function (e) {
      if (moved) { e.stopPropagation(); e.preventDefault(); moved = false; }
    }, true);
    apply();
  }
  // Redraw on a change of width only: on a phone, the address bar showing or hiding changes the height and must
  // not reset the zoom.
  var constW = 0, constLastW = 0;
  window.addEventListener('resize', function () {
    clearTimeout(constW);
    constW = setTimeout(function () {
      var w = $('constellation').clientWidth;
      if (constState.data && w !== constLastW) { constLastW = w; renderConstellation(constState.data); }
    }, 200);
  });

  // ---------- Loading ----------
  var last = {};
  function fail(id) { return function (err) { console.error(id, err); }; }
  function loadSummary() { return api('summary').then(function (d) { last.summary = d; renderSummary(d); }).catch(fail('summary')); }
  // Each answer is ignored if the period changed meanwhile (fast clicks).
  // 1.2.2: only the answer to the newest request of each kind is shown. An older answer arriving late (a slow
  // network, a quick click on another page or sort) no longer replaces the newer one.
  function latest(name, fn) {
    var n = reqSeq[name] = (reqSeq[name] || 0) + 1;
    var key = state.range;
    return function (d) { if (reqSeq[name] === n && key === state.range) { fn(d); } };
  }
  function loadCounts() {
    var r = range();
    var p = { period: r.period, days: r.days };
    if (r.months != null) { p.months = r.months; }
    return api('counts', p).then(latest('counts', function (d) { last.counts = d; renderCounts(d); })).catch(fail('counts'));
  }
  function loadTop() {
    return api('top', { by: state.topBy, days: range().days, limit: state.topLimit, page: state.topPage })
      .then(latest('top', function (d) { last.top = d; renderTop(d); })).catch(fail('top'));
  }
  function loadRegulars() {
    return api('regulars', { days: range().days, limit: state.regLimit, page: state.regPage })
      .then(latest('regulars', function (d) { renderRegulars(d); })).catch(fail('regulars'));
  }
  function loadRemarkable() {
    var tag = state.remTag || '';
    return api('remarkable', tag ? { tag: tag } : {}).then(function (d) {
      if ((state.remTag || '') !== tag) { return; } // another filter was chosen meanwhile
      last.remarkable = d; renderRemarkable(d);
    }).catch(fail('remarkable'));
  }
  $('remarkable-counts').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-tag]');
    if (!b) { return; }
    state.remTag = state.remTag === b.getAttribute('data-tag') ? '' : b.getAttribute('data-tag');
    $('remarkable-list').classList.add('is-loading');
    loadRemarkable().then(function () { $('remarkable-list').classList.remove('is-loading'); });
  });
  // Exports (1.2.2): the download links follow the period chosen on the page.
  function updateExports() {
    Array.prototype.forEach.call(document.querySelectorAll('a[data-export]'), function (a) {
      var f = a.getAttribute('data-format');
      a.href = 'export.php?what=' + a.getAttribute('data-export') + (f ? '&format=' + f : '') + '&days=' + range().days;
    });
  }
  function loadPeriodWidgets() {
    var days = range().days;
    updateExports();
    api('routes', { days: days }).then(latest('routes', function (d) { last.routes = d; renderRoutes(d); })).catch(fail('routes'));
    api('fleet', { days: days }).then(latest('fleet', function (d) { last.fleet = d; renderFleet(d); })).catch(fail('fleet'));
    api('polar', { days: days }).then(latest('polar', function (d) { last.polar = d; renderPolar(d); drawDensityRange(); })).catch(fail('polar'));
    api('density', { days: days }).then(latest('density', function (d) { renderDensity(d); })).catch(fail('density'));
    loadRegulars();
    api('heatmap', { days: days }).then(latest('heatmap', function (d) { last.heatmap = d; renderHeatmap(d); })).catch(fail('heatmap'));
    api('uptime', { days: days }).then(latest('uptime', function (d) { renderUptime(d); })).catch(fail('uptime'));
    loadTop();
    loadSignal();
    loadConstellation();
    loadTab(); // 1.3.0: the passages or health tab, when it is the one shown
  }
  function stamp() { $('updated').textContent = t('refresh.at', { t: fmtHour.format(new Date()) }); }
  function rerender() {
    chartTheme();
    if (last.counts) { renderCounts(last.counts); }
    if (last.fleet) { renderFleet(last.fleet); }
    if (last.polar) { renderPolar(last.polar); }
    if (last.routes) { renderRoutes(last.routes); }
    if (last.heatmap) { renderHeatmap(last.heatmap); }
    if (last.signal) { renderSignal(last.signal); }
    if (constState.data) { renderConstellation(constState.data); }
  }

  // ---------- Tabs (1.3.0): statistics, passages, station health ----------
  var TABS = ['stats', 'passages', 'health'];
  var tabState = { tab: 'stats', statsDirty: false };
  function showTab(name, focus) {
    if (TABS.indexOf(name) < 0) { name = 'stats'; }
    tabState.tab = name;
    // Maps framed while the statistics were hidden are framed again once they are shown.
    if (name !== 'stats') { tabState.statsDirty = true; }
    TABS.forEach(function (n) {
      var btn = $('tab-btn-' + n), on = n === name;
      btn.setAttribute('aria-selected', String(on));
      btn.tabIndex = on ? 0 : -1;
      btn.classList.toggle('on', on);
      $('tab-' + n).hidden = !on;
    });
    if (focus) { $('tab-btn-' + name).focus(); }
    $('cards-reset').hidden = name !== 'stats' || foldCount() === 0;
    if (history.replaceState) {
      history.replaceState(null, '', location.pathname + location.search + (name === 'stats' ? '' : '#' + name));
    }
    if (name === 'stats') {
      // Maps and charts drawn while hidden have no size: give them their place again.
      Object.keys(state.maps).forEach(function (k) { if (state.maps[k] && state.maps[k].invalidateSize) { state.maps[k].invalidateSize(); } });
      Object.keys(state.charts).forEach(function (k) { if (state.charts[k] && state.charts[k].resize) { state.charts[k].resize(); } });
      if (state.pendingDensity) { renderDensity(state.pendingDensity); }
      if (tabState.statsDirty) {
        tabState.statsDirty = false;
        state.densityRange = null;
        if (last.routes) { renderRoutes(last.routes); }
        if (last.polar) { renderPolar(last.polar); }
        if (constState.data) { renderConstellation(constState.data); }
      }
    }
    loadTab();
  }
  function loadTab() {
    if (tabState.tab === 'passages') { loadPassages(); }
    if (tabState.tab === 'health') { loadHealth(); }
  }
  document.querySelector('.tabs').addEventListener('click', function (e) {
    var b = e.target.closest('[data-tab]');
    if (b) { showTab(b.getAttribute('data-tab')); }
  });
  document.querySelector('.tabs').addEventListener('keydown', function (e) {
    var i = TABS.indexOf(tabState.tab);
    if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
      e.preventDefault();
      showTab(TABS[(i + (e.key === 'ArrowRight' ? 1 : TABS.length - 1)) % TABS.length], true);
    }
  });

  // ---------- Passage explorer (1.3.0) ----------
  var pxState = { page: 0, id: null, map: null, flagsKnown: '', zonesKnown: '' };
  function pxParams() {
    var f = $('px-filters'), p = { days: range().days, page: pxState.page, limit: state.pxLimit };
    ['type', 'flag', 'zone', 'min', 'sort'].forEach(function (k) { if (f.elements[k].value) { p[k] = f.elements[k].value; } });
    return p;
  }
  function fillSelect(sel, values, label) {
    var cur = sel.value;
    sel.innerHTML = '<option value="">' + esc(t('px.any')) + '</option>' + values.map(function (v) {
      return '<option value="' + esc(v) + '">' + esc(label(v)) + '</option>';
    }).join('');
    if (values.indexOf(cur) >= 0) { sel.value = cur; }
  }
  function loadPassages() {
    api('passages', pxParams()).then(latest('passages', renderPassages)).catch(fail('passages'));
  }
  function renderPassages(d) {
    var f = $('px-filters');
    if (d.flags.join() !== pxState.flagsKnown) {
      pxState.flagsKnown = d.flags.join();
      fillSelect(f.elements.flag, d.flags.slice().sort(function (a, b) { return countryName(a).localeCompare(countryName(b)); }),
        function (c) { return flag(c) + ' ' + countryName(c); });
    }
    if (d.zones.join() !== pxState.zonesKnown) {
      pxState.zonesKnown = d.zones.join();
      fillSelect(f.elements.zone, d.zones, zoneLabel);
    }
    $('px-count').textContent = t('px.count', { n: num(d.total), period: periodLabel() });
    var tb = $('px-table').querySelector('tbody');
    if (!d.rows.length) {
      tb.innerHTML = '<tr><td class="muted">' + esc(t('px.none')) + '</td></tr>';
    } else {
      tb.innerHTML = d.rows.map(function (r) {
        var cat = typeCat(r.shiptype, r.vclass);
        return '<tr class="px-row' + (String(r.id) === String(pxState.id) ? ' on' : '') + '" data-id="' + esc(r.id) + '" tabindex="0">' +
          '<td><span class="type-dot" data-color="' + esc(TYPE_COLORS[cat] || TYPE_COLORS.other) + '"></span>' +
          '<b>' + esc(vname(r)) + '</b><span class="type">' + esc(flag(r.country)) + ' ' + esc(t('type.' + cat)) + ' · ' +
          esc(zoneLabel(r.entry_zone)) + ' → ' + esc(zoneLabel(r.exit_zone)) + '</span></td>' +
          '<td class="r">' + esc(fmtDateTime.format(new Date(r.start_ts * 1000))) + '<span class="type">' + esc(duration(r.end_ts - r.start_ts)) +
          (r.max_dist_nm != null ? ' · ' + esc(nm(r.max_dist_nm)) : '') + '</span></td></tr>';
      }).join('');
    }
    // Colours set from script: the page's security policy refuses inline style attributes.
    Array.prototype.forEach.call(tb.querySelectorAll('.type-dot'), function (dot) { dot.style.background = dot.getAttribute('data-color'); });
    renderPager('px-pager', { total: d.total, limit: d.limit, page: d.page }, function (pg, limit) {
      pxState.page = pg; state.pxLimit = limit; saveView(); loadPassages();
    }, PX_SIZES);
  }
  $('px-filters').addEventListener('change', function () { pxState.page = 0; loadPassages(); });
  function pickPassage(id) {
    pxState.id = id;
    Array.prototype.forEach.call($('px-table').querySelectorAll('.px-row'), function (tr) { tr.classList.toggle('on', tr.getAttribute('data-id') === String(id)); });
    var box = $('px-detail');
    box.innerHTML = '<p class="muted small">' + esc(t('status.loading')) + '</p>';
    api('passage', { id: id }).then(latest('passage', function (p) {
      var cat = typeCat(p.shiptype, p.vclass);
      box.innerHTML = '<h3>' + vlink(p) + '</h3><p class="small">' + esc(flag(p.country)) + ' ' + esc(t('type.' + cat)) + ' · MMSI ' + esc(p.mmsi) + '</p>' +
        '<dl class="px-facts"><dt>' + esc(t('px.from_to')) + '</dt><dd>' + esc(zoneLabel(p.entry_zone)) + ' → ' + esc(zoneLabel(p.exit_zone)) + '</dd>' +
        '<dt>' + esc(t('px.when')) + '</dt><dd>' + esc(fmtDateTime.format(new Date(p.start_ts * 1000))) + ' – ' + esc(fmtDateTime.format(new Date(p.end_ts * 1000))) +
        ' (' + esc(duration(p.end_ts - p.start_ts)) + ')</dd>' +
        '<dt>' + esc(t('px.furthest')) + '</dt><dd>' + esc(nm(p.max_dist_nm)) + '</dd>' +
        '<dt>' + esc(t('px.moved')) + '</dt><dd>' + esc(nm(p.moved_nm)) + '</dd>' +
        '<dt>' + esc(t('px.msgs')) + '</dt><dd>' + esc(num(p.msgs)) + '</dd></dl>' +
        (p.track.length > 1 ? '<div class="map px-map" id="px-map"></div>' : '<p class="muted small">' + esc(t('px.no_track')) + '</p>');
      if (pxState.map) { pxState.map.remove(); pxState.map = null; }
      if (p.track.length > 1) {
        var map = pxState.map = baseMap($('px-map'), { zoomControl: true });
        var pts = p.track.map(function (q) { return [q[0], q[1]]; });
        L.polyline(pts, { color: TYPE_COLORS[cat] || css('--series-1'), weight: 3, opacity: 0.9 }).addTo(map);
        L.circleMarker(pts[0], { radius: 5, color: css('--surface'), weight: 2, fillColor: css('--series-3'), fillOpacity: 1 })
          .bindTooltip(esc(t('px.entry')) + ' · ' + esc(fmtDateTime.format(new Date(p.track[0][2] * 1000)))).addTo(map);
        L.circleMarker(pts[pts.length - 1], { radius: 5, color: css('--surface'), weight: 2, fillColor: css('--series-2'), fillOpacity: 1 })
          .bindTooltip(esc(t('px.exit')) + ' · ' + esc(fmtDateTime.format(new Date(p.track[p.track.length - 1][2] * 1000)))).addTo(map);
        var st = stationLatLng();
        if (st) { L.circleMarker(st, { radius: 4, color: css('--surface'), weight: 2, fillColor: css('--text-2'), fillOpacity: 1 }).bindTooltip(esc(cfg.station.name)).addTo(map); }
        map.fitBounds(pts, { padding: [16, 16], maxZoom: 13 });
        setTimeout(function () { map.invalidateSize(); }, 60);
      }
      if (window.matchMedia && window.matchMedia('(max-width: 900px)').matches) { box.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    })).catch(function () { box.innerHTML = '<p class="muted small">' + esc(t('error.load')) + '</p>'; });
  }
  $('px-table').addEventListener('click', function (e) {
    if (e.target.closest('.vlink')) { return; }
    var tr = e.target.closest('.px-row');
    if (tr) { pickPassage(tr.getAttribute('data-id')); }
  });
  $('px-table').addEventListener('keydown', function (e) {
    var tr = e.target.closest('.px-row');
    if (tr && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); pickPassage(tr.getAttribute('data-id')); }
  });

  // ---------- Station health (1.3.0) ----------
  var CHECKS = ['input', 'reception', 'rate', 'channels', 'gain', 'frequency'];
  function statusDot(st) { return '<span class="dot ' + (st === 'ok' ? 'good' : st === 'down' ? 'critical' : st ? 'warning' : 'none') + '"></span>'; }
  function loadHealth() {
    api('health', { days: range().days }).then(latest('health', renderHealth)).catch(fail('health'));
  }
  function renderHealth(d) {
    var rx = d.receiver, sw = d.software, body = $('rx-body'), html = '';
    var swLine = sw.version ? '<p class="small">' + esc(sw.version) + (sw.engine ? ' · ' + esc(t('hx.engine', { e: sw.engine })) : '') +
      (sw.device ? ' · ' + esc(sw.device) : '') + '</p>' : '<p class="muted small">' + esc(t('hx.no_version')) + '</p>';
    if (!rx) {
      html = swLine + '<p class="muted small">' + esc(t('hx.not_connected')) + '</p>';
      $('rx-when').textContent = '';
    } else {
      $('rx-when').textContent = rx.ts ? t('hx.read_at', { t: fmtDateTime.format(new Date(rx.ts * 1000)) }) : '';
      var warn = rx.error || rx.stale ? '<p class="small warn-line">' + esc(t('hx.unreachable')) + '</p>' : '';
      var share = rx.ch_a != null && rx.ch_b != null && rx.ch_a + rx.ch_b > 0 ? Math.round(rx.ch_a * 100 / (rx.ch_a + rx.ch_b)) : null;
      var tiles = [
        [t('hx.status'), statusDot(rx.status) + esc(rx.status ? t('hx.st.' + rx.status) : '–')],
        [t('hx.msgs_min'), esc(num(rx.msgs))],
        [t('hx.channels_ab'), share == null ? '–' : esc(share + ' % / ' + (100 - share) + ' %')],
        [t('hx.noise'), rx.noise == null ? '–' : esc(nf1.format(rx.noise) + NB + (rx.noise_unit || 'dB')) +
          (rx.noise_delta != null ? '<span class="sub">' + esc(t('hx.vs_week', { d: (rx.noise_delta > 0 ? '+' : '') + nf1.format(rx.noise_delta) })) + '</span>' : '')],
        [t('hx.clip'), rx.clip == null ? '–' : esc(nf1.format(rx.clip) + NB + '%')],
        [t('hx.ppm'), rx.ppm == null ? '–' : esc((rx.ppm > 0 ? '+' : '') + nf1.format(rx.ppm) + NB + 'ppm')]
      ];
      // 1.3.1: AIS-catcher gives the channel share and the noise floor only when messages came in the last minute.
      var quiet = !rx.error && !rx.stale && rx.msgs === 0 ? '<p class="muted small">' + esc(t('hx.quiet')) + '</p>' : '';
      html = warn + quiet + '<div class="rx-tiles">' + tiles.map(function (x) { return '<div><span class="muted small">' + esc(x[0]) + '</span><b>' + x[1] + '</b></div>'; }).join('') + '</div>';
      var checks = CHECKS.filter(function (k) { return rx.checks && rx.checks[k]; });
      if (checks.length) {
        html += '<ul class="rx-checks">' + checks.map(function (k) {
          var v = rx.checks[k];
          return '<li>' + statusDot(v === 'learning' || v === 'unknown' ? null : v) + esc(t('hx.check.' + k)) + ' <span class="muted">' + esc(t('hx.cv.' + v)) + '</span></li>';
        }).join('') + '</ul>';
      }
      if (rx.receivers && rx.receivers.length) {
        html += '<p class="small">' + rx.receivers.map(function (r) {
          return statusDot(r.status) + esc(r.label || '?') + ' <span class="muted">(' + esc(t('hx.per_min', { n: num(r.msgs) })) + ')</span>';
        }).join(' · ') + '</p>';
      }
      if (rx.gps) {
        html += '<p class="small">' + statusDot(rx.gps.status) + esc(t('hx.gps', { fix: rx.gps.fix || '?', n: rx.gps.sats == null ? '–' : rx.gps.sats })) +
          (rx.gps.jamming === 'suspected' ? ' · <b>' + esc(t('hx.jamming')) + '</b>' : '') + '</p>';
      }
      html += swLine;
    }
    if (d.roaming) { html += '<p class="muted small">' + esc(t('hx.roaming')) + '</p>'; }
    body.innerHTML = html;

    // Messages per hour by channel, with the average signal level.
    var hours = d.hours;
    $('hx-ch-note').textContent = hours.length ? t('hx.ch_note', { a: num(hours.reduce(function (x, h) { return x + h.a; }, 0)), b: num(hours.reduce(function (x, h) { return x + h.b; }, 0)) }) : '';
    var lbl = function (ts) { return range().days <= 2 ? fmtDateTime.format(new Date(ts * 1000)) : fmtDate.format(new Date(ts * 1000)); };
    makeChart('chart-channels', {
      type: 'bar',
      data: {
        labels: hours.map(function (h) { return lbl(h.h); }),
        datasets: [
          { label: t('hx.ch_a'), data: hours.map(function (h) { return h.a; }), backgroundColor: css('--series-1'), stack: 'm', yAxisID: 'y' },
          { label: t('hx.ch_b'), data: hours.map(function (h) { return h.b; }), backgroundColor: css('--series-3'), stack: 'm', yAxisID: 'y' },
          { type: 'line', label: t('hx.signal'), data: hours.map(function (h) { return h.sig; }), borderColor: css('--series-2'),
            backgroundColor: css('--series-2'), borderWidth: 1.5, pointRadius: 0, spanGaps: false, yAxisID: 'y2', tension: 0.2 }
        ]
      },
      options: {
        responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
        scales: {
          x: { stacked: true, grid: { display: false }, ticks: { maxTicksLimit: 8, autoSkip: true, maxRotation: 0 } },
          y: { stacked: true, beginAtZero: true, title: { display: true, text: t('hx.msgs_hour') } },
          y2: { position: 'right', grid: { display: false }, title: { display: true, text: 'dB' } }
        },
        plugins: { legend: { labels: { boxWidth: 12 } } }
      }
    });

    // Noise floor and clipping read from AIS-catcher.
    var rf = rx && rx.hourly ? rx.hourly.filter(function (h) { return h.noise != null || h.clip != null; }) : [];
    $('rf-card').hidden = !rf.length;
    if (rf.length) {
      $('hx-rf-note').textContent = t('hx.rf_note', { n: num(rf.length) });
      makeChart('chart-rf', {
        type: 'line',
        data: {
          labels: rf.map(function (h) { return lbl(h.h); }),
          datasets: [
            { label: t('hx.noise'), data: rf.map(function (h) { return h.noise; }), borderColor: css('--series-1'), backgroundColor: css('--series-1'),
              borderWidth: 2, pointRadius: 0, yAxisID: 'y', tension: 0.2 },
            { label: t('hx.noise_range'), data: rf.map(function (h) { return h.noise_max; }), borderColor: 'transparent',
              backgroundColor: hexA(css('--series-1'), 0.15), pointRadius: 0, fill: '+1', yAxisID: 'y' },
            { label: '', data: rf.map(function (h) { return h.noise_min; }), borderColor: 'transparent', pointRadius: 0, yAxisID: 'y' },
            { label: t('hx.clip'), data: rf.map(function (h) { return h.clip; }), borderColor: css('--series-2'), backgroundColor: css('--series-2'),
              borderWidth: 1.5, pointRadius: 0, yAxisID: 'y2', stepped: true }
          ]
        },
        options: {
          responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
          scales: {
            x: { grid: { display: false }, ticks: { maxTicksLimit: 8, autoSkip: true, maxRotation: 0 } },
            y: { title: { display: true, text: t('hx.noise') + ' (dB)' } },
            y2: { position: 'right', beginAtZero: true, suggestedMax: 2, grid: { display: false }, title: { display: true, text: t('hx.clip') + ' (%)' } }
          },
          plugins: { legend: { labels: { boxWidth: 12, filter: function (item) { return item.text !== ''; } } } }
        }
      });
    }
  }

  // ---------- Cards that can be folded (1.3.0), remembered in this browser ----------
  var FOLD_KEY = 'aisseastats-folded';
  var folded = {};
  try { folded = JSON.parse(localStorage.getItem(FOLD_KEY) || '{}') || {}; } catch (e) { folded = {}; }
  function saveFolded() { try { localStorage.setItem(FOLD_KEY, JSON.stringify(folded)); } catch (e) { /* ignore */ } }
  function foldCount() { return Object.keys(folded).filter(function (k) { return folded[k]; }).length; }
  function setFold(card, key, on) {
    card.classList.toggle('folded', on);
    var b = card.querySelector('.fold-btn');
    b.setAttribute('aria-expanded', String(!on));
    b.title = t(on ? 'cards.expand' : 'cards.collapse');
    b.setAttribute('aria-label', b.title);
    if (on) { folded[key] = 1; } else { delete folded[key]; }
    $('cards-reset').hidden = tabState.tab !== 'stats' || foldCount() === 0;
    if (!on) {
      // A chart or map drawn while folded has no size yet.
      Array.prototype.forEach.call(card.querySelectorAll('canvas'), function (c) { if (state.charts[c.id]) { state.charts[c.id].resize(); } });
      Object.keys(state.maps).forEach(function (k) { if (state.maps[k] && state.maps[k].invalidateSize) { state.maps[k].invalidateSize(); } });
      if (constState.data && card.id === 'constellation-card') { renderConstellation(constState.data); }
      if (state.pendingDensity) { renderDensity(state.pendingDensity); }
    }
  }
  Array.prototype.forEach.call(document.querySelectorAll('#tab-stats .card'), function (card) {
    var anchor = card.querySelector('[id]');
    var key = card.id || (anchor && anchor.id);
    var h = card.querySelector('h2');
    if (!key || !h) { return; }
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'fold-btn icon-btn';
    b.innerHTML = '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M7.4 8.6 12 13.2l4.6-4.6L18 10l-6 6-6-6z"/></svg>';
    h.insertBefore(b, h.firstChild);
    b.addEventListener('click', function () { setFold(card, key, !card.classList.contains('folded')); saveFolded(); });
    setFold(card, key, !!folded[key]);
  });
  $('cards-reset').addEventListener('click', function () {
    Array.prototype.forEach.call(document.querySelectorAll('#tab-stats .card.folded'), function (card) {
      var anchor = card.querySelector('[id]');
      setFold(card, card.id || anchor.id, false);
    });
    folded = {};
    saveFolded();
  });

  chartTheme();
  loadSummary();
  loadCounts();
  loadRemarkable();
  loadPeriodWidgets();
  loadRecords();
  stamp();
  // Tab from the address (#passages, #health): a link can open the health tab directly.
  showTab((location.hash || '').replace('#', ''));
  // Link from an alert (1.2.0): ?mmsi=123456789 opens that vessel's card.
  (function () {
    var m = /[?&]mmsi=(\d{1,9})(?:&|$)/.exec(location.search);
    if (m) { openVessel(m[1]); }
  })();
  // Status and key figures every minute, everything else every 5 minutes (skipped while the tab is hidden).
  var ticks = 0;
  setInterval(function () {
    if (document.hidden) { return; }
    ticks++;
    loadSummary();
    if (ticks % 5 === 0) {
      loadRecords();
      loadCounts();
      loadRemarkable();
      loadPeriodWidgets();
      stamp();
    }
  }, 60000);
  // Catch up at once when the tab becomes visible again after a while.
  var hiddenAt = 0;
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { hiddenAt = Date.now(); return; }
    if (hiddenAt && Date.now() - hiddenAt > 5 * 60000) {
      loadSummary(); loadCounts(); loadRemarkable(); loadPeriodWidgets(); loadRecords(); stamp();
    }
  });
})();
