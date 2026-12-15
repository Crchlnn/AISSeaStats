#!/bin/sh
# Smoke test of the web forms, run by CI against a real database.
# Uses PHP's built-in server with output_buffering=0, like the Docker image,
# so a session started after output (no cookie, CSRF failure) is caught.
set -eu

cd "$(dirname "$0")/.."
PORT=${PORT:-8099}
BASE="http://127.0.0.1:${PORT}"
JAR=$(mktemp)
trap 'kill "$SERVER" 2>/dev/null || true; rm -f "$JAR"' EXIT

# Several workers: the alert test below makes the server call itself.
PHP_CLI_SERVER_WORKERS=4 php -d output_buffering=0 -S "127.0.0.1:${PORT}" -t public > /dev/null 2>&1 &
SERVER=$!
sleep 1

# Start from an empty station: CI runs this after tests/run.php on the same database.
# shellcheck disable=SC2016 # PHP code, $t must not be expanded by the shell
php -r 'require "src/bootstrap.php"; AISSeaStats\Db::waitReady(30); AISSeaStats\Migrator::run();
  foreach (["setting", "vessel", "stats_hourly", "stats_daily", "vessel_hourly", "vessel_daily", "msgtype_daily",
    "position", "passage", "range_polar", "ingest_log", "zone", "vessel_photo", "photo_lookup", "debug_msg", "login_attempt"] as $t) {
      AISSeaStats\Db::pdo()->exec("DELETE FROM $t");
  }'

csrf() { grep -o 'name="csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"$//'; }
fail() { echo "FAIL  $*"; exit 1; }

token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/setup.php" | csrf)
[ -n "$token" ] || fail "setup form has no CSRF token"

# 1.1.6: the wizard asks for the one-time setup code shown to whoever runs the server.
code=$(php bin/setup-code.php --quiet)
echo "$code" | grep -Eq '^[A-Z2-9]{4}-[A-Z2-9]{4}$' || fail "no setup code: $code"
curl -s -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" --data-urlencode "setup_code=WRNG-CODE" \
  --data-urlencode "station_name=CI" --data-urlencode "station_lat=51.9225" --data-urlencode "station_lon=4.4792" \
  --data-urlencode "timezone=Europe/Amsterdam" --data-urlencode "lang=en" \
  --data-urlencode "password=ci7" --data-urlencode "password2=ci7" "$BASE/setup.php" | grep -q "Wrong setup code" || fail "wrong setup code accepted"

out=$(curl -s -c "$JAR" -b "$JAR" \
  --data-urlencode "csrf=$token" --data-urlencode "setup_code=$(echo "$code" | tr '[:upper:]' '[:lower:]' | tr -d '-')" --data-urlencode "station_name=CI" \
  --data-urlencode "station_lat=51.9225" --data-urlencode "station_lon=4.4792" \
  --data-urlencode "timezone=Europe/Amsterdam" --data-urlencode "lang=en" \
  --data-urlencode "password=ci7" --data-urlencode "password2=ci7" \
  "$BASE/setup.php")
echo "$out" | grep -q "Setup complete" || fail "setup wizard did not complete"
ingest=$(echo "$out" | grep -o '<pre class="cmd">[^<]*' | head -1 | sed 's/<pre class="cmd">//')
[ -n "$ingest" ] || fail "no ingestion token shown"

rm -f "$JAR"
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=login \
  --data-urlencode "password=ci7" "$BASE/admin.php"
curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | grep -q 'value="logout"' || fail "admin login failed"

# 1.1.5: the admin password has no minimum length (setup above used 3 characters), but cannot be empty.
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
curl -s -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=password --data-urlencode "current=ci7" \
  --data-urlencode "new=" --data-urlencode "new2=" "$BASE/admin.php" | grep -q 'Choose an admin password' || fail "empty admin password accepted"
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
curl -s -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=password --data-urlencode "current=ci7" \
  --data-urlencode "new=z" --data-urlencode "new2=z" "$BASE/admin.php" | grep -q 'Password changed' || fail "short admin password refused"

