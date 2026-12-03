<?php
declare(strict_types=1);

namespace AISSeaStats;

/**
 * Translation layer backed by lang/<code>.json.
 *
 * 1.3.0: a language is one file. Its code is the file name ("nl", "pt-BR"); its meta keys start with "_":
 *   "_name"    the language's own name, shown in the language menus ("Nederlands")
 *   "_locale"  the locale used for numbers and dates (BCP 47, "nl-NL"); the code itself otherwise
 *   "_decimal" the decimal separator of the messages sent (alerts, summaries); "." otherwise
 * Any text missing from a file is taken from English (lang/en-GB.json), so a partial translation works.
 * See docs/TRANSLATING.md.
 */
final class I18n
{
    /** The reference language: complete, and the fallback of every other one. */
    public const BASE = 'en-GB';
    private const CODE = '/^[a-z]{2,3}(-[A-Z]{2})?$/';

    private static ?string $lang = null;
    /** @var array<string, string> */
    private static array $dict = [];
    /** @var array<string, string>|null code => own name */
    private static ?array $languages = null;

    /**
     * Languages offered: every lang/<code>.json with a valid code, by code.
     * @return array<string, string> code => own name
     */
    public static function languages(): array
    {
        if (self::$languages === null) {
            $out = [];
            foreach (glob(APP_ROOT . '/lang/*.json') ?: [] as $file) {
                $code = basename($file, '.json');
                if (!preg_match(self::CODE, $code)) {
                    continue;
                }
                $data = json_decode((string) @file_get_contents($file), true);
                if (is_array($data)) {
                    $out[$code] = is_string($data['_name'] ?? null) && $data['_name'] !== '' ? $data['_name'] : $code;
                }
            }
            ksort($out);
            self::$languages = $out;
        }
        return self::$languages;
    }

    public static function isLang(string $code): bool
    {
        return isset(self::languages()[$code]);
    }

    /**
     * The offered language for a code, or null. 1.3.1: the files gained their region ("fr" became "fr-FR",
     * "en" became "en-GB"), so a code saved before (settings, alert settings) still finds its language:
     * an exact match first, then the same language (English: the reference one).
     */
    public static function code(string $code): ?string
    {
        if (self::isLang($code)) {
            return $code;
        }
        if (!preg_match('/^[a-zA-Z]{2,3}([-_][a-zA-Z]{2})?$/', $code)) {
            return null;
        }
        $byLower = array_change_key_case(array_combine(array_keys(self::languages()), array_keys(self::languages())) ?: []);
        $lower = strtolower(str_replace('_', '-', $code));
        if (isset($byLower[$lower])) {
            return $byLower[$lower];
        }
        $primary = explode('-', $lower)[0];
        if (strtolower(explode('-', self::BASE)[0]) === $primary) {
            return self::BASE;
        }
        foreach (array_keys(self::languages()) as $c) {
            if (strtolower(explode('-', $c)[0]) === $primary) {
                return $c;
            }
        }
        return null;
    }

    /**
     * The language of a browser's Accept-Language header, among those offered: an exact match first ("pt-BR"),
     * then the same language ("pt" or "pt-PT" for a "pt-BR" file, "fr-BE" for "fr"); English otherwise.
     */
    public static function fromAcceptLanguage(string $accept): string
    {
        $langs = array_keys(self::languages());
        $byLower = array_combine(array_map('strtolower', $langs), $langs) ?: [];
        foreach (explode(',', $accept) as $part) {
            $tag = strtolower(trim(explode(';', $part)[0]));
            if ($tag === '' || $tag === '*') {
                continue;
            }
            if (isset($byLower[$tag])) {
                return $byLower[$tag];
            }
            $primary = explode('-', $tag)[0];
            if (isset($byLower[$primary])) {
                return $byLower[$primary];
            }
            foreach ($langs as $code) {
                if (strtolower(explode('-', $code)[0]) === $primary) {
                    return $code;
                }
            }
        }
        return self::BASE;
    }

    public static function lang(): string
    {
        if (self::$lang !== null) {
            return self::$lang;
        }
        $pref = 'auto';
        try {
            $pref = (string) Settings::get('lang');
        } catch (\Throwable) {
        }
        $pref = self::code($pref) ?? self::fromAcceptLanguage((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
        self::$lang = $pref;
        return $pref;
    }

    /** Force a language (background jobs have no browser to ask). */
    public static function setLang(string $lang): void
    {
        $lang = self::code($lang) ?? '';
        if ($lang !== '' && $lang !== self::$lang) {
            self::$lang = $lang;
            self::$dict = [];
        }
    }

    /** @return array<string, string> */
    private static function load(string $code): array
    {
        $data = json_decode((string) @file_get_contents(APP_ROOT . '/lang/' . $code . '.json'), true);
        return is_array($data) ? array_filter($data, 'is_string') : [];
    }

    /** @return array<string, string> the texts of the current language, completed from English */
    public static function dict(): array
    {
        if (self::$dict === []) {
            $code = self::lang();
            $own = self::load($code);
            if ($code === self::BASE) {
                self::$dict = $own;
            } else {
                // A singular form ("<key>.one") exists only in languages that need it: never take it from English.
                $base = array_filter(self::load(self::BASE), static fn (string $k): bool => !str_ends_with($k, '.one') || isset($own[$k]),
                    ARRAY_FILTER_USE_KEY);
                self::$dict = array_replace($base, $own);
            }
        }
        return self::$dict;
    }

    /**
     * The language of this page view (1.3.1): ?lang= when the visitor chose one in the language menu
     * ("auto": the browser's), otherwise the configured one. Returns what the menu shows as chosen.
     */
    public static function fromRequest(): string
    {
        $asked = isset($_GET['lang']) && is_string($_GET['lang']) ? $_GET['lang'] : '';
        if ($asked === 'auto') {
            self::setLang(self::fromAcceptLanguage((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')));
            return 'auto';
        }
        $code = $asked !== '' ? self::code($asked) : null;
        if ($code !== null) {
            self::setLang($code);
            return $code;
        }
        $configured = 'auto';
        try {
            $configured = (string) Settings::get('lang');
        } catch (\Throwable) {
        }
        return self::code($configured) ?? 'auto';
    }

    /** Locale for numbers and dates (BCP 47). */
    public static function locale(): string
    {
        $l = self::dict()['_locale'] ?? '';
        return preg_match('/^[a-zA-Z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $l) ? $l : self::lang();
    }

    /** Decimal separator of the messages sent. */
    public static function decimal(): string
    {
        return self::dict()['_decimal'] ?? '.';
    }

    /** A number for the admin and the messages: thin space between thousands, the language's decimal separator. */
    public static function num(float|int $n, int $decimals = 0): string
    {
        return number_format((float) $n, $decimals, self::decimal(), "\u{202F}");
    }

    /** @param array<string, string|int|float> $vars */
    public static function t(string $key, array $vars = []): string
    {
        // Singular form "<key>.one" when the count is 1 (same rule as the page script).
        if (isset($vars['n']) && (int) preg_replace('/\D/', '', (string) $vars['n']) === 1 && isset(self::dict()[$key . '.one'])) {
            $key .= '.one';
        }
        $s = self::dict()[$key] ?? $key;
        foreach ($vars as $k => $v) {
            $s = str_replace('{' . $k . '}', (string) $v, $s);
        }
        return $s;
    }
}
