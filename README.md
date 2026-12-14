# Flying Pigs Spotting Page

Who's on the air right now, for the Flying Pigs International QRP Club
(W8PIG). A member spots themselves — frequency, mode, power, a short
comment, and how long they'll be there (5, 10, 15, 30, or 60 minutes) —
and appears on a public, auto-refreshing list until the time runs out,
they QSY by spotting again, or they hit **QRT**. The spot is also
relayed to the DX cluster network, so it shows up on DXWatch, DX Summit,
HamQTH, and every other cluster-fed site.

**FP numbers are negative** (e.g. FP -4286) everywhere on this page:
both tables, badges, admin, the JSON API, the session, `spots` /
`external_spots` storage, and the cluster/DX Summit comment
(`FP -4286 QRP ...`). Javelina and the club station are 0 (badge, no
number). Inputs accept either sign (4286 or -4286) and are converted;
search matches 4286 / -4286 / fp4286 / fp-4286. Roster rows may carry
either sign (live roster negative, standalone CSV positive) and are
matched by magnitude; the shared awards roster itself is never
rewritten. Legacy positive spot rows are flipped on first load.

Part of the same family as the club chat (`/chat/`) and WAS/DX awards
(`/awards/`): PHP 7.4 + SQLite, one shared login, no framework, no
build step. Installs as `fpqrp.org/spot/`.

## How it works

- **Two public tables, no login to view.**
  - **Piggies in the Sty** — members who spotted themselves here:
    callsign, FP number (or Javelina badge), first name, state,
    frequency, band, mode, power, comment, spotted time (UTC), and
    minutes remaining.
  - **Piggies in the Wild** — Flying Pigs spotted *elsewhere* in the
    last 30 minutes (configurable): DX cluster spots, RBN skimmer
    reports, and FT8/FT4 reception reports (PSK Reporter) matched
    against the club roster, with Cluster/RBN/PSK badges, spotter
    or best skimmer + SNR (PSK: "heard by N, best -7 dB"), and age.
    A member can appear in both tables — self-spotted *and* heard
    by the skimmers.
  Band and mode filter chips (All / CW / SSB / FT8-Digi) filter
  both tables and are remembered in localStorage; the lists poll
  every 30 seconds. A search box above the chips filters both
  tables live as you type, matching every displayed field —
  callsign, FP# (57, -57, fp57 and fp-57 all work), partial name,
  state/country, frequency (kHz or MHz), band, mode, comment,
  source/spotter detail; multi-word queries require every term.
  The search query is deliberately not persisted, so a stale
  search never hides piggies on the next visit. Compact header with the club logo
  (`assets/flying-pigs-logo.svg`, also the favicon; larger on the
  splash) — real estate belongs to the tables.
- **Login to spot.** Same account as awards/chat (shared `FPSESSION`
  cookie + shared `was.sqlite`). Javelina (non-member) chat accounts
  can spot too, shown with a Javelina badge and no FP number.
- **One active spot per member.** Spotting again updates frequency /
  mode / comment and resets the expiry — that's the QSY path. **QRT**
  removes you immediately. Expired spots leave the list automatically;
  rows are kept 30 days for the admin history, then pruned.
- **Admin view** (`admin.php`, existing club admins): active spots,
  remove-a-spot, cluster relay log, recent history.

## Inbound spots (Piggies in the Wild)

External data comes from the **HamQTH API v2** — no login or API key.
*Data provided by HamQTH.com* (credited on the page).

- Cluster: `GET https://www.hamqth.com/api/v2/spots?limit=200`
- RBN: `GET https://www.hamqth.com/api/v2/rbn?maxAge=1800`

Both are fetched broad and filtered server-side against the living
roster (Silent Keys excluded; portable forms like `AC9HP/P`,
`AC9HP/QRP`, `W1/AC9HP` match; W8PIG is included as club station) —
the API's `calls=` filter caps at 30 callsigns, far fewer than the
roster. Matched spots accumulate in SQLite, because the cluster's
newest-200 window can cover only minutes during a contest.

