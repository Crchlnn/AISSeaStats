<?php
declare(strict_types=1);

// Delete all collected data (vessels, statistics, positions, passages)
// while keeping settings, zones, credentials, alert rules and photos. Useful after a demo run.
// docker compose exec app php bin/reset-data.php --yes
require __DIR__ . '/../src/bootstrap.php';

use AISSeaStats\DataReset;
use AISSeaStats\Db;

if (!in_array('--yes', $argv, true)) {
    fwrite(STDERR, "This deletes every collected statistic. Re-run with --yes to confirm.\n");
    exit(1);
}
Db::waitReady(30);
DataReset::all();
echo "All collected data deleted. Settings, zones, credentials, alert rules and photos kept.\n";
