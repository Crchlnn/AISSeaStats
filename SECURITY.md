# Security policy

AISSeaStats is meant to run on a home network next to an AIS receiver.

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting
("Security" tab → "Report a vulnerability") with the steps to reproduce.
You should get an answer within a week.

## Scope notes

- Exposing the app to the Internet is not a supported setup without a reverse proxy
  that adds TLS (and ideally authentication in front of the admin page). See "Exposing to the Internet" in the README.
- Public API: each database query is stopped after 20 seconds (MariaDB `max_statement_time`).
- Secrets: the ingestion token is stored as a SHA-256 hash and compared in constant time; the admin password
  with `password_hash()`. Alert secrets (Telegram token, SMTP password…) are never sent back to the browser.
- Admin login: failed attempts are limited per address and in total (refused for 15 minutes past the limit);
  admin sessions end after 8 hours without activity. `bin/reset-admin.php` sets a new password and lifts a lockout.
- First run: the setup wizard asks for a one-time code shown only to whoever runs the server
  (end of `install.sh`, `docker compose logs app`, or `docker compose exec app php bin/setup-code.php`).
- Ingestion: optional source allow-list with `INGEST_ALLOW` (comma separated CIDRs; invalid entries are ignored
  and logged). Behind a reverse proxy, the address seen is the proxy's.
- Outbound network calls, all optional: vessel photo look-ups (Wikimedia Commons, Wikidata, at most 30 a minute,
  only for vessels the station received) and the alert channels configured by the admin (ntfy, Telegram,
  webhook, SMTP e-mail, heartbeat URL), the UN/LOCODE port list downloaded when the admin asks for it
  (raw.githubusercontent.com, 30 MB at most, only port codes and names are kept) and MQTT (TLS certificate checked unless the admin turns it off).
  Alert messages carry public AIS data and the station name, never the station position. Map tiles are loaded by the visitor's browser, not by the server.
- The public page and API show the station position; the admin can round it to about 1 km. Public downloads
  (`export.php`: vessels, daily statistics, range) contain what the page already shows, under the same database
  time limit; passages and tracks need the admin session.
- Containers: the web server and PHP workers run as `www-data`; the background worker runs as `www-data`
  without Linux capabilities. The database port is not published. Since 1.2.2 `docker-compose.yml` also drops
  the web container's capabilities except SETUID, SETGID and KILL, and sets `no-new-privileges` on every
  container (`docker-compose.hardened.yml` is kept for old commands only).
- 1.3.0: the optional public port (docker-compose.public.yml) serves only the statistics page, its API and the
  public downloads. lighttpd refuses the private pages there (docker/lighttpd-public.conf) and PHP refuses them again
  (Web::privatePage) from a server variable set by lighttpd for that port only, which a client cannot send. The
  receiver health is read from the address the admin gives (AIS-catcher's web API), with a 10 s timeout.
- 1.3.1: once a day the worker reads `api.github.com/repos/Crchlnn/AISSeaStats/tags` (an anonymous GET, nothing about
  the station is sent) to tell the admin about a new version; turned off in Admin → Station. The notice is shown
  in the admin and, at the bottom of the statistics page, only to a logged-in admin. The language picked by a
  visitor is kept in local storage and in the address (`?lang=`), never in a cookie; only codes of the files in
  `lang/` are accepted. The admin and setup pages send the same security headers as the statistics page
  (Content-Security-Policy, X-Frame-Options), checked by the smoke test.
- 1.3.4: the data clean-up and the excluded MMSIs are in the admin only (private port, session, CSRF token on each
  form); the analysis only reads, and a removal needs the admin's confirmation and runs in one transaction.
  The places posts come from (AIS-catcher's position, rounded to 4 decimals) are kept 30 days in the settings,
  only to tell several sites apart; they are never shown on the public page.
- Exported CSV files guard against formula injection: a text cell starting with `=`, `+`, `-` or `@` is prefixed
  with an apostrophe.
