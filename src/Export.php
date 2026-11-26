<?php
declare(strict_types=1);

namespace AISSeaStats;

/**
 * Data exports (1.2.2), streamed as CSV, JSON or GeoJSON by public/export.php.
 *  - public, like the statistics page: vessels of a period, daily statistics, reception range;
 *  - admin only: passages and vessel tracks (the bulk of the positions).
 * Times are ISO 8601 in the station's time zone; distances in nautical miles; speeds in knots.
 */
final class Export
{
    public const PUBLIC = ['vessels', 'daily', 'range'];
    public const ADMIN = ['passages', 'tracks'];
    /** Formats offered for each export, the first one being the default. */
    public const FORMATS = [
        'vessels' => ['csv', 'json'], 'daily' => ['csv', 'json'], 'range' => ['geojson'],
        'passages' => ['csv', 'json'], 'tracks' => ['geojson'],
    ];
    /** Tracks: at most this many positions in one file (about 25 MB of GeoJSON). */
    public const MAX_TRACK_POINTS = 300000;
    /** Tracks: a new line starts after this silence (the vessel left and came back). */
    private const TRACK_GAP_S = 1800;

    public const VESSEL_COLUMNS = ['mmsi', 'name', 'callsign', 'imo', 'eni', 'shiptype', 'class', 'flag', 'length_m', 'beam_m',
        'draught_m', 'destination', 'first_seen', 'last_seen', 'passages', 'days_seen', 'msgs', 'max_dist_nm', 'max_speed_kn', 'tags'];
    public const DAILY_COLUMNS = ['day', 'vessels', 'new_vessels', 'msgs', 'max_dist_nm'];
    public const PASSAGE_COLUMNS = ['mmsi', 'name', 'start', 'end', 'minutes', 'entry_zone', 'exit_zone', 'max_dist_nm', 'moved_nm', 'msgs'];

    public function __construct(private \DateTimeZone $tz)
    {
    }

    private function time(mixed $ts): ?string
    {
        return $ts === null || (int) $ts <= 0 ? null : (new \DateTimeImmutable('@' . (int) $ts))->setTimezone($this->tz)->format('c');
    }

