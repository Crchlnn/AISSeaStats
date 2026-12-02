<?php
declare(strict_types=1);

/**
 * Data exports (1.2.2).
 * GET export.php?what=vessels|daily|range|passages|tracks[&format=csv|json|geojson][&days=30]
 * vessels, daily and range are public, like the statistics page; passages and tracks need the admin session.
 */

require __DIR__ . '/../src/bootstrap.php';

use AISSeaStats\Db;
use AISSeaStats\Export;
use AISSeaStats\Settings;
use AISSeaStats\Web;

use const AISSeaStats\VERSION;

const EXPORT_MAX_QUERY_S = 60;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    Web::json(['error' => 'GET only'], 405);
}
try {
    if (!Settings::get('setup_done')) {
        Web::json(['error' => 'setup required'], 503);
    }
} catch (Throwable) {
    Web::json(['error' => 'database unavailable'], 503);
}

$what = (string) ($_GET['what'] ?? '');
if (!isset(Export::FORMATS[$what])) {
    Web::json(['error' => 'unknown export', 'exports' => array_keys(Export::FORMATS)], 404);
}
$admin = in_array($what, Export::ADMIN, true);
if ($admin) {
    Web::privatePage(); // passages and tracks are never served on the public port (1.3.0)
    if (!Web::hasSessionCookie() || !Web::isAdmin()) {
        Web::json(['error' => 'admin only'], 403);
    }
    session_write_close(); // a long download must not block the admin pages
}
$format = (string) ($_GET['format'] ?? Export::FORMATS[$what][0]);
if (!in_array($format, Export::FORMATS[$what], true)) {
    Web::json(['error' => 'format not offered for this export', 'formats' => Export::FORMATS[$what]], 400);
}
$days = max(1, min(3650, (int) ($_GET['days'] ?? 30)));
$tz = Settings::timezone();
$today = (new DateTimeImmutable('now', $tz))->setTime(0, 0);
$sinceDay = $today->modify('-' . ($days - 1) . ' days');
$sinceTs = $sinceDay->getTimestamp();
$fromDay = $sinceDay->format('Y-m-d');
$export = new Export($tz);

// The same limit as the public API for public exports; tracks and passages, for the admin, get more time.
Db::pdo()->exec('SET SESSION max_statement_time = ' . ($admin ? EXPORT_MAX_QUERY_S : 20));
set_time_limit(300);

$ext = $format === 'geojson' ? 'geojson' : $format;
$file = 'aisseastats-' . $what . '-' . $days . 'd-' . $today->format('Y-m-d') . '.' . $ext;
Web::headers(false);
header(match ($format) {
    'csv' => 'Content-Type: text/csv; charset=utf-8',
    'geojson' => 'Content-Type: application/geo+json; charset=utf-8',
    default => 'Content-Type: application/json; charset=utf-8',
});
header('Content-Disposition: attachment; filename="' . $file . '"');
header($admin ? 'Cache-Control: no-store' : 'Cache-Control: private, max-age=300');
while (ob_get_level() > 0) {
    ob_end_flush();
}

$json = static fn (mixed $v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
$meta = ['generator' => 'AISSeaStats ' . VERSION, 'station' => (string) Settings::get('station_name'), 'export' => $what,
    'from' => $fromDay, 'days' => $days, 'generated' => (new DateTimeImmutable('now', $tz))->format('c')];

try {
    switch ($what) {
        case 'vessels':
        case 'daily':
        case 'passages':
            $rows = match ($what) {
                'vessels' => $export->vessels($sinceTs, $fromDay),
                'daily' => $export->daily($fromDay),
                default => $export->passages($sinceTs),
            };
            $cols = match ($what) {
                'vessels' => Export::VESSEL_COLUMNS,
                'daily' => Export::DAILY_COLUMNS,
                default => Export::PASSAGE_COLUMNS,
            };
            if ($format === 'csv') {
                echo "\u{FEFF}", Export::csvLine($cols); // the BOM tells spreadsheets that the file is UTF-8
                foreach ($rows as $r) {
                    echo Export::csvLine(array_map(static fn (string $c) => $r[$c] ?? null, $cols));
                }
            } else {
                echo substr($json($meta), 0, -1), ',"rows":[';
                $first = true;
                foreach ($rows as $r) {
                    echo $first ? '' : ',', $json($r);
                    $first = false;
                }
                echo ']}';
            }
            break;
        case 'range':
            echo $json($export->range($fromDay) + ['properties' => $meta]);
            break;
        case 'tracks':
            echo '{"type":"FeatureCollection","properties":', $json($meta), ',"features":[';
            $truncated = false;
            $first = true;
            foreach ($export->tracks($sinceTs, $truncated) as $f) {
                echo $first ? '' : ',', $json($f);
                $first = false;
            }
            echo '],"truncated":', $truncated ? 'true' : 'false', '}';
            break;
    }
} catch (Throwable $e) {
    // Headers are already sent: the file ends early. Logged for the admin.
    error_log('[aisseastats] export ' . $what . ': ' . $e->getMessage());
}
