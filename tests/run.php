<?php
declare(strict_types=1);

/**
 * Dependency-free test runner: php tests/run.php
 * Unit tests always run; the ingestion test runs when DB_HOST points to an
 * empty test database (it creates its own tables and truncates them).
 */

require __DIR__ . '/../src/bootstrap.php';

use AISSeaStats\Alert;
use AISSeaStats\DataReset;
use AISSeaStats\Db;
use AISSeaStats\Geo;
use AISSeaStats\I18n;
use AISSeaStats\Ingest;
use AISSeaStats\LoginGuard;
use AISSeaStats\Migrator;
use AISSeaStats\Mqtt;
use AISSeaStats\MqttPublisher;
use AISSeaStats\Net;
use AISSeaStats\Notify;
use AISSeaStats\Rules;
use AISSeaStats\Settings;
use AISSeaStats\Stats;
use AISSeaStats\Worker;

$fail = 0;
$pass = 0;
function check(string $name, bool $ok): void
{
    global $fail, $pass;
    if ($ok) {
        $pass++;
        return;
    }
    $fail++;
    echo "FAIL  {$name}\n";
}

// Geo
check('distance Paris-London ~ 186 NM', abs(Geo::distanceNm(48.8566, 2.3522, 51.5074, -0.1278) - 186.0) < 2);
check('bearing north', abs(Geo::bearing(49, 6, 50, 6)) < 0.01);
check('bearing east ~90', abs(Geo::bearing(0, 0, 0, 1) - 90) < 0.01);
check('sector labels', Geo::sectorLabel(0) === 'N' && Geo::sectorLabel(44) === 'NE' && Geo::sectorLabel(350) === 'N' && Geo::sectorLabel(200) === 'S');
check('sentinel position rejected', !Geo::validPosition(91, 181));
check('null island rejected', !Geo::validPosition(0, 0));
check('valid position', Geo::validPosition('49.1', '6.2'));

// Languages (1.3.0): one file each, browser language matched, English for anything missing.
check('languages from files', I18n::languages() === ['ca-ES' => 'Català', 'en-GB' => 'English (GB)', 'en-US' => 'English (US)', 'es-ES' => 'Español', 'fr-FR' => 'Français', 'nl-NL' => 'Nederlands', 'pt-BR' => 'Português (BR)']);
// 1.3.3: trend of the vessel chart, a trailing mean that skips today and days without any message.
$tm = AISSeaStats\Stats::trailingMean([10, 20, 30, 0, 40, 50, 60, 70, 80], [true, true, true, false, true, true, true, true, false], 4);
check('trend: trailing mean', $tm === [null, 15.0, 20.0, null, 30.0, 40.0, 50.0, 55.0, null]);
check('trend: not enough days', AISSeaStats\Stats::trailingMean([5, 5, 5], [false, false, true], 7) === [null, null, null]
    && AISSeaStats\Stats::trailingMean([], [], 7) === []);
// 1.3.1: codes saved before the files gained their region still find their language.
check('legacy language codes', I18n::code('fr') === 'fr-FR' && I18n::code('en') === 'en-GB' && I18n::code('en-US') === 'en-US'
    && I18n::code('pt') === 'pt-BR' && I18n::code('fr_fr') === 'fr-FR' && I18n::code('de') === null && I18n::code('../x') === null && I18n::code('auto') === null);
$_GET['lang'] = 'nl';
$reqLang = I18n::fromRequest();
$reqNl = I18n::lang();
$_GET['lang'] = '<script>';
$reqBad = I18n::fromRequest();
unset($_GET['lang']);
I18n::setLang('fr');
$legacyFr = I18n::lang();
I18n::setLang('en');
check('language from the request', $reqLang === 'nl-NL' && $reqNl === 'nl-NL' && ($reqBad === 'auto' || I18n::isLang($reqBad)) /* the configured one, whatever the test database holds */ && $legacyFr === 'fr-FR' && I18n::lang() === 'en-GB');
check('browser language matched', I18n::fromAcceptLanguage('fr-BE,fr;q=0.9,en;q=0.8') === 'fr-FR' && I18n::fromAcceptLanguage('nl-BE,nl;q=0.9') === 'nl-NL'
    && I18n::fromAcceptLanguage('ca-FR,ca;q=0.9') === 'ca-ES' && I18n::fromAcceptLanguage('es-MX,es;q=0.9') === 'es-ES'
    && I18n::fromAcceptLanguage('en-US,en;q=0.9') === 'en-US' && I18n::fromAcceptLanguage('en-AU,en;q=0.9') === 'en-GB'
    && I18n::fromAcceptLanguage('pt-BR,pt;q=0.9') === 'pt-BR' && I18n::fromAcceptLanguage('de-DE,de;q=0.9') === 'en-GB'
    && I18n::fromAcceptLanguage('') === 'en-GB' && I18n::fromAcceptLanguage('*') === 'en-GB');
exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/../bin/lang-check.php') . ' --strict fr-FR', $lcOut, $lcCode);
check('French translation complete', $lcCode === 0);
I18n::setLang('fr-FR');
$frNum = I18n::num(1234.5, 1);
I18n::setLang('en-GB');
check('numbers follow the language', $frNum === "1\u{202F}234,5" && I18n::num(1234.5, 1) === "1\u{202F}234.5" && I18n::locale() === 'en-GB');

// Public port (1.3.0): lighttpd refuses the same pages as Web::PRIVATE_PAGES.
preg_match('/\^\/\(([a-z|]+)\)\\\.php/', (string) file_get_contents(__DIR__ . '/../docker/lighttpd-public.conf'), $pm);
$lt = isset($pm[1]) ? explode('|', $pm[1]) : [];
sort($lt);
$pp = array_map(static fn (string $p): string => substr($p, 0, -4), AISSeaStats\Web::PRIVATE_PAGES);
sort($pp);
check('private pages listed alike in lighttpd and PHP', $lt !== [] && $lt === $pp);
$_SERVER['AISSEASTATS_PUBLIC'] = '1';
$onPublic = AISSeaStats\Web::publicPort();
unset($_SERVER['AISSEASTATS_PUBLIC']);
check('public port flag', $onPublic && !AISSeaStats\Web::publicPort());

// Exports (1.2.2)
check('csv injection guarded', AISSeaStats\Export::csvLine(['=HYPERLINK("x")', -12.5, null, 'A,B', '@x', 7])
    === "\"'=HYPERLINK(\"\"x\"\")\",-12.5,,\"A,B\",'@x,7\r\n");
[$dLat, $dLon] = Geo::destination(51.9, 4.4, 90, 30);
check('geo destination round trip', abs(Geo::distanceNm(51.9, 4.4, $dLat, $dLon) - 30) < 0.01 && abs(Geo::bearing(51.9, 4.4, $dLat, $dLon) - 90) < 0.5);

// Ingest helpers
check('IMO checksum valid', Ingest::validImo(9074729));
check('IMO checksum invalid', !Ingest::validImo(9074728));
check('class base station', Ingest::vesselClass(2275400, 4, '') === 'BASE');
check('class AtoN by MMSI', Ingest::vesselClass(992271234, 21, '') === 'ATON');
check('class SAR aircraft', Ingest::vesselClass(111227501, 9, '') === 'SAR');
check('class B kept A', Ingest::vesselClass(227000001, 18, 'A') === 'A');
check('class B', Ingest::vesselClass(227000001, 24, '') === 'B');
check('clean AIS text', Ingest::cleanText('STOLT@@@@  ', 32) === 'STOLT');
check('clean empty text', Ingest::cleanText('@@@@', 32) === null);

$payload = json_encode(['protocol' => 'jsonaiscatcher', 'stationid' => 'S1', 'msgs' => [['mmsi' => 1, 'type' => 1]]]);
$d = Ingest::decodeBody((string) gzencode((string) $payload), 'gzip');
check('decode gzip AISCATCHER', $d['station'] === 'S1' && count($d['msgs']) === 1);
$d = Ingest::decodeBody("{\"mmsi\":1,\"type\":1}\n{\"mmsi\":2,\"type\":1}\n");
check('decode LIST protocol', count($d['msgs']) === 2);
try {
    Ingest::decodeBody("\x1f\x8bgarbage");
    check('bad gzip rejected', false);
} catch (InvalidArgumentException) {
    check('bad gzip rejected', true);
}

// Rules
check('MID France', AISSeaStats\Mid::country(227123456) === 'FR');
check('MID Netherlands', AISSeaStats\Mid::country(244150672) === 'NL');
check('MID base station', AISSeaStats\Mid::country(2275400) === 'FR');
check('MID AtoN', AISSeaStats\Mid::country(992351234) === 'GB');
check('MID SAR aircraft', AISSeaStats\Mid::country(111227501) === 'FR');
check('MID none for SART', AISSeaStats\Mid::country(970123456) === null);

$r = Rules::defaults();
$v = ['mmsi' => 227000001, 'name' => 'X', 'shiptype' => 37, 'length_m' => 40, 'country' => 'FR', 'vclass' => 'A'];
check('superyacht tag', in_array('yacht', Rules::tagsFor($v, $r, ['FR' => 50]), true));
check('rare flag tag', in_array('rare_flag', Rules::tagsFor($v, $r, ['FR' => 2, 'NL' => 200]), true));
check('no rare flag on a small fleet', !in_array('rare_flag', Rules::tagsFor($v, $r, ['FR' => 2, 'NL' => 5]), true));
$r['watchlist'] = ['227000001'];
check('watchlist by MMSI', in_array('watchlist', Rules::tagsFor($v, $r, ['FR' => 50]), true));
$r['military_prefixes'] = ['2270'];
check('military prefix', in_array('military', Rules::tagsFor($v, $r, ['FR' => 50]), true));
// Towboats and pushers declare their convoy's length (1.2.1).
$r = Rules::defaults();
$big = ['mmsi' => 366994190, 'name' => 'ANGIE GOLDING', 'shiptype' => 0, 'length_m' => 216, 'country' => 'US', 'vclass' => 'A', 'pusher' => 0];
check('long vessel is very large', in_array('large', Rules::tagsFor($big, $r, []), true));
check('pusher seen pushing is not very large', !in_array('large', Rules::tagsFor(['pusher' => 1] + $big, $r, []), true));
check('towing type is not very large', !in_array('large', Rules::tagsFor(['shiptype' => 32] + $big, $r, []), true)
    && !in_array('large', Rules::tagsFor(['shiptype' => 52] + $big, $r, []), true));
check('tows counted when asked', in_array('large', Rules::tagsFor(['pusher' => 1] + $big, ['large_tows' => true] + $r, []), true));
check('ERI push-tow codes', Ingest::eriIsPusher(8210) && Ingest::eriIsPusher(8400) && !Ingest::eriIsPusher(8010));

// Photo sources: parsing of the documented Wikimedia / Wikidata answers.
$commons = ['query' => ['pages' => [['imageinfo' => [[
    'mime' => 'image/jpeg', 'thumburl' => 'https://upload.wikimedia.org/x/640px-Ship.jpg',
    'descriptionurl' => 'https://commons.wikimedia.org/wiki/File:Ship.jpg',
    'extmetadata' => ['Artist' => ['value' => '<a href="#">Jane Doe</a>'], 'LicenseShortName' => ['value' => 'CC BY-SA 4.0']],
]]]]]];
$pi = AISSeaStats\Enrich::parseImageInfo($commons, 'commons');
check('commons imageinfo parsed', $pi !== null && $pi['author'] === 'Jane Doe' && $pi['license'] === 'CC BY-SA 4.0' && str_starts_with($pi['thumb'], 'https://upload.wikimedia.org/'));
$bad = $commons; $bad['query']['pages'][0]['imageinfo'][0]['thumburl'] = 'https://evil.example/x.jpg';
check('foreign image host rejected', AISSeaStats\Enrich::parseImageInfo($bad, 'commons') === null);
check('wikidata search qid', AISSeaStats\Enrich::parseSearchQid(['query' => ['search' => [['title' => 'Q12345']]]]) === 'Q12345');
check('wikidata search empty', AISSeaStats\Enrich::parseSearchQid(['query' => ['search' => []]]) === null);
check('wikidata P18 claim', AISSeaStats\Enrich::parseImageClaim(['claims' => ['P18' => [['mainsnak' => ['datavalue' => ['value' => 'Ship.jpg']]]]]]) === 'Ship.jpg');
check('wikidata P18 path rejected', AISSeaStats\Enrich::parseImageClaim(['claims' => ['P18' => [['mainsnak' => ['datavalue' => ['value' => '../x.jpg']]]]]]) === null);

// Declared destinations
use AISSeaStats\Destinations;
check('dest key strips punctuation', Destinations::key(' fr sml ') === 'FRSML' && Destinations::key('St.-Malo') === 'STMALO');
check('dest junk is unknown', Destinations::key('0') === '?' && Destinations::key('Q') === '?' && Destinations::key('000') === '?' && Destinations::key('NONE') === '?' && Destinations::key('') === '?');
check('dest real short ports kept', Destinations::key('BREHAT') === 'BREHAT' && Destinations::key('FRCER') === 'FRCER');
$dict = Destinations::parseForm(['SAINT-MALO, ST-MALO; FR SML, 0', '', 'x'], ['frsml', 'FRCER', '']);
check('dest form parsed', $dict === [['to' => 'FRSML', 'from' => ['SAINT-MALO', 'ST-MALO', 'FR SML']]]);
$map = Destinations::map($dict);
check('dest canonical via alias', Destinations::canonical('Saint Malo', $map) === 'FRSML' && Destinations::canonical('st-malo', $map) === 'FRSML');
check('dest "for orders" is not a port', Destinations::canonical('FOR ORDERS', $map) === '?' && Destinations::canonical('for order', $map) === '?');
check('dest canonical untouched', Destinations::canonical('FRCER', $map) === 'FRCER' && Destinations::canonical('0', $map) === '?');
[$dsql, $dparams] = Destinations::sql($map);
check('dest sql parameters', substr_count($dsql, '?') - 1 === count($dparams) && end($dparams) === 'FRSML');
check('dest label locode', Destinations::label('FRSML', 'fr sml', $map) === 'FRSML' && Destinations::label('BREHAT', 'Bréhat', []) === 'Bréhat');

