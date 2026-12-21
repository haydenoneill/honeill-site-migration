# Spike: commit under `.maintenance` with a heartbeat

Issue #5. Tests [ADR 0011](../decisions/0011-receiving-site-commit.md) (the receiving site's commit). Test code: `spikes/05-maintenance/` on the `spike/05-maintenance` branch (never merged). It holds a test plugin for the hosts and the test must-use plugin.

**Status:** done (21 Dec 2026).

## Set-up

- **Hosts:** SiteGround staging (MySQL 8.4, Apache module behind nginx, Speed Optimizer with its page cache and object cache), and Local (MySQL 8.4, PHP-FPM).
- **The WP-CLI tests** ran on a stock WordPress 7.2 with MariaDB 10.11 and WP-CLI 2.11 in the workspace, because neither host offers a shell here.
- **`.maintenance`:** written with the spike's marker, its start time set from a heartbeat file (`$upgrading = filemtime(heartbeat) - 540`), so maintenance ends 60 seconds after the last heartbeat. Only a file carrying the marker is ever deleted.
- Each site was put into maintenance for about 70 seconds while new requests were sent to it. Then a commit of 30 table renames and 2 folder swaps was timed. Everything the test made was removed afterwards, and both sites were checked clean.

## Results

### Writable paths

| | SiteGround | Local |
|---|---|---|
| Web root (`ABSPATH`) writable | yes | yes |
| `mu-plugins` | doesn't exist yet; `wp-content` writable, so it can be created | exists, writable |
| `plugins` writable, same device as `wp-content` | yes, yes | yes, yes |

### New requests during maintenance

| Request | SiteGround | Local |
|---|---|---|
| Front page | **`200` from the page cache** (`HIT`) | `503` maintenance page |
| Front page, uncached URL | `503` maintenance page | `503` maintenance page |
| `/wp-admin/` | `503` maintenance page | `503` maintenance page |
| `/wp-json/` | `503` maintenance page | `503` maintenance page |
| `admin-ajax.php` | `503` maintenance page | `503` maintenance page |
| `wp-cron.php` | `503` maintenance page | `200`, empty (see below) |
| Maintenance ended after the heartbeat stopped | **60 s** | **61 s** (polled every 5 s) |

- **Heartbeat timing (workspace):** maintenance was still on with the heartbeat 59 s old and gone at 61 s. With the heartbeat file missing, there was no maintenance at all. So a crash can't leave a site down for more than about a minute, and a missing file errs towards the site being open.
- **`wp-cron.php` on PHP-FPM:** WordPress's own `wp-cron.php` calls `fastcgi_finish_request()` (or `litespeed_finish_request()`) before loading WordPress. So the caller gets an empty `200` before the maintenance check runs, and the check then stops cron after the reply. Under Apache's module (SiteGround) and PHP's built-in server, the `503` is visible.

### WP-CLI and cron (workspace)

- **WP-CLI ignores `.maintenance`:** `wp option get blogname` answered normally while every web request got the maintenance page.
- **The hold works:** a must-use plugin that waits while the commit lock is held (`IS_FREE_LOCK`, polled every second) made these wait for the lock, about 6 s each, against 0.5 s with no lock:
  - `wp eval`;
  - `wp cron event run --due-now`;
  - a system cron running `php wp-cron.php`;
  - an HTTP `wp-cron.php`.
- Ordinary page loads were not held back (0.1 s).

### Commit timing

A commit of 30 tables of 500 rows (one `RENAME` of 60 pairs) and 2 plugin folders of 400 files each (two renames per folder):

| | SiteGround | Local | Workspace |
|---|---|---|---|
| Write `.maintenance` and heartbeat | 0.1 ms | 0.2 ms | 0.2 ms |
| Rename 30 tables | 249 ms | 44 ms | 62 ms |
| Swap 2 folders | 0.1 ms | 0.3 ms | 0.1 ms |
| Remove `.maintenance` | 0.2 ms | 0.1 ms | 0.3 ms |
| **Total time in maintenance** | **250 ms** | **45 ms** | **64 ms** |

These timings don't include the quiet wait (up to 10 s) or the last drift check, which depend on the site's traffic and data.

## What this means for the design

- **Confirmed as designed:**
  - `.maintenance` with a heartbeat stops new front-end, admin, REST, AJAX and cron requests, and ends about a minute after the heartbeat stops.
  - WP-CLI needs the must-use plugin's hold, and the hold works for WP-CLI and both kinds of cron.
  - The commit itself is a fraction of a second.
  - The web root and `wp-content` are writable on both hosts; the plugin must create `mu-plugins` where it doesn't exist (SiteGround).
- **Found: page caches serve the old site during and after a commit.** SiteGround's page cache (managed through Speed Optimizer) kept serving the cached front page during maintenance. Seeing the consistent old site during the commit is harmless. But until the cache is purged, visitors keep seeing old pages after it. Requirement W3 already clears cache plugins "after a migration", which happens later, in the After step. **Proposed change** (needs Hayden's approval before it goes into `docs/architecture.md` and ADR 0011): purge page caches in the commit's cache step (step 8), straight after the swap, alongside the object cache and OPcache. That covers cache plugins W3 knows, such as SiteGround's, and host caches where the host offers a purge. W3 still runs its full list in After.
- **For the screens and recovery:** a cron request that gets an empty `200` during the commit hasn't run. Nothing should read a `200` from `wp-cron.php` as proof that cron ran.
