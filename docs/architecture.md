# Honeill Site Migration: architecture

- **Stage:** Architecture (draft for review) · **Last updated:** 2026-12-20
- **Meets:** [requirements](requirements.md) and [threat model](threat-model.md), both signed off on 2026-12-20. Requirement IDs (B, C, M, F, E, S, R, P, W, X) and control IDs (T) are referred to throughout.
- **Standard:** workspace [WordPress plugin standard](https://github.com/haydenoneill/personal-workspace/blob/main/docs/wordpress-plugin-standard.md) and ADR 0013 (names, layout, Help tab, shared files).
- **Decisions:** [docs/decisions/](decisions/). Everything here is **provisional** until Hayden signs off; nothing is built before that.

## Overview

```
 Site A (the one you're on)                                   Site B (the other site)
 ──────────────────────────                                   ───────────────────────
 Screen / WP-CLI ── job ──▶ Conductor ══ signed + encrypted ══▶ Exchange endpoint (one REST route)
                           (runs steps,   requests, small,       │ checks size, time, signature,
                            keeps state,  compressed             │ nonce, switches  (T2, T3, T4)
                            resumes)      ◀══ signed responses ══╡
                              │                                  ▼
                              ▼                                Step handlers: read rows, read files,
                Step handlers on this site                     write rows to temp tables, write files
                (same code on both sides)                      to staging, swap, roll back
                              │
                              ▼
   Database: rows ─▶ find and replace ─▶ temp-prefix tables ─▶ checked ─▶ one atomic RENAME swap
   Files:    manifest ─▶ compare ─▶ ignore rules ─▶ staging folder ─▶ checked ─▶ journalled moves
   Old tables and files are kept as the backup; rollback swaps them back.
```

Every action (push, pull, merge, export, import, find and replace, rollback) is the same thing: a **job** made of **steps**, each step done in **chunks** that fit inside one PHP request. The same step handlers run on both sites; only who calls them changes.

## Roles

- **Initiating site:** where the person pressed the button or ran the command. It owns the job, its profile and its history entry.
- **Conductor:** the site that makes the HTTP requests and runs the job's steps. Normally the initiating site. For a push carried as a pull (R7b), the receiving site conducts and the initiating site only reads its progress. It is still a push: the receiving site must allow accepting pushes, and the initiating site serves reads only to that job, by its ID, not as a general pull.
- **Serving site:** the site being read from (the other site in a pull, this site in a push).
- **Receiving site:** the site being written to. It alone decides what it accepts (C7b, T4) and it alone does find and replace, the checks, the swap and the backup.
- Local sites that live can't reach are always the conductor (C3). Connecting (C1) tests both directions and records which site can reach which, so the right one conducts without asking.

## Jobs, steps and chunks

([ADR 0001](decisions/0001-resumable-jobs-and-drivers.md))

- A job is a row in the jobs table with its plan, the step it is on, each step's cursor (e.g. table and last primary key, file list position and byte offset), counters, timings and its log.
- A chunk is the unit of work: it starts from the stored cursor, works until its time budget, saves the new cursor and returns. A chunk that dies part-way is simply repeated from the last saved cursor, so every chunk is written to be safe to repeat (writes go to temp tables keyed by primary key, files to staging by path and offset).
- **Time budget:** adaptive (R1). It starts at 5 seconds of work, then moves towards 20 seconds, never above a third of the lower of both sites' `max_execution_time`, and never above what keeps a request under 90 seconds end to end (Cloudflare and many proxies cut connections at 100). Chunk sizes (rows, bytes) follow the last chunk's time, as Media Duplicate Manager's batches do.
- **Drivers** move a job forward; any of them can run the next chunk, and a lease on the job (row lock with an expiry) means only one runs at a time:
  - **The open screen:** asks for the next chunk as soon as the last returns. Fastest, and gives live progress.
  - **Background (R3):** each chunk ends by starting the next with a non-blocking request to this site (signed with a per-job token), so the job carries on with the tab closed. WP-Cron checks every minute for a job whose lease has lapsed and restarts it, so a host that blocks requests to itself still finishes, just more slowly.
  - **WP-CLI:** runs chunks in a loop in one process, with no web time limits.
- Pause, resume and cancel set a flag the next chunk reads. Cancel before the swap leaves the receiving site untouched (S1); it removes temp tables and staging files.

### Steps of a push or pull

| # | Step | What happens | Requirements |
|---|---|---|---|
| 1 | Connect | Signed handshake: versions, prefix, limits, clocks, disk space, switches, who can reach whom | C1, C3, T2.2, T4 |
| 2 | Check | Everything in S6 and W1c; any failure stops here with the reason | S6, W1c |
| 3 | Plan | List tables with exact row counts; build both file manifests; compare; apply ignore rules; for a merge, classify every row and file | M0–M10, M8d, X2–X7, P1 |
| 4 | Confirm | Show the plan: counts, sizes, what each rule left out, what is overwritten, the receiving site's address (typed for production) | S7, M8d, T8.3 |
| 5 | Database | Rows read on the serving site, sent, replaced and written into temp-prefix tables on the receiving site | M1, F1–F3, S1 |
| 6 | Files | Changed files sent into the receiving site's staging folder | M2–M9 |
| 7 | Verify | Row counts per table and checksums per file compared with the plan | S1 |
| 8 | Keep | Copy what the receiving site keeps (S4) into the temp tables | S4 |
| 9 | Swap | One atomic `RENAME TABLE` for the database, then the journalled file moves | S1, S2 |
| 10 | After | Caches, permalinks, page builders' generated CSS rebuilt (old addresses are baked into those files, not the database), chosen actions, log the person back in, history, baseline for future merges, email | W3, S5, P4, P5, X2, T4.5 |
| 11 | Clean up | Temp files go now; backups go when R6 says | R6, T7.5 |

Export, import, find and replace on its own, merge and rollback use the subset of these steps they need.

## Talking between sites

([ADR 0002](decisions/0002-exchange-protocol.md))

- **One route:** `POST /wp-json/honeill-site-migration/v1/exchange` (or `?rest_route=` on sites without pretty permalinks), so one firewall rule covers it (R7a, T3.1). The request names the operation (`handshake`, `read_rows`, `write_rows`, `read_files`, `write_file`, `status`, `swap`, `rollback` and so on) inside the encrypted body, not in the URL.
- **Envelope:** headers carry the connection ID, the receiving site's address, timestamp, nonce and an HMAC-SHA-256 over them, the route and a hash of the body (T2.1). The body is compressed (deflate, R4), then encrypted with XChaCha20-Poly1305 using the connection's encryption subkey, with the signed header string as associated data (T2.4). Responses use the same envelope, bound to the request's nonce (T2.3).
- **Order of checks:** size, timestamp, signature, nonce (inserted into a table with a unique key, so a replay fails at the database even when two requests race), then the switches (T2.6, T4). Only then is the body decrypted.
- **Compatibility mode (B7, T3.2):** a small must-use plugin, written on activation and removed on deactivation and uninstall, verifies the signature itself and only then limits the plugins loaded for that request to the allowed list. If `mu-plugins` can't be written, the plugin says so and runs without compatibility mode.
- **REST blocked:** security plugins and hosts that block the REST API for visitors who aren't logged in also block this route. Compatibility mode removes plugin-based blocks for signed requests; anything else is detected in the handshake and named with its fix (P2, R7).
- **HTTP client:** WordPress's own (`wp_remote_post`, Requests). Certificates checked (T2.5), redirects only to the same host (T10.1), response size and time capped (T10.2), basic auth for password-protected staging (C4). Up to three requests run at once for files (`Requests::request_multiple`); database tables go one at a time.
- **Retries (R2):** a failed chunk is retried with back-off (2, 4, 8, 16, 32 seconds), honouring `Retry-After` (R6). A firewall's block is recognised from the status, headers and body and named (R7, R7a) instead of retried.
- **Failures (P2):** every error is turned into a structured record (step, site, kind, HTTP status, PHP or MySQL message, the fix) before it reaches the screen. The fix text lives in one table of known failures with its Help-tab entry.

## Database

([ADR 0003](decisions/0003-database-temp-tables-and-atomic-swap.md), [ADR 0004](decisions/0004-row-transfer-format.md))

- **Temp tables:** the receiving site creates each incoming table as `{temp prefix}{table}`, with a short temp prefix unique to the job (e.g. `hsm7q2_`), checked against MySQL's 64-character name limit. Table definitions are parsed and rebuilt from an allow-list, never run as sent (T5.2).
- **Different table prefixes:** tables are renamed to the receiving site's prefix, and every name WordPress stores with the prefix inside it is rewritten to match: the `{prefix}user_roles` option and the `{prefix}capabilities`, `{prefix}user_level` and other prefixed user meta keys (and per-site ones on multisite). Without this nobody can log in after moving between sites with different prefixes.
- **Charsets and collations:** a table definition using a collation the receiving database doesn't have (e.g. MySQL 8's `utf8mb4_0900_ai_ci` going to MariaDB or MySQL 5.7) is rebuilt with the closest one it has (`utf8mb4_unicode_520_ci`, then `utf8mb4_unicode_ci`), and listed on the plan. Only a charset with no safe equivalent stops the job, in the Check step.
- **Disk space:** many shared hosts report the whole server's free space, not the account's quota. The Check step uses the host's figure where it is meaningful, and otherwise writes and removes a test file of the size needed in the staging folder, so a full quota stops the job before it starts.
- **Database permissions:** the Check step confirms the receiving site's database user can create, alter, rename and drop tables, by doing it to an empty test table, so a missing permission stops the job before anything is written.
- **Reading rows:** by primary key ranges (`WHERE pk > last ORDER BY pk LIMIT n`), which stays fast on big tables where `OFFSET` doesn't. Tables without a primary key are read whole if small, otherwise by `OFFSET` with a warning that rows changed during the read may be missed.
- **Very large values:** a single value bigger than the chunk's size limit (a huge option or post) is sent in pieces and put back together before it is written. One bigger than the receiving database's `max_allowed_packet` stops the job in the Plan step, naming the table, row and the setting to raise.
- **A site that changes while it is read:** a pull from a busy live site can't be one database transaction across many requests, so an order or comment written during the read may arrive without some of its meta. The Plan step records each table's row count and the Verify step reports any table that grew while it was read, so it can be pulled again.
- **Row format:** JSON lines inside the encrypted body: one array per row, strings as strings, `null` as `null`, and any value that isn't valid UTF-8 (binary columns, broken encodings) as `{"b64": "…"}` so nothing is changed by the trip (ADR 0004). The receiving site writes them with prepared multi-row `INSERT`s (T5.1).
- **Find and replace** runs on the receiving site, on each row, before it is written (F1–F5, ADR 0005). Exports and imports use the same code, so a pull, an import and find and replace on its own can't behave differently.
- **Excluded always:** this plugin's own tables and the receiving site's own settings for it (S4).
- **Swap (S1):** one `RENAME TABLE live TO backup, temp TO live, …` statement for every table in the job. MySQL and MariaDB run a multi-table rename as one atomic operation: either every table moves or none does. The old tables become the backup under a backup prefix unique to the job (so several backups can exist until R6 removes them) at no cost in time, so "backup first" (S2) needs no copy. Disk space is checked for both sets before the job starts (S6).
- **Rollback (S3):** the same rename the other way. Tables the job created that didn't exist before are dropped; backups older than the R6 period are dropped by the daily clean-up.
- **What the receiving site keeps (S4):** before the swap, the receiving site's address (`siteurl`, `home`), this plugin's options, and the chosen options (active plugins, blog visibility, any listed by the person) are copied from its live tables into the temp tables. **This plugin is always kept active** in the incoming `active_plugins`, whatever the sending site had, or the receiving site would lose the plugin half-way through the job, before the After step and rollback could run.
- **Staying logged in (S5):** after the swap, if the person's login exists in the new users table, the final response sets a fresh login cookie for it; otherwise the screen names the administrator logins that now exist.