// Inland ERI ship types
check('eri motor freighter is cargo', Ingest::eriToAis(8010) === 79 && Ingest::eriToAis(8250) === 79);
check('eri tanker, passenger, unknown', Ingest::eriToAis(8021) === 89 && Ingest::eriToAis(8443) === 69 && Ingest::eriToAis(8000) === null);

// Debug capture
check('debug mmsi list', AISSeaStats\Debug::parseMmsi('226007350, 12, 244150672;226007350') === [226007350, 244150672]);
check('debug encode drops internal keys', AISSeaStats\Debug::encode(['mmsi' => 1, '_ts' => 5]) === '{"mmsi":1}');

// Distance bands
check('distance bands', Stats::band(null) === 3 && Stats::band(19.9) === 0 && Stats::band(20.0) === 1 && Stats::band(50.0) === 2);
check('gaps between passages', Stats::gapsOf([['start_ts' => 0, 'end_ts' => 100], ['start_ts' => 400, 'end_ts' => 500], ['start_ts' => 1500, 'end_ts' => 1600]]) === [300, 1000]);

// SMTP helpers
check('smtp addresses', AISSeaStats\Smtp::addresses("a@x.fr; b@y.com\nnope, a@x.fr") === ['a@x.fr', 'b@y.com']);
check('smtp header injection refused', !AISSeaStats\Smtp::validAddress("a@x.fr\r\nBcc: z@z.z"));
$msg = AISSeaStats\Smtp::message('a@x.fr', ['b@y.com'], 'Été', 'Réception');
check('smtp message utf-8', str_contains($msg, 'Subject: =?UTF-8?B?' . base64_encode('Été') . '?=') && str_contains($msg, base64_encode('Réception')));

