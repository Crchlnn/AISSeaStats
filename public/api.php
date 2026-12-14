<?php
declare(strict_types=1);

/**
 * Read-only JSON API used by the statistics page.
 * GET api.php?q=<endpoint>[&...]
 */

require __DIR__ . '/../src/bootstrap.php';

use AISSeaStats\Db;
use AISSeaStats\Destinations;
use AISSeaStats\Enrich;
use AISSeaStats\Insights;
use AISSeaStats\Receiver;
use AISSeaStats\Settings;
use AISSeaStats\Stats;
use AISSeaStats\Web;

const API_MAX_QUERY_S = 20;
const PASSAGE_PAGE_SIZES = [50, 100, 500, 1000, 2000];
const TREND_DAYS = 7;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    Web::json(['error' => 'GET only'], 405);
}
try {
    if (!Settings::get('setup_done')) {
        Web::json(['error' => 'setup required'], 503);
    }
    // 1.2.0: the public API is unauthenticated; no single query may hold the database longer than this.
    // (MariaDB max_statement_time, in seconds; a busy year on a Raspberry Pi stays well below.)
    Db::pdo()->exec('SET SESSION max_statement_time = ' . API_MAX_QUERY_S);
} catch (Throwable) {
    Web::json(['error' => 'database unavailable'], 503);
}

$q = (string) ($_GET['q'] ?? '');
$days = max(1, min(3650, (int) ($_GET['days'] ?? 30)));
$now = time();
$tz = Settings::timezone();
$today = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);
$sinceDay = $today->modify('-' . ($days - 1) . ' days');
$sinceTs = $sinceDay->getTimestamp();
const INFRA = "('BASE','ATON')";
const TYPE_CATS = [
    'cargo' => 'shiptype BETWEEN 70 AND 79',
    'tanker' => 'shiptype BETWEEN 80 AND 89',
    'passenger' => 'shiptype BETWEEN 60 AND 69',
    'hsc' => 'shiptype BETWEEN 40 AND 49',
    'fishing' => 'shiptype = 30',
    'tug' => 'shiptype IN (31, 32, 52)',
    'sailing' => 'shiptype = 36',
    'pleasure' => 'shiptype = 37',
    'military' => 'shiptype = 35',
    'pilot' => 'shiptype = 50',
    'authority' => 'shiptype IN (51, 55, 58)',
    'service' => 'shiptype IN (33, 34, 53, 54)',
    'unknown' => '(shiptype IS NULL OR shiptype = 0)',
];

try {
    switch ($q) {
        case 'summary':
            Web::json(summary($today, $now), 200, 20);
        case 'counts':
            Web::json(counts((string) ($_GET['period'] ?? 'day'), $today, $now, $days, (int) ($_GET['months'] ?? 24)), 200, 60);
        case 'routes':
            Web::json(routes($sinceTs), 200, 60);
        case 'top':
            Web::json(top((string) ($_GET['by'] ?? 'passages'), $sinceDay, $sinceTs, (int) ($_GET['limit'] ?? 10), (int) ($_GET['page'] ?? 0)), 200, 60);
        case 'remarkable':
            Web::json(remarkable((string) ($_GET['tag'] ?? '')), 200, 30);
        case 'fleet':
            Web::json(fleet($sinceDay, $sinceTs), 200, 60);
        case 'density':
            Web::json(density($sinceDay), 200, 300);
        case 'polar':
            Web::json(polar($sinceDay, $tz), 200, 60);
        case 'regulars':
            // At most a year: regular patterns older than that say little about today's traffic.
            Web::json(Stats::regularsPage(max($sinceTs, $today->modify('-365 days')->getTimestamp()),
                (int) ($_GET['limit'] ?? 10), (int) ($_GET['page'] ?? 0)), 200, 300);
        case 'heatmap':
            // At least a week, so that every weekday is present.
            $hmDays = max(7, $days);
            Web::json(['days' => $hmDays] + Stats::heatmap($today->modify('-' . ($hmDays - 1) . ' days')->getTimestamp(), $tz), 200, 300);
        case 'uptime':
            Web::json(Stats::uptime($days, min($days, 14), $now, $tz), 200, 60);
        case 'vessel':
            Web::json(vessel((int) ($_GET['mmsi'] ?? 0)), 200, 30);
        case 'photo':
            Web::json(photo((int) ($_GET['mmsi'] ?? 0)), 200, 300);
        case 'list':
            Web::json(vesselList((string) ($_GET['by'] ?? ''), $sinceDay, $sinceTs), 200, 30);
        case 'records':
            Web::json(Insights::records($tz), 200, 300);
        case 'signal':
            Web::json(['days' => $days] + Insights::signal($sinceDay->format('Y-m-d')), 200, 300);
        case 'constellation':
            $top = (int) ($_GET['top'] ?? 20);
            Web::json(($_GET['mode'] ?? '') === 'ports' ? Insights::ports($sinceTs, $top) : Insights::destinations($sinceTs, $top), 200, 120);
        case 'search':
            Web::json(search((string) ($_GET['s'] ?? '')), 200, 10);
        case 'health':
            Web::json(health($sinceTs, $now), 200, 30);
        case 'passages':
            Web::json(passages($sinceTs, $_GET), 200, 30);
        case 'passage':
            Web::json(passage((int) ($_GET['id'] ?? 0)), 200, 60);
        default:
            Web::json(['error' => 'unknown endpoint'], 404);
    }
} catch (Throwable $e) {
    error_log('[aisseastats] api ' . $q . ': ' . $e->getMessage());
    Web::json(['error' => 'internal error'], 500);
}

