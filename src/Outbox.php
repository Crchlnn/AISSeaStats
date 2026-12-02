<?php
declare(strict_types=1);

namespace AISSeaStats;

/**
 * Messages that could not be sent (1.3.0): ntfy, Telegram, webhook or e-mail unreachable for a while. Each failed
 * channel of an alert, a vessel alert or a summary is tried again after 1, 5, 15 and 60 minutes with the settings
 * of the moment, then given up; a message older than 24 hours is given up too. Tests are never retried (their
 * result is shown at once), nor MQTT (the broker connection has its own retries).
 */
final class Outbox
{
    /** Waits before each new attempt, in seconds. */
    public const BACKOFF = [60, 300, 900, 3600];
    public const MAX_AGE_S = 86400;
    private const CHANNELS = ['ntfy', 'telegram', 'webhook', 'email'];
    private const KINDS = ['reception', 'vessel', 'summary'];

    /** @param array<string, mixed> $extra */
    public static function add(string $channel, string $kind, string $event, string $title, string $text, int $priority, array $extra, string $error, int $now): void
    {
        if (!in_array($channel, self::CHANNELS, true) || !in_array($kind, self::KINDS, true)) {
            return;
        }
        // At most 500 messages waiting: a channel down for long must not fill the database.
        if ((int) Db::value('SELECT COUNT(*) FROM notify_outbox') >= 500) {
            return;
        }
        Db::run('INSERT INTO notify_outbox (created, next_ts, attempts, channel, kind, event, title, body, priority, extra, last_error)
                 VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?)', [$now, $now + self::BACKOFF[0], $channel, $kind, mb_substr($event, 0, 32),
            mb_substr($title, 0, 255), $text, max(1, min(5, $priority)),
            json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), mb_substr($error, 0, 300)]);
    }

    /** @return int messages sent this time */
    public static function retry(int $now): int
    {
        $sent = 0;
        $rows = Db::all('SELECT * FROM notify_outbox WHERE next_ts <= ? ORDER BY id LIMIT 20', [$now]);
        if ($rows === []) {
            return 0;
        }
        $cfg = Alert::config();
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $extra = json_decode((string) $r['extra'], true);
            $error = Alert::deliverOne($cfg, (string) $r['channel'], (string) $r['kind'], (string) $r['event'], (string) $r['title'],
                (string) $r['body'], (int) $r['priority'], is_array($extra) ? $extra : []);
            $attempts = (int) $r['attempts'];
            if ($error === null) {
                Db::run('DELETE FROM notify_outbox WHERE id = ?', [$id]);
                $sent++;
            } elseif ($attempts > count(self::BACKOFF) - 1 || (int) $r['created'] < $now - self::MAX_AGE_S) {
                Db::run('DELETE FROM notify_outbox WHERE id = ?', [$id]);
                error_log('[aisseastats] ' . $r['kind'] . ' ' . $r['channel'] . ': given up after ' . ($attempts + 1) . ' attempts: ' . $error);
            } else {
                Db::run('UPDATE notify_outbox SET attempts = attempts + 1, next_ts = ?, last_error = ? WHERE id = ?',
                    [$now + self::BACKOFF[$attempts], mb_substr($error, 0, 300), $id]);
            }
        }
        return $sent;
    }

    /** @return array<int, array<string, mixed>> messages waiting, for the admin */
    public static function pending(): array
    {
        return Db::all('SELECT channel, kind, title, created, next_ts, attempts, last_error FROM notify_outbox ORDER BY id LIMIT 50');
    }

    public static function purge(int $now): void
    {
        Db::run('DELETE FROM notify_outbox WHERE created < ?', [$now - 2 * self::MAX_AGE_S]);
    }
}
