# Download statistics

Static visualisation of the download counters, with no database and no build
step. Two small PHP 8.5 CLI jobs collect timestamped snapshots and transform
them into a JavaScript payload; the page itself is plain HTML/JS.

## Repository layout

| Path | Purpose |
| --- | --- |
| `bin/snapshot.php` | Cron/manual job. Reads the `*.sent` counters and writes one timestamped snapshot. |
| `bin/transform.php` | Cron/manual job. Reads all snapshots, converts cumulative counters into per-period deltas, writes `public/data.js`. |
| `src/` | PSR-4 source code (`Logophilia\Downloads\…`). |
| `public/` | The web root. Only this directory should be web-accessible. |
| `public/index.html`, `public/assets/app.js`, `public/assets/style.css`, `public/assets/chart.umd.min.js` | The single-page visualisation (Chart.js is vendored locally). |
| `public/data.js` | Generated payload consumed by the page; not tracked in git. |
| `var/snapshots/` | Runtime snapshots (`downloads-YYYY-MM-DD_HHMMSS.txt`); not tracked in git. Starts empty on the server. |
| `resources/example downloads report.txt` | Optional sample report used as the basis for `--fake` demo data. |
| `tests/` | Dependency-free test runner and deterministic fixtures. |
| `bootstrap.php` | Composer autoloader when available, minimal PSR-4 fallback otherwise. |

## Requirements

- PHP 8.5 or newer (`declare(strict_types=1)`, `str_ends_with`, etc.).
- Composer is optional. It is only needed for `composer install`/tooling; the
  CLI and tests run directly thanks to `bootstrap.php`.

## Local demo

```sh
php bin/snapshot.php --fake --days=45   # optional: refresh the demo data
php bin/transform.php
php -S localhost:8080 -t public         # then open http://localhost:8080/
```

Opening `public/index.html` directly via `file://` also works, because
everything is static. The page offers day/week/month rollups and three views:
stacked by file (top 20 plus an "Other" bucket by default, switchable to all
files), total only, and a single selected file. There are separate charts,
Android app (`.app`) first and browser (`.web`) second; any counter without
either suffix gets its own "Other" chart, shown only when such files exist. In
the stacked view, clicking a legend entry isolates that file and clicking it
again restores all. Data notes at the bottom list counter resets and suspected
hotlinking spikes; the latter also raise a visible alert above the charts.
Chart tooltips list only the series with a non-zero value at the hovered point.

Rotating files need no special handling: new files simply start contributing
deltas from the second snapshot they appear in, and retired files remain
selectable in the "Single file" dropdown. Several snapshots per day are summed,
so manual or more frequent runs are safe.

## Counter source (Logophilia-API)

