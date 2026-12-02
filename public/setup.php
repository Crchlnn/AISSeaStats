<?php
declare(strict_types=1);

/**
 * First-run wizard: station, language, admin password, ingestion token.
 * Only reachable until the setup has been completed once.
 */

require __DIR__ . '/../src/bootstrap.php';

\AISSeaStats\Web::privatePage(); // never on the public port (1.3.0)

use AISSeaStats\Db;
use AISSeaStats\I18n;
use AISSeaStats\Migrator;
use AISSeaStats\Page;
use AISSeaStats\LoginGuard;
use AISSeaStats\Settings;
use AISSeaStats\SetupCode;
use AISSeaStats\Web;

try {
    if (!Migrator::isReady()) {
        http_response_code(503);
        exit('The database is still being initialised. Reload this page in a few seconds.');
    }
    if (Settings::get('setup_done')) {
      header('Location: index.php' . (isset($_GET['lang']) ? '?lang=' . rawurlencode((string) $_GET['lang']) : ''));
        exit;
    }
} catch (Throwable $e) {
    http_response_code(503);
    exit('Database unavailable. Check that the "db" container is running.');
}

$t = static fn (string $k, array $v = []): string => Web::e(I18n::t($k, $v));
Web::session();
Web::csrfToken();
$errors = [];
$values = [
    'station_name' => (string) ($_POST['station_name'] ?? ''),
    'station_lat' => (string) ($_POST['station_lat'] ?? ''),
    'station_lon' => (string) ($_POST['station_lon'] ?? ''),
    'timezone' => (string) ($_POST['timezone'] ?? Settings::get('timezone')),
    'lang' => (string) ($_POST['lang'] ?? 'auto'),
];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Web::checkCsrf();
    // 1.1.6: one-time setup code shown to whoever runs the server, checked with the same throttling as logins.
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $wait = LoginGuard::lockedFor($ip, time());
    if ($wait > 0) {
        $errors[] = I18n::t('admin.login_locked', ['n' => (string) max(1, (int) ceil($wait / 60))]);
    } elseif (!SetupCode::check((string) ($_POST['setup_code'] ?? ''))) {
        LoginGuard::failed($ip, time());
        $errors[] = I18n::t('setup.err.code');
    }
    $name = trim($values['station_name']);
    if ($name === '' || mb_strlen($name) > 48) {
        $errors[] = I18n::t('setup.err.name');
    }
    $lat = filter_var(str_replace(',', '.', $values['station_lat']), FILTER_VALIDATE_FLOAT);
    $lon = filter_var(str_replace(',', '.', $values['station_lon']), FILTER_VALIDATE_FLOAT);
    if ($lat === false || $lon === false || abs($lat) > 90 || abs($lon) > 180) {
        $errors[] = I18n::t('setup.err.position');
    }
    if (!in_array($values['timezone'], Page::timezones(), true)) {
        $errors[] = I18n::t('setup.err.timezone');
    }
    $pass = (string) ($_POST['password'] ?? '');
    if ($pass === '') { // no minimum length (1.1.5): the owner chooses; it only must not be empty
        $errors[] = I18n::t('setup.err.password');
    } elseif ($pass !== (string) ($_POST['password2'] ?? '')) {
        $errors[] = I18n::t('setup.err.password_match');
    }
    if ($errors === [] && !SetupCode::claim()) {
      header('Location: index.php' . (isset($_GET['lang']) ? '?lang=' . rawurlencode((string) $_GET['lang']) : '')); // another form completed the setup at the same moment
        exit;
    }
    if ($errors === []) {
        try {
            Settings::set('station_name', $name);
            Settings::set('station_lat', round((float) $lat, 6));
            Settings::set('station_lon', round((float) $lon, 6));
            Settings::set('timezone', $values['timezone']);
            Settings::set('lang', I18n::isLang($values['lang']) ? $values['lang'] : 'auto');
            Settings::set('admin_hash', password_hash($pass, PASSWORD_DEFAULT));
            $token = Page::newToken();
            Settings::set('setup_done', true);
        } catch (Throwable $e) {
            SetupCode::release(); // let the wizard be completed again
            throw $e;
        }
        SetupCode::forget();
        LoginGuard::succeeded($ip);
        Web::session();
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        $_SESSION['admin_hash'] = substr((string) Settings::get('admin_hash'), -16);
        $_SESSION['seen'] = time();

        Page::open(I18n::t('setup.done.title'));
        echo '<section class="card"><h2>' . $t('setup.done.title') . '</h2>'
            . '<p>' . $t('setup.done.intro') . '</p>'
            . '<h3 class="sub">' . $t('setup.done.token') . '</h3>'
            . '<pre class="cmd">' . Web::e($token) . '</pre>'
            . '<p class="notice">' . $t('setup.done.token_once') . '</p>'
            . (mb_strlen($pass) < 8 ? '<p class="notice warn">' . $t('admin.password_short') . '</p>' : '')
            . Page::aiscatcherHelp($token)
            . '<p><a class="btn" href="index.php' . (isset($_GET['lang']) ? '?lang=' . rawurlencode((string) $_GET['lang']) : '') . '">' . $t('setup.done.go') . '</a> '
            . '<a class="btn secondary" href="admin.php' . (isset($_GET['lang']) ? '?lang=' . rawurlencode((string) $_GET['lang']) : '') . '">' . $t('nav.admin') . '</a></p></section>';
        Page::close();
        exit;
    }
}

