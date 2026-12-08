# phplog

A small, consent-aware visitor logger written in modern PHP (8.1+). This is a
ground-up rewrite of the original "basic PHP datalogger": same idea, but with
validation, rate limiting, structured logging, atomic storage, caching, an
admin viewer and a clear privacy gate.

> **Read this first — privacy and responsible use**
>
> This project records personal data: IP address, coarse IP geolocation,
> browser/device characteristics, passive hardware/display capabilities and
> screen details. That is regulated in many places (GDPR/UK GDPR, CCPA/CPRA,
> etc.) and may also violate the terms of platforms you integrate with (for
> example Discord).
>
> - Only log visitors on properties you own or operate.
> - Tell people what you collect and why, and obtain consent where required.
> - Never use this to identify, track, deanonymise or harass anyone.
>
> The original code sent a second message that pinged a user ID taken from a
> `?ref=` URL parameter. That separate ping message has been **removed**.
>
> A `?ref=<id>` value is still rendered as a mention in the embed, but the
> payload sets `allowed_mentions.parse = []`, so the mention is displayed
> **without notifying anyone**. Set `DISCORD_MENTION_REFERRER=false` to render
> the raw value as plain text instead.

---

## What changed

| Area | Before | After |
| --- | --- | --- |
| Storage | `user_data.json` array in the web root, read-modify-write | Append-only NDJSON in `storage/`, `flock` locking, size rotation |
| PII exposure | Data file publicly downloadable | `storage/` denied by `.htaccess`; `STORAGE_PATH` can live outside the web root |
| Webhook secret | Hardcoded in source | `DISCORD_WEBHOOK_URL` env var |
| Input | Trusted any JSON | JSON-only, size-capped, method/origin-checked, field whitelist, length caps |
| Spam | None | Per-IP sliding-window rate limiting with `429` + `Retry-After` |
| Geolocation | `http://ip-api.com` (plain HTTP) | HTTPS providers (`ipwho.is` default, `ipapi.co` optional), cached, timeout + graceful fallback |
| Reverse DNS | Blocking `gethostbyaddr()` always on | Optional, off by default (it has no timeout) |
| Discord | No timeouts, no error handling, user pings | cURL with timeouts/retries, embed limits enforced, `?ref` rendered as a non-pinging mention |
| Errors | Fatal / silent | Global exception handler, clean JSON errors, structured logs |
| Logging | None | JSON-lines app log with levels, request IDs, rotation, secret redaction |
| Consent | Silent collection | Optional consent gate (off by default for research) + privacy note |
| Device signals | Basic screen/battery/GPU | Configurable passive hardware suite: logical CPU cores, RAM hint, WebGL/WebGPU, UA client hints, display, network, media-device counts |
| Viewer | None | Token-protected `admin.php` with table + CSV export |
| Front end | Inline JS, crashes without WebGL, blocks on slow APIs | External JS/CSS, strict CSP, per-API timeouts, always redirects |
| Code | One procedural file | PSR-4 `App\` classes, strict types, small focused services |

## Requirements

- PHP **8.1+** with `curl`, `json`, `mbstring`
- A web server (Apache, nginx, Caddy, or `php -S` for local testing)
- No Composer required — `bootstrap.php` has a tiny PSR-4 autoloader

## Quick start

```bash
cp .env.example .env
# edit .env: set DISCORD_WEBHOOK_URL, ADMIN_TOKEN, REDIRECT_URL, ...
php -S 127.0.0.1:8099 -t .
```

Open <http://127.0.0.1:8099/>. By default the page collects immediately
(research mode) and shows a small privacy note. Set `REQUIRE_CONSENT=true` if
you want an explicit **Continue** click before anything is sent.

Generate a strong admin token:

```bash
php -r "echo bin2hex(random_bytes(24)), PHP_EOL;"
```

Then open <http://127.0.0.1:8099/admin.php> and sign in.

Run the test suite:

```bash
php tests/run.php
```

## How it works

1. `index.php` renders the wait page (`app/views/wait.php`). If
   `REQUIRE_CONSENT=true` it shows a **Continue** gate; otherwise it collects
   straight away.
2. `assets/app.js` gathers bounded client hints with timeouts and POSTs them to
   `log_user_info.php`.
3. The handler validates the request, applies the rate limit, enriches it with
   server-side data (real IP, HTTPS geolocation, headers), appends the record to
   the NDJSON store, optionally posts a Discord embed, and writes a structured
   application log entry. A `?ref=<id>` value is rendered as a mention with
   notifications suppressed.
4. The browser redirects to `REDIRECT_URL` even if logging failed, so a broken
   third party never traps a visitor.

### Endpoints

| Endpoint | Method | Purpose |
| --- | --- | --- |
| `/index.php` | GET | Consent / waiting page |
| `/log_user_info.php` | POST (JSON) | Validate, enrich, store, notify |
| `/get_ip_info.php` | GET | Returns geolocation for the caller's IP |
| `/admin.php` | GET/POST | Token-protected viewer and CSV export |

### Stored record

Each line in `storage/data/visitors.ndjson` is one JSON object:

```json
{
  "schema": 2,
  "id": "9d761b9f61389d2c",
  "received_at": "2026-12-05T01:53:46+00:00",
  "client": {
    "browser": "Chrome 130",
    "operating_system": "Windows 10/11",
    "screen_size": "1920 x 1080",
    "time_zone": "Europe/Berlin",
    "language": "en-US",
    "consent": "no"
  },
  "device": {
    "cpu_cores": "16",
    "device_memory_gb": "8",
    "gpu_renderer": "ANGLE (NVIDIA, NVIDIA GeForce RTX 4070 Direct3D11 vs_5_0 ps_5_0, D3D11)",
    "webgpu_vendor": "nvidia",
    "webgpu_architecture": "ada-lovelace",
    "ua_architecture": "x86",
    "ua_bitness": "64",
    "ua_platform": "Windows",
    "ua_platform_version": "15.0.0",
    "screen_width": "2560",
    "screen_height": "1440",
    "refresh_rate_hz": "144",
    "connection_type": "4g",
    "media_audio_inputs": "2",
    "media_video_inputs": "1"
  },
  "server": {
    "ip": "203.0.113.9",
    "country": "Germany",
    "region": "Berlin",
    "city": "Berlin",
    "isp": "Example ISP",
    "asn": "AS64500",
    "geo_source": "ipwho",
    "geo_cached": false,
    "user_agent": "Mozilla/5.0 ...",
    "method": "POST",
    "path": "/log_user_info.php",
    "secure": true
  },
  "meta": {
    "consent_required": true,
    "storage_backend": "ndjson"
  }
}
```

Client-supplied IP/location fields are ignored on purpose: the server derives
them itself so they cannot be spoofed.

## Device signals

`assets/app.js` collects a broad, **passive** set of signals that browsers
actually expose. The whole block is configurable and every field is bounded.
It is controlled by `COLLECT_DEVICE_SIGNALS` (default `true`); set it to `false`
to omit the `device` block entirely. The rest of the logger still works.

| Category | Examples |
| --- | --- |
| CPU / memory | `hardwareConcurrency` (logical cores), `deviceMemory` (approximate RAM), `maxTouchPoints`, JS heap size (Chrome), storage quota/usage |
| GPU | WebGL vendor/renderer (including `WEBGL_debug_renderer_info`), WebGL version, limits and extension list; WebGPU adapter vendor/architecture/device/description |
| Platform | User-Agent Client Hints (`architecture`, `bitness`, `platformVersion`, `model`, full version list), legacy `navigator` fields, plugins/mime-type count, `webdriver` |
| Display | Screen and available area, colour/pixel depth, `devicePixelRatio`, orientation, multi-monitor hint, visual-viewport scale, estimated refresh rate |
| Media queries | Colour gamut, dynamic range (HDR), forced/inverted colours, monochrome, reduced motion, contrast preference, pointer/hover capabilities |
| Locale | Resolved locale, calendar, numbering system, hour cycle, collation, timezone offset |
| Network | `effectiveType`, RTT, downlink, save-data, online state |
| Privacy / document | Do Not Track, Global Privacy Control, cookie state, character set, compat mode, visibility, referrer |
| Capabilities | Bluetooth/USB/Serial/HID/Share/Clipboard/Geolocation/Service Worker/Notifications availability; counts of audio/video devices (no labels) |

### What browsers cannot provide

There is no web API for the exact CPU model, total physical RAM, motherboard,
disk model or serial numbers. The closest available values are:

- **CPU:** `navigator.hardwareConcurrency` = logical cores (not the model), plus
  the UA-CH `architecture`/`bitness` (e.g. `x86`, `64`).
- **RAM:** `navigator.deviceMemory` = a coarse, privacy-rounded bucket in GiB
  (e.g. `8`), and only in Chromium-based browsers. It is not exact.
- **GPU:** WebGL/WebGPU renderer strings are the real hardware signal; some
  browsers virtualise or mask them.
- **Refresh rate:** estimated from `requestAnimationFrame` timing, so it can be
  inaccurate in background tabs.

### What this project deliberately does not do

Some techniques are used almost exclusively for cross-site tracking or
deanonymisation. They are **not** implemented:

- canvas / audio fingerprint **hashes** (stable identifiers),
- WebRTC local/public IP discovery (STUN) and similar network leaks,
- font enumeration by text-metric probing,
- any attempt to bypass browser privacy protections.

The goal is a transparent device-capability record, not a covert tracking
identifier. If you need fingerprinting research, use a dedicated, consent-based
library and document it properly.

### Where the data appears

- **Storage:** the full `device` object is stored in each NDJSON record and is
  visible in the admin viewer's JSON details.
- **Admin table / CSV:** CPU/RAM, GPU, platform and display summary columns.
- **Discord:** a compact summary (CPU/RAM, GPU, architecture/platform, display,
  network, input) — not the full object.

### Troubleshooting: new fields show "Unknown"

If Discord still shows `CPU / RAM: Unknown` after deploying:

1. Make sure `assets/app.js` and `app/views/wait.php` were uploaded too — the
   server-side Discord fields can update while visitors still run a cached
   `app.js`.
2. Hard-refresh the page (or use a private window). Asset URLs now include a
   `?v=<filemtime>` query string, so a normal reload fetches the new script.
3. Check the page source for `data-collect-device="1"` and the admin JSON
   details for a non-empty `device` block.
4. If the `device` block is present but the fields are missing, confirm
   `COLLECT_DEVICE_SIGNALS` is not set to `false` in `.env`.

Older/cached clients still fall back to the legacy `hardware_concurrency`,
`device_memory`, `platform`, `connection`, `gpu` and `touch_screen` client
fields, so CPU/RAM and platform can still appear even before the new script is
picked up.

## Configuration

Everything is environment-driven. Copy `.env.example` to `.env`, or set real
environment variables (they take precedence).

| Variable | Default | Notes |
| --- | --- | --- |
| `APP_ENV` | `production` | Free-form label |
| `APP_DEBUG` | `false` | Adds exception messages to JSON errors |
| `APP_TIMEZONE` | `UTC` | PHP timezone |
| `STORAGE_PATH` | `./storage` | **Recommended:** a path outside the web root |
| `LOG_LEVEL` | `info` | `debug`, `info`, `notice`, `warning`, `error`, `critical` |
| `LOG_MAX_DAYS` | `14` | Application log files to keep |
| `LOG_MAX_BYTES` | `5242880` | Roll the current log after this size |
| `STORAGE_MAX_BYTES` | `5242880` | Roll the visitor store after this size |
| `STORAGE_KEEP_FILES` | `5` | Rotated visitor store archives to keep |
| `MAX_PAYLOAD_BYTES` | `65536` | Reject larger request bodies (`413`) |
| `TRUSTED_PROXIES` | empty | Comma-separated CIDRs for `X-Forwarded-For` |
| `ALLOWED_ORIGINS` | empty | Exact origins; empty = same-origin only |
| `RATE_LIMIT_MAX` | `12` | Requests per window per IP |
| `RATE_LIMIT_WINDOW` | `60` | Window in seconds |
| `REQUIRE_CONSENT` | `false` | `true` serves a consent gate and rejects records without consent |
| `COLLECT_DEVICE_SIGNALS` | `true` | Collect passive hardware/display/network capability signals |
| `PRIVACY_NOTICE_TEXT` | built-in | Shown on the consent page |
| `PRIVACY_NOTICE_URL` | empty | Optional link to your privacy policy |
| `GEO_ENABLED` | `true` | Disable to skip all IP lookups |
| `GEO_PROVIDER` | `ipwho` | `ipwho`, `ipapi`, or `none` |
| `GEO_TIMEOUT` | `3` | Seconds per provider request |
| `GEO_CACHE_TTL` | `86400` | Seconds to cache a lookup |
| `REVERSE_DNS` | `false` | Keep off unless you accept extra latency |
| `DISCORD_ENABLED` | `true` | Set `false` to disable notifications |
| `DISCORD_WEBHOOK_URL` | empty | Must be `https://` |
| `DISCORD_TIMEOUT` | `3` | Seconds |
| `DISCORD_RETRIES` | `1` | Extra attempts on failure |
| `DISCORD_USERNAME` | `phplog` | Webhook display name |
| `DISCORD_MENTION_REFERRER` | `true` | Render `?ref=<id>` as a non-pinging mention |
| `ADMIN_TOKEN` | empty | Empty = admin viewer disabled (404) |
| `ADMIN_PAGE_SIZE` | `100` | Default rows in the viewer |
| `REDIRECT_URL` | production site | Where visitors go after logging |