### Leaving data out and keeping the receiving site's copies (B2, B3, M1)

- Row filters are applied on the serving site as rows are read: post types, revisions, transients, spam and trashed comments, trashed posts, orphaned meta, expired data (B3). Their meta, comments and term relationships follow them.
- When a post type is left out, the receiving site's copies are kept by default (B2): its temp tables are first filled with the receiving site's own rows of that type (and their meta and term relationships), then the incoming rows are added. The kept rows are copied table to table and never go through find and replace. An incoming ID that is already used by a kept row is a clash, handled with the merge's renumbering and reference registry (see Merging), and listed. Deleting the receiving site's copies is an explicit choice on the confirmation.

### Backups (B6, S2)

- The tables a job replaces are always backed up by the swap's rename (no copy).
- "Back up all tables" or "chosen tables" also copies the other tables before the swap (`CREATE TABLE … LIKE`, then rows in chunks), into the backup prefix.
- Files being replaced move to the file backup folder during the swap (no copy). Both are kept as R6 says and listed with their size on the plugin's screen.

## Find and replace

([ADR 0005](decisions/0005-find-and-replace-engine.md))

- **Pairs:** the address and path pairs (F1) are generated from both sites' `home`, `siteurl` and `ABSPATH`, in every form: with and without `www`, `http`/`https`, protocol-relative, JSON-escaped (`\/`), URL-encoded. Where a site's uploads folder has its own address (a custom `UPLOADS` setting or a media subdomain), that address gets its own pair. Custom pairs (F2) follow, each optionally a regular expression or case-sensitive.
- **Engine:** each value is checked in order: serialised PHP, JSON, base64 holding serialised data or JSON, then plain text. Serialised values are edited by the plugin's own parser, which walks the serialised text, replaces inside strings (recursively, for serialised strings inside serialised strings) and rewrites each string's length, without ever creating a PHP object (T5.4). JSON is decoded to arrays, replaced and encoded again with the original escaping style. A value that can't be parsed safely is left as it is and listed (F3).
- **Skips:** GUIDs unless chosen (B4), chosen columns (B5), and the plugin's own data.
- **Preview (F5):** the same engine in counting mode over a sample of rows, listing tables, rows and examples, without writing.
- **Tests:** a corpus of real values (page builders, ACF, WooCommerce, widgets, Yoast, nested and broken serialised data), each with its expected output, run in CI.