The `.sent` counters read by `bin/snapshot.php` are produced by the
[Logophilia-API](https://github.com/SimStim/Logophilia-API) project, which is a
sibling checkout (`../api/`) in a normal local development tree. On every
successful `GET /download`, the API increments a cumulative sidecar counter
next to the downloadable file:

- `<file>.web.sent` for website downloads
- `<file>.app.sent` for the native app

The counters start at zero. See `api/docs/ENDPOINTS.md` (section
`GET /download`) and `api/src/Services/DownloadService.php` for the
authoritative behaviour. This project only reads those counters; it never
writes them. On production the counter directory is
`Logophilia\Downloads\Config::DEFAULT_SOURCE_DIR`, overridable with
`--source=DIR` or `DOWNLOADS_SOURCE_DIR`.

## Tests

```sh
php tests/run.php
# or, if Composer is installed:
composer test
```

The runner covers snapshot writing/parsing, counter collection, the fake data
generator, channel mapping, Basic Auth setup and a full transform of the
fixtures in `tests/fixtures/snapshots/`.

## Access control (Basic Auth)

The public tree is protected by HTTP Basic Auth. The credential file and the
host-specific `public/.htaccess` are generated on the host and ignored by git:

```sh
php bin/setup-basic-auth.php
```

This writes:

- `var/private/htpasswd-downloads` — bcrypt hash, mode `0640`, group-readable
  by the web server
- `public/.htaccess` — absolute `AuthUserFile` path plus `Options -Indexes`

The command prints the generated password once. Save it in a password manager;
it is never stored in plaintext. Use a supplied password if you prefer:

```sh
BASIC_AUTH_PASSWORD='…' php bin/setup-basic-auth.php
php bin/setup-basic-auth.php --force                   # rotate the password
php bin/setup-basic-auth.php --user=… --file=… --htaccess=…
```

After deploying the app to a new path, run the command once on that host
**without** `--force`: it keeps the existing credential file and rewrites
`public/.htaccess` with the correct absolute path. Run it as the site user
(`sudo -u logophilia php bin/setup-basic-auth.php`) or as root; when run as
root it aligns ownership with the repository owner. Apache must be able to read
the credential through the site group (normally `logophilia`). The PHP built-in server
(`php -S`) ignores `.htaccess`, so it remains unauthenticated — use Apache for
an auth check. Basic Auth sends credentials with every request, so serve the
site over HTTPS. With nginx, `.htaccess` is ignored; configure `auth_basic` in
the server block instead.

If authenticated requests return **500**, check the virtual-host error log for
`Could not open password file`. The credential directory must be traversable by
Apache and the file readable through the site group:

```text
var/private/                   0750  logophilia:logophilia
var/private/htpasswd-downloads 0640  logophilia:logophilia
```

On the current server Apache runs as `apache` and is a member of the
`logophilia` group.

Never commit `var/private/`, `public/.htaccess` or `.htpasswd`; they are
already covered by `.gitignore`.

## Deployment

The repository is deliberately split so that application code and runtime data
stay outside the document root:

```text
/home/logophilia/Logophilia-Downloads/   # repo checkout, NOT web-accessible
├── bin/
├── src/
├── var/private/                         # Basic Auth credential file (0640)
├── var/snapshots/                       # runtime data
├── resources/
├── public/                              # deploy these contents to the web root
└── ...
```

On the current server the repository lives at
`/home/logophilia/Logophilia-Downloads/` and the web path is a symlink:

```text
/home/logophilia/public_html/downloads -> ../Logophilia-Downloads/public/
```

The live URL is `https://www.logophilia.eu/downloads/`.

**Do not check the repository out directly inside `public_html/`.** If the repo
root were the web root, `bin/`, `src/`, `var/` (including the Basic Auth hash),
`resources/`, `tests/` and `.git/` would all become web-accessible, and the
`/downloads/` Basic Auth config would not protect them.

If you prefer copying over a symlink, publish only the public tree:

```sh
rsync -a --delete \
  --exclude '/.htaccess' \
  --exclude '/data.js' \
  /home/logophilia/Logophilia-Downloads/public/ \
  /home/logophilia/public_html/downloads/
```

The excludes keep the server-generated Basic Auth config and data payload in
place.

Migration steps from the previous flat layout:

1. Deploy the application files (everything except `public/`) outside the web
   root, e.g. `/home/logophilia/Logophilia-Downloads/`.
2. Deploy the contents of `public/` into the downloads web directory. Remove
   the old `snapshot.php` and `transform.php` from the web root afterwards;
   they now live in `bin/`.
3. Create `var/snapshots/` outside the web root and move the existing
   `snapshots/*.txt` files there. Alternatively keep the old directory and
   point `DOWNLOADS_SNAPSHOT_DIR` at it.
4. Run `php bin/setup-basic-auth.php` on the server to generate the credential
   file and the host-specific `public/.htaccess`.
5. Run `php bin/transform.php` once to generate `public/data.js`.
6. Update the cron entries to the new paths.

Current cron schedule (every six hours, at minutes 7 and 12 to avoid the
five-minute webmin/Nextcloud jobs and the old report job at 01:00):

```cron
7 1,7,13,19 * * * sudo -u logophilia /usr/bin/php /home/logophilia/Logophilia-Downloads/bin/snapshot.php  >> /root/downloads-snapshot.log 2>&1
12 1,7,13,19 * * * sudo -u logophilia /usr/bin/php /home/logophilia/Logophilia-Downloads/bin/transform.php >> /root/downloads-transform.log 2>&1
```

`bin/snapshot.php` accepts `--source=DIR` or `DOWNLOADS_SOURCE_DIR` if the
counter directory differs on the server. `bin/transform.php` accepts
`--snapshots=DIR` / `--out=FILE` (or the matching env vars). Both are CLI jobs;
in the recommended layout they are outside the web root and not reachable by
browser. Defaults, relative to the repository root:

- snapshots: `var/snapshots`
- generated output: `public/data.js`
- counter source: `Logophilia\Downloads\Config::DEFAULT_SOURCE_DIR`

`var/snapshots/` is outside the web root in the recommended layout. The
`.htaccess` kept there is defence in depth in case it is ever exposed. Only
`public/data.js` and the static assets must be web-readable.

Because `public/data.js`, `var/snapshots/*`, `var/private/*` and
`public/.htaccess` are ignored by git, a deployment that pulls into the same
checkout keeps the collected history, the credentials and the latest generated
payload intact.

## How the numbers are derived

Each snapshot holds **cumulative** totals. `bin/transform.php` subtracts each
snapshot from the following one to get downloads per interval. The suffix after
`.sent` is removed (`.app` / `.web`) and passed through in `data.js` as a
channel mapping, so the page never has to guess where a download came from. A
file's first appearance is treated as if its counter started at zero (the API
creates `.sent` counters on first download), so its full first-seen value is
attributed to that interval; a counter that goes backwards is counted as 0 and
listed under "Data notes". Several snapshots on the same day are summed. The
page can roll the daily numbers up into weeks or months.

A day is flagged as a suspected hotlinking spike when its delta is at least 4×
the file's median daily delta over the previous 7 active days **and** at least
5 downloads (needing 3 earlier active days). These thresholds are constants in
`src/Transform/Transformer.php` (`SPIKE_MULTIPLE`, `SPIKE_MIN_ABSOLUTE`,
`SPIKE_HISTORY_DAYS`, `SPIKE_MIN_HISTORY`) and can be tuned.

Snapshot filenames carry a timestamp and are guaranteed unique (a `-2`, `-3`,
… suffix is appended on collision), so manual runs never overwrite history.
