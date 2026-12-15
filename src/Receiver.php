<?php
declare(strict_types=1);

namespace AISSeaStats;

/**
 * The receiver side of the station (1.3.0).
 *  - What AIS-catcher says of itself in every HTTP post: version, decoder, device (kept when it changes).
 *  - Optionally, its health read every minute from its web API, GET /api/v1/health (AIS-catcher 0.71 or later):
 *    status, messages per minute and per channel, noise floor, clipping, frequency offset, receivers, GPS.
 *  - Roaming station: the position AIS-catcher sends (GPS) moves the station.
 */
final class Receiver
{
    public const POLL_EVERY_S = 60;
    /** Health read from AIS-catcher's web API, kept this long (one row a minute: about 130,000 rows). */
    public const KEEP_DAYS = 90;
    private const STATUS = ['ok' => 0, 'degraded' => 1, 'down' => 2];

    /** @return array{url: string, key: string, station: int} */
    public static function config(): array
    {
        $c = Settings::get('receiver');
        $c = is_array($c) ? $c : [];
        return ['url' => (string) ($c['url'] ?? ''), 'key' => (string) ($c['key'] ?? ''), 'station' => max(0, (int) ($c['station'] ?? 0))];
    }

    /**
     * Admin form: AIS-catcher's web address (http://192.168.1.20:8100), its API key if it has one, the station number.
     * An empty key field keeps the stored key; "clear" removes it.
     * @param array<string, mixed> $p
     * @return array{url: string, key: string, station: int}
     */
    public static function fromForm(array $p): array
    {
        $old = self::config();
        $url = rtrim(trim((string) ($p['rx_url'] ?? '')), '/');
        if ($url !== '' && (!Alert::validUrl($url) || strlen($url) > 200)) {
            throw new \InvalidArgumentException('rx_url');
        }
        $key = trim((string) ($p['rx_key'] ?? ''));
        if (strlen($key) > 200 || preg_match('/\s/', $key)) {
            throw new \InvalidArgumentException('rx_key');
        }
        return ['url' => $url, 'key' => isset($p['rx_key_clear']) ? '' : ($key !== '' ? $key : $old['key']),
            'station' => max(0, min(99, (int) ($p['rx_station'] ?? 0)))];
    }

    /**
     * Read the health once. Returns the snapshot kept for the pages; a failure keeps the last good figures
     * with the error.
     * @param array{url: string, key: string, station: int}|null $cfg
     * @return array<string, mixed>
     */
    public static function poll(int $now, ?array $cfg = null): array
    {
        $cfg ??= self::config();
        if ($cfg['url'] === '') {
            return [];
        }
        $old = Settings::get('receiver_health');
        $old = is_array($old) ? $old : [];
        $kind = 'http';
        try {
            $headers = ['Accept: application/json'];
            if ($cfg['key'] !== '') {
                $headers[] = 'Authorization: Bearer ' . $cfg['key'];
            }
            $kind = 'unreachable';
            [$code, $body] = Alert::http($cfg['url'] . '/api/v1/health', '', $headers, 'GET');
            // 1.3.1: a cause the admin can act on, shown in their language (admin.rx_e_<kind>).
            if ($code === 401 || $code === 403) {
                $kind = $cfg['key'] === '' ? 'key_needed' : 'key_refused';
                throw new \RuntimeException('HTTP ' . $code . ($cfg['key'] === '' ? ': AIS-catcher asks for an API key' : ': AIS-catcher refused the API key')
                    . ' (or this is the control panel port, -E, and not the web interface)');
            }
            if ($code === 404) {
                $kind = 'no_api';
                throw new \RuntimeException('HTTP 404: no /api/v1/health here (API (v1) off in AIS-catcher, or a build older than 27 Nov 2026)');
            }
            // 503 is AIS-catcher's answer when nothing receives: still a health report.
            if ($code !== 200 && $code !== 503) {
                $kind = 'http';
                throw new \RuntimeException('HTTP ' . $code);
            }
            $kind = 'not_health';
            $snap = self::parse((string) $body, $cfg['station'], $now);
            $kind = 'http';
            self::store($snap, $now);
        } catch (\Throwable $e) {
            $snap = $old;
            $snap['error'] = mb_substr($e->getMessage(), 0, 200);
            $snap['error_kind'] = $kind;
            $snap['error_ts'] = $now;
        }
        Settings::set('receiver_health', $snap);
        return $snap;
    }

