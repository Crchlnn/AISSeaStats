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
        'debug_msg',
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
            $days = array_column(Db::all('SELECT day FROM vessel_daily WHERE mmsi = ?', [$mmsi]), 'day');
            $hours = array_map('intval', array_column(
                Db::all('SELECT hour_ts FROM vessel_hourly WHERE mmsi = ? AND max_dist_nm IS NOT NULL', [$mmsi]),
                'hour_ts'
            ));
            foreach (['vessel', 'vessel_daily', 'vessel_hourly', 'position', 'passage', 'range_polar',
                'destination_change', 'vessel_alert', 'debug_msg'] as $table) {
                Db::run("DELETE FROM {$table} WHERE mmsi = ?", [$mmsi]);
            }
            foreach (array_chunk($hours, 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                Db::run("UPDATE stats_hourly h SET h.max_dist_nm = (SELECT MAX(x.max_dist_nm) FROM vessel_hourly x WHERE x.hour_ts = h.hour_ts),
                         h.vessels = (SELECT COUNT(*) FROM vessel_hourly x WHERE x.hour_ts = h.hour_ts)
                         WHERE h.hour_ts IN ($in)", $chunk);
            }
            foreach (array_chunk($days, 500) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                Db::run("UPDATE stats_daily d SET d.max_dist_nm = (SELECT MAX(x.max_dist_nm) FROM vessel_daily x WHERE x.day = d.day),
                         d.vessels = (SELECT COUNT(*) FROM vessel_daily x WHERE x.day = d.day)
                         WHERE d.day IN ($in)", $chunk);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $known;
    }
}
