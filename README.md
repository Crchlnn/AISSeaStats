# AISSeaStats

Long-term statistics for your [AIS-catcher](https://github.com/jvde-github/AIS-catcher) station — the SkyStats idea, for ships.

AIS-catcher already shows a live map. AISSeaStats keeps the history and turns it into one simple page:

- **Vessels seen** per hour, day and month, split by distance (under 20 NM, 20–50 NM, beyond); click a bar to list them, each with its distance band. Over 7, 30 and 90 days, a line shows the 7-day average, to see traffic going up or down (1.3.3)
- **Propagation days** flagged when the station hears much further than usual (tropospheric ducting), and the **furthest vessels**
- **Top routes**, inferred from where each vessel enters and leaves your coverage, drawn on a map along their most typical real track (rivers and fairways included)
- **Traffic density**: a heatmap of where vessels sail (shipping lanes, fairways, ports), over any period, with the station's range by direction drawn on top
- **Top vessels** by passages, days seen, length, speed and distance, 10 to 100 per page
- **Interesting vessels**: military, authorities and rescue, superyachts, dangerous goods, very large ships, rare flags, your own watch list; click a tag to list only those
- **Fleet** by type and flag, and **range by direction**, with the vessel and time of each record
- **Regulars**: vessels that come back most regularly, and the time between passages on each vessel card
- **Busiest hours**: average traffic by weekday and hour
- **Station reception**: hour-by-hour strip, share of hours with messages and interruptions
- A **vessel card** on click: photo (your own, or Wikimedia Commons), identity, size, first and last seen, recent passages, track, links to aiscatcher.org, VesselFinder and ShipSpotting
- **Constellation**: where the vessels say they are going (destinations and vessel types as glossy bubbles), and the network of ports they link
- **Records**: furthest reception, largest, fastest, rarest flag, busiest day, longest stay, first vessel
- **Signal and distance**: mean signal level by distance and direction, to tune the antenna
- **Alerts** when your station stops receiving, **vessel alerts** (watch list, military, distress, range record…) and **daily or weekly summaries**: ntfy, Telegram, webhook, e-mail or MQTT
- **Home Assistant** sensors through MQTT, discovered automatically

French and English, light and dark themes, works on a phone. Runs next to AIS-catcher on a Raspberry Pi.

> Français : voir [docs/README.fr.md](docs/README.fr.md).

![Statistics page: key figures, vessels seen per hour, top routes and declared destinations](docs/screenshots/overview.png)

<p>
  <img src="docs/screenshots/vessel-card.png" alt="Vessel card with identity, track on the map and recent passages" width="49%">
  <img src="docs/screenshots/fleet-range.png" alt="Top vessels, fleet by type and flag, range by direction" width="49%">
</p>

<p>
  <img src="docs/screenshots/constellation.png" alt="Constellation: destinations declared by the vessels around the station, with their vessel types" width="49%">
  <img src="docs/screenshots/constellation-ports.png" alt="Constellation, ports view: ports linked by the vessels' destination changes, arrows in the direction of travel" width="49%">
</p>

![Regulars, busiest hours by weekday and hour, and station reception hour by hour (dark theme)](docs/screenshots/new-stats.png)

<p>
  <img src="docs/screenshots/distance-bands.png" alt="Vessels seen per day, split by distance band, on a phone (French interface)" width="49%">
  <img src="docs/screenshots/range-furthest.png" alt="Range by direction and furthest vessels with day and direction, on a phone (French interface)" width="40%">
</p>

## How it works

```mermaid
flowchart LR
    A["AIS-catcher"] -- "HTTP POST JSON, every 15 s" --> B["ingest.php"]
    B --> C[("MariaDB")]
    W["worker"] --> C
    C --> E["api.php"] --> F["Browser"]
```

AIS-catcher's built-in HTTP output (`-H`) posts decoded messages. AISSeaStats does not store every message: it updates counters, one sampled position per vessel per minute (kept 30 days by default), passages and range records. A year of statistics stays well under 1 GB.

## Requirements

| | Minimum | Recommended |
| --- | --- | --- |
| Host | 64-bit Linux: Raspberry Pi 4 or 5 with **Raspberry Pi OS 64-bit**, or any amd64 machine | Pi 4 (2 GB+) or Pi 5 |
| Memory available | 512 MB | 1 GB |
| Free disk space | 1 GB | 2 GB, ideally on an SSD rather than the SD card |
| Docker | Docker Engine with the Compose plugin (`docker compose`) | latest stable |
| AIS-catcher | 0.29 or newer, reachable over the network | latest |

32-bit systems (`armv7l`, `armv6l`) are not supported: the official MariaDB image is 64-bit only.

Check before installing:

```sh
uname -m                  # must print aarch64 or x86_64
docker compose version    # must print a version
free -h                   # "available" column
df -h .                   # "Avail" column
```

No Docker yet? `curl -fsSL https://get.docker.com | sh`, then `sudo usermod -aG docker $USER` and log in again.

`install.sh` runs these checks itself and stops with a clear message if something is missing.

## Install (Docker)

```sh
git clone https://github.com/Crchlnn/AISSeaStats.git
cd AISSeaStats
./install.sh
```

`install.sh` downloads the **ready-made image** (64-bit Raspberry Pi and PC, about a minute), creates `.env` with random database passwords and starts three containers: `db` (MariaDB 11), `app` (lighttpd + PHP-FPM) and `worker` (background jobs). If the image cannot be downloaded, it builds it on your machine instead.

Prefer to build the image yourself? `./install.sh --build`. **Allow 5 to 10 minutes on a Raspberry Pi** (about 6.5 minutes measured on a Pi 4), 1 to 2 minutes on a PC: PHP extensions are compiled once. Both ways give the same result and can be switched at any time (see [Upgrade](#upgrade)).

Then open `http://<pi-address>:8095` and the setup wizard asks for:

1. the **setup code** shown at the end of `install.sh` (also in `docker compose logs app`, or with `docker compose exec app php bin/setup-code.php`): only the person running the server can become admin,
2. the station name and antenna position (used for distances and range, never sent anywhere),
3. the time zone and language,
4. an admin password.

If AIS-catcher runs in managed mode, the wizard can pre-fill the name and position from its `config.json` (read in your browser, never uploaded). It then shows your **ingestion token** and how to fill AIS-catcher's HTTP output.

**Without Git**, with the ready-made image only:

```sh
mkdir aisseastats && cd aisseastats
curl -fsSLO https://raw.githubusercontent.com/Crchlnn/AISSeaStats/main/docker-compose.yml
curl -fsSL https://raw.githubusercontent.com/Crchlnn/AISSeaStats/main/.env.example -o .env
nano .env                  # set DB_PASSWORD and DB_ROOT_PASSWORD to long random values
docker compose up -d
docker compose exec app php bin/setup-code.php   # the code asked by the setup wizard
```

Manual alternative from the cloned folder: `cp .env.example .env`, edit the passwords, then `docker compose up -d` (ready-made image) or `docker compose up -d --build` (built here).

### Ready-made image

`ghcr.io/crchlnn/aisseastats`, for `linux/arm64` (Raspberry Pi 4/5 with a 64-bit OS) and `linux/amd64`, published automatically by GitHub Actions for each release:

| Tag | Follows |
| --- | --- |
| `latest` | the latest release (default) |
| `1` | every 1.x release, new features included (1.2.0, 1.3.0…), never a 2.0 |
| `1.1` | bug fixes of 1.1 only (1.1.2, 1.1.3…) |
| `1.1.2` | exactly this version |
| `1.2.0-beta.1` | a test version: only this exact tag, never `latest`, `1` or `1.2` |

To pin a tag, set `AISSEASTATS_VERSION=1.1` (for example) in `.env`. Database changes are applied when the container starts, so an automatic updater (Watchtower or similar) that pulls a new image and restarts the `app` and `worker` containers keeps working with your data. Updates then install without you looking: keep a backup (see [Everyday commands](#everyday-commands)), or pin a tag to choose when to move on.

## Connect AIS-catcher

### Managed mode (web interface)

In AIS-catcher: **Output → HTTP → add an output**, then:

| AIS-catcher field | Value |
| --- | --- |
| Description | anything, e.g. `AISSeaStats` |
| Link | empty |
| URL | `http://<pi-address>:8095/ingest.php` |
| Interval | `15` |
| ID | optional: station name, shown in the ingestion log |
| Credentials | `aisseastats:<token>` |
| Protocol | `AISCATCHER` (the default) |
| Gzip | on |
| Response | either way (on shows AISSeaStats' reply in the AIS-catcher log) |
| Unique / Downsample Position | off |

Keep **Active** on and **save with the floppy-disk icon** at the top right: while "You have unsaved changes" shows, nothing is applied.

### Command line or service

Add these options to your existing AIS-catcher command (do not run the line on its own):

```
-M DTM -H http://<pi-address>:8095/ingest.php interval 15 gzip on userpwd aisseastats:<token> id MyStation
```

`-M DTM` adds signal level, reception time and flag country to each message. Field reference: [AIS-catcher JSON decoding](https://jvde-github.github.io/AIS-catcher-docs/references/JSON-decoding/). Without it, the flag is derived from the MMSI and signal levels are not recorded.

### Which address?

AIS-catcher usually runs in its own Docker container, so `localhost` and `127.0.0.1` point to that container, not to AISSeaStats. Use:

- the Pi's IP address, e.g. `http://192.168.1.20:8095/ingest.php`, or
- its name from your local DNS (Pi-hole, router), **without `.local`**, e.g. `http://mypi:8095/ingest.php`.

Names ending in `.local` (mDNS/Bonjour) usually work in a browser but not inside Docker containers.

The first figures appear within a minute. Routes appear once vessels have left your coverage for 2 hours.

### ShipFeeder

[ShipFeeder](https://github.com/sdr-enthusiasts/docker-shipfeeder) (the sdr-enthusiasts container that runs AIS-catcher and feeds the aggregators) sends to AISSeaStats natively, thanks to [@kx1t](https://github.com/kx1t):

1. Install AISSeaStats as above, up to the setup page (`/setup.php`).
2. On the ShipFeeder machine, print AIS-catcher's configuration and paste it into the setup page's import box (it fills in the station name and position):
   ```sh
   docker exec -it shipfeeder cat /run/aiscatcher/config.json
   ```
3. On the next screen, copy the ingestion token and add it to the ShipFeeder container's environment: `AISSEASTATS_FEEDER_KEY=<token>` (see the ShipFeeder README for the address variable).
4. Recreate the container: `docker compose up -d shipfeeder --force-recreate`.

## Try it with demo data

```sh
docker compose exec app php bin/simulate.php --hours 72      # 72 h of fake traffic around your station
docker compose exec app php bin/reset-data.php --yes          # remove it before real use
```

## Upgrade

Your statistics are kept: they live in the Docker volume `aisseastats_db-data`, and your settings in the database and in `.env`, none of which Git or the upgrade touch. Database changes are applied automatically when the app starts.

```sh
cd AISSeaStats                                    # the folder you installed from
git pull                                          # get the new version (docs, docker-compose.yml)
docker compose pull && docker compose up -d       # ready-made image: download and restart
```

or, to build the image on your machine as before:

```sh
cd AISSeaStats
git pull
docker compose up -d --build                      # rebuild and restart
```

Both ways can be used on the same station, one update with one, the next with the other: they give the image the same name and use the same data. An installation made before 1.1.2 built an image named `aisseastats:local`; it is no longer used and can be removed with `docker image rm aisseastats:local`.

Then reload the page (Ctrl+F5 / Cmd+Shift+R if the look did not change). Check the version at the bottom of the page and what changed in [Version history](#version-history).

- **Backup first, if you want to be safe** (see the table below): an upgrade does not delete data, but a backup costs nothing.
- **A newer MariaDB.** `docker-compose.yml` uses `mariadb:11`. If you run a newer image (set in a `docker-compose.override.yml`), MariaDB upgrades its system tables by itself when it starts since 1.2.2 (`MARIADB_AUTO_UPGRADE`, after a backup of them). Never go back to an older major version on the same volume: restore a backup instead.
- **`git pull` refuses to run** ("your local changes would be overwritten"): you edited a tracked file. `git stash`, then `git pull`, then `git stash pop` if you want your change back; your data is not affected.
- **Going back to a previous version**: set `AISSEASTATS_VERSION=1.1.1` (for example) in `.env` and run `docker compose pull && docker compose up -d`, or `git checkout v1.1.1` then `docker compose up -d --build`. Database changes are not rolled back, so prefer restoring a backup taken before the upgrade.
- Only `docker compose down -v` deletes the data (the `-v` removes the volume).

**Testing a beta.** Test versions are published under their exact tag only, so `latest` users never get them. To try one: `git fetch --tags && git checkout v1.2.0-beta.1`, set `AISSEASTATS_VERSION=1.2.0-beta.1` in `.env`, then `docker compose pull && docker compose up -d` (or `docker compose up -d --build`). Back to the releases: `git checkout main && git pull`, empty `AISSEASTATS_VERSION`, `docker compose pull && docker compose up -d`. A beta's database changes stay (they only add tables), so a backup first is a good idea.

## Version history

Newest first. Details, fixes and database changes for each version: [CHANGELOG.md](CHANGELOG.md) (English) · [docs/CHANGELOG.fr.md](docs/CHANGELOG.fr.md) (français).

| Version | Date | What's new |
|---|---|---|
| 1.3.4 | 2026-12-15 | **Data analysis and clean-up** in Admin → Data: range spikes, far positions, ghost MMSIs and vessels that jump around, shown first and removed only when confirmed, with thresholds for a river or a coast; **excluded MMSIs**, refused on arrival (issue #13); several sites feeding one AISSeaStats are detected; Spanish fixes by Victor R. (PR #12) |
| 1.3.3 | 2026-12-11 | Trend line on the Vessels seen chart: the 7-day average of vessels a day, leaving out today (not over yet) and days without any message (receiver off), so an outage does not look like a drop in traffic (issue #11) |
| 1.3.2 | 2026-12-09 | Area selection on the Top routes map for the admin: draw a box and copy its coordinates, for AIS-catcher's community map (contribution by @Phil353556, PR #10); better Dutch and Spanish translations (@kx1t, PR #9) |
| 1.3.1 | 2026-12-03 | **Seven languages** with a language menu on every page (Catalan, English GB and US, Spanish, French, Dutch, Brazilian Portuguese; contribution by @kx1t, PR #7); **fleet composition** donuts (flags and types); passage explorer with 50 to 2,000 rows a page and a row number to jump to; new version notice for the admin; the density map no longer zooms out for a few far wrong cells (and the admin can remove them); after a save, the admin page comes back to its card; clearer receiver errors and step-by-step AIS-catcher API setup |
| 1.3.0 | 2026-12-02 | Three tabs: statistics, **passage explorer** (filters, track of each passage) and **station health** (messages by channel, receiver status, noise floor, clipping and frequency offset read from AIS-catcher's web API, GPS); cards that fold away; optional **public port** that never serves the admin; **languages in one file each** (TRANSLATING.md); **roaming station**; messages that failed are sent again; ShipFeeder setup |
| 1.2.4 | 2026-12-01 | Flag emoji next to the country code in vessel alerts (contribution by @dziban303, PR #6), and in front of the vessels named in daily and weekly summaries |
| 1.2.3 | 2026-11-26 | Fix: `docker compose -f docker-compose.yml -f docker-compose.hardened.yml` was refused since 1.2.2 (options repeated); the file is now empty, kept for old commands |
| 1.2.2 | 2026-11-26 | Data you can trust: a bad message is left out on its own (with its reason in the admin), late messages no longer overwrite newer names or move a passage's end backwards, deleting a vessel also removes its range records, "Erase data" really erases everything; downloads (vessels, daily statistics, range as GeoJSON; passages and tracks for the admin); port list of the ports network, "300 NM and beyond" in signal and distance, dates of the speed record; MQTT cleans its old topics after a rename; containers hardened by default and MariaDB upgrades handled at start-up |
| 1.2.1 | 2026-11-13 | Towboats and pushers no longer tagged "very large" (they declare the length of their convoy); known vessels in the admin match the page, with every transmitter by kind (base stations, aids to navigation by type…); Home Assistant: worker says "offline" when stopped, "unavailable" delay set in the admin (3 min by default), long-term statistics for the range record; dashboard example by @Phil353556 |
| 1.2.0 | 2026-10-27 | Release of the 1.2.0 features, with testers' feedback: clickable tags to filter interesting vessels (issue #4), zoom in the constellation, UN/LOCODE port names on demand (NLRTM → Rotterdam), "FOR ORDERS" no longer a destination, plausible speeds only in the records, dark theme buttons readable, `bin/reset-admin.php` and Mosquitto set-up documented (issue #5) |
| 1.2.0-beta.1 | 2026-10-23 | Test version. Home Assistant sensors through MQTT; vessel alerts (watch list, military, distress, range record…) and daily or weekly summaries on ntfy, Telegram, webhook, e-mail or MQTT, with quiet hours and channels per kind; constellation of destinations and ports network; records; signal and distance; public address for links in alerts; hardening (database time limit on the public API, image checks, end-to-end test of the Docker stack, [Exposing to the Internet](#exposing-to-the-internet)) |
| 1.1.6 | 2026-10-21 | Security review fixes: login attempts limited, one-time setup code, photo look-ups only for received vessels, refused ingest posts no longer logged, strict `INGEST_ALLOW`, worker without root, option to round the published position, admin session timeout |
| 1.1.5 | 2026-10-15 | Top routes drawn along their most typical real track instead of a straight line (rivers, fairways), with arrows of the same size at every zoom; no minimum length for the admin password |
| 1.1.4 | 2026-10-13 | Traffic density map: range of the period and all-time range record drawn by direction, each one can be hidden; history after an update computed about 5 times faster, with its progress shown |
| 1.1.3 | 2026-10-13 | Fix: an AIS-catcher batch could be lost with MariaDB 11.8 ("Record has changed since last read", issue #2), now retried; traffic density heatmap under the routes map (issue #3) |
| 1.1.2 | 2026-10-10 | Ready-made image documented and used by default (`docker compose pull`), building it yourself still possible; Top vessels and Regulars: 10, 20, 50 or 100 per page with pages; vessel list of a chart bar: sort by distance and filter by distance band |
| 1.1.1 | 2026-10-10 | Vessel list of a chart bar: a coloured square for each vessel's distance band, its distance and the totals per band; range chart tooltip: vessel, date and time of each record; time of the record in the furthest vessels list |
| 1.1.0 | 2026-10-10 | Vessel chart split by distance band; exceptional propagation days and furthest vessels; Regulars and time between passages; busiest hours (weekday × hour); station reception strip |
| 1.0.0-beta.8 | 2026-10-06 | Debug capture also written to a dated JSON Lines file (contributed by @Phil353556); aiscatcher.org link on the vessel card instead of MarineTraffic, whose links no longer work |
| 1.0.0-beta.7 | 2026-09-30 | Debug capture of raw messages in the admin; explanation when a vessel's name has not been received; 30/90-day charts always show the whole period |
| 1.0.0-beta.6 | 2026-09-30 | Alerts when reception stops, and when it comes back: ntfy, Telegram, webhook (Discord, Slack, Gotify, Home Assistant…) and e-mail, with a test button; optional heartbeat URL to detect a station that is off; type of inland vessels from Inland AIS data; clearer database size in the admin |
| 1.0.0-beta.5 | 2026-09-30 | Destination dictionary in the admin (e.g. `SAINT-MALO, ST-MALO, FR SML` → `FRSML`); meaningless destinations (`0`, `Q`…) shown as *Unknown*; click a bar of the vessel chart to list its vessels; maximum range raised to 1,500 NM by default (tropospheric ducting), with far positions confirmed before they set a record |
| 1.0.0-beta.4 | 2026-09-30 | One period selector for the whole page, remembered; automatic refresh; click a type, flag, route or destination to list its vessels; readable fleet bars on phones; your own vessel photos, then Wikimedia Commons / Wikidata; setup pre-filled from AIS-catcher's `config.json`; fixes for map tiles "Access blocked" and empty charts |
| 1.0.0-beta.3 | 2026-09-29 | Flag derived from the MMSI; "rare flag" only once 100 vessels are known; clearer AIS-catcher instructions |
| 1.0.0-beta.2 | 2026-09-29 | Fix for "Invalid form token" in Docker; install time documented; memory and disk checks in `install.sh` |
| 1.0.0-beta.1 | 2026-09-29 | First test version |

## Everyday commands

Run the `docker compose` commands from the folder you installed from (the one with `docker-compose.yml`); elsewhere they answer "no configuration file provided". From any folder, use the container name instead: `docker exec -it aisseastats-app-1 php bin/reset-admin.php` (the name starts with the install folder's name, see `docker ps`).

| Task | Command |
| --- | --- |
| Upgrade (ready-made image) | `git pull && docker compose pull && docker compose up -d` |
| Upgrade (build here) | `git pull && docker compose up -d --build` |
| Logs | `docker compose logs -f app worker` |
| Status | `docker compose ps` |
| Lost admin password | `docker compose exec app php bin/reset-admin.php` |
| Backup | `docker compose exec db sh -c 'mariadb-dump -u root -p"$MARIADB_ROOT_PASSWORD" aisseastats' \| gzip > aisseastats.sql.gz` |
| Restore a backup | `gunzip -c aisseastats.sql.gz \| docker compose exec -T db sh -c 'mariadb -u root -p"$MARIADB_ROOT_PASSWORD" aisseastats'` |
| Uninstall (keeps data) | `docker compose down` |
| Uninstall and delete data | `docker compose down -v` |

## Reading the statistics

The page has three tabs, all following the period chosen at the top (1.3.0): **Statistics**, **Passages** and **Station health**. A link can open a tab directly: `…/#passages`, `…/#health`. On the Statistics tab, the arrow before each card's title folds it away (remembered in that browser); "Show all cards" brings them all back.

- **Passage explorer.** Every passage of the period, filtered by vessel type, flag, zone (entry or exit: your named zones, or the compass sector where the vessel was first or last heard) and minimum length, newest, longest or furthest first, 50, 100, 500, 1,000 or 2,000 a page (remembered in that browser, 1.3.1). The first row number shown can be typed in to jump to it (also in Top vessels and Regulars). Click a passage for its details and its track on a map (from the positions kept, 30 days by default), entry in green and exit in orange; the name opens the vessel's card.
- **Station health.** *Receiver*: when the admin gave AIS-catcher's web address (Admin → Receiver), what AIS-catcher says of its receiver, read every minute: status and its checks (input, reception, message rate, channel balance, gain, frequency), messages in the last minute, share of channels A and B, noise floor and its gap to the week's median, clipping, frequency offset (ppm), each receiver and the GPS; with the AIS-catcher version and decoder sent with each post. *Messages by channel*: channels A and B per hour with the average signal level. *Noise floor and clipping*: hour by hour, kept 90 days, to compare before and after a change of gain, antenna or filter. *Station reception*: one cell per hour (moved here from the bottom of the page).

- **Area selection (1.3.2, admin only).** On the Top routes map, *Select area*, then drag a rectangle (at most 4° by 4°) with the mouse and right-click to confirm, or with one finger and release. The box's west, south, east and north coordinates are shown and *Copy coordinates* copies them as `west,south,east,north`, the form AIS-catcher's community map asks for. Contribution by @Phil353556. Visitors do not see the tool.
- **Fleet composition (1.3.1).** Two donuts under the vessel chart: the flags (the 8 most seen, then *Others* and *Flag unknown*) and the vessel types (same categories and colours as everywhere on the page) of the vessels seen in the period, each one counted once; base stations and aids to navigation are left out. Click a slice to list its vessels.
- **Distance bands.** Each vessel is counted once per hour, day or month, in the band of its furthest position: under 20 NM, 20–50 NM, 50 NM and beyond, or *distance unknown* (no position received, or hours recorded before 1.1.0).
- **Vessel list of a bar.** Clicking a bar lists its vessels with a coloured square for their band (same colours as the chart) and their furthest distance; the totals per band at the top count the whole bar, even when the list stops at 300 vessels. Sort by messages (by name for an hour) or by distance; click a band to list only its vessels, click it again to see them all.
- **Range records.** Hovering the range chart shows, for each 10° sector, the vessel that set the record and when. Records set before 1.1.1 get their time from the sampled positions when these are still kept (30 days); older ones show their day only.
- **Top routes.** A route is the pair "zone where the vessel was first heard → zone where it was last heard" (compass sectors around the station, or your named zones). On the map, each route follows its most typical real track: among its 12 latest passages that still have positions (kept 30 days by default), the one closest on average to all the others. On a river it follows the bends; a detour or a bad position is not chosen. Without positions left for the period, the route is a straight line from the average entry point to the average exit point.
- **Traffic density.** Each hour, every vessel seen in an area of about 1 km counts once in that area (vessel-hours): a lane used by many vessels stands out, a vessel moored all day counts once an hour. Base stations and aids to navigation are left out. The worker adds each hour about 5 minutes after it ends and keeps 400 days, so the map covers long periods too; after installing 1.1.3 it starts from the positions still kept (30 days by default), in about 3 minutes. The range of the period (solid line) and the all-time range record (dashed) are drawn by 10° sector over the heatmap, like the range chart; the box at the top right of the map hides either one. The map is framed on the traffic, leaving out a few cells far beyond the station's best range (wrong positions kept before 1.2.2, 1.3.1); Admin → Data shows them and *Remove them* deletes them. A roaming station is always framed on all its cells.
- **Exceptional propagation.** A day is flagged (orange triangle above the bar) when its range is at least twice the usual range (median of the 30 previous days), at least 20 NM more, and at least 3 vessels were heard beyond 1.5 × the usual range. Beyond the horizon, VHF reception depends on tropospheric ducting, which follows the weather: see the forecast on [dxinfocentre.com](https://dxinfocentre.com/tropo_eur.html).
- **Regulars.** Time between passages is measured from the end of one passage to the start of the next (a passage ends after 2 hours without hearing the vessel). Vessels with at least 4 passages in the period are ranked by how steady that time is. A vessel moored at the edge of coverage, heard on and off, can count several short passages.
- **Busiest hours.** Average number of vessels per hour, by weekday and hour in the station's time zone, over the period (at least 7 days). Hours without any message are left out, so an outage does not look like calm.
- **Constellation.** *Destinations*: the station in the centre, the destinations declared by the vessels seen in the period around it (bubble size = number of vessels, spellings grouped with the destination dictionary; unknown and meaningless destinations left out), and their vessel types as small bubbles. *Ports*: when a vessel changes its declared destination, its old port is linked to the new one; arrows follow the direction of travel and their width is the number of vessels. This history is recorded since 1.2.0, so the view fills over a few weeks. Click a bubble or an arrow to list its vessels (in the ports view, a port lists the vessels whose destination history includes it, as many as the bubble counts; 1.2.2); hovering a destination also shows how crews wrote it ("written: NL RTM, ROTTERDAM"), and the dictionary of destinations gives it a name. Zoom with the + and − buttons, a double click, Ctrl + wheel or a pinch, then drag to move; names are then shown in full. "Show as a list" gives the same information as text.
- **Records.** All-time records of the station, with the vessel and the date: furthest reception (same rule as the range chart), largest vessel, fastest (class A and B, up to 50 kn for high-speed craft and 40 kn for other vessels, so that corrupted speeds and aircraft are left out), rarest flag, busiest day (vessels), longest continuous presence (one passage), first vessel received.
- **Signal and distance.** Mean signal level of the positions received, by 2 NM distance bins, over the period; pick a direction to compare it with the whole station. A healthy station shows a steady decrease with distance; a direction that drops early points to an obstacle or the antenna's pattern. The level comes from the `signalpower` field of the messages AIS-catcher sends; recorded since 1.2.0.
- **Signal beyond 300 NM.** The last bin of *Signal and distance* gathers every message received from 300 NM on; its tooltip reads "≥ 300 NM".
- **Downloads (1.2.2).** At the bottom of the page: the vessels of the period chosen (CSV or JSON: MMSI, name, identifiers, type, flag, size, destination, first and last seen, passages, days seen, messages, furthest distance, top speed, tags), the daily statistics (CSV or JSON) and the reception range of the period and of all time (GeoJSON, opens in QGIS, geojson.io or uMap). Times are in the station's time zone, distances in NM. The range is drawn around the station's position as published (rounded if you chose so).
- **Station reception.** One cell per hour: green when messages were received, red when none were. At a station that always hears a shore base station, red means an outage; in a quiet area it can also mean no traffic. To be warned of outages, see [Alerts](#alerts).

## Admin page

`http://<pi-address>:8095/admin.php`: ingestion health, station settings (including the optional public address of the page), alerts, MQTT and Home Assistant, vessel alerts and summaries, rules for interesting vessels, named zones for routes, destination dictionary, vessel photos, exports, token rotation, password, deletion of one vessel's data or of everything.

**Messages left out (1.2.2).** Each message is checked on its own: one without a valid MMSI, older than 400 days or malformed is left out and the rest of the batch is kept. Positions beyond the maximum range or at an impossible speed are left out too. The status card shows how many were left out in the last hour, by reason. A static message received late (after a newer one, for instance from a second receiver) only fills what is still unknown: it never replaces a newer name, destination or size, and a late position never moves the end of a passage backwards.

**Deleting data.** *Delete a vessel* removes one MMSI and everything about it: passages, positions, range records, destination changes, alerts, captured messages; hourly and daily vessel counts and furthest distances are computed again without it (a corrupted far position no longer stays as a record). Its added photo is kept. *Erase data* empties every collected table (vessels, statistics, passages, records, traffic density, signal levels, destination history, alerts sent, logs) and keeps settings, zones, alert rules and photos. `docker compose exec app php bin/reset-data.php --yes` does the same from the command line.

**Exports (1.2.2).** Passages (CSV or JSON) and vessel tracks (GeoJSON, one MultiLineString per vessel, a new line after 30 minutes of silence) over 1 day to all the history kept. Tracks are made of the positions kept (one per vessel per minute, 30 days by default), 300,000 at most per file. These two need the admin session; the public downloads are at the bottom of the statistics page.

**Photos** added in the admin are limited to 500, 200 MB in all, so that they cannot fill the database and its backups.

**Receiver (1.3.0).** Optional: AIS-catcher's web address, an API key and the station number (0 for the first). The worker then reads `GET /api/v1/health` every minute and fills the Station health tab. "Save and read now" shows at once whether AIS-catcher answers, and if not, why (1.3.1): no key or a wrong key, API turned off or AIS-catcher too old, address not reachable, or another service on that port. The card also shows what AIS-catcher sends with each post: version, decoder, device (product, serial, settings, admin only).

Step by step (1.3.1):

1. **AIS-catcher must be recent**: v0.71 built on 27 November 2026 or later (the `edge` image, for instance `ghcr.io/jvde-github/ais-catcher:edge`). Older builds have no `/api/v1/health`.
2. In AIS-catcher's web interface, open **Settings → Services → Main** (the web server, here on port 8119) and turn **API `/api/v1`** on.
3. A bit lower, open **Access → Keys**, add a key named for instance `aisseastats` and **copy the key at once**: AIS-catcher shows it only when it is created. Then **Save changes**. (From a terminal, `AIS-catcher -K` makes one too.)
4. In AISSeaStats, Admin → **Receiver**: put `http://<AIS-catcher's address>:<port of the web interface>` (for example `http://192.168.1.20:8119`) and the key, then **Save and read now**.

<img src="docs/screenshots/aiscatcher-api.png" alt="AIS-catcher, Settings → Services → Main: API /api/v1 turned on, and Access → Keys" width="70%">

<img src="docs/screenshots/admin-receiver.png" alt="AISSeaStats admin, Receiver card" width="70%">

- **Which port?** The port of the **web interface** (the map), set with `-N` or in Services → Main: often 8100, or 8119 as above. Not the **control panel** (`-E`, often 8118): it answers `401 authentication required` whatever the key.
- **Which address?** The containers must reach it: the Pi's network address (`192.168.x.y`), not `localhost` (inside a container, `localhost` is the container itself).
- **Check from the Pi**: `curl -H "Authorization: Bearer <key>" http://192.168.1.20:8119/api/v1/health` must print a JSON report (`"stations": …`). `404`: API off or AIS-catcher too old; `401`: missing or wrong key, or the control panel's port.
- **Keep the key private**: it is stored in the database only, never shown again in the admin (leave the field empty to keep it). If it was ever pasted somewhere public, delete it in AIS-catcher and make a new one.

**Roaming station (1.3.0).** For a station on a boat or a vehicle: tick *Roaming station* in Admin → Station. The position AIS-catcher sends with each post (its GPS, or the position set in AIS-catcher) then moves the station: distances, range and directions are measured from where it is at that moment, and the published position follows it (rounded if chosen). The track of the station is kept like the vessels' positions. Leave it off for a fixed station: the GPS position of a fixed station is then ignored.

**Languages (1.3.0, 1.3.1).** AISSeaStats comes in Catalan, English (GB and US), Spanish, French, Dutch and Brazilian Portuguese (all but English and French contributed by @kx1t, 1.3.1). The language set in the admin is the station's default; *Automatic* follows each visitor's browser. Since 1.3.1 the flag at the top of every page lets a visitor pick another language: the choice is kept in that browser (local storage, no cookie) and carried in the address (`?lang=nl-NL`). Any `lang/<code>.json` file adds a language; texts missing from a file are shown in English. To translate, see [docs/TRANSLATING.md](docs/TRANSLATING.md). A language saved before 1.3.1 (`fr`, `en`) is understood as `fr-FR`, `en-GB`.

**New version notice (1.3.1).** Once a day the worker reads the list of AISSeaStats versions on GitHub (an anonymous request to `api.github.com`; nothing about your station is sent). When a newer version is out, the admin's status card says so with the update command, and a line at the bottom of the statistics page tells you (only when you are logged in as admin; visitors never see it). Turn it off in Admin → Station: *Tell me when a new version is out*.

**After a save (1.3.1)**, the admin page comes back to the card you saved, with its message in the card, instead of the top of the page.

**Data analysis and clean-up (1.3.4).** Admin → Data → *Analyse the data* opens a window that only reads; nothing changes until you tick what to remove and confirm, and the removal is done all at once (all or nothing). Export first if you want a copy (Admin → Exports).

- **Range spikes**: a range record far above the usual range of its direction and of the 3 directions on each side (the usual range is the 90th percentile of the direction's daily records). A direction along a river keeps its own long range; a single record pointing far over land stands out. Removing it also sets that vessel's distances of that day, at or beyond it, to unknown, and removes its positions there.
- **Far positions**: beyond a distance in NM, suggested from the station's data (the furthest daily distance of 99 % of the vessel days, ×1.5 on a river, ×2 on a coast) and editable; the window counts the range records, vessel days, positions, density entries and passages beyond it.
- **Ghost MMSIs**: heard at most twice, on a single day, over a day ago (usually a corrupted message); base stations and aids to navigation are left out, and named vessels unless you include them.
- **Vessels that jump around**: the most positions left out in the last 30 days (impossible speed, beyond the maximum range; counted from 1.3.4); tick *Exclude* to remove them and refuse their messages from now on.

After a removal, the vessels and furthest distance of each hour and day touched are computed again, so the charts stay right. **Where the station is** (Admin → Station: coast or sea, river, canal or lake, or automatic, guessed from inland vessels and usual distances) sets the thresholds: on a river long distances are wrong; on a coast reception can carry far over the sea, a spike must stand out more, and days of exceptional propagation are left alone. A **roaming station** only gets the MMSI checks. When posts come from **several places** more than 2 NM apart (AIS-catcher's position, last 30 days), distances, measured from one station position, would be wrong for the other sites: the distance checks are turned off and the sites are listed.

**Excluded MMSIs (1.3.4).** Admin → Excluded MMSIs: messages from these MMSIs are refused on arrival (counted as "excluded" among the messages left out), for a transmitter that jumps around or a test MMSI. Adding one can also remove what is already stored about it; *Allow again* takes it off the list.

**Very large vessels and tows.** A towboat or pusher often declares the length of its whole convoy (a 15 m boat pushing barges sends 250 m). Since 1.2.1 it is not tagged *very large*, nor taken for the largest vessel in the records: AIS types 31, 32 and 52, inland push-tow and pusher codes, and any vessel seen with the navigational status "towing" or "pushing ahead". The rule has an option to count them anyway.

**Known vessels** in the admin is the same figure as *all time* on the page. Click it to see every transmitter the station heard, by kind: class A and B vessels, search and rescue aircraft, distress beacons, and the base stations and aids to navigation (lighthouses, buoys…) that the page leaves out, with the aids by type (lights, cardinal and lateral marks…; recorded since 1.2.1).

**Military vessels.** No MMSI block is reserved for warships: each country assigns their numbers (usually in its normal range), and many do not transmit, or transmit with AIS type 35. The rule tags type 35 and the MMSI prefixes you list in the admin (known prefixes of your area).

**Named zones** make routes readable. By default a route goes from one compass sector around the station to another (`South-West → North-East`; `West → West` for vessels that came and left on the same side, often moored or at anchor). Add zones such as a lock, a port or a town and routes become `Harbour → North lock`. Existing passages are recomputed when zones change.

**Destination dictionary.** Crews type the destination freely: `FRSML`, `FR SML`, `SAINT-MALO`, `ST-MALO`… Group the spellings of a port under one name (for example `SAINT-MALO, ST-MALO, FR SML` → `FRSML`). The admin lists the destinations received in the last 90 days to help. Meaningless values such as `0`, `Q` or `FOR ORDERS` (waiting for orders, since 1.2.0) are shown as *Unknown*.

<img src="docs/screenshots/admin-destinations.png" alt="Destination dictionary in the admin page" width="70%">

**Port names (UN/LOCODE, 1.2.0).** Many crews type the port's UN/LOCODE code (`NLRTM`, `FRSML`, `IEORK`). In the dictionary card, "Fill in the names of UN/LOCODE ports" downloads UNECE's list from your station (about 7 MB, the [datasets/un-locode](https://github.com/datasets/un-locode) extract; about 17,500 ports kept) and shows `NLRTM` as *Rotterdam* everywhere: routes card, constellation, vessel lists and cards. The list is not shipped with AISSeaStats because its licence does not clearly allow redistribution; it is only downloaded when you ask. Names typed in the dictionary keep priority; "Update the list" and "Remove the list" do what they say.

**Maximum plausible range** (1,500 NM by default): tropospheric ducting can bring messages from over 1,000 NM. Beyond 50 NM, a position only counts for range records when the same vessel was received shortly before at a consistent position, so a single corrupted message cannot set a record.

## Alerts

AIS-catcher does not tell you when reception stops. AISSeaStats can: in the admin, **Alerts** sends one message when nothing has been received for N minutes (30 by default), and another when reception comes back. Channels, any combination:

- **ntfy**: the ntfy app on your phone, with the public ntfy.sh server or your own. Pick a topic name that is hard to guess.
- **Telegram**: a bot created with @BotFather, its token and your chat ID.
- **Webhook**: a JSON POST readable by Discord, Slack, Mattermost, Gotify, Home Assistant or n8n.
- **E-mail**: through your provider's SMTP server (STARTTLS or SSL/TLS).

“Send a test” checks each channel and shows the error if one fails. Since 1.3.0, a message a channel refuses or does not answer (alert, vessel alert, summary) is sent again after 1, 5, 15 and 60 minutes, then given up; those waiting are listed under the message log. These alerts are sent by the Pi itself, so they cannot warn you if the Pi is off or offline: for that, give a **heartbeat** URL (healthchecks.io, Uptime Kuma in Push mode…), called every 5 minutes while reception works.

<img src="docs/screenshots/admin-alerts.png" alt="Alert settings in the admin page" width="70%">

### Vessel alerts and summaries

Since 1.2.0, the same channels (and MQTT) can also carry, from the admin card **Vessel alerts and summaries**:

- **Vessel alerts**, each reason can be turned on: watch list, distress, military, authorities and rescue, dangerous goods, very large, rare flag, superyacht, first visit, new range record, exceptional propagation. On by default once enabled: watch list, distress, military, range record. Reasons come from the interesting-vessel rules. A vessel alerts once per passage and reason; several reasons make one message, with its type, flag (emoji and code, 🇵🇦 PA; since 1.2.4), distance, direction, destination and, if you gave the page's public address, a link that opens its card. A first visit waits for one week of history; a range record alerts at most every 30 minutes, with the best value reached meanwhile.
- **Quiet hours** (distress beacons still go through) and a **maximum per hour**: held alerts are logged, not sent later.
- **Summaries**, daily (20:00 by default) and/or weekly (Sunday 20:00): vessels, new vessels, messages, best range, interesting vessels, busiest hour. "Save and send today's summary" tries it at once.
- **Channels per kind of message**: for example reception alerts by e-mail, vessel alerts on ntfy and MQTT, summaries on Telegram.
- The last 100 messages are listed with their result (sent, quiet hours, maximum reached, channel error).

The webhook and MQTT messages are JSON with `event`, `kind` (`reception`, `vessel`, `summary`), `title`, `message`, `priority`, and for a vessel `mmsi`, `name`, `triggers`, `distance_nm`, `url`; a summary also has `data` with its figures.

## Home Assistant (MQTT)

In the admin, **MQTT / Home Assistant**: server (the Mosquitto add-on of Home Assistant, for example), port, user and password, optional TLS (with or without checking the certificate, for a self-signed one on your home network). "Send a test" connects and publishes a test message.

With discovery on (default), an **AISSeaStats** device appears in Home Assistant with its sensors: vessels today, active vessels, new vessels today, messages today, messages in the last hour, today's range, range record, age of the last message, and a *Reception* connectivity sensor. With AIS-catcher's web address in Admin → Receiver (1.3.0), five more: receiver status (ok, degraded, down), noise floor (dB), clipping (%), frequency offset (ppm) and messages per minute; they turn unknown when AIS-catcher has not answered for 5 minutes. The worker keeps one connection open and publishes every minute:

| Topic | Content |
| --- | --- |
| `aisseastats/<station>/state` | JSON of all values, retained |
| `aisseastats/<station>/availability` | `online` / `offline`; the worker publishes `offline` when it is stopped (`docker compose stop`, restart, update), and the server publishes it for the worker if it dies or the Pi goes offline (last will) |
| `aisseastats/<station>/event` | alerts and summaries routed to MQTT (QoS 1, not retained) |
| `homeassistant/…/aisseastats_<id>/…/config` | discovery, retained, refreshed hourly |

Without a new value for 3 minutes (setting "Unavailable after", 60 to 3,600 s), Home Assistant shows the sensors as unavailable. The range record has long-term statistics, so its curve can be kept for months. Only the `worker` container talks to MQTT: stopping the `app` container (web page and ingestion) changes nothing in Home Assistant at first, then *Reception* turns off and *Last message* grows, since no AIS data arrives any more.

![Home Assistant dashboard built from the AISSeaStats sensors: reception, last message, active vessels, today's range, today's figures, 24 h history](docs/screenshots/home-assistant.png)

*Home Assistant dashboard by [@Phil353556](https://github.com/Phil353556).*

No message is published per vessel. `<station>` is the station name in lower case (letters, digits and dashes); the prefixes can be changed. Since 1.2.2, after renaming the station or changing a prefix, the worker deletes the retained messages of the old topics (and the old discovery configs when the discovery prefix changes or discovery is turned off), so Home Assistant keeps no duplicate or dead entities. Example automation: trigger on `mqtt` topic `aisseastats/+/event`, condition `{{ trigger.payload_json.kind == 'vessel' }}`, then a notification with `{{ trigger.payload_json.title }}`.

**Check what is published.** With the Mosquitto tools (`mosquitto-clients` package, or inside a Mosquitto container), with the user and password of your broker:

```sh
mosquitto_sub -h <broker> -u <user> -P '<password>' -t 'aisseastats/#' -v
docker exec mosquitto mosquitto_sub -h localhost -u <user> -P '<password>' -t 'aisseastats/#' -v   # Mosquitto in Docker
```

The state arrives at once (retained), then every minute; "Send a test" in the admin shows up on `…/event`. The topic uses the station name in lower case (`SM35` → `aisseastats/sm35/…`).

**No MQTT server yet?** Home Assistant users: install the *Mosquitto broker* add-on and create a Home Assistant user for AISSeaStats. Otherwise, Mosquitto in Docker, with a user and password (Mosquitto 2 refuses anonymous clients from other machines):

```sh
mkdir -p ~/mosquitto/config
printf 'listener 1883\nallow_anonymous false\npassword_file /mosquitto/config/passwd\n' > ~/mosquitto/config/mosquitto.conf
docker run --rm -it -v ~/mosquitto/config:/mosquitto/config eclipse-mosquitto:2 \
  sh -c 'mosquitto_passwd -c /mosquitto/config/passwd aisseastats && chown mosquitto:mosquitto /mosquitto/config/passwd && chmod 0700 /mosquitto/config/passwd'
docker run -d --name mosquitto --restart unless-stopped -p 1883:1883 -v ~/mosquitto/config:/mosquitto/config eclipse-mosquitto:2
```

The second command asks for the password of the `aisseastats` user: choose a real one, not the station name. Then enter the Pi's address, port 1883, `aisseastats` and that password in the admin.

## Photos

The vessel card shows, in this order:

1. **your own photo**, added in the admin page (Vessel photos) or from the card's "Add a photo" link when signed in as admin; it is stored in the database;
2. a free photo from [Wikimedia Commons](https://commons.wikimedia.org/), found by IMO number (files categorised `IMO nnnnnnn`);
3. the image of the matching [Wikidata](https://www.wikidata.org/) item, found by IMO number (P458) or MMSI (P587).

Free photos are shown with author and licence and cached 30 days. Many fishing boats and pleasure craft have no free photo anywhere: they get a silhouette, and you can add yours. VesselFinder, ShipSpotting and aiscatcher.org are **linked, never fetched**: their terms do not allow automated reuse of their photos. The Wikimedia/Wikidata look-up is the only outbound call and can be turned off in the admin.

## Troubleshooting

| Symptom | Fix |
| --- | --- |
| "Waiting for the first data from AIS-catcher" | Check the HTTP output is **saved** and **Active** in AIS-catcher, and that its URL uses the Pi's IP or DNS name (not `localhost`, not `.local`). The admin page shows the last batch received and the last error. |
| Admin shows "token rejected" | The credentials in AIS-catcher do not match: generate a new token in the admin and paste `aisseastats:<token>` again. |
| Map tiles show "Access blocked" | Upgrade to 1.0.0-beta.4 or later (the page now sends the Referer that OpenStreetMap requires), or set another tile server in the admin. |
| A chart stays empty after switching period | Upgrade to 1.0.0-beta.4 or later, then reload the page. |
| A vessel has an MMSI but no name | The name only comes in the vessel's identity message (AIS type 5, or 24 for class B), sent every 6 minutes and longer than a position report, so it is the first lost at the edge of range. In the admin, **Debug: received messages** records what AIS-catcher sends for that MMSI and shows which message types arrive. |
| The admin shows a few MB of data but the database folder takes over 100 MB | Normal. The admin shows the statistics themselves; MariaDB's folder also holds fixed-size files, mainly its 96 MB transaction log. Only the data part grows over time. |

## Security

- Designed for a home network. To publish the page, read [Exposing to the Internet](#exposing-to-the-internet) first.
- Ingestion requires the token (HTTP Basic or Bearer), compared in constant time; payload size is capped; every query is parameterised. Refused posts are not logged as batches.
- The stats page is read-only and sets no cookie for visitors. The admin uses a hashed password, CSRF tokens and `SameSite=Strict` cookies; failed logins are limited (10 per address or 100 in total within 15 minutes, then refused for 15 minutes; `bin/reset-admin.php` lifts the lock), and an admin session ends after 8 hours without activity. A strict Content-Security-Policy is sent; JavaScript libraries are bundled.
- The setup wizard asks for a one-time code that only the person running the server can see.
- `INGEST_ALLOW` in `.env` can restrict ingestion to given networks (comma separated CIDRs such as `192.168.1.0/24`; an invalid entry is ignored and logged, never read as "everything"). Behind a reverse proxy, the address seen is the proxy's.
- Admin → Station can round the position shown on the public page and API to about 1 km (useful when the antenna is at home and the page is public).
- Vessel photos are looked up online only for vessels your station received, at most 30 a minute.
- The background worker container runs as `www-data` without any Linux capability; the database port is not published. Since 1.2.2 the web container keeps only the capabilities its servers need (SETUID, SETGID, KILL) and no container can gain privileges (`no-new-privileges`), in `docker-compose.yml` itself; `docker-compose.hardened.yml` is no longer needed (kept so that old commands still work).
- Public downloads (vessels, daily statistics, range) contain what the page already shows; passages and tracks need the admin session.
- The optional public port (1.3.0) never serves the admin, the setup wizard, the ingestion endpoint or the admin exports: the web server refuses them and PHP checks again, from a marker that only the web server can set. The Station health tab shows nothing private (no device serial, settings or GPS position).
- A roaming station publishes where it is (rounded to about 1 km if chosen): keep that in mind before making its page public.
- Each query of the public API is stopped after 20 seconds, so that nobody can keep the database busy; the image build fails if a required PHP extension is missing; a (non-blocking) warning is shown for an admin password under 8 characters.
- MQTT checks the server's TLS certificate unless you turn it off; passwords and tokens are never shown back in the admin.
- Outgoing requests: photo look-ups (above), the UN/LOCODE list when you ask for it, your alert channels, AIS-catcher's web interface if set, and, once a day, the version list on GitHub for the new version notice (1.3.1; nothing about the station is sent; can be turned off in Admin → Station).
- The language picked in the menu (1.3.1) is kept in the browser's local storage and in the address, never in a cookie.
- Radio reception and redistribution of AIS data depend on local regulations.

## Exposing to the Internet

AISSeaStats is made for a home network. If you want the page reachable from outside:

**Public port (1.3.0, recommended).** A second port serves only the statistics page, its API and the public downloads; the admin, the setup wizard and the ingestion endpoint answer "not found" there (refused by the web server, and checked again by PHP). Port 8095 does not change: AIS-catcher, ShipFeeder and your bookmarks keep using it. To turn it on, add to `.env`, then run `docker compose up -d` (no rebuild):

```
COMPOSE_FILE=docker-compose.yml:docker-compose.public.yml
AISSEASTATS_PUBLIC_PORT=8096          # optional: another port if 8096 is taken
AISSEASTATS_PUBLIC_BIND=127.0.0.1     # optional: only from this machine (reverse proxy on the same Pi)
```

Then point your reverse proxy (or router) at **8096**, never at 8095. Without these lines nothing changes and no extra port is reserved. If the port is taken, `docker compose up` says so ("port is already allocated"): choose another one.

**Without the public port**, the reverse proxy has to keep the private pages out itself:

1. **Put a reverse proxy with HTTPS in front** (Caddy, Nginx Proxy Manager, Traefik, Cloudflare Tunnel…), never port 8095 directly. Example with Caddy, which gets the certificate by itself:

   ```
   ais.example.org {
       @private path /admin.php /setup.php /ingest.php
       respond @private 404
       reverse_proxy 127.0.0.1:8095
   }
   ```

   This publishes the statistics only: the admin, setup and ingestion stay reachable from your home network at `http://<pi-address>:8095`. If you need the admin from outside, use a VPN (WireGuard, Tailscale) rather than opening it.
2. **Listen on the Pi only** when the proxy runs on the same machine. Create `docker-compose.override.yml` next to `docker-compose.yml` (Docker Compose 2.24 or later):

   ```yaml
   services:
     app:
       ports: !override
         - "127.0.0.1:8095:8080"
   ```

   then `docker compose up -d`. AIS-catcher on the same Pi keeps posting to `http://127.0.0.1:8095/ingest.php`; an AIS-catcher on another machine then needs the proxy's address. Git does not track this file, so it survives updates.
3. **Limit the request rate** at the proxy if it can (Nginx `limit_req`, Caddy's rate-limit plugin, Cloudflare rules), and **open only ports 80/443** on the router or firewall.
4. Set **Admin → Station → public address** so that alerts link to the public page, and consider **rounding the published position**.
5. The containers are hardened by default since 1.2.2 (no `docker-compose.hardened.yml` needed).

Behind a proxy, the address seen by `INGEST_ALLOW` and the login limits is the proxy's: keep ingestion on the home network as in the example above.

## Development

```sh
php tests/run.php                                         # unit tests
DB_HOST=127.0.0.1 DB_NAME=test DB_USER=… DB_PASSWORD=… php tests/run.php   # + integration tests
MQTT_TEST_HOST=127.0.0.1 …  php tests/run.php            # + MQTT tests against a broker (Mosquitto)
sh tests/stack.sh                                         # end-to-end test of a running Docker stack (CI)
php bin/lang-check.php                                    # what each translation still misses (docs/TRANSLATING.md)
```

Stack: PHP 8.3 without framework, MariaDB, vanilla JavaScript with [Chart.js](https://www.chartjs.org/), [Leaflet](https://leafletjs.com/) and [Leaflet.heat](https://github.com/Leaflet/Leaflet.heat) bundled in `public/assets/vendor`. Scoping notes: [docs/CADRAGE.md](docs/CADRAGE.md), [docs/CADRAGE-1.2.0.md](docs/CADRAGE-1.2.0.md).

## Licence

GPL-3.0-or-later, see [LICENSE](LICENSE). Bundled: Chart.js (MIT), Leaflet (BSD-2-Clause), Leaflet.heat (BSD-2-Clause).
AISSeaStats is not affiliated with AIS-catcher. Not for navigation.