## Files

([ADR 0006](decisions/0006-file-comparison-and-transfer.md))

- **Parts:** media (uploads), themes, plugins, must-use plugins, other `wp-content` files, root files (M2–M7). Each part has a base folder; every path is checked to be inside it (T6.1).
- **Manifest:** each site walks its parts in chunks and lists path, size, modification time and SHA-256. Hashes are kept in a cache table keyed by path, size and modification time, so only new or changed files are hashed again; a large media library is hashed once, not on every run.
- **Links:** on the serving site, a symbolic link that points inside WordPress's folder is followed; one that points outside it is never followed and is listed as skipped, so a link can't be used to read files elsewhere on the server (T6.1).
- **Upper and lower case:** macOS (Local) treats `Photo.jpg` and `photo.jpg` as the same file; Linux hosts don't. Paths that would collide on the receiving site are found in the Plan step and listed, rather than one silently overwriting the other.
- **Compare (M9):** paths only on the serving site are new; same path, different size or hash is changed; only on the receiving site is extra (deleted there only with M10). The list can be reviewed and edited before sending.
- **Ignore rules (M8):** gitignore syntax (`*`, `**`, `?`, `[…]`, `!`, trailing `/`), matched by the plugin's own matcher. Rules come from, in order: the site's starting rules (M8c), the connection's and site's defaults, the profile (adding or replacing, M8a), then `.migrateignore` and optionally `.gitignore` in each folder (M8b). Each excluded path records which rule excluded it, for M8d.
- **Transfer:** small files are packed many to a request; large files go in ranges (starting at 2 MB, adapting), each range hashed, so a dropped connection resumes from the last range. Files land in the receiving site's staging folder (T7.1) on the same disk as `wp-content`, so moving them into place is a rename, not a copy.
- **Swap:** a journal lists each move (live file to backup, staged file to live). Moves run in order and the journal records each one, so a job that stops part-way can finish or undo the moves on resume. The database and file swaps happen in the same step; if the file moves fail, the database rename is reversed.
- **Never touched:** this plugin's folder and its must-use plugin (M4, T6.2). Media never accepts PHP-runnable files (T6.3).