res=$(printf '{"msgs":[{"mmsi":244030470,"type":1,"lat":51.95,"lon":4.2,"speed":7}]}' | gzip -c |
  curl -s -u "aisseastats:${ingest}" -H "Content-Encoding: gzip" --data-binary @- "$BASE/ingest.php")
echo "$res" | grep -q '"ok":true' || fail "ingestion rejected: $res"

code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/api.php?q=summary")
[ "$code" = "200" ] || fail "api summary returned $code"

# Declared destinations "FR SML" and "FRSML" are merged into one row, and its vessel list has both.
res=$(printf '{"msgs":[{"mmsi":227000101,"type":5,"shipname":"ALPHA","destination":"FR SML"},{"mmsi":227000102,"type":5,"shipname":"BRAVO","destination":"FRSML"}]}' |
  curl -s -u "aisseastats:${ingest}" --data-binary @- "$BASE/ingest.php")
echo "$res" | grep -q '"ok":true' || fail "ingestion of static messages rejected: $res"
curl -s "$BASE/api.php?q=routes&days=30" | grep -q '"dkey":"FRSML","vessels":2,"destination":"FRSML"' || fail "destinations not merged"
curl -s "$BASE/api.php?q=list&by=dest&value=FRSML&days=30" | grep -o '"mmsi":22700010[12]' | sort -u | wc -l | grep -q 2 || fail "destination list incomplete"
curl -s "$BASE/api.php?q=list&by=flag&value=FR&days=30" | grep -q '"mmsi":227000101' || fail "flag list missing vessel"

# Destination dictionary saved from the admin; meaningless destinations are "unknown".
res=$(printf '{"msgs":[{"mmsi":227000103,"type":5,"shipname":"CHARLIE","destination":"SAINT-MALO"},{"mmsi":227000104,"type":5,"shipname":"DELTA","destination":"0"}]}' |
  curl -s -u "aisseastats:${ingest}" --data-binary @- "$BASE/ingest.php")
echo "$res" | grep -q '"ok":true' || fail "ingestion of destinations rejected: $res"
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=dest_aliases \
  --data-urlencode "dest_from[]=Saint-Malo, ST-MALO" --data-urlencode "dest_to[]=FRSML" \
  --data-urlencode "dest_from[]=" --data-urlencode "dest_to[]=" "$BASE/admin.php"
curl -s "$BASE/api.php?q=routes&days=30" | grep -q '"dkey":"FRSML","vessels":3' || fail "destination dictionary not applied"
curl -s "$BASE/api.php?q=list&by=dest&value=%3F&days=30" | grep -q '"mmsi":227000104' || fail "unknown destination list missing vessel"

# Click on a bar of the vessel chart: vessels of one hour, one day, one month.
hour=$(( $(date +%s) / 3600 * 3600 ))
curl -s "$BASE/api.php?q=list&by=hour&t=${hour}" | grep -q '"mmsi":244030470' || fail "hour list missing vessel"
day=$(TZ=Europe/Amsterdam date +%F)
curl -s "$BASE/api.php?q=list&by=day&value=${day}" | grep -q '"mmsi":244030470' || fail "day list missing vessel"
curl -s "$BASE/api.php?q=list&by=month&value=$(echo "$day" | cut -c1-7)" | grep -q '"mmsi":244030470' || fail "month list missing vessel"
code=$(curl -s -o /dev/null -w '%{http_code}' "$BASE/api.php?q=list&by=hour&t=123")
[ "$code" = "400" ] || fail "bad hour accepted ($code)"

# Admin photo upload, then served by photo.php and preferred by the photo look-up.
PNG=$(mktemp)
echo "iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAFklEQVR4nGOQi1pFEmIY1TCqYfhqAAChBSIQbP1etQAAAABJRU5ErkJggg==" | base64 -d > "$PNG"
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
curl -s -o /dev/null -c "$JAR" -b "$JAR" -F "csrf=$token" -F action=photo_upload -F photo_mmsi=227000101 \
  -F "photo=@${PNG};type=image/png" -F "photo_credit=CI test" "$BASE/admin.php"
