<?php
declare(strict_types=1);

namespace AISSeaStats;

/**
 * Data analysis and clean-up (1.3.4). The analysis only reads; the admin picks what to remove and confirms, and the
 * removal is one transaction (all or nothing) that computes again the counts it touched.
 *
 * - Range spikes: a range record far above the usual range of its direction and of the directions beside it.
 * - Far positions: beyond a distance in NM, suggested from the station's own data.
 * - Ghost MMSIs: vessels heard 1 or 2 times on a single day, over a day ago (named ones kept unless asked).
 * - Jumping vessels: the most positions left out at an impossible speed or beyond the range, last 30 days.
 *
 * Distances are measured from the station: a roaming station, or several sites feeding one AISSeaStats, only get the
 * MMSI-based parts. Thresholds depend on where the station is: on a river, traffic follows a narrow corridor and long
 * distances are wrong; on a coast, ducting can carry far, and the days of exceptional propagation are left alone.
 */
final class Cleanup
{
    public const ENVIRONMENTS = ['coast', 'river'];
    /** A spike is above this many times the usual range of its direction, and this many NM more. */
    public const SPIKE_FACTOR = ['river' => 2.5, 'coast' => 4.0];
    public const SPIKE_MIN_GAIN_NM = ['river' => 3.0, 'coast' => 20.0];
    /** Suggested far limit: the furthest daily distance of 99 % of the vessel days, times this. */
    public const FAR_FACTOR = ['river' => 1.5, 'coast' => 2.0];
    public const FAR_MIN_NM = 10.0;
    public const GHOST_MAX_MSGS = 2;
    public const GHOST_MIN_AGE_S = 86400;
    public const JUMP_DAYS = 30;
    public const JUMP_MIN = 5;
    /** Sectors of range_polar (10° each), and the neighbours compared on each side. */
    private const SECTORS = 36;
    private const NEIGHBOURS = 3;

    /** 'coast' or 'river': the admin's choice, or guessed from the data. */
    public static function environment(): string
    {
        $env = (string) Settings::get('station_env');
        return in_array($env, self::ENVIRONMENTS, true) ? $env : self::suggestEnvironment();
    }

