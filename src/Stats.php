<?php
declare(strict_types=1);

namespace AISSeaStats;

/**
 * Statistics added in 1.1.0 (record times in 1.1.1): vessels by distance band, propagation days, furthest vessels and records,
 * time between passages ("regulars"), busiest hours and station reception.
 * Read-only queries; times are shown in the station's time zone.
 */
final class Stats
{
    /** Distance bands, in NM: below 20, 20 to 50, 50 and beyond, then "distance unknown". */
    public const BAND_LIMITS = [20, 50];
    /** A propagation day: range at least twice the usual one, 20 NM more, and 3 vessels beyond 1.5 × usual. */
    private const PROPAGATION_FACTOR = 2.0;
    private const PROPAGATION_MIN_GAIN_NM = 20.0;
    private const PROPAGATION_MIN_VESSELS = 3;
    private const BASELINE_DAYS = 30;
    private const BASELINE_MIN_DAYS = 7;
    /** Regulars: at least 4 passages (3 intervals) in the period. */
    public const REGULAR_MIN_GAPS = 3;

    /**
     * Live figures of the station (1.2.0), for MQTT / Home Assistant sensors: vessels seen today (station day),
     * vessels heard in the last 15 minutes, new vessels today, messages today and in the last hour, range today and
     * all-time record (NM), age of the last message (s), reception state (messages within the alert delay).
     * @return array<string, int|float|string|null>
     */
    public static function live(int $now, \DateTimeZone $tz): array
    {
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);
        $d = $today->format('Y-m-d');
        $infra = "('BASE','ATON')";
        $last = (int) Db::value('SELECT MAX(last_seen) FROM vessel');
        $after = max(5, min(1440, (int) (Alert::config()['after_min'] ?? 30))) * 60;
        $rangeToday = Db::value('SELECT MAX(max_dist_nm) FROM range_polar WHERE day = ?', [$d]);
        $record = Db::value('SELECT MAX(max_dist_nm) FROM range_polar');
        return [
            'vessels_today' => (int) Db::value('SELECT COUNT(DISTINCT mmsi) FROM vessel_daily WHERE day = ?', [$d]),
            'active_now' => (int) Db::value("SELECT COUNT(*) FROM vessel WHERE last_seen >= ? AND vclass NOT IN {$infra}", [$now - 900]),
            'new_today' => (int) Db::value("SELECT COUNT(*) FROM vessel WHERE first_seen >= ? AND vclass NOT IN {$infra}", [$today->getTimestamp()]),
            'msgs_today' => (int) Db::value('SELECT COALESCE(SUM(msgs), 0) FROM msgtype_daily WHERE day = ?', [$d]),
            'msgs_hour' => (int) Db::value('SELECT COALESCE(SUM(accepted), 0) FROM ingest_log WHERE ts >= ? AND error IS NULL', [$now - 3600]),
            'range_today' => $rangeToday !== null ? round((float) $rangeToday, 1) : null,
            'range_record' => $record !== null ? round((float) $record, 1) : null,
            'last_message_age' => $last > 0 ? max(0, $now - $last) : null,
            'reception' => $last > 0 && $now - $last < $after ? 'ON' : 'OFF',
            'ts' => $now,
        ] + self::receiverLive($now);
    }

    /**
     * Receiver health read from AIS-catcher (1.3.0), when the admin gave its web address: null when not read in
     * the last 5 minutes, so that Home Assistant shows "unknown" rather than an old value.
     * @return array<string, int|float|string|null>
     */
    public static function receiverLive(int $now): array
    {
        if (Receiver::config()['url'] === '') {
            return [];
        }
        $h = Settings::get('receiver_health');
        $fresh = is_array($h) && (int) ($h['ts'] ?? 0) >= $now - 300 && ($h['error'] ?? null) === null;
        return [
            'receiver_status' => $fresh ? ($h['status'] ?? null) : null,
            'noise_floor' => $fresh ? ($h['noise'] ?? null) : null,
            'clipping' => $fresh ? ($h['clip'] ?? null) : null,
            'freq_offset' => $fresh ? ($h['ppm'] ?? null) : null,
            'msgs_minute' => $fresh ? ($h['msgs'] ?? null) : null,
        ];
    }

    /** Page sizes of the Top vessels and Regulars cards (1.1.2). */
    public const PAGE_SIZES = [10, 20, 50, 100];
    private const MAX_PAGE = 10000;

    public static function pageSize(mixed $v): int
    {
        return in_array((int) $v, self::PAGE_SIZES, true) ? (int) $v : self::PAGE_SIZES[0];
    }

    /**
     * One page of a ranking. The query selects `COUNT(*) OVER () AS _total` (rows before LIMIT) and has no LIMIT.
     * A page past the end (the ranking shrank since the page was shown) gives the last page instead.
     * @param array<int, mixed> $params
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, limit: int}
     */
    public static function paged(string $sql, array $params, int $limit, int $page): array
    {
        $limit = self::pageSize($limit);
        $page = max(0, min(self::MAX_PAGE, $page));
        $rows = Db::all($sql . ' LIMIT ' . $limit . ' OFFSET ' . ($page * $limit), $params);
        if ($rows === [] && $page > 0) {
            $total = (int) (Db::all($sql . ' LIMIT 1', $params)[0]['_total'] ?? 0);
            $page = $total > 0 ? intdiv($total - 1, $limit) : 0;
            $rows = $total > 0 ? Db::all($sql . ' LIMIT ' . $limit . ' OFFSET ' . ($page * $limit), $params) : [];
        }
        $total = (int) ($rows[0]['_total'] ?? 0);
        foreach ($rows as &$r) {
            unset($r['_total']);
        }
        unset($r);
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    /**
     * Points spread evenly along a track (by distance), $k of them; null for a track too short to draw.
     * @param array<int, array{0: float, 1: float}> $pts [lat, lon] in time order
     * @return array<int, array{0: float, 1: float}>|null
     */
    public static function resampleTrack(array $pts, int $k): ?array
    {
        $n = count($pts);
        if ($n < 2 || $k < 2) {
            return null;
        }
        $cum = [0.0];
        for ($i = 1; $i < $n; $i++) {
            $cum[] = $cum[$i - 1] + Geo::distanceNm($pts[$i - 1][0], $pts[$i - 1][1], $pts[$i][0], $pts[$i][1]);
        }
        $total = $cum[$n - 1];
        if ($total < 0.3) {
            return null; // less than about 500 m: nothing to draw
        }
        $out = [];
        $j = 1;
        for ($s = 0; $s < $k; $s++) {
            $target = $total * $s / ($k - 1);
            while ($j < $n - 1 && $cum[$j] < $target) {
                $j++;
            }
            $seg = $cum[$j] - $cum[$j - 1];
            $f = $seg > 0 ? max(0.0, min(1.0, ($target - $cum[$j - 1]) / $seg)) : 0.0;
            $out[] = [$pts[$j - 1][0] + ($pts[$j][0] - $pts[$j - 1][0]) * $f, $pts[$j - 1][1] + ($pts[$j][1] - $pts[$j - 1][1]) * $f];
        }
        return $out;
    }

    /**
     * Path drawn for a route (1.1.5): among real tracks of the route, the most typical one (medoid: the track
     * closest on average to all the others, point by point along the way). A real track follows the river or the
     * fairway, where an average of tracks would cut across the land; an odd track (detour, bad position) is not chosen.
     * @param array<int, array<int, array{0: float, 1: float}>> $tracks [lat, lon] points in time order
     * @return array<int, array{0: float, 1: float}>|null the chosen track, $points points long, rounded
     */
    public static function routePath(array $tracks, int $points = 64): ?array
    {
        $k = 24;
        $res = [];
        foreach ($tracks as $i => $t) {
            $r = self::resampleTrack($t, $k);
            if ($r !== null) {
                $res[$i] = $r;
            }
        }
        if ($res === []) {
            return null;
        }
        $best = null;
        $bestCost = INF;
        foreach ($res as $i => $a) {
            $cost = 0.0;
            foreach ($res as $j => $b) {
                if ($i === $j) {
                    continue;
                }
                for ($p = 0; $p < $k; $p++) {
                    $cost += Geo::distanceNm($a[$p][0], $a[$p][1], $b[$p][0], $b[$p][1]);
                }
            }
            if ($cost < $bestCost) {
                $bestCost = $cost;
                $best = $i;
            }
        }
        $path = self::resampleTrack($tracks[$best], $points) ?? [];
        return array_map(static fn ($pt) => [round($pt[0], 5), round($pt[1], 5)], $path);
    }

    /** SQL giving the band index (0, 1, 2; 3 = unknown) of a distance column. */
    public static function bandSql(string $col): string
    {
        [$a, $b] = self::BAND_LIMITS;
        return "CASE WHEN {$col} IS NULL THEN 3 WHEN {$col} < {$a} THEN 0 WHEN {$col} < {$b} THEN 1 ELSE 2 END";
    }

    public static function band(?float $nm): int
    {
        [$a, $b] = self::BAND_LIMITS;
        return $nm === null ? 3 : ($nm < $a ? 0 : ($nm < $b ? 1 : 2));
    }

    /** @return array<int, array<int, int>> hour_ts => [n0, n1, n2, unknown] */
    public static function bandsByHour(int $from): array
    {
        $out = [];
        foreach (Db::all('SELECT hour_ts, ' . self::bandSql('max_dist_nm') . ' AS b, COUNT(*) AS n
                FROM vessel_hourly WHERE hour_ts >= ? GROUP BY hour_ts, b', [$from]) as $r) {
            $out[(int) $r['hour_ts']] ??= [0, 0, 0, 0];
            $out[(int) $r['hour_ts']][(int) $r['b']] = (int) $r['n'];
        }
        return $out;
    }

    /**
     * Trailing mean of daily values (1.3.3, the trend line of the vessel chart): for each day, the mean of the valid
     * days among it and the window - 1 days before. A day is left out when it is not valid (no message at all: the
     * receiver was off, not a quiet sea; today: not over yet). Null when fewer than half the window is valid, and for
     * a day that is not valid itself, so the line stops over an outage instead of dipping.
     * @param array<int, int|float> $values
     * @param array<int, bool> $valid same keys as $values, in order
     * @return array<int, float|null>
     */
    public static function trailingMean(array $values, array $valid, int $window = 7): array
    {
        $values = array_values($values);
        $valid = array_values($valid);
        $need = (int) ceil($window / 2);
        $out = [];
        foreach ($values as $i => $v) {
            if (empty($valid[$i])) {
                $out[] = null;
                continue;
            }
            $sum = 0.0;
            $n = 0;
            for ($j = max(0, $i - $window + 1); $j <= $i; $j++) {
                if (!empty($valid[$j])) {
                    $sum += (float) $values[$j];
                    $n++;
                }
            }
            $out[] = $n >= $need ? round($sum / $n, 1) : null;
        }
        return $out;
    }

    /** @return array<string, array<int, int>> Y-m-d => [n0, n1, n2, unknown] */
    public static function bandsByDay(string $fromDay): array
    {
        $out = [];
        foreach (Db::all('SELECT day, ' . self::bandSql('max_dist_nm') . ' AS b, COUNT(*) AS n
                FROM vessel_daily WHERE day >= ? GROUP BY day, b', [$fromDay]) as $r) {
            $out[(string) $r['day']] ??= [0, 0, 0, 0];
            $out[(string) $r['day']][(int) $r['b']] = (int) $r['n'];
        }
        return $out;
    }

    /** Unique vessels per month, each counted in the band of its furthest position that month. @return array<string, array<int, int>> */
    public static function bandsByMonth(string $fromDay): array
    {
        $out = [];
        foreach (Db::all('SELECT m, ' . self::bandSql('d') . " AS b, COUNT(*) AS n FROM (
                    SELECT DATE_FORMAT(day, '%Y-%m') AS m, mmsi, MAX(max_dist_nm) AS d
                    FROM vessel_daily WHERE day >= ? GROUP BY m, mmsi) x
                GROUP BY m, b", [$fromDay]) as $r) {
            $out[(string) $r['m']] ??= [0, 0, 0, 0];
            $out[(string) $r['m']][(int) $r['b']] = (int) $r['n'];
        }
        return $out;
    }

    /**
     * Days of exceptional reception (tropospheric ducting): the day's range is at least twice the usual
     * range (median of the previous 30 days' ranges), 20 NM more, and at least 3 vessels were heard beyond
     * 1.5 × the usual range, so one stray message cannot make an event.
     * @return array<int, array{t: string, max: float, usual: float, threshold: float, far: int}>
     */
    public static function propagation(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $start = $from->modify('-' . self::BASELINE_DAYS . ' days');
        $range = [];
        foreach (Db::all('SELECT day, max_dist_nm FROM stats_daily WHERE day >= ? AND day <= ? AND max_dist_nm IS NOT NULL',
            [$start->format('Y-m-d'), $to->format('Y-m-d')]) as $r) {
            $range[(string) $r['day']] = (float) $r['max_dist_nm'];
        }
        $events = [];
        for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            if (!isset($range[$k])) {
                continue;
            }
            $prev = [];
            for ($p = $d->modify('-' . self::BASELINE_DAYS . ' days'); $p < $d; $p = $p->modify('+1 day')) {
                if (isset($range[$p->format('Y-m-d')])) {
                    $prev[] = $range[$p->format('Y-m-d')];
                }
            }
            if (count($prev) < self::BASELINE_MIN_DAYS) {
                continue;
            }
            $usual = self::median($prev);
            $max = $range[$k];
            if ($usual <= 0 || $max < self::PROPAGATION_FACTOR * $usual || $max - $usual < self::PROPAGATION_MIN_GAIN_NM) {
                continue;
            }
            $threshold = round(1.5 * $usual, 1);
            $far = (int) Db::value('SELECT COUNT(*) FROM vessel_daily WHERE day = ? AND max_dist_nm > ?', [$k, $threshold]);
            if ($far >= self::PROPAGATION_MIN_VESSELS) {
                $events[] = ['t' => $k, 'max' => $max, 'usual' => round($usual, 1), 'threshold' => $threshold, 'far' => $far];
            }
        }
        return $events;
    }

    /** @param array<int, float> $values */
    public static function median(array $values): float
    {
        sort($values);
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        return $n % 2 ? (float) $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }

    /**
     * Furthest vessels of the period, one line per vessel, with the day and direction of its record.
     * @return array<int, array<string, mixed>>
     */
    public static function furthest(string $fromDay, ?\DateTimeZone $tz = null, int $limit = 5): array
    {
        $out = [];
        foreach (Db::all('SELECT mmsi, MAX(max_dist_nm) AS d FROM range_polar WHERE day >= ? GROUP BY mmsi ORDER BY d DESC LIMIT ' . max(1, $limit),
            [$fromDay]) as $r) {
            $rec = Db::one('SELECT day, sector, ts FROM range_polar WHERE mmsi = ? AND day >= ? ORDER BY max_dist_nm DESC, day DESC LIMIT 1',
                [(int) $r['mmsi'], $fromDay]);
            $v = Db::one('SELECT mmsi, name, country, shiptype, vclass, length_m FROM vessel WHERE mmsi = ?', [(int) $r['mmsi']])
                ?? ['mmsi' => (int) $r['mmsi'], 'name' => null, 'country' => null, 'shiptype' => null, 'vclass' => '', 'length_m' => null];
            $out[] = $v + [
                'dist' => (float) $r['d'],
                'day' => $rec['day'] ?? null,
                'ts' => $rec !== null ? self::timeOnDay($rec['ts'], (string) $rec['day'], $tz ?? new \DateTimeZone('UTC')) : null,
                'dir' => $rec !== null ? Geo::sectorLabel((int) $rec['sector'] * 10 + 5) : null,
            ];
        }
        return $out;
    }

    /**
     * The record of each 10° sector (since a day, or all time): vessel, day and, when known, time.
     * A time not on the record's day (station time zone) is dropped: it can only come from an approximate backfill.
     * @return array<int, array<string, mixed>|null> 36 entries, null for a sector without record
     */
    public static function sectorRecords(?string $fromDay, \DateTimeZone $tz): array
    {
        $out = array_fill(0, 36, null);
        $rows = Db::all('SELECT x.sector, x.day, x.max_dist_nm, x.mmsi, x.ts, v.name, v.country FROM (
                SELECT sector, day, max_dist_nm, mmsi, ts,
                       ROW_NUMBER() OVER (PARTITION BY sector ORDER BY max_dist_nm DESC, day DESC) AS rn
                FROM range_polar' . ($fromDay !== null ? ' WHERE day >= ?' : '') . '
            ) x LEFT JOIN vessel v ON v.mmsi = x.mmsi WHERE x.rn = 1', $fromDay !== null ? [$fromDay] : []);
        foreach ($rows as $r) {
            $sector = (int) $r['sector'];
            if ($sector < 0 || $sector > 35) {
                continue;
            }
            $out[$sector] = [
                'mmsi' => (int) $r['mmsi'],
                'name' => $r['name'],
                'country' => $r['country'],
                'day' => (string) $r['day'],
                'ts' => self::timeOnDay($r['ts'], (string) $r['day'], $tz),
            ];
        }
        return $out;
    }

    /** The time of a record, or null when unknown or not on the record's day (station time zone). */
    public static function timeOnDay(mixed $ts, string $day, \DateTimeZone $tz): ?int
    {
        if ($ts === null || $ts === '' || (int) $ts <= 0) {
            return null;
        }
        return (new \DateTimeImmutable('@' . (int) $ts))->setTimezone($tz)->format('Y-m-d') === $day ? (int) $ts : null;
    }

    /**
     * Time between consecutive passages: from the end of one to the start of the next.
     * @param array<int, array{start_ts: int|string, end_ts: int|string}> $passages ordered by start
     * @return array<int, int> seconds
     */
    public static function gapsOf(array $passages): array
    {
        $gaps = [];
        $prevEnd = null;
        foreach ($passages as $p) {
            if ($prevEnd !== null && (int) $p['start_ts'] > $prevEnd) {
                $gaps[] = (int) $p['start_ts'] - $prevEnd;
            }
            $prevEnd = max($prevEnd ?? 0, (int) $p['end_ts']);
        }
        return $gaps;
    }

    /** @param array<int, int> $gaps @return array{count: int, avg: int, min: int, max: int, sd: int}|null */
    public static function gapStats(array $gaps): ?array
    {
        $n = count($gaps);
        if ($n === 0) {
            return null;
        }
        $avg = array_sum($gaps) / $n;
        $var = 0.0;
        foreach ($gaps as $g) {
            $var += ($g - $avg) ** 2;
        }
        return ['count' => $n, 'avg' => (int) round($avg), 'min' => min($gaps), 'max' => max($gaps), 'sd' => (int) round(sqrt($var / $n))];
    }

    /** @return array{count: int, avg: int, min: int, max: int, sd: int}|null */
    public static function vesselGaps(int $mmsi): ?array
    {
        return self::gapStats(self::gapsOf(Db::all('SELECT start_ts, end_ts FROM passage WHERE mmsi = ? ORDER BY start_ts', [$mmsi])));
    }

    /**
     * Vessels that come back most regularly: at least 4 passages in the period, ranked by the spread of
     * the time between passages relative to its average (coefficient of variation), then by passages.
     * @return array<int, array<string, mixed>>
     */
    public static function regulars(int $sinceTs, int $limit = 10): array
    {
        return self::regularsPage($sinceTs, $limit, 0)['rows'];
    }

    /**
     * One page of the regulars, best first, with the number of regulars in the period.
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, limit: int}
     */
    public static function regularsPage(int $sinceTs, int $limit, int $page): array
    {
        // Computed by the database (window function): light on memory even with a year of a busy coast.
        $ranked = [];
        $res = self::paged("SELECT y.*, COUNT(*) OVER () AS _total FROM (
                SELECT mmsi, COUNT(*) AS gaps, AVG(g) AS avg_s, STDDEV_POP(g) AS sd_s, MIN(g) AS min_s, MAX(g) AS max_s
                FROM (SELECT p.mmsi, CAST(p.start_ts AS SIGNED) - LAG(CAST(p.end_ts AS SIGNED)) OVER (PARTITION BY p.mmsi ORDER BY p.start_ts) AS g
                      FROM passage p JOIN vessel v ON v.mmsi = p.mmsi
                      WHERE p.start_ts >= ? AND v.vclass NOT IN ('BASE','ATON')) x
                WHERE g > 0 GROUP BY mmsi HAVING gaps >= ?) y
            ORDER BY sd_s / avg_s, gaps DESC, mmsi", [$sinceTs, self::REGULAR_MIN_GAPS], $limit, $page);
        foreach ($res['rows'] as $r) {
            $avg = (int) round((float) $r['avg_s']);
            $ranked[] = ['mmsi' => (int) $r['mmsi'], 'passages' => (int) $r['gaps'] + 1, 'count' => (int) $r['gaps'],
                'avg' => $avg, 'min' => (int) $r['min_s'], 'max' => (int) $r['max_s'], 'sd' => (int) round((float) $r['sd_s']),
                'cv' => $avg > 0 ? (float) $r['sd_s'] / $avg : 0.0];
        }
        if ($ranked === []) {
            return ['rows' => []] + $res;
        }
        $info = [];
        $in = implode(',', array_fill(0, count($ranked), '?'));
        foreach (Db::all("SELECT mmsi, name, country, shiptype, vclass, length_m FROM vessel WHERE mmsi IN ($in)", array_column($ranked, 'mmsi')) as $v) {
            $info[(int) $v['mmsi']] = $v;
        }
        $res['rows'] = array_map(static fn ($r) => array_merge($info[$r['mmsi']] ?? [], $r, ['cv' => round($r['cv'], 3)]), $ranked);
        return $res;
    }

    /**
     * Average number of vessels per local weekday (1 = Monday) and hour, over the hours when messages
     * were received (hours with no message at all are not counted, so an outage does not look like calm).
     * @return array{cells: array<int, array<int, float|null>>, max: float, hours: int}
     */
    public static function heatmap(int $sinceTs, \DateTimeZone $tz): array
    {
        $sum = array_fill(1, 7, array_fill(0, 24, 0));
        $n = array_fill(1, 7, array_fill(0, 24, 0));
        $dt = new \DateTime('now', $tz);
        $hours = 0;
        foreach (Db::all('SELECT hour_ts, vessels FROM stats_hourly WHERE hour_ts >= ? AND msgs > 0', [$sinceTs]) as $r) {
            [$wd, $h] = explode(' ', $dt->setTimestamp((int) $r['hour_ts'])->format('N G'));
            $sum[(int) $wd][(int) $h] += (int) $r['vessels'];
            $n[(int) $wd][(int) $h]++;
            $hours++;
        }
        $cells = [];
        $max = 0.0;
        for ($wd = 1; $wd <= 7; $wd++) {
            for ($h = 0; $h < 24; $h++) {
                $avg = $n[$wd][$h] > 0 ? round($sum[$wd][$h] / $n[$wd][$h], 1) : null;
                $cells[$wd - 1][$h] = $avg;
                $max = max($max, (float) $avg);
            }
        }
        return ['cells' => $cells, 'max' => $max, 'hours' => $hours];
    }

    /**
     * Reception per hour: a strip per local day (the last $rows days) and, over the whole period,
     * the share of hours with messages and the gaps without any.
     * Cell states: ok, none (no message), now (current hour, nothing yet), before (station not yet
     * receiving), future, skip (hour that does not exist: daylight saving change).
     * @return array<string, mixed>
     */
    public static function uptime(int $days, int $rows, int $now, \DateTimeZone $tz): array
    {
        $curHour = intdiv($now, 3600) * 3600;
        $first = Db::value('SELECT MIN(hour_ts) FROM stats_hourly WHERE msgs > 0');
        $first = $first === null ? null : (int) $first;
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);

        // Strip: the last $rows local days.
        $stripStart = $today->modify('-' . ($rows - 1) . ' days');
        $ok = [];
        foreach (Db::all('SELECT hour_ts FROM stats_hourly WHERE hour_ts >= ? AND msgs > 0', [$stripStart->getTimestamp()]) as $r) {
            $ok[(int) $r['hour_ts']] = true;
        }
        $strip = [];
        for ($d = $stripStart; $d <= $today; $d = $d->modify('+1 day')) {
            $strip[$d->format('Y-m-d')] = array_fill(0, 24, 'skip');
        }
        $dt = new \DateTime('now', $tz);
        $end = $today->modify('+1 day')->getTimestamp();
        for ($h = intdiv($stripStart->getTimestamp(), 3600) * 3600; $h < $end; $h += 3600) {
            [$day, $hour] = explode(' ', $dt->setTimestamp($h)->format('Y-m-d G'));
            if (!isset($strip[$day])) {
                continue;
            }
            $state = match (true) {
                isset($ok[$h]) => 'ok',
                $h > $curHour => 'future',
                $first === null || $h < intdiv($first, 3600) * 3600 => 'before',
                $h === $curHour => 'now',
                default => 'none',
            };
            // A local hour seen twice (end of daylight saving time): one hour with messages is enough.
            if ($strip[$day][(int) $hour] !== 'ok') {
                $strip[$day][(int) $hour] = $state;
            }
        }
        $stripOut = [];
        foreach ($strip as $day => $cells) {
            $stripOut[] = ['day' => $day, 'cells' => $cells];
        }

        // Whole period: completed hours since the station started receiving.
        $periodStart = $today->modify('-' . (max(1, $days) - 1) . ' days')->getTimestamp();
        $from = $first === null ? null : max(intdiv($periodStart, 3600) * 3600, intdiv($first, 3600) * 3600);
        $total = $from === null ? 0 : max(0, intdiv($curHour - $from, 3600));
        $gaps = [];
        $okHours = 0;
        if ($total > 0) {
            $prev = $from - 3600;
            $hoursOk = array_map('intval', array_column(Db::all('SELECT hour_ts FROM stats_hourly WHERE hour_ts >= ? AND hour_ts < ? AND msgs > 0 ORDER BY hour_ts',
                [$from, $curHour]), 'hour_ts'));
            $okHours = count($hoursOk);
            foreach (array_merge($hoursOk, [$curHour]) as $h) {
                if ($h - $prev > 3600) {
                    $gaps[] = ['from' => $prev + 3600, 'to' => $h, 'hours' => intdiv($h - $prev - 3600, 3600)];
                }
                $prev = $h;
            }
        }
        $gapsTotal = count($gaps);
        $longest = $gaps === [] ? 0 : max(array_column($gaps, 'hours'));
        usort($gaps, static fn ($a, $b) => $b['from'] <=> $a['from']);
        return [
            'strip' => $stripOut,
            'first' => $first,
            'hours' => $total,
            'ok_hours' => $okHours,
            'uptime' => $total > 0 ? round(100 * $okHours / $total, 1) : null,
            'gaps' => array_slice($gaps, 0, 5),
            'gaps_total' => $gapsTotal,
            'longest' => $longest,
        ];
    }
}