rm -f "$PNG"
ctype=$(curl -s -o /dev/null -w '%{content_type}' "$BASE/photo.php?mmsi=227000101")
[ "$ctype" = "image/png" ] || fail "uploaded photo not served ($ctype)"
curl -s "$BASE/api.php?q=photo&mmsi=227000101" | grep -q '"source":"local"' || fail "local photo not used"

# Alerts: saved from the admin, "Send a test" through a webhook (this server's health page).
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
out=$(curl -s -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=alerts -d alert_enabled=1 -d alert_after_min=30 \
  --data-urlencode "webhook_url=$BASE/health.php" -d test=1 "$BASE/admin.php")
echo "$out" | grep -q "test message sent" || fail "alert test through webhook failed"
out=$(curl -s -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=alerts --data-urlencode "webhook_url=javascript:x" "$BASE/admin.php")
echo "$out" | grep -q "Invalid alert setting" || fail "invalid webhook URL accepted"
curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | grep -q 'Data (tables)' || fail "database size tile missing"

# Vessel chart: 90 days means 90 daily bars, even for a new station.
curl -s "$BASE/api.php?q=counts&period=day&days=90" | grep -o '"t":"' | wc -l | grep -qx 90 || fail "90-day chart does not have 90 bars"
curl -s "$BASE/api.php?q=counts&period=day&days=30" | grep -q '"trend":' || fail "vessel chart without its trend (1.3.3)"

# Debug capture from the admin, then download.
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=debug_start -d debug_mmsi=227000101 -d debug_hours=1 "$BASE/admin.php"
printf '{"msgs":[{"mmsi":227000101,"type":5,"shipname":"ALPHA","destination":"FRSML"}]}' |
  curl -s -o /dev/null -u "aisseastats:${ingest}" --data-binary @- "$BASE/ingest.php"
curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php?debug_export=1" | grep -q '"shipname":"ALPHA"' || fail "debug capture missing message"
admin=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php")
echo "$admin" | grep -q 'Capture running until' || fail "debug capture not shown as running"
log=$(echo "$admin" | grep -o 'debug_log=capture_[0-9_]*\.jsonl' | head -1 | cut -d= -f2)
[ -n "$log" ] || fail "debug capture file not listed"
curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php?debug_log=$log" | grep -q '"shipname":"ALPHA"' || fail "debug capture file missing message"
code=$(curl -s -o /dev/null -w '%{http_code}' -c "$JAR" -b "$JAR" "$BASE/admin.php?debug_log=..%2F..%2Fsrc%2Fbootstrap.php")
[ "$code" = "404" ] || fail "debug log download accepts a path ($code)"

