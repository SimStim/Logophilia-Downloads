# Download statistics

Static visualisation of the download counters, with no database and no build step.

## Files

| File | Purpose |
| --- | --- |
| `snapshot.php` | New script, runs from cron or by hand. Writes one timestamped snapshot into `snapshots/`. |
| `snapshots/` | Historical snapshots (`downloads-YYYY-MM-DD_HHMMSS.txt`). Starts empty on the server; fake demo data can be generated locally with `--fake`. |
| `transform.php` | Reads all snapshots, converts cumulative counters into per-period differences, writes `data.js`. |
| `data.js` | Generated JS payload consumed by the page. |
| `index.html`, `app.js`, `style.css`, `chart.umd.min.js` | The single-page visualisation (Chart.js is vendored locally). |
| `example downloads report.txt` | Sample report used as the basis for fake data. |

## Local demo

```sh
php snapshot.php --fake --days=45   # optional: only needed to refresh the demo data
php transform.php
```

Then open `index.html` in a browser (works via `file://` too — everything is static).
The page offers day/week/month rollups and three views: stacked by file (top 20
plus an "Other" bucket by default, switchable to all files), total only, and a
single selected file. There are separate charts, Android app (`.app`) first and
browser (`.web`) second; any counter without either suffix gets its own "Other"
chart, shown only when such files exist. In the stacked view, clicking
a legend entry isolates that file and clicking it again restores all. Data
notes at the bottom list counter resets and suspected hotlinking spikes; the
latter also raise a visible alert above the charts.

Rotating files need no special handling: new files simply start contributing
deltas from the second snapshot they appear in, and retired files remain
selectable in the "Single file" dropdown. Several snapshots per day are summed,
so manual or more frequent runs are safe.

## Deployment

Put all files into the web root, keeping the relative layout; `snapshots/` may
be empty. The original `downloads.php` can stay where it is; it is only a
reference for the counter location.

Installed cron entries (every six hours, at minutes 7 and 12 to avoid the
five-minute webmin/Nextcloud jobs and the old report job at 01:00):

```cron
7 1,7,13,19 * * * sudo -u logophilia /usr/bin/php /home/logophilia/public_html/snapshot.php  >> /root/downloads-snapshot.log 2>&1
12 1,7,13,19 * * * sudo -u logophilia /usr/bin/php /home/logophilia/public_html/transform.php >> /root/downloads-transform.log 2>&1
```

`snapshot.php` accepts `--source=DIR` or `DOWNLOADS_SOURCE_DIR` if the counter
directory differs on the server. `transform.php` accepts `--snapshots=DIR` /
`--out=FILE` (or the matching env vars). Both also work when invoked from a
browser; CLI is recommended for cron.

The `snapshots/` directory contains a `.htaccess` that denies web access to the
raw snapshots. Keep that file. `index.html`, `data.js`, and the assets must be
web-readable.

## How the numbers are derived

Each snapshot holds **cumulative** totals. `transform.php` subtracts each
snapshot from the following one to get downloads per interval. The suffix after
`.sent` is removed (`.app` / `.web`) is passed through in `data.js` as a channel
mapping, so the page never has to guess where a download came from. A file's first appearance is treated as if its counter started at zero (the API
creates `.sent` counters on first download), so its full first-seen value is
attributed to that interval; a counter that
goes backwards is counted as 0 and listed under "Data notes". Several
snapshots on the same day are summed. The page can roll the daily numbers up
into weeks or months.

A day is flagged as a suspected hotlinking spike when its delta is at least 4×
the file's median daily delta over the previous 7 active days **and** at least
5 downloads (needing 3 earlier active days). These thresholds are constants at
the top of `transform.php` (`SPIKE_MULTIPLE`, `SPIKE_MIN_ABSOLUTE`,
`SPIKE_HISTORY_DAYS`, `SPIKE_MIN_HISTORY`) and can be tuned.

Snapshot filenames carry a timestamp and are guaranteed unique (a `-2`, `-3`,
… suffix is appended on collision), so manual runs never overwrite history.