/**
 * Station health tab (1.3.0): messages per hour by channel and signal level over the period, and what AIS-catcher
 * reports of its receiver when the admin gave its web address. Nothing private: no device serial, no settings,
 * no GPS position.
 * @return array<string, mixed>
 */
function health(int $sinceTs, int $now): array
{
    $hours = array_map(static fn (array $r): array => [
        'h' => (int) $r['hour_ts'], 'msgs' => (int) $r['msgs'], 'a' => (int) $r['msgs_a'], 'b' => (int) $r['msgs_b'],
        'sig' => (int) $r['sig_n'] > 0 ? round((float) $r['sig_sum'] / (int) $r['sig_n'], 1) : null,
    ], Db::all('SELECT hour_ts, msgs, msgs_a, msgs_b, sig_sum, sig_n FROM stats_hourly WHERE hour_ts >= ? ORDER BY hour_ts', [$sinceTs]));
    $info = Settings::get('receiver_info');
    $info = is_array($info) ? $info : [];
    $rx = null;
    if (Receiver::config()['url'] !== '') {
        $h = Settings::get('receiver_health');
        $h = is_array($h) ? $h : [];
        $rx = [
            'ts' => $h['ts'] ?? null, 'stale' => (int) ($h['ts'] ?? 0) < $now - 300, 'error' => ($h['error'] ?? null) !== null,
            'status' => $h['status'] ?? null, 'checks' => $h['checks'] ?? [], 'msgs' => $h['msgs'] ?? null,
            'ch_a' => $h['ch_a'] ?? null, 'ch_b' => $h['ch_b'] ?? null, 'noise' => $h['noise'] ?? null, 'noise_unit' => $h['noise_unit'] ?? '',
            'noise_delta' => $h['noise_delta'] ?? null, 'clip' => $h['clip'] ?? null, 'ppm' => $h['ppm'] ?? null,
            'receivers' => $h['receivers'] ?? [], 'uptime_s' => $h['uptime_s'] ?? null,
            'gps' => is_array($h['gps'] ?? null) ? array_intersect_key($h['gps'], ['status' => 1, 'fix' => 1, 'sats' => 1, 'jamming' => 1]) : null,
            'hourly' => Receiver::hourly(max($sinceTs, $now - Receiver::KEEP_DAYS * 86400)),
        ];
    }
    return [
        'hours' => $hours,
        'software' => ['version' => $info['receiver_description'] ?? null, 'engine' => $info['receiver_engine'] ?? null,
            'device' => $info['device_product'] ?? null, 'seen' => $info['seen'] ?? null],
        'receiver' => $rx,
        'roaming' => (bool) Settings::get('station_roaming'),
    ];
}

/**
 * Passage explorer (1.3.0): passages of the period, filtered by type, flag, zone (entry or exit) and length,
 * newest, longest or furthest first.
 * @param array<string, mixed> $q
 * @return array<string, mixed>
 */