    /** @return \Generator<int, array<string, mixed>> vessels seen since $sinceTs (base stations and aids left out) */
    public function vessels(int $sinceTs, string $fromDay): \Generator
    {
        $last = 0;
        do {
            $rows = Db::all("SELECT v.mmsi, v.name, v.callsign, v.imo, v.eni, v.shiptype, v.vclass, v.country, v.length_m, v.beam_m,
                    v.draught_m, v.destination, v.first_seen, v.last_seen, v.passages, v.msgs, v.max_dist_nm, v.max_speed_kn, v.tags,
                    (SELECT COUNT(*) FROM vessel_daily d WHERE d.mmsi = v.mmsi AND d.day >= ?) AS days_seen
                FROM vessel v WHERE v.last_seen >= ? AND v.mmsi > ? AND v.vclass NOT IN ('BASE', 'ATON')
                ORDER BY v.mmsi LIMIT 2000", [$fromDay, $sinceTs, $last]);
            foreach ($rows as $r) {
                $last = (int) $r['mmsi'];
                yield [
                    'mmsi' => (int) $r['mmsi'], 'name' => $r['name'], 'callsign' => $r['callsign'],
                    'imo' => $r['imo'] !== null ? (int) $r['imo'] : null, 'eni' => $r['eni'],
                    'shiptype' => $r['shiptype'] !== null ? (int) $r['shiptype'] : null, 'class' => $r['vclass'],
                    'flag' => $r['country'], 'length_m' => self::num($r['length_m']), 'beam_m' => self::num($r['beam_m']),
                    'draught_m' => self::num($r['draught_m']), 'destination' => $r['destination'],
                    'first_seen' => $this->time($r['first_seen']), 'last_seen' => $this->time($r['last_seen']),
                    'passages' => (int) $r['passages'], 'days_seen' => (int) $r['days_seen'], 'msgs' => (int) $r['msgs'],
                    'max_dist_nm' => self::num($r['max_dist_nm']), 'max_speed_kn' => self::num($r['max_speed_kn']),
                    'tags' => (string) $r['tags'],
                ];
            }
        } while (count($rows) === 2000);
    }

    /** @return array<int, array<string, mixed>> */
    public function daily(string $fromDay): array
    {
        return array_map(static fn (array $r): array => [
            'day' => (string) $r['day'], 'vessels' => (int) $r['vessels'], 'new_vessels' => (int) $r['new_vessels'],
            'msgs' => (int) $r['msgs'], 'max_dist_nm' => self::num($r['max_dist_nm']),
        ], Db::all('SELECT day, vessels, new_vessels, msgs, max_dist_nm FROM stats_daily WHERE day >= ? ORDER BY day', [$fromDay]));
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function passages(int $sinceTs): \Generator
    {
        $last = 0;
        do {
            $rows = Db::all('SELECT p.id, p.mmsi, v.name, p.start_ts, p.end_ts, p.entry_zone, p.exit_zone, p.max_dist_nm, p.moved_nm, p.msgs
                FROM passage p LEFT JOIN vessel v ON v.mmsi = p.mmsi WHERE p.start_ts >= ? AND p.id > ? ORDER BY p.id LIMIT 2000', [$sinceTs, $last]);
            foreach ($rows as $r) {
                $last = (int) $r['id'];
                yield [
                    'mmsi' => (int) $r['mmsi'], 'name' => $r['name'], 'start' => $this->time($r['start_ts']), 'end' => $this->time($r['end_ts']),
                    'minutes' => intdiv((int) $r['end_ts'] - (int) $r['start_ts'], 60), 'entry_zone' => $r['entry_zone'],
                    'exit_zone' => $r['exit_zone'], 'max_dist_nm' => self::num($r['max_dist_nm']), 'moved_nm' => self::num($r['moved_nm']),
                    'msgs' => (int) $r['msgs'],
                ];
            }
        } while (count($rows) === 2000);
    }

    /**
     * Reception range as GeoJSON: the furthest position heard in each 10° sector, over the period and all time,
     * drawn around the station as shown publicly (rounded when the admin chose so).
     * @return array<string, mixed>
     */
    public function range(string $fromDay): array
    {
        $st = Settings::publicStation();
        if ($st['lat'] === null) {
            return ['type' => 'FeatureCollection', 'features' => []];
        }
        $features = [];
        foreach (['period' => $fromDay, 'all_time' => null] as $name => $from) {
            $dist = array_fill(0, 36, 0.0);
            $rows = $from === null ? Db::all('SELECT sector, MAX(max_dist_nm) m FROM range_polar GROUP BY sector')
                : Db::all('SELECT sector, MAX(max_dist_nm) m FROM range_polar WHERE day >= ? GROUP BY sector', [$from]);
            foreach ($rows as $r) {
                $dist[(int) $r['sector'] % 36] = (float) $r['m'];
            }
            $ring = [];
            foreach ($dist as $sector => $d) {
                [$lat, $lon] = Geo::destination((float) $st['lat'], (float) $st['lon'], $sector * 10 + 5.0, $d);
                $ring[] = [round($lon, 5), round($lat, 5)];
            }
            $ring[] = $ring[0];
            $features[] = ['type' => 'Feature', 'geometry' => ['type' => 'Polygon', 'coordinates' => [$ring]],
                'properties' => ['range' => $name, 'from' => $from, 'max_dist_nm' => max($dist), 'sectors_nm' => array_map(static fn ($d) => round($d, 1), $dist)]];
        }
        $features[] = ['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [(float) $st['lon'], (float) $st['lat']]],
            'properties' => ['station' => (string) Settings::get('station_name')]];
        return ['type' => 'FeatureCollection', 'features' => $features];
    }

    /**
     * Tracks of the period, one feature per vessel (a MultiLineString: a new line after 30 minutes of silence).
     * Positions are those sampled by AISSeaStats (one per vessel per minute), kept for the retention period.
     * @return \Generator<int, array<string, mixed>> features
     */
    public function tracks(int $sinceTs, bool &$truncated = false): \Generator
    {
        $left = self::MAX_TRACK_POINTS;
        $last = 0;
        $minute = intdiv($sinceTs, 60);
        while ($left > 0) {
            $ids = array_map('intval', array_column(Db::all('SELECT DISTINCT p.mmsi FROM position p WHERE p.minute >= ? AND p.mmsi > ?
                ORDER BY p.mmsi LIMIT 200', [$minute, $last]), 'mmsi'));
            if ($ids === []) {
                return;
            }
            $names = [];
            foreach (Db::all('SELECT mmsi, name, shiptype, vclass FROM vessel WHERE mmsi IN (' . implode(',', $ids) . ')') as $v) {
                $names[(int) $v['mmsi']] = $v;
            }
            foreach ($ids as $mmsi) {
                $last = $mmsi;
                $pts = Db::all('SELECT minute, lat, lon FROM position WHERE mmsi = ? AND minute >= ? ORDER BY minute LIMIT ' . $left, [$mmsi, $minute]);
                $left -= count($pts);
                $lines = [];
                $line = [];
                $prev = null;
                foreach ($pts as $p) {
                    $m = (int) $p['minute'];
                    if ($prev !== null && ($m - $prev) * 60 > self::TRACK_GAP_S && $line !== []) {
                        $lines[] = $line;
                        $line = [];
                    }
                    $line[] = [(float) $p['lon'], (float) $p['lat']];
                    $prev = $m;
                }
                if ($line !== []) {
                    $lines[] = $line;
                }
                // A lone position cannot draw a line: repeat it, so that every line has two points (GeoJSON rule).
                $lines = array_map(static fn (array $l): array => count($l) === 1 ? [$l[0], $l[0]] : $l, $lines);
                $v = $names[$mmsi] ?? null;
                yield ['type' => 'Feature', 'geometry' => ['type' => 'MultiLineString', 'coordinates' => $lines], 'properties' => [
                    'mmsi' => $mmsi, 'name' => $v['name'] ?? null, 'shiptype' => isset($v['shiptype']) ? (int) $v['shiptype'] : null,
                    'class' => $v['vclass'] ?? null, 'from' => $this->time((int) $pts[0]['minute'] * 60),
                    'to' => $this->time((int) end($pts)['minute'] * 60), 'positions' => count($pts),
                ]];
                if ($left <= 0) {
                    $truncated = true;
                    return;
                }
            }
        }
    }

    private static function num(mixed $v): int|float|null
    {
        if ($v === null || $v === '') {
            return null;
        }
        $f = (float) $v;
        return floor($f) === $f && abs($f) < 1e15 ? (int) $f : $f;
    }

    /**
     * One CSV line. Text that a spreadsheet would run as a formula (=, +, -, @ at the start) is prefixed with
     * an apostrophe (CSV injection); numbers are written as they are.
     * @param array<int, mixed> $cells
     */
    public static function csvLine(array $cells): string
    {
        $out = [];
        foreach ($cells as $c) {
            if ($c === null) {
                $out[] = '';
                continue;
            }
            if (is_int($c) || is_float($c)) {
                $out[] = (string) $c;
                continue;
            }
            $c = (string) $c;
            if ($c !== '' && strpbrk($c[0], "=+-@\t\r") !== false) {
                $c = "'" . $c;
            }
            $out[] = preg_match('/[",\r\n]/', $c) ? '"' . str_replace('"', '""', $c) . '"' : $c;
        }
        return implode(',', $out) . "\r\n";
    }
}