Page::open(I18n::t('setup.title'));
?>
<section class="card">
  <h2><?= $t('setup.welcome') ?></h2>
  <p class="muted"><?= $t('setup.intro') ?></p>
  <?php foreach ($errors as $err): ?>
    <p class="notice err"><?= Web::e($err) ?></p>
  <?php endforeach; ?>
  <details class="import" id="import">
    <summary><?= $t('setup.import') ?></summary>
    <p class="muted small"><?= $t('setup.import_help') ?></p>
    <pre class="cmd"><?= $t('setup.import_cmd') ?></pre>
    <div class="field">
      <label for="import-file"><?= $t('setup.import_file') ?></label>
      <input id="import-file" type="file" accept=".json,application/json">
    </div>
    <div class="field">
      <label for="import-text"><?= $t('setup.import_paste') ?></label>
      <textarea id="import-text" rows="5" spellcheck="false" autocomplete="off"></textarea>
    </div>
    <p><button class="btn secondary" type="button" id="import-btn"<?php foreach (['ok', 'none', 'bad', 'name', 'pos'] as $k): ?> data-<?= $k ?>="<?= $t('import.' . $k) ?>"<?php endforeach; ?>><?= $t('setup.import_btn') ?></button>
      <span class="muted small" id="import-result" role="status"></span></p>
  </details>
  <form method="post" autocomplete="off" id="setup-form">
    <input type="hidden" name="csrf" value="<?= Web::e(Web::csrfToken()) ?>">
    <?php /* Username field for password managers: without it they take the last text field (longitude) as the user name. */ ?>
    <input type="text" name="username" value="admin" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>
    <div class="field">
      <label for="setup_code"><?= $t('setup.code') ?></label>
      <input id="setup_code" name="setup_code" required maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false"
        value="<?= Web::e((string) ($_POST['setup_code'] ?? '')) ?>" placeholder="ABCD-EFGH">
      <span class="help muted small"><?= $t('setup.code_help') ?></span>
    </div>
    <div class="field">
      <label for="station_name"><?= $t('setup.station_name') ?></label>
      <input id="station_name" name="station_name" required maxlength="48" autocomplete="off" value="<?= Web::e($values['station_name']) ?>" placeholder="<?= $t('setup.ph_name') ?>">
    </div>
    <div class="row">
      <div class="field">
        <label for="station_lat"><?= $t('setup.lat') ?></label>
        <input id="station_lat" name="station_lat" required inputmode="decimal" autocomplete="off" value="<?= Web::e($values['station_lat']) ?>" placeholder="<?= $t('setup.ph_lat') ?>">
      </div>
      <div class="field">
        <label for="station_lon"><?= $t('setup.lon') ?></label>
        <input id="station_lon" name="station_lon" required inputmode="decimal" autocomplete="off" value="<?= Web::e($values['station_lon']) ?>" placeholder="<?= $t('setup.ph_lon') ?>">
      </div>
    </div>
    <p class="help muted small"><?= $t('setup.position_help') ?></p>
    <div class="row">
      <div class="field">
        <label for="timezone"><?= $t('setup.timezone') ?></label>
        <select id="timezone" name="timezone" data-posted="<?= ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? '1' : '0' ?>">
          <?php foreach (Page::timezones() as $tz): ?>
            <option<?= $tz === $values['timezone'] ? ' selected' : '' ?>><?= Web::e($tz) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="lang"><?= $t('setup.lang') ?></label>
        <select id="lang" name="lang">
          <option value="auto"<?= $values['lang'] === 'auto' ? ' selected' : '' ?>><?= $t('setup.lang_auto') ?></option>
          <?php foreach (Page::languages() as $code => $name): ?>
          <option value="<?= Web::e($code) ?>"<?= $values['lang'] === $code ? ' selected' : '' ?>><?= Web::e($name) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <div class="row">
      <div class="field">
        <label for="password"><?= $t('setup.password') ?></label>
        <input id="password" name="password" type="password" required autocomplete="new-password">
      </div>
      <div class="field">
        <label for="password2"><?= $t('setup.password2') ?></label>
        <input id="password2" name="password2" type="password" required autocomplete="new-password">
      </div>
    </div>
    <p><button class="btn" type="submit"><?= $t('setup.submit') ?></button></p>
  </form>
</section>
<?php
Page::close(['assets/setup.js']);
