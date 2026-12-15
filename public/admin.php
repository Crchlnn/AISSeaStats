<?php
declare(strict_types=1);

/** Administration: health, settings, rules, zones, ingestion token, data management. */

require __DIR__ . '/../src/bootstrap.php';

\AISSeaStats\Web::privatePage(); // never on the public port (1.3.0)

use AISSeaStats\Alert;
use AISSeaStats\Cleanup;
use AISSeaStats\DataReset;
use AISSeaStats\Db;
use AISSeaStats\Debug;
use AISSeaStats\DebugLog;
use AISSeaStats\Destinations;
use AISSeaStats\Enrich;
use AISSeaStats\I18n;
use AISSeaStats\Ingest;
use AISSeaStats\Insights;
use AISSeaStats\LoginGuard;
use AISSeaStats\MqttPublisher;
use AISSeaStats\Notify;
use AISSeaStats\Outbox;
use AISSeaStats\Page;
use AISSeaStats\PortNames;
use AISSeaStats\Receiver;
use AISSeaStats\Rules;
use AISSeaStats\Settings;
use AISSeaStats\Update;
use AISSeaStats\Web;
use AISSeaStats\Worker;

use const AISSeaStats\VERSION;

try {
    Web::requireSetup();
} catch (Throwable $e) {
    http_response_code(503);
    exit('Database unavailable. Check that the "db" container is running.');
}
I18n::fromRequest(); // 1.3.1: the language picked in the menu, for the messages of the forms too
Web::session();
$t = static fn (string $k, array $v = []): string => Web::e(I18n::t($k, $v));
$flash = [];
$newToken = null;
$alertTest = null;
$alertDraft = null;
$mqttTest = null;
$rxTest = null;
$rxKind = '';
$mqttDraft = null;
$notifyTest = null;
$action = (string) ($_POST['action'] ?? '');

// ---------- Login / logout ----------
if ($action === 'login') {
    Web::checkCsrf();
    // 1.1.6: failed logins are counted per address and in total; past the limit, refused at once for a while.
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $wait = LoginGuard::lockedFor($ip, time());
    if ($wait > 0) {
        $flash[] = ['err', I18n::t('admin.login_locked', ['n' => (string) max(1, (int) ceil($wait / 60))])];
    } elseif (password_verify((string) ($_POST['password'] ?? ''), (string) Settings::get('admin_hash'))) {
        LoginGuard::succeeded($ip);
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        $_SESSION['admin_hash'] = substr((string) Settings::get('admin_hash'), -16);
        $_SESSION['seen'] = time();
        header('Location: admin.php');
        exit;
    } else {
        LoginGuard::failed($ip, time());
        $flash[] = ['err', I18n::t('admin.login_failed')];
    }
}
if ($action === 'logout') {
    Web::checkCsrf();
    $_SESSION = [];
    session_destroy();
    header('Location: index.php');
    exit;
}

if (!Web::isAdmin()) {
    Page::open(I18n::t('nav.admin'));
    foreach ($flash as [$k, $m]) {
        echo '<p class="notice ' . $k . '">' . Web::e($m) . '</p>';
    }
    echo '<section class="card"><h2>' . $t('admin.login') . '</h2><form method="post">'
        . '<input type="hidden" name="csrf" value="' . Web::e(Web::csrfToken()) . '"><input type="hidden" name="action" value="login">'
        . '<input type="text" name="username" value="admin" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>'
        . '<div class="field"><label for="password">' . $t('setup.password') . '</label>'
        . '<input id="password" name="password" type="password" required autocomplete="current-password" autofocus></div>'
        . '<p><button class="btn" type="submit">' . $t('admin.login_btn') . '</button></p>'
        . '<p class="muted small">' . $t('admin.lost_password') . '</p></form></section>';
    Page::close();
    exit;
}

// ---------- Debug capture download (JSON lines) ----------
if (isset($_GET['debug_export'])) {
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Content-Disposition: attachment; filename="aisseastats-debug-' . date('Ymd-His') . '.jsonl"');
    header('X-Content-Type-Options: nosniff');
    $st = Db::pdo()->query('SELECT raw FROM debug_msg ORDER BY id');
    while (($raw = $st->fetchColumn()) !== false) {
        echo $raw, "\n";
    }
    exit;
}

// ---------- Debug capture log files (written live to disk) ----------
if (isset($_GET['debug_log'])) {
    $p = DebugLog::path((string) $_GET['debug_log']);
    if ($p === null) {
        http_response_code(404);
        exit('Not found');
    }
    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . basename($p) . '"');
    header('Content-Length: ' . filesize($p));
    header('X-Content-Type-Options: nosniff');
    readfile($p);
    exit;
}