# 1.1.0 statistics: distance bands, propagation, furthest vessels, regulars, busiest hours, reception.
for q in "counts&period=hour&days=2:bands" "counts&period=day&days=30:events" "counts&period=month&days=365&months=12:bands" \
         "polar&days=30:furthest" "regulars&days=30:rows" "heatmap&days=30:cells" "uptime&days=30:strip"; do
  url=${q%%:*}; key=${q##*:}
  curl -s "$BASE/api.php?q=$url" | grep -q "\"$key\":" || fail "api $url has no $key"
done
curl -s "$BASE/" | grep -q 'id="regulars-table"' || fail "regulars card missing"

# 1.1.1: range records carry their vessel and time; a bar's vessel list carries each vessel's distance band.
curl -s "$BASE/api.php?q=polar&days=30" | grep -q '"all_rec":\[.*"mmsi":244030470.*"ts":[0-9]' || fail "range record without vessel or time"
curl -s "$BASE/api.php?q=list&by=day&value=${day}" | grep -q '"band":[0-3].*"bands":\[' || fail "day list without distance bands"
curl -s "$BASE/api.php?q=list&by=flag&value=FR&days=30" | grep -q '"bands":' && fail "flag list has distance bands"

# 1.1.2: Top vessels and Regulars by page; a bar's vessel list sorted by distance and limited to one band.
curl -s "$BASE/api.php?q=top&by=passages&days=30&limit=20&page=0" | grep -q '"total":[0-9].*"page":0,"limit":20' || fail "top without paging"
curl -s "$BASE/api.php?q=regulars&days=30&limit=50" | grep -q '"limit":50' || fail "regulars without paging"
curl -s "$BASE/api.php?q=list&by=day&value=${day}&sort=dist&band=0" | grep -q '"sort":"dist","band":0' || fail "day list without sort or band"
curl -s "$BASE/api.php?q=list&by=day&value=${day}&band=2" | grep -q '"mmsi":244030470' && fail "band filter lets other bands through"

# 1.1.3: traffic density, filled by the worker hour after hour.
php -r 'require "src/bootstrap.php"; (new AISSeaStats\Worker())->rollupTraffic(time() + 7200);'
curl -s "$BASE/api.php?q=density&days=30" | grep -q '"cells":\[\[[0-9.-]*,[0-9.-]*,[1-9]' || fail "density map without cells"
curl -s "$BASE/api.php?q=density&days=30" | grep -q '"computed_until":[0-9]' || fail "density without progress"
curl -s "$BASE/" | grep -q 'id="density-map"' || fail "density card missing"

# 1.1.6 security fixes.
php bin/setup-code.php | grep -q "already completed" || fail "setup code still offered after setup"
logs=$(php -r 'require "src/bootstrap.php"; echo AISSeaStats\Db::value("SELECT COUNT(*) FROM ingest_log");')
code=$(curl -s -o /dev/null -w '%{http_code}' -u "aisseastats:wrong" -H 'Content-Type: application/json' -d '{"msgs":[]}' "$BASE/ingest.php")
[ "$code" = "401" ] || fail "wrong ingest token returned $code"
[ "$(php -r 'require "src/bootstrap.php"; echo AISSeaStats\Db::value("SELECT COUNT(*) FROM ingest_log");')" = "$logs" ] || fail "refused ingest post logged as a batch"
curl -s "$BASE/api.php?q=summary" | grep -q '"last_batch"' && fail "summary still shows the last batch"
curl -s "$BASE/api.php?q=photo&mmsi=987654321" | grep -q '"photo":null' || fail "photo for an unknown vessel"
[ "$(php -r 'require "src/bootstrap.php"; echo AISSeaStats\Db::value("SELECT COUNT(*) FROM photo_lookup WHERE k LIKE ?", ["%987654321%"]);')" = "0" ] || fail "photo looked up for an unknown vessel"
# Ten wrong passwords lock the login, even for the right one; reset-admin lifts it.
rm -f "$JAR"
for _ in 1 2 3 4 5 6 7 8 9 10; do
  token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
  curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=login --data-urlencode "password=bad" "$BASE/admin.php"
done
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
curl -s -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=login --data-urlencode "password=z" "$BASE/admin.php" | grep -q "Too many failed attempts" || fail "login not locked after 10 failures"
newpass=$(php bin/reset-admin.php | sed -n 's/^New admin password: //p')
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=login --data-urlencode "password=$newpass" "$BASE/admin.php"
curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | grep -q 'value="logout"' || fail "reset-admin did not lift the lockout"
# The public page gives anonymous visitors no session cookie.
curl -s -D - -o /dev/null "$BASE/" | grep -qi '^set-cookie: aisseastats' && fail "anonymous visitor got a session"

# 1.3.0: station health and passage explorer endpoints; the receiver card refuses a non-web address.
curl -s "$BASE/api.php?q=health&days=30" | grep -q '"hours":\[' || fail "health endpoint"
curl -s "$BASE/api.php?q=passages&days=30&sort=longest" | grep -q '"total":' || fail "passages endpoint"
[ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/api.php?q=passage&id=999999999")" = "404" ] || fail "unknown passage not 404"
curl -s "$BASE/" | grep -q 'id="tab-health"' || fail "health tab missing"
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
curl -s -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=receiver --data-urlencode "rx_url=file:///etc/passwd" "$BASE/admin.php" \
  | grep -q 'Invalid receiver setting: AIS-catcher web address' || fail "receiver address not checked"

# 1.3.1: bigger passage pages; admin pages keep their security headers; a language code saved before 1.3.1 still works.
curl -s "$BASE/api.php?q=passages&days=30&limit=2000" | grep -q '"limit":2000' || fail "passage page size"
curl -s -D - -o /dev/null -b "$JAR" "$BASE/admin.php" | grep -qi '^content-security-policy:' || fail "admin page without its security headers"
curl -s -b "$JAR" "$BASE/admin.php?analyse=1" | grep -q 'id="cleanup-dialog"' || fail "data analysis dialog (1.3.4)"
curl -s -b "$JAR" "$BASE/admin.php" | grep -q 'id="excluded"' || fail "excluded MMSIs card (1.3.4)"
curl -s "$BASE/?lang=fr" | grep -q '<html lang="fr-FR"' || fail "old language code not understood"
curl -s -D - -o /dev/null "$BASE/?lang=nl-NL" | grep -qi '^set-cookie:' && fail "language choice set a cookie"

# 1.2.2: exports. Vessels, daily statistics and range are public; passages and tracks need the admin session.
curl -s "$BASE/export.php?what=vessels&days=30" | head -1 | grep -q 'mmsi,name,callsign' || fail "vessels CSV export"
curl -s "$BASE/export.php?what=vessels&format=json&days=30" | grep -q '"rows":\[{"mmsi":' || fail "vessels JSON export"
curl -s "$BASE/export.php?what=daily&days=30" | head -1 | grep -q 'day,vessels,new_vessels' || fail "daily CSV export"
curl -s "$BASE/export.php?what=range&days=30" | grep -q '"type":"FeatureCollection".*"Polygon"' || fail "range GeoJSON export"
[ "$(curl -s -o /dev/null -w '%{http_code}' "$BASE/export.php?what=tracks")" = "403" ] || fail "tracks export not reserved to the admin"
curl -s -c "$JAR" -b "$JAR" "$BASE/export.php?what=tracks&days=30" | grep -q '"type":"MultiLineString"' || fail "tracks GeoJSON export"
curl -s -c "$JAR" -b "$JAR" "$BASE/export.php?what=passages&days=30" | head -1 | grep -q 'mmsi,name,start,end' || fail "passages CSV export"
curl -s "$BASE/" | grep -q 'data-export="vessels"' || fail "export links missing"

# 1.2.2: the admin page shows what was left out of the batches; "Erase data" empties every collected table.
res=$(printf '{"msgs":[{"mmsi":0,"type":1},{"mmsi":227000102,"type":1,"lat":51.95,"lon":4.2}]}' |
  curl -s -u "aisseastats:${ingest}" --data-binary @- "$BASE/ingest.php")
echo "$res" | grep -q '"accepted":1,.*"rejected":{"mmsi":1}' || fail "bad message not rejected on its own: $res"
curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | grep -q 'Left out in the last hour' || fail "rejected messages not shown"
token=$(curl -s -c "$JAR" -b "$JAR" "$BASE/admin.php" | csrf)
curl -s -c "$JAR" -b "$JAR" --data-urlencode "csrf=$token" -d action=reset_data -d confirm=RESET "$BASE/admin.php" | grep -q "All collected data has been deleted" || fail "reset not confirmed"
# shellcheck disable=SC2016 # PHP code
left=$(php -r 'require "src/bootstrap.php"; $n = 0; foreach (AISSeaStats\DataReset::COLLECTED as $t) { $n += (int) AISSeaStats\Db::value("SELECT COUNT(*) FROM $t"); } echo $n, ",", (int) AISSeaStats\Db::value("SELECT COUNT(*) FROM vessel_photo");')
[ "$left" = "0,1" ] || fail "reset left data behind or removed photos ($left)"

echo "smoke test passed"
