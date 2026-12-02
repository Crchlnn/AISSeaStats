<?php
declare(strict_types=1);

/**
 * Translation check (1.3.0): for each lang/<code>.json, the texts missing compared with English, the extra ones,
 * and the {placeholders} that differ. Missing texts are shown in English on the page: a partial translation works.
 *   php bin/lang-check.php            all languages, summary
 *   php bin/lang-check.php nl         one language, every key listed
 *   php bin/lang-check.php --strict   exit 1 when a language is incomplete (used by the tests for en and fr)
 */

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$strict = in_array('--strict', $args, true);
$only = array_values(array_filter($args, static fn (string $a): bool => $a !== '--strict'));

$load = static function (string $file): array {
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) {
        fwrite(STDERR, "not valid JSON: $file\n");
        exit(2);
    }
    return $data;
};
$base = $load("$root/lang/en-GB.json");
$ph = static function (string $s): array {
    preg_match_all('/\{[a-z0-9_]+\}/', $s, $m);
    $p = array_unique($m[0]);
    sort($p);
    return $p;
};

$bad = 0;
foreach (glob("$root/lang/*.json") ?: [] as $file) {
    $code = basename($file, '.json');
    if ($code === 'en-GB' || ($only !== [] && !in_array($code, $only, true))) {
        continue;
    }
    $own = $load($file);
    // Singular forms ("<key>.one") and meta keys ("_name") depend on the language: neither missing nor extra.
    $missing = array_filter(array_diff(array_keys($base), array_keys($own)), static fn (string $k): bool => !str_ends_with($k, '.one') && $k[0] !== '_');
    $extra = array_filter(array_diff(array_keys($own), array_keys($base)), static fn (string $k): bool => !str_ends_with($k, '.one') && $k[0] !== '_');
    $phDiff = [];
    foreach ($own as $k => $v) {
        $ref = $base[$k] ?? ($base[preg_replace('/\.one$/', '', (string) $k)] ?? null);
        if (is_string($v) && is_string($ref) && $k[0] !== '_' && $ph($v) !== $ph($ref) && !str_ends_with((string) $k, '.one')) {
            $phDiff[] = $k;
        }
    }
    $total = count(array_filter(array_keys($base), static fn (string $k): bool => !str_ends_with($k, '.one') && $k[0] !== '_'));
    $done = $total - count($missing);
    printf("%-6s %-12s %4d / %d translated (%d%%)%s%s%s\n", $code, (string) ($own['_name'] ?? '?'), $done, $total, intdiv($done * 100, max(1, $total)),
        $missing ? ', ' . count($missing) . ' missing' : '', $extra ? ', ' . count($extra) . ' unknown' : '',
        $phDiff ? ', ' . count($phDiff) . ' with other {placeholders}' : '');
    if ($only !== []) {
        foreach ($missing as $k) {
            echo "  missing  $k: ", $base[$k], "\n";
        }
        foreach ($extra as $k) {
            echo "  unknown  $k\n";
        }
        foreach ($phDiff as $k) {
            echo "  placeholders  $k: ", implode(' ', $ph((string) $own[$k])), ' (English: ', implode(' ', $ph((string) ($base[$k] ?? ''))), ")\n";
        }
    }
    if (!isset($own['_name'], $own['_locale'])) {
        echo "  \"_name\" and \"_locale\" are needed at the top of the file (see docs/TRANSLATING.md)\n";
    }
    if ($missing || $extra || $phDiff) {
        $bad++;
    }
}
exit($strict && $bad > 0 ? 1 : 0);