## Merging

([ADR 0007](decisions/0007-three-way-merge.md))

- **Comparable hashes:** the same post holds different addresses on each site (find and replace changed them), so each site hashes a row after swapping its own address and path forms for a fixed placeholder. Two rows with the same content on both sites then have the same hash, whatever their addresses.
- **Baseline (X2):** a hash per row (by table and key) and per file, kept on both sites for each connection. A row's baseline is updated only when, at the end of a job, both sites hold the same content for it. So after a pull or push the moved rows are in step; after a merge, only the rows that now match on both sites move on, and rows where the receiving site kept its own change keep their old baseline. Writing baselines changes no site content, so it is allowed whenever the connection is.
- **Classify:** for each row and file, compare base, this side and that side: unchanged, changed on one side (take it, X3), changed on both (conflict, X4, unless both made the same change), new on both with the same key (clash), deleted on one side (X6).
- **No baseline yet** (the first merge between two sites): anything that differs is a conflict. For posts and comments, whose modified dates are known, "the newer one" can be chosen for all of them at once.
- **Row identity:** tables have a registry entry that says how to identify a row: the unique natural key where one exists (`option_name`, `user_login`, term slug and taxonomy), otherwise the primary key. Core tables, WooCommerce and ACF are in the registry; other plugins' tables use their primary key and their clashes are conflicts, never renumbered, because their references are unknown.
- **Renumbering (X5):** new posts, terms, comments, users and attachments that clash get new IDs above the higher `AUTO_INCREMENT` of the two sites. A reference registry rewrites every place they are used: ID columns (`post_parent`, `comment_post_ID`, `object_id` and the like), known meta (`_thumbnail_id`, menu items, WooCommerce galleries, ACF image, file, post object, relationship and gallery fields read from their field definitions), and content (block attributes such as `"id"` and `"mediaId"`, `wp-image-N` classes, `[gallery ids=…]`, `?p=N` links). A media file added on both sites at the same path with different content is renamed (`photo-1.jpg`, as WordPress does), and its attachment data and every use of its address are updated. A reference that can't be identified safely is listed (X5).
- **Result:** the merged rows are written into temp tables on the receiving site and swapped in exactly like a pull (X8). The other site is untouched.