    /**
     * Snapshot of one station of /api/v1/health.
     * @return array<string, mixed>
     */
    public static function parse(string $body, int $station, int $now): array
    {
        $j = json_decode($body, true, 32);
        if (!is_array($j) || !isset($j['ais'])) {
            throw new \RuntimeException('not an AIS-catcher health report');
        }
        $stations = is_array($j['stations'] ?? null) ? $j['stations'] : [];
        $id = $station > 0 && isset($stations[(string) $station]) ? (string) $station : (string) (array_key_first($stations) ?? '');
        $s = $id !== '' && is_array($stations[$id]) ? $stations[$id] : [];
        $ais = is_array($s['ais'] ?? null) ? $s['ais'] : [];
        $rf = is_array($ais['rf'] ?? null) ? $ais['rf'] : [];
        $num = static fn (mixed $v): ?float => is_int($v) || is_float($v) ? round((float) $v, 1) : null;
        $word = static fn (mixed $v): ?string => is_string($v) && preg_match('/^[a-z0-9_]{1,24}$/', $v) ? $v : null;
        $receivers = [];
        foreach (is_array($ais['receivers'] ?? null) ? $ais['receivers'] : [] as $r) {
            if (is_array($r) && ($r['carries'] ?? 'ais') === 'ais') {
                $receivers[] = ['label' => mb_substr((string) ($r['label'] ?? ''), 0, 64), 'status' => $word($r['status'] ?? null),
                    'input' => $word($r['input'] ?? null), 'msgs' => is_int($r['msgs_1m'] ?? null) ? $r['msgs_1m'] : null];
            }
        }
        $checks = [];
        foreach (is_array($ais['checks'] ?? null) ? $ais['checks'] : [] as $k => $v) {
            if ($word($k) !== null && $word($v) !== null) {
                $checks[$k] = $v;
            }
        }
        $gps = is_array($s['gps'] ?? null) ? $s['gps'] : null;
        return [
            'ts' => $now, 'station' => $id === '' ? null : (int) $id, 'name' => mb_substr((string) ($s['name'] ?? ''), 0, 64),
            'status' => $word($ais['status'] ?? $j['ais']), 'checks' => $checks,
            'msgs' => is_int($ais['msgs_1m'] ?? null) ? $ais['msgs_1m'] : null,
            'ch_a' => is_int($ais['ch_a_1m'] ?? null) ? $ais['ch_a_1m'] : null,
            'ch_b' => is_int($ais['ch_b_1m'] ?? null) ? $ais['ch_b_1m'] : null,
            'noise' => $num($rf['noise'] ?? null), 'noise_unit' => mb_substr((string) ($rf['noise_unit'] ?? ''), 0, 8),
            'noise_delta' => $num($rf['noise_delta_db'] ?? null), 'clip' => $num($rf['clip_pct'] ?? null),
            'ppm' => $num($rf['freq_offset_ppm'] ?? null), 'receivers' => array_slice($receivers, 0, 8),
            'gps' => $gps === null ? null : ['status' => $word($gps['status'] ?? null), 'fix' => $word($gps['fix'] ?? null),
                'sats' => is_int($gps['sats'] ?? null) ? $gps['sats'] : null, 'hdop' => $num($gps['hdop'] ?? null),
                'jamming' => $word($gps['jamming'] ?? null), 'spoofing' => $word($gps['spoofing'] ?? null)],
            'uptime_s' => is_int($j['uptime_s'] ?? null) ? $j['uptime_s'] : null,
            'error' => null,
        ];
    }