// ---------- Actions ----------
if ($action !== '' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Web::checkCsrf();
    try {
        switch ($action) {
            case 'settings':
                $name = trim((string) ($_POST['station_name'] ?? ''));
                $lat = filter_var(str_replace(',', '.', (string) ($_POST['station_lat'] ?? '')), FILTER_VALIDATE_FLOAT);
                $lon = filter_var(str_replace(',', '.', (string) ($_POST['station_lon'] ?? '')), FILTER_VALIDATE_FLOAT);
                $tz = (string) ($_POST['timezone'] ?? '');
                if ($name === '' || $lat === false || $lon === false || abs($lat) > 90 || abs($lon) > 180
                    || !in_array($tz, Page::timezones(), true)) {
                    throw new InvalidArgumentException(I18n::t('admin.invalid'));
                }
                $publicUrl = rtrim(trim((string) ($_POST['public_url'] ?? '')), '/');
                if ($publicUrl !== '' && (!Alert::validUrl($publicUrl) || strlen($publicUrl) > 200)) {
                    throw new InvalidArgumentException(I18n::t('admin.public_url_invalid'));
                }
                $tiles = trim((string) ($_POST['map_tiles'] ?? ''));
                if (!preg_match('~^https://[A-Za-z0-9.{}\-]+(:\d+)?/[^\s"\'<>]*\{z\}[^\s"\'<>]*$~', $tiles)) {
                    throw new InvalidArgumentException(I18n::t('admin.invalid_tiles'));
                }
                Settings::set('station_name', mb_substr($name, 0, 48));
                Settings::set('station_lat', round((float) $lat, 6));
                Settings::set('station_lon', round((float) $lon, 6));
                Settings::set('timezone', $tz);
                Settings::set('lang', I18n::code((string) ($_POST['lang'] ?? '')) ?? 'auto');
                Settings::set('max_range_nm', max(5, min(3000, (int) ($_POST['max_range_nm'] ?? 1500))));
                Settings::set('passage_gap_min', max(15, min(1440, (int) ($_POST['passage_gap_min'] ?? 120))));
                Settings::set('position_retention_days', max(1, min(365, (int) ($_POST['position_retention_days'] ?? 30))));
                Settings::set('enrich_enabled', isset($_POST['enrich_enabled']));
                Settings::set('public_position_round', isset($_POST['public_position_round']));
                Settings::set('station_roaming', isset($_POST['station_roaming']));
                $env = (string) ($_POST['station_env'] ?? 'auto');
                Settings::set('station_env', in_array($env, Cleanup::ENVIRONMENTS, true) ? $env : 'auto');
                $updateWas = Update::enabled();
                Settings::set('update_check', isset($_POST['update_check']));
                if (!$updateWas && Update::enabled()) {
                    Settings::set('update_info', null); // turned on: look at the next worker minute
                }
                Settings::set('map_tiles', $tiles);
                Settings::set('map_attribution', mb_substr(strip_tags((string) ($_POST['map_attribution'] ?? '')), 0, 200));
                Settings::set('public_url', $publicUrl);
                $flash[] = ['ok', I18n::t('admin.saved')];
                break;

            case 'rules':
                $r = Rules::defaults();
                foreach (['emergency', 'military', 'authority', 'yacht', 'hazmat', 'large', 'rare_flag'] as $k) {
                    $r[$k] = isset($_POST['rule_' . $k]);
                }
                $r['yacht_min_len'] = max(5, min(200, (int) ($_POST['yacht_min_len'] ?? 24)));
                $r['large_min_len'] = max(20, min(500, (int) ($_POST['large_min_len'] ?? 200)));
                $r['large_tows'] = isset($_POST['large_tows']);
                $r['rare_flag_max'] = max(1, min(50, (int) ($_POST['rare_flag_max'] ?? 3)));
                $r['rare_flag_min_fleet'] = max(0, min(100000, (int) ($_POST['rare_flag_min_fleet'] ?? 100)));
                $r['military_prefixes'] = split_list((string) ($_POST['military_prefixes'] ?? ''), '/^\d{3,9}$/');
                $r['watchlist'] = array_map(static fn ($s) => mb_substr($s, 0, 32), split_list((string) ($_POST['watchlist'] ?? ''), null));
                Settings::set('rules', $r);
                (new Worker())->updateTags(0);
                $flash[] = ['ok', I18n::t('admin.saved')];
                break;

            case 'zone_add':
                $zname = trim((string) ($_POST['zone_name'] ?? ''));
                $zlat = filter_var(str_replace(',', '.', (string) ($_POST['zone_lat'] ?? '')), FILTER_VALIDATE_FLOAT);
                $zlon = filter_var(str_replace(',', '.', (string) ($_POST['zone_lon'] ?? '')), FILTER_VALIDATE_FLOAT);
                $zr = filter_var(str_replace(',', '.', (string) ($_POST['zone_radius'] ?? '')), FILTER_VALIDATE_FLOAT);
                if ($zname === '' || mb_strlen($zname) > 48 || $zlat === false || $zlon === false || $zr === false || $zr <= 0 || $zr > 200
                    || in_array(strtoupper($zname), ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW', 'STATION'], true)) {
                    throw new InvalidArgumentException(I18n::t('admin.invalid_zone'));
                }
                Db::run('INSERT INTO zone (name, lat, lon, radius_nm) VALUES (?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE lat = VALUES(lat), lon = VALUES(lon), radius_nm = VALUES(radius_nm)',
                    [$zname, round((float) $zlat, 6), round((float) $zlon, 6), round((float) $zr, 2)]);
                Worker::reassignZones();
                $flash[] = ['ok', I18n::t('admin.zone_saved')];
                break;

            case 'zone_del':
                Db::run('DELETE FROM zone WHERE id = ?', [(int) ($_POST['zone_id'] ?? 0)]);
                Worker::reassignZones();
                $flash[] = ['ok', I18n::t('admin.zone_deleted')];
                break;

            case 'token':
                $newToken = Page::newToken();
                $flash[] = ['ok', I18n::t('admin.token_new')];
                break;

            case 'password':
                if (!password_verify((string) ($_POST['current'] ?? ''), (string) Settings::get('admin_hash'))) {
                    throw new InvalidArgumentException(I18n::t('admin.login_failed'));
                }
                $p = (string) ($_POST['new'] ?? '');
                if ($p === '') { // no minimum length (1.1.5), but not empty
                    throw new InvalidArgumentException(I18n::t('setup.err.password'));
                }
                if ($p !== (string) ($_POST['new2'] ?? '')) {
                    throw new InvalidArgumentException(I18n::t('setup.err.password_match'));
                }
                Settings::set('admin_hash', password_hash($p, PASSWORD_DEFAULT));
                session_regenerate_id(true);
                $_SESSION['admin_hash'] = substr((string) Settings::get('admin_hash'), -16);
                $flash[] = ['ok', I18n::t('admin.password_changed')];
                if (mb_strlen($p) < 8) { // 1.2.0: a warning only, the owner keeps the choice (no minimum since 1.1.5)
                    $flash[] = ['warn', I18n::t('admin.password_short')];
                }
                break;

            case 'delete_mmsi':
                $mmsi = (int) ($_POST['mmsi'] ?? 0);
                if ($mmsi < 1 || $mmsi > 999999999) {
                    throw new InvalidArgumentException(I18n::t('admin.invalid'));
                }
                // 1.2.2: every trace, range records included (a corrupt position no longer stays as a record).
                $flash[] = DataReset::vessel($mmsi) ? ['ok', I18n::t('admin.mmsi_deleted', ['m' => $mmsi])]
                    : ['err', I18n::t('admin.mmsi_unknown', ['m' => $mmsi])];
                break;

            case 'dest_aliases':
                $rows = Destinations::parseForm((array) ($_POST['dest_from'] ?? []), (array) ($_POST['dest_to'] ?? []));
                Settings::set('dest_aliases', $rows);
                $flash[] = ['ok', I18n::t('admin.dest_saved', ['n' => count($rows)])];
                break;

            case 'ports_import':
                @set_time_limit(180);
                try {
                    $n = PortNames::import();
                } catch (RuntimeException $e) {
                    throw new InvalidArgumentException(I18n::t('admin.ports_failed', ['e' => $e->getMessage()]));
                }
                $flash[] = ['ok', I18n::t('admin.ports_done', ['n' => I18n::num($n, 0)])];
                break;

            case 'ports_clear':
                PortNames::clear();
                $flash[] = ['ok', I18n::t('admin.ports_cleared')];
                break;

            case 'photo_upload':
                $mmsi = (int) ($_POST['photo_mmsi'] ?? 0);
                if ($mmsi < 1 || $mmsi > 999999999) {
                    throw new InvalidArgumentException(I18n::t('admin.invalid'));
                }
                $f = $_FILES['photo'] ?? null;
                if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
                    throw new InvalidArgumentException(I18n::t('admin.photo_err_upload'));
                }
                if ((int) $f['size'] > 3 * 1024 * 1024) {
                    throw new InvalidArgumentException(I18n::t('admin.photo_err_size'));
                }
                $info = @getimagesize((string) $f['tmp_name']);
                $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';
                if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || $info[0] < 16 || $info[1] < 16 || $info[0] > 12000 || $info[1] > 12000) {
                    throw new InvalidArgumentException(I18n::t('admin.photo_err_type'));
                }
                // 1.2.2: a quota, so that photos cannot fill the database (and its backups) without limit.
                $used = Db::one('SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(data)), 0) AS bytes FROM vessel_photo WHERE mmsi <> ?', [$mmsi]);
                if ((int) $used['n'] >= Enrich::PHOTO_MAX_COUNT || (int) $used['bytes'] + (int) $f['size'] > Enrich::PHOTO_MAX_BYTES) {
                    throw new InvalidArgumentException(I18n::t('admin.photo_err_quota', ['n' => Enrich::PHOTO_MAX_COUNT,
                        'mb' => intdiv(Enrich::PHOTO_MAX_BYTES, 1048576)]));
                }
                $credit = trim(strip_tags((string) ($_POST['photo_credit'] ?? '')));
                Db::run('REPLACE INTO vessel_photo (mmsi, mime, width, height, data, credit, uploaded_at) VALUES (?, ?, ?, ?, ?, ?, ?)', [
                    $mmsi, $mime, min(65535, (int) $info[0]), min(65535, (int) $info[1]), (string) file_get_contents((string) $f['tmp_name']),
                    $credit !== '' ? mb_substr($credit, 0, 255) : null, time(),
                ]);
                $flash[] = ['ok', I18n::t('admin.photo_saved', ['m' => $mmsi])];
                break;

            case 'photo_delete':
                Db::run('DELETE FROM vessel_photo WHERE mmsi = ?', [(int) ($_POST['photo_mmsi'] ?? 0)]);
                $flash[] = ['ok', I18n::t('admin.photo_deleted')];
                break;

            case 'alerts':
                try {
                    $cfg = Alert::fromForm($_POST, Alert::config(), I18n::lang());
                } catch (InvalidArgumentException $e) {
                    // Show the form again with what was typed (secrets excepted), not the saved values.
                    $saved = Alert::config();
                    $alertDraft = Alert::fromForm($_POST, $saved, I18n::lang(), false);
                    $alertDraft['ntfy']['token'] = $saved['ntfy']['token'];
                    $alertDraft['telegram']['token'] = $saved['telegram']['token'];
                    $alertDraft['email']['pass'] = $saved['email']['pass'];
                    throw new InvalidArgumentException(I18n::t('admin.alert_invalid', ['f' => I18n::t('admin.alert_f_' . $e->getMessage())]));
                }
                Settings::set('alerts', $cfg);
                if (isset($_POST['test'])) {
                    $alertTest = Alert::configured($cfg) === [] ? [] : Alert::test();
                } else {
                    $flash[] = ['ok', I18n::t('admin.alert_saved')];
                }
                break;

            case 'receiver':
                try {
                    $rc = Receiver::fromForm($_POST);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException(I18n::t('admin.rx_invalid', ['f' => I18n::t('admin.rx_f_' . $e->getMessage())]));
                }
                Settings::set('receiver', $rc);
                if ($rc['url'] === '') {
                    Settings::set('receiver_health', null);
                    $flash[] = ['ok', I18n::t('admin.alert_saved')];
                } else {
                    // Saved and read at once, so that the admin sees whether AIS-catcher answers.
                    $snap = Receiver::poll(time(), $rc);
                    $rxTest = ($snap['error'] ?? null) === null ? '' : (string) $snap['error'];
                    $rxKind = (string) ($snap['error_kind'] ?? '');
                }
                break;

            case 'mqtt':
                try {
                    $mc = MqttPublisher::fromForm($_POST, MqttPublisher::config());
                } catch (InvalidArgumentException $e) {
                    $mqttDraft = array_merge(MqttPublisher::config(), array_intersect_key([
                        'enabled' => isset($_POST['mqtt_enabled']), 'host' => (string) ($_POST['mqtt_host'] ?? ''),
                        'port' => (int) ($_POST['mqtt_port'] ?? 1883), 'tls' => isset($_POST['mqtt_tls']), 'tls_verify' => isset($_POST['mqtt_tls_verify']),
                        'user' => (string) ($_POST['mqtt_user'] ?? ''), 'prefix' => (string) ($_POST['mqtt_prefix'] ?? ''),
                        'discovery' => isset($_POST['mqtt_discovery']), 'discovery_prefix' => (string) ($_POST['mqtt_discovery_prefix'] ?? ''),
                        'expire_after' => (int) ($_POST['mqtt_expire'] ?? MqttPublisher::EXPIRE_DEFAULT_S),
                    ], MqttPublisher::defaults()));
                    throw new InvalidArgumentException(I18n::t('admin.alert_invalid', ['f' => I18n::t('admin.mqtt_f_' . $e->getMessage())]));
                }
                Settings::set('mqtt', $mc);
                if (isset($_POST['test'])) {
                    $mqttTest = $mc['host'] === '' ? I18n::t('admin.mqtt_no_host') : (MqttPublisher::test($mc) ?? '');
                } else {
                    $flash[] = ['ok', I18n::t('admin.alert_saved')];
                }
                break;

            case 'notify':
                try {
                    $nc = Notify::fromForm($_POST);
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException(I18n::t('admin.notify_bad_time'));
                }
                Settings::set('notify', $nc);
                if (isset($_POST['test_summary'])) {
                    $tz = Settings::timezone();
                    $local = (new DateTimeImmutable('now', $tz));
                    $notifyTest = Notify::sendSummary(Alert::config(), 'daily', $local->setTime(0, 0), $local, time());
                } else {
                    $flash[] = ['ok', I18n::t('admin.alert_saved')];
                }
                break;

            case 'debug_start':
                $list = Debug::parseMmsi((string) ($_POST['debug_mmsi'] ?? ''));
                if (trim((string) ($_POST['debug_mmsi'] ?? '')) !== '' && $list === []) {
                    throw new InvalidArgumentException(I18n::t('admin.debug_bad_mmsi'));
                }
                Debug::start($list, (int) ($_POST['debug_hours'] ?? 1), time());
                $flash[] = ['ok', I18n::t('admin.debug_started')];
                break;

            case 'debug_stop':
                Debug::stop();
                $flash[] = ['ok', I18n::t('admin.debug_stopped')];
                break;

            case 'debug_clear':
                Debug::clear();
                $flash[] = ['ok', I18n::t('admin.debug_cleared')];
                break;

            case 'debug_log_delete':
                DebugLog::delete((string) ($_POST['file'] ?? ''));
                $flash[] = ['ok', I18n::t('admin.debuglog_deleted')];
                break;

            case 'cleanup':
                // 1.3.4: what the admin picked in the data analysis; Cleanup::apply() runs the analysis again.
                $pick = ['spikes' => isset($_POST['spikes']), 'ghosts' => isset($_POST['ghosts']),
                    'include_named' => isset($_POST['include_named']),
                    'exclude' => array_map('intval', array_filter((array) ($_POST['exclude'] ?? []), 'is_numeric'))];
                if (isset($_POST['far_on']) && is_numeric($_POST['far'] ?? null) && (float) $_POST['far'] > 0) {
                    $pick['far'] = (float) $_POST['far'];
                }
                $done = Cleanup::apply($pick, time());
                $flash[] = ['ok', I18n::t('admin.cl_done', ['s' => I18n::num($done['spikes']), 'f' => I18n::num($done['far']),
                    'g' => I18n::num($done['ghosts']), 'x' => I18n::num($done['excluded'])])];
                break;

            case 'ban_add':
                $mmsi = (int) ($_POST['mmsi'] ?? 0);
                if ($mmsi < 1 || $mmsi > 999999999) {
                    throw new InvalidArgumentException(I18n::t('admin.invalid'));
                }
                Cleanup::ban($mmsi, (string) ($_POST['note'] ?? ''), isset($_POST['purge']), time());
                $flash[] = ['ok', I18n::t(isset($_POST['purge']) ? 'admin.ban_added_purged' : 'admin.ban_added', ['m' => $mmsi])];
                break;

            case 'ban_remove':
                $mmsi = (int) ($_POST['mmsi'] ?? 0);
                $flash[] = Cleanup::unban($mmsi) ? ['ok', I18n::t('admin.ban_removed', ['m' => $mmsi])] : ['err', I18n::t('admin.invalid')];
                break;

            case 'density_far':
                $far = DataReset::farCells(true);
                $flash[] = ['ok', I18n::t('admin.far_done', ['n' => I18n::num($far['cells'])])];
                break;

            case 'reset_data':
                if (($_POST['confirm'] ?? '') !== 'RESET') {
                    throw new InvalidArgumentException(I18n::t('admin.reset_confirm_needed'));
                }
                DataReset::all();
                $flash[] = ['ok', I18n::t('admin.reset_done')];
                break;
        }
    } catch (InvalidArgumentException $e) {
        $flash[] = ['err', $e->getMessage()];
    } catch (Throwable $e) {
        error_log('[aisseastats] admin ' . $action . ': ' . $e->getMessage());
        $flash[] = ['err', I18n::t('admin.error')];
    }
    Settings::flush();
}

/** @return array<int, string> */
function split_list(string $s, ?string $pattern): array
{
    $out = [];
    foreach (preg_split('/[\s,;]+/', $s) ?: [] as $item) {
        $item = trim($item);
        if ($item !== '' && ($pattern === null || preg_match($pattern, $item))) {
            $out[] = $item;
        }
    }
    return array_values(array_unique($out));
}