## Export, import and the installer

([ADR 0008](decisions/0008-export-archive-formats.md), [ADR 0009](decisions/0009-blank-server-installer.md))

- **Formats:**
  - **ZIP** (B9, E1): `database.sql` (uncompressed) and `wp-content/` at the root, plus root files and core if chosen, and a `honeill-site-migration.json` manifest. This is what Local imports by drag and drop (it needs a `wp-content` folder and an uncompressed `.sql` file at the root). Optionally password-encrypted only when Local compatibility isn't needed (T7.4).
  - **Encrypted archive** (`.hsm`): the same contents in an encrypted stream format (key from the export password with Argon2id). Used with the installer (T9.2), and for any export the person wants encrypted.
  - **SQL** (B11, E1): `.sql` or `.sql.gz`.
- **Writing a ZIP:** the plugin's own streaming writer appends entries chunk by chunk across requests and writes the central directory at the end (ZIP64 for archives over 4 GB). `ZipArchive` rewrites the whole archive every time it is closed, so it can't build a large archive across many requests.
- **Import (E2, E3):** uploads in chunks that resume, or an archive read from a folder on the server. The archive is read in chunks; SQL goes through the allow-list parser (T5.3) into temp tables, then the same find and replace, checks and swap as a pull.
- **Installer (E4, E4a):** one PHP file generated at export time with a random name (T9.1). It holds the parts of the plugin it needs (the SQL parser, find and replace, the archive reader), copied in when the file is generated, so it depends on nothing else. It walks the person through the password, database details and new address, then runs the same steps in chunks from the browser, and deletes itself (T9).