    /** @param array<string, mixed> $snap */
    private static function store(array $snap, int $now): void
    {
        $small = static fn (mixed $v): ?int => is_int($v) ? max(0, min(65535, $v)) : null;
        Db::run('REPLACE INTO receiver_metric (minute, status, msgs, ch_a, ch_b, noise, noise_delta, clip, ppm) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            intdiv($now, 60), self::STATUS[$snap['status'] ?? ''] ?? null, $small($snap['msgs']), $small($snap['ch_a']), $small($snap['ch_b']),
            self::clamp($snap['noise'], 9999), self::clamp($snap['noise_delta'], 999), self::clamp($snap['clip'], 999), self::clamp($snap['ppm'], 999),
        ]);
    }

    private static function clamp(mixed $v, float $max): ?float
    {
        return is_float($v) ? max(-$max, min($max, $v)) : null;
    }

    /**
     * Hourly view of the health read from AIS-catcher over the last days.
     * @return array<int, array<string, mixed>>
     */
    public static function hourly(int $sinceTs): array
    {
        return array_map(static fn (array $r): array => [
            'h' => (int) $r['h'] * 3600, 'status' => $r['status'] !== null ? (int) $r['status'] : null,
            'msgs' => $r['msgs'] !== null ? round((float) $r['msgs'], 1) : null,
            'ch_a' => $r['ch_a'] !== null ? (int) $r['ch_a'] : null, 'ch_b' => $r['ch_b'] !== null ? (int) $r['ch_b'] : null,
            'noise' => $r['noise'] !== null ? round((float) $r['noise'], 1) : null,
            'noise_min' => $r['noise_min'] !== null ? (float) $r['noise_min'] : null, 'noise_max' => $r['noise_max'] !== null ? (float) $r['noise_max'] : null,
            'clip' => $r['clip'] !== null ? (float) $r['clip'] : null, 'ppm' => $r['ppm'] !== null ? round((float) $r['ppm'], 1) : null,
        ], Db::all('SELECT minute DIV 60 AS h, MAX(status) AS status, AVG(msgs) AS msgs, SUM(ch_a) AS ch_a, SUM(ch_b) AS ch_b,
                AVG(noise) AS noise, MIN(noise) AS noise_min, MAX(noise) AS noise_max, MAX(clip) AS clip, AVG(ppm) AS ppm
            FROM receiver_metric WHERE minute >= ? GROUP BY minute DIV 60 ORDER BY h', [intdiv($sinceTs, 60)]));
    }

    /**
     * What AIS-catcher says of itself in each post (envelope of the AISCATCHER protocol). Kept only when it
     * changes, so a post every 15 seconds costs no write.
     * @param array<string, mixed> $data the decoded post
     * @return array<string, string>|null
     */
    public static function envelopeInfo(array $data): ?array
    {
        $out = [];
        foreach (['receiver' => ['description', 'version', 'engine', 'setting'], 'device' => ['product', 'vendor', 'serial', 'setting']] as $part => $keys) {
            $o = is_array($data[$part] ?? null) ? $data[$part] : [];
            foreach ($keys as $k) {
                $v = $o[$k] ?? null;
                if (is_scalar($v) && trim((string) $v) !== '') {
                    $out[$part . '_' . $k] = mb_substr(trim((string) $v), 0, 120);
                }
            }
        }
        return $out === [] ? null : $out;
    }

    /** @param array<string, string> $info */
    public static function keepInfo(array $info, int $now): void
    {
        $old = Settings::get('receiver_info');
        $same = is_array($old) && array_diff_key($old, ['ts' => 1, 'seen' => 1]) === $info;
        // The time it was last seen is refreshed at most every 10 minutes.
        if (!$same || (int) ($old['seen'] ?? 0) < $now - 600) {
            Settings::set('receiver_info', $info + ['ts' => $same ? (int) ($old['ts'] ?? $now) : $now, 'seen' => $now]);
        }
    }

    /**
     * Station position sent by AIS-catcher (GPS, or its configured position), null when absent or invalid.
     * @param array<string, mixed> $data
     * @return array{0: float, 1: float}|null
     */
    public static function envelopePosition(array $data): ?array
    {
        $lat = $data['station_lat'] ?? null;
        $lon = $data['station_lon'] ?? null;
        if (!is_numeric($lat) || !is_numeric($lon)) {
            return null;
        }
        $lat = (float) $lat;
        $lon = (float) $lon;
        if (!Geo::validPosition($lat, $lon) || ($lat === 0.0 && $lon === 0.0)) {
            return null;
        }
        return [$lat, $lon];
    }

    /**
     * Roaming station: the position of this post becomes the station's. Recorded once a minute at most, and the
     * station settings follow when it moved more than 50 m or after 10 minutes.
     */
    public static function moveStation(float $lat, float $lon, int $now): void
    {
        Db::run('INSERT IGNORE INTO station_position (minute, lat, lon) VALUES (?, ?, ?)', [intdiv($now, 60), round($lat, 5), round($lon, 5)]);
        $oldLat = Settings::get('station_lat');
        $oldLon = Settings::get('station_lon');
        $moved = !is_numeric($oldLat) || !is_numeric($oldLon) || Geo::distanceNm((float) $oldLat, (float) $oldLon, $lat, $lon) > 0.027;
        if ($moved || (int) Settings::get('station_moved_ts') < $now - 600) {
            Settings::set('station_lat', round($lat, 5));
            Settings::set('station_lon', round($lon, 5));
            Settings::set('station_moved_ts', $now);
        }
    }

    /** 1.3.4: two posts less than this apart come from the same site. */
    public const SITE_SAME_NM = 2.0;
    public const SITE_KEEP_S = 30 * 86400;

    /**
     * The places posts come from (AIS-catcher's position), kept 30 days, to tell when several sites feed one
     * AISSeaStats: distances are measured from one station position, so the data analysis then leaves them alone.
     * Written at most every 10 minutes per site.
     */
    public static function noteSite(float $lat, float $lon, ?string $id, int $now): void
    {
        $sites = Settings::get('feed_sites');
        $sites = is_array($sites) ? array_values(array_filter($sites, 'is_array')) : [];
        $found = false;
        foreach ($sites as &$s) {
            if (Geo::distanceNm((float) $s['lat'], (float) $s['lon'], $lat, $lon) <= self::SITE_SAME_NM) {
                $found = true;
                if ((int) $s['last'] >= $now - 600) {
                    return;
                }
                $s['last'] = $now;
                $s['id'] = $id !== null ? mb_substr($id, 0, 32) : ($s['id'] ?? null);
                break;
            }
        }
        unset($s);
        if (!$found) {
            $sites[] = ['lat' => round($lat, 4), 'lon' => round($lon, 4), 'id' => $id !== null ? mb_substr($id, 0, 32) : null, 'first' => $now, 'last' => $now];
        }
        $sites = array_values(array_filter($sites, static fn (array $s): bool => (int) $s['last'] >= $now - self::SITE_KEEP_S));
        usort($sites, static fn (array $a, array $b): int => (int) $b['last'] <=> (int) $a['last']);
        Settings::set('feed_sites', array_slice($sites, 0, 20));
    }

    /**
     * Sites seen in the last 30 days that are more than 2 NM from the station's position (1.3.4).
     * @return array<int, array{lat: float, lon: float, id: ?string, nm: float}>
     */
    public static function otherSites(int $now): array
    {
        $lat = Settings::get('station_lat');
        $lon = Settings::get('station_lon');
        $sites = Settings::get('feed_sites');
        if (!is_numeric($lat) || !is_numeric($lon) || !is_array($sites)) {
            return [];
        }
        $out = [];
        foreach ($sites as $s) {
            if (!is_array($s) || (int) ($s['last'] ?? 0) < $now - self::SITE_KEEP_S) {
                continue;
            }
            $nm = Geo::distanceNm((float) $lat, (float) $lon, (float) $s['lat'], (float) $s['lon']);
            if ($nm > self::SITE_SAME_NM) {
                $out[] = ['lat' => (float) $s['lat'], 'lon' => (float) $s['lon'], 'id' => $s['id'] ?? null, 'nm' => round($nm, 1)];
            }
        }
        return $out;
    }

    public static function purge(int $now): void
    {
        Db::run('DELETE FROM receiver_metric WHERE minute < ? LIMIT 50000', [intdiv($now - self::KEEP_DAYS * 86400, 60)]);
        $days = max(1, (int) Settings::get('position_retention_days'));
        Db::run('DELETE FROM station_position WHERE minute < ? LIMIT 50000', [intdiv($now - $days * 86400, 60)]);
    }
}
