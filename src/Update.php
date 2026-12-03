<?php
declare(strict_types=1);

namespace AISSeaStats;

/**
 * New version notice (1.3.1): once a day the worker reads the version tags of the GitHub repository (no data is sent,
 * only an anonymous request) and the admin sees when a newer version is out. Turned off in the admin's settings.
 * Pre-release tags (v1.4.0-beta.1) are not offered.
 */
final class Update
{
    public const TAGS_URL = 'https://api.github.com/repos/Crchlnn/AISSeaStats/tags?per_page=50';
    public const RELEASES = 'https://github.com/Crchlnn/AISSeaStats/blob/main/CHANGELOG.md';
    public const EVERY_S = 86400;
    /** After a failure (no Internet, GitHub limit), tried again sooner. */
    public const RETRY_S = 6 * 3600;

    public static function enabled(): bool
    {
        return (bool) Settings::get('update_check');
    }

    /** Read the tags when due. @return bool true when GitHub was asked */
    public static function check(int $now, bool $force = false): bool
    {
        if (!self::enabled()) {
            return false;
        }
        $info = Settings::get('update_info');
        $info = is_array($info) ? $info : [];
        $wait = ($info['error'] ?? null) !== null ? self::RETRY_S : self::EVERY_S;
        if (!$force && $now - (int) ($info['checked'] ?? 0) < $wait) {
            return false;
        }
        try {
            [$code, $body] = Alert::http(self::TAGS_URL, '', ['Accept: application/vnd.github+json'], 'GET');
            if ($code !== 200) {
                throw new \RuntimeException('HTTP ' . $code);
            }
            $tags = json_decode((string) $body, true);
            if (!is_array($tags)) {
                throw new \RuntimeException('unexpected answer');
            }
            $info = ['checked' => $now, 'latest' => self::latest(array_column(array_filter($tags, 'is_array'), 'name')), 'error' => null];
        } catch (\Throwable $e) {
            $info = ['checked' => $now, 'latest' => $info['latest'] ?? null, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
        Settings::set('update_info', $info);
        return true;
    }

    /**
     * The highest released version among tag names ("v1.3.1" → "1.3.1"); pre-releases are left out.
     * @param array<int, mixed> $names
     */
    public static function latest(array $names): ?string
    {
        $best = null;
        foreach ($names as $n) {
            if (is_string($n) && preg_match('/^v?(\d{1,4}\.\d{1,4}\.\d{1,4})$/', $n, $m)
                && ($best === null || version_compare($m[1], $best, '>'))) {
                $best = $m[1];
            }
        }
        return $best;
    }

    /** The newer version to offer, or null. */
    public static function available(string $current = VERSION): ?string
    {
        if (!self::enabled()) {
            return null;
        }
        $info = Settings::get('update_info');
        $latest = is_array($info) && is_string($info['latest'] ?? null) ? $info['latest'] : null;
        return $latest !== null && version_compare($latest, $current, '>') ? $latest : null;
    }
}