## Logging and observability

Application logs are JSON lines in `storage/logs/app-YYYY-MM-DD.log`:

```json
{"time":"2026-12-05T01:53:15+00:00","level":"info","message":"visitor record processed","context":{"id":"05bcff0a95496431","ip":"203.0.113.9","stored":true,"consent":true,"geo_source":"ipwho","discord_ok":true,"discord_status":204,"discord_ms":142,"processing_ms":318},"request_id":"05bcff0a95496431"}
```

- Every record carries a `request_id`, also returned to the client as `id`.
- Passwords, tokens, cookies, webhook URLs and API keys are redacted.
- Logs roll by size and are pruned by age.
- Failed storage, failed geolocation and failed Discord delivery are logged as
  warnings/errors and never break the visitor flow.
- Rate-limit hits, rejected origins, malformed payloads and consent failures
  are logged so abuse is visible.

## Deployment

### Apache

The included `.htaccess` denies dotfiles and blocks direct access to `app/`,
`storage/`, `tests/`, `bin/`, `vendor/` and `config/`. Make sure `AllowOverride`
permits `Options`, `FileInfo` and `AuthConfig` for the directory.

Better still, point `STORAGE_PATH` somewhere outside the document root and make
it writable by PHP:

```bash
mkdir -p /home/you/phplog-storage/{data,logs,cache,ratelimit}
chmod -R 775 /home/you/phplog-storage
```