    /**
     * Guessed from the data: inland vessels (ENI number) are at least a fifth of the named vessels, or 90 % of the
     * vessel days stay within 12 NM. Coast otherwise, and without data.
     */
    public static function suggestEnvironment(): string
    {
        $r = Db::one("SELECT COUNT(*) AS named, COALESCE(SUM(eni IS NOT NULL AND eni <> ''), 0) AS eni FROM vessel
            WHERE name IS NOT NULL AND name <> '' AND vclass NOT IN ('BASE','ATON')");
        $named = (int) ($r['named'] ?? 0);
        if ($named >= 10 && (int) $r['eni'] / $named >= 0.2) {
            return 'river';
        }
        $p90 = self::percentile('vessel_daily', 'max_dist_nm', 0.90);
        return $p90 !== null && $p90 < 12.0 ? 'river' : 'coast';
    }

    /** 'full', 'roaming' (no fixed station), 'multisite' (posts from places apart) or 'nostation'. */
    public static function mode(int $now): string
    {
        if (Settings::get('station_roaming')) {
            return 'roaming';
        }
        if (!Settings::hasStation()) {
            return 'nostation';
        }
        return Receiver::otherSites($now) !== [] ? 'multisite' : 'full';
    }

    /**
     * The whole analysis, read only.
     * @return array<string, mixed>
     */
    public static function analyse(int $now, ?float $farLimit = null, bool $includeNamed = false): array
    {
        $mode = self::mode($now);
        $env = self::environment();
        $out = ['mode' => $mode, 'env' => $env, 'env_setting' => (string) Settings::get('station_env'),
            'env_guess' => self::suggestEnvironment(), 'sites' => Receiver::otherSites($now),
            'spikes' => [], 'far' => null, 'ghosts' => self::ghosts($now, $includeNamed), 'include_named' => $includeNamed,
            'jumpers' => self::jumpers($now), 'keep_days' => []];
        if ($mode !== 'full') {
            return $out;
        }
        $keep = $env === 'coast' ? self::propagationDays() : [];
        $out['keep_days'] = $keep;
        $out['spikes'] = self::spikes($env, $keep);
        $suggested = self::suggestFar($env);
        $limit = $farLimit !== null && $farLimit > 0 ? round($farLimit, 1) : $suggested;
        $out['far'] = ['suggested' => $suggested, 'limit' => $limit,
            'counts' => $limit !== null ? self::farCounts($limit, $keep) : null];
        return $out;
    }

    /**
     * Range records far above the usual range of their direction: per 10° sector, the usual range is the 90th
     * percentile of its daily records (at least 5 days), or the median of the 3 sectors on each side when higher
     * (a direction along a river is long, the land beside it short: each keeps its own usual range).
     * @param array<int, string> $keepDays days left alone (exceptional propagation, coast)
     * @return array<int, array{day: string, sector: int, dist: float, usual: float, mmsi: int, name: ?string}>
     */
    public static function spikes(string $env, array $keepDays = []): array
    {
        $keep = array_flip($keepDays);
        $bySector = array_fill(0, self::SECTORS, []);
        $rows = [];
        foreach (Db::all('SELECT day, sector, max_dist_nm, mmsi FROM range_polar') as $r) {
            $day = (string) $r['day'];
            if (isset($keep[$day])) {
                continue;
            }
            $s = (int) $r['sector'] % self::SECTORS;
            $bySector[$s][] = (float) $r['max_dist_nm'];
            $rows[] = ['day' => $day, 'sector' => $s, 'dist' => (float) $r['max_dist_nm'], 'mmsi' => (int) $r['mmsi']];
        }
        $usual = [];
        foreach ($bySector as $s => $d) {
            $usual[$s] = count($d) >= 5 ? self::quantile($d, 0.90) : null;
        }
        $factor = self::SPIKE_FACTOR[$env] ?? self::SPIKE_FACTOR['coast'];
        $gain = self::SPIKE_MIN_GAIN_NM[$env] ?? self::SPIKE_MIN_GAIN_NM['coast'];
        $threshold = [];
        for ($s = 0; $s < self::SECTORS; $s++) {
            $around = [];
            for ($k = 1; $k <= self::NEIGHBOURS; $k++) {
                foreach ([($s + $k) % self::SECTORS, ($s - $k + self::SECTORS) % self::SECTORS] as $n) {
                    if ($usual[$n] !== null) {
                        $around[] = $usual[$n];
                    }
                }
            }
            $ref = max($usual[$s] ?? 0.0, $around !== [] ? Stats::median($around) : 0.0);
            $threshold[$s] = $ref > 0 ? [max($factor * $ref, $ref + $gain), $ref] : null;
        }
        $out = [];
        foreach ($rows as $r) {
            $t = $threshold[$r['sector']];
            if ($t !== null && $r['dist'] > $t[0]) {
                $out[] = $r + ['usual' => round($t[1], 1)];
            }
        }
        usort($out, static fn (array $a, array $b): int => $b['dist'] <=> $a['dist']);
        $names = self::names(array_column($out, 'mmsi'));
        foreach ($out as &$o) {
            $o['name'] = $names[$o['mmsi']] ?? null;
        }
        unset($o);
        return $out;
    }

    /** Suggested far limit in NM, rounded up to 5; null with fewer than 50 vessel days. */
    public static function suggestFar(string $env): ?float
    {
        if ((int) Db::value('SELECT COUNT(*) FROM vessel_daily WHERE max_dist_nm IS NOT NULL') < 50) {
            return null;
        }
        $p99 = (float) self::percentile('vessel_daily', 'max_dist_nm', 0.99);
        $limit = $p99 * (self::FAR_FACTOR[$env] ?? self::FAR_FACTOR['coast']);
        return max(self::FAR_MIN_NM, ceil($limit / 5) * 5);
    }

    /**
     * What lies beyond the limit.
     * @param array<int, string> $keepDays
     * @return array{records: int, vessel_days: int, positions: int, cells: int, passages: int}
     */
    public static function farCounts(float $limit, array $keepDays = []): array
    {
        [$notDay, $pDay] = self::notIn('day', $keepDays);
        [$notMinute, $pMin] = self::notInTime('minute', 60, $keepDays);
        [$dist, $pDist] = self::distanceSql('lat', 'lon');
        return [
            'records' => (int) Db::value("SELECT COUNT(*) FROM range_polar WHERE max_dist_nm > ? $notDay", array_merge([$limit], $pDay)),
            'vessel_days' => (int) Db::value("SELECT COUNT(*) FROM vessel_daily WHERE max_dist_nm > ? $notDay", array_merge([$limit], $pDay)),
            'positions' => (int) Db::value("SELECT COUNT(*) FROM position WHERE $dist > ? $notMinute", array_merge($pDist, [$limit], $pMin)),
            'cells' => self::cells($limit, $keepDays, false),
            'passages' => (int) Db::value('SELECT COUNT(*) FROM passage WHERE max_dist_nm > ?', [$limit]),
        ];
    }

    /**
     * Ghost MMSIs: heard at most twice, on a single day, over a day ago; base stations and aids to navigation are
     * left out, and so are named vessels unless asked.
     * @return array{count: int, sample: array<int, array<string, mixed>>}
     */
    public static function ghosts(int $now, bool $includeNamed = false): array
    {
        [$where, $p] = self::ghostWhere($now, $includeNamed);
        return [
            'count' => (int) Db::value("SELECT COUNT(*) FROM vessel WHERE $where", $p),
            'sample' => Db::all("SELECT mmsi, name, msgs, first_seen FROM vessel WHERE $where ORDER BY first_seen DESC LIMIT 10", $p),
        ];
    }

    /**
     * Vessels with the most positions left out (impossible speed, beyond the range) in the last 30 days, not excluded yet.
     * @return array<int, array{mmsi: int, name: ?string, speed: int, far: int, msgs: int}>
     */
    public static function jumpers(int $now): array
    {
        $since = gmdate('Y-m-d', $now - self::JUMP_DAYS * 86400);
        $rows = Db::all('SELECT r.mmsi, SUM(r.speed) AS speed, SUM(r.far) AS far, v.name, COALESCE(v.msgs, 0) AS msgs
            FROM reject_daily r LEFT JOIN vessel v ON v.mmsi = r.mmsi
            WHERE r.day >= ? AND r.mmsi NOT IN (SELECT mmsi FROM mmsi_ban)
            GROUP BY r.mmsi, v.name, v.msgs HAVING SUM(r.speed) + SUM(r.far) >= ?
            ORDER BY SUM(r.speed) + SUM(r.far) DESC LIMIT 30', [$since, self::JUMP_MIN]);
        return array_map(static fn (array $r): array => ['mmsi' => (int) $r['mmsi'], 'name' => $r['name'] !== null ? (string) $r['name'] : null,
            'speed' => (int) $r['speed'], 'far' => (int) $r['far'], 'msgs' => (int) $r['msgs']], $rows);
    }

    /**
     * Remove what the admin picked. The analysis is run again here, so only what it finds is removed.
     * @param array{spikes?: bool, far?: ?float, ghosts?: bool, include_named?: bool, exclude?: array<int, int>} $pick
     * @return array{spikes: int, far: int, ghosts: int, excluded: int}
     */
    public static function apply(array $pick, int $now): array
    {
        $a = self::analyse($now, isset($pick['far']) ? (float) $pick['far'] : null, (bool) ($pick['include_named'] ?? false));
        $done = ['spikes' => 0, 'far' => 0, 'ghosts' => 0, 'excluded' => 0];
        $jumpers = array_column($a['jumpers'], 'mmsi');
        $exclude = array_values(array_intersect(array_map('intval', $pick['exclude'] ?? []), $jumpers));
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            if (!empty($pick['spikes']) && $a['mode'] === 'full' && $a['spikes'] !== []) {
                $done['spikes'] = self::dropSpikes($a['spikes']);
            }
            if (isset($pick['far']) && $a['mode'] === 'full' && $a['far'] !== null && $a['far']['limit'] !== null) {
                $done['far'] = self::dropBeyond((float) $a['far']['limit'], $a['keep_days']);
            }
            if (!empty($pick['ghosts']) && $a['ghosts']['count'] > 0) {
                [$where, $p] = self::ghostWhere($now, (bool) ($pick['include_named'] ?? false));
                $done['ghosts'] = DataReset::vessels(array_map('intval', array_column(Db::all("SELECT mmsi FROM vessel WHERE $where", $p), 'mmsi')));
            }
            foreach ($exclude as $mmsi) {
                self::banRow($mmsi, 'jumps', $now);
            }
            if ($exclude !== []) {
                DataReset::vessels($exclude);
                $done['excluded'] = count($exclude);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $done;
    }

    // ---------- Excluded MMSIs ----------

    /** @return array<int, array{mmsi: int, ts: int, note: ?string, name: ?string}> */
    public static function bans(): array
    {
        return array_map(static fn (array $r): array => ['mmsi' => (int) $r['mmsi'], 'ts' => (int) $r['ts'],
            'note' => $r['note'] !== null ? (string) $r['note'] : null, 'name' => $r['name'] !== null ? (string) $r['name'] : null],
            Db::all('SELECT b.mmsi, b.ts, b.note, v.name FROM mmsi_ban b LEFT JOIN vessel v ON v.mmsi = b.mmsi ORDER BY b.ts DESC'));
    }

    /** Exclude an MMSI; with $purge, what is stored about it goes too (one transaction). */
    public static function ban(int $mmsi, ?string $note, bool $purge, int $now): void
    {
        if ($mmsi < 1 || $mmsi > 999999999) {
            throw new \InvalidArgumentException('invalid MMSI');
        }
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            self::banRow($mmsi, $note, $now);
            if ($purge) {
                DataReset::vessels([$mmsi]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function unban(int $mmsi): bool
    {
        return Db::run('DELETE FROM mmsi_ban WHERE mmsi = ?', [$mmsi])->rowCount() > 0;
    }

    private static function banRow(int $mmsi, ?string $note, int $now): void
    {
        $note = $note !== null ? trim(preg_replace('/[\x00-\x1f\x7f]/u', '', $note) ?? '') : '';
        Db::run('INSERT INTO mmsi_ban (mmsi, ts, note) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE note = COALESCE(VALUES(note), note)',
            [$mmsi, $now, $note !== '' ? mb_substr($note, 0, 64) : null]);
    }

    // ---------- Removal ----------

    /**
     * Each spike: its record, and the same vessel's distances of that day at or beyond it (day and hours set to
     * unknown distance, positions removed, passages without a furthest distance).
     * @param array<int, array{day: string, sector: int, dist: float, mmsi: int}> $spikes
     */
    private static function dropSpikes(array $spikes): int
    {
        $tz = Settings::timezone();
        [$dist, $pDist] = self::distanceSql('lat', 'lon');
        $days = [];
        $hours = [];
        $mmsis = [];
        foreach ($spikes as $s) {
            $from = (new \DateTimeImmutable($s['day'], $tz))->getTimestamp();
            $to = (new \DateTimeImmutable($s['day'], $tz))->modify('+1 day')->getTimestamp();
            $at = $s['dist'] - 0.01;
            Db::run('DELETE FROM range_polar WHERE day = ? AND sector = ?', [$s['day'], $s['sector']]);
            Db::run('UPDATE vessel_daily SET max_dist_nm = NULL WHERE day = ? AND mmsi = ? AND max_dist_nm >= ?', [$s['day'], $s['mmsi'], $at]);
            foreach (Db::all('SELECT hour_ts FROM vessel_hourly WHERE mmsi = ? AND hour_ts >= ? AND hour_ts < ? AND max_dist_nm >= ?', [$s['mmsi'], $from, $to, $at]) as $h) {
                $hours[(int) $h['hour_ts']] = true;
            }
            Db::run('UPDATE vessel_hourly SET max_dist_nm = NULL WHERE mmsi = ? AND hour_ts >= ? AND hour_ts < ? AND max_dist_nm >= ?', [$s['mmsi'], $from, $to, $at]);
            Db::run("DELETE FROM position WHERE mmsi = ? AND minute >= ? AND minute < ? AND $dist >= ?",
                array_merge([$s['mmsi'], intdiv($from, 60), intdiv($to, 60)], $pDist, [$at]));
            Db::run('UPDATE passage SET max_dist_nm = NULL WHERE mmsi = ? AND start_ts < ? AND end_ts >= ? AND max_dist_nm >= ?', [$s['mmsi'], $to, $from, $at]);
            $days[$s['day']] = true;
            $mmsis[$s['mmsi']] = true;
        }
        self::refreshVesselMax(array_keys($mmsis));
        DataReset::recountHours(array_keys($hours));
        DataReset::recountDays(array_map('strval', array_keys($days)));
        return count($spikes);
    }

    /**
     * Everything beyond the limit: records, distances of vessel days and hours (set to unknown), positions,
     * density cells, signal bins and the furthest distance of passages. The days of exceptional propagation are
     * left alone (coast).
     * @param array<int, string> $keepDays
     */
    private static function dropBeyond(float $limit, array $keepDays): int
    {
        [$notDay, $pDay] = self::notIn('day', $keepDays);
        [$notMinute, $pMin] = self::notInTime('minute', 60, $keepDays);
        [$notHour, $pHour] = self::notInTime('hour_ts', 1, $keepDays);
        [$dist, $pDist] = self::distanceSql('lat', 'lon');
        $mmsis = array_map('intval', array_column(Db::all("SELECT DISTINCT mmsi FROM vessel_daily WHERE max_dist_nm > ? $notDay", array_merge([$limit], $pDay)), 'mmsi'));
        $days = array_map('strval', array_column(Db::all("SELECT DISTINCT day FROM vessel_daily WHERE max_dist_nm > ? $notDay", array_merge([$limit], $pDay)), 'day'));
        $hours = array_map('intval', array_column(Db::all("SELECT DISTINCT hour_ts FROM vessel_hourly WHERE max_dist_nm > ? $notHour", array_merge([$limit], $pHour)), 'hour_ts'));
        $n = Db::run("DELETE FROM range_polar WHERE max_dist_nm > ? $notDay", array_merge([$limit], $pDay))->rowCount();
        $n += Db::run("UPDATE vessel_daily SET max_dist_nm = NULL WHERE max_dist_nm > ? $notDay", array_merge([$limit], $pDay))->rowCount();
        Db::run("UPDATE vessel_hourly SET max_dist_nm = NULL WHERE max_dist_nm > ? $notHour", array_merge([$limit], $pHour));
        $n += Db::run("DELETE FROM position WHERE $dist > ? $notMinute", array_merge($pDist, [$limit], $pMin))->rowCount();
        $n += self::cells($limit, $keepDays, true);
        Db::run("DELETE FROM signal_band WHERE bin * 2 >= ? $notDay", array_merge([$limit], $pDay));
        $n += Db::run('UPDATE passage SET max_dist_nm = NULL WHERE max_dist_nm > ?', [$limit])->rowCount();
        self::refreshVesselMax($mmsis);
        Db::run('UPDATE vessel v SET v.max_dist_nm = (SELECT MAX(x.max_dist_nm) FROM vessel_daily x WHERE x.mmsi = v.mmsi) WHERE v.max_dist_nm > ?', [$limit]);
        DataReset::recountHours($hours);
        DataReset::recountDays($days);
        return $n;
    }

    /** @param array<int, int> $mmsis */
    private static function refreshVesselMax(array $mmsis): void
    {
        foreach (array_chunk($mmsis, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            Db::run("UPDATE vessel v SET v.max_dist_nm = (SELECT MAX(x.max_dist_nm) FROM vessel_daily x WHERE x.mmsi = v.mmsi) WHERE v.mmsi IN ($in)", $chunk);
        }
    }

    /** @param array<int, string> $keepDays */
    private static function cells(float $limit, array $keepDays, bool $delete): int
    {
        $lat = (float) Settings::get('station_lat');
        $lon = (float) Settings::get('station_lon');
        [$notDay, $pDay] = self::notIn('day', $keepDays, true);
        $where = "FROM traffic_cell WHERE 2 * 3440.065 * ASIN(LEAST(1, SQRT(
                POW(SIN(RADIANS((cy + 0.5) / 100 - :lat) / 2), 2)
                + COS(RADIANS(:lat2)) * COS(RADIANS((cy + 0.5) / 100))
                * POW(SIN(RADIANS((cx + 0.5) / (100 * GREATEST(0.01, COS(RADIANS((cy + 0.5) / 100)))) - :lon) / 2), 2)))) > :lim $notDay";
        $p = ['lat' => $lat, 'lat2' => $lat, 'lon' => $lon, 'lim' => $limit] + $pDay;
        return $delete ? Db::run('DELETE ' . $where, $p)->rowCount() : (int) Db::value('SELECT COUNT(*) ' . $where, $p);
    }

    // ---------- Helpers ----------

    /** @return array{0: string, 1: array<int, mixed>} */
    private static function ghostWhere(int $now, bool $includeNamed): array
    {
        $where = "msgs <= ? AND last_seen < ? AND last_seen - first_seen < 86400 AND vclass NOT IN ('BASE','ATON')";
        if (!$includeNamed) {
            $where .= " AND (name IS NULL OR name = '')";
        }
        return [$where, [self::GHOST_MAX_MSGS, $now - self::GHOST_MIN_AGE_S]];
    }

    /** Days of exceptional propagation over the whole history. @return array<int, string> */
    public static function propagationDays(): array
    {
        $first = Db::value('SELECT MIN(day) FROM stats_daily');
        if ($first === null) {
            return [];
        }
        $tz = Settings::timezone();
        $events = Stats::propagation(new \DateTimeImmutable((string) $first, $tz), new \DateTimeImmutable('today', $tz));
        return array_values(array_map(static fn (array $e): string => (string) $e['t'], $events));
    }

    /**
     * SQL of the distance in NM from the station to a row's position, with its positional parameters.
     * @return array{0: string, 1: array<int, float>}
     */
    private static function distanceSql(string $latCol, string $lonCol): array
    {
        $lat = (float) Settings::get('station_lat');
        $lon = (float) Settings::get('station_lon');
        return ["(2 * 3440.065 * ASIN(LEAST(1, SQRT(POW(SIN(RADIANS($latCol - ?) / 2), 2)
            + COS(RADIANS(?)) * COS(RADIANS($latCol)) * POW(SIN(RADIANS($lonCol - ?) / 2), 2)))))", [$lat, $lat, $lon]];
    }

    /**
     * "AND col NOT IN (…)" for the kept days.
     * @param array<int, string> $days
     * @return array{0: string, 1: array<int|string, string>}
     */
    private static function notIn(string $col, array $days, bool $named = false): array
    {
        if ($days === []) {
            return ['', []];
        }
        if ($named) {
            $keys = [];
            $p = [];
            foreach (array_values($days) as $i => $d) {
                $keys[] = ':kd' . $i;
                $p['kd' . $i] = $d;
            }
            return [" AND $col NOT IN (" . implode(',', $keys) . ')', $p];
        }
        return [" AND $col NOT IN (" . implode(',', array_fill(0, count($days), '?')) . ')', array_values($days)];
    }

    /**
     * "AND NOT (col BETWEEN …)" for the kept days, on a time column in seconds divided by $unit.
     * @param array<int, string> $days
     * @return array{0: string, 1: array<int, int>}
     */
    private static function notInTime(string $col, int $unit, array $days): array
    {
        if ($days === []) {
            return ['', []];
        }
        $tz = Settings::timezone();
        $parts = [];
        $p = [];
        foreach ($days as $d) {
            $from = (new \DateTimeImmutable($d, $tz))->getTimestamp();
            $to = (new \DateTimeImmutable($d, $tz))->modify('+1 day')->getTimestamp();
            $parts[] = "($col >= ? AND $col < ?)";
            $p[] = intdiv($from, $unit);
            $p[] = intdiv($to, $unit);
        }
        return [' AND NOT (' . implode(' OR ', $parts) . ')', $p];
    }

    private static function percentile(string $table, string $col, float $q): ?float
    {
        $n = (int) Db::value("SELECT COUNT(*) FROM $table WHERE $col IS NOT NULL");
        if ($n === 0) {
            return null;
        }
        $offset = min($n - 1, (int) floor($q * ($n - 1)));
        return (float) Db::value("SELECT $col FROM $table WHERE $col IS NOT NULL ORDER BY $col LIMIT 1 OFFSET $offset");
    }

    /** @param array<int, float> $values */
    private static function quantile(array $values, float $q): float
    {
        sort($values);
        return (float) $values[(int) floor($q * (count($values) - 1))];
    }

    /**
     * @param array<int, int> $mmsis
     * @return array<int, string>
     */
    private static function names(array $mmsis): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($mmsis)), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach (Db::all("SELECT mmsi, name FROM vessel WHERE mmsi IN ($in) AND name IS NOT NULL AND name <> ''", $chunk) as $r) {
                $out[(int) $r['mmsi']] = (string) $r['name'];
            }
        }
        return $out;
    }
}