Refresh is lazy: when the list is requested and the cache is older
than `FPSPOT_EXTERNAL_REFRESH_SECONDS` (default 60, never under 15 —
HamQTH asks for no more often than every 15 seconds). Fetch failures
serve the stale cache with its "last updated" time. For continuous
accumulation even when nobody has the page open, run the CLI poller
from hosting cron every minute:

```
* * * * * /usr/bin/php /home/you/public_html/spot/poll.php
```

`poll.php` refuses to run over the web. Config flags:
`FPSPOT_EXTERNAL_ENABLED`, `FPSPOT_EXTERNAL_CLUSTER`,
`FPSPOT_EXTERNAL_RBN`, `FPSPOT_EXTERNAL_REFRESH_SECONDS`,
`FPSPOT_EXTERNAL_WINDOW_MIN` (display window, default 30).
Cluster + RBN rows for the same member within ~1 kHz merge into one
Wild row with both badges.

### PSK Reporter (FT8/FT4 piggies)

FT8/FT4 piggies rarely get cluster-spotted and the HamQTH RBN feed
is CW/RTTY/PSK, so the Wild table also sweeps **PSK Reporter**
reception reports. Their retrieval API is built around one
callsign at a time, so instead of querying a 5,000+ roster the
sweep queries by frequency range + mode across the FT8/FT4
watering holes (80/40/30/20/17/15/12/10 m, dial + ~3 kHz passband,
`flowStartSeconds=-1800`, `rronly=1`, `noactive=1`) and filters
senders against the living roster server-side, exactly like
HamQTH. Reports aggregate to one row per member+band+mode:
distinct receiver count, best SNR and who reported it, latest
time/frequency. Digital rows merge across the ~3 kHz watering
hole (a PSK report's frequency includes the audio offset), and a
specific mode (FT8) beats a generic cluster mode (FT8/FT4).

- **Cadence:** PSK Reporter asks users to retrieve no more often
  than once every five minutes. That 5-minute floor is enforced
  in code regardless of `FPSPOT_PSK_REFRESH_SECONDS`, and applies
  to the cron poller too. The sweep is also bounded
  (`FPSPOT_PSK_MAX_QUERIES`, `FPSPOT_PSK_TIME_BUDGET_SECONDS`)
  with rotating segment order, so a slow feed can't hang the
  page and every segment still gets covered over successive
  sweeps. Failures serve stale rows and record the error.
- **Ships enabled** (`FPSPOT_PSK_ENABLED`), like the HamQTH
  sources: it is a read-only GET, fail-soft, and `admin.php`
  shows the last sweep status ("ok: N piggies from M segments"
  or the error). Set `FPSPOT_PSK_ENABLED` to `false` in
  `config.local.php` as the kill switch if the live feed ever
  misbehaves. Optionally set `FPSPOT_PSK_APPCONTACT` (in
  `config.local.php` only — never commit an address) so PSK
  Reporter can reach the club if our queries ever cause trouble.
- **First-install check:** the live PSK Reporter response shape
  could not be smoke-tested from the build sandbox (no outbound
  network), so after installing, confirm PSK-badged FT8 rows
  appear in the Wild table when piggies are on FT8, and check
  the feed status on `admin.php`. Parsing is defensive
  (quoted/unquoted attributes, missing optional fields).
- A targeted per-callsign PSK check ("is this needed piggie on
  FT8 right now?") is a possible future addition; the sweep
  covers the common case without per-member queries.

## Cluster relay

When a member spots (or QSYs), the server relays **one** spot to
the DX cluster network — by telnet to a configured node, via
DX Summit's web-spot endpoint, or via the Spothole API, the
latter two over HTTPS (see the transport sections below):

```
DX 7030.0 AC9HP FP -4286 QRP CW 5W IN CQ FP
```

The spotter shows as the club callsign (**W8PIG**, fixed mode) or
as the member themselves (member mode, a self-spot - see Admin
relay settings below); the spotted station is the member. Posting once to any node propagates
across the whole cluster network — aggregators like DXWatch pick it up
from the network. You do **not** post to each website, and there is no
API key for DXWatch to get.

Safety rails, all deliberate:

- **Ships disabled.** Nothing is sent anywhere until an admin enables
  it on `admin.php` (or in `config.local.php` as the default).
- **Test mode first.** With test mode on, the relay connects and logs
  in but sends **no spot**, and tells the member exactly that. (Some
  nodes accept a `DXTEST` command; many don't, so this app never
  relies on it.)
- **Verified session, not just a connect.** `test_ok`/`sent` require
  recognisable cluster text back from the node (login prompt, welcome
  banner, node prompt…). A silent endpoint, or plain telnet pointed
  at a TLS service, logs `failed` with the reply quoted — never a
  false success. A node error/not-registered reply logs `rejected`.
  Nodes that don't echo spots still count as sent once the session is
  verified; the log detail then says "no echo received".
- **Rate limit:** one cluster relay per member per 10 minutes
  (configurable). The FP page itself updates immediately, always —
  only the cluster copy is held, and the member is told.
  `FPSPOT_CLUSTER_RATE_EXEMPT` (comma-separated callsigns) skips
  this guard; it defaults to `AC9HP` as a debugging aid while the
  relay is being brought up — **remove AC9HP / set it to `''` in
  `config.local.php` once the relay is proven.**
- **TLS nodes:** an `ssl://`/`tls://` host (often port 443, handy
  when hosting blocks telnet ports) connects with SNI for the bare
  hostname. Certificate verification defaults **off**
  (`FPSPOT_CLUSTER_TLS_VERIFY`, set `true` in `config.local.php` to
  enable): many nodes use self-signed certificates and spot data is
  public — the risk is node impersonation, not disclosure. Connect
  failures log the real PHP/OpenSSL error, never a bare `(0)`.
- **Failures are non-fatal.** Short socket timeouts; if the node is
  unreachable the spot still stands on the FP page, the member sees
  that the relay failed, and the detail lands in the admin relay log.
- **Comments are sanitised** (newlines/control characters stripped) at
  save time and again when the cluster command is built, so a comment
  can't inject extra telnet commands.

### Admin relay settings (spot/admin.php) — no file edits needed

Admins manage the relay live on **spot/admin.php → DX cluster relay
settings** (settings panels collapse by clicking their heading;
open/closed is remembered per panel in the browser): enabled
on/off, test mode on/off, **transport**
(Spothole / DX Summit / telnet), the Spothole fields (API key and
cluster password write-only like the node password, home node,
cluster callsign), host (plain, or
`ssl://`/`tls://` prefixed), port, **spotter mode**, fixed callsign,
node password (write-only — blank keeps it, never displayed or
logged), rate-limit minutes, rate-exempt callsigns, TLS verify.
Saved settings live in the `spot_cluster_settings` table in the
shared database and **override** the `FPSPOT_CLUSTER_*` constants;
the config file values remain the fallback/defaults, and
**Reset to config defaults** deletes the saved rows. Pork Hunt /
Flying Pig Chase "Spot 'em" reads the same table (its admin page
shows the effective settings read-only), so one edit covers both.

**Spotter mode:** *fixed* logs in as the club call (W8PIG) for
every spot; *member* logs in as the member spotting — a self-spot
under their own call (Javelina likewise), and in Pork Hunt the
hunter spotting another piggie logs in as themselves. Member mode
exists because some nodes reject club calls while accepting
members (FunkerPortal refused W8PIG as "invalid" on 2026-12-13
but accepted AC9HP). Members are told it is a self-spot, including
the caution that some contests ban self-spotting. The relay log
detail always records the actual login call.

**Test connection** button: tries the host/port/mode currently in
the form — saved or not — connect + log in only, no spot sent, no
rate limit, and shows the node's greeting/rejection verbatim
(sanitised). In member mode it logs in as the admin testing. Use
it to probe candidate nodes/ports quickly.

**Wayne's intended setup (2026-12-13, updated):** transport
**DX Summit**, spotter mode **member**, enabled, test mode on
first (see DX Summit transport below). Telnet was ruled out
that day: hosting blocks 7300/8000 outbound, FunkerPortal
refuses W8PIG, its 443 is nginx, and 8080 nodes refuse. Once
self-spotting via DX Summit is proven on DXWatch, the team can
decide whether to also pursue opening outbound ports / a
club-call node, and clear the AC9HP rate-limit exemption.

### DX Summit transport (HTTPS) — when telnet ports are blocked

Club hosting blocks outbound telnet (7300 and 8000 both
"Network is unreachable" from fpqrp.org, proven 2026-12-13;
the one listed 443 node turned out to be nginx). So the relay
has a second **transport**, chosen in admin relay settings
(or `FPSPOT_CLUSTER_TRANSPORT` in config.local.php as the
default):

- **telnet** — DX cluster node socket, host/port/password/TLS
  fields as above. The fallback if ports ever open.
- **dxsummit** — HTTPS POST of JSON
  `{de_call, dx_call, frequency, info}` to
  `https://www.dxsummit.fi/api/v1/spots` (endpoint verified
  from dxsummit.fi's own JS 2026-12-13; success is
  `{"status":"ok"}`, any other status is quoted in the relay
  log as `rejected`). Web-submitted spots propagate to the
  cluster network with a `-@` spotter suffix, so they show on
  DXWatch and friends. `de_call` follows spotter mode
  (member = self-spot under your own call, fixed = W8PIG);
  `info` is the usual `FP -nnnn QRP mode power state` comment,
  capped ~60 chars. Requests identify the club page in the
  User-Agent. Same enabled/test-mode/rate-limit/exempt gates;
  test mode and Test connection only validate the payload and
  probe reachability with a GET — **no spot is submitted**. HTTPS POSTs (Spothole and DX Summit)
prefer cURL when the host provides it, with an explicit
`Content-Length` either way (stream-wrapper fallback included);
pasted secrets are trimmed on save and use. A Spothole rejection
logs the payload byte count and key names (never values/secrets)
to prove what shape was sent.

**Setup:** spot/admin.php → Transport **DX Summit web spot**,
spotter mode **member**, relay enabled, test mode **on** →
Test connection (expect `test_ok`, endpoint reachable) →
self-spot once (log should say test mode, no spot sent) →
test mode **off** → spot once for real and confirm it on
DXWatch (proves propagation). Then clear the AC9HP
rate-limit exemption.

Caveats: the DX Summit endpoint is **undocumented** — it can
change or start refusing automated posts without notice, in
which case the log will say so honestly and telnet (if ports
open) is the fallback. A short courtesy note to Radio Arcala
(OH8X, who run DX Summit) explaining the club page, member
self-spots and the 1-per-10-minutes rate limit is recommended
before relying on it.

### Spothole transport (HTTPS API, upstream to cluster)

**Spothole** (spothole.app) is a documented API alternative to the
undocumented DX Summit endpoint — verified from its OpenAPI
2026-12-13. Transport **Spothole API (HTTPS, upstream to cluster)**
POSTs JSON to `https://spothole.app/api/v3/spot` with an
`X-API-Key` header: the spot (`dx_call`, `de_call`, `freq` in Hz,
`time` as epoch seconds, `mode` — CW/SSB/FT8/FT4/RTTY pass through,
other digital modes map to `DATA` — the usual
`FP -nnnn QRP mode power state` comment capped ~60 chars, and
`activities: ['QRP']`). `201 OK` is success; 401 (API key/CAPTCHA),
403 (not allowed) and 422 (validation) log `rejected` with the
response quoted; anything else logs `failed`. The relay-log
detail includes the full JSON payload sent (cluster password
redacted; the API key is a header, never in the payload),
truncated at ~500 chars. **Use `/api/v3`, not `/api/v1`** — the
v1 compatibility handler wraps the request body as
`{"spot": body}`, so our nested `{spot, handling}` payload
arrives as `spot.spot` and Spothole reports every required
field missing (422, seen live 2026-12-13). If config.local.php
overrides `FPSPOT_SPOTHOLE_URL` with the old v1 URL, update or
remove that line. Same
enabled/test-mode/rate-limit/exempt gates as the other transports;
test mode and Test connection only `GET /api/v3/options` for
reachability (plus `add_allowed` / provider / activity notes when
parseable) and report API-key and upstream-credential status —
**no spot is submitted**.

**Setup — two credentials, both write-only in admin settings**
(blank keeps the saved value, clear checkbox wipes it, never
displayed or logged; `FPSPOT_SPOTHOLE_*` constants in
config.local.php are the defaults):

1. **API key** — issued by the Spothole server owner (**M0TRT**);
   request one for the club page. Until it is saved, a real relay
   fails honestly with "Spothole API key not configured" and no
   request is made.
2. **Upstream Cluster credentials** — propagation from Spothole to
   the cluster network is *not* automatic: Spothole logs in to a
   **home node** (`host[:port]`, default `spothole.app:7300`) as a
   **cluster callsign** (SSID allowed, e.g. `W8PIG-3`; blank =
   derive the spotter call) with the **cluster password** — the
   password set on that home node for **W8PIG**. The credential
   callsign's base must match the spotter (`de_call`), so upstream
   propagation needs **fixed spotter mode (W8PIG)**. In member
   mode, or with the password missing/mismatched, the spot still
   lands on Spothole but the relay log says "sent to Spothole
   only, no upstream Cluster" — it will not reach DXWatch.

**Bring-up:** transport **Spothole**, spotter mode **fixed
(W8PIG)**, API key + home node + cluster callsign/password saved,
relay enabled, test mode **on** → Test connection (expect
`test_ok`, "API key set", "upstream Cluster credentials set") →
spot once (log: test mode, no spot sent) → test mode **off** →
spot once for real and confirm it on DXWatch (proves upstream
propagation), then clear the AC9HP rate-limit exemption. Keep
**DX Summit as the backup transport** (one admin dropdown away)
if Spothole or its upstream path misbehaves, and telnet remains
the fallback if hosting ever opens the ports.

### Before enabling the relay — checklist for Wayne/Jim

1. **Pick a node** and ask its sysop about posting as **W8PIG** from a
   web server. Many nodes require registration/password for the login
   callsign; some restrict spots from non-local or automated sources.
   Get that permission first — it's the club callsign on every spot.
2. **Check outbound telnet from the hosting.** Shared hosting often
   blocks outbound connections, especially to port 7300. Enable the
   relay in **test mode** (below), spot yourself, and read the result
   on the page / in `admin.php`'s relay log. "Connect failed" with
   everything else correct usually means the host blocks it — ask the
   host, or pick a node listening on an alternate port if offered.
3. **Then turn test mode off** and spot yourself once, for real, and
   confirm it appears on DXWatch / your usual cluster client.
4. Mind etiquette: self-spotting is accepted for QRP/club activity on
   most nodes but frowned on in some contests. The rate limit helps;
   the club may also want a note to members about contest weekends.

## Install

1. Upload the `flying-pigs-spot/` folder to the web root as `spot/`,
   next to `chat/` and `awards/`.
2. Defaults assume the awards database at
   `public_html/fpwas-data/was.sqlite` (shared mode: roster, accounts,
   and spots tables all in one DB, exactly like chat). If yours lives
   elsewhere, create `spot/config.local.php`:

   ```php
   <?php
   define('FPSPOT_WAS_DB_PATH', '/home/youruser/fpwas-data/was.sqlite');
   ```

   For standalone mode (no awards DB), set `FPSPOT_WAS_DB_PATH` to
   `''`; the app uses its own DB outside the folder and members log in
   with callsign + FP number against a roster seeded from a
   `members.csv` you supply (`fpn,callsign,firstname,state,is_sk,is_admin`;
   `fpn` may be positive or negative in the CSV — stored negative).
   The roster CSV is **not** in this repo (member privacy).
3. Visit `spot/install.php` once (creates the spots tables; seeds the
   roster in standalone mode), then **delete `install.php`**.
4. Check the page: public list loads, login works with an awards/chat
   password, a test spot appears and expires/QRTs.

### Enabling the cluster relay

In `spot/config.local.php` (never committed — it's in `.gitignore`):

```php
<?php
define('FPSPOT_CLUSTER_ENABLED', true);
define('FPSPOT_CLUSTER_HOST', 'your.node.example');
define('FPSPOT_CLUSTER_PORT', 7300);
// TLS-wrapped node (common on port 443, useful when the hosting
// blocks telnet ports): prefix the host, e.g.
// define('FPSPOT_CLUSTER_HOST', 'ssl://your.node.example');
// define('FPSPOT_CLUSTER_PORT', 443);
define('FPSPOT_CLUSTER_CALL', 'W8PIG');
define('FPSPOT_CLUSTER_PASSWORD', '');   // only if the node requires one
define('FPSPOT_CLUSTER_TEST_MODE', true); // login-only until verified
```

Spot yourself, confirm "cluster session verified" on the page and
`test_ok` in the admin relay log, then set `FPSPOT_CLUSTER_TEST_MODE`
to `false`.

## Configuration reference (`config.php`)

Durations offered and default, history retention, poll interval, admin
list (same pairs as awards; roster admin flag also counts), database
paths, awards/chat URLs, and all cluster settings (host, port, login
call, password, enabled, test mode, minimum relay interval, timeouts).
Anything server-specific belongs in `config.local.php`, which is loaded
first and wins.

## Privacy & abuse

Only callsign, FP number, first name, and state are ever displayed —
the same public set as the game and chat. No emails, passwords, or
roster data leave the server. Spotting requires login; forms carry
CSRF tokens; frequency must be inside a listed amateur band
(160m–2m); comments are length-capped and sanitised; Silent Key
callsigns cannot log in.

## Tests

```
php tests/run-tests.php
```

CLI suite against a temp standalone DB and a **local mock cluster
node** (`tests/mock-cluster.php`) — it never connects to a real node.
Covers band derivation/validation, durations, expiry filtering, QSY
update, QRT, Javelina spots, comment/telnet-injection sanitisation,
cluster command formatting, DX Summit + Spothole relay
(mock HTTP: payload/headers, upstream vs Spothole-only, missing
key, 401/500, GET-only test), relay success / rate-limit / refused /
hanging-node paths, CSRF, the standalone login gate (including
Silent Key refusal), HamQTH cluster/RBN parsing + merge, and the
PSK Reporter sweep (fixture XML parse, roster/SK filtering,
receiver-count/best-SNR aggregation, 5-minute floor,
stale-on-failure, PSK+cluster digital merge). Mode-chip
classification and table search are unit-tested under node:
`node tests/filter-test.js` and `node tests/search-test.js`.
HTTP end-to-end:
`PHP_BIN=php bash tests/http-test.sh`.

## Files

```
index.php        Sty + Wild tables, login, spot/QSY/QRT forms
api.php          JSON Sty + Wild lists (polled)
admin.php        admin spots + relay log
config.php       configuration (config.local.php overrides, unshipped)
db.php           database, session/SSO, spot logic
cluster.php      DX cluster relay: telnet + DX Summit + Spothole
external.php     HamQTH cluster/RBN + PSK Reporter inbound (Wild)
poll.php         optional cron poller for inbound accumulation
install.php      one-time setup - DELETE after running
assets/          spot.css, spot.js, mode-filter.js, table-search.js,
                 flying-pigs-logo.svg
tests/           run-tests.php, http-test.sh, filter-test.js,
                 search-test.js, mock-cluster.php
```

73, and see you on the list — W8PIG

## Discord webhook relay

Sty self-spots can also post to a Discord channel. In Discord:
channel Settings → Integrations → Webhooks → New Webhook, copy
the URL, then paste it on **spot/admin.php → DX cluster relay
settings → Discord webhook relay** and tick enable. Events:
new spots only, new + QSY (default), or new + QSY + QRT.
Hunt/chase "Spot 'em" posts the same format using the same
settings. The webhook URL is a secret: write-only in admin,
never displayed or logged; mentions are disabled
(`allowed_mentions: parse []`) so comments can't ping
@everyone. Independent of the cluster relay. Identical
messages are deduped for 60 seconds; results land in the
relay log as `discord_sent` / `discord_failed`.
