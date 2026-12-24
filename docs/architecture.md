# Honeill Site Migration: architecture

- **Stage:** Architecture (signed off by Hayden, 2026-12-20, after three independent reviews) · **Last updated:** 2026-12-20
- **Meets:** [requirements](requirements.md) and [threat model](threat-model.md), both signed off on 2026-12-20 including the changes after three independent reviews. IDs (B, C, M, F, E, S, R, P, W, X, T) are referred to throughout.
- **Standard:** workspace [WordPress plugin standard](https://github.com/haydenoneill/personal-workspace/blob/main/docs/wordpress-plugin-standard.md) and ADR 0013.
- **Decisions:** [docs/decisions/](decisions/). Anything marked **spike** is confirmed on real hosts in milestone 1 before code depends on it.

## Overview

```
 Site A                                                     Site B
 Screen / WP-CLI ── job ──▶ Conductor ══ signed, encrypted ══▶ Exchange endpoint (one REST route)
                           (transfers in   requests            │ size, version, time, signature,
                            chunks,        ◀══ signed ═════════╡ nonce, lease, switches, decrypt
                            resumable)        responses        ▼
                                                    Receiving site: temp tables, staging,
                                                    find and replace, checks, drift, then
                                                    COMMIT from a journal under maintenance  
                                                    (renames tables and code folders, seconds)
   Database: raw bytes ─▶ find and replace ─▶ temp tables (own prefix) ─▶ one RENAME
   Files: manifests (both sides, ignore rules both sides) ─▶ staging (final permissions)
          ─▶ code folders swapped whole, media moved by journal
   Old tables and files are the backup; rollback swaps them back.
```

Every action is a **job** of **steps**, each done in **chunks** that fit one PHP request. The conductor drives transfers; everything that changes the receiving site's live data is done by the receiving site itself.

## Roles, connections and pairing

- **Initiating site:** where the job was started; owns its profile and history entry.
- **Conductor:** makes the transfer requests. Normally the initiating site; for a push carried as a pull (R7b), the receiving site. Local sites that live can't reach are always the conductor (C3).
- **Serving site:** read from. **Receiving site:** written to; it alone decides what it accepts and does find and replace, checks, commit and rollback.
- **Pairing (C1, C5, T4.1, T1.1):** a site shows a **pairing code** (single use, expires in 30 minutes) holding its own canonical address and at least 128 random bits. The administrator enters it on the other site, which makes the request (so the code is shown on the site that can be reached, C3). Both sites do an X25519 key exchange (`sodium_crypto_kx`) and authenticate the whole exchange with a key derived from the code; that authentication is the pairing request's signature (T3.1). The **connection secret** is derived from the key exchange, the code and the exchange's transcript, and is never sent: someone who saw the traffic (a CDN) and later finds the code still can't work it out. Pairing attempts are rate-limited (T3.4). Both screens show the other site's verified address and an 80-bit check string from a commitment-based exchange, confirmed by typing the whole string shown on the other site (T1.7), before any permission can be turned on. The code is then dead. Each site lists its connections by name, secrets and basic-auth passwords encrypted at rest (C6); each can be revoked or re-paired on its own (C5).
- **What a connection may do:** on each site, per connection, "accept pushes from this site" and "serve pulls to this site", both off until that site's administrator turns them on (T4.1), and optionally a list of addresses allowed to use it (T4.4, proxy-aware as T3.4). Site-wide switches (C7) then limit actions and parts for every connection.
- **A push carried as a pull (R7b) is a push** for every permission, switch, alert and confirmation: it needs the receiving site's "accept pushes" and the sending site's "serve pulls". The receiving site checks its own setting when told to conduct and on every chunk.
- **One job per site (T12.1):** a site takes part in one job at a time, serving or receiving: the job row with a live lease is the site's lock, and the commit additionally holds a database lock (below).
- **Canonical address (C1):** connecting does a GET discovery and shows any redirect's destination for the administrator to confirm; the address the site reports for itself (`home`, REST URL) is stored. Exchange POSTs never follow redirects (T10.1).

## Jobs, steps and chunks

([ADR 0001](decisions/0001-resumable-jobs-and-drivers.md), [ADR 0011](decisions/0011-receiving-site-commit.md))

- **State in tables:** `jobs`, `job_steps` (cursors), `manifest`, `journal`, `id_map`, `baselines`. Nothing large is rewritten per chunk; comparisons are SQL joins.
- **Chunks** work from a saved cursor within a budget, save it and return. Every chunk is safe to repeat:
  - keyed tables: upserts; the affected-rows count tells a new row (1) from an update (2), and a 2 outside a retry means two incoming rows collided on a unique key, which stops the job naming the row;
  - tables without a unique key: the applied **row offset** is stored in the same transaction as the insert, so a retry with a different chunk size skips exactly what was applied;
  - very large values appended with `… WHERE pk = ? AND LENGTH(col) = :offset`, so a repeated piece is ignored;
  - file ranges written by offset.
- **Budget:** time (5 → 20 s, capped at a third of the lower `max_execution_time` and 90 s end to end) and size (a quarter of the lower `memory_limit`, below the measured body limit).
- **Leases and fencing:** taking over a job increments its lease generation; cursor updates and each chunk's writes check it in the same transaction; every exchange request carries it and the receiving site refuses lower generations (T12.4).
- **Drivers:**
  - **The open screen.**
  - **Background (R3):** `fastcgi_finish_request()`/`litespeed_finish_request()` where available; otherwise a signed self-request through the exchange route (T3.5), 1-second connect timeout, certificate checks off for that request only (the one exception to T2.5, T3.5). Behind Cloudflare, the site's own address must be in the R7a rule too; the screen says so.
  - **WP-Cron:** scheduled only while a job exists; plus a lapsed-job check on the plugin's screens and on every exchange request.
  - **WP-CLI:** a loop in one process.
- **Cancel** before the commit leaves the receiving site untouched and removes temp data.
- **Abandoned jobs:** after 24 hours without activity, the receiving site removes their temp tables and staging, except jobs waiting for the person (conflicts, "Commit anyway").
- **Updates held:** automatic updates of WordPress, plugins and themes are held (`automatic_updater_disabled`) only while chunks or the commit are actually running, never while a job waits for the person; Plan records versions and a change since then makes the job plan again.
- **Version skew:** protocol version in every envelope; a mismatch stops at the handshake naming which site to update.
- **Plugins loaded:** Check and Plan run with all plugins loaded, so other plugins' filters (ignore rules, pairs, registries) apply; their results are stored in the job. Transfer chunks run under compatibility mode. After runs with all plugins loaded.

### Steps of a push or pull

| # | Step | Where | What happens | Requirements |
|---|---|---|---|---|
| 1 | Connect | both | Handshake: protocol version, WordPress and PHP versions, `db_version`, prefix, limits, clocks, switches, largest body each way (probed) | C1, C3, T2.2, T4 |
| 2 | Check | both | S6 plus: database permissions (on an empty test table), `sodium` extension, that `.maintenance` and the code folders can be written (otherwise commits, or code parts, are refused with the reason), `DISALLOW_FILE_MODS` (treated as code-locked switches for code parts and root files, C7a), `max_user_connections`, an unsupported database layer (SQLite drop-in, HyperDB or LudicrousDB whose primary isn't `DB_HOST`, NDB or Galera clusters), filesystem case and Unicode behaviour (probe), storage on the same device as each part, `db_version` not newer than the receiving core, active plugins' "Requires PHP" and "Requires at least", foreign keys and triggers, salts not sample text, other installs sharing the database | S6, W1c |
| 3 | Plan | both | Row counts, file manifests on both sides, ignore rules on both sides, compare, collation mapping, merge classification, the find-and-replace patterns compiled (a pattern that can't compile stops the job here) | M0–M10, P1, X2–X7 |
| 4 | Confirm | initiating | Counts, sizes, database growth, what rules left out, what is overwritten, how far post and order numbers will jump (merges and kept rows), the receiving site's address (typed for any job writing into production; notes that sites without an environment type count as production, and on multisite that the whole network shows the maintenance page during the commit). After confirming, ID blocks are reserved | S7, T8.3 |
| 5 | Database | both | Rows read as raw bytes, sent, replaced, written to temp tables; row counts checked per chunk | M1, F1–F3, S1 |
| 6 | Files | both | Into staging with final permissions; whole-file check (ADR 0006) | M2–M9 |
| 7 | Verify | receiving | Rows written equal rows sent; files equal their checks; tables that grew on the serving site reported | S1, P2 |
| 8 | Drift | receiving | Changes on the receiving site since Plan, measured (see Drift and the commit) | S1 |
| 9 | Keep | receiving | S4 items copied into temp tables | S4 |
| 10 | Commit | receiving | Time-budgeted requests from the journal, under maintenance, rename tables and code folders (ADR 0011) | S1, S2 |
| 11 | After | receiving | All plugins loaded: object cache flushed again (a request that was running during the commit can write old values back), caches including host and CDN caches through their plugins (SiteGround, LiteSpeed, Cloudflare, Varnish), permalinks, page-builder CSS, OPcache, term counts, chosen actions, history, baselines, alerts, sign-in hand-over | W3, S5, P4, P5, X2, T4.5 |
| 12 | Clean up | receiving | Temp data now; backups as R6 (R6) | R6, T7.5 |

Export, import, find and replace on its own, merge and rollback use the subset they need.

### Drift and the commit (S1, ADR 0011)

- **Before the commit (outside maintenance):**
  - **Overwrites:** each swapped table, except volatile data (cron, transients, `rewrite_rules`, sessions, Action Scheduler), is compared with the Plan snapshot: new keys and newer dates (`post_modified_gmt`, `comment_date_gmt`, `user_registered`, order dates). If anything changed, the job waits and shows it, with the site fully open. "Commit anyway" commits; whatever the final check then finds is recorded in the job's history, and it doesn't ask again.
  - **Merges:** the receiving site's swapped tables are re-hashed in a chunked pass and re-classified, so edits without dates (options, meta, terms) are seen too.
  - **Kept rows (B2):** rows of left-out types with keys above the snapshot are copied again.
- **The commit (ADR 0011):** run by the receiving site from its journal, holding a database lock named for its own database and prefix (`GET_LOCK('hsm_' + SHA1(database + ':' + prefix), 0)`, so unrelated sites on the same MySQL server never share it), on the plugin's own, non-persistent connection (released by MySQL if the process dies). It is time-budgeted: before each journal entry it checks the budget, and if needed ends the request and continues in the next, so the commit never depends on one PHP request surviving.
  1. **Intent:** the renames, folder swaps, media moves and counter settings are written to the journal.
  2. **Maintenance:** the plugin writes WordPress's `.maintenance` file with its own marker inside (it refuses to start if a `.maintenance` it didn't write exists, and only ever deletes its own). Every new request, reads included, gets the standard "briefly unavailable" page. The file sets its start time from a heartbeat file that the commit touches at every journal entry, so if the commit stops, maintenance ends about a minute after the last heartbeat, not ten. WP-CLI ignores `.maintenance`, so the must-use plugin makes WP-CLI and cron runs that start during the commit wait.
  3. **Quiet:** it waits up to 10 seconds for other requests already running against the database (other non-idle sessions of the same database user on this database) to finish, because `.maintenance` only stops requests that start after it.
  4. **Last drift check:** new keys and dates only; rows found are copied in for merges and kept rows, and recorded for overwrites. If there are more than a few thousand, maintenance is lifted, another drift pass runs with the site open, and the commit starts again.
  5. **Counters:** every swapped temp table, overwrite or merge, gets the larger of its own `AUTO_INCREMENT` and the live table's; if any live row now sits inside a reserved ID block, the commit stops ("renumber needed") and goes back to the drift pass.
  6. **Rename:** the database `RENAME` (live to backup first, then temp to live, in one statement), with `lock_wait_timeout = 2` (MariaDB `WAIT 2`), up to 5 tries.
  7. **Code and media:** the code folders swapped with two renames each; media replacements and M10 deletions moved by the journal.
  8. **Caches:** object cache flushed; OPcache invalidated for replaced PHP files; page caches purged through the same host and CDN purges After uses, so cached pages stop showing the old site straight away rather than only once After runs ([spike 02](spikes/02-maintenance-commit.md)).
  9. **Done:** `.maintenance` removed.
- **The conductor during the commit:** it recognises WordPress's maintenance page from the receiving site of its own job and polls every 2–5 seconds, ignoring the page's `Retry-After: 600`; it never treats it as a host block.
- **Media that is new** (paths that don't exist yet) is moved in before the commit through the journal, refusing to overwrite anything that appeared meanwhile, and removed again on cancel or failure.
- **After the commit:** backup tables are scanned for rows newer than the last drift check, and the new live tables for keys that weren't in the incoming or merged data (written by a request that was still running); anything found is reported, so nothing is lost silently.
- **Recovery:** the must-use plugin, which loads before other plugins on every kind of request, checks the journal and finishes or reverses an interrupted commit under the same lock. The must-use plugin is therefore required for any job that commits (Check refuses otherwise).
- **Rollback:** the same procedure in reverse; it first shows how many rows have been written since the commit.

## Talking between sites

([ADR 0002](decisions/0002-exchange-protocol.md))

- **Route:** `POST /wp-json/honeill-site-migration/v1/exchange` (and `?rest_route=`).
- **Encoding:** `application/json` body with the ciphertext base64-encoded (accepted by common web-application firewall rules, unlike `application/octet-stream`); `multipart/form-data` fallback found at the handshake; responses `application/json`.
- **Signed headers:** protocol version, connection ID, direction, receiving site's address, timestamp, **replay nonce** (128-bit, stored), job ID, lease generation, operation, part; HMAC-SHA-256 over these, the route and the body hash.
- **Body:** deflate (not for compressed types), then XChaCha20-Poly1305 with a fresh random 192-bit **AEAD nonce**, under per-direction subkeys (HKDF `req`/`resp`), associated data = the signed headers. A response's associated data also holds its request's replay nonce and operation, so an old response can't be replayed (T2.3). Requires the `sodium` extension (Compatibility).
- **Checks in order:** size, version, timestamp, signature, replay nonce, lease generation, connection permission and switches, decrypt.
- **Size:** the handshake probes the largest body each way; `413` shrinks and retries; pushes start at 512 KB.
- **Compatibility mode (B7):** the must-use plugin verifies the signature, then limits plugins. If `mu-plugins` isn't writable, transfers run without compatibility mode, but jobs that commit are refused (the must-use plugin does commit recovery).
- **Client:** WordPress's HTTP API (`WpOrg\Requests\Requests`), certificates checked except to local development addresses, no redirects on exchange, caps on size and time, basic auth (C4), up to three file requests at once.
- **Retries (R2):** back-off 2–32 s, `Retry-After` honoured; firewall blocks named (R7, R7a), `413` handled as above.
- **Rate limiting:** proxy-aware (`CF-Connecting-IP` only from Cloudflare's ranges); immediate `429`.
- **Failures (P2):** one table of known failures with detection, fix and Help-tab entry.

## Database

([ADR 0003](decisions/0003-database-temp-tables-and-atomic-swap.md), [ADR 0004](decisions/0004-row-transfer-format.md))

### Connection and bytes

- The plugin opens **its own connection** with WordPress's own connection code (`new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST)`, so ports, sockets, IPv6 and `MYSQL_CLIENT_FLAGS` work as they do for WordPress; a `p:` persistent prefix is stripped), then sets `SET NAMES binary` and one explicit `sql_mode`: `STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,NO_AUTO_VALUE_ON_ZERO` (no zero-date rules, since WordPress's own tables use zero dates; the installer uses the same mode). Rows are read and written on it, so values are the stored bytes both ways, and WordPress's own connection is never changed. It is opened only in requests that move rows or commit and closed at the end of the chunk, so a site's connection limit is not used up. **Spike:** byte round trips for `latin1` tables holding UTF-8.
- **MySQL `JSON` columns** can't take binary-charset values, so they are written with `CONVERT(? USING utf8mb4)` and compared as JSON; MySQL normalises them, so they are the one exception to "stored bytes both ways".
- Reads are unbuffered on this connection only; nothing else uses it.
- **Keyset paging:** `pk > :last`, composite keys expanded; the cursor is compared in the key column's own collation (`pk > CONVERT(? USING charset) COLLATE collation`), so the comparison matches `ORDER BY` and uses the index; text keys with mixed case and accents are in the tests. Tables without a key by `OFFSET`, with the row-offset rule above and a warning.
- **Generated columns** left out of reads and inserts; `BIT`, floating and `DECIMAL` types read exactly.
- **Very large values:** sent in pieces, appended idempotently (above); find and replace then runs on the assembled value in its own chunk if it fits within about a sixth of `memory_limit`, otherwise the value is left unchanged and listed (F3). Values over the receiving `max_allowed_packet` are found per chunk and stop the job naming the setting.

### Table definitions and names

- Rebuilt from an allow-list written from real schemas (core, WooCommerce, Action Scheduler, Yoast, Rank Math, Wordfence, Gravity Forms, WPML).
- **Collations:** full two-way mapping (`utf8mb4_0900_*`, `utf8mb4_uca1400_*`, `unicode_520`, `unicode`); unique-key collisions caught on write by the affected-rows rule, and in Plan where the serving site supports the target collation.
- **JSON columns:** mapped between MySQL `JSON` and MariaDB's `LONGTEXT` with `json_valid()`; compared as JSON.
- **Foreign keys:** constraint names get a job suffix (any earlier suffix stripped first); tables referencing a swapped table join the job.
- **Triggers and views** on swapped tables: listed in Check with a warning.
- **Temp tables are InnoDB** whatever the source engine (a MyISAM table is converted and listed), so row offsets and inserts share a transaction.
- **Own prefixes:** temp tables `hsmt{job}_…` and backups `hsmb{job}_…`, never starting with the site's prefix (Check refuses a site prefix that would make them collide); excluded from every table list, export and pull. Names over 64 characters are hashed short and recorded.
- **`AUTO_INCREMENT`:** for every swapped table, overwrite or merge, set during the commit to the larger of the temp table's own counter and the live table's current one, so order numbers never go backwards or reuse an ID; `information_schema_stats_expiry = 0` is set wherever sizes are read on MySQL 8 and later (MariaDB doesn't have it).

### Prefixes, own data and shared databases

- **Different prefixes:** tables renamed to the receiving prefix; an explicit list of WordPress's prefixed names rewritten (`{prefix}user_roles`; `{prefix}capabilities`, `{prefix}user_level`, `{prefix}user-settings`, `{prefix}user-settings-time`, `{prefix}dashboard_quick_press_last_post_id`, `{prefix}persisted_preferences`; `{prefix}{blog_id}_` forms on multisite), extendable by filter.
- **Own data:** this plugin's options and tables are never read on the serving site and are kept on the receiving site.
- **Shared databases:** another install's tables under a longer prefix are detected; Check asks which tables are this site's.

### What the receiving site keeps (S4)

- Its address (`home`, `siteurl`), this plugin's options, `admin_email` and `new_admin_email`, and the chosen options (blog visibility, active plugins, any listed).
- **This plugin always stays active:** its own basename is added to the incoming `active_plugins` (or `active_sitewide_plugins` on multisite) whatever the sending site had, so the receiving site never loses the plugin during After or rollback.

### Backups and rollback (S2, S3, R6)

- Replaced tables become the job's `hsmb…` backup with no copy; "all tables" or chosen tables also copied (B6). Database backups are protected by the database credentials (T7.4).
- At most 2 backups per site (setting 1–5), each up to 7 days, whichever first.
- Rollback: the commit procedure in reverse, under maintenance; it also deletes that job's baselines and ID-map rows on its site and marks the connection's baselines as needing a fresh start (ADR 0007).

### Leaving data out (B2, B3, M1)

- Row filters (B3) on the serving site; children follow their parents.
- **Kept rows (B2):** the receiving site's rows of left-out types, and their children, are copied into the temp tables with their IDs unchanged (no find and replace). Their references are assumed to point at the same IDs in the incoming data; references that point at nothing in the incoming data are listed on the plan. Incoming rows whose IDs clash with kept rows are renumbered from the reserved ID block (ADR 0010) and listed. New kept rows are re-copied before the commit (Drift). Term counts recounted in After.
- **"Only tables that changed" (M1):** each side compares a chunked digest of each table with its own digest from the last job with that connection; a table changed on either side is sent. The first job sends all chosen tables.

### Staying logged in (S5, T14)

- For **pulls** (the person's own site is the receiving site): the commit mints a one-time **sign-in token** (random, stored hashed in the plugin's table with the person's login and tied to a cookie set on the person's browser when they started the job, valid 15 minutes, single use).
- After the commit, the screen exchanges it: if the same login exists in the incoming users table and is an administrator, `wp_set_auth_cookie()` logs them in; otherwise the screen lists the incoming administrator logins.
- **Pushes** need nothing: the person isn't logged in to the receiving site through this plugin, and their own account comes with the pushed data.
- No exchange response ever sets a cookie; nothing is emailed; tokens are never logged.

## Find and replace

([ADR 0005](decisions/0005-find-and-replace-engine.md))

- **Pairs (F1):** from both sites' `home`, `siteurl`, `ABSPATH`, `WP_CONTENT_DIR`, `wp_upload_dir()`, in every form (`www`, `http`/`https`, protocol-relative, JSON-escaped, URL-encoded either case), longest first.
- **Address pairs:** `preg_replace_callback` over alternations of the escaped addresses, longest first, case-insensitive for the host: one left-to-right pass that never re-replaces its own output. Find strings have no trailing slash. The lookahead `(?![A-Za-z0-9_-]|\.[A-Za-z0-9]|:[0-9])` (the port part dropped when the find string has its own port) leaves `example.com.au`, `example.com:8080` and `/blog_old` alone and still matches `https://example.com.` at the end of a sentence. Every form of the old address (`www` or not, `http` or `https`) maps to the new site's canonical address. The patterns are compiled once in Plan, split into several grouped by host so they stay within PCRE's limits (a 100-subsite fixture is in the tests); one that can't compile stops the job there. `preg_last_error()` checked per value; on error the value is left unchanged and listed.
- **Path pairs and custom literal pairs (F2):** `strtr()` (longest match, never re-replaced); custom regular expressions after, in order, with errors checked the same way; case-insensitive pairs matched case-insensitively.
- **Fast path:** parse only if a find string appears (case-insensitively where needed), the value has base64 shape, or a regular-expression pair is set.
- **Serialised walker:** edits `s:` strings and byte lengths, recursing into serialised, JSON and base64 strings; handles `a:`, `O:`, `E:`, `r:`/`R:`, `d:` (incl. `INF`, `NAN`); `C:` and anything unparseable left unchanged and listed. Never `unserialize()`.
- **JSON tokeniser:** validates and edits string tokens in place in their own escaping; nothing else changes. No `json_decode`.
- **Skips:** GUIDs unless chosen (B4), chosen columns (B5), this plugin's data.
- **Preview and dry run (F5, B5):** for a push or pull, a dry run streams the rows to the receiving site and runs the engine with no writes, recording counts per table and sample changes; the screen says it costs a full read.
- **Find and replace on its own (F4):** runs the preview, then updates the matched rows in place, one compare-and-set per row (`UPDATE … SET col = :new WHERE pk = :pk AND col = :old`), keeping the old values in a backup table for rollback. No swap and no maintenance; a row that changed meanwhile is skipped and listed.

## Files

([ADR 0006](decisions/0006-file-comparison-and-transfer.md))

- **Parts:** media, themes, plugins, must-use plugins, other `wp-content`, root files; base folders resolved once.
- **Never touched, by any rule:** this plugin's folder, its must-use plugin and its storage folder, on both sites.
- **Links:** followed only within the same part's resolved base; never to `wp-config.php`; loops detected; unresolvable means skipped and listed. The one exception is linked code folders, below.
- **Linked code folders, sending or exporting:** a theme, plugin or must-use plugin folder that is itself a link (a development setup with the folder linked to a Git checkout) is read from its target as if it were a real folder, with ignore rules applied, so `.git/` and `node_modules/` stay out. The target must be a readable folder that looks like what it claims to be (a theme's `style.css` with a theme header, or a PHP file with a plugin header), and must not be or contain the WordPress root, `wp-config.php` or this plugin's storage. Links inside it follow the rule above, measured from the target. The plan lists it as "followed link"; anything that fails the checks is skipped and listed ([spike 06](spikes/06-zip64-into-local.md)).
- **Linked code folders, receiving:** a theme, plugin or must-use plugin folder that is a link on the receiving site is never swapped, renamed, deleted or written through. It is left as it is and listed ("linked to your own copy, left alone"), because replacing it would disconnect a developer's checkout. The plan says so before confirming.
- **Manifests on both sides,** with **ignore rules applied on both sides**: a path ignored on either side is neither sent, replaced nor deleted. Walked with a sorted-name cursor per folder.
- **File checks (lazy):** a file's check is SHA-256 over the SHA-256 of each fixed 1 MiB block, computed only where sizes match on both sides, cached by path, size and modified time. The sending site computes it as it reads; the receiving site as it writes; they must match. After the last range the sender re-checks size and modified time and restarts the file if either changed.
- **Compare (M9):** keys folded to the receiving filesystem's behaviour (case and Unicode NFC where Check found it insensitive); a path that folds to an incoming path is never deleted; collisions listed.
- **Ignore rules (M8):** gitignore syntax; sources in order: starting rules (M8c, including host drop-ins, known host must-use plugins, `.user.ini`, `php.ini`, `wordfence-waf.php`, M8c), connection and site defaults, profile (adding or replacing, M8a), `.migrateignore` and optional `.gitignore` in folders (M8b). Each excluded path records the rule that excluded it, so the plan shows each rule's count and size (M8d).
- **Media refusals (T6.3):** names with a PHP-runnable extension anywhere, in any case, and server configuration files, never accepted in either direction; the receiving site's protective `.htaccess` files kept.
- **Transfer:** small files packed; large files in ranges (512 KB pushes, larger pulls, adapting); compressed types not deflated.
- **Staging:** outside the web root when on the same device as the part (checked with `stat()`), otherwise under `wp-content` with T7.1's protections. Incoming `.htaccess` files are staged under a temporary name so they can't override the staging folder's own rules, and renamed when moved into place.
- **Permissions:** a file or folder bound for the live site gets the mode of what it replaces, or `FS_CHMOD_FILE`/`FS_CHMOD_DIR`, when written (T7.2).
- **Code folders swapped whole (M10):** for each theme, plugin and must-use plugin in the job (except folders that are links on the receiving site, above), the new folder is built in staging from the transferred files, the receiving folder's unchanged files, and the receiving folder's ignored paths (`.git/`, `node_modules/`, caches: carried over untouched). Files the sending site no longer has are left out, unless ignored. Swapped in the commit with two renames each.
- **What can still be seen mid-swap:** a request already running when a folder is renamed may load files from the new folder; folders are swapped one after another within the maintenance window, so no new request sees a mix.
- **Media and other files:** new paths moved before the commit; replacements and M10 deletions by the journal inside it.
- **`wp-config.php`:** not served or accepted unless the site in question allows it (T4.3); backups of it only outside the web root, otherwise the job refuses to replace it.

## Merging

([ADR 0007](decisions/0007-three-way-merge.md), [ADR 0010](decisions/0010-cross-site-identity-and-id-map.md))

- **Baselines:** each site keeps, per connection, an 8-byte hash (`xxh3`) per row of the tables the registry knows, and per file, as it stood at the end of the last job in which that item was in step. Recorded only for connections with merging turned on (on by default; can be turned off to save space). Computed inline as rows are read and written.
- **Two-phase, with the receiving site's journal as the authority:** baseline and ID-map rows are written tagged with their job. They are kept while that job is committed and not rolled back. Each handshake exchanges the state of recent jobs from the receiving site's journal: missing map rows are sent to the other side, and rollbacks and "fresh start" marks are passed on to both. Rows are discarded only for jobs that never committed.
- **Rollback** deletes its job's rows on its own site and marks the connection's baselines as needing a fresh start: the next merge behaves as if there were no baseline.
- **Classify:** changed on a side means different from that side's own baseline. Changed on one side: taken. Changed on both: conflict (X4), unless a cross-site comparison with addresses replaced by a placeholder shows the same change. New on both: clash, renumbered. Deleted on one side: deleted, or a conflict if changed on the other (X6). Conflicts are shown side by side; nothing is written while one is unanswered.
- **Identity and the ID map (ADR 0010):** natural keys where they exist, the ID map otherwise; children identified by parent, key and position; references translated through the map.
- **Renumbering:** rows already on the receiving site never change ID. After Confirm, an **ID block** is reserved per table by raising the receiving table's `AUTO_INCREMENT` to `MAX(pk) + 1 + n` (n = incoming rows that need new IDs, plus margin), with the same 2-second lock time-out and retries as the rename (the `ALTER` needs a brief exclusive lock and would otherwise queue the site behind a long query). Renumbered rows take IDs from the block, so live rows created during the job land above it. A second block is reserved if the first runs out. On cancel the counter is lowered again if nothing sits above the block. MySQL 5.7 can reset the counter on restart, so the commit checks that no live row sits in the block (above). Confirm shows how far post and order numbers will jump (WooCommerce order numbers share post IDs).
- **References:** ID columns, known meta, ACF by field type, WooCommerce, content, options and theme mods (`page_on_front`, `page_for_posts`, `sticky_posts`, `site_icon`, `wp_page_for_privacy_policy`, `nav_menu_locations`, `custom_logo`, `widget_*`, `woocommerce_*_page_id`). Unregistered data: references can't be detected, and the screen says so.
- **Volatile data** never merged; the receiving site keeps its own.
- **Media path clashes:** renamed as WordPress does, attachment data and addresses updated.
- **No baseline yet:** differences are conflicts; "the newer one" available for posts and comments.

## Multisite (B12)

Built in milestone 10, on this design:

- **Whole network:** like a single site, with every table of every subsite and the network tables.
- **Table names:** the main site (blog 1) uses the base prefix (`wp_posts`, `wp_capabilities`); other subsites use `{prefix}{blog_id}_`. Mapping handles both.
- **Addresses:** `blogs.domain` and `blogs.path` (and `site.domain` and `sitemeta.siteurl` for a whole network) are rewritten directly from a mapping per subsite, not by find and replace, since they hold bare hosts. Find-and-replace pairs are built per subsite.
- **Media:** files move between `uploads/sites/{blog_id}/` and `uploads/` as the mapping requires, with the matching path pairs.
- **Subsite to single site:** the subsite's tables mapped to the single site's prefix; its users (those with a role on that subsite) and their meta copied into the single site's user tables.
- **Single site into a network, or subsite between networks:** the network's shared `users` and `usermeta` tables are **not** swapped (that would revert changes made to other subsites during the job). Instead, in the commit, new users are inserted in place with IDs from a reserved block, plus their capability keys for the target subsite; every insert is journalled so rollback deletes exactly those rows. An incoming user matches an existing network account only when both login and email match; otherwise a new user is created with a changed login and listed. The subsite's own tables and its `blogs` and `blogmeta` rows are swapped or updated as usual.
- **Maintenance** covers the whole network during a commit; Confirm says so.
- Only super admins can run any of it (T8.1).

## Export, import and the installer

([ADR 0008](decisions/0008-export-archive-formats.md), [ADR 0009](decisions/0009-blank-server-installer.md))

- **ZIP (B9, E1):** `database.sql` (uncompressed) and `wp-content/` at the root, chosen extras, `honeill-site-migration.json`. Never encrypted. **Spike:** a 5 GB-plus ZIP64 export imported into Local by drag and drop.
- **`.hsm` (encrypted):** secretstream chunks; key from the password with Argon2id at the "interactive" limits (64 MiB), stored in the header; the derived key kept between requests only encrypted with the site's salts-derived key, deleted at the end.
- **SQL:** `.sql` or `.sql.gz`.
- **Writing across requests:** large files stored; others deflated in per-request segments ending in a full flush; local headers patched in place; resume truncates to the last committed offset.
- **Import (E2, E3):** chunked uploads or a server folder; SQL through the allow-list parser (T5.3) with names rewritten to the temp prefix; then the same steps as a pull.
- **Installer (E4, E4a):** generated per export; random names for installer and archive; requires `sodium` and says what to ask the host for; password strength enforced at export (or a generated passphrase); writes `wp-config.php` with new salts; the same explicit `sql_mode` as the plugin's own connection; secrets between chunks in a `0600` file encrypted with a key held only in the browser's cookie; the derived archive key kept the same way; deletes itself, the archive and its files, and checks.

## Settings and switches

- **Site-wide switches (C7):** per action and part; `HONEILL_SM_DISABLE` and a filter lock them (C7a); checked on every request from signed headers (C7b).
- **Per connection:** accept pushes, serve pulls (T4.1), allowed addresses (T4.4), merging on or off.
- **`DISALLOW_FILE_MODS`:** when set, themes, plugins, must-use plugins and root files are locked off as if by `HONEILL_SM_DISABLE`.
- **Site secret:** a random secret per site, stored as T1.3 describes, from which the subkey for self-requests is derived (T3.5).
- **`wp-config.php`:** serving and accepting both off on every site.
- **Secrets at rest:** encrypted with a key from the salts (T1.3); Check warns about missing or sample salts.
- **Profiles (W1–W1d):** every choice; validated against a schema when imported.
- **Alerts (T4.5, T4.5):** address captured at job start; sent when an incoming push or merge starts and ends.

## Progress

- Exact rows per table and bytes per file counted first (P1); bars of units done of planned; table sizes marked "about".
- No estimate before 30 seconds and 5%; then from the last two minutes' rate.
- A polite live region for screen readers, every 10% and each step.

## Logs

Redacted when written (T11.1, T11.1): no secrets, pairing codes, sign-in tokens, signatures, nonces, passwords, bodies or row data; quoted values stripped from MySQL errors.

## Other requirements

- **Five actions plus rollback (B1);** **push and pull from either site (C2).**
- **Parts (M3–M7, B10):** themes (all, changed, active and parent, chosen), plugins (all, changed, active, chosen; never this plugin, M4), must-use plugins, other `wp-content`, root files; core only in exports.
- **SQL exports (B11), compression (R4):** above.
- **History and recent jobs (B8, P4):** every job in the jobs table; any of the last 10 saved as a profile in one click.
- **Profiles (W1a, W1b):** one click or WP-CLI by name, still through Check and Confirm; edit, duplicate, rename, delete; last run and result.
- **Logs (P3):** shared logger plus a per-job log, downloadable.
- **WP-CLI (B13, W2):** `wp honeill-sm push|pull|merge|export|import|find-replace|rollback|profile|log`, same options, switches and confirmation (`--yes`).
- **Developer hooks (W5):** `honeill_sm_before_step` and `honeill_sm_after_step` fire on the site running each step; hooks of other plugins only run in Check, Plan and After (compatibility mode limits plugins during transfer chunks), and the README says so. Filters for switches, ignore rules, kept options, pairs, prefixed names and registries are applied in Check and Plan.

## Where each security control lives

| Controls | Where |
|---|---|
| T1 secrets | `keys.php`: pairing codes, per-connection secrets, HKDF subkeys, at-rest encryption, revoke per connection (stops transfers, never a commit) |
| T2 messages | `exchange.php` (ADR 0002) |
| T3 endpoint | `exchange.php`; `mu-plugin/compat.php`; signed self-requests; proxy-aware `429` |
| T4 permissions | per-connection accept/serve and allowed addresses; `switches.php`; `wp-config.php` both ways; `DISALLOW_FILE_MODS`; alerts |
| T5 incoming data | own `mysqli` connection with prepared statements, `schema.php`, `sql-parser.php`, `serialised.php`, `json-strings.php` |
| T6 files | `files.php`, `file-commit.php`, `zip.php` |
| T7 storage | same-device staging, protections, permissions, `.hsm`, clean-up |
| T8 admins | capability and nonce everywhere; super admins on multisite; typed address for production |
| T9 installer | ADR 0009 |
| T10 outbound | `client.php` |
| T11 logs | redaction when written |
| T12 integrity | one job per site, fencing, per-database `GET_LOCK`, journal with time-budgeted commit and must-use recovery, maintenance with heartbeat, lock time-outs (rename and `AUTO_INCREMENT`), own data never read |
| T13 supply chain | no runtime dependencies; workspace controls; WordPress.org two-factor |
| T14 sign-in hand-over | pulls only: one-time token minted at the commit, hashed, browser-bound, 15 minutes (T14) |

## What is stored

Provisional prefix `honeill_sm_`.

| Where | Name | Holds |
|---|---|---|
| Table | `honeill_sm_jobs`, `_job_steps` | Jobs, history, cursors, lease generation |
| Table | `honeill_sm_manifest`, `_journal` | Files per job and side; commit intent and progress |
| Table | `honeill_sm_hashes` | File check cache |
| Table | `honeill_sm_baselines`, `_id_map` | Per connection, tagged by job, confirmed or not |
| Table | `honeill_sm_nonces`, `_signin`, `_pairing` | Replay nonces; sign-in tokens (hashed); pending pairing codes (hashed, with expiry) |
| Transient | `honeill_sm_rl_…` | Rate-limit counters, keyed by a keyed hash of the address (T3.4) |
| Table | `honeill_sm_log` | Shared logger |
| Option | `honeill_sm_settings`, `_switches`, `_connections`, `_profiles`, `_ignore_defaults` | Settings and encrypted connections |
| Tables | `hsmt{job}_…`, `hsmb{job}_…` | Temp and backup tables |
| Folder | Outside the web root on the same device, or `uploads/honeill-sm-{32 random}/` | Staging, file backups, exports |
| Must-use plugin | `honeill-site-migration-compat.php` | Compatibility mode, commit recovery, and holding WP-CLI and cron runs during a commit |

Uninstall removes all of it.

## Code layout

The plugin standard's layout; final classes per area, none over about 800 lines:

| File | Area |
|---|---|
| `includes/jobs.php`, `drivers.php` | Jobs, leases, fencing, drivers |
| `includes/exchange.php`, `client.php`, `keys.php`, `pairing.php` | Messages, route, client, secrets, pairing |
| `includes/switches.php`, `checks.php`, `errors.php` | Switches, Check, known failures |
| `includes/db-connection.php`, `db-read.php`, `db-write.php`, `schema.php`, `collations.php` | Own connection, rows, definitions |
| `includes/commit.php`, `drift.php`, `signin.php` | Commit, rollback, drift, sign-in hand-over |
| `includes/sql-parser.php` | SQL allow-list |
| `includes/replace.php`, `serialised.php`, `json-strings.php` | Find and replace |
| `includes/files.php`, `ignore.php`, `file-commit.php` | Files |
| `includes/merge.php`, `identity.php`, `registry-*.php`, `multisite.php` | Merge, identity, registries, multisite |
| `includes/zip.php`, `archive.php`, `installer.php`, `installer/shell.php` | Archives, installer |
| `includes/screen-*.php`, `cli.php`, `help.php` | Screens, WP-CLI, Help tab |
| `mu-plugin/compat.php` | Compatibility mode |

## Testing

- **Without WordPress (CI):** serialised walker and JSON tokeniser corpora; address pairs (chaining, `example.com.au`, end-of-sentence full stops, regex errors, base64); SQL parser corpus of real exports; schema corpus; collation map; paths, links and media refusals; ignore rules on both sides; the envelope (every T2 case, reflection, fencing); ZIP and `.hsm`; merge, ID map, reserved blocks, two-phase baselines and rollback fixtures.
- **With WordPress (staging, Local, SiteGround):** every acceptance criterion; commit under a long-running query; drift with orders during a job; permissions after a push; `latin1` tables; prefix changes; S5; a theme with `.git/` and `node_modules/` pulled into Local; multisite.
- **Security:** the threat model's tests, then `docs/security-review.md` before 1.0.0.

## Milestones

1. **Spikes, before real code** (staging, SiteGround, Local, a Cloudflare-fronted site): `RENAME` and the `AUTO_INCREMENT` change under load with a lock time-out; `.maintenance` commit timing and its heartbeat; `sodium`; background requests and `fastcgi_finish_request`; JSON bodies through Cloudflare and ModSecurity; body limits; the own connection's byte round trips (`latin1`) and collation-aware cursors; a throughput run on the generated R5 site; a 5 GB-plus ZIP64 import into Local. Any failure changes this document first.
2. Pairing and transport. 3. Database. 4. Find and replace. 5. Safety (drift, commit, backups, rollback, sign-in). 6. Files. 7. Merging. 8. Export, import, installer. 9. WP-CLI and profiles. 10. Multisite. 11. Hardening, benchmark, security review.
