<?php
declare(strict_types=1);

namespace AISSeaStats;

/**
 * Erasing collected data (1.2.2): everything at once, or one vessel with all its traces.
 * Settings, zones, credentials, vessel alert rules, uploaded photos and port names are always kept.
 */
final class DataReset
{
    /** Tables filled from the received messages. */
    public const COLLECTED = [
        'vessel', 'stats_hourly', 'stats_daily', 'vessel_hourly', 'vessel_daily', 'msgtype_daily', 'position',
        'passage', 'range_polar', 'ingest_log', 'traffic_cell', 'signal_band', 'destination_change', 'vessel_alert',
        'debug_msg', 'reject_daily',
    ];

    /** Progress marks computed from those tables, started again from scratch. */
    private const MARKS = ['traffic_hour', 'ingest_rejected'];

    public static function all(): void
    {
        foreach (self::COLLECTED as $table) {
            Db::pdo()->exec("TRUNCATE TABLE {$table}");
        }
        foreach (self::MARKS as $name) {
            Settings::set($name, null);
        }
        Settings::flush();
    }

    /**
     * Remove one vessel (a corrupt MMSI, a test transmitter): its row, history, passages, positions, range records,
     * destination changes, alerts and captured messages. The hourly and daily vessel counts and furthest distances
     * are computed again from the other vessels; message counts, signal levels and traffic density, summed over
     * all vessels, are left as they are.
     * @return bool false when nothing was known about this MMSI
     */
    public static function vessel(int $mmsi): bool
    {
        if ($mmsi < 1 || $mmsi > 999999999) {
            throw new \InvalidArgumentException('invalid MMSI');
        }
        $known = (int) Db::value('SELECT COUNT(*) FROM vessel WHERE mmsi = ?', [$mmsi]) > 0
            || (int) Db::value('SELECT COUNT(*) FROM vessel_daily WHERE mmsi = ?', [$mmsi]) > 0;
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            self::vessels([$mmsi]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $known;
    }

    /**
     * Remove several vessels at once (1.3.4: the data clean-up, excluded MMSIs), inside the caller's transaction.
     * Same as vessel() for each one; the counts of the hours and days they were seen in, and the new vessels of the
     * day each one was first seen, are computed once at the end.
     * @param array<int, int> $mmsis
     * @return int vessels that were known
     */
    public static function vessels(array $mmsis): int
    {
        $mmsis = array_values(array_unique(array_filter(array_map('intval', $mmsis), static fn (int $m): bool => $m >= 1 && $m <= 999999999)));
        $known = 0;
        $days = [];
        $hours = [];
        $newByDay = [];
        $tz = Settings::timezone();
        foreach (array_chunk($mmsis, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            foreach (Db::all("SELECT first_seen FROM vessel WHERE mmsi IN ($in)", $chunk) as $r) {
                $known++;
                $d = (new \DateTimeImmutable('@' . (int) $r['first_seen']))->setTimezone($tz)->format('Y-m-d');
                $newByDay[$d] = ($newByDay[$d] ?? 0) + 1;
            }
            foreach (Db::all("SELECT DISTINCT day FROM vessel_daily WHERE mmsi IN ($in)", $chunk) as $r) {
                $days[(string) $r['day']] = true;
            }
            foreach (Db::all("SELECT DISTINCT hour_ts FROM vessel_hourly WHERE mmsi IN ($in)", $chunk) as $r) {
                $hours[(int) $r['hour_ts']] = true;
            }
            foreach (['vessel', 'vessel_daily', 'vessel_hourly', 'position', 'passage', 'range_polar',
                'destination_change', 'vessel_alert', 'debug_msg', 'reject_daily'] as $table) {
                Db::run("DELETE FROM {$table} WHERE mmsi IN ($in)", $chunk);
            }
        }
        self::recountHours(array_keys($hours));
        self::recountDays(array_map('strval', array_keys($days)));
        foreach ($newByDay as $d => $n) {
            Db::run('UPDATE stats_daily SET new_vessels = GREATEST(0, CAST(new_vessels AS SIGNED) - ?) WHERE day = ?', [$n, $d]);
        }
        return $known;
    }

    /**
     * Vessels and furthest distance of these hours, from the vessels left.
     * @param array<int, int> $hours
     */
    public static function recountHours(array $hours): void
    {
        foreach (array_chunk($hours, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            Db::run("UPDATE stats_hourly h SET h.max_dist_nm = (SELECT MAX(x.max_dist_nm) FROM vessel_hourly x WHERE x.hour_ts = h.hour_ts),
                     h.vessels = (SELECT COUNT(*) FROM vessel_hourly x WHERE x.hour_ts = h.hour_ts)
                     WHERE h.hour_ts IN ($in)", $chunk);
        }
    }

    /**
     * Vessels and furthest distance of these days, from the vessels left.
     * @param array<int, string> $days
     */
    public static function recountDays(array $days): void
    {
        foreach (array_chunk($days, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            Db::run("UPDATE stats_daily d SET d.max_dist_nm = (SELECT MAX(x.max_dist_nm) FROM vessel_daily x WHERE x.day = d.day),
                     d.vessels = (SELECT COUNT(*) FROM vessel_daily x WHERE x.day = d.day)
                     WHERE d.day IN ($in)", $chunk);
        }
    }

    /**
     * Density cells far beyond the station's best range ever (1.3.1): left by a wrong position (kept before the checks
     * of 1.2.2), they zoomed the density map out. Beyond the best range in any direction, plus 25 % and 2 NM.
     * Nothing for a roaming station (no fixed range) or before any range record.
     * @return array{limit: float|null, cells: int}
     */
    public static function farCells(bool $delete = false): array
    {
        $lat = Settings::get('station_lat');
        $lon = Settings::get('station_lon');
        $best = (float) Db::value('SELECT MAX(max_dist_nm) FROM range_polar');
        if (Settings::get('station_roaming') || !is_numeric($lat) || !is_numeric($lon) || $best <= 0) {
            return ['limit' => null, 'cells' => 0];
        }
        $limit = round($best * 1.25 + 2, 1);
        $where = 'FROM traffic_cell WHERE 2 * 3440.065 * ASIN(LEAST(1, SQRT(
                POW(SIN(RADIANS((cy + 0.5) / 100 - :lat) / 2), 2)
                + COS(RADIANS(:lat2)) * COS(RADIANS((cy + 0.5) / 100))
                * POW(SIN(RADIANS((cx + 0.5) / (100 * GREATEST(0.01, COS(RADIANS((cy + 0.5) / 100)))) - :lon) / 2), 2)))) > :lim';
        $p = ['lat' => (float) $lat, 'lat2' => (float) $lat, 'lon' => (float) $lon, 'lim' => $limit];
        if ($delete) {
            return ['limit' => $limit, 'cells' => Db::run('DELETE ' . $where, $p)->rowCount()];
        }
        return ['limit' => $limit, 'cells' => (int) Db::value('SELECT COUNT(*) ' . $where, $p)];
    }
}