## Settings, switches and profiles

- **Switches (C5, C7):** one map of every action and part per direction, stored per site. A constant `HONEILL_SM_DISABLE` (a list) in `wp-config.php`, and a filter, can turn any of them off; those show as locked (C7a). The exchange endpoint checks the map on every request (C7b, T4.2). Accepting pushes and serving pulls start off (T4.1).
- **Connections (C6):** saved by name; keys and basic-auth passwords encrypted with a key derived from the `wp-config.php` salts (T1.3). If the salts are missing or still the sample text, the Check step warns and links to WordPress's salt generator, because the encryption at rest would be weak.
- **Profiles (W1–W1d):** every choice in a job, saved by name. Running one goes through Check and Confirm again (W1a). Profiles export as JSON without keys or passwords (W1d); imported profiles are validated against the profile schema (T5.5).

## Progress

- **Counted before starting (P1):** the Plan step counts rows per table exactly and bytes per file exactly. Each step's bar is units done of units planned: rows for the database (shown with the table's size, marked "about", from MySQL's table statistics), bytes for files.
- **Estimates:** no time estimate until a step has run for 30 seconds and done 5% of its units; then from the last two minutes' rate, not the average since the start.
- **Screen readers:** a polite live region announces the step and every 10% (WCAG 2.2 AA).

## What is stored

Provisional prefix `honeill_sm_` (fixed at scaffolding).

| Where | Name | Holds |
|---|---|---|
| Table | `{prefix}honeill_sm_jobs` | Jobs and history (P4): plan, steps, cursors, counters, result, swap journal |
| Table | `{prefix}honeill_sm_nonces` | Seen nonces until they expire (T2.2) |
| Table | `{prefix}honeill_sm_hashes` | File hash cache: path, size, modified time, hash |
| Table | `{prefix}honeill_sm_baselines` | Merge baselines per connection: key and hash per row and file (X2) |
| Table | `{prefix}honeill_sm_log` | The shared logger |
| Option | `honeill_sm_settings`, `_switches`, `_connections`, `_profiles`, `_ignore_defaults` | Settings, switches, encrypted connections, profiles, ignore rules (not autoloaded except settings) |
| Folder | outside the web root, or `uploads/honeill-sm-{32 random}/` | Staging, backups of files, exports (T7.1) |
| Must-use plugin | `honeill-site-migration-compat.php` | Compatibility mode (T3.2) |

Uninstall removes all of it, including backup tables under the backup prefix.

## Other requirements

- **Push and pull from either site (C2):** both sites run the same code; the initiating site picks the direction, and the conductor rule (Roles) decides who makes the requests.
- **Parts (M3, M5, M6, B10):** themes (all, changed, active and parent, chosen), must-use plugins and other `wp-content` files are parts like media; WordPress core files are a part only in exports.
- **History and recent jobs (B8, P4):** every job stays in the jobs table; the last 10 can be saved as a profile in one click.
- **Profiles list (W1b):** edit, duplicate, rename, delete; shows connection, direction, last run and result from the jobs table.
- **Logs (P3):** the shared logger, plus a per-job log in the job row, downloadable with keys, passwords, nonces and signatures removed (T11.1).
- **WP-CLI (B13, W2):** `wp honeill-sm push|pull|merge|export|import|find-replace|rollback|profile|log`, the same options as the screen, the same switches and confirmation (`--yes` to skip, T8.4); runs jobs with the WP-CLI driver.
- **Developer hooks (W5):** `honeill_sm_before_step` and `honeill_sm_after_step` actions for every step, filters for switches, ignore rules, preserved options, find-and-replace pairs and the merge registries; listed as public API in the README.
- **Find and replace on its own (F4):** a job with only the database steps, reading and writing the same site.

## Where each security control lives

