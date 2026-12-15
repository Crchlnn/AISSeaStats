<?php
declare(strict_types=1);

namespace AISSeaStats;

/**
 * Key/value application settings stored in the `setting` table.
 * Values are JSON-encoded so that arrays and booleans round-trip.
 */
final class Settings
{
    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'setup_done' => false,
            'station_name' => 'AIS station',
            'station_lat' => null,
            'station_lon' => null,
            'timezone' => Db::env('TZ', 'Europe/Paris'),
            'lang' => 'auto',
            'max_range_nm' => 1500,
            'passage_gap_min' => 120,
            'position_retention_days' => 30,
            'enrich_enabled' => true,
            'public_position_round' => false,
            'map_tiles' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
            'map_attribution' => '© OpenStreetMap contributors',
            'public_url' => '',
            // 1.3.0: roaming station (boat, vehicle): the position sent by AIS-catcher moves the station.
            'station_roaming' => false,
            // 1.3.1: once a day, look on GitHub for a newer version (shown to the admin only).
            'update_check' => true,
            // 1.3.4: where the station is, for the data analysis: 'auto' (guessed from the data), 'coast' or 'river'.
            'station_env' => 'auto',
            'admin_hash' => '',
            'ingest_token_hash' => '',
            'rules' => Rules::defaults(),
        ];
    }

    /**
     * Station position as published on the public page and API (1.1.6): exact, or rounded to 0.01° (about 1 km)
     * when the owner prefers not to publish the antenna's exact place, often their home. Distances, range and
     * routes are always computed with the exact position.
     * @return array{lat: float|null, lon: float|null}
     */
    public static function publicStation(): array
    {
        $lat = self::get('station_lat');
        $lon = self::get('station_lon');
        if ($lat === null || $lon === null) {
            return ['lat' => null, 'lon' => null];
        }
        $d = self::get('public_position_round') ? 2 : 6;
        return ['lat' => round((float) $lat, $d), 'lon' => round((float) $lon, $d)];
    }

    public static function get(string $name): mixed
    {
        $all = self::all();
        return $all[$name] ?? (self::defaults()[$name] ?? null);
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        if (self::$cache === null) {
            $values = self::defaults();
            foreach (Db::all('SELECT name, value FROM setting') as $row) {
                $values[$row['name']] = json_decode((string) $row['value'], true);
            }
            if (!is_array($values['rules'])) {
                $values['rules'] = Rules::defaults();
            } else {
                $values['rules'] = array_merge(Rules::defaults(), $values['rules']);
            }
            self::$cache = $values;
        }
        return self::$cache;
    }

    public static function set(string $name, mixed $value): void
    {
        Db::run(
            'INSERT INTO setting (name, value, updated_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)',
            [$name, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time()]
        );
        self::$cache = null;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    public static function timezone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone((string) self::get('timezone'));
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    public static function hasStation(): bool
    {
        return is_numeric(self::get('station_lat')) && is_numeric(self::get('station_lon'));
    }

    /** Local calendar day (Y-m-d) of a UTC timestamp, in the station time zone. */
    public static function localDay(int $ts): string
    {
        return (new \DateTimeImmutable('@' . $ts))->setTimezone(self::timezone())->format('Y-m-d');
    }
}