### nginx

nginx ignores `.htaccess`, so add equivalent rules:

```nginx
# Deny internals and dotfiles
location ~ ^/(app|storage|tests|bin|vendor|config)(/|$) { deny all; }
location ~ /\.(?!well-known) { deny all; }

# Never execute anything inside the data/log directories
location ~* /storage/.*\.(php|phtml)$ { deny all; }
```

Serve over HTTPS. The app sends `Secure` cookies for the admin viewer when it
detects HTTPS (directly or via `X-Forwarded-Proto`).

### Discord webhook

Create a webhook in a **server you control**, put the URL in
`DISCORD_WEBHOOK_URL`, and keep it out of version control. The notifier posts a
compact embed with the IP, coarse location, ISP/ASN, device, CPU/RAM, GPU,
architecture/platform, display, network, input, timezone, battery and referrer.
Mentions are always disabled.

## Migrating from the old version

The old `user_data.json` array is no longer used. If you have data to keep:

```bash
php bin/migrate.php /path/to/old/user_data.json
```

It maps the legacy camelCase keys into the new schema and appends them to the
configured NDJSON store. Imported rows are marked with `meta.imported = true`
and `server.geo_source = "legacy"`.

## Testing

```bash
php tests/run.php
```

The suite covers config parsing, log redaction, input normalisation (including
the device whitelist), rate limiting, NDJSON append/rotation, CIDR matching,
Discord mention safety and the hardware summary fields. It does not make
network calls.