| Controls | Where |
|---|---|
| T1 keys | `keys.php`: 256-bit keys, HKDF subkeys, at-rest encryption from the salts, regenerate (stops jobs using the old key), never logged or exported |
| T2 requests | `exchange.php` (ADR 0002) |
| T3 endpoint | `exchange.php` route; `mu-plugin/compat.php` verifies before limiting plugins; failed-signature slow-down by keyed hash of the address, never stored |
| T4 switches | `switches.php`; `wp-config.php` serving off; optional allowed addresses; history and email in `jobs.php` |
| T5 incoming data | `db-write.php`, `schema.php`, `sql-parser.php`, `serialised.php`; profiles and ignore files validated |
| T6 files | `files.php`, `file-swap.php`, `zip.php` |
| T7 files on disk | storage folder checked for web access at start-up, `0600`/`0700`, downloads through PHP, encrypted exports and backups, clean-up |
| T8 admins | `manage_options` (super admins on multisite) on every screen, AJAX and REST call; nonces; typed address for production; WP-CLI confirmation |
| T9 installer | `installer.php` and `installer/shell.php` (ADR 0009): lock-out after 5 tries, session lock, refuses on installed sites, self-delete with check, HTTP warning |
| T10 outbound | `exchange.php` client: same-host redirects, size and time caps, basic auth only to its host |
| T11 logs | logger and job log redaction; generic refusal to unsigned callers; telemetry counts only |
| T12 availability | job lease (one job per site), swap only after checks, capped request sizes |
| T13 supply chain | no runtime dependencies; workspace repository controls; WordPress.org two-factor; `wp-release` |

## Code layout

The plugin standard's layout (§8.5): the main file, `includes/` with one area per file, the shared `logger.php`, `telemetry.php`, `upgrade.php` and `help.php`, `assets/`, `tests/`. Final classes each own one area's state, as the standard allows; none over about 800 lines:

| File | Area |
|---|---|
| `includes/jobs.php` | Jobs, steps, chunks, leases, drivers |
| `includes/exchange.php` | Envelope, signing, encryption, the REST route, the client |
| `includes/keys.php` | Keys, subkeys, encryption at rest |
| `includes/switches.php` | The switch map, constants and filter |
| `includes/db-read.php`, `db-write.php`, `db-swap.php` | Reading rows, writing to temp tables, swap and rollback |
| `includes/schema.php` | Parsing and rebuilding table definitions |
| `includes/sql-parser.php` | The SQL allow-list parser (imports, installer) |
| `includes/replace.php`, `serialised.php` | Find and replace, the serialised-data parser |
| `includes/files.php`, `ignore.php`, `file-swap.php` | Manifests and transfer, ignore rules, the journalled swap |
| `includes/merge.php`, `merge-registry.php` | Classifying, renumbering, the registries |
| `includes/zip.php`, `archive.php`, `installer.php` | The ZIP writer and reader, the encrypted archive, building the installer |
| `includes/checks.php`, `errors.php` | Pre-flight checks, known failures and their fixes |
| `includes/screen-*.php`, `cli.php`, `help.php` | Screens, WP-CLI (`wp honeill-sm`), Help tab |
| `mu-plugin/compat.php` | Compatibility mode |

## Testing

- **Without WordPress, in CI (`tests/run.php`):** the serialised parser and find and replace corpus, the SQL parser corpus (accepted and refused), path checks, ignore-rule matching, the envelope (every T2 case), the ZIP writer (read back with `ZipArchive` and `unzip`), the encrypted archive, merge classification and renumbering on fixture data.
- **With WordPress:** two sites on staging, plus Local, for every requirement's acceptance criteria, and the R5 benchmark against WP Migrate on a generated site (`docs/benchmarks.md`). Whether CI also runs two WordPress sites in containers is decided at scaffolding (a new dependency, so Hayden's call).
- **Security:** the tests listed in the threat model, then the review in `docs/security-review.md` before 1.0.0.

## Milestones

In order: 1 connection and transport, 2 database, 3 find and replace, 4 safety (swap, backup, rollback), 5 files, 6 merging, 7 export, import and installer, 8 WP-CLI and profiles, 9 multisite, 10 hardening, benchmark and security review. Multisite (B12) gets its own ADR at the start of milestone 9, once the single-site steps exist: subsite tables are mapped between prefixes, and users are merged into the network's shared tables rather than replaced.