// ---------- Health ----------
$now = time();
$lastBatch = Db::one('SELECT ts, station, error FROM ingest_log ORDER BY id DESC LIMIT 1');
$hour = Db::one('SELECT COUNT(*) batches, COALESCE(SUM(msgs), 0) msgs, COALESCE(SUM(error IS NOT NULL), 0) errors, COALESCE(AVG(ms), 0) ms
                 FROM ingest_log WHERE ts >= ?', [$now - 3600]);
$lastError = Db::one('SELECT ts, error FROM ingest_log WHERE error IS NOT NULL ORDER BY id DESC LIMIT 1');
// 1.2.2: messages and positions left out in the last hour, by reason.
$rejectedHour = [];
foreach (Db::all('SELECT rejected FROM ingest_log WHERE ts >= ? AND rejected IS NOT NULL', [$now - 3600]) as $r) {
    foreach (explode(',', (string) $r['rejected']) as $part) {
        [$why, $n] = array_pad(explode(':', $part, 2), 2, '0');
        if (in_array($why, Ingest::REJECT_REASONS, true)) {
            $rejectedHour[$why] = ($rejectedHour[$why] ?? 0) + (int) $n;
        }
    }
}
// Refused posts (wrong or missing token) are kept apart since 1.1.6: show whichever is the most recent.
$rejected = Settings::get('ingest_rejected');
if (is_array($rejected) && (int) ($rejected['ts'] ?? 0) > (int) ($lastError['ts'] ?? 0)) {
    $lastError = ['ts' => (int) $rejected['ts'], 'error' => (string) ($rejected['error'] ?? '')];
}
$heartbeat = (int) Settings::get('worker_heartbeat');
$dbSize = (int) Db::value('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()');
// MariaDB's redo log has a fixed size (96 MB by default) and explains most of the Docker volume's size.
$redoLog = (int) (Db::value('SELECT @@innodb_log_file_size') ?? 0);
$mb = static fn (int $bytes): string => I18n::t('unit.mb', ['n' => I18n::num($bytes / 1048576, $bytes < 10485760 ? 1 : 0)]);
$counts = Db::one("SELECT (SELECT COUNT(*) FROM position) positions, (SELECT COUNT(*) FROM passage) passages");
// 1.2.1: the same vessel count as the public page; base stations and aids to navigation apart, detailed in a dialog.
$tx = Insights::transmitters();
$zones = Db::all('SELECT * FROM zone ORDER BY name');
$destDict = Destinations::dictionary();
$destMap = Destinations::map($destDict);
[$dkeySql, $dkeyParams] = Destinations::sql($destMap);
$destSeen = Db::all("SELECT " . Destinations::RAW_KEY . " AS rk, {$dkeySql} AS ck,
        SUBSTRING_INDEX(GROUP_CONCAT(DISTINCT UPPER(TRIM(destination)) ORDER BY UPPER(TRIM(destination)) SEPARATOR '|'), '|', 6) AS variants,
        COUNT(*) AS vessels
    FROM vessel WHERE last_seen >= ? AND destination IS NOT NULL AND destination <> ''
    GROUP BY rk, ck ORDER BY vessels DESC LIMIT 40", array_merge($dkeyParams, [$now - 90 * 86400]));
$photos = Db::all('SELECT p.mmsi, p.credit, p.uploaded_at, p.width, p.height, LENGTH(p.data) AS bytes, v.name
                   FROM vessel_photo p LEFT JOIN vessel v ON v.mmsi = p.mmsi ORDER BY p.uploaded_at DESC LIMIT 200');
$photoMmsi = preg_match('/^\d{1,9}$/', (string) ($_GET['photo_mmsi'] ?? '')) ? (string) $_GET['photo_mmsi'] : '';
$s = Settings::all();
$s['lang'] = I18n::code((string) $s['lang']) ?? 'auto'; // "fr" saved before 1.3.1 is "fr-FR"
$ac = $alertDraft ?? Alert::config();
$mc = $mqttDraft ?? MqttPublisher::config();
$ms = Settings::get('mqtt_status');
$nc = Notify::config();
$nlog = Notify::log();
$readyCh = Notify::channels('test', $ac);
$r = (array) $s['rules'];
$ago = static function (?int $ts) use ($now): string {
    if (!$ts) {
        return '–';
    }
    $d = $now - $ts;
    return $d < 120 ? I18n::t('time.seconds', ['n' => $d]) : ($d < 7200 ? I18n::t('time.minutes', ['n' => intdiv($d, 60)])
        : ($d < 172800 ? I18n::t('time.hours', ['n' => intdiv($d, 3600)]) : I18n::t('time.days', ['n' => intdiv($d, 86400)])));
};
$csrf = Web::e(Web::csrfToken());
$form = static fn (string $action): string => '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="action" value="' . $action . '">';
// 1.3.4: an admin address that keeps the language picked in the menu.
$adminUrl = static function (array $q = []): string {
    $lang = isset($_GET['lang']) && is_string($_GET['lang']) ? I18n::code($_GET['lang']) : null;
    $q = $q + ($lang !== null ? ['lang' => $lang] : []);
    return 'admin.php' . ($q !== [] ? '?' . http_build_query($q) : '');
};
// 1.3.4: the data analysis, read only, shown in a dialog when asked for (Admin → Data).
$analysis = null;
if (isset($_GET['analyse'])) {
    $farAsked = isset($_GET['far']) && is_numeric($_GET['far']) && (float) $_GET['far'] > 0 ? (float) $_GET['far'] : null;
    $analysis = Cleanup::analyse(time(), $farAsked, isset($_GET['named']));
}

Page::open(I18n::t('nav.admin'), true);
// Messages of the alerts, MQTT, notifications and debug forms are shown in their own card (the form returns there).
$alertFlash = $action === 'alerts' ? $flash : [];
$mqttFlash = $action === 'mqtt' ? $flash : [];
$notifyFlash = $action === 'notify' ? $flash : [];
$debugFlash = str_starts_with($action, 'debug_') ? $flash : [];
// 1.3.1: the other forms also return to their card (admin.js); their messages are moved into it there.
echo '<div id="flash">';
foreach (in_array($action, ['alerts', 'mqtt', 'notify'], true) || str_starts_with($action, 'debug_') ? [] : $flash as [$k, $m]) {
    echo '<p class="notice ' . $k . '">' . Web::e($m) . '</p>';
}
echo '</div>';
?>
<section class="card" id="health">
  <div class="card-head">
    <h2><?= $t('admin.health') ?></h2>
    <form method="post"><?= $form('logout') ?><button class="btn secondary" type="submit"><?= $t('admin.logout') ?></button></form>
  </div>
  <?php if (($newVersion = Update::available()) !== null): ?>
    <p class="notice warn"><?= $t('admin.update_available', ['v' => $newVersion, 'c' => VERSION]) ?>
      <a href="<?= Web::e(Update::RELEASES) ?>" rel="noopener"><?= $t('admin.update_whatsnew') ?></a><br>
      <code>docker compose pull &amp;&amp; docker compose up -d</code></p>
  <?php endif; ?>
  <div class="health">
    <div><?= $t('admin.last_batch') ?><b><?= Web::e($lastBatch ? $ago((int) $lastBatch['ts']) : I18n::t('admin.never')) ?></b></div>
    <div><?= $t('admin.batches_hour') ?><b><?= (int) $hour['batches'] ?></b></div>
    <div><?= $t('admin.msgs_hour') ?><b><?= I18n::num((int) $hour['msgs'], 0) ?></b></div>
    <div><?= $t('admin.avg_ms') ?><b><?= (int) $hour['ms'] ?> ms</b></div>
    <div><?= $t('admin.worker') ?><b><?= Web::e($heartbeat ? $ago($heartbeat) : I18n::t('admin.never')) ?></b></div>
    <div><?= $t('admin.db_size') ?><b><?= Web::e($mb($dbSize)) ?></b></div>
    <div><button type="button" class="health-btn" data-open="tx-dialog" aria-haspopup="dialog"><?= $t('admin.vessels') ?><b><?= I18n::num($tx['vessels'], 0) ?></b>
      <?php if ($tx['infra'] > 0): ?><span class="sub"><?= $t('admin.tx_plus', ['n' => I18n::num($tx['infra'], 0)]) ?></span><?php endif; ?></button></div>
    <div><?= $t('admin.positions') ?><b><?= I18n::num((int) $counts['positions'], 0) ?></b></div>
  </div>
  <p class="muted small"><?= $t('admin.db_size_help', ['log' => $mb($redoLog)]) ?></p>
  <?php if ($heartbeat && $now - $heartbeat > 300): ?>
    <p class="notice err"><?= $t('admin.worker_down') ?></p>
  <?php endif; ?>
  <?php if ($rejectedHour): ?>
    <p class="muted small"><?= $t('admin.rejected_hour') ?>
      <?= Web::e(implode(' · ', array_map(static fn (string $why, int $n): string => I18n::t('admin.reject.' . $why, ['n' => I18n::num($n, 0)]), array_keys($rejectedHour), $rejectedHour))) ?></p>
  <?php endif; ?>
  <?php if ($lastError): ?>
    <p class="muted small"><?= $t('admin.last_error', ['a' => $ago((int) $lastError['ts'])]) ?> <code><?= Web::e($lastError['error']) ?></code></p>
  <?php endif; ?>
</section>

<section class="card" id="ingest">
  <h2><?= $t('admin.ingest') ?></h2>
  <?php if ($newToken !== null): ?>
    <p class="notice ok"><?= $t('setup.done.token_once') ?></p>
    <?= Page::aiscatcherHelp($newToken) ?>
  <?php else: ?>
    <p class="muted"><?= $t('admin.ingest_help') ?></p>
    <details><summary><?= $t('http.show_help') ?></summary><?= Page::aiscatcherHelp(I18n::t('admin.token_placeholder')) ?></details>
  <?php endif; ?>
  <form method="post" class="confirm" data-confirm="<?= $t('admin.token_confirm') ?>"><?= $form('token') ?>
    <button class="btn secondary" type="submit"><?= $t('admin.token_btn') ?></button></form>
</section>

<section class="card" id="station">
  <h2><?= $t('admin.station') ?></h2>
  <form method="post"><?= $form('settings') ?>
    <div class="field"><label for="station_name"><?= $t('setup.station_name') ?></label>
      <input id="station_name" name="station_name" required maxlength="48" value="<?= Web::e($s['station_name']) ?>"></div>
    <div class="row">
      <div class="field"><label for="station_lat"><?= $t('setup.lat') ?></label>
        <input id="station_lat" name="station_lat" required value="<?= Web::e($s['station_lat']) ?>"></div>
      <div class="field"><label for="station_lon"><?= $t('setup.lon') ?></label>
        <input id="station_lon" name="station_lon" required value="<?= Web::e($s['station_lon']) ?>"></div>
    </div>
    <label class="check"><input type="checkbox" name="public_position_round"<?= $s['public_position_round'] ? ' checked' : '' ?>> <?= $t('admin.position_round') ?></label>
    <p class="help muted small"><?= $t('admin.position_round_help') ?></p>
    <label class="check"><input type="checkbox" name="station_roaming"<?= Settings::get('station_roaming') ? ' checked' : '' ?>> <?= $t('admin.roaming') ?></label>
    <p class="help muted small"><?= $t('admin.roaming_help') ?></p>
    <div class="field"><label for="station_env"><?= $t('admin.env') ?></label>
      <select id="station_env" name="station_env">
        <option value="auto"<?= !in_array(Settings::get('station_env'), Cleanup::ENVIRONMENTS, true) ? ' selected' : '' ?>><?= $t('admin.env_auto', ['e' => I18n::t('admin.env_' . Cleanup::suggestEnvironment())]) ?></option>
        <?php foreach (Cleanup::ENVIRONMENTS as $e): ?><option value="<?= $e ?>"<?= Settings::get('station_env') === $e ? ' selected' : '' ?>><?= $t('admin.env_' . $e) ?></option><?php endforeach; ?>
      </select>
      <span class="help"><?= $t('admin.env_help') ?></span></div>
    <label class="check"><input type="checkbox" name="update_check"<?= Update::enabled() ? ' checked' : '' ?>> <?= $t('admin.update_check') ?></label>
    <p class="help muted small"><?= $t('admin.update_check_help') ?></p>
    <div class="row">
      <div class="field"><label for="timezone"><?= $t('setup.timezone') ?></label>
        <select id="timezone" name="timezone"><?php foreach (Page::timezones() as $tz): ?>
          <option<?= $tz === $s['timezone'] ? ' selected' : '' ?>><?= Web::e($tz) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="lang"><?= $t('setup.lang') ?></label>
        <select id="lang" name="lang">
          <option value="auto"<?= $s['lang'] === 'auto' ? ' selected' : '' ?>><?= $t('setup.lang_auto') ?></option>
          <?php foreach (Page::languages() as $code => $name): ?>
          <option value="<?= Web::e($code) ?>"<?= $s['lang'] === $code ? ' selected' : '' ?>><?= Web::e($name) ?></option>
          <?php endforeach; ?>
        </select></div>
    </div>
    <div class="row">
      <div class="field"><label for="max_range_nm"><?= $t('admin.max_range') ?></label>
        <input id="max_range_nm" name="max_range_nm" type="number" min="5" max="3000" value="<?= (int) $s['max_range_nm'] ?>">
        <span class="help"><?= $t('admin.max_range_help') ?></span></div>
      <div class="field"><label for="passage_gap_min"><?= $t('admin.gap') ?></label>
        <input id="passage_gap_min" name="passage_gap_min" type="number" min="15" max="1440" value="<?= (int) $s['passage_gap_min'] ?>">
        <span class="help"><?= $t('admin.gap_help') ?></span></div>
      <div class="field"><label for="position_retention_days"><?= $t('admin.retention') ?></label>
        <input id="position_retention_days" name="position_retention_days" type="number" min="1" max="365" value="<?= (int) $s['position_retention_days'] ?>">
        <span class="help"><?= $t('admin.retention_help') ?></span></div>
    </div>
    <label class="check"><input type="checkbox" name="enrich_enabled"<?= $s['enrich_enabled'] ? ' checked' : '' ?>> <?= $t('admin.enrich') ?></label>
    <div class="field"><label for="public_url"><?= $t('admin.public_url') ?></label>
      <input id="public_url" name="public_url" type="url" maxlength="200" value="<?= Web::e((string) $s['public_url']) ?>" placeholder="https://ais.example.org">
      <span class="help"><?= $t('admin.public_url_help') ?></span></div>
    <div class="field"><label for="map_tiles"><?= $t('admin.tiles') ?></label>
      <input id="map_tiles" name="map_tiles" value="<?= Web::e($s['map_tiles']) ?>"></div>
    <div class="field"><label for="map_attribution"><?= $t('admin.attribution') ?></label>
      <input id="map_attribution" name="map_attribution" value="<?= Web::e($s['map_attribution']) ?>"></div>
    <p><button class="btn" type="submit"><?= $t('admin.save') ?></button></p>
  </form>
</section>

<?php
$rxCfg = Receiver::config();
$rxSnap = Settings::get('receiver_health');
$rxInfo = Settings::get('receiver_info');
?>
<section class="card" id="receiver">
  <h2><?= $t('admin.rx') ?></h2>
  <?php if (is_array($rxInfo)): ?>
    <p class="small"><?= Web::e(implode(' · ', array_filter([
        $rxInfo['receiver_description'] ?? null, isset($rxInfo['receiver_engine']) ? I18n::t('hx.engine', ['e' => $rxInfo['receiver_engine']]) : null,
        trim(($rxInfo['device_vendor'] ?? '') . ' ' . ($rxInfo['device_product'] ?? '')) ?: null,
        isset($rxInfo['device_serial']) ? 'S/N ' . $rxInfo['device_serial'] : null, $rxInfo['device_setting'] ?? null,
    ]))) ?></p>
  <?php endif; ?>
  <p class="muted small"><?= $t('admin.rx_help') ?></p>
  <?php
  // 1.3.1: the cause in the admin's language, with what AIS-catcher answered underneath.
  $rxErr = $rxTest ?? (is_array($rxSnap) && ($rxSnap['error'] ?? null) !== null && $rxCfg['url'] !== '' ? (string) $rxSnap['error'] : null);
  $rxErrKind = $rxTest !== null ? $rxKind : (string) (is_array($rxSnap) ? ($rxSnap['error_kind'] ?? '') : '');
  ?>
  <?php if ($rxErr === ''): ?>
    <p class="notice ok"><?= $t('admin.rx_ok') ?></p>
  <?php elseif ($rxErr !== null): ?>
    <div class="notice err"><?php if (in_array($rxErrKind, ['key_needed', 'key_refused', 'no_api', 'unreachable', 'not_health'], true)): ?>
      <p><?= $t('admin.rx_e_' . $rxErrKind) ?></p><p class="small muted"><?= Web::e($rxErr) ?></p>
    <?php else: ?><?= Web::e($rxErr) ?><?php endif; ?></div>
  <?php endif; ?>
  <form method="post"><?= $form('receiver') ?>
    <div class="row">
      <div class="field"><label for="rx_url"><?= $t('admin.rx_url') ?></label>
        <input id="rx_url" name="rx_url" type="url" maxlength="200" value="<?= Web::e($rxCfg['url']) ?>" placeholder="http://192.168.1.20:8100">
        <span class="help"><?= $t('admin.rx_url_help') ?></span></div>
      <div class="field"><label for="rx_key"><?= $t('admin.rx_key') ?></label>
        <input id="rx_key" name="rx_key" type="password" maxlength="200" autocomplete="off" placeholder="<?= $rxCfg['key'] !== '' ? $t('admin.alert_secret_set') : '' ?>">
        <?php if ($rxCfg['key'] !== ''): ?><label class="check small"><input type="checkbox" name="rx_key_clear"> <?= $t('admin.alert_clear') ?></label><?php endif; ?>
        <span class="help"><?= $t('admin.rx_key_help') ?></span></div>
      <div class="field"><label for="rx_station"><?= $t('admin.rx_station') ?></label>
        <input id="rx_station" name="rx_station" type="number" min="0" max="99" value="<?= (int) $rxCfg['station'] ?>">
        <span class="help"><?= $t('admin.rx_station_help') ?></span></div>
    </div>
    <p><button class="btn" type="submit"><?= $t('admin.rx_save') ?></button></p>
  </form>
</section>

<section class="card" id="alerts">
  <h2><?= $t('admin.alerts') ?></h2>
  <p class="muted small"><?= $t('admin.alerts_help') ?></p>
  <?php foreach ($alertFlash as [$k, $m]): ?><p class="notice <?= $k ?>"><?= Web::e($m) ?></p><?php endforeach; ?>
  <?php if ($alertTest !== null): ?>
    <?php if ($alertTest === []): ?><p class="notice err"><?= $t('admin.alert_none') ?></p><?php endif; ?>
    <?php foreach ($alertTest as $ch => $err): ?>
      <p class="notice <?= $err === null ? 'ok' : 'err' ?>"><b><?= $t('admin.alert_ch_' . $ch) ?></b> : <?= $err === null ? $t('admin.alert_test_ok') : Web::e($err) ?></p>
    <?php endforeach; ?>
  <?php endif; ?>
  <?php
    $as = Alert::state();
    $asLast = Alert::lastMessage();
  ?>
  <p class="small">
    <?php if (!$ac['enabled']): ?><?= $t('admin.alert_state_off') ?>
    <?php elseif ($as['down']): ?><span class="dot critical"></span><?= $t('admin.alert_state_down', ['a' => $ago((int) $as['alerted'])]) ?>
    <?php else: ?><span class="dot good"></span><?= $t('admin.alert_state_ok', ['c' => implode(', ', array_map(static fn ($c) => I18n::t('admin.alert_ch_' . $c), Alert::configured($ac))) ?: '–']) ?>
    <?php endif; ?>
    <?php if ($as['last_ts']): ?> · <?= $t('admin.alert_last_' . ($as['last_event'] === 'up' ? 'up' : 'down'), ['a' => $ago((int) $as['last_ts'])]) ?>
      <?php foreach ((array) $as['results'] as $ch => $err): if ($err !== null): ?> · <span class="err-text"><?= $t('admin.alert_ch_' . $ch) ?> : <?= Web::e($err) ?></span><?php endif; endforeach; ?>
    <?php endif; ?>
  </p>
  <form method="post" action="admin.php#alerts" autocomplete="off"><?= $form('alerts') ?>
    <label class="check"><input type="checkbox" name="alert_enabled"<?= $ac['enabled'] ? ' checked' : '' ?>> <?= $t('admin.alert_enabled') ?></label>
    <div class="row">
      <div class="field"><label for="alert_after_min"><?= $t('admin.alert_after') ?></label>
        <input id="alert_after_min" name="alert_after_min" type="number" min="5" max="1440" value="<?= (int) $ac['after_min'] ?>"></div>
    </div>

    <fieldset class="alert-ch"><legend>ntfy</legend>
      <p class="help"><?= $t('admin.alert_ntfy_help') ?></p>
      <div class="row">
        <div class="field"><label for="ntfy_url"><?= $t('admin.alert_server') ?></label>
          <input id="ntfy_url" name="ntfy_url" value="<?= Web::e($ac['ntfy']['url']) ?>" placeholder="https://ntfy.sh"></div>
        <div class="field"><label for="ntfy_topic"><?= $t('admin.alert_topic') ?></label>
          <input id="ntfy_topic" name="ntfy_topic" maxlength="64" value="<?= Web::e($ac['ntfy']['topic']) ?>" placeholder="aisseastats-<?= bin2hex(random_bytes(5)) ?>"></div>
        <div class="field"><label for="ntfy_token"><?= $t('admin.alert_ntfy_token') ?></label>
          <input id="ntfy_token" name="ntfy_token" type="password" autocomplete="new-password" placeholder="<?= $ac['ntfy']['token'] !== '' ? $t('admin.alert_secret_set') : $t('admin.alert_optional') ?>">
          <?php if ($ac['ntfy']['token'] !== ''): ?><label class="check small"><input type="checkbox" name="ntfy_token_clear"> <?= $t('admin.alert_clear') ?></label><?php endif; ?></div>
      </div>
    </fieldset>

    <fieldset class="alert-ch"><legend>Telegram</legend>
      <p class="help"><?= $t('admin.alert_telegram_help') ?></p>
      <div class="row">
        <div class="field"><label for="telegram_token"><?= $t('admin.alert_bot_token') ?></label>
          <input id="telegram_token" name="telegram_token" type="password" autocomplete="new-password" placeholder="<?= $ac['telegram']['token'] !== '' ? $t('admin.alert_secret_set') : '123456789:AA…' ?>">
          <?php if ($ac['telegram']['token'] !== ''): ?><label class="check small"><input type="checkbox" name="telegram_token_clear"> <?= $t('admin.alert_clear') ?></label><?php endif; ?></div>
        <div class="field"><label for="telegram_chat"><?= $t('admin.alert_chat_id') ?></label>
          <input id="telegram_chat" name="telegram_chat" maxlength="64" value="<?= Web::e($ac['telegram']['chat']) ?>" placeholder="123456789"></div>
      </div>
    </fieldset>

    <fieldset class="alert-ch"><legend><?= $t('admin.alert_ch_webhook') ?></legend>
      <p class="help"><?= $t('admin.alert_webhook_help') ?></p>
      <div class="field"><label for="webhook_url"><?= $t('admin.alert_url') ?></label>
        <input id="webhook_url" name="webhook_url" maxlength="500" value="<?= Web::e($ac['webhook']['url']) ?>" placeholder="https://…"></div>
    </fieldset>

    <fieldset class="alert-ch"><legend><?= $t('admin.alert_ch_email') ?></legend>
      <p class="help"><?= $t('admin.alert_email_help') ?></p>
      <div class="row">
        <div class="field"><label for="smtp_host"><?= $t('admin.alert_smtp_host') ?></label>
          <input id="smtp_host" name="smtp_host" maxlength="120" value="<?= Web::e($ac['email']['host']) ?>" placeholder="smtp.example.com"></div>
        <div class="field"><label for="smtp_port"><?= $t('admin.alert_smtp_port') ?></label>
          <input id="smtp_port" name="smtp_port" type="number" min="1" max="65535" value="<?= (int) $ac['email']['port'] ?>"></div>
        <div class="field"><label for="smtp_security"><?= $t('admin.alert_smtp_security') ?></label>
          <select id="smtp_security" name="smtp_security">
            <?php foreach (['starttls' => 'STARTTLS (587)', 'ssl' => 'SSL/TLS (465)', 'none' => I18n::t('admin.alert_smtp_none')] as $k => $lbl): ?>
              <option value="<?= $k ?>"<?= $ac['email']['security'] === $k ? ' selected' : '' ?>><?= Web::e($lbl) ?></option>
            <?php endforeach; ?>
          </select></div>
      </div>
      <div class="row">
        <div class="field"><label for="smtp_user"><?= $t('admin.alert_smtp_user') ?></label>
          <input id="smtp_user" name="smtp_user" maxlength="120" autocomplete="off" value="<?= Web::e($ac['email']['user']) ?>" placeholder="<?= $t('admin.alert_optional') ?>"></div>
        <div class="field"><label for="smtp_pass"><?= $t('admin.alert_smtp_pass') ?></label>
          <input id="smtp_pass" name="smtp_pass" type="password" autocomplete="new-password" placeholder="<?= $ac['email']['pass'] !== '' ? $t('admin.alert_secret_set') : $t('admin.alert_optional') ?>">
          <?php if ($ac['email']['pass'] !== ''): ?><label class="check small"><input type="checkbox" name="smtp_pass_clear"> <?= $t('admin.alert_clear') ?></label><?php endif; ?></div>
      </div>
      <div class="row">
        <div class="field"><label for="smtp_from"><?= $t('admin.alert_smtp_from') ?></label>
          <input id="smtp_from" name="smtp_from" type="email" maxlength="120" value="<?= Web::e($ac['email']['from']) ?>" placeholder="station@example.com"></div>
        <div class="field"><label for="smtp_to"><?= $t('admin.alert_smtp_to') ?></label>
          <input id="smtp_to" name="smtp_to" maxlength="500" value="<?= Web::e($ac['email']['to']) ?>" placeholder="me@example.com, other@example.com"></div>
      </div>
    </fieldset>

    <fieldset class="alert-ch"><legend><?= $t('admin.alert_heartbeat') ?></legend>
      <p class="help"><?= $t('admin.alert_heartbeat_help') ?></p>
      <div class="field"><label for="heartbeat_url"><?= $t('admin.alert_url') ?></label>
        <input id="heartbeat_url" name="heartbeat_url" maxlength="500" value="<?= Web::e($ac['heartbeat_url']) ?>" placeholder="https://hc-ping.com/…"></div>
    </fieldset>

    <p><button class="btn" type="submit"><?= $t('admin.save') ?></button>
      <button class="btn secondary" type="submit" name="test" value="1"><?= $t('admin.alert_test') ?></button></p>
  </form>
</section>

<section class="card" id="mqtt">
  <h2><?= $t('admin.mqtt') ?></h2>
  <p class="muted small"><?= $t('admin.mqtt_help') ?></p>
  <?php foreach ($mqttFlash as [$k, $m]): ?><p class="notice <?= $k ?>"><?= Web::e($m) ?></p><?php endforeach; ?>
  <?php if ($mqttTest !== null): ?>
    <p class="notice <?= $mqttTest === '' ? 'ok' : 'err' ?>"><b>MQTT</b> : <?= $mqttTest === '' ? $t('admin.mqtt_test_ok', ['t' => MqttPublisher::base($mc) . '/event']) : Web::e($mqttTest) ?></p>
  <?php endif; ?>
  <p class="small">
    <?php if (!MqttPublisher::ready($mc)): ?><?= $t('admin.alert_state_off') ?>
    <?php elseif (is_array($ms) && $ms['error'] !== null): ?><span class="dot critical"></span><?= $t('admin.mqtt_state_err', ['a' => $ago((int) $ms['ts'])]) ?> <span class="err-text"><?= Web::e((string) $ms['error']) ?></span>
    <?php elseif (is_array($ms) && $heartbeat > 0 && (int) $ms['ts'] >= $heartbeat - 900): ?><span class="dot good"></span><?= $t('admin.mqtt_state_ok', ['t' => MqttPublisher::base($mc)]) ?>
    <?php else: ?><span class="dot warning"></span><?= $t('admin.mqtt_state_wait') ?>
    <?php endif; ?>
  </p>
  <form method="post" action="admin.php#mqtt" autocomplete="off"><?= $form('mqtt') ?>
    <label class="check"><input type="checkbox" name="mqtt_enabled"<?= $mc['enabled'] ? ' checked' : '' ?>> <?= $t('admin.mqtt_enabled') ?></label>
    <div class="row">
      <div class="field"><label for="mqtt_host"><?= $t('admin.mqtt_host') ?></label>
        <input id="mqtt_host" name="mqtt_host" maxlength="253" value="<?= Web::e((string) $mc['host']) ?>" placeholder="192.168.1.10 / homeassistant.local"></div>
      <div class="field"><label for="mqtt_port"><?= $t('admin.alert_smtp_port') ?></label>
        <input id="mqtt_port" name="mqtt_port" type="number" min="1" max="65535" value="<?= (int) $mc['port'] ?>"></div>
    </div>
    <label class="check"><input type="checkbox" name="mqtt_tls"<?= $mc['tls'] ? ' checked' : '' ?>> <?= $t('admin.mqtt_tls') ?></label>
    <label class="check"><input type="checkbox" name="mqtt_tls_verify"<?= $mc['tls_verify'] ? ' checked' : '' ?>> <?= $t('admin.mqtt_tls_verify') ?></label>
    <div class="row">
      <div class="field"><label for="mqtt_user"><?= $t('admin.alert_smtp_user') ?></label>
        <input id="mqtt_user" name="mqtt_user" maxlength="120" autocomplete="off" value="<?= Web::e((string) $mc['user']) ?>" placeholder="<?= $t('admin.alert_optional') ?>"></div>
      <div class="field"><label for="mqtt_pass"><?= $t('admin.alert_smtp_pass') ?></label>
        <input id="mqtt_pass" name="mqtt_pass" type="password" autocomplete="new-password" placeholder="<?= $mc['pass'] !== '' ? $t('admin.alert_secret_set') : $t('admin.alert_optional') ?>">
        <?php if ($mc['pass'] !== ''): ?><label class="check small"><input type="checkbox" name="mqtt_pass_clear"> <?= $t('admin.alert_clear') ?></label><?php endif; ?></div>
    </div>
    <div class="row">
      <div class="field"><label for="mqtt_prefix"><?= $t('admin.mqtt_prefix') ?></label>
        <input id="mqtt_prefix" name="mqtt_prefix" maxlength="60" value="<?= Web::e((string) $mc['prefix']) ?>">
        <span class="help"><?= $t('admin.mqtt_prefix_help', ['t' => MqttPublisher::base($mc)]) ?></span></div>
      <div class="field"><label for="mqtt_discovery_prefix"><?= $t('admin.mqtt_discovery_prefix') ?></label>
        <input id="mqtt_discovery_prefix" name="mqtt_discovery_prefix" maxlength="60" value="<?= Web::e((string) $mc['discovery_prefix']) ?>"></div>
    </div>
    <label class="check"><input type="checkbox" name="mqtt_discovery"<?= $mc['discovery'] ? ' checked' : '' ?>> <?= $t('admin.mqtt_discovery') ?></label>
    <div class="field"><label for="mqtt_expire"><?= $t('admin.mqtt_expire') ?></label>
      <input id="mqtt_expire" name="mqtt_expire" type="number" min="60" max="3600" step="10" value="<?= (int) ($mc['expire_after'] ?? MqttPublisher::EXPIRE_DEFAULT_S) ?>">
      <span class="help"><?= $t('admin.mqtt_expire_help') ?></span></div>
    <p class="help muted small"><?= $t('admin.mqtt_topics') ?></p>
    <p><button class="btn" type="submit"><?= $t('admin.save') ?></button>
      <button class="btn secondary" type="submit" name="test" value="1"><?= $t('admin.alert_test') ?></button></p>
  </form>
</section>

<section class="card" id="notify">
  <h2><?= $t('admin.notify') ?></h2>
  <p class="muted small"><?= $t('admin.notify_help') ?></p>
  <?php foreach ($notifyFlash as [$k, $m]): ?><p class="notice <?= $k ?>"><?= Web::e($m) ?></p><?php endforeach; ?>
  <?php if ($notifyTest !== null): ?>
    <?php if ($notifyTest === []): ?><p class="notice err"><?= $t('admin.notify_no_channel') ?></p><?php endif; ?>
    <?php foreach ($notifyTest as $ch => $err): ?>
      <p class="notice <?= $err === null ? 'ok' : 'err' ?>"><b><?= $t('admin.alert_ch_' . $ch) ?></b> : <?= $err === null ? $t('admin.alert_test_ok') : Web::e($err) ?></p>
    <?php endforeach; ?>
  <?php endif; ?>
  <form method="post" action="admin.php#notify" autocomplete="off"><?= $form('notify') ?>
    <fieldset class="alert-ch"><legend><?= $t('admin.notify_vessels') ?></legend>
      <label class="check"><input type="checkbox" name="notify_vessel"<?= $nc['vessel_enabled'] ? ' checked' : '' ?>> <?= $t('admin.notify_vessel_enabled') ?></label>
      <p class="help"><?= $t('admin.notify_triggers_help') ?></p>
      <div class="check-grid">
        <?php foreach (Notify::TRIGGERS as $tr): ?>
          <label class="check"><input type="checkbox" name="trig_<?= $tr ?>"<?= $nc['triggers'][$tr] ? ' checked' : '' ?>>
            <?= $t(in_array($tr, Rules::TAGS, true) ? 'tag.' . $tr : 'notify.t_' . $tr) ?><?php if ($tr !== 'watchlist' && in_array($tr, Rules::TAGS, true) && empty($r[$tr])): ?> <span class="muted small">(<?= $t('admin.notify_rule_off') ?>)</span><?php endif; ?></label>
        <?php endforeach; ?>
      </div>
      <label class="check"><input type="checkbox" name="quiet_enabled"<?= $nc['quiet']['enabled'] ? ' checked' : '' ?>> <?= $t('admin.notify_quiet') ?></label>
      <div class="row">
        <div class="field"><label for="quiet_from"><?= $t('admin.notify_from') ?></label>
          <input id="quiet_from" name="quiet_from" type="time" value="<?= Web::e((string) $nc['quiet']['from']) ?>"></div>
        <div class="field"><label for="quiet_to"><?= $t('admin.notify_to') ?></label>
          <input id="quiet_to" name="quiet_to" type="time" value="<?= Web::e((string) $nc['quiet']['to']) ?>"></div>
        <div class="field"><label for="max_per_hour"><?= $t('admin.notify_cap') ?></label>
          <input id="max_per_hour" name="max_per_hour" type="number" min="1" max="120" value="<?= (int) $nc['max_per_hour'] ?>"></div>
      </div>
      <p class="help"><?= $t('admin.notify_quiet_help') ?></p>
    </fieldset>

    <fieldset class="alert-ch"><legend><?= $t('admin.notify_summaries') ?></legend>
      <label class="check"><input type="checkbox" name="sum_daily"<?= $nc['summary']['daily'] ? ' checked' : '' ?>> <?= $t('admin.notify_daily') ?></label>
      <div class="row">
        <div class="field"><label for="sum_daily_at"><?= $t('admin.notify_at') ?></label>
          <input id="sum_daily_at" name="sum_daily_at" type="time" value="<?= Web::e((string) $nc['summary']['daily_at']) ?>"></div>
      </div>
      <label class="check"><input type="checkbox" name="sum_weekly"<?= $nc['summary']['weekly'] ? ' checked' : '' ?>> <?= $t('admin.notify_weekly') ?></label>
      <div class="row">
        <div class="field"><label for="sum_weekly_day"><?= $t('admin.notify_day') ?></label>
          <select id="sum_weekly_day" name="sum_weekly_day"><?php for ($d = 1; $d <= 7; $d++): ?>
            <option value="<?= $d ?>"<?= (int) $nc['summary']['weekly_day'] === $d ? ' selected' : '' ?>><?= $t('day.' . $d) ?></option><?php endfor; ?></select></div>
        <div class="field"><label for="sum_weekly_at"><?= $t('admin.notify_at') ?></label>
          <input id="sum_weekly_at" name="sum_weekly_at" type="time" value="<?= Web::e((string) $nc['summary']['weekly_at']) ?>"></div>
      </div>
    </fieldset>

    <fieldset class="alert-ch"><legend><?= $t('admin.notify_routes') ?></legend>
      <p class="help"><?= $t('admin.notify_routes_help') ?></p>
      <div class="table-scroll"><table class="table route-grid">
        <thead><tr><th></th><?php foreach (Notify::CHANNELS as $ch): ?><th<?= in_array($ch, $readyCh, true) ? '' : ' class="muted"' ?>><?= $t('admin.alert_ch_' . $ch) ?></th><?php endforeach; ?></tr></thead>
        <tbody><?php foreach (Notify::KINDS as $kind): ?>
          <tr><th scope="row"><?= $t('admin.notify_kind_' . $kind) ?></th>
          <?php foreach (Notify::CHANNELS as $ch): ?><td><input type="checkbox" name="route_<?= $kind ?>_<?= $ch ?>" aria-label="<?= $t('admin.notify_kind_' . $kind) ?> – <?= $t('admin.alert_ch_' . $ch) ?>"<?= in_array($ch, $nc['routes'][$kind], true) ? ' checked' : '' ?>></td><?php endforeach; ?></tr>
        <?php endforeach; ?></tbody>
      </table></div>
      <?php if (count($readyCh) < count(Notify::CHANNELS)): ?><p class="help muted"><?= $t('admin.notify_routes_greyed') ?></p><?php endif; ?>
    </fieldset>
    <p><button class="btn" type="submit"><?= $t('admin.save') ?></button>
      <button class="btn secondary" type="submit" name="test_summary" value="1"><?= $t('admin.notify_test_summary') ?></button></p>
  </form>

  <h3><?= $t('admin.notify_log') ?></h3>
  <?php if ($nlog === []): ?><p class="muted small"><?= $t('admin.notify_log_empty') ?></p><?php else: ?>
  <div class="table-scroll"><table class="table notify-log">
    <thead><tr><th><?= $t('admin.notify_when') ?></th><th><?= $t('admin.notify_what') ?></th><th><?= $t('admin.notify_result') ?></th></tr></thead>
    <tbody><?php foreach ($nlog as $row): $res = (string) $row['results']; ?>
      <tr><td class="nowrap"><?= Web::e((new DateTimeImmutable('@' . (int) $row['ts']))->setTimezone(Settings::timezone())->format('d/m H:i')) ?></td>
        <td><?php if ((int) $row['mmsi'] > 0): ?><a href="./?mmsi=<?= (int) $row['mmsi'] ?>"><?= Web::e((string) $row['title']) ?></a><?php else: ?><?= Web::e((string) $row['title']) ?><?php endif; ?></td>
        <td class="small"><?php if (in_array($res, ['ok', 'quiet', 'capped', 'none'], true)): ?><?= $t('admin.notify_res_' . $res) ?><?php else: ?><span class="err-text"><?= Web::e($res) ?></span><?php endif; ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
  <?php $outbox = Outbox::pending(); if ($outbox !== []): ?>
  <h3><?= $t('admin.outbox') ?></h3>
  <p class="muted small"><?= $t('admin.outbox_help') ?></p>
  <div class="table-scroll"><table class="table notify-log">
    <tbody><?php foreach ($outbox as $o): ?>
      <tr><td class="nowrap"><?= Web::e((string) $o['channel']) ?></td><td><?= Web::e((string) $o['title']) ?></td>
        <td class="small"><?= $t('admin.outbox_next', ['t' => (new DateTimeImmutable('@' . (int) $o['next_ts']))->setTimezone(Settings::timezone())->format('H:i'), 'n' => (int) $o['attempts']]) ?>
          <span class="err-text"><?= Web::e((string) $o['last_error']) ?></span></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</section>

<section class="card" id="rules">
  <h2><?= $t('admin.rules') ?></h2>
  <p class="muted small"><?= $t('admin.rules_help') ?></p>
  <form method="post"><?= $form('rules') ?>
    <label class="check"><input type="checkbox" name="rule_emergency"<?= $r['emergency'] ? ' checked' : '' ?>> <?= $t('tag.emergency') ?> — <?= $t('admin.rule_emergency') ?></label>
    <label class="check"><input type="checkbox" name="rule_military"<?= $r['military'] ? ' checked' : '' ?>> <?= $t('tag.military') ?> — <?= $t('admin.rule_military') ?></label>
    <label class="check"><input type="checkbox" name="rule_authority"<?= $r['authority'] ? ' checked' : '' ?>> <?= $t('tag.authority') ?> — <?= $t('admin.rule_authority') ?></label>
    <label class="check"><input type="checkbox" name="rule_yacht"<?= $r['yacht'] ? ' checked' : '' ?>> <?= $t('tag.yacht') ?> — <?= $t('admin.rule_yacht') ?></label>
    <label class="check"><input type="checkbox" name="rule_hazmat"<?= $r['hazmat'] ? ' checked' : '' ?>> <?= $t('tag.hazmat') ?> — <?= $t('admin.rule_hazmat') ?></label>
    <label class="check"><input type="checkbox" name="rule_large"<?= $r['large'] ? ' checked' : '' ?>> <?= $t('tag.large') ?> — <?= $t('admin.rule_large') ?></label>
    <label class="check sub-check"><input type="checkbox" name="large_tows"<?= !empty($r['large_tows']) ? ' checked' : '' ?>> <?= $t('admin.rule_large_tows') ?></label>
    <label class="check"><input type="checkbox" name="rule_rare_flag"<?= $r['rare_flag'] ? ' checked' : '' ?>> <?= $t('tag.rare_flag') ?> — <?= $t('admin.rule_rare') ?></label>
    <div class="row">
      <div class="field"><label for="yacht_min_len"><?= $t('admin.yacht_len') ?></label>
        <input id="yacht_min_len" name="yacht_min_len" type="number" min="5" max="200" value="<?= (int) $r['yacht_min_len'] ?>"></div>
      <div class="field"><label for="large_min_len"><?= $t('admin.large_len') ?></label>
        <input id="large_min_len" name="large_min_len" type="number" min="20" max="500" value="<?= (int) $r['large_min_len'] ?>"></div>
      <div class="field"><label for="rare_flag_max"><?= $t('admin.rare_max') ?></label>
        <input id="rare_flag_max" name="rare_flag_max" type="number" min="1" max="50" value="<?= (int) $r['rare_flag_max'] ?>"></div>
      <div class="field"><label for="rare_flag_min_fleet"><?= $t('admin.rare_min_fleet') ?></label>
        <input id="rare_flag_min_fleet" name="rare_flag_min_fleet" type="number" min="0" max="100000" value="<?= (int) ($r['rare_flag_min_fleet'] ?? 100) ?>"></div>
    </div>
    <div class="field"><label for="military_prefixes"><?= $t('admin.military_prefixes') ?></label>
      <textarea id="military_prefixes" name="military_prefixes"><?= Web::e(implode("\n", (array) $r['military_prefixes'])) ?></textarea>
      <span class="help"><?= $t('admin.military_prefixes_help') ?> <?= $t('admin.military_no_block') ?></span></div>
    <div class="field"><label for="watchlist"><?= $t('admin.watchlist') ?></label>
      <textarea id="watchlist" name="watchlist"><?= Web::e(implode("\n", (array) $r['watchlist'])) ?></textarea>
      <span class="help"><?= $t('admin.watchlist_help') ?></span></div>
    <p><button class="btn" type="submit"><?= $t('admin.save') ?></button></p>
  </form>
</section>

<section class="card" id="zones">
  <h2><?= $t('admin.zones') ?></h2>
  <p class="muted small"><?= $t('admin.zones_help') ?></p>
  <div id="zone-map" class="zone-map"
       data-lat="<?= Web::e($s['station_lat']) ?>" data-lon="<?= Web::e($s['station_lon']) ?>"
       data-tiles="<?= Web::e($s['map_tiles']) ?>" data-attribution="<?= Web::e($s['map_attribution']) ?>"
       data-zones="<?= Web::e(json_encode($zones)) ?>"></div>
  <?php if ($zones): ?>
    <table class="table"><tbody>
      <?php foreach ($zones as $z): ?>
        <tr><td><b><?= Web::e($z['name']) ?></b></td>
          <td class="r coords"><?= Web::e($z['lat']) ?>, <?= Web::e($z['lon']) ?> <span class="muted">· <?= Web::e($z['radius_nm']) ?>&nbsp;NM</span></td>
          <td class="r"><form method="post"><?= $form('zone_del') ?><input type="hidden" name="zone_id" value="<?= (int) $z['id'] ?>">
            <button class="btn danger" type="submit"><?= $t('admin.delete') ?></button></form></td></tr>
      <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
  <form method="post"><?= $form('zone_add') ?>
    <div class="row">
      <div class="field"><label for="zone_name"><?= $t('admin.zone_name') ?></label><input id="zone_name" name="zone_name" maxlength="48" required></div>
      <div class="field"><label for="zone_lat"><?= $t('setup.lat') ?></label><input id="zone_lat" name="zone_lat" required></div>
      <div class="field"><label for="zone_lon"><?= $t('setup.lon') ?></label><input id="zone_lon" name="zone_lon" required></div>
      <div class="field"><label for="zone_radius"><?= $t('admin.zone_radius') ?></label><input id="zone_radius" name="zone_radius" value="2" required></div>
    </div>
    <p><button class="btn" type="submit"><?= $t('admin.zone_add') ?></button></p>
  </form>
</section>

<section class="card" id="destinations">
  <h2><?= $t('admin.dest') ?></h2>
  <p class="muted small"><?= $t('admin.dest_help') ?></p>
  <form method="post" id="dest-form"><?= $form('dest_aliases') ?>
    <div class="dest-rows" id="dest-rows">
      <div class="dest-head row"><span class="help"><?= $t('admin.dest_from') ?></span><span class="help"><?= $t('admin.dest_to') ?></span></div>
      <?php foreach (array_merge($destDict, [['to' => '', 'from' => []]]) as $d): ?>
        <div class="dest-row">
          <input name="dest_from[]" value="<?= Web::e(implode(', ', (array) $d['from'])) ?>" placeholder="<?= $t('admin.dest_from_ph') ?>" aria-label="<?= $t('admin.dest_from') ?>">
          <input name="dest_to[]" value="<?= Web::e($d['to']) ?>" maxlength="32" placeholder="<?= $t('admin.dest_to_ph') ?>" aria-label="<?= $t('admin.dest_to') ?>">
        </div>
      <?php endforeach; ?>
    </div>
    <p><button class="btn secondary" type="button" id="dest-add"><?= $t('admin.dest_add') ?></button>
      <button class="btn" type="submit"><?= $t('admin.save') ?></button></p>
  </form>
  <h3 class="sub"><?= $t('admin.ports') ?></h3>
  <?php $ps = PortNames::status(); ?>
  <p class="muted small"><?= $t('admin.ports_help') ?> <a href="<?= Web::e(PortNames::INFO) ?>" target="_blank" rel="noopener">unlocode.unece.org</a></p>
  <p class="small"><?= $ps['count'] > 0 ? $t('admin.ports_state', ['n' => I18n::num($ps['count'], 0), 'a' => $ago($ps['ts'] ?: null)]) : $t('admin.ports_none') ?></p>
  <form method="post" class="inline-form"><?= $form('ports_import') ?>
    <button class="btn secondary" type="submit"><?= $t($ps['count'] > 0 ? 'admin.ports_update' : 'admin.ports_import') ?></button></form>
  <?php if ($ps['count'] > 0): ?>
  <form method="post" class="inline-form"><?= $form('ports_clear') ?>
    <button class="btn secondary" type="submit"><?= $t('admin.ports_clear') ?></button></form>
  <?php endif; ?>
  <?php if ($destSeen): ?>
    <h3 class="sub"><?= $t('admin.dest_seen') ?></h3>
    <table class="table dest-seen"><tbody>
      <?php foreach ($destSeen as $d):
          $variants = array_values(array_filter(explode('|', (string) $d['variants']), static fn ($x) => $x !== ''));
          $merged = $d['ck'] !== $d['rk']; ?>
        <tr><td><?= Web::e(implode(' · ', $variants)) ?>
            <?php if ($d['ck'] === Destinations::UNKNOWN): ?><span class="type"><?= $t('admin.dest_is_unknown') ?></span>
            <?php elseif ($merged): ?><span class="type">→ <?= Web::e(Destinations::label((string) $d['ck'], '', $destMap)) ?></span>
            <?php elseif (($pName = PortNames::name((string) $d['ck'])) !== null): ?><span class="type"><?= Web::e($pName) ?></span><?php endif; ?></td>
          <td class="r"><?= $t('routes.vessels_n', ['n' => (int) $d['vessels']]) ?></td>
          <td class="r"><?php if (!$merged && $d['ck'] !== Destinations::UNKNOWN && !isset($destMap[$d['rk']])): ?><button type="button" class="btn secondary dest-use" data-variants="<?= Web::e(implode(', ', $variants)) ?>"><?= $t('admin.dest_use') ?></button><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</section>

<section class="card" id="photos">
  <h2><?= $t('admin.photos') ?></h2>
  <p class="muted small"><?= $t('admin.photos_help', ['n' => Enrich::PHOTO_MAX_COUNT, 'mb' => intdiv(Enrich::PHOTO_MAX_BYTES, 1048576)]) ?></p>
  <form method="post" enctype="multipart/form-data"><?= $form('photo_upload') ?>
    <div class="row">
      <div class="field"><label for="photo_mmsi"><?= $t('admin.photo_mmsi') ?></label>
        <input id="photo_mmsi" name="photo_mmsi" inputmode="numeric" pattern="\d{1,9}" required value="<?= Web::e($photoMmsi) ?>"></div>
      <div class="field"><label for="photo"><?= $t('admin.photo_file') ?></label>
        <input id="photo" name="photo" type="file" accept="image/jpeg,image/png,image/webp" required></div>
    </div>
    <div class="field"><label for="photo_credit"><?= $t('admin.photo_credit') ?></label>
      <input id="photo_credit" name="photo_credit" maxlength="255" placeholder="<?= $t('admin.photo_credit_ph') ?>"></div>
    <p><button class="btn" type="submit"><?= $t('admin.photo_add') ?></button></p>
  </form>
  <?php if ($photos): ?>
    <table class="table photo-table"><tbody>
      <?php foreach ($photos as $ph): ?>
        <tr><td><img src="photo.php?mmsi=<?= (int) $ph['mmsi'] ?>&amp;v=<?= (int) $ph['uploaded_at'] ?>" alt="" width="72" height="48" loading="lazy"></td>
          <td><b><?= Web::e($ph['name'] ?: 'MMSI ' . $ph['mmsi']) ?></b><span class="type"><?= (int) $ph['mmsi'] ?> · <?= (int) $ph['width'] ?>×<?= (int) $ph['height'] ?> · <?= $t('unit.kb', ['n' => I18n::num(max(1, (int) round((int) $ph['bytes'] / 1024)), 0)]) ?><?= $ph['credit'] ? ' · ' . Web::e($ph['credit']) : '' ?></span></td>
          <td class="r"><form method="post" class="confirm" data-confirm="<?= $t('admin.photo_delete_confirm') ?>"><?= $form('photo_delete') ?><input type="hidden" name="photo_mmsi" value="<?= (int) $ph['mmsi'] ?>">
            <button class="btn danger" type="submit"><?= $t('admin.delete') ?></button></form></td></tr>
      <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</section>

<section class="card" id="password">
  <h2><?= $t('admin.password') ?></h2>
  <form method="post"><?= $form('password') ?>
    <input type="text" name="username" value="admin" autocomplete="username" class="visually-hidden" tabindex="-1" aria-hidden="true" readonly>
    <div class="row">
      <div class="field"><label for="current"><?= $t('admin.current_password') ?></label><input id="current" name="current" type="password" required autocomplete="current-password"></div>
      <div class="field"><label for="new"><?= $t('admin.new_password') ?></label><input id="new" name="new" type="password" required autocomplete="new-password"></div>
      <div class="field"><label for="new2"><?= $t('setup.password2') ?></label><input id="new2" name="new2" type="password" required autocomplete="new-password"></div>
    </div>
    <p><button class="btn" type="submit"><?= $t('admin.save') ?></button></p>
  </form>
</section>

<section class="card" id="debug">
  <h2><?= $t('admin.debug') ?></h2>
  <p class="muted small"><?= $t('admin.debug_help') ?></p>
  <?php foreach ($debugFlash as [$k, $m]): ?><p class="notice <?= $k ?>"><?= Web::e($m) ?></p><?php endforeach; ?>
  <?php
    $dc = Debug::config();
    $dActive = Debug::active($dc, $now);
    $dCount = (int) Db::value('SELECT COUNT(*) FROM debug_msg');
    $dSummary = $dCount > 0 ? Debug::summary() : [];
    $dLast = $dCount > 0 ? Db::all('SELECT ts, mmsi, type, raw FROM debug_msg ORDER BY id DESC LIMIT 40') : [];
    $fmtTs = static fn (int $ts): string => (new DateTimeImmutable('@' . $ts))->setTimezone(Settings::timezone())->format('d/m H:i:s');
    DebugLog::purge(30);
    $dLogs = DebugLog::list();
  ?>
  <p class="small">
    <?php if ($dActive): ?><span class="dot good"></span><?= $t('admin.debug_on', ['t' => $fmtTs($dc['until']), 'm' => $dc['mmsi'] === [] ? I18n::t('admin.debug_all') : implode(', ', $dc['mmsi'])]) ?>
    <?php else: ?><?= $t('admin.debug_off') ?><?php endif; ?>
    · <?= $t('admin.debug_count', ['n' => I18n::num($dCount, 0)]) ?>
  </p>
  <?php if ($dActive && $dc['logfile'] !== ''): ?>
    <p class="small muted"><?= $t('admin.debuglog_current', ['f' => $dc['logfile']]) ?></p>
  <?php endif; ?>
  <?php if (!$dActive): ?>
  <form method="post" action="admin.php#debug"><?= $form('debug_start') ?>
    <div class="row">
      <div class="field"><label for="debug_mmsi"><?= $t('admin.debug_mmsi') ?></label>
        <input id="debug_mmsi" name="debug_mmsi" maxlength="300" placeholder="226007350, 244150672">
        <span class="help"><?= $t('admin.debug_mmsi_help') ?></span></div>
      <div class="field"><label for="debug_hours"><?= $t('admin.debug_duration') ?></label>
        <select id="debug_hours" name="debug_hours"><?php foreach (Debug::DURATIONS as $h): ?><option value="<?= $h ?>"><?= $h ?>&nbsp;h</option><?php endforeach; ?></select></div>
    </div>
    <p><button class="btn" type="submit"><?= $t('admin.debug_start') ?></button></p>
  </form>
  <?php else: ?>
  <form method="post" action="admin.php#debug"><?= $form('debug_stop') ?><p><button class="btn secondary" type="submit"><?= $t('admin.debug_stop') ?></button></p></form>
  <?php endif; ?>

  <?php if ($dSummary !== []): ?>
    <h3 class="sub"><?= $t('admin.debug_summary') ?></h3>
    <table class="table debug-summary"><tbody>
      <?php foreach ($dSummary as $d): ?>
        <tr><td><b><?= Web::e($d['name'] ?? ('MMSI ' . $d['mmsi'])) ?></b><br><span class="muted small"><?= (int) $d['mmsi'] ?> · <?= $t('admin.debug_msgs', ['n' => $d['total']]) ?></span></td>
          <td class="small"><?php foreach ($d['types'] as $ty => $n): ?><span class="chip"><?= $t('admin.debug_type', ['t' => $ty]) ?> <span class="n"><?= (int) $n ?></span></span> <?php endforeach; ?>
            <?php if (!isset($d['types']['5']) && !isset($d['types']['24']) && !isset($d['types']['19'])): ?><br><span class="err-text"><?= $t('admin.debug_no_static') ?></span><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <p class="muted small"><?= $t('admin.debug_types_help') ?></p>

    <h3 class="sub"><?= $t('admin.debug_last') ?></h3>
    <div class="debug-list">
      <?php foreach ($dLast as $d): ?>
        <details><summary><?= Web::e($fmtTs((int) $d['ts'])) ?> · <?= (int) $d['mmsi'] ?> · <?= $t('admin.debug_type', ['t' => (int) $d['type']]) ?></summary>
          <pre><?= Web::e((string) (json_encode(json_decode((string) $d['raw'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $d['raw'])) ?></pre></details>
      <?php endforeach; ?>
    </div>
    <p><a class="btn secondary" href="admin.php?debug_export=1"><?= $t('admin.debug_export') ?></a></p>
    <form method="post" action="admin.php#debug"><?= $form('debug_clear') ?><p><button class="btn danger" type="submit"><?= $t('admin.debug_clear') ?></button></p></form>
  <?php endif; ?>

  <h3 class="sub"><?= $t('admin.debuglog_title') ?></h3>
  <p class="muted small"><?= $t('admin.debuglog_help', ['d' => DebugLog::dir()]) ?></p>
  <?php if ($dLogs === []): ?>
    <p class="muted small"><?= $t('admin.debuglog_none') ?></p>
  <?php else: ?>
    <table class="table debuglog-table"><tbody>
      <?php foreach ($dLogs as $f): ?>
        <tr><td><code><?= Web::e($f['name']) ?></code></td>
          <td class="r"><?= $t('unit.kb', ['n' => I18n::num(max(1, (int) round($f['size'] / 1024)), 0)]) ?></td>
          <td class="r"><a class="btn secondary" href="admin.php?debug_log=<?= urlencode($f['name']) ?>"><?= $t('admin.debuglog_download') ?></a></td>
          <td class="r"><form method="post" action="admin.php#debug" class="confirm" data-confirm="<?= $t('admin.debuglog_delete_confirm') ?>"><?= $form('debug_log_delete') ?>
            <input type="hidden" name="file" value="<?= Web::e($f['name']) ?>">
            <button class="btn danger" type="submit"><?= $t('admin.delete') ?></button></form></td></tr>
      <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
</section>

<section class="card" id="exports">
  <h2><?= $t('admin.exports') ?></h2>
  <p class="muted small"><?= $t('admin.exports_help', ['n' => (int) Settings::get('position_retention_days')]) ?></p>
  <?php $expDays = static fn (string $id): string => '<select id="' . $id . '" name="days">' . implode('', array_map(
      static fn (int $d): string => '<option value="' . $d . '"' . ($d === 30 ? ' selected' : '') . '>' . Web::e(I18n::t('admin.export_days', ['n' => $d])) . '</option>',
      [1, 7, 30, 90, 365, 3650])) . '</select>'; ?>
  <form method="get" action="export.php" class="export-form">
    <input type="hidden" name="what" value="passages">
    <div class="field"><label for="exp-p-days"><?= $t('admin.export_passages') ?></label><?= $expDays('exp-p-days') ?></div>
    <div class="field"><label for="exp-p-format"><?= $t('admin.export_format') ?></label>
      <select id="exp-p-format" name="format"><option value="csv">CSV</option><option value="json">JSON</option></select></div>
    <p><button class="btn secondary" type="submit"><?= $t('admin.export_btn') ?></button></p>
  </form>
  <form method="get" action="export.php" class="export-form">
    <input type="hidden" name="what" value="tracks">
    <div class="field"><label for="exp-t-days"><?= $t('admin.export_tracks') ?></label><?= $expDays('exp-t-days') ?></div>
    <p><button class="btn secondary" type="submit"><?= $t('admin.export_btn') ?> (GeoJSON)</button></p>
  </form>
</section>

<section class="card" id="data">
  <h2><?= $t('admin.data') ?></h2>
  <p class="muted small"><?= $t('admin.cl_intro') ?></p>
  <p><a class="btn" href="<?= Web::e($adminUrl(['analyse' => 1]) . '#data') ?>"><?= $t('admin.cl_btn') ?></a></p>
  <form method="post" class="confirm" data-confirm="<?= $t('admin.delete_mmsi_confirm') ?>"><?= $form('delete_mmsi') ?>
    <div class="row">
      <div class="field"><label for="mmsi"><?= $t('admin.delete_mmsi') ?></label><input id="mmsi" name="mmsi" inputmode="numeric" pattern="\d{1,9}" required>
        <span class="help"><?= $t('admin.delete_mmsi_help') ?></span></div>
    </div>
    <p><button class="btn danger" type="submit"><?= $t('admin.delete') ?></button></p>
  </form>
  <?php $far = DataReset::farCells(); if ($far['cells'] > 0): ?>
  <form method="post"><?= $form('density_far') ?>
    <p class="small"><?= Web::e(I18n::t('admin.far_cells', ['n' => I18n::num($far['cells']), 'd' => I18n::num((float) $far['limit'], 0)])) ?></p>
    <p><button class="btn secondary" type="submit"><?= $t('admin.far_btn') ?></button></p>
  </form>
  <?php endif; ?>
  <form method="post" class="confirm" data-confirm="<?= $t('admin.reset_confirm') ?>"><?= $form('reset_data') ?>
    <div class="field"><label for="confirm"><?= $t('admin.reset') ?></label><input id="confirm" name="confirm" placeholder="RESET" required>
      <span class="help"><?= $t('admin.reset_help') ?></span></div>
    <p><button class="btn danger" type="submit"><?= $t('admin.reset_btn') ?></button></p>
  </form>
</section>
<?php if ($analysis !== null): $an = $analysis; $farA = $an['far']; ?>
<dialog id="cleanup-dialog" class="vessel-dialog cleanup" aria-labelledby="cl-title" data-autoopen>
  <div class="vd-inner">
    <div class="vd-head"><div><h2 id="cl-title"><?= $t('admin.cl_title') ?></h2>
      <p class="muted small"><?= $t('admin.cl_env', ['e' => I18n::t('admin.env_' . $an['env'])]) ?>
        <?= in_array($an['env_setting'], Cleanup::ENVIRONMENTS, true) ? '' : $t('admin.cl_env_guess') ?></p></div>
      <button type="button" class="icon-btn" data-close="cleanup-dialog" aria-label="<?= $t('vessel.close') ?>">✕</button></div>
    <?php if ($an['mode'] !== 'full'): ?>
      <p class="notice warn"><?= $t('admin.cl_mode_' . $an['mode']) ?>
        <?php if ($an['mode'] === 'multisite'): ?><br><?= Web::e(implode(', ', array_map(static fn (array $x): string => ($x['id'] ?? '?') . ' (' . I18n::num($x['nm'], 1) . ' NM)', $an['sites']))) ?><?php endif; ?></p>
    <?php endif; ?>
    <p class="muted small"><?= $t('admin.cl_backup') ?> <a href="<?= Web::e($adminUrl() . '#exports') ?>"><?= $t('admin.exports') ?></a></p>

    <?php if ($an['mode'] === 'full'): ?>
    <form method="get" action="admin.php#data" class="cl-params">
      <input type="hidden" name="analyse" value="1"><?php if (isset($_GET['lang']) && is_string($_GET['lang']) && I18n::code($_GET['lang']) !== null): ?><input type="hidden" name="lang" value="<?= Web::e((string) I18n::code($_GET['lang'])) ?>"><?php endif; ?>
      <div class="field"><label for="cl-far"><?= $t('admin.cl_far_limit') ?></label>
        <input id="cl-far" name="far" type="number" min="1" step="1" inputmode="numeric" value="<?= $farA['limit'] !== null ? Web::e((string) $farA['limit']) : '' ?>">
        <span class="help"><?= $farA['suggested'] !== null ? $t('admin.cl_far_suggested', ['d' => I18n::num($farA['suggested'], 0)]) : $t('admin.cl_far_nodata') ?></span></div>
      <label class="check"><input type="checkbox" name="named"<?= $an['include_named'] ? ' checked' : '' ?>> <?= $t('admin.cl_named') ?></label>
      <p><button class="btn secondary" type="submit"><?= $t('admin.cl_recount') ?></button></p>
    </form>
    <?php endif; ?>

    <form method="post" action="<?= Web::e($adminUrl() . '#data') ?>" class="confirm" data-confirm="<?= $t('admin.cl_confirm') ?>"><?= $form('cleanup') ?>
      <?php if ($farA !== null && $farA['limit'] !== null): ?><input type="hidden" name="far" value="<?= Web::e((string) $farA['limit']) ?>"><?php endif; ?>
      <?php if ($an['include_named']): ?><input type="hidden" name="include_named" value="1"><?php endif; ?>

      <?php if ($an['mode'] === 'full'): ?>
      <h3 class="sub"><?= $t('admin.cl_spikes') ?> <span class="muted">(<?= I18n::num(count($an['spikes']), 0) ?>)</span></h3>
      <p class="muted small"><?= $t('admin.cl_spikes_help') ?></p>
      <?php if ($an['spikes'] === []): ?><p class="small"><?= $t('admin.cl_none') ?></p><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th><?= $t('admin.cl_dir') ?></th><th class="r"><?= $t('admin.cl_dist') ?></th><th class="r"><?= $t('admin.cl_usual') ?></th><th><?= $t('admin.cl_day') ?></th><th><?= $t('admin.cl_vessel') ?></th></tr></thead><tbody>
          <?php foreach (array_slice($an['spikes'], 0, 10) as $sp): ?>
            <tr><td><?= (int) $sp['sector'] * 10 ?>–<?= (int) $sp['sector'] * 10 + 10 ?>°</td><td class="r"><?= I18n::num($sp['dist'], 1) ?> NM</td><td class="r"><?= I18n::num($sp['usual'], 1) ?> NM</td>
              <td><?= Web::e($sp['day']) ?></td><td><?= $sp['name'] !== null ? Web::e($sp['name']) . ' · ' : '' ?><?= (int) $sp['mmsi'] ?></td></tr>
          <?php endforeach; ?>
        </tbody></table></div>
        <label class="check"><input type="checkbox" name="spikes" checked> <?= $t('admin.cl_spikes_do', ['n' => I18n::num(count($an['spikes']), 0)]) ?></label>
      <?php endif; ?>

      <h3 class="sub"><?= $t('admin.cl_far') ?></h3>
      <?php if ($farA['counts'] === null): ?><p class="small"><?= $t('admin.cl_far_nodata') ?></p><?php else: $fc = $farA['counts']; $farTotal = array_sum($fc); ?>
        <p class="muted small"><?= $t('admin.cl_far_help', ['d' => I18n::num((float) $farA['limit'], 0)]) ?></p>
        <?php if ($farTotal === 0): ?><p class="small"><?= $t('admin.cl_none') ?></p><?php else: ?>
          <ul class="small cl-counts">
            <?php foreach (['records', 'vessel_days', 'positions', 'cells', 'passages'] as $k): if ($fc[$k] > 0): ?><li><?= $t('admin.cl_far_' . $k, ['n' => I18n::num($fc[$k], 0)]) ?></li><?php endif; endforeach; ?>
          </ul>
          <label class="check"><input type="checkbox" name="far_on"> <?= $t('admin.cl_far_do', ['d' => I18n::num((float) $farA['limit'], 0)]) ?></label>
        <?php endif; ?>
      <?php endif; ?>
      <?php endif; ?>

      <h3 class="sub"><?= $t('admin.cl_ghosts') ?> <span class="muted">(<?= I18n::num($an['ghosts']['count'], 0) ?>)</span></h3>
      <p class="muted small"><?= $t('admin.cl_ghosts_help') ?></p>
      <?php if ($an['ghosts']['count'] === 0): ?><p class="small"><?= $t('admin.cl_none') ?></p><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th>MMSI</th><th><?= $t('admin.cl_name') ?></th><th class="r"><?= $t('admin.cl_msgs') ?></th><th><?= $t('admin.cl_day') ?></th></tr></thead><tbody>
          <?php foreach ($an['ghosts']['sample'] as $g): ?>
            <tr><td><?= (int) $g['mmsi'] ?></td><td><?= ($g['name'] ?? '') !== '' ? Web::e((string) $g['name']) : '<span class="muted">–</span>' ?></td><td class="r"><?= (int) $g['msgs'] ?></td>
              <td><?= Web::e((new DateTimeImmutable('@' . (int) $g['first_seen']))->setTimezone(Settings::timezone())->format('Y-m-d')) ?></td></tr>
          <?php endforeach; ?>
        </tbody></table></div>
        <label class="check"><input type="checkbox" name="ghosts" checked> <?= $t('admin.cl_ghosts_do', ['n' => I18n::num($an['ghosts']['count'], 0)]) ?></label>
      <?php endif; ?>

      <h3 class="sub"><?= $t('admin.cl_jumpers') ?> <span class="muted">(<?= I18n::num(count($an['jumpers']), 0) ?>)</span></h3>
      <p class="muted small"><?= $t('admin.cl_jumpers_help') ?></p>
      <?php if ($an['jumpers'] === []): ?><p class="small"><?= $t('admin.cl_none') ?></p><?php else: ?>
        <div class="table-wrap"><table class="table"><thead><tr><th><?= $t('admin.cl_exclude') ?></th><th>MMSI</th><th><?= $t('admin.cl_name') ?></th><th class="r"><?= $t('admin.cl_speed') ?></th><th class="r"><?= $t('admin.cl_beyond') ?></th><th class="r"><?= $t('admin.cl_msgs') ?></th></tr></thead><tbody>
          <?php foreach ($an['jumpers'] as $j): ?>
            <tr><td><input type="checkbox" name="exclude[]" value="<?= (int) $j['mmsi'] ?>" aria-label="<?= $t('admin.cl_exclude') ?> <?= (int) $j['mmsi'] ?>"></td><td><?= (int) $j['mmsi'] ?></td>
              <td><?= $j['name'] !== null && $j['name'] !== '' ? Web::e($j['name']) : '<span class="muted">–</span>' ?></td><td class="r"><?= I18n::num($j['speed'], 0) ?></td><td class="r"><?= I18n::num($j['far'], 0) ?></td><td class="r"><?= I18n::num($j['msgs'], 0) ?></td></tr>
          <?php endforeach; ?>
        </tbody></table></div>
        <p class="muted small"><?= $t('admin.cl_exclude_help') ?></p>
      <?php endif; ?>

      <p class="cl-actions"><button class="btn danger" type="submit"><?= $t('admin.cl_apply') ?></button>
        <button class="btn secondary" type="button" data-close="cleanup-dialog"><?= $t('admin.cl_cancel') ?></button></p>
    </form>
  </div>
</dialog>
<?php endif; ?>

<section class="card" id="excluded">
  <h2><?= $t('admin.ban_title') ?></h2>
  <p class="muted small"><?= $t('admin.ban_help') ?></p>
  <form method="post" class="confirm" data-confirm="<?= $t('admin.ban_confirm') ?>"><?= $form('ban_add') ?>
    <div class="row">
      <div class="field"><label for="ban-mmsi">MMSI</label><input id="ban-mmsi" name="mmsi" inputmode="numeric" pattern="\d{1,9}" required></div>
      <div class="field"><label for="ban-note"><?= $t('admin.ban_note') ?></label><input id="ban-note" name="note" maxlength="64"></div>
    </div>
    <label class="check"><input type="checkbox" name="purge" checked> <?= $t('admin.ban_purge') ?></label>
    <p><button class="btn" type="submit"><?= $t('admin.ban_add') ?></button></p>
  </form>
  <?php $bans = Cleanup::bans(); if ($bans !== []): ?>
    <div class="table-wrap"><table class="table"><thead><tr><th>MMSI</th><th><?= $t('admin.cl_name') ?></th><th><?= $t('admin.ban_note') ?></th><th><?= $t('admin.cl_day') ?></th><th></th></tr></thead><tbody>
      <?php foreach ($bans as $b): ?>
        <tr><td><?= $b['mmsi'] ?></td><td><?= $b['name'] !== null ? Web::e($b['name']) : '<span class="muted">–</span>' ?></td><td><?= $b['note'] !== null ? Web::e($b['note'] === 'jumps' ? I18n::t('admin.ban_jumps') : $b['note']) : '' ?></td>
          <td><?= Web::e((new DateTimeImmutable('@' . $b['ts']))->setTimezone(Settings::timezone())->format('Y-m-d')) ?></td>
          <td class="r"><form method="post"><?= $form('ban_remove') ?><input type="hidden" name="mmsi" value="<?= $b['mmsi'] ?>"><button class="btn secondary small" type="submit"><?= $t('admin.ban_remove') ?></button></form></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
  <?php else: ?><p class="small muted"><?= $t('admin.ban_empty') ?></p><?php endif; ?>
</section>
<?php
?>
<dialog id="tx-dialog" class="vessel-dialog" aria-labelledby="tx-title">
  <div class="vd-inner">
    <div class="vd-head"><div><h2 id="tx-title"><?= $t('admin.tx_title') ?></h2>
      <p class="muted small"><?= $t('admin.tx_help') ?></p></div>
      <button type="button" class="icon-btn" data-close="tx-dialog" aria-label="<?= $t('vessel.close') ?>">✕</button></div>
    <table class="table tx-table"><tbody>
      <?php foreach (Insights::TX_KINDS as $kind): $k = $tx['kinds'][$kind]; if ($k['n'] === 0) { continue; } ?>
        <tr><td><?= $t('admin.tx_' . $kind) ?><?php if (in_array($kind, ['base', 'aton'], true)): ?> <span class="type"><?= $t('admin.tx_not_counted') ?></span><?php endif; ?></td>
          <td class="r"><?= I18n::num($k['n'], 0) ?></td></tr>
      <?php endforeach; ?>
      <tr class="tx-total"><td><?= $t('admin.tx_page') ?></td><td class="r"><?= I18n::num($tx['vessels'], 0) ?></td></tr>
      <tr class="tx-total"><td><?= $t('admin.tx_all') ?></td><td class="r"><?= I18n::num($tx['vessels'] + $tx['infra'], 0) ?></td></tr>
    </tbody></table>
    <?php if ($tx['aids'] !== []): ?>
      <h3 class="sub"><?= $t('admin.tx_aids') ?></h3>
      <div class="chips"><?php foreach ($tx['aids'] as $g => $n): ?><span class="chip"><?= $t('aid.' . $g) ?> <span class="n"><?= I18n::num($n, 0) ?></span></span><?php endforeach; ?></div>
      <?php if (isset($tx['aids']['unspecified'])): ?><p class="muted small"><?= $t('admin.tx_aids_help') ?></p><?php endif; ?>
    <?php endif; ?>
    <?php foreach (Insights::TX_KINDS as $kind): $k = $tx['kinds'][$kind]; if ($k['n'] === 0 || $kind === 'class_a' || $kind === 'class_b') { continue; } ?>
      <details class="tx-list"><summary><?= $t('admin.tx_' . $kind) ?> (<?= I18n::num($k['n'], 0) ?>)</summary>
        <table class="table"><tbody>
          <?php foreach ($k['rows'] as $row): ?>
            <tr><td><?= ($row['name'] ?? '') !== '' ? Web::e((string) $row['name']) : '<span class="muted">–</span>' ?><?php if ($row['aid'] !== null): ?> <span class="type"><?= $t('aid.' . $row['aid']) ?></span><?php endif; ?>
                <span class="type">MMSI <?= (int) $row['mmsi'] ?><?= $row['country'] ? ' · ' . Web::e((string) $row['country']) : '' ?></span></td>
              <td class="r"><?= $row['dist'] !== null ? Web::e(I18n::num((float) $row['dist'], 1)) . ' NM' : '–' ?></td>
              <td class="r"><?= Web::e($ago((int) $row['last_seen'])) ?></td></tr>
          <?php endforeach; ?>
        </tbody></table>
        <?php if ($k['n'] > count($k['rows'])): ?><p class="muted small"><?= $t('admin.tx_more', ['n' => count($k['rows'])]) ?></p><?php endif; ?>
      </details>
    <?php endforeach; ?>
  </div>
</dialog>
<?php
Page::close(['assets/vendor/leaflet/leaflet.js', 'assets/admin.js']);
