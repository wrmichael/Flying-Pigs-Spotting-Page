#!/bin/bash
# HTTP end-to-end test: copies the app to a temp dir, seeds a
# one-member roster, serves it with PHP's built-in server, and
# drives login -> spot -> api -> QRT with curl. External spots
# disabled here (fixture-tested in run-tests.php); cluster
# relay left disabled (mock-tested in run-tests.php).
set -u
PHP_BIN="${PHP_BIN:-php}"
SRC="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d /tmp/fpspot-http.XXXXXX)"
PORT=18099
PASS=0; FAIL=0
check() { if [ "$2" = "1" ]; then PASS=$((PASS+1)); echo "ok - $1";
          else FAIL=$((FAIL+1)); echo "FAIL - $1"; fi; }
cp -r "$SRC" "$TMP/spot"
cat > "$TMP/spot/config.local.php" <<EOF
<?php
define('FPSPOT_WAS_DB_PATH', '');
define('FPSPOT_DB_PATH', '$TMP/spot.sqlite');
define('FPSPOT_EXTERNAL_ENABLED', false);
EOF
printf 'fpn,callsign,firstname,state,is_sk,is_admin\n4286,AC9HP,Wayne,IN,0,1\n' \
  > "$TMP/spot/members.csv"
"$PHP_BIN" "$TMP/spot/install.php" >/dev/null
"$PHP_BIN" -S 127.0.0.1:$PORT -t "$TMP/spot" >/dev/null 2>&1 &
SRV=$!
trap 'kill $SRV 2>/dev/null; rm -rf "$TMP"' EXIT
sleep 1
JAR="$TMP/cookies.txt"
csrf() { grep -o 'name="csrf" value="[a-f0-9]*"' "$1" | head -1 | sed 's/.*value="//;s/"//'; }

curl -s -c "$JAR" "http://127.0.0.1:$PORT/index.php" > "$TMP/page.html"
grep -q 'Piggies in the Sty' "$TMP/page.html"; check "page shows Sty table" $((1-$?))
grep -q 'Piggies in the Wild' "$TMP/page.html"; check "page shows Wild table" $((1-$?))
grep -q 'HamQTH' "$TMP/page.html"; check "HamQTH credit present" $((1-$?))
grep -q 'PSKReporter' "$TMP/page.html"; check "PSK Reporter credit present" $((1-$?))
grep -q 'id="mode-chips"' "$TMP/page.html"; check "mode filter chips present" $((1-$?))
grep -q 'FT8 / Digi' "$TMP/page.html"; check "FT8/Digi chip present" $((1-$?))
grep -q 'id="spot-search"' "$TMP/page.html"; check "table search box present" $((1-$?))
grep -q 'assets/table-search.js' "$TMP/page.html"; check "table search script loaded" $((1-$?))
grep -q 'id="splash"' "$TMP/page.html"; check "splash screen present" $((1-$?))
grep -q 'Got it - show me the piggies' "$TMP/page.html"; check "splash dismiss button" $((1-$?))
grep -q 'id="splash-open"' "$TMP/page.html"; check "About button reopens splash" $((1-$?))
# Login/spot panel must come before the tables
python3 - "$TMP/page.html" <<'PY'
import sys
html = open(sys.argv[1]).read()
sys.exit(0 if html.index('Spot yourself') < html.index('Piggies in the Sty') else 1)
PY
check "login/spot panel above tables" $((1-$?))
TOKEN=$(csrf "$TMP/page.html")

# Spot without login must be refused
curl -s -b "$JAR" -c "$JAR" -d "csrf=$TOKEN&action=spot&freq_khz=7030&mode=CW&duration_min=30" \
  "http://127.0.0.1:$PORT/index.php" > "$TMP/nologin.html"
grep -q 'Log in first' "$TMP/nologin.html"; check "auth gate on spot" $((1-$?))

# Bad CSRF refused
curl -s -b "$JAR" -d "csrf=deadbeef&action=login&callsign=AC9HP&fp=4286" \
  "http://127.0.0.1:$PORT/index.php" > "$TMP/badcsrf.html"
grep -q 'form expired' "$TMP/badcsrf.html"; check "CSRF enforced" $((1-$?))

# Login (standalone callsign + FP#)
curl -s -b "$JAR" -c "$JAR" -d "csrf=$TOKEN&action=login&callsign=AC9HP&fp=-4286" \
  "http://127.0.0.1:$PORT/index.php" > "$TMP/login.html"
grep -q 'Spot yourself, AC9HP' "$TMP/login.html"; check "login works (negative FP input, positive CSV seed)" $((1-$?))
grep -q 'FP -4286' "$TMP/login.html"; check "badge shows FP -4286" $((1-$?))
TOKEN=$(csrf "$TMP/login.html")

# Spot
curl -s -b "$JAR" -c "$JAR" \
  -d "csrf=$TOKEN&action=spot&freq_khz=7030&mode=CW&power_w=5&comment=CQ+FP&duration_min=30" \
  "http://127.0.0.1:$PORT/index.php" > "$TMP/spot.html"
grep -q 'You are on the list on 7030 kHz' "$TMP/spot.html"; check "spot accepted" $((1-$?))
grep -q 'cluster relay is not switched on' "$TMP/spot.html"; check "relay disabled message" $((1-$?))

# API lists it in Sty, Wild present but empty/disabled
curl -s "http://127.0.0.1:$PORT/api.php" > "$TMP/api.json"
grep -q '"sty_count":1' "$TMP/api.json"; check "api sty_count 1" $((1-$?))
grep -q '"callsign":"AC9HP"' "$TMP/api.json"; check "api lists AC9HP" $((1-$?))
grep -q '"fpn":-4286' "$TMP/api.json"; check "api fpn negative" $((1-$?))
grep -q '"wild_count":0' "$TMP/api.json"; check "api wild_count 0" $((1-$?))

# Admin page (AC9HP is_admin in seed)
curl -s -b "$JAR" "http://127.0.0.1:$PORT/admin.php" > "$TMP/admin.html"
grep -q 'Cluster relay log' "$TMP/admin.html"; check "admin page loads" $((1-$?))
grep -q 'FP -4286' "$TMP/admin.html"; check "admin badge FP -4286" $((1-$?))
grep -q 'PSK Reporter FT8/FT4 sweep' "$TMP/admin.html"; check "admin shows PSK feed status" $((1-$?))

# QRT
TOKEN=$(csrf "$TMP/spot.html")
curl -s -b "$JAR" -c "$JAR" -d "csrf=$TOKEN&action=qrt" \
  "http://127.0.0.1:$PORT/index.php" > "$TMP/qrt.html"
grep -q 'QRT noted' "$TMP/qrt.html"; check "QRT works" $((1-$?))
curl -s "http://127.0.0.1:$PORT/api.php" > "$TMP/api2.json"
grep -q '"sty_count":0' "$TMP/api2.json"; check "api empty after QRT" $((1-$?))

echo ""
echo "$PASS passed, $FAIL failed"
[ "$FAIL" = "0" ]