function passages(int $sinceTs, array $q): array
{
    $where = ['p.start_ts >= ?', 'p.closed = 1'];
    $args = [$sinceTs];
    $type = (string) ($q['type'] ?? '');
    if (isset(TYPE_CATS[$type])) {
        $where[] = str_replace('shiptype', 'v.shiptype', TYPE_CATS[$type]);
    }
    $flag = strtoupper((string) ($q['flag'] ?? ''));
    if (preg_match('/^[A-Z]{2}$/', $flag)) {
        $where[] = 'v.country = ?';
        $args[] = $flag;
    }
    $zone = mb_substr(trim((string) ($q['zone'] ?? '')), 0, 64);
    if ($zone !== '') {
        $where[] = '(p.entry_zone = ? OR p.exit_zone = ?)';
        $args[] = $zone;
        $args[] = $zone;
    }
    $minMin = max(0, min(10080, (int) ($q['min'] ?? 0)));
    if ($minMin > 0) {
        $where[] = 'p.end_ts - p.start_ts >= ?';
        $args[] = $minMin * 60;
    }
    $mmsi = (int) ($q['mmsi'] ?? 0);
    if ($mmsi > 0) {
        $where[] = 'p.mmsi = ?';
        $args[] = $mmsi;
    }
    $order = match ((string) ($q['sort'] ?? '')) {
        'longest' => '(p.end_ts - p.start_ts) DESC',
        'furthest' => 'p.max_dist_nm IS NULL, p.max_dist_nm DESC',
        default => 'p.start_ts DESC',
    };
    // 1.3.1: 50 to 2,000 rows a page, any page (the explorer's row number can be typed in).
    $limit = (int) ($q['limit'] ?? 50);
    $limit = in_array($limit, PASSAGE_PAGE_SIZES, true) ? $limit : 50;
    $page = max(0, min(100000, (int) ($q['page'] ?? 0)));
    $sqlWhere = implode(' AND ', $where);
    $total = (int) Db::value("SELECT COUNT(*) FROM passage p LEFT JOIN vessel v ON v.mmsi = p.mmsi WHERE {$sqlWhere}", $args);
    $page = min($page, intdiv(max(0, $total - 1), $limit)); // past the end (fewer passages since): the last page
    $rows = Db::all("SELECT p.id, p.mmsi, v.name, v.shiptype, v.vclass, v.country, v.length_m, p.start_ts, p.end_ts,
            p.entry_zone, p.exit_zone, p.max_dist_nm, p.moved_nm, p.msgs
        FROM passage p LEFT JOIN vessel v ON v.mmsi = p.mmsi WHERE {$sqlWhere} ORDER BY {$order}, p.id DESC
        LIMIT {$limit} OFFSET " . ($page * $limit), $args);
    return [
        'total' => $total, 'page' => $page, 'limit' => $limit, 'rows' => $rows,
        // Zones as the passages name them: the admin's named zones, otherwise the direction they came from or left to.
        'zones' => array_column(Db::all('SELECT z FROM (SELECT entry_zone AS z FROM passage WHERE start_ts >= ? AND closed = 1
            UNION SELECT exit_zone FROM passage WHERE start_ts >= ? AND closed = 1) u WHERE z IS NOT NULL ORDER BY z', [$sinceTs, $sinceTs]), 'z'),
        'flags' => array_column(Db::all("SELECT v.country, COUNT(*) n FROM passage p JOIN vessel v ON v.mmsi = p.mmsi
            WHERE p.start_ts >= ? AND p.closed = 1 AND v.country IS NOT NULL GROUP BY v.country ORDER BY n DESC LIMIT 60", [$sinceTs]), 'country'),
    ];
}

/**
 * One passage with its track (positions kept for the retention period; about 400 points at most).
 * @return array<string, mixed>
 */
function passage(int $id): array
{
    $p = Db::one('SELECT p.id, p.mmsi, v.name, v.shiptype, v.vclass, v.country, p.start_ts, p.end_ts, p.entry_zone, p.exit_zone,
            p.max_dist_nm, p.moved_nm, p.msgs, p.closed FROM passage p LEFT JOIN vessel v ON v.mmsi = p.mmsi WHERE p.id = ?', [$id]);
    if ($p === null) {
        Web::json(['error' => 'not found'], 404);
    }
    $track = [];
    foreach (Db::all('SELECT lat, lon, minute FROM (
                SELECT lat, lon, minute, ROW_NUMBER() OVER (ORDER BY minute) AS rn, COUNT(*) OVER () AS total
                FROM position WHERE mmsi = ? AND minute BETWEEN ? AND ?
            ) x WHERE (rn - 1) MOD CEIL(total / 400) = 0 OR rn = total ORDER BY minute',
        [(int) $p['mmsi'], intdiv((int) $p['start_ts'], 60), intdiv((int) $p['end_ts'], 60)]) as $r) {
        $track[] = [(float) $r['lat'], (float) $r['lon'], (int) $r['minute'] * 60];
    }
    $p['track'] = $track;
    return $p;
}

/** @return array<string, mixed> */
function summary(DateTimeImmutable $today, int $now): array
{
    $d = $today->format('Y-m-d');
    $count = static fn (string $from): int => (int) Db::value(
        'SELECT COUNT(DISTINCT mmsi) FROM vessel_daily WHERE day >= ?',
        [$from]
    );
    $record = Db::one('SELECT r.day, r.max_dist_nm, r.mmsi, v.name FROM range_polar r
                       LEFT JOIN vessel v ON v.mmsi = r.mmsi ORDER BY r.max_dist_nm DESC LIMIT 1');
    return [
        'station' => [
            'name' => Settings::get('station_name'),
            'lat' => Settings::publicStation()['lat'],
            'lon' => Settings::publicStation()['lon'],
        ],
        'now' => $now,
        'vessels' => [
            'today' => $count($d),
            'd7' => $count($today->modify('-6 days')->format('Y-m-d')),
            'd30' => $count($today->modify('-29 days')->format('Y-m-d')),
            'all' => (int) Db::value('SELECT COUNT(*) FROM vessel WHERE vclass NOT IN ' . INFRA),
        ],
        'new_today' => (int) Db::value('SELECT COUNT(*) FROM vessel WHERE first_seen >= ? AND vclass NOT IN ' . INFRA, [$today->getTimestamp()]),
        'msgs_today' => (int) Db::value('SELECT COALESCE(SUM(msgs), 0) FROM msgtype_daily WHERE day = ?', [$d]),
        'active_now' => (int) Db::value('SELECT COUNT(*) FROM vessel WHERE last_seen >= ? AND vclass NOT IN ' . INFRA, [$now - 900]),
        'range_today' => Db::value('SELECT MAX(max_dist_nm) FROM range_polar WHERE day = ?', [$d]),
        'range_record' => $record,
        'last_msg' => (int) Db::value('SELECT MAX(last_seen) FROM vessel'),
        'first_day' => Db::value('SELECT MIN(day) FROM vessel_daily'),
    ];
}

/** @return array<string, mixed> */
function counts(string $period, DateTimeImmutable $today, int $now, int $days = 90, int $months = 24): array
{
    $out = [];
    if ($period === 'hour') {
        $from = intdiv($now, 3600) * 3600 - 47 * 3600;
        $rows = [];
        foreach (Db::all('SELECT hour_ts, vessels, msgs FROM stats_hourly WHERE hour_ts >= ?', [$from]) as $r) {
            $rows[(int) $r['hour_ts']] = $r;
        }
        $bands = Stats::bandsByHour($from);
        for ($h = $from; $h <= $now; $h += 3600) {
            $out[] = ['t' => $h, 'vessels' => (int) ($rows[$h]['vessels'] ?? 0), 'msgs' => (int) ($rows[$h]['msgs'] ?? 0),
                'bands' => $bands[$h] ?? [0, 0, 0, 0]];
        }
        return ['period' => 'hour', 'series' => $out, 'bands' => Stats::BAND_LIMITS,
            'events' => Stats::propagation($today->modify('-1 day'), $today)];
    }
    if ($period === 'month') {
        if ($months <= 0) {
            // "All": from the first month with data (at least 12 months shown).
            $first = (string) (Db::value('SELECT MIN(day) FROM vessel_daily') ?? $today->format('Y-m-d'));
            $from = (new DateTimeImmutable($first, $today->getTimezone()))->modify('first day of this month');
            $floor = $today->modify('first day of this month')->modify('-11 months');
            if ($from > $floor) {
                $from = $floor;
            }
        } else {
            $from = $today->modify('first day of this month')->modify('-' . (min(120, $months) - 1) . ' months');
        }
        $msgs = [];
        foreach (Db::all("SELECT DATE_FORMAT(day, '%Y-%m') m, SUM(msgs) c FROM msgtype_daily
                          WHERE day >= ? GROUP BY m", [$from->format('Y-m-d')]) as $r) {
            $msgs[$r['m']] = (int) $r['c'];
        }
        // Unique vessels per month = the sum of its distance bands (each vessel is in exactly one band).
        $bands = Stats::bandsByMonth($from->format('Y-m-d'));
        for ($m = $from; $m <= $today; $m = $m->modify('+1 month')) {
            $k = $m->format('Y-m');
            $b = $bands[$k] ?? [0, 0, 0, 0];
            $out[] = ['t' => $k, 'vessels' => array_sum($b), 'msgs' => $msgs[$k] ?? 0, 'bands' => $b];
        }
        return ['period' => 'month', 'series' => $out, 'bands' => Stats::BAND_LIMITS, 'events' => []];
    }
    $from = $today->modify('-' . (max(7, min(366, $days)) - 1) . ' days');
    // 1.3.3: six days more are read for the 7-day trend line, so it starts with the first bar.
    $ext = $from->modify('-' . (TREND_DAYS - 1) . ' days');
    $rows = [];
    foreach (Db::all('SELECT day, vessels, msgs, new_vessels, max_dist_nm FROM stats_daily WHERE day >= ?', [$ext->format('Y-m-d')]) as $r) {
        $rows[(string) $r['day']] = $r;
    }
    $bands = Stats::bandsByDay($ext->format('Y-m-d'));
    $all = [];
    for ($d = $ext; $d <= $today; $d = $d->modify('+1 day')) {
        $k = $d->format('Y-m-d');
        $all[] = [
            'bands' => $bands[$k] ?? [0, 0, 0, 0],
            't' => $k,
            'vessels' => (int) ($rows[$k]['vessels'] ?? 0),
            'msgs' => (int) ($rows[$k]['msgs'] ?? 0),
            'new' => (int) ($rows[$k]['new_vessels'] ?? 0),
            'range' => isset($rows[$k]['max_dist_nm']) ? (float) $rows[$k]['max_dist_nm'] : null,
        ];
    }
    // The daily total of the chart (a vessel is in one band; an hour not split yet adds to "unknown").
    $totals = array_map(static fn (array $p): int => max($p['vessels'], (int) array_sum($p['bands'])), $all);
    $valid = array_map(static fn (array $p): bool => $p['msgs'] > 0 && $p['t'] !== $today->format('Y-m-d'), $all);
    $trend = Stats::trailingMean($totals, $valid, TREND_DAYS);
    foreach ($all as $i => $p) {
        if ($p['t'] >= $from->format('Y-m-d')) {
            $p['trend'] = $trend[$i];
            $out[] = $p;
        }
    }
    return ['period' => 'day', 'series' => $out, 'bands' => Stats::BAND_LIMITS, 'events' => Stats::propagation($from, $today)];
}

/** @return array<string, mixed> */
function routes(int $sinceTs): array
{
    $routes = Db::all("SELECT entry_zone AS `from`, exit_zone AS `to`, COUNT(*) AS passages,
            COUNT(DISTINCT mmsi) AS vessels, AVG(entry_lat) AS from_lat, AVG(entry_lon) AS from_lon,
            AVG(exit_lat) AS to_lat, AVG(exit_lon) AS to_lon, MAX(start_ts) AS last_ts
        FROM passage
        WHERE closed = 1 AND start_ts >= ? AND moved_nm >= 0.5 AND entry_zone IS NOT NULL AND exit_zone IS NOT NULL
        GROUP BY entry_zone, exit_zone ORDER BY passages DESC LIMIT 10", [$sinceTs]);
    // The path drawn for each route: its most typical recent track (positions are kept 30 days by default).
    // Without positions left for the period, the map draws a straight line from entry to exit as before.
    foreach ($routes as &$r) {
        $tracks = [];
        foreach (Db::all('SELECT mmsi, start_ts, end_ts FROM passage
                WHERE closed = 1 AND start_ts >= ? AND moved_nm >= 0.5 AND entry_zone = ? AND exit_zone = ?
                ORDER BY start_ts DESC LIMIT 12', [$sinceTs, $r['from'], $r['to']]) as $p) {
            // About 120 points per track are plenty for a drawn path: a long passage keeps one position in N
            // (of the positions actually stored, so a vessel heard every few minutes is not skipped).
            $pts = [];
            foreach (Db::all('SELECT lat, lon FROM (
                        SELECT lat, lon, minute, ROW_NUMBER() OVER (ORDER BY minute) AS rn, COUNT(*) OVER () AS total
                        FROM position WHERE mmsi = ? AND minute BETWEEN ? AND ?
                    ) x WHERE (rn - 1) MOD CEIL(total / 120) = 0 OR rn = total ORDER BY minute',
                [(int) $p['mmsi'], intdiv((int) $p['start_ts'], 60), intdiv((int) $p['end_ts'], 60)]) as $q) {
                $pts[] = [(float) $q['lat'], (float) $q['lon']];
            }
            if (count($pts) >= 3) {
                $tracks[] = $pts;
            }
        }
        $r['path'] = Stats::routePath($tracks);
    }
    unset($r);
    // "FR SML", "SAINT-MALO", "ST.MALO"… grouped on one key (letters and digits, owner's dictionary);
    // meaningless values such as "0" or "Q" are grouped as "unknown".
    $map = Destinations::map();
    [$dkey, $dparams] = Destinations::sql($map);
    $dest = Db::all("SELECT {$dkey} AS dkey, MAX(UPPER(TRIM(destination))) AS label, COUNT(*) AS vessels FROM vessel
        WHERE last_seen >= ? AND destination IS NOT NULL AND destination <> ''
        GROUP BY dkey ORDER BY (dkey = '?'), vessels DESC, dkey LIMIT 10", array_merge($dparams, [$sinceTs]));
    foreach ($dest as &$d) {
        $d['destination'] = Destinations::label((string) $d['dkey'], (string) $d['label'], $map);
        unset($d['label']);
    }
    unset($d);
    return ['routes' => $routes, 'destinations' => $dest];
}

/** @return array<string, mixed> */
function top(string $by, DateTimeImmutable $sinceDay, int $sinceTs, int $limit = 10, int $page = 0): array
{
    // One page of the ranking (10, 20, 50 or 100 rows); ties are ordered by MMSI so that pages never overlap.
    $cols = 'v.mmsi, v.name, v.shiptype, v.country, v.length_m, v.tags, v.vclass, COUNT(*) OVER () AS _total';
    $sql = match ($by) {
        'days' => "SELECT {$cols}, COUNT(*) AS value FROM vessel_daily d JOIN vessel v ON v.mmsi = d.mmsi
                   WHERE d.day >= ? GROUP BY d.mmsi ORDER BY value DESC, v.last_seen DESC, v.mmsi",
        'length' => "SELECT {$cols}, v.length_m AS value FROM vessel v WHERE v.last_seen >= ? AND v.length_m IS NOT NULL
                   AND v.vclass NOT IN " . INFRA . ' ORDER BY value DESC, v.mmsi',
        'speed' => "SELECT {$cols}, v.max_speed_kn AS value FROM vessel v WHERE v.last_seen >= ? AND v.max_speed_kn IS NOT NULL
                   ORDER BY value DESC, v.mmsi",
        'distance' => "SELECT {$cols}, v.max_dist_nm AS value FROM vessel v WHERE v.last_seen >= ? AND v.max_dist_nm IS NOT NULL
                   AND v.vclass NOT IN " . INFRA . ' ORDER BY value DESC, v.mmsi',
        default => "SELECT {$cols}, COUNT(*) AS value FROM passage p JOIN vessel v ON v.mmsi = p.mmsi
                   WHERE p.start_ts >= ? GROUP BY p.mmsi ORDER BY value DESC, v.last_seen DESC, v.mmsi",
    };
    $param = $by === 'days' ? $sinceDay->format('Y-m-d') : $sinceTs;
    return ['by' => in_array($by, ['days', 'length', 'speed', 'distance'], true) ? $by : 'passages']
        + Stats::paged($sql, [$param], $limit, $page);
}

/** @return array<string, mixed> */
function remarkable(string $tag = ''): array
{
    // 1.2.0 (issue #4): one tag only, filtered in the database so that rare tags are not lost beyond the 30 latest.
    $tag = in_array($tag, AISSeaStats\Rules::TAGS, true) ? $tag : '';
    $rows = Db::all('SELECT p.start_ts, p.end_ts, p.max_dist_nm, v.mmsi, v.name, v.shiptype, v.country, v.length_m, v.tags, v.vclass
        FROM passage p JOIN vessel v ON v.mmsi = p.mmsi
        WHERE v.tags <> \'\'' . ($tag !== '' ? ' AND FIND_IN_SET(?, v.tags) > 0' : '') . ' ORDER BY p.start_ts DESC LIMIT 30', $tag !== '' ? [$tag] : []);
    $counts = [];
    foreach (Db::all("SELECT tags FROM vessel WHERE tags <> ''") as $r) {
        foreach (explode(',', (string) $r['tags']) as $t) {
            $counts[$t] = ($counts[$t] ?? 0) + 1;
        }
    }
    return ['rows' => $rows, 'counts' => $counts, 'tag' => $tag];
}

/** @return array<string, mixed> */
function fleet(DateTimeImmutable $sinceDay, int $sinceTs): array
{
    return [
        'types' => Db::all('SELECT COALESCE(shiptype, 0) AS shiptype, COUNT(*) AS vessels FROM vessel
            WHERE last_seen >= ? AND vclass NOT IN ' . INFRA . ' GROUP BY COALESCE(shiptype, 0)', [$sinceTs]),
        'flags' => Db::all('SELECT country, COUNT(*) AS vessels FROM vessel WHERE last_seen >= ? AND country IS NOT NULL
            AND vclass NOT IN ' . INFRA . ' GROUP BY country ORDER BY vessels DESC LIMIT 12', [$sinceTs]),
        'classes' => Db::all('SELECT vclass, COUNT(*) AS vessels FROM vessel WHERE last_seen >= ? GROUP BY vclass', [$sinceTs]),
        // 1.3.1: totals for the composition donuts (the flags beyond the first ones make "Others").
        'flagged' => (int) Db::value('SELECT COUNT(*) FROM vessel WHERE last_seen >= ? AND country IS NOT NULL AND vclass NOT IN ' . INFRA, [$sinceTs]),
    ];
}

/**
 * Traffic density for the heatmap (1.1.3): vessel-hours per cell of about 1 km over the period, from traffic_cell.
 * Cells are sent as [lat, lon, weight] at their centre; the busiest 30,000 at most.
 * @return array<string, mixed>
 */
function density(DateTimeImmutable $sinceDay): array
{
    $limit = 30000;
    $cells = [];
    $max = 0;
    foreach (Db::all('SELECT cy, cx, SUM(n) AS w FROM traffic_cell WHERE day >= ? GROUP BY cy, cx ORDER BY w DESC LIMIT ' . $limit,
        [$sinceDay->format('Y-m-d')]) as $r) {
        $lat = ((int) $r['cy'] + 0.5) / 100;
        $cos = cos(deg2rad($lat));
        if ($cos <= 0.01) {
            continue; // the poles: no cell of 1 km there
        }
        $w = (int) $r['w'];
        $max = max($max, $w);
        $cells[] = [round($lat, 4), round(((int) $r['cx'] + 0.5) / (100 * $cos), 4), $w];
    }
    return [
        'cells' => $cells,
        'max' => $max,
        'truncated' => count($cells) >= $limit,
        // First day with density data (it starts with the positions still kept when 1.1.3 was installed).
        'first_day' => Db::value('SELECT MIN(day) FROM traffic_cell'),
        // Hours are added up to this time; well behind now while the worker catches up after an update.
        'computed_until' => Settings::get('traffic_hour') !== null ? (int) Settings::get('traffic_hour') : null,
    ];
}

/** @return array<string, mixed> */
function polar(DateTimeImmutable $sinceDay, DateTimeZone $tz): array
{
    $period = array_fill(0, 36, 0.0);
    foreach (Db::all('SELECT sector, MAX(max_dist_nm) m FROM range_polar WHERE day >= ? GROUP BY sector', [$sinceDay->format('Y-m-d')]) as $r) {
        $period[(int) $r['sector']] = (float) $r['m'];
    }
    $all = array_fill(0, 36, 0.0);
    foreach (Db::all('SELECT sector, MAX(max_dist_nm) m FROM range_polar GROUP BY sector') as $r) {
        $all[(int) $r['sector']] = (float) $r['m'];
    }
    return [
        'period' => $period,
        'all' => $all,
        // Who set each sector's record and when, for the chart tooltip.
        'period_rec' => Stats::sectorRecords($sinceDay->format('Y-m-d'), $tz),
        'all_rec' => Stats::sectorRecords(null, $tz),
        'furthest' => Stats::furthest($sinceDay->format('Y-m-d'), $tz),
    ];
}

/** @return array<string, mixed> */
function vessel(int $mmsi): array
{
    $v = Db::one('SELECT mmsi, name, callsign, imo, eni, shiptype, vclass, length_m, beam_m, draught_m, country,
        destination, eta, first_seen, last_seen, msgs, passages, max_dist_nm, max_speed_kn, last_lat, last_lon,
        last_pos_ts, last_sog, last_cog, tags FROM vessel WHERE mmsi = ?', [$mmsi]);
    if ($v === null) {
        Web::json(['error' => 'not found'], 404);
    }
    // 1.2.0: the destination's name (dictionary or UN/LOCODE port) when it says more than the text sent.
    $v['destination_name'] = null;
    if (!empty($v['destination'])) {
        $dn = Destinations::label(Destinations::canonical((string) $v['destination']), (string) $v['destination']);
        $v['destination_name'] = $dn !== $v['destination'] && Destinations::key((string) $v['destination']) !== Destinations::UNKNOWN ? $dn : null;
    }
    $v['days_seen'] = (int) Db::value('SELECT COUNT(*) FROM vessel_daily WHERE mmsi = ?', [$mmsi]);
    $v['gaps'] = Stats::vesselGaps($mmsi);
    $v['recent_passages'] = Db::all('SELECT start_ts, end_ts, entry_zone, exit_zone, max_dist_nm, moved_nm, closed
        FROM passage WHERE mmsi = ? ORDER BY start_ts DESC LIMIT 8', [$mmsi]);
    $lastPos = (int) ($v['last_pos_ts'] ?? 0);
    $trace = [];
    if ($lastPos > 0) {
        // Track of the latest passage, at most the last 24 h.
        $from = $lastPos - 86400;
        foreach ($v['recent_passages'] as $p) {
            if ((int) $p['start_ts'] <= $lastPos) {
                $from = max($from, (int) $p['start_ts']);
                break;
            }
        }
        $pts = Db::all('SELECT minute, lat, lon FROM position WHERE mmsi = ? AND minute >= ? ORDER BY minute', [
            $mmsi, intdiv($from, 60),
        ]);
        $step = max(1, (int) ceil(count($pts) / 600));
        foreach ($pts as $i => $p) {
            if ($i % $step === 0 || $i === count($pts) - 1) {
                $trace[] = [(float) $p['lat'], (float) $p['lon'], (int) $p['minute'] * 60];
            }
        }
    }
    $v['trace'] = $trace;
    $v['has_local_photo'] = (bool) Db::value('SELECT 1 FROM vessel_photo WHERE mmsi = ?', [$mmsi]);
    // Links only: these sites do not allow their photos to be fetched automatically.
    $v['links'] = [
        // No MarineTraffic link: its vessel pages use an internal id, and neither an MMSI URL nor its search accepts an MMSI.
        'aiscatcher' => 'https://www.aiscatcher.org/ship/details/' . $mmsi,
        'vesselfinder' => 'https://www.vesselfinder.com/vessels/details/' . ($v['imo'] ?: $mmsi),
        'shipspotting' => 'https://www.shipspotting.com/photos/gallery?' . ($v['imo'] ? 'search_imo=' . (int) $v['imo'] : 'search_mmsi=' . $mmsi),
    ];
    return $v;
}

/** Photo looked up separately so that the vessel card opens at once. @return array<string, mixed> */
function photo(int $mmsi): array
{
    // Only for a vessel this station has received (1.1.6): no online look-up for any number sent to the API.
    $v = Db::one('SELECT imo FROM vessel WHERE mmsi = ?', [$mmsi]);
    if ($v === null) {
        return ['photo' => null];
    }
    $imo = $v['imo'];
    try {
        return ['photo' => Enrich::photo($mmsi, $imo !== null ? (int) $imo : null)];
    } catch (Throwable $e) {
        error_log('[aisseastats] photo lookup failed: ' . $e->getMessage());
        return ['photo' => null];
    }
}

/** @return array<int, array<string, mixed>> */
function search(string $s): array
{
    $s = trim($s);
    if (mb_strlen($s) < 2) {
        return [];
    }
    if (ctype_digit($s)) {
        return Db::all('SELECT mmsi, name, shiptype, country FROM vessel WHERE mmsi LIKE ? OR imo = ? ORDER BY last_seen DESC LIMIT 10', [$s . '%', (int) $s]);
    }
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s) . '%';
    return Db::all('SELECT mmsi, name, shiptype, country FROM vessel WHERE name LIKE ? ORDER BY last_seen DESC LIMIT 10', [$like]);
}

/**
 * Vessels behind one bar or row of the page: a ship type category, a flag,
 * a route (entry -> exit zone) or a declared destination, over the selected period.
 * @return array<string, mixed>
 */
function vesselList(string $by, DateTimeImmutable $sinceDay, int $sinceTs): array
{
    $cols = 'v.mmsi, v.name, v.shiptype, v.vclass, v.country, v.length_m, v.tags, v.last_seen';
    $bands = null; // set for a bar of the vessel chart
    // A bar of the vessel chart can be sorted by distance and limited to one distance band (1.1.2).
    $sort = ($_GET['sort'] ?? '') === 'dist' ? 'dist' : 'default';
    $band = isset($_GET['band']) && preg_match('/^[0-3]$/', (string) $_GET['band']) ? (int) $_GET['band'] : null;
    switch ($by) {
        case 'type':
            $cat = (string) ($_GET['value'] ?? '');
            if ($cat === 'other') {
                $known = implode(' OR ', array_map(static fn ($w) => '(' . $w . ')', array_values(TYPE_CATS)));
                $where = "NOT ({$known})";
            } elseif (isset(TYPE_CATS[$cat])) {
                $where = TYPE_CATS[$cat];
            } else {
                Web::json(['error' => 'unknown type'], 400);
            }
            $rows = Db::all("SELECT {$cols} FROM vessel v WHERE v.last_seen >= ? AND v.vclass NOT IN " . INFRA
                . " AND {$where} ORDER BY v.last_seen DESC LIMIT 300", [$sinceTs]);
            break;
        case 'flag':
            $cc = strtoupper((string) ($_GET['value'] ?? ''));
            if (!preg_match('/^[A-Z]{2}$/', $cc)) {
                Web::json(['error' => 'bad flag'], 400);
            }
            $rows = Db::all("SELECT {$cols} FROM vessel v WHERE v.last_seen >= ? AND v.vclass NOT IN " . INFRA
                . ' AND v.country = ? ORDER BY v.last_seen DESC LIMIT 300', [$sinceTs, $cc]);
            break;
        case 'route':
            $rows = Db::all("SELECT {$cols}, COUNT(*) AS passages, MAX(p.start_ts) AS last_passage
                FROM passage p JOIN vessel v ON v.mmsi = p.mmsi
                WHERE p.closed = 1 AND p.start_ts >= ? AND p.moved_nm >= 0.5 AND p.entry_zone = ? AND p.exit_zone = ?
                GROUP BY p.mmsi ORDER BY passages DESC, last_passage DESC LIMIT 300",
                [$sinceTs, mb_substr((string) ($_GET['from'] ?? ''), 0, 48), mb_substr((string) ($_GET['to'] ?? ''), 0, 48)]);
            break;
        case 'dest':
            $value = (string) ($_GET['value'] ?? '');
            $key = $value === Destinations::UNKNOWN ? $value : strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
            [$dkey, $dparams] = Destinations::sql();
            // 1.2.0: one type of vessel going to that destination (constellation).
            $cat = (string) ($_GET['type'] ?? '');
            $typeSql = '';
            if ($cat !== '') {
                if ($cat === 'other') {
                    $typeSql = ' AND NOT (' . implode(' OR ', array_map(static fn ($w) => '(' . $w . ')', array_values(TYPE_CATS)))
                        . ") AND v.vclass NOT IN ('SAR', 'EMRG')";
                } elseif ($cat === 'emergency' || $cat === 'sar_aircraft') {
                    $typeSql = " AND v.vclass = '" . ($cat === 'emergency' ? 'EMRG' : 'SAR') . "'";
                } elseif (isset(TYPE_CATS[$cat])) {
                    $typeSql = ' AND ' . TYPE_CATS[$cat] . " AND v.vclass NOT IN ('SAR', 'EMRG')";
                } else {
                    Web::json(['error' => 'unknown type'], 400);
                }
                $typeSql .= ' AND v.vclass NOT IN ' . INFRA;
            }
            $rows = Db::all("SELECT {$cols}, v.destination FROM vessel v WHERE v.last_seen >= ? AND destination IS NOT NULL
                AND destination <> '' AND {$dkey} = ?{$typeSql} ORDER BY v.last_seen DESC LIMIT 300", array_merge([$sinceTs], $dparams, [$key]));
            break;
        case 'link':
            // One link of the ports network (1.2.0).
            $clean = static fn (string $k): string => $k === Destinations::UNKNOWN ? $k : strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $k));
            $rows = Insights::linkVessels($clean((string) ($_GET['from'] ?? '')), $clean((string) ($_GET['to'] ?? '')), $sinceTs);
            break;
        case 'port':
            // One port of the ports network (1.2.2): the vessels of its destination history, as counted by the node.
            $rows = Insights::portVessels(strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($_GET['value'] ?? ''))), $sinceTs);
            break;
        case 'hour':
            // One bar of the 48 h chart (hourly detail is kept 35 days).
            $h = (int) ($_GET['t'] ?? 0);
            if ($h <= 0 || $h % 3600 !== 0) {
                Web::json(['error' => 'bad hour'], 400);
            }
            $where = $band !== null ? ' AND ' . Stats::bandSql('h.max_dist_nm') . ' = ' . $band : '';
            $order = $sort === 'dist' ? 'h.max_dist_nm DESC, v.mmsi' : 'v.name IS NULL, v.name, v.mmsi';
            $rows = Db::all("SELECT {$cols}, h.max_dist_nm AS dist FROM vessel_hourly h JOIN vessel v ON v.mmsi = h.mmsi
                WHERE h.hour_ts = ?{$where} ORDER BY {$order} LIMIT 300", [$h]);
            $bands = Db::all('SELECT ' . Stats::bandSql('max_dist_nm') . ' AS b, COUNT(*) AS n FROM vessel_hourly WHERE hour_ts = ? GROUP BY b', [$h]);
            break;
        case 'day':
        case 'month':
            // One bar of the daily or monthly chart.
            $value = (string) ($_GET['value'] ?? '');
            if ($by === 'day' ? !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) : !preg_match('/^\d{4}-\d{2}$/', $value)) {
                Web::json(['error' => 'bad date'], 400);
            }
            $first = $by === 'day' ? $value : $value . '-01';
            $last = $by === 'day' ? $value : date('Y-m-t', (int) strtotime($first . ' 00:00:00 UTC'));
            $having = $band !== null ? ' HAVING ' . Stats::bandSql('dist') . ' = ' . $band : '';
            // Descending order puts unknown distances (NULL) last.
            $order = $sort === 'dist' ? 'dist DESC, msgs DESC, v.mmsi' : 'msgs DESC, v.mmsi';
            $rows = Db::all("SELECT {$cols}, SUM(d.msgs) AS msgs, MAX(d.max_dist_nm) AS dist FROM vessel_daily d JOIN vessel v ON v.mmsi = d.mmsi
                WHERE d.day BETWEEN ? AND ? GROUP BY d.mmsi{$having} ORDER BY {$order} LIMIT 300", [$first, $last]);
            $bands = Db::all('SELECT ' . Stats::bandSql('d') . ' AS b, COUNT(*) AS n FROM (
                SELECT mmsi, MAX(max_dist_nm) AS d FROM vessel_daily WHERE day BETWEEN ? AND ? GROUP BY mmsi) x GROUP BY b', [$first, $last]);
            break;
        default:
            Web::json(['error' => 'unknown list'], 400);
    }
    $out = ['by' => $by, 'rows' => $rows, 'truncated' => count($rows) >= 300];
    if ($bands !== null) {
        // A bar of the vessel chart: each vessel's distance band (its furthest position in that hour, day or month)
        // and the totals per band for the whole bar, even when the list is cut at 300.
        $totals = [0, 0, 0, 0];
        foreach ($bands as $b) {
            $totals[(int) $b['b']] = (int) $b['n'];
        }
        foreach ($out['rows'] as &$r) {
            $r['dist'] = $r['dist'] !== null ? (float) $r['dist'] : null;
            $r['band'] = Stats::band($r['dist']);
        }
        unset($r);
        $out['bands'] = $totals;
        $out['limits'] = Stats::BAND_LIMITS;
        $out['sort'] = $sort;
        $out['band'] = $band;
    }
    return $out;
}