A quick manual smoke test:

```bash
DISCORD_ENABLED=false GEO_PROVIDER=none REQUIRE_CONSENT=true ADMIN_TOKEN=test \
  php -S 127.0.0.1:8099 -t .

curl -i http://127.0.0.1:8099/index.php
curl -s http://127.0.0.1:8099/get_ip_info.php
curl -i -X POST http://127.0.0.1:8099/log_user_info.php \
  -H 'Content-Type: application/json' \
  --data '{"consent":"yes","browser":"Chrome 130"}'
```

## Project layout

```
index.php               Consent / waiting page
log_user_info.php       POST handler: validate, enrich, store, notify
get_ip_info.php         GET geolocation endpoint
admin.php               Token-protected viewer + CSV export
bootstrap.php           Autoloader + app boot
app/
  App.php               Service container + exception handler
  Config.php            Env-driven configuration
  Http/                 Request, JSON response, cURL client
  Geo/                  HTTPS geolocation + cache
  Storage/              Locking NDJSON store
  Security/             Rate limiter
  Logging/              Structured JSON logger
  Notify/               Discord webhook
  Visitor/              Input whitelist / normaliser
  Support/              Env, ID, DNS helpers
  views/                Templates
assets/                 External JS + CSS
storage/                Data, logs, cache, rate-limit state (denied)
tests/                  Dependency-free test suite
bin/migrate.php         Legacy import
```

## If your real goal is analytics

If you do not specifically need IP-level logging in Discord, a mature
privacy-friendly analytics tool will give you better dashboards, retention,
consent handling and legal footing with far less risk. Consider
[Plausible](https://plausible.io/), [Umami](https://umami.is/) or
[Matomo](https://matomo.org/).

## License

MIT — see [LICENSE](LICENSE).