// Integration (database)
if (getenv('DB_HOST')) {
    Db::waitReady(60);
    Migrator::run();
    foreach (['vessel', 'stats_hourly', 'stats_daily', 'vessel_hourly', 'vessel_daily', 'msgtype_daily', 'position',
        'passage', 'range_polar', 'setting', 'zone', 'mmsi_ban', 'reject_daily'] as $t) {
        Db::pdo()->exec("TRUNCATE TABLE {$t}");
    }
    Settings::flush();
    Settings::set('station_lat', 51.9225);
    Settings::set('station_lon', 4.4792);
    Settings::set('timezone', 'Europe/Paris');
    Settings::flush();
    $now = 1790000000;
    $msgs = [];
    for ($i = 0; $i < 30; $i++) {
        $msgs[] = ['mmsi' => 244030470, 'type' => 1, 'channel' => $i % 2 ? 'A' : 'B', 'rxuxtime' => $now - 7200 + $i * 60,
            'lat' => 51.77 + $i * 0.01, 'lon' => 4.4792, 'speed' => 8.5, 'course' => 0, 'signalpower' => -20];
    }
    $msgs[] = ['mmsi' => 244030470, 'type' => 5, 'rxuxtime' => $now - 7000, 'shipname' => 'STOLT', 'imo' => 9074729,
        'shiptype' => 80, 'to_bow' => 80, 'to_stern' => 30, 'to_port' => 8, 'to_starboard' => 8];
    $msgs[] = ['mmsi' => 244030470, 'type' => 1, 'rxuxtime' => $now - 5000, 'lat' => 54.8, 'lon' => 4.4792, 'speed' => 8]; // jump
    $res = (new Ingest($now))->process($msgs);
    check('ingest accepted', $res['accepted'] === 32 && $res['rejected_positions'] >= 1);
    $v = Db::one('SELECT * FROM vessel WHERE mmsi = 244030470');
    check('vessel static', $v !== null && $v['name'] === 'STOLT' && (int) $v['length_m'] === 110 && (int) $v['imo'] === 9074729);
check('flag from MMSI when not sent', $v['country'] === 'NL');
    check('one passage', (int) $v['passages'] === 1);
    check('positions sampled per minute', (int) Db::value('SELECT COUNT(*) FROM position') === 30);
    $w = new Worker();
    $w->closePassages($now + 3 * 3600);
    $p = Db::one('SELECT * FROM passage');
    check('route S -> N', $p['closed'] == 1 && $p['entry_zone'] === 'S' && $p['exit_zone'] === 'N');
    $w->tick($now);
    check('daily rollup', (int) Db::value('SELECT vessels FROM stats_daily') === 1);
    check('hourly vessels', (int) Db::value('SELECT MAX(vessels) FROM stats_hourly') === 1);
    // A new message after the gap starts a second passage.
    (new Ingest($now + 4 * 3600))->process([['mmsi' => 244030470, 'type' => 1, 'rxuxtime' => $now + 4 * 3600, 'lat' => 51.87, 'lon' => 4.50]]);
    check('second passage after gap', (int) Db::value('SELECT passages FROM vessel WHERE mmsi = 244030470') === 2);
    // Inland vessel heard through DAC 200 FID 10 only: ENI, length and type from the ERI code; type 5 wins later.
    (new Ingest($now))->process([['mmsi' => 226007350, 'type' => 8, 'dac' => 200, 'fid' => 10, 'rxuxtime' => $now,
        'vin' => '01823383', 'length' => 73.5, 'beam' => 8.2, 'shiptype' => 8010]]);
    $iv = Db::one('SELECT name, eni, shiptype, length_m FROM vessel WHERE mmsi = 226007350');
    check('inland static without type 5', $iv['name'] === null && $iv['eni'] === '01823383' && (int) $iv['shiptype'] === 79 && (int) $iv['length_m'] === 74);
    (new Ingest($now + 60))->process([['mmsi' => 226007350, 'type' => 5, 'rxuxtime' => $now + 60, 'shipname' => 'LU MA', 'shiptype' => 70]]);
    $iv = Db::one('SELECT name, shiptype FROM vessel WHERE mmsi = 226007350');
    check('type 5 completes inland vessel', $iv['name'] === 'LU MA' && (int) $iv['shiptype'] === 70);
    // Debug capture: only the followed MMSI is recorded, with its raw message; nothing once stopped.
    Db::pdo()->exec('TRUNCATE TABLE debug_msg');
    $logDir = sys_get_temp_dir() . '/aisseastats-debuglog-' . getmypid();
    putenv('DEBUG_LOG_DIR=' . $logDir);
    $t0 = time(); // a capture is "running" against the real clock
    AISSeaStats\Debug::start([226007350], 1, $t0);
    (new Ingest($t0 + 120))->process([
        ['mmsi' => 226007350, 'type' => 8, 'dac' => 200, 'fid' => 10, 'rxuxtime' => $t0 + 120, 'vin' => '01823383'],
        ['mmsi' => 244030470, 'type' => 1, 'rxuxtime' => $t0 + 120, 'lat' => 51.9, 'lon' => 4.4],
    ]);
    $dbg = AISSeaStats\Debug::summary();
    check('debug capture filtered', count($dbg) === 1 && $dbg[0]['mmsi'] === 226007350 && $dbg[0]['types'] === ['8 200/10' => 1]);
    check('debug raw kept', str_contains((string) Db::value('SELECT raw FROM debug_msg'), '"vin":"01823383"'));
    // The same capture is written live to a dated JSON Lines file.
    $logs = AISSeaStats\DebugLog::list();
    $lines = $logs ? file((string) AISSeaStats\DebugLog::path($logs[0]['name']), FILE_IGNORE_NEW_LINES) : [];
    $msgLine = $lines ? json_decode((string) end($lines), true) : null;
    check('debug log file written', count($logs) === 1 && preg_match('/^capture_\d{8}_\d{6}\.jsonl$/', $logs[0]['name']) === 1
        && count($lines) === 2 && json_decode($lines[0], true)['event'] === 'start'
        && $msgLine['event'] === 'msg' && $msgLine['mmsi'] === 226007350 && $msgLine['raw']['vin'] === '01823383');
    check('debug log path is safe', AISSeaStats\DebugLog::path('../' . $logs[0]['name']) !== null
        && AISSeaStats\DebugLog::path('../../etc/passwd') === null && AISSeaStats\DebugLog::path('capture_x.jsonl') === null);
    AISSeaStats\Debug::stop();
    (new Ingest($t0 + 180))->process([['mmsi' => 226007350, 'type' => 5, 'rxuxtime' => $t0 + 180, 'shipname' => 'LU MA']]);
    check('debug stopped', (int) Db::value('SELECT COUNT(*) FROM debug_msg') === 1);
    $lines = file((string) AISSeaStats\DebugLog::path($logs[0]['name']), FILE_IGNORE_NEW_LINES);
    check('debug log closed', count($lines) === 3 && json_decode((string) end($lines), true)['event'] === 'stop');
    AISSeaStats\DebugLog::delete($logs[0]['name']);
    check('debug log deleted', AISSeaStats\DebugLog::list() === []);
    @rmdir($logDir);
    putenv('DEBUG_LOG_DIR');
    Settings::set('debug_capture', null);
    // 1.1.3: READ COMMITTED sessions, and a batch aborted by the database (error 1020 of MariaDB 11.8 snapshot
    // isolation, simulated by a trigger) is run again from scratch: counted once, debug rows kept.
    try {
        $iso = (string) Db::value('SELECT @@transaction_isolation');
    } catch (Throwable) {
        $iso = (string) Db::value('SELECT @@tx_isolation');
    }
    check('read committed sessions', strtoupper($iso) === 'READ-COMMITTED');
    $pdo = Db::pdo();
    $logDir = sys_get_temp_dir() . '/aisseastats-retrylog-' . getmypid();
    putenv('DEBUG_LOG_DIR=' . $logDir);
    AISSeaStats\Debug::start([226007350], 1, $t0);
    $pdo->exec('CREATE TABLE IF NOT EXISTS test_fault (n INT NOT NULL) ENGINE=MEMORY');
    $pdo->exec('DELETE FROM test_fault');
    $pdo->exec('INSERT INTO test_fault VALUES (1)');
    $pdo->exec('DROP TRIGGER IF EXISTS test_fault_hourly');
    $pdo->exec("CREATE TRIGGER test_fault_hourly BEFORE INSERT ON stats_hourly FOR EACH ROW BEGIN
        IF (SELECT n FROM test_fault) > 0 THEN
            UPDATE test_fault SET n = n - 1;
            SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1020, MESSAGE_TEXT = 'Record has changed since last read in table stats_hourly';
        END IF;
    END");
    $tf = $t0 + 180;
    $hf = intdiv($tf, 3600) * 3600;
    $msgsBefore = (int) Db::value('SELECT COALESCE(SUM(msgs), 0) FROM stats_hourly WHERE hour_ts = ?', [$hf]);
    $dbgBefore = (int) Db::value('SELECT COUNT(*) FROM debug_msg');
    $batch = [
        ['mmsi' => 226007350, 'type' => 8, 'dac' => 200, 'fid' => 10, 'rxuxtime' => $tf, 'vin' => 'RETRY'],
        ['mmsi' => 900000031, 'type' => 1, 'rxuxtime' => $tf, 'lat' => 51.95, 'lon' => 4.48],
        ['mmsi' => 900000031, 'type' => 1, 'rxuxtime' => $tf + 30, 'lat' => 51.951, 'lon' => 4.48],
    ];
    $res = (new Ingest($tf + 60))->process($batch);
    check('conflict retried and counted once', ($res['retries'] ?? 0) === 1 && $res['accepted'] === 3
        && (int) Db::value('SELECT SUM(msgs) FROM stats_hourly WHERE hour_ts = ?', [$hf]) === $msgsBefore + 3
        && (int) Db::value('SELECT COUNT(*) FROM debug_msg') === $dbgBefore + 1
        && (int) Db::value('SELECT COUNT(*) FROM vessel WHERE mmsi = 900000031') === 1);
    $pdo->exec('UPDATE test_fault SET n = 10');
    $err = null;
    try {
        (new Ingest($tf + 90))->process([['mmsi' => 900000031, 'type' => 1, 'rxuxtime' => $tf + 90, 'lat' => 51.952, 'lon' => 4.48]]);
    } catch (PDOException $e) {
        $err = (int) ($e->errorInfo[1] ?? 0);
    }
    check('conflict gives up after 4 attempts', $err === 1020 && (int) Db::value('SELECT n FROM test_fault') === 6
        && (int) Db::value('SELECT SUM(msgs) FROM stats_hourly WHERE hour_ts = ?', [$hf]) === $msgsBefore + 3);
    check('other errors are not retried', !Ingest::retryable(new RuntimeException('x')));
    $pdo->exec('DROP TRIGGER IF EXISTS test_fault_hourly');
    $pdo->exec('DROP TABLE IF EXISTS test_fault');
    AISSeaStats\Debug::stop();
    foreach (AISSeaStats\DebugLog::list() as $l) {
        AISSeaStats\DebugLog::delete($l['name']);
    }
    @rmdir($logDir);
    putenv('DEBUG_LOG_DIR');
    Settings::set('debug_capture', null);
    // 1.1.3: traffic density. Two vessels in the same cell in one hour count 2, the same vessel twice in an hour 1,
    // a base station 0; an hour already added is never added again.
    Db::pdo()->exec('TRUNCATE TABLE traffic_cell');
    $th = intdiv($now, 3600) * 3600 - 10 * 3600;
    $tm = intdiv($th, 60);
    Ingest::bulk('INSERT IGNORE INTO vessel (mmsi, name, vclass, first_seen, last_seen) VALUES %s',
        [[900000041, 'D1', 'A', 1, 1], [900000042, 'D2', 'A', 1, 1], [900000043, 'BASE', 'BASE', 1, 1]]);
    Db::run('DELETE FROM position WHERE mmsi IN (900000041, 900000042, 900000043)');
    Ingest::bulk('INSERT INTO position (mmsi, minute, lat, lon) VALUES %s', [
        [900000041, $tm + 1, 51.95501, 4.48], [900000041, $tm + 2, 51.95502, 4.48], [900000042, $tm + 3, 51.95503, 4.48],
        [900000043, $tm + 4, 51.95504, 4.48], [900000041, $tm + 61, 51.95505, 4.48],
    ]);
    Settings::set('traffic_hour', $th);
    $wk = new Worker();
    $added = $wk->rollupTraffic($th + 2 * 3600 + 400);
    $cell = Db::one('SELECT cy, cx, SUM(n) AS n FROM traffic_cell GROUP BY cy, cx');
    check('traffic density by hour', $added === 2 && $cell !== null && (int) $cell['n'] === 3 && (int) $cell['cy'] === 5195
        && (int) Db::value('SELECT COUNT(*) FROM traffic_cell') === 1 && (int) Settings::get('traffic_hour') === $th + 2 * 3600);
    $wk->rollupTraffic($th + 2 * 3600 + 400);
    check('traffic density not counted twice', (int) Db::value('SELECT SUM(n) FROM traffic_cell') === 3);
    check('traffic density waits for the hour to end', $wk->rollupTraffic($th + 3 * 3600 + 200) === 0);
    Db::run("INSERT INTO traffic_cell (day, cy, cx, n) VALUES ('2000-01-01', 1, 1, 5)");
    $wk->purge($now);
    check('traffic density purged after 400 days', (int) Db::value("SELECT COUNT(*) FROM traffic_cell WHERE day = '2000-01-01'") === 0);
    Db::run('DELETE FROM position WHERE mmsi IN (900000041, 900000042, 900000043)');
    // Long range: a lone far position is kept for the track but not for range records;
    // a second one shortly after, at a consistent place, counts (tropospheric ducting).
    $far = static fn (int $t, float $lat): array => ['mmsi' => 227000001, 'type' => 1, 'rxuxtime' => $t, 'lat' => $lat, 'lon' => 4.4792, 'speed' => 12];
    $r1 = (new Ingest($now + 5 * 3600))->process([$far($now + 5 * 3600, 60.0)]); // ~485 NM north
    check('far lone position not a record', $r1['unconfirmed_range'] === 1 && Db::value('SELECT max_dist_nm FROM vessel WHERE mmsi = 227000001') === null);
    $r2 = (new Ingest($now + 5 * 3600 + 120))->process([$far($now + 5 * 3600 + 120, 60.005)]);
    $md = (float) Db::value('SELECT max_dist_nm FROM vessel WHERE mmsi = 227000001');
    check('far confirmed position is a record', $r2['unconfirmed_range'] === 0 && $md > 480 && $md < 490);
    check('far range in polar', (float) Db::value('SELECT MAX(max_dist_nm) FROM range_polar') > 480);
    $r3 = (new Ingest($now + 6 * 3600))->process([['mmsi' => 227000002, 'type' => 1, 'rxuxtime' => $now + 6 * 3600, 'lat' => -40.0, 'lon' => 4.4792]]);
    check('beyond max range rejected', $r3['rejected_positions'] === 1);
    check('rejection reason range', ($r3['rejected']['range'] ?? 0) === 1 && Ingest::rejectedSummary($r3['rejected']) === 'range:1');
    // 1.2.2: each message is checked on its own. A bad MMSI, a too old message or a nested value where a number is
    // expected are counted with their reason; the rest of the batch is kept.
    $t1 = $now + 7 * 3600;
    $r4 = (new Ingest($t1))->process([
        ['mmsi' => 0, 'type' => 1, 'rxuxtime' => $t1],
        ['mmsi' => 900000051, 'type' => 1, 'rxuxtime' => $t1 - 500 * 86400, 'lat' => 51.95, 'lon' => 4.48],
        ['mmsi' => 900000051, 'type' => 1, 'rxuxtime' => $t1, 'lat' => ['x' => 1], 'lon' => 4.48, 'speed' => [1]],
        ['mmsi' => 900000051, 'type' => 5, 'rxuxtime' => $t1, 'shipname' => 'KEPT', 'to_bow' => ['a'], 'to_stern' => 10],
        ['mmsi' => 900000052, 'type' => 1, 'rxuxtime' => $t1, 'lat' => 51.95, 'lon' => 4.48, 'signalpower' => INF],
    ]);
    check('bad messages rejected one by one', $r4['accepted'] === 3 && ($r4['rejected']['mmsi'] ?? 0) === 1
        && ($r4['rejected']['time'] ?? 0) === 1 && Ingest::rejectedSummary($r4['rejected']) === 'mmsi:1,time:1'
        && Db::value('SELECT name FROM vessel WHERE mmsi = 900000051') === 'KEPT'
        && Db::value('SELECT length_m FROM vessel WHERE mmsi = 900000051') === null
        && (int) Db::value('SELECT COUNT(*) FROM vessel WHERE mmsi = 900000052') === 1);
    check('nested values dropped', Ingest::flat(['mmsi' => 1, 'lat' => [1], 'x' => null, 'y' => NAN]) === ['mmsi' => 1, 'x' => null]);
    // 1.2.2: a late static message (older than the last one received) only fills gaps.
    $r5 = static fn (int $t, array $m): array => (new Ingest($t1 + 600))->process([$m + ['mmsi' => 900000053, 'rxuxtime' => $t]]);
    $r5($t1 + 300, ['type' => 5, 'shipname' => 'NEW NAME', 'destination' => 'ROTTERDAM']);
    $r5($t1 + 100, ['type' => 5, 'shipname' => 'OLD NAME', 'destination' => 'ANTWERP', 'to_bow' => 50, 'to_stern' => 20]);
    $lv = Db::one('SELECT name, destination, length_m FROM vessel WHERE mmsi = 900000053');
    check('late static does not overwrite', $lv['name'] === 'NEW NAME' && $lv['destination'] === 'ROTTERDAM' && (int) $lv['length_m'] === 70
        && (int) Db::value('SELECT COUNT(*) FROM destination_change WHERE mmsi = 900000053') === 0);
    $r5($t1 + 400, ['type' => 5, 'shipname' => 'NEWER', 'destination' => 'HAMBURG']);
    check('newer static still updates', Db::value('SELECT name FROM vessel WHERE mmsi = 900000053') === 'NEWER'
        && (int) Db::value('SELECT COUNT(*) FROM destination_change WHERE mmsi = 900000053') === 1);
    // 1.2.2: the exit of a passage never goes back in time, even when the late position comes in a later batch.
    $pos = static fn (int $t, float $lat): array => ['mmsi' => 900000054, 'type' => 1, 'rxuxtime' => $t, 'lat' => $lat, 'lon' => 4.48, 'speed' => 5];
    (new Ingest($t1 + 300))->process([$pos($t1, 51.90), $pos($t1 + 300, 51.92)]);
    (new Ingest($t1 + 360))->process([$pos($t1 + 120, 51.91)]);
    $lp = Db::one('SELECT exit_lat, exit_ts, end_ts FROM passage WHERE mmsi = 900000054');
    check('passage exit monotonic across batches', (float) $lp['exit_lat'] === 51.92 && (int) $lp['exit_ts'] === $t1 + 300 && (int) $lp['end_ts'] === $t1 + 300);
    $hk = Destinations::canonical('HAMBURG', Destinations::map());
    check('port list from destination history', array_column(AISSeaStats\Insights::portVessels($hk, $t1), 'mmsi') == [900000053]
        && AISSeaStats\Insights::portVessels('NOWHERE', $t1) === []);
    check('top speed dated', (int) Db::value('SELECT max_speed_ts FROM vessel WHERE mmsi = 900000054') === $t1);
    // 1.2.2: deleting a vessel removes its range records too and recomputes the hourly furthest distance.
    $tg = $t1 + 900;
    (new Ingest($tg))->process([['mmsi' => 900000055, 'type' => 1, 'rxuxtime' => $tg, 'lat' => 52.40, 'lon' => 4.48]]);
    (new Ingest($tg + 60))->process([['mmsi' => 900000055, 'type' => 1, 'rxuxtime' => $tg + 60, 'lat' => 52.401, 'lon' => 4.48]]);
    $hg = intdiv($tg, 3600) * 3600;
    $before = (float) Db::value('SELECT max_dist_nm FROM stats_hourly WHERE hour_ts = ?', [$hg]);
    check('delete vessel known', DataReset::vessel(900000055) && !DataReset::vessel(900000055));
    $after = Db::value('SELECT max_dist_nm FROM stats_hourly WHERE hour_ts = ?', [$hg]);
    check('delete vessel clears its traces', $before > 25 && ($after === null || (float) $after < 5)
        && (int) Db::value('SELECT COUNT(*) FROM range_polar WHERE mmsi = 900000055') === 0
        && (int) Db::value('SELECT COUNT(*) FROM passage WHERE mmsi = 900000055') === 0
        && (int) Db::value('SELECT COUNT(*) FROM position WHERE mmsi = 900000055') === 0);
    // Destinations grouped in SQL with the dictionary.
    Db::run("UPDATE vessel SET destination = 'SAINT-MALO' WHERE mmsi = 244030470");
    Db::run("UPDATE vessel SET destination = 'Q' WHERE mmsi = 227000001");
    [$dsql, $dparams] = Destinations::sql($map);
    check('dest sql alias', Db::value("SELECT {$dsql} FROM vessel WHERE mmsi = 244030470", $dparams) === 'FRSML');
    check('dest sql junk', Db::value("SELECT {$dsql} FROM vessel WHERE mmsi = 227000001", $dparams) === '?');
    // Photos: Commons empty for the IMO, then Wikidata by IMO finds an image.
    AISSeaStats\Db::pdo()->exec('TRUNCATE TABLE photo_lookup');
    AISSeaStats\Db::pdo()->exec('TRUNCATE TABLE vessel_photo');
    $calls = [];
    AISSeaStats\Enrich::$http = static function (string $url) use (&$calls, $commons): string {
        $calls[] = $url;
        if (str_contains($url, 'gcmtitle=Category%3AIMO')) { return '{"query":{"pages":[]}}'; }
        if (str_contains($url, 'haswbstatement%3AP458%3D9074729')) { return '{"query":{"search":[{"title":"Q42"}]}}'; }
        if (str_contains($url, 'wbgetclaims')) { return '{"claims":{"P18":[{"mainsnak":{"datavalue":{"value":"Ship.jpg"}}}]}}'; }
        if (str_contains($url, 'titles=File%3AShip.jpg')) { return json_encode($commons); }
        return '{}';
    };
    $ph = AISSeaStats\Enrich::photo(244030470, 9074729);
    check('photo via wikidata', $ph !== null && $ph['source'] === 'wikidata' && count($calls) === 4);
    $n = count($calls);
    $ph = AISSeaStats\Enrich::photo(244030470, 9074729);
    check('photo cached', $ph !== null && count($calls) === $n);
    AISSeaStats\Enrich::$http = static fn (string $url): false => false;
    check('network error: no photo, no crash', AISSeaStats\Enrich::photo(211000001, null) === null);
    AISSeaStats\Db::run('INSERT INTO vessel_photo (mmsi, mime, width, height, data, credit, uploaded_at) VALUES (?,?,?,?,?,?,?)',
        [244030470, 'image/png', 16, 16, 'x', 'Me', 1]);
    $ph = AISSeaStats\Enrich::photo(244030470, 9074729);
    check('local photo has priority', $ph !== null && $ph['source'] === 'local' && $ph['author'] === 'Me');
    AISSeaStats\Enrich::$http = null;

    // Alerts: one alert after the silence threshold, none repeated, one recovery message.
    $sent = [];
    Alert::$http = static function (string $url, string $body, array $headers, string $method) use (&$sent): array {
        $sent[] = [$url, json_decode($body, true), $method];
        return str_contains($url, 'api.telegram.org') ? [200, '{"ok":true}'] : [200, 'ok'];
    };
    $mails = [];
    Alert::$mailer = static function (array $cfg, string $subject, string $body) use (&$mails): void { $mails[] = [$cfg['to'], $subject]; };
    $cfg = Alert::fromForm(['alert_enabled' => '1', 'alert_after_min' => '30', 'ntfy_url' => 'https://ntfy.sh/', 'ntfy_topic' => 'ais-test_1',
        'telegram_token' => '123456:ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'telegram_chat' => '-100123', 'webhook_url' => 'https://hooks.example/x?token=1',
        'smtp_host' => 'smtp.example.com', 'smtp_port' => '587', 'smtp_security' => 'starttls', 'smtp_from' => 'st@example.com',
        'smtp_to' => 'a@example.com, bad, b@example.com', 'heartbeat_url' => 'https://hc.example/ping'], Alert::defaults(), 'fr');
    check('alert form parsed', $cfg['email']['to'] === 'a@example.com, b@example.com' && $cfg['ntfy']['url'] === 'https://ntfy.sh'
        && Alert::configured($cfg) === ['ntfy', 'telegram', 'webhook', 'email']);
    $kept = Alert::fromForm(['telegram_chat' => '42'], $cfg, 'fr');
    check('alert secrets kept when left empty', $kept['telegram']['token'] === $cfg['telegram']['token'] && !$kept['enabled']);
    check('alert secret cleared', Alert::fromForm(['telegram_token_clear' => '1'], $cfg, 'fr')['telegram']['token'] === '');
    $bad = false;
    try { Alert::fromForm(['webhook_url' => 'javascript:alert(1)'], $cfg, 'fr'); } catch (InvalidArgumentException $e) { $bad = $e->getMessage() === 'webhook_url'; }
    check('alert bad url rejected', $bad);
    Settings::set('alerts', $cfg);
    Settings::set('alert_state', null);
    $last = Alert::lastMessage();
    check('alert: nothing while fresh', Alert::check($last + 600) === null && count($sent) === 1 && $sent[0][2] === 'GET'); // heartbeat only
    $sent = [];
    check('alert: down after threshold', Alert::check($last + 31 * 60) === 'down' && count($sent) === 3 && count($mails) === 1);
    check('alert: ntfy json', $sent[0][0] === 'https://ntfy.sh/' && $sent[0][1]['topic'] === 'ais-test_1' && preg_match('/31\s?min/u', $sent[0][1]['message']) === 1);
    check('alert: french text', str_contains($mails[0][1], 'plus de données AIS'));
    check('alert: not repeated', Alert::check($last + 45 * 60) === null && count($sent) === 3);
    Db::run('UPDATE vessel SET last_seen = ? WHERE mmsi = 244030470', [$last + 50 * 60]);
    $ev = Alert::check($last + 51 * 60);
    $hook = array_values(array_filter($sent, static fn ($x) => str_starts_with($x[0], 'https://hooks.example/')));
    check('alert: recovery', $ev === 'up' && count($mails) === 2 && count($hook) === 2 && $hook[1][1]['event'] === 'up'
        && preg_match('/50\s?min/u', $hook[1][1]['text']) === 1);
    Settings::set('alert_state', null);
    $prevLog = ini_set('error_log', '/dev/null');
    Alert::$http = static fn (): array => [500, 'boom'];
    Alert::$mailer = static function (): void { throw new RuntimeException('smtp down'); };
    Db::run('UPDATE vessel SET last_seen = ? WHERE mmsi = 244030470', [$last]);
    Alert::check($last + 40 * 60);
    $st = Alert::state();
    check('alert: all channels failed, retried later', !$st['down'] && $st['retry'] > 0 && $st['results']['email'] === 'smtp down' && str_starts_with((string) $st['results']['ntfy'], 'HTTP 500'));
    ini_set('error_log', (string) $prevLog);
    Settings::set('alerts', null);
    Alert::$http = null;
    Alert::$mailer = null;

    // 1.1.0 statistics, on controlled data (2024) after emptying the tables they read.
    foreach (['stats_hourly', 'stats_daily', 'vessel_daily', 'vessel_hourly', 'passage', 'range_polar'] as $t) {
        Db::pdo()->exec("TRUNCATE TABLE {$t}");
    }
    $utc = new DateTimeZone('UTC');
    // Distance bands: < 20, 20-50, >= 50 NM, unknown; per month a vessel counts once, at its furthest.
    Ingest::bulk('INSERT INTO vessel_daily (day, mmsi, msgs, max_dist_nm) VALUES %s', [
        ['2024-01-10', 900000001, 1, 5], ['2024-01-10', 900000002, 1, 25], ['2024-01-10', 900000003, 1, 60],
        ['2024-01-10', 900000004, 1, null], ['2024-01-11', 900000001, 1, 70],
    ]);
    check('bands by day', (Stats::bandsByDay('2024-01-01')['2024-01-10'] ?? null) === [1, 1, 1, 1]);
    check('bands by month', (Stats::bandsByMonth('2024-01-01')['2024-01'] ?? null) === [0, 1, 2, 1]);
    // The hourly distance is recorded by ingestion (about 4.6 NM from the station).
    $h0 = 1790100000;
    (new Ingest($h0))->process([['mmsi' => 900000009, 'type' => 1, 'rxuxtime' => $h0, 'lat' => 52.0, 'lon' => 4.4792]]);
    $hb = Stats::bandsByHour(intdiv($h0, 3600) * 3600);
    check('bands by hour from ingestion', ($hb[intdiv($h0, 3600) * 3600] ?? null) === [1, 0, 0, 0]
        && abs((float) Db::value('SELECT max_dist_nm FROM vessel_hourly WHERE mmsi = 900000009') - 4.6) < 0.2);
    // Propagation: 20 ordinary days at 30 NM, then 100 NM with 3 vessels beyond 45 NM (event), then 100 NM with only 2 (no event).
    $daily = [];
    for ($i = 1; $i <= 20; $i++) {
        $daily[] = [sprintf('2024-02-%02d', $i), 50, 1000, 30];
    }
    $daily[] = ['2024-02-21', 50, 1000, 100];
    $daily[] = ['2024-02-22', 50, 1000, 100];
    Ingest::bulk('INSERT INTO stats_daily (day, vessels, msgs, max_dist_nm) VALUES %s', $daily);
    Ingest::bulk('INSERT INTO vessel_daily (day, mmsi, msgs, max_dist_nm) VALUES %s', [
        ['2024-02-21', 900000001, 1, 60], ['2024-02-21', 900000002, 1, 70], ['2024-02-21', 900000003, 1, 100], ['2024-02-21', 900000004, 1, 10],
        ['2024-02-22', 900000001, 1, 90], ['2024-02-22', 900000002, 1, 100], ['2024-02-22', 900000003, 1, 12],
    ]);
    $ev = Stats::propagation(new DateTimeImmutable('2024-02-15', $utc), new DateTimeImmutable('2024-02-22', $utc));
    check('propagation day detected', count($ev) === 1 && $ev[0]['t'] === '2024-02-21' && $ev[0]['usual'] === 30.0 && $ev[0]['far'] === 3 && $ev[0]['threshold'] === 45.0);
    check('median', Stats::median([3.0, 1.0, 2.0]) === 2.0 && Stats::median([4.0, 1.0, 2.0, 3.0]) === 2.5);
    // Furthest vessels, with day and direction of the record (sector 31 = 310-320°, north-west).
    Ingest::bulk('INSERT INTO range_polar (day, sector, max_dist_nm, mmsi) VALUES %s',
        [['2024-02-21', 31, 100, 900000003], ['2024-02-21', 4, 70, 900000002], ['2024-02-20', 31, 20, 900000003]]);
    $far = Stats::furthest('2024-02-01');
    check('furthest vessels', count($far) === 3 && $far[0]['mmsi'] === 900000003 && $far[0]['dist'] === 100.0
        && $far[0]['day'] === '2024-02-21' && $far[0]['dir'] === 'NW' && $far[0]['ts'] === null);
    // 1.1.1: who set each sector's record and when; a time off the record's day (approximate backfill) is not shown.
    $rt = (int) (new DateTimeImmutable('2024-02-21 10:15', $utc))->getTimestamp();
    Db::run("UPDATE range_polar SET ts = ? WHERE day = '2024-02-21' AND sector = 31", [$rt]);
    Db::run("UPDATE range_polar SET ts = ? WHERE day = '2024-02-21' AND sector = 4", [$rt + 86400]);
    $recs = Stats::sectorRecords('2024-02-01', $utc);
    check('sector records', count($recs) === 36 && $recs[31]['mmsi'] === 900000003 && $recs[31]['day'] === '2024-02-21'
        && $recs[31]['ts'] === $rt && $recs[4]['mmsi'] === 900000002 && $recs[4]['ts'] === null && $recs[5] === null);
    check('sector records since a day', Stats::sectorRecords('2024-02-22', $utc)[31] === null);
    check('furthest vessel time', Stats::furthest('2024-02-01', $utc)[0]['ts'] === $rt);
    $late = (int) (new DateTimeImmutable('2024-02-20 23:30', $utc))->getTimestamp(); // 21 Feb 00:30 in Paris
    check('record time on its day', Stats::timeOnDay($late, '2024-02-21', new DateTimeZone('Europe/Paris')) === $late
        && Stats::timeOnDay($late, '2024-02-21', $utc) === null && Stats::timeOnDay(null, '2024-02-21', $utc) === null);
    // Ingestion keeps the time of the furthest position of the day and sector, across batches.
    foreach ([[100, 52.05], [1000, 52.08], [2000, 52.06]] as [$dt, $la]) {
        (new Ingest($h0 + $dt))->process([['mmsi' => 900000020, 'type' => 1, 'rxuxtime' => $h0 + $dt, 'lat' => $la, 'lon' => 4.4792]]);
    }
    $rec0 = Db::one('SELECT mmsi, ts FROM range_polar WHERE sector = 0 ORDER BY max_dist_nm DESC LIMIT 1');
    check('record time from ingestion', $rec0 !== null && (int) $rec0['mmsi'] === 900000020 && (int) $rec0['ts'] === $h0 + 1000);
    // Time between passages: A every 10 h (1 h long, so 9 h away), B irregular, C only 3 passages.
    Ingest::bulk('INSERT IGNORE INTO vessel (mmsi, name, vclass, first_seen, last_seen) VALUES %s',
        [[900000011, 'REGULAR', 'A', 1, 1], [900000012, 'IRREGULAR', 'A', 1, 1], [900000013, 'RARE', 'A', 1, 1]]);
    $t0 = 1704067200; // 2024-01-01 00:00 UTC, a Monday
    $passRows = [];
    foreach ([0, 10, 20, 30, 40] as $hh) {
        $passRows[] = [900000011, $t0 + $hh * 3600, $t0 + ($hh + 1) * 3600, 1];
    }
    foreach ([0, 3, 24, 30, 71] as $hh) {
        $passRows[] = [900000012, $t0 + $hh * 3600, $t0 + ($hh + 1) * 3600, 1];
    }
    foreach ([0, 10, 20] as $hh) {
        $passRows[] = [900000013, $t0 + $hh * 3600, $t0 + ($hh + 1) * 3600, 1];
    }
    Ingest::bulk('INSERT INTO passage (mmsi, start_ts, end_ts, closed) VALUES %s', $passRows);
    $reg = Stats::regulars($t0 - 1);
    check('regulars ranked by regularity', count($reg) === 2 && $reg[0]['mmsi'] === 900000011 && $reg[0]['avg'] === 32400
        && $reg[0]['sd'] === 0 && $reg[0]['passages'] === 5 && $reg[0]['name'] === 'REGULAR' && $reg[1]['mmsi'] === 900000012);
    // 1.1.2: regulars by page; a page past the end gives the last page.
    $rp = Stats::regularsPage($t0 - 1, 10, 0);
    check('regulars page', $rp['total'] === 2 && $rp['page'] === 0 && $rp['limit'] === 10 && count($rp['rows']) === 2
        && $rp['rows'][0]['mmsi'] === 900000011 && !isset($rp['rows'][0]['_total']));
    $rp = Stats::regularsPage($t0 - 1, 10, 5);
    check('regulars page past the end', $rp['page'] === 0 && count($rp['rows']) === 2);
    // 1.1.5: route path = the most typical real track (medoid), not an average and not an odd track.
    $river = static fn (float $lat): float => 6.2 + 0.03 * sin(($lat - 49.25) * 40);
    $mk = static function (bool $odd) use ($river): array {
        $t = [];
        for ($i = 0; $i <= 60; $i++) {
            $lat = 49.25 + 0.3 * $i / 60;
            $t[] = [$lat, $river($lat) + ($odd && $i === 30 ? 0.08 : 0.0003 * sin($i))];
        }
        return $t;
    };
    $path = Stats::routePath([$mk(true), $mk(false), $mk(false), $mk(false)]);
    $off = 0.0;
    foreach ($path ?? [] as $pt) {
        $off = max($off, abs($pt[1] - $river($pt[0])));
    }
    check('route path follows the river', $path !== null && count($path) === 64 && $off < 0.002
        && abs($path[0][0] - 49.25) < 0.001 && abs($path[63][0] - 49.55) < 0.001);
    check('route path needs a real track', Stats::routePath([[[49.0, 6.0], [49.0001, 6.0]]]) === null && Stats::routePath([]) === null);
    $rs = Stats::resampleTrack([[49.0, 6.0], [49.1, 6.0]], 3);
    check('track resampled evenly', $rs !== null && abs($rs[1][0] - 49.05) < 1e-9 && abs($rs[2][0] - 49.1) < 1e-9);
    // 1.1.6: login throttling, setup code, allow-list, public position.
    Db::pdo()->exec('DELETE FROM login_attempt');
    $gt = 1800000000;
    for ($i = 0; $i < 9; $i++) {
        LoginGuard::failed('192.0.2.10', $gt + $i);
    }
    check('login not locked under the limit', LoginGuard::lockedFor('192.0.2.10', $gt + 20) === 0);
    LoginGuard::failed('192.0.2.10', $gt + 10);
    $w = LoginGuard::lockedFor('192.0.2.10', $gt + 20);
    check('login locked after 10 failures', $w > 0 && $w <= LoginGuard::WINDOW_S && LoginGuard::lockedFor('192.0.2.11', $gt + 20) === 0);
    check('login lock ends', LoginGuard::lockedFor('192.0.2.10', $gt + 10 + LoginGuard::WINDOW_S + 1) === 0);
    LoginGuard::succeeded('192.0.2.10');
    check('login success forgets failures', LoginGuard::lockedFor('192.0.2.10', $gt + 20) === 0);
    for ($i = 0; $i < 100; $i++) {
        LoginGuard::failed('198.51.100.' . ($i % 50), $gt + $i);
    }
    check('login locked for everybody past the total', LoginGuard::lockedFor('203.0.113.1', $gt + 120) > 0);
    LoginGuard::clear();
    check('login lock cleared', LoginGuard::lockedFor('203.0.113.1', $gt + 120) === 0);
    $wasDone = Settings::get('setup_done');
    Settings::set('setup_done', false);
    Db::run("DELETE FROM setting WHERE name IN ('setup_code', 'setup_claim')");
    $sc = AISSeaStats\SetupCode::current();
    check('setup code', is_string($sc) && preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $sc) === 1 && AISSeaStats\SetupCode::current() === $sc
        && AISSeaStats\SetupCode::check(strtolower(str_replace('-', ' ', $sc))) && !AISSeaStats\SetupCode::check('') && !AISSeaStats\SetupCode::check('ABCD-EFGH'));
    check('setup claimed once', AISSeaStats\SetupCode::claim() && !AISSeaStats\SetupCode::claim());
    AISSeaStats\SetupCode::release();
    AISSeaStats\SetupCode::forget();
    Settings::set('setup_done', true);
    check('setup code gone once set up', AISSeaStats\SetupCode::current() === null);
    Settings::set('setup_done', (bool) $wasDone);
    check('allow-list prefixes', Net::ipAllowed('192.168.1.7', '192.168.1.0/24') && !Net::ipAllowed('8.8.8.8', '192.168.1.0/')
        && !Net::ipAllowed('8.8.8.8', '192.168.1.0/abc') && !Net::ipAllowed('8.8.8.8', '10.0.0.0/-8') && Net::parseCidr('10.0.0.0/33') === null
        && Net::ipAllowed('2001:db8:1::1', 'x, 2001:db8::/32') && Net::ipAllowed('10.0.0.5', '10.0.0.5') && !Net::ipAllowed('10.0.0.6', '10.0.0.5'));
    $keepLat = Settings::get('station_lat');
    $keepLon = Settings::get('station_lon');
    Settings::set('station_lat', 51.922512);
    Settings::set('station_lon', 4.479234);
    Settings::set('public_position_round', true);
    $ps = Settings::publicStation();
    Settings::set('public_position_round', false);
    check('public position rounded', $ps === ['lat' => 51.92, 'lon' => 4.48] && Settings::publicStation()['lat'] === 51.922512);
    Settings::set('station_lat', $keepLat);
    Settings::set('station_lon', $keepLon);
    check('page sizes', Stats::pageSize(50) === 50 && Stats::pageSize('100') === 100 && Stats::pageSize(7) === 10 && Stats::pageSize(null) === 10);
    $pg = Stats::paged('SELECT mmsi, COUNT(*) OVER () AS _total FROM vessel WHERE mmsi BETWEEN 900000011 AND 900000013 ORDER BY mmsi', [], 10, 0);
    check('paged query', $pg['total'] === 3 && count($pg['rows']) === 3 && array_keys($pg['rows'][0]) === ['mmsi']);
    $g = Stats::vesselGaps(900000011);
    check('vessel gaps', $g !== null && $g['count'] === 4 && $g['avg'] === 32400 && $g['min'] === 32400 && $g['max'] === 32400);
    check('gaps of a single passage', Stats::gapStats(Stats::gapsOf([['start_ts' => 1, 'end_ts' => 2]])) === null);
    // Reception: 48 h from Monday 00:00 UTC, nothing received at 05:00, 06:00 and 07:00 on the first day.
    $hours = [];
    for ($i = 0; $i < 48; $i++) {
        if ($i < 5 || $i > 7) {
            $hours[] = [$t0 + $i * 3600, 10, 3];
        }
    }
    Db::pdo()->exec('TRUNCATE TABLE stats_hourly'); // drop the hour written by the ingestion test above
    Ingest::bulk('INSERT INTO stats_hourly (hour_ts, msgs, vessels) VALUES %s', $hours);
    $up = Stats::uptime(2, 2, $t0 + 47 * 3600 + 60, $utc); // Tuesday 23:01: 47 hours completed
    check('uptime share and gaps', $up['hours'] === 47 && $up['ok_hours'] === 44 && $up['uptime'] === 93.6
        && $up['gaps_total'] === 1 && $up['longest'] === 3 && $up['gaps'][0]['from'] === $t0 + 5 * 3600);
    check('uptime strip', count($up['strip']) === 2 && $up['strip'][0]['day'] === '2024-01-01'
        && $up['strip'][0]['cells'][4] === 'ok' && $up['strip'][0]['cells'][5] === 'none' && $up['strip'][1]['cells'][23] === 'ok');
    $hm = Stats::heatmap($t0, $utc);
    check('heatmap by weekday and hour', $hm['hours'] === 45 && $hm['cells'][0][0] === 3.0 && $hm['cells'][0][5] === null
        && $hm['cells'][1][5] === 3.0 && $hm['cells'][2][0] === null && $hm['max'] === 3.0);
    // Records, signal by distance, constellation (1.2.0).
    $rec = AISSeaStats\Insights::records(Settings::timezone());
    check('records', is_array($rec['furthest']) && $rec['furthest']['dist'] > 0 && is_array($rec['first']) && $rec['since'] > 0
        && array_key_exists('busiest_day', $rec) && ($rec['fastest'] === null || $rec['fastest']['speed'] <= 50));
    Db::pdo()->exec('TRUNCATE TABLE signal_band');
    Db::run("INSERT INTO signal_band (day, bin, octant, n, sig_sum, sig_min, sig_max) VALUES
        ('2030-01-01', 0, 0, 10, -100, -15, -5), ('2030-01-01', 0, 2, 10, -200, -25, -15), ('2030-01-01', 5, 0, 2, -60, -31, -29)");
    $sg = AISSeaStats\Insights::signal('2030-01-01');
    check('signal by distance', count($sg['bins']) === 1 && $sg['bins'][0]['d'] === 1.0 && $sg['bins'][0]['avg'] === -15.0
        && $sg['bins'][0]['min'] === -25.0 && $sg['bins'][0]['n'] === 20 && $sg['sectors'][2][0]['avg'] === -20.0 && $sg['sectors'][1] === []);
    Db::pdo()->exec('TRUNCATE TABLE signal_band');
    Db::pdo()->exec('TRUNCATE TABLE destination_change');
    $dcTs = time();
    Db::run("INSERT INTO destination_change (ts, mmsi, old_dest, new_dest) VALUES (?, 244030470, 'FR SML', 'JEJER'), (?, 227000001, 'FRSML', 'JE JER'),
        (?, 227000001, 'JEJER', 'FRSML'), (?, 227000002, '0', 'JEJER')", [$dcTs, $dcTs, $dcTs, $dcTs]);
    $pt = AISSeaStats\Insights::ports($dcTs - 10, 10);
    $l0 = $pt['links'][0] ?? [];
    check('ports network', count($pt['nodes']) === 2 && $pt['since'] === $dcTs && count($pt['links']) === 2
        && $l0['from'] === 'FRSML' && $l0['to'] === 'JEJER' && $l0['n'] === 2);
    check('ports link vessels', count(AISSeaStats\Insights::linkVessels('FRSML', 'JEJER', $dcTs - 10)) === 2);
    Db::pdo()->exec('TRUNCATE TABLE destination_change');
    $dst = AISSeaStats\Insights::destinations(0, 10);
    check('destinations constellation', $dst['mode'] === 'dest' && $dst['nodes'] !== [] && isset($dst['nodes'][0]['types'][0]['cat'])
        && !in_array('?', array_column($dst['nodes'], 'key'), true) && AISSeaStats\Insights::destinations(0, 7)['top'] === 20);

    // UN/LOCODE port names, downloaded on demand (1.2.0).
    $csv = "Change,Country,Location,Name,NameWoDiacritics,Subdivision,Status,Function,Date,IATA,Coordinates,Remarks\n"
        . ",NL,RTM,Rotterdam,Rotterdam,ZH,AI,12345---,0307,,5155N 00430E,\n"
        . ",FR,SML,Saint-Malo,Saint-Malo,35,AI,1-3-----,0601,,4839N 00201W,\n"
        . ",FR,PAR,Paris,Paris,75,AI,--34----,0307,,,\n"
        . ",XX,<b>,\"Bad, \"\"code\"\"\",x,,,1-------,,,,\n";
    $pn = AISSeaStats\PortNames::parse($csv);
    check('port names parsed (ports only)', $pn === ['NLRTM' => 'Rotterdam', 'FRSML' => 'Saint-Malo']);
    $bad = false;
    try { AISSeaStats\PortNames::parse("a,b\n1,2\n"); } catch (RuntimeException $e) { $bad = str_contains($e->getMessage(), 'format'); }
    check('port names: unexpected file refused', $bad);
    $big = $csv;
    for ($i = 0; $i < 1200; $i++) {
        $big .= ',ZZ,' . sprintf('%03d', $i % 1000) . ($i >= 1000 ? 'X' : '') . ',Port ' . $i . ',,,,1-------,,,,' . "\n";
    }
    AISSeaStats\PortNames::$fetch = static fn (string $url): string => $big;
    $nPorts = AISSeaStats\PortNames::import();
    check('port names imported', $nPorts > 1000 && AISSeaStats\PortNames::status()['count'] === $nPorts && AISSeaStats\PortNames::name('NLRTM') === 'Rotterdam');
    $keepDict = Settings::get('dest_aliases');
    Settings::set('dest_aliases', [['to' => 'ST MALO PORT', 'from' => ['FRSML']], ['to' => 'NLRTM', 'from' => ['ROTTERDAM']]]);
    $pmap = Destinations::map();
    check('port names in labels, dictionary first', Destinations::label('NLRTM', 'NL RTM', $pmap) === 'Rotterdam'
        && Destinations::label('STMALOPORT', 'x', $pmap) === 'ST MALO PORT' && Destinations::label('ZZ999', 'zz', $pmap) === 'Port 999'
        && Destinations::label('ABCDE', 'abc de', $pmap) === 'ABCDE');
    Settings::set('dest_aliases', $keepDict);
    AISSeaStats\PortNames::$fetch = static fn (string $url): string => $csv;
    $kept = false;
    try { AISSeaStats\PortNames::import(); } catch (RuntimeException $e) { $kept = AISSeaStats\PortNames::status()['count'] === $nPorts; }
    check('port names: a short file keeps the list', $kept);
    AISSeaStats\PortNames::clear();
    AISSeaStats\PortNames::$fetch = null;
    check('port names cleared', AISSeaStats\PortNames::status()['count'] === 0);

    // 1.2.1: a vessel seen pushing keeps the mark; aids to navigation keep their kind; transmitters by kind.
    $t121 = $now + 7 * 3600;
    (new Ingest($t121))->process([
        ['mmsi' => 366994190, 'type' => 1, 'status' => 12, 'rxuxtime' => $t121, 'lat' => 51.91, 'lon' => 4.40, 'speed' => 5.5],
        ['mmsi' => 366994191, 'type' => 1, 'status' => 0, 'rxuxtime' => $t121, 'lat' => 51.91, 'lon' => 4.41, 'speed' => 5.5],
        ['mmsi' => 992271999, 'type' => 21, 'aid_type' => 9, 'name' => 'NORTH CARDINAL', 'rxuxtime' => $t121, 'lat' => 51.93, 'lon' => 4.45],
        ['mmsi' => 2442999, 'type' => 4, 'rxuxtime' => $t121, 'lat' => 51.95, 'lon' => 4.20],
    ]);
    (new Ingest($t121 + 60))->process([['mmsi' => 366994190, 'type' => 1, 'status' => 0, 'rxuxtime' => $t121 + 60, 'lat' => 51.912, 'lon' => 4.40]]);
    check('pusher mark kept', (int) Db::value('SELECT pusher FROM vessel WHERE mmsi = 366994190') === 1
        && (int) Db::value('SELECT pusher FROM vessel WHERE mmsi = 366994191') === 0);
    check('aid type stored', (int) Db::value('SELECT aid_type FROM vessel WHERE mmsi = 992271999') === 9
        && AISSeaStats\Insights::aidGroup(9) === 'cardinal' && AISSeaStats\Insights::aidGroup(null) === 'unspecified' && AISSeaStats\Insights::aidGroup(31) === 'light_vessel');
    $txs = AISSeaStats\Insights::transmitters();
    $pageAll = (int) Db::value("SELECT COUNT(*) FROM vessel WHERE vclass NOT IN ('BASE','ATON')");
    $total = (int) Db::value('SELECT COUNT(*) FROM vessel');
    check('transmitters match the page', $txs['vessels'] === $pageAll && $txs['vessels'] + $txs['infra'] === $total
        && $txs['kinds']['aton']['n'] >= 1 && $txs['kinds']['base']['n'] >= 1 && ($txs['aids']['cardinal'] ?? 0) >= 1
        && $txs['kinds']['aton']['rows'][0]['aid'] !== null);
    Db::run('UPDATE vessel SET length_m = 216, shiptype = 0 WHERE mmsi IN (366994190, 366994191)');
    (new Worker())->updateTags(0);
    check('tags: pusher not very large', !str_contains((string) Db::value('SELECT tags FROM vessel WHERE mmsi = 366994190'), 'large')
        && str_contains((string) Db::value('SELECT tags FROM vessel WHERE mmsi = 366994191'), 'large'));
    $recL = AISSeaStats\Insights::records(Settings::timezone())['largest'];
    check('records: largest is not a pusher', $recL !== null && $recL['mmsi'] !== 366994190);
    Db::run('DELETE FROM vessel WHERE mmsi IN (366994190, 366994191, 992271999, 2442999)');

    // Vessel alerts and summaries (1.2.0).
    $sent = [];
    Alert::$http = static function (string $url, string $body, array $headers, string $method) use (&$sent): array {
        $sent[] = [$url, json_decode($body, true), $method];
        return [200, 'ok'];
    };
    $keepAlerts = Settings::get('alerts');
    $keepUrl = Settings::get('public_url');
    Settings::set('alerts', Alert::fromForm(['ntfy_url' => 'https://ntfy.sh', 'ntfy_topic' => 'ais-v', 'webhook_url' => 'https://hooks.example/v'],
        Alert::defaults(), 'fr'));
    Settings::set('public_url', 'https://ais.example.org/');
    Settings::set('mqtt', ['enabled' => false]);
    $form = ['notify_vessel' => '1', 'trig_watchlist' => '1', 'trig_military' => '1', 'trig_emergency' => '1', 'trig_range_record' => '1',
        'route_reception_ntfy' => '1', 'route_vessel_ntfy' => '1', 'route_vessel_webhook' => '1', 'route_summary_webhook' => '1',
        'quiet_from' => '22:00', 'quiet_to' => '7:30', 'max_per_hour' => '10', 'sum_daily_at' => '20:00', 'sum_weekly_day' => '7', 'sum_weekly_at' => '20:00'];
    $nc = Notify::fromForm($form);
    check('notify form', $nc['vessel_enabled'] && $nc['triggers']['military'] && !$nc['triggers']['yacht'] && $nc['quiet']['to'] === '07:30'
        && $nc['routes']['vessel'] === ['ntfy', 'webhook'] && $nc['routes']['summary'] === ['webhook']);
    $bad = false;
    try { Notify::fromForm(['quiet_from' => '25:00'] + $form); } catch (InvalidArgumentException $e) { $bad = $e->getMessage() === 'quiet_from'; }
    check('notify form rejects a bad time', $bad);
    Settings::set('notify', $nc);
    $ac = Alert::config();
    check('notify channels per kind', Notify::channels('vessel', $ac) === ['ntfy', 'webhook'] && Notify::channels('summary', $ac) === ['webhook']
        && Notify::channels('reception', $ac) === ['ntfy'] && Notify::channels('test', $ac) === ['ntfy', 'webhook']);
    check('quiet hours across midnight', Notify::inQuiet('22:00', '07:00', '23:10') && Notify::inQuiet('22:00', '07:00', '06:59')
        && !Notify::inQuiet('22:00', '07:00', '07:00') && Notify::inQuiet('13:00', '14:00', '13:30') && !Notify::inQuiet('08:00', '08:00', '08:00'));
    // 1.2.4 (PR #6): flag emoji next to the country code.
    check('country flag emoji', Notify::countryFlag('pa') === "\u{1F1F5}\u{1F1E6}" && Notify::countryFlag('FR') === "\u{1F1EB}\u{1F1F7}"
        && Notify::countryFlag('') === '' && Notify::countryFlag('F1') === '' && Notify::countryFlag('FRA') === '');
    check('type categories as on the page', Notify::typeCat(35, 'A') === 'military' && Notify::typeCat(0, 'EMRG') === 'emergency'
        && Notify::typeCat(74, 'A') === 'cargo' && Notify::typeCat(0, 'B') === 'unknown');
    Db::pdo()->exec('TRUNCATE TABLE vessel_alert');
    $nNow = time();
    Db::run("INSERT INTO vessel (mmsi, name, shiptype, vclass, country, length_m, destination, tags, first_seen, last_seen, cur_passage_id, last_lat, last_lon)
             VALUES (900000101, 'TEST WARSHIP', 35, 'A', 'FR', 140, 'BREST', 'military', ?, ?, 555, 52.0, 4.2),
                    (970000101, NULL, 0, 'EMRG', NULL, NULL, NULL, 'emergency', ?, ?, 556, 51.95, 4.4),
                    (900000102, 'PLAIN', 70, 'A', 'NL', 120, NULL, '', ?, ?, 557, 51.9, 4.3)
             ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen), tags = VALUES(tags), cur_passage_id = VALUES(cur_passage_id)",
        [$nNow - 30 * 86400, $nNow, $nNow - 30 * 86400, $nNow, $nNow - 30 * 86400, $nNow]);
    $sent = [];
    check('vessel alerts sent once', Notify::vessels($nc, $ac, $nNow - 60, $nNow) === 2 && count($sent) === 4
        && Notify::vessels($nc, $ac, $nNow - 60, $nNow) === 0 && count($sent) === 4);
    $hook = array_values(array_filter($sent, static fn ($s) => str_contains($s[0], 'hooks.example') && ($s[1]['mmsi'] ?? 0) === 900000101))[0][1] ?? [];
    $ntfy = array_values(array_filter($sent, static fn ($s) => str_contains($s[0], 'ntfy.sh') && str_contains($s[1]['title'] ?? '', 'WARSHIP')))[0][1] ?? [];
    check('vessel alert payloads', ($hook['kind'] ?? '') === 'vessel' && ($hook['triggers'] ?? []) === ['military'] && ($hook['url'] ?? '') === 'https://ais.example.org/?mmsi=900000101'
        && str_contains((string) ($hook['message'] ?? ''), 'BREST') && str_contains((string) ($hook['message'] ?? ''), "\u{1F1EB}\u{1F1F7} FR") && ($ntfy['click'] ?? '') === 'https://ais.example.org/?mmsi=900000101'
        && ($ntfy['tags'] ?? []) === ['ship']);
    check('vessel alert logged per trigger and passage', (int) Db::value("SELECT COUNT(*) FROM vessel_alert WHERE mmsi = 900000101 AND trig = 'military' AND passage_id = 555 AND results = 'ok'") === 1);
    Db::run('UPDATE vessel SET cur_passage_id = 600 WHERE mmsi = 900000101');
    check('new passage alerts again', Notify::vessels($nc, $ac, $nNow - 60, $nNow + 60) === 1);
    $quiet = $nc;
    $quiet['quiet'] = ['enabled' => true, 'from' => '00:00', 'to' => '23:59'];
    Db::run('UPDATE vessel SET cur_passage_id = cur_passage_id + 100 WHERE mmsi IN (900000101, 970000101)');
    $sent = [];
    $q = Notify::vessels($quiet, $ac, $nNow - 60, $nNow + 120);
    $now2 = (new DateTimeImmutable('@' . ($nNow + 120)))->setTimezone(Settings::timezone())->format('H:i');
    check('quiet hours hold all but distress', $now2 === '23:59' || ($q === 1 && count($sent) === 2
        && (int) Db::value("SELECT COUNT(*) FROM vessel_alert WHERE mmsi = 900000101 AND results = 'quiet'") === 1));
    $cap = $nc;
    $cap['max_per_hour'] = 1;
    Db::run('UPDATE vessel SET cur_passage_id = cur_passage_id + 100 WHERE mmsi = 900000101');
    check('hourly cap', Notify::vessels($cap, $ac, $nNow - 60, $nNow + 180) === 0
        && (int) Db::value("SELECT COUNT(*) FROM vessel_alert WHERE results = 'capped'") === 1);
    // Range record: first value stored silently, then alerted at most every 30 minutes with the best value.
    Db::pdo()->exec('TRUNCATE TABLE range_polar');
    $day = Settings::localDay($nNow);
    Db::run('INSERT INTO range_polar (day, sector, max_dist_nm, mmsi, ts) VALUES (?, 4, 40.0, 900000101, ?)', [$day, $nNow]);
    $st = Notify::rangeRecord($nc, $ac, Notify::state() + ['record' => null], $nNow);
    $st['record'] = 40.0;
    $sent = [];
    Db::run('UPDATE range_polar SET max_dist_nm = 55.5 WHERE sector = 4');
    $st2 = Notify::rangeRecord($nc, $ac, $st, $nNow + 600);
    $st3 = Notify::rangeRecord($nc, $ac, $st2, $nNow + 1900);
    check('range record alert', $st2['record_alerted'] === 40.0 && $sent !== [] && count($sent) === 2 && $st3['record_alerted'] === 55.5
        && str_contains((string) $sent[0][1]['title'], '55,5') && ($sent[1][1]['trigger'] ?? '') === 'range_record');
    $first = Notify::rangeRecord($nc, $ac, ['record' => null, 'record_alerted' => null, 'record_ts' => 0] + Notify::state(), $nNow);
    check('first record stored silently', $first['record'] === 55.5 && count($sent) === 2);
    // Summaries: on webhook only, with the day's figures; daily at the set time, once.
    $sent = [];
    $local = (new DateTimeImmutable('@' . $nNow))->setTimezone(Settings::timezone());
    $res = Notify::sendSummary($ac, 'daily', $local->setTime(0, 0), $local, $nNow);
    check('summary sent on its channels', $res === ['webhook' => null] && count($sent) === 1 && ($sent[0][1]['kind'] ?? '') === 'summary'
        && ($sent[0][1]['data']['range'] ?? null) === 55.5 && str_contains((string) $sent[0][1]['message'], 'https://ais.example.org')
        && str_contains((string) $sent[0][1]['message'], "\u{1F1EB}\u{1F1F7} TEST WARSHIP"));
    $sum = $nc;
    $sum['summary']['daily'] = true;
    $sum['summary']['daily_at'] = '00:00';
    $sent = [];
    $s1 = Notify::summaries($sum, $ac, Notify::state(), $nNow);
    $s2 = Notify::summaries($sum, $ac, $s1, $nNow + 60);
    check('daily summary once a day', count($sent) === 1 && $s2['daily_last'] === $local->format('Y-m-d'));
    check('notify log grouped', count(Notify::log()) >= 4 && Notify::log(1)[0]['trigs'] !== '');
    Db::run('DELETE FROM vessel WHERE mmsi IN (900000101, 970000101, 900000102)');
    Db::pdo()->exec('TRUNCATE TABLE vessel_alert');
    Settings::set('alerts', $keepAlerts);
    Settings::set('public_url', $keepUrl);
    Settings::set('notify', null);
    Settings::set('notify_state', null);
    Alert::$http = null;

    // MQTT against a real broker when one is given (CI: Mosquitto on 127.0.0.1:1883).
    $mqHost = getenv('MQTT_TEST_HOST') ?: '';
    if ($mqHost !== '') {
        $mqPort = (int) (getenv('MQTT_TEST_PORT') ?: 1883);
        $mc = MqttPublisher::fromForm(['mqtt_enabled' => '1', 'mqtt_host' => $mqHost, 'mqtt_port' => (string) $mqPort, 'mqtt_discovery' => '1',
            'mqtt_tls_verify' => '1'], MqttPublisher::defaults());
        check('mqtt test publish', MqttPublisher::test($mc) === null);
        check('mqtt refused port reported', str_contains((string) MqttPublisher::test(['port' => 1] + $mc), 'cannot connect'));
        Settings::set('mqtt', $mc);
        $pub = new MqttPublisher();
        MqttPublisher::$current = $pub;
        $pub->tick(time());
        MqttPublisher::event(['event' => 'test', 'kind' => 'test', 'title' => 'unit test']);
        $mst = Settings::get('mqtt_status');
        check('mqtt worker tick', is_array($mst) && $mst['error'] === null);
        // Read back the retained state with a second client: subscribe is not in Mqtt, so use a raw socket.
        $fp = stream_socket_client('tcp://' . $mqHost . ':' . $mqPort, $en, $es, 5);
        $pk = static fn (int $h, string $b): string => chr($h) . Mqtt::remainingLength(strlen($b)) . $b;
        fwrite($fp, $pk(0x10, Mqtt::str('MQTT') . chr(4) . chr(2) . pack('n', 30) . Mqtt::str('aisseastats-test-sub')));
        fread($fp, 4);
        fwrite($fp, $pk(0x82, pack('n', 1) . Mqtt::str(MqttPublisher::base($mc) . '/state') . chr(0)));
        stream_set_timeout($fp, 3);
        $buf = '';
        $end = microtime(true) + 3;
        while (microtime(true) < $end && !str_contains($buf, '"reception"')) {
            $chunk = fread($fp, 8192);
            if ($chunk === false || $chunk === '') { break; }
            $buf .= $chunk;
        }
        fclose($fp);
        check('mqtt retained state', str_contains($buf, '"vessels_today"') && str_contains($buf, '"reception"'));
        $disc = MqttPublisher::discovery($mc);
        $one = json_decode((string) reset($disc), true);
        $rec = json_decode((string) $disc[array_values(array_filter(array_keys($disc), static fn ($k) => str_contains($k, '/range_record/')))[0]], true);
        check('mqtt range record statistics', ($rec['state_class'] ?? '') === 'measurement');
        check('mqtt discovery', count($disc) === 9 && str_starts_with((string) key($disc), 'homeassistant/sensor/aisseastats_')
            && ($one['availability_topic'] ?? '') === MqttPublisher::base($mc) . '/availability' && ($one['expire_after'] ?? 0) === 180);
        $disc2 = MqttPublisher::discovery(['expire_after' => 90] + $mc);
        check('mqtt expire setting', (json_decode((string) reset($disc2), true)['expire_after'] ?? 0) === 90);
        // 1.2.2: after a change of prefix or of discovery prefix, the old retained topics are deleted.
        $renamed = ['prefix' => 'aisseastats-renamed', 'discovery_prefix' => 'ha-renamed'] + $mc;
        $stale = MqttPublisher::staleTopics(MqttPublisher::base($mc), array_keys($disc), $renamed);
        check('mqtt stale topics on rename', in_array(MqttPublisher::base($mc) . '/state', $stale, true) && count($stale) === 11
            && MqttPublisher::staleTopics(MqttPublisher::base($mc), array_keys($disc), $mc) === []
            && count(MqttPublisher::staleTopics(MqttPublisher::base($mc), array_keys($disc), ['discovery' => false] + $mc)) === 9);
        $retained = static function (string $topic) use ($mqHost, $mqPort, $pk): string {
            $fp = stream_socket_client('tcp://' . $mqHost . ':' . $mqPort, $en, $es, 5);
            fwrite($fp, $pk(0x10, Mqtt::str('MQTT') . chr(4) . chr(2) . pack('n', 30) . Mqtt::str('aisseastats-test-sub2')));
            fread($fp, 4);
            fwrite($fp, $pk(0x82, pack('n', 1) . Mqtt::str($topic) . chr(0)));
            stream_set_timeout($fp, 1);
            $buf = '';
            $end = microtime(true) + 1;
            while (microtime(true) < $end) {
                $chunk = fread($fp, 8192);
                if ($chunk === false || $chunk === '') { break; }
                $buf .= $chunk;
            }
            fclose($fp);
            return $buf;
        };
        Settings::set('mqtt', $renamed);
        $pub->tick(time());
        check('mqtt old topics cleaned', !str_contains($retained(MqttPublisher::base($mc) . '/state'), 'vessels_today')
            && str_contains($retained(MqttPublisher::base($renamed) . '/state'), 'vessels_today')
            && !str_contains($retained((string) array_key_first($disc)), 'unique_id'));
        Settings::set('mqtt', $mc);
        $pub->tick(time());
        $pub->shutdown(); // worker stopping (1.2.1)
        check('mqtt shutdown', MqttPublisher::test($mc) === null);
        Settings::set('mqtt', ['enabled' => false]);
        $pub->tick(time());
        MqttPublisher::$current = null;
    }
    check('mqtt topic rules', Mqtt::validTopic('a/b-c') && !Mqtt::validTopic('a/#') && !Mqtt::validTopic('a/+/b') && !Mqtt::validTopic('')
        && Mqtt::remainingLength(0) === "\0" && Mqtt::remainingLength(321) === "\xC1\x02" && Mqtt::remainingLength(2097152) === "\x80\x80\x80\x01");
    $badHost = false;
    try { MqttPublisher::fromForm(['mqtt_enabled' => '1', 'mqtt_host' => 'evil host;'], MqttPublisher::defaults()); } catch (InvalidArgumentException $e) { $badHost = $e->getMessage() === 'mqtt_host'; }
    $kept = MqttPublisher::fromForm(['mqtt_host' => 'broker.lan', 'mqtt_pass' => ''], ['pass' => 'secret'] + MqttPublisher::defaults());
    check('mqtt expire form', $kept['expire_after'] === 180
        && MqttPublisher::fromForm(['mqtt_host' => 'b', 'mqtt_expire' => '20'], MqttPublisher::defaults())['expire_after'] === 60
        && MqttPublisher::fromForm(['mqtt_host' => 'b', 'mqtt_expire' => '300'], MqttPublisher::defaults())['expire_after'] === 300);
    check('mqtt form', $badHost && $kept['pass'] === 'secret' && $kept['port'] === 1883
        && MqttPublisher::fromForm(['mqtt_host' => 'b', 'mqtt_tls' => '1', 'mqtt_pass_clear' => '1'], ['pass' => 's'] + MqttPublisher::defaults())['port'] === 8883
        && MqttPublisher::fromForm(['mqtt_host' => 'b', 'mqtt_pass_clear' => '1'], ['pass' => 's'] + MqttPublisher::defaults())['pass'] === '');

    // 1.3.0: receiver health read from AIS-catcher's web API (/api/v1/health).
    $health = json_encode(['version' => 1, 'time' => '2026-12-02T10:00:00Z', 'uptime_s' => 3600, 'ais' => 'degraded', 'gps' => null,
        'stations' => ['1' => ['name' => 'Roof', 'ais' => ['status' => 'degraded', 'last_msg_age_s' => 2, 'msgs_1m' => 140, 'ch_a_1m' => 80, 'ch_b_1m' => 60,
            'checks' => ['input' => 'ok', 'gain' => 'degraded', 'rate' => 'learning', 'bad key!' => 'x'],
            'rf' => ['noise' => -38.24, 'noise_unit' => 'dBFS', 'noise_delta_db' => 6.4, 'clip_pct' => 1.2, 'freq_offset_ppm' => 0.4],
            'receivers' => ['0' => ['label' => 'Dzi feed', 'status' => 'ok', 'input' => 'streaming', 'msgs_1m' => 140, 'carries' => 'ais'],
                '1' => ['label' => 'GPS', 'status' => 'ok', 'input' => 'streaming', 'msgs_1m' => 60, 'carries' => 'other']]]]],
        'outputs' => null, 'issues' => []]);
    $rxCalls = [];
    Alert::$http = static function (string $url, string $body, array $headers, string $method) use (&$rxCalls, $health): array {
        $rxCalls[] = [$url, $headers, $method];
        return str_contains($url, 'broken') ? [404, 'nope'] : [200, (string) $health];
    };
    $rxNow = time();
    Db::pdo()->exec('TRUNCATE TABLE receiver_metric');
    $snap = AISSeaStats\Receiver::poll($rxNow, ['url' => 'http://192.168.1.20:8100', 'key' => 'k1', 'station' => 0]);
    check('receiver health read', $snap['status'] === 'degraded' && $snap['noise'] === -38.2 && $snap['clip'] === 1.2 && $snap['ppm'] === 0.4
        && $snap['msgs'] === 140 && $snap['name'] === 'Roof' && count($snap['receivers']) === 1 && $snap['receivers'][0]['label'] === 'Dzi feed'
        && !isset($snap['checks']['bad key!']) && $rxCalls[0][0] === 'http://192.168.1.20:8100/api/v1/health'
        && in_array('Authorization: Bearer k1', $rxCalls[0][1], true) && $rxCalls[0][2] === 'GET');
    $hr = AISSeaStats\Receiver::hourly($rxNow - 3600);
    check('receiver health stored', count($hr) === 1 && $hr[0]['noise'] === -38.2 && $hr[0]['status'] === 1 && $hr[0]['ch_a'] === 80);
    $bad = AISSeaStats\Receiver::poll($rxNow + 60, ['url' => 'http://broken.lan', 'key' => '', 'station' => 0]);
    check('receiver health error keeps the last figures', str_contains((string) $bad['error'], '404') && $bad['noise'] === -38.2);
    $rxForm = false;
    try { AISSeaStats\Receiver::fromForm(['rx_url' => 'file:///etc/passwd']); } catch (InvalidArgumentException $e) { $rxForm = $e->getMessage() === 'rx_url'; }
    check('receiver form', $rxForm && AISSeaStats\Receiver::fromForm(['rx_url' => 'http://10.0.0.2:8100/'])['url'] === 'http://10.0.0.2:8100');

    // 1.3.0: envelope of the post (version, decoder, device) and roaming station position.
    $env = Ingest::decodeBody((string) json_encode(['protocol' => 'jsonaiscatcher', 'station_lat' => 48.65, 'station_lon' => -2.01,
        'receiver' => ['description' => 'AIS-catcher v0.71', 'version' => 71, 'engine' => 'V2 High', 'setting' => ''],
        'device' => ['product' => 'RTL2838', 'vendor' => 'Realtek', 'serial' => '00000001'], 'msgs' => []]))['envelope'];
    $info = AISSeaStats\Receiver::envelopeInfo($env);
    check('envelope info', $info === ['receiver_description' => 'AIS-catcher v0.71', 'receiver_version' => '71', 'receiver_engine' => 'V2 High',
        'device_product' => 'RTL2838', 'device_vendor' => 'Realtek', 'device_serial' => '00000001']);
    AISSeaStats\Receiver::keepInfo($info, $rxNow);
    check('envelope position', AISSeaStats\Receiver::envelopePosition($env) === [48.65, -2.01]
        && AISSeaStats\Receiver::envelopePosition(['station_lat' => 0, 'station_lon' => 0]) === null
        && AISSeaStats\Receiver::envelopePosition(['station_lat' => 'x']) === null);
    $keepLat = Settings::get('station_lat');
    $keepLon = Settings::get('station_lon');
    AISSeaStats\Receiver::moveStation(48.65, -2.01, $rxNow);
    check('roaming station moves', (float) Settings::get('station_lat') === 48.65 && (int) Db::value('SELECT COUNT(*) FROM station_position') >= 1);
    $roam = new Ingest($rxNow);
    $roam->useStation(48.65, -2.01);
    $roam->process([['mmsi' => 900000077, 'type' => 1, 'rxuxtime' => $rxNow, 'lat' => 48.75, 'lon' => -2.01]]);
    check('roaming distance from the moving station', abs((float) Db::value('SELECT max_dist_nm FROM vessel WHERE mmsi = 900000077') - 6.0) < 0.1);
    Settings::set('station_lat', $keepLat);
    Settings::set('station_lon', $keepLon);

    // 1.3.0: a message that could not be sent is tried again, then given up.
    Db::pdo()->exec('TRUNCATE TABLE notify_outbox');
    $down = true;
    $outSent = [];
    Alert::$http = static function (string $url, string $body, array $headers, string $method) use (&$down, &$outSent): array {
        $outSent[] = $url;
        return $down ? [502, 'bad gateway'] : [200, 'ok'];
    };
    $acOut = Alert::fromForm(['alert_enabled' => '1', 'alert_after_min' => '30', 'webhook_url' => 'https://hooks.example/x',
        'route_vessel_webhook' => '1'], Alert::defaults(), 'en');
    $keepAlerts = Settings::get('alerts');
    Settings::set('alerts', $acOut); // retries use the settings of the moment
    $res = Alert::deliver($acOut, 'vessel', 'vessel', 'T', 'body', 3, ['mmsi' => 1]);
    $testRes = Alert::deliver($acOut, 'test', 'test', 'T', 'body', 3);
    check('failed message queued', $res === ['webhook' => 'HTTP 502: bad gateway'] && $testRes !== []
        && (int) Db::value('SELECT COUNT(*) FROM notify_outbox') === 1);
    check('not retried before its time', AISSeaStats\Outbox::retry(time()) === 0);
    $down = false;
    check('retried and sent', AISSeaStats\Outbox::retry(time() + 61) === 1 && (int) Db::value('SELECT COUNT(*) FROM notify_outbox') === 0);
    $down = true;
    Alert::deliver($acOut, 'vessel', 'vessel', 'T', 'body', 3);
    $tOut = time();
    foreach ([61, 400, 1400, 5200, 9000] as $dt) {
        AISSeaStats\Outbox::retry($tOut + $dt);
    }
    check('given up after five attempts', (int) Db::value('SELECT COUNT(*) FROM notify_outbox') === 0);
    Alert::$http = null;
    Settings::set('alerts', $keepAlerts);

    // 1.3.1: receiver errors carry a cause the admin can act on.
    Alert::$http = static fn (string $url, string $body, array $headers, string $method): array => str_contains($url, 'panel') ? [401, 'authentication required']
        : (str_contains($url, 'old') ? [404, 'not found'] : (str_contains($url, 'web') ? [200, '<html>'] : throw new RuntimeException('cannot reach x')));
    $kinds = [];
    foreach (['http://panel.lan:8118' => '', 'http://panel.lan:8119' => 'k', 'http://old.lan' => '', 'http://web.lan' => '', 'http://down.lan' => ''] as $u => $k) {
        $kinds[] = AISSeaStats\Receiver::poll($rxNow, ['url' => $u, 'key' => $k, 'station' => 0])['error_kind'] ?? null;
    }
    check('receiver error causes', $kinds === ['key_needed', 'key_refused', 'no_api', 'not_health', 'unreachable']);
    Settings::set('receiver_health', null);

    // 1.3.1: new version notice, from the repository's tags; pre-releases left out.
    check('newest version from tags', AISSeaStats\Update::latest(['v1.2.4', 'v1.10.0', 'v1.3.0', 'v2.0.0-beta.1', 'nightly', 7]) === '1.10.0'
        && AISSeaStats\Update::latest([]) === null);
    $ghCalls = 0;
    Alert::$http = static function (string $url) use (&$ghCalls): array {
        $ghCalls++;
        return [200, (string) json_encode([['name' => 'v99.0.0'], ['name' => 'v1.0.0']])];
    };
    $keepUpd = [Settings::get('update_check'), Settings::get('update_info')];
    Settings::set('update_check', true);
    Settings::set('update_info', null);
    $tU = time();
    check('update check once a day', AISSeaStats\Update::check($tU) && !AISSeaStats\Update::check($tU + 3600) && AISSeaStats\Update::check($tU + 86400) && $ghCalls === 2);
    check('update offered', AISSeaStats\Update::available('1.3.1') === '99.0.0' && AISSeaStats\Update::available('99.0.0') === null);
    Settings::set('update_check', false);
    check('update check off', AISSeaStats\Update::available('1.3.1') === null && !AISSeaStats\Update::check($tU + 9 * 86400) && $ghCalls === 2);
    Settings::set('update_check', $keepUpd[0]);
    Settings::set('update_info', $keepUpd[1]);
    Alert::$http = null;

    // 1.3.1: density cells far beyond the best range ever (wrong positions) can be found and removed.
    $keepPolar = Db::all('SELECT * FROM range_polar');
    Db::pdo()->exec('TRUNCATE TABLE range_polar');
    Db::pdo()->exec('TRUNCATE TABLE traffic_cell');
    $sLat = (float) Settings::get('station_lat');
    $sLon = (float) Settings::get('station_lon');
    Db::run('INSERT INTO range_polar (day, sector, max_dist_nm, mmsi, ts) VALUES (?, 0, 40, 1, 1)', [gmdate('Y-m-d')]);
    $cell = static fn (float $la, float $lo): array => [(int) floor($la * 100), (int) floor($lo * 100 * cos(deg2rad($la)))];
    [$cy1, $cx1] = $cell($sLat + 0.3, $sLon);   // about 18 NM: kept
    [$cy2, $cx2] = $cell($sLat + 3.0, $sLon);   // about 180 NM: far
    Db::run('INSERT INTO traffic_cell (day, cy, cx, n) VALUES (?, ?, ?, 5), (?, ?, ?, 1)', [gmdate('Y-m-d'), $cy1, $cx1, gmdate('Y-m-d'), $cy2, $cx2]);
    $farBefore = DataReset::farCells();
    $farDel = DataReset::farCells(true);
    check('far density cells', $farBefore === ['limit' => 52.0, 'cells' => 1] && $farDel['cells'] === 1
        && (int) Db::value('SELECT COUNT(*) FROM traffic_cell') === 1 && DataReset::farCells()['cells'] === 0);
    Settings::set('station_roaming', true);
    check('no far cells for a roaming station', DataReset::farCells()['limit'] === null);
    Settings::set('station_roaming', false);
    Db::pdo()->exec('TRUNCATE TABLE range_polar');
    Db::pdo()->exec('TRUNCATE TABLE traffic_cell');
    foreach ($keepPolar as $row) {
        Db::run('INSERT INTO range_polar (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')', array_values($row));
    }

    // ---------- 1.3.4: data analysis and clean-up ----------
    $keepSt = [Settings::get('station_lat'), Settings::get('station_lon'), Settings::get('station_env'), Settings::get('feed_sites'), Settings::get('station_roaming')];
    DataReset::all();
    Settings::set('station_lat', 51.9);
    Settings::set('station_lon', 4.0);
    Settings::set('station_roaming', false);
    Settings::set('feed_sites', null);
    Settings::set('station_env', 'river');
    $tz = Settings::timezone();
    $cNow = time();
    $today = new DateTimeImmutable('today', $tz);
    $dayOf = static fn (int $k): string => $today->modify("-$k days")->format('Y-m-d');
    // 20 days of ordinary records: 8 NM in every direction, 14 NM along the river (sectors 9 and 27).
    for ($k = 1; $k <= 20; $k++) {
        for ($sec = 0; $sec < 36; $sec++) {
            $d = in_array($sec, [9, 27], true) ? 14.0 : 8.0;
            Db::run('INSERT INTO range_polar (day, sector, max_dist_nm, mmsi, ts) VALUES (?, ?, ?, ?, ?)', [$dayOf($k), $sec, $d - ($k % 3) * 0.5, 211000000 + $sec, $cNow - $k * 86400]);
        }
    }
    // One wrong position: 60 NM east (sector 9) on day 4, by vessel 244000001.
    Db::run('UPDATE range_polar SET max_dist_nm = 60, mmsi = 244000001 WHERE day = ? AND sector = 9', [$dayOf(4)]);
    $dayTs = (new DateTimeImmutable($dayOf(4), $tz))->getTimestamp() + 3600 * 12;
    $farLat = 51.9;
    $farLon = 4.0 + 60 / (60 * cos(deg2rad(51.9)));
    Db::run('INSERT INTO vessel (mmsi, name, first_seen, last_seen, msgs, max_dist_nm, vclass) VALUES (244000001, ?, ?, ?, 500, 60, ?)', ['RIVER ONE', $cNow - 30 * 86400, $cNow - 3600, 'A']);
    Db::run('INSERT INTO vessel_daily (day, mmsi, msgs, max_dist_nm) VALUES (?, 244000001, 50, 60), (?, 244000001, 50, 6)', [$dayOf(4), $dayOf(5)]);
    Db::run('INSERT INTO vessel_hourly (hour_ts, mmsi, max_dist_nm) VALUES (?, 244000001, 60)', [intdiv($dayTs, 3600) * 3600]);
    Db::run('INSERT INTO stats_daily (day, msgs, vessels, max_dist_nm) VALUES (?, 100, 1, 60), (?, 100, 1, 6)', [$dayOf(4), $dayOf(5)]);
    Db::run('INSERT INTO stats_hourly (hour_ts, msgs, vessels, max_dist_nm) VALUES (?, 10, 1, 60)', [intdiv($dayTs, 3600) * 3600]);
    Db::run('INSERT INTO position (mmsi, minute, lat, lon) VALUES (244000001, ?, ?, ?), (244000001, ?, 51.95, 4.05)', [intdiv($dayTs, 60), $farLat, $farLon, intdiv($dayTs, 60) + 5]);
    // 60 ordinary vessel days within 10 NM, for the far limit.
    for ($i = 0; $i < 60; $i++) {
        Db::run('INSERT INTO vessel_daily (day, mmsi, msgs, max_dist_nm) VALUES (?, ?, 10, ?)', [$dayOf(1 + $i % 15), 230000000 + $i, 2 + ($i % 9)]);
    }
    // Ghosts: two unnamed MMSIs heard once two days ago, one named, one too recent, one base station.
    foreach ([[205000001, null, $cNow - 2 * 86400], [205000002, null, $cNow - 3 * 86400], [205000003, 'NAMED GHOST', $cNow - 2 * 86400],
        [205000004, null, $cNow - 3600], [2050005, null, $cNow - 2 * 86400]] as [$gm, $gn, $gts]) {
        Db::run('INSERT INTO vessel (mmsi, name, first_seen, last_seen, msgs, vclass) VALUES (?, ?, ?, ?, 1, ?)', [$gm, $gn, $gts, $gts, $gm === 2050005 ? 'BASE' : 'A']);
        Db::run('INSERT INTO vessel_daily (day, mmsi, msgs) VALUES (?, ?, 1)', [(new DateTimeImmutable('@' . $gts))->setTimezone($tz)->format('Y-m-d'), $gm]);
    }
    // A vessel that jumps around: 12 positions left out in the last days.
    Db::run('INSERT INTO reject_daily (day, mmsi, speed, far) VALUES (?, 236000009, 9, 3), (?, 236000010, 2, 0)', [$dayOf(1), $dayOf(1)]);
    Db::run('INSERT INTO vessel (mmsi, name, first_seen, last_seen, msgs, vclass) VALUES (236000009, ?, ?, ?, 900, ?)', ['JUMPY', $cNow - 9 * 86400, $cNow - 600, 'A']);

    $an = AISSeaStats\Cleanup::analyse($cNow);
    $spk = $an['spikes'];
    check('cleanup: one range spike, the river kept', count($spk) === 1 && $spk[0]['sector'] === 9 && $spk[0]['dist'] === 60.0 && $spk[0]['mmsi'] === 244000001 && $spk[0]['name'] === 'RIVER ONE');
    check('cleanup: far limit from the data', $an['far']['suggested'] !== null && $an['far']['suggested'] >= 10.0 && $an['far']['suggested'] < 60.0
        && $an['far']['counts']['records'] >= 1 && $an['far']['counts']['positions'] === 1);
    check('cleanup: ghosts (unnamed, old, not infrastructure)', $an['ghosts']['count'] === 2 && AISSeaStats\Cleanup::ghosts($cNow, true)['count'] === 3);
    check('cleanup: jumpers', count($an['jumpers']) === 1 && $an['jumpers'][0]['mmsi'] === 236000009 && $an['jumpers'][0]['speed'] === 9);
    // Nothing changes until applied.
    check('cleanup: analysis reads only', (int) Db::value('SELECT COUNT(*) FROM range_polar') === 720 && (int) Db::value('SELECT COUNT(*) FROM vessel') === 7);

    $done = AISSeaStats\Cleanup::apply(['spikes' => true, 'ghosts' => true, 'exclude' => [236000009, 999999999]], $cNow);
    check('cleanup: applied', $done['spikes'] === 1 && $done['ghosts'] === 2 && $done['excluded'] === 1);
    check('cleanup: spike gone, its traces too', (int) Db::value('SELECT COUNT(*) FROM range_polar WHERE max_dist_nm > 20') === 0
        && Db::value('SELECT max_dist_nm FROM vessel_daily WHERE mmsi = 244000001 AND day = ?', [$dayOf(4)]) === null
        && (int) Db::value('SELECT COUNT(*) FROM position WHERE mmsi = 244000001') === 1
        && (float) Db::value('SELECT max_dist_nm FROM vessel WHERE mmsi = 244000001') === 6.0
        && (float) Db::value('SELECT max_dist_nm FROM stats_daily WHERE day = ?', [$dayOf(4)]) < 10 /* the other vessels of that day */
        && Db::value('SELECT max_dist_nm FROM stats_hourly WHERE hour_ts = ?', [intdiv($dayTs, 3600) * 3600]) === null);
    check('cleanup: ghosts and the jumper removed and excluded', (int) Db::value('SELECT COUNT(*) FROM vessel WHERE mmsi IN (205000001, 205000002, 236000009)') === 0
        && (int) Db::value('SELECT COUNT(*) FROM vessel WHERE mmsi IN (205000003, 205000004, 2050005)') === 3
        && array_column(AISSeaStats\Cleanup::bans(), 'mmsi') === [236000009] && AISSeaStats\Cleanup::jumpers($cNow) === []);

    // An excluded MMSI is refused on arrival.
    $ing = new Ingest($cNow);
    $res = $ing->process([['mmsi' => 236000009, 'type' => 1, 'lat' => 51.91, 'lon' => 4.01, 'rxuxtime' => $cNow], ['mmsi' => 244000002, 'type' => 1, 'lat' => 51.91, 'lon' => 4.01, 'rxuxtime' => $cNow]]);
    check('excluded MMSI refused', ($res['rejected']['banned'] ?? 0) === 1 && $res['accepted'] === 1
        && (int) Db::value('SELECT COUNT(*) FROM vessel WHERE mmsi = 236000009') === 0);
    check('unban', AISSeaStats\Cleanup::unban(236000009) && AISSeaStats\Cleanup::bans() === []);
    AISSeaStats\Cleanup::ban(244000002, "test\x07 transmitter", true, $cNow);
    check('ban with its data', (int) Db::value('SELECT COUNT(*) FROM vessel WHERE mmsi = 244000002') === 0 && AISSeaStats\Cleanup::bans()[0]['note'] === 'test transmitter');

    // Positions left out are counted per vessel and day.
    $ing = new Ingest($cNow);
    $ing->process([['mmsi' => 244000003, 'type' => 1, 'lat' => 51.91, 'lon' => 4.01, 'rxuxtime' => $cNow - 60],
        ['mmsi' => 244000003, 'type' => 1, 'lat' => 52.9, 'lon' => 4.01, 'rxuxtime' => $cNow - 30]]);
    check('rejects per vessel', (int) Db::value('SELECT speed FROM reject_daily WHERE mmsi = 244000003') === 1);

    // Far limit applied.
    $far = AISSeaStats\Cleanup::apply(['far' => 9.0], $cNow);
    check('cleanup: far applied', $far['far'] > 0 && (int) Db::value('SELECT COUNT(*) FROM vessel_daily WHERE max_dist_nm > 9') === 0
        && (int) Db::value('SELECT COUNT(*) FROM range_polar WHERE max_dist_nm > 9') === 0);

    // Coast: an exceptional propagation day is left alone. Roaming and several sites: distances are not touched.
    Settings::set('station_env', 'coast');
    check('cleanup: coast is more tolerant', AISSeaStats\Cleanup::spikes('coast') === [] || AISSeaStats\Cleanup::spikes('coast')[0]['dist'] > 40);
    Settings::set('station_roaming', true);
    $an = AISSeaStats\Cleanup::analyse($cNow);
    check('cleanup: roaming, MMSIs only', $an['mode'] === 'roaming' && $an['spikes'] === [] && $an['far'] === null);
    Settings::set('station_roaming', false);
    AISSeaStats\Receiver::noteSite(51.9, 4.0, 'here', $cNow);
    check('one site', AISSeaStats\Cleanup::mode($cNow) === 'full');
    AISSeaStats\Receiver::noteSite(52.4, 4.6, 'there', $cNow);
    check('several sites', AISSeaStats\Cleanup::mode($cNow) === 'multisite' && count(AISSeaStats\Receiver::otherSites($cNow)) === 1
        && AISSeaStats\Cleanup::analyse($cNow)['far'] === null);

    DataReset::all();
    Db::pdo()->exec('TRUNCATE TABLE mmsi_ban');
    Settings::set('station_lat', $keepSt[0]);
    Settings::set('station_lon', $keepSt[1]);
    Settings::set('station_env', $keepSt[2] ?? 'auto');
    Settings::set('feed_sites', $keepSt[3]);
    Settings::set('station_roaming', (bool) $keepSt[4]);
}

echo "{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
