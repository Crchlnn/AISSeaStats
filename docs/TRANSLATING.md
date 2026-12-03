# Translating AISSeaStats

Since 1.3.0 a language is **one file**: `lang/<code>.json`. Nothing else needs to change: the language menus (setup wizard, admin and, since 1.3.1, the flag menu at the top of every page), the automatic choice from the visitor's browser, numbers and dates all follow from the files present.

Languages included (1.3.1): `ca-ES` Català, `en-GB` English (GB, the reference), `en-US` English (US), `es-ES` Español, `fr-FR` Français, `nl-NL` Nederlands, `pt-BR` Português (BR). Thanks to @kx1t for five of them.

## Add a language

1. Copy `lang/en-GB.json` (the reference) to `lang/<code>.json`. The code is the [language tag](https://www.w3.org/International/articles/language-tags/): language and country (`de-DE`, `it-IT`, `pt-PT`), or two letters only (`de`). A visitor whose browser asks for another variant of the same language gets the closest file (`de-AT` → `de-DE`).
2. Set the three keys at the top:
   ```json
   "_name": "Nederlands",
   "_locale": "nl-NL",
   "_decimal": ",",
   ```
   - `_name`: the language's own name, as shown in the menus.
   - `_locale`: the locale used for numbers and dates on the page (`nl-NL`, `es-ES`, `ca-ES`, `pt-BR`).
   - `_decimal`: the decimal separator used in the messages sent (alerts, summaries).
3. Translate the values, never the keys. Keep the `{placeholders}` as they are (`{n}`, `{d}`, `{name}`…): they are replaced by numbers, dates or names. Their order in the sentence can change.
4. Optionally, add the language's flag to `FLAGS` in `public/assets/language.js` (emoji of the country); without it, a white flag is shown.
5. Check: `php bin/lang-check.php <code>` lists the texts still missing, the unknown keys and the placeholders that differ from English.
6. Open a pull request with the new file. The CI runs the tests on it.

You do not have to translate everything at once: **any text missing from your file is shown in English**, so a partial translation is already useful. Translate the statistics page first (all keys except those starting with `admin.`, `setup.`, `http.`, `mqtt.`, `notify.` and `alert.`), then the messages sent (`notify.`, `alert.`), then the setup wizard and the admin.

## Singular forms

A key ending in `.one` is the singular form of the key without it, used when the count `{n}` is 1:

```json
"counts.vessels_n": "{n} vessels",
"counts.vessels_n.one": "1 vessel",
```

Add the `.one` keys your language needs, leave out those it does not. English singular forms are never mixed with another language.

## Style

- Short and plain: the page is read on phones too.
- Nautical terms as sailors of your language use them (NM, kn, MMSI, IMO stay as they are).
- Same word for the same thing across the file (passage, range, destination…).

## Language choice

In *Automatic* mode (the default), each visitor gets the page in their browser's language when a file exists for it: an exact match first (`pt-BR`), then the same language (`pt-PT` → `pt-BR`, `fr-BE` → `fr-FR`), English (`en-GB`) otherwise. A visitor can also pick a language in the flag menu at the top of the page: kept in that browser (local storage, no cookie) and in the address (`?lang=nl-NL`). The admin can force one language for everyone (Admin → Station → Language); alerts and summaries are written in the language set there, or in *Automatic* mode in the language of the admin page when their settings were last saved.

Thank you for translating!
