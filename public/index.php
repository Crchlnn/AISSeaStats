<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use AISSeaStats\I18n;
use AISSeaStats\Settings;
use AISSeaStats\Web;

use const AISSeaStats\VERSION;

try {
    Web::requireSetup();
} catch (Throwable $e) {
    http_response_code(503);
    exit('Database unavailable. Check that the "db" container is running.');
}
// A session only for visitors who already have one (the admin): anonymous visitors get no cookie (1.1.6).
$isAdmin = Web::hasSessionCookie() && Web::isAdmin();
Web::headers();

$hasPreferenceConsent = ($_COOKIE['aisseastats-preferences-consent'] ?? '') === 'allow';
$savedLanguage = $hasPreferenceConsent ? (string) ($_COOKIE['aisseastats-language'] ?? '') : '';
$languageOverride = isset($_GET['lang']) ? (string) $_GET['lang'] : $savedLanguage;
if ($languageOverride === 'auto') {
    I18n::setLang(I18n::fromAcceptLanguage((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')));
} elseif (I18n::isLang($languageOverride)) {
    I18n::setLang($languageOverride);
}

$configuredLanguage = (string) Settings::get('lang');
if (!I18n::isLang($configuredLanguage)) {
    $configuredLanguage = 'auto';
}
$languagePreference = $languageOverride === 'auto' || I18n::isLang($languageOverride)
    ? $languageOverride
    : $configuredLanguage;

$cfg = [
    'lang' => I18n::lang(),
    'locale' => I18n::locale(),
    'i18n' => I18n::dict(),
    'languages' => I18n::languages(),
    'languagePreference' => $languagePreference,
    'station' => [
        'name' => Settings::get('station_name'),
        'lat' => Settings::publicStation()['lat'],
        'lon' => Settings::publicStation()['lon'],
    ],
    'tz' => Settings::timezone()->getName(),
    'tiles' => Settings::get('map_tiles'),
    'attribution' => Settings::get('map_attribution'),
    'version' => VERSION,
    'isAdmin' => $isAdmin,
];
$t = static fn (string $k): string => Web::e(I18n::t($k));
?>
<!doctype html>
<html lang="<?= Web::e(I18n::lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= Web::e(Settings::get('station_name')) ?> · AISSeaStats</title>
<link rel="icon" href="<?= Web::asset('assets/icon.svg') ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= Web::asset('assets/vendor/leaflet/leaflet.css') ?>">
<link rel="stylesheet" href="<?= Web::asset('assets/app.css') ?>">
<script type="application/json" id="cfg"><?= json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<script src="<?= Web::asset('assets/theme.js') ?>"></script>
</head>
<body>
<header class="topbar">
  <div class="brand">
    <img src="<?= Web::asset('assets/icon.svg') ?>" alt="" width="28" height="28">
    <div>
      <h1><?= Web::e(Settings::get('station_name')) ?></h1>
      <p class="muted" id="status"><?= $t('status.loading') ?></p>
    </div>
  </div>
  <div class="top-actions">
    <div class="search">
      <input type="search" id="search" placeholder="<?= $t('search.placeholder') ?>" autocomplete="off" aria-label="<?= $t('search.placeholder') ?>">
      <ul id="search-results" class="search-results" hidden></ul>
    </div>
    <div class="language-picker">
      <button class="icon-btn" id="language-toggle" type="button" aria-haspopup="menu" aria-expanded="false" title="<?= $t('setup.lang') ?>">
        <span id="language-flag" aria-hidden="true"></span>
      </button>
      <div id="language-menu" class="language-menu" role="menu" hidden></div>
    </div>
    <button class="icon-btn" id="theme-toggle" type="button" aria-label="<?= $t('theme.toggle') ?>" title="<?= $t('theme.toggle') ?>">
      <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M12 3a9 9 0 1 0 9 9 7 7 0 0 1-9-9z"/></svg>
    </button>
    <?php if (!Web::publicPort()): ?>
    <a class="icon-btn" href="admin.php<?= isset($_GET['lang']) ? '?lang=' . rawurlencode((string) $_GET['lang']) : '' ?>" aria-label="<?= $t('nav.admin') ?>" title="<?= $t('nav.admin') ?>">
      <svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><path fill="currentColor" d="M19.4 13a7.5 7.5 0 0 0 0-2l2.1-1.6-2-3.5-2.5 1a7.4 7.4 0 0 0-1.7-1L14.9 3h-4l-.4 2.9a7.4 7.4 0 0 0-1.7 1l-2.5-1-2 3.5L6.4 11a7.5 7.5 0 0 0 0 2l-2.1 1.6 2 3.5 2.5-1a7.4 7.4 0 0 0 1.7 1l.4 2.9h4l.4-2.9a7.4 7.4 0 0 0 1.7-1l2.5 1 2-3.5zM12.9 15.5a3.5 3.5 0 1 1 0-7 3.5 3.5 0 0 1 0 7z"/></svg>
    </a>
    <?php endif; ?>
  </div>
</header>

<main>
  <section class="kpis" id="kpis" aria-label="<?= $t('kpi.title') ?>"></section>

  <!-- 1.3.0: three tabs; the period applies to all of them. -->
  <div class="tabs" role="tablist" aria-label="<?= $t('tab.label') ?>">
    <button type="button" role="tab" id="tab-btn-stats" aria-controls="tab-stats" data-tab="stats" aria-selected="true"><?= $t('tab.stats') ?></button>
    <button type="button" role="tab" id="tab-btn-passages" aria-controls="tab-passages" data-tab="passages" aria-selected="false" tabindex="-1"><?= $t('tab.passages') ?></button>
    <button type="button" role="tab" id="tab-btn-health" aria-controls="tab-health" data-tab="health" aria-selected="false" tabindex="-1"><?= $t('tab.health') ?></button>
  </div>

  <div class="filter-row sticky-filter">
    <span class="muted"><?= $t('filter.period') ?></span>
    <div class="seg" id="range" role="group" aria-label="<?= $t('filter.period') ?>">
      <button type="button" data-range="2"><?= $t('range.48h') ?></button>
      <button type="button" data-range="7"><?= $t('range.7d') ?></button>
      <button type="button" data-range="30" class="on"><?= $t('range.30d') ?></button>
      <button type="button" data-range="90"><?= $t('range.90d') ?></button>
      <button type="button" data-range="365"><?= $t('range.1y') ?></button>
      <button type="button" data-range="all"><?= $t('filter.all') ?></button>
    </div>
    <span class="muted small" id="updated" aria-live="polite"></span>
    <button type="button" class="link-btn small" id="cards-reset" hidden><?= $t('cards.show_all') ?></button>
  </div>

  <div class="tab-panel" id="tab-stats" role="tabpanel" aria-labelledby="tab-btn-stats">

  <section class="card">
    <div class="card-head">
      <h2><?= $t('counts.title') ?></h2>
      <span class="muted small" id="counts-note"></span>
    </div>
    <div class="chart-wrap tall"><canvas id="chart-counts" role="img" aria-label="<?= $t('counts.title') ?>"></canvas></div>
    <p class="small prop-events" id="counts-events" hidden></p>
  </section>

  <section class="card">
    <div class="card-head">
      <h2><?= $t('routes.title') ?></h2>
      <span class="muted small"><?= $t('routes.hint') ?></span>
    </div>
    <div class="routes">
      <div id="routes-map" class="map" role="region" aria-label="<?= $t('routes.map') ?>"></div>
      <div>
        <ol id="routes-list" class="rank"></ol>
        <h3 class="sub"><?= $t('routes.destinations') ?></h3>
        <ol id="dest-list" class="rank compact"></ol>
      </div>
    </div>
  </section>

  <section class="card">
    <div class="card-head">
      <h2><?= $t('density.title') ?></h2>
      <span class="muted small"><?= $t('density.hint') ?></span>
    </div>
    <div id="density-map" class="map" role="region" aria-label="<?= $t('density.map') ?>"></div>
    <div class="density-legend" aria-hidden="true"><span><?= $t('heat.less') ?></span><span class="density-ramp"></span><span><?= $t('density.more') ?></span></div>
    <p class="muted small" id="density-note"></p>
  </section>

  <div class="grid-2">
    <section class="card">
      <div class="card-head">
        <h2><?= $t('top.title') ?></h2>
        <div class="seg small" id="top-by">
          <button type="button" data-by="passages" class="on"><?= $t('top.passages') ?></button>
          <button type="button" data-by="days"><?= $t('top.days') ?></button>
          <button type="button" data-by="length"><?= $t('top.length') ?></button>
          <button type="button" data-by="speed"><?= $t('top.speed') ?></button>
          <button type="button" data-by="distance"><?= $t('top.distance') ?></button>
        </div>
      </div>
      <table class="table" id="top-table"><tbody></tbody></table>
      <div class="pager" id="top-pager" hidden></div>
    </section>

    <section class="card">
      <div class="card-head">
        <h2><?= $t('remarkable.title') ?></h2>
        <span class="muted small"><?= $t('remarkable.hint') ?></span>
      </div>
      <div id="remarkable-counts" class="chips"></div>
      <ul id="remarkable-list" class="events"></ul>
    </section>
  </div>

  <div class="grid-2">
    <section class="card">
      <div class="card-head"><h2><?= $t('fleet.title') ?></h2></div>
      <h3 class="sub"><?= $t('fleet.types') ?></h3>
      <ul class="bars" id="fleet-types"></ul>
      <h3 class="sub"><?= $t('fleet.flags') ?></h3>
      <ul class="bars flags" id="fleet-flags"></ul>
      <p class="muted small"><?= $t('fleet.hint') ?></p>
    </section>

    <section class="card">
      <div class="card-head"><h2><?= $t('range.title') ?></h2></div>
      <div class="chart-wrap square"><canvas id="chart-polar" role="img" aria-label="<?= $t('range.title') ?>"></canvas></div>
      <p class="muted small" id="range-note"></p>
      <h3 class="sub"><?= $t('range.furthest') ?></h3>
      <ol id="furthest-list" class="rank compact"></ol>
      <p class="muted small"><?= $t('range.tropo_hint') ?> <a href="https://dxinfocentre.com/tropo_eur.html" target="_blank" rel="noopener">dxinfocentre.com</a></p>
    </section>
  </div>

  <div class="grid-2">
    <section class="card">
      <div class="card-head">
        <h2><?= $t('reg.title') ?></h2>
        <span class="muted small"><?= $t('reg.hint') ?></span>
      </div>
      <table class="table" id="regulars-table"><tbody></tbody></table>
      <div class="pager" id="regulars-pager" hidden></div>
    </section>

    <section class="card">
      <div class="card-head"><h2><?= $t('heat.title') ?></h2></div>
      <div id="heatmap" class="heatmap"></div>
      <p class="muted small" id="heatmap-note"></p>
    </section>
  </div>

  <section class="card" id="constellation-card">
    <div class="card-head">
      <h2><?= $t('const.title') ?></h2>
      <div class="card-tools">
        <div class="seg small" id="const-mode" role="group" aria-label="<?= $t('const.mode') ?>">
          <button type="button" data-mode="dest" class="on" aria-pressed="true"><?= $t('const.dest') ?></button>
          <button type="button" data-mode="ports" aria-pressed="false"><?= $t('const.ports') ?></button>
        </div>
        <div class="seg small" id="const-top" role="group" aria-label="<?= $t('const.top') ?>">
          <button type="button" data-top="10">10</button>
          <button type="button" data-top="20" class="on" aria-pressed="true">20</button>
          <button type="button" data-top="30">30</button>
        </div>
      </div>
    </div>
    <p class="muted small" id="const-hint"></p>
    <div class="constellation" id="constellation" role="img" aria-describedby="const-hint"></div>
    <ul class="const-legend" id="const-legend" aria-label="<?= $t('const.legend') ?>"></ul>
    <p class="muted small" id="const-note"></p>
    <details class="const-alt">
      <summary><?= $t('const.as_list') ?></summary>
      <ol class="rank compact" id="const-list"></ol>
    </details>
  </section>

  <div class="grid-2">
    <section class="card">
      <div class="card-head">
        <h2><?= $t('rec.title') ?></h2>
        <span class="muted small" id="records-since"></span>
      </div>
      <ul class="records" id="records"></ul>
    </section>

    <section class="card">
      <div class="card-head">
        <h2><?= $t('sig.title') ?></h2>
        <select id="signal-sector" class="sig-sector" aria-label="<?= $t('sig.sector') ?>">
            <option value=""><?= $t('sig.all_dirs') ?></option>
            <?php foreach (['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'] as $i => $d): ?><option value="<?= $i ?>"><?= Web::e(I18n::t('sig.compare', ['d' => I18n::t('dir.' . $d) . ' (' . ($i * 45) . '°)'])) ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="chart-wrap"><canvas id="chart-signal" role="img" aria-label="<?= $t('sig.title') ?>"></canvas></div>
      <p class="muted small" id="signal-note"></p>
      <p class="muted small"><?= $t('sig.hint') ?></p>
    </section>
  </div>

  </div>

  <div class="tab-panel" id="tab-passages" role="tabpanel" aria-labelledby="tab-btn-passages" hidden>
    <section class="card">
      <div class="card-head">
        <h2><?= $t('px.title') ?></h2>
        <span class="muted small" id="px-count"></span>
      </div>
      <form class="px-filters" id="px-filters">
        <label><span><?= $t('px.type') ?></span><select name="type"><option value=""><?= $t('px.any') ?></option>
          <?php foreach (['cargo', 'tanker', 'passenger', 'hsc', 'fishing', 'tug', 'sailing', 'pleasure', 'military', 'pilot', 'authority', 'service', 'unknown'] as $c): ?>
          <option value="<?= $c ?>"><?= $t('type.' . $c) ?></option>
          <?php endforeach; ?></select></label>
        <label><span><?= $t('px.flag') ?></span><select name="flag"><option value=""><?= $t('px.any') ?></option></select></label>
        <label><span><?= $t('px.zone') ?></span><select name="zone"><option value=""><?= $t('px.any') ?></option></select></label>
        <label><span><?= $t('px.min') ?></span><select name="min">
          <option value="0"><?= $t('px.any') ?></option><option value="15">≥ 15 min</option><option value="60">≥ 1 h</option>
          <option value="180">≥ 3 h</option><option value="720">≥ 12 h</option></select></label>
        <label><span><?= $t('px.sort') ?></span><select name="sort">
          <option value="recent"><?= $t('px.sort_recent') ?></option><option value="longest"><?= $t('px.sort_longest') ?></option>
          <option value="furthest"><?= $t('px.sort_furthest') ?></option></select></label>
      </form>
      <div class="px-layout">
        <div class="px-list"><table class="table px-table" id="px-table"><tbody></tbody></table>
          <div class="pager" id="px-pager" hidden></div></div>
        <div class="px-detail" id="px-detail"><p class="muted small"><?= $t('px.pick') ?></p></div>
      </div>
    </section>
  </div>

  <div class="tab-panel" id="tab-health" role="tabpanel" aria-labelledby="tab-btn-health" hidden>
    <section class="card" id="rx-card">
      <div class="card-head">
        <h2><?= $t('hx.receiver') ?></h2>
        <span class="muted small" id="rx-when"></span>
      </div>
      <div id="rx-body"></div>
    </section>

    <section class="card">
      <div class="card-head">
        <h2><?= $t('hx.channels') ?></h2>
        <span class="muted small" id="hx-ch-note"></span>
      </div>
      <div class="chart-wrap"><canvas id="chart-channels" role="img" aria-label="<?= $t('hx.channels') ?>"></canvas></div>
      <p class="muted small"><?= $t('hx.channels_hint') ?></p>
    </section>

    <section class="card" id="rf-card" hidden>
      <div class="card-head">
        <h2><?= $t('hx.rf') ?></h2>
        <span class="muted small" id="hx-rf-note"></span>
      </div>
      <div class="chart-wrap"><canvas id="chart-rf" role="img" aria-label="<?= $t('hx.rf') ?>"></canvas></div>
      <p class="muted small"><?= $t('hx.rf_hint') ?></p>
    </section>

    <section class="card">
      <div class="card-head">
        <h2><?= $t('up.title') ?></h2>
        <span class="muted small" id="uptime-summary"></span>
      </div>
      <div id="uptime" class="uptime"></div>
      <ol id="uptime-gaps" class="rank compact up-gaps" hidden></ol>
      <p class="muted small"><?= $t('up.hint') ?></p>
    </section>
  </div>
</main>

<footer class="footer muted small">
  <span class="exports"><?= $t('export.title') ?>
    <a data-export="vessels" href="export.php?what=vessels&amp;days=30" download><?= $t('export.vessels') ?></a>
    (<a data-export="vessels" data-format="json" href="export.php?what=vessels&amp;format=json&amp;days=30" download>JSON</a>) ·
    <a data-export="daily" href="export.php?what=daily&amp;days=30" download><?= $t('export.daily') ?></a>
    (<a data-export="daily" data-format="json" href="export.php?what=daily&amp;format=json&amp;days=30" download>JSON</a>) ·
    <a data-export="range" href="export.php?what=range&amp;days=30" download><?= $t('export.range') ?></a></span>
  <span>AISSeaStats <?= Web::e(VERSION) ?> · GPLv3</span>
  <span><?= $t('footer.data') ?></span>
  <a href="https://github.com/Crchlnn/AISSeaStats" rel="noopener">GitHub</a>
  <a id="browser-storage-consent-link" href="?browser-storage=false<?= isset($_GET['lang']) ? '&amp;lang=' . rawurlencode((string) $_GET['lang']) : '' ?>"><?= $t('consent.withdraw') ?></a>
</footer>

<dialog id="list-dialog" class="vessel-dialog" aria-labelledby="ld-title">
  <div class="vd-inner" id="ld-body"></div>
</dialog>

<dialog id="vessel-dialog" class="vessel-dialog" aria-labelledby="vd-title">
  <div class="vd-inner" id="vd-body"></div>
</dialog>

<script src="<?= Web::asset('assets/vendor/chartjs/chart.umd.min.js') ?>"></script>
<script src="<?= Web::asset('assets/vendor/leaflet/leaflet.js') ?>"></script>
<script src="<?= Web::asset('assets/vendor/leaflet-heat/leaflet-heat.js') ?>"></script>
<script src="<?= Web::asset('assets/preference-consent.js') ?>"></script>
<script src="<?= Web::asset('assets/language.js') ?>"></script>
<script src="<?= Web::asset('assets/app.js') ?>"></script>
</body>
</html>
