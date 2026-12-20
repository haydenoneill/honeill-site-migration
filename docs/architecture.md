# Honeill Site Migration: architecture

- **Stage:** Architecture (draft for review) · **Last updated:** 2026-12-20 (revised after two independent reviews)
- **Meets:** [requirements](requirements.md) and [threat model](threat-model.md), including the amendments proposed in each (RA1–RA6, A1–A16), which this architecture assumes. IDs (B, C, M, F, E, S, R, P, W, X, T) are referred to throughout.
- **Standard:** workspace [WordPress plugin standard](https://github.com/haydenoneill/personal-workspace/blob/main/docs/wordpress-plugin-standard.md) and ADR 0013.
- **Decisions:** [docs/decisions/](decisions/). Everything here is **provisional** until Hayden signs off. Anything marked **spike** is confirmed on real hosts in milestone 1 before code depends on it.

## Overview

```
 Site A                                                     Site B
 Screen / WP-CLI ── job ──▶ Conductor ══ signed, encrypted ══▶ Exchange endpoint (one REST route)
                           (transfers in   requests            │ size, version, time, signature,
                            chunks,        ◀══ signed ═════════╡ nonce, lease, switches, decrypt
                            resumable)        responses        ▼
                                                    Receiving site: temp tables, staging,
                                                    find and replace, checks, drift, then
                                                    COMMIT in one request under maintenance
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
- **Pairing (RA5, A1, A15):** a site shows a **pairing code** (single use, expires in 30 minutes). Entering it on the other site creates one **connection secret** shared by the two sites and no others; the code is then dead. Each site lists its connections by name, secrets and basic-auth passwords encrypted at rest (C6); each can be revoked or re-paired on its own (C5).
- **What a connection may do:** on each site, per connection, "accept pushes from this site" and "serve pulls to this site" (and so whether it may conduct R7b), both off until that site's administrator turns them on (T4.1). Site-wide switches (C7) then limit actions and parts for every connection.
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
  - **Background (R3):** `fastcgi_finish_request()`/`litespeed_finish_request()` where available; otherwise a signed self-request through the exchange route (T3.5), 1-second connect timeout, certificate checks off for that request only. Behind Cloudflare, the site's own address must be in the R7a rule too; the screen says so.
  - **WP-Cron:** scheduled only while a job exists; plus a lapsed-job check on the plugin's screens and on every exchange request.
  - **WP-CLI:** a loop in one process.
- **Cancel** before the commit leaves the receiving site untouched and removes temp data.
- **Abandoned jobs:** after 24 hours without activity, the receiving site removes their temp tables and staging, except jobs waiting for the person (conflicts, "Commit anyway").
- **Updates held:** while a job holds a site's lock, automatic updates of WordPress, plugins and themes are held (`automatic_updater_disabled`), and released afterwards.
- **Version skew:** protocol version in every envelope; a mismatch stops at the handshake naming which site to update.
- **Plugins loaded:** Check and Plan run with all plugins loaded, so other plugins' filters (ignore rules, pairs, registries) apply; their results are stored in the job. Transfer chunks run under compatibility mode. After runs with all plugins loaded.

### Steps of a push or pull

| # | Step | Where | What happens | Requirements |
|---|---|---|---|---|
| 1 | Connect | both | Handshake: protocol version, WordPress and PHP versions, `db_version`, prefix, limits, clocks, switches, largest body each way (probed) | C1, C3, T2.2, T4 |
| 2 | Check | both | S6 plus: database permissions (on an empty test table), `sodium` extension, filesystem case and Unicode behaviour (probe), storage on the same device as each part, `db_version` not newer than the receiving core, active plugins' "Requires PHP" and "Requires at least", foreign keys and triggers, salts not sample text, other installs sharing the database | S6, W1c |
| 3 | Plan | both | Row counts, file manifests on both sides, ignore rules on both sides, compare, collation mapping, merge classification, ID block reserved (merges and kept rows) | M0–M10, P1, X2–X7 |
| 4 | Confirm | initiating | Counts, sizes, database growth, what rules left out, what is overwritten, the receiving site's address (typed for production; notes that sites without an environment type count as production) | S7, T8.3 |
| 5 | Database | both | Rows read as raw bytes, sent, replaced, written to temp tables; row counts checked per chunk | M1, F1–F3, S1 |
| 6 | Files | both | Into staging with final permissions; whole-file check (ADR 0006) | M2–M9 |
| 7 | Verify | receiving | Rows written equal rows sent; files equal their checks; tables that grew on the serving site reported | S1, P2 |
| 8 | Drift | receiving | Changes on the receiving site since Plan, measured (see Drift and the commit) | RA1 |
| 9 | Keep | receiving | S4 items copied into temp tables | S4 |
| 10 | Commit | receiving | One request, under maintenance, renames tables and code folders (ADR 0011) | S1, S2 |
| 11 | After | receiving | All plugins loaded: caches, permalinks, page-builder CSS, OPcache, term counts, chosen actions, history, baselines, alerts, sign-in hand-over | W3, S5, P4, P5, X2, T4.5 |
| 12 | Clean up | receiving | Temp data now; backups as R6 (RA2) | R6, T7.5 |

Export, import, find and replace on its own, merge and rollback use the subset they need.

### Drift and the commit (RA1, ADR 0011)

- **Before the commit (outside maintenance):**
  - **Overwrites:** each swapped table, except volatile data (cron, transients, `rewrite_rules`, sessions, Action Scheduler), is compared with the Plan snapshot: new keys and newer dates (`post_modified_gmt`, `comment_date_gmt`, `user_registered`, order dates). If anything changed, the job waits and shows it, with the site fully open. "Commit anyway" commits; whatever the final check then finds is recorded in the job's history, and it doesn't ask again.
  - **Merges:** the receiving site's swapped tables are re-hashed in a chunked pass and re-classified, so edits without dates (options, meta, terms) are seen too.
  - **Kept rows (B2):** rows of left-out types with keys above the snapshot are copied again.
- **The commit:** one PHP request on the receiving site, holding `GET_LOCK('honeill_sm_commit', 0)` (released by MySQL if the process dies):
  1. records the intent (renames and moves) in the journal;
  2. writes WordPress's `.maintenance` file, so every request (reads included) gets the standard "briefly unavailable" page for the seconds that follow (it expires by itself after 10 minutes if anything crashes); WP-CLI and cron runs started by this plugin's must-use plugin check the lock and wait;
  3. a last quick drift check (new keys and dates only); rows found are copied in for merges and kept rows, and recorded for overwrites;
  4. the database `RENAME` (live to backup first, then temp to live, in one statement), with `lock_wait_timeout = 2` (MariaDB `WAIT 2`), up to 5 tries;
  5. the code folders (themes, plugins, must-use plugins) swapped with two renames each, and media replacements moved by the journal;
  6. object cache flushed; OPcache invalidated for replaced PHP files;
  7. `.maintenance` removed.
- **Media that is new** (paths that don't exist yet) is moved before the commit, outside maintenance, since nothing refers to it until the database swaps.
- **After the commit:** backup tables are scanned for rows newer than the final drift check; any found are reported, so nothing that slipped through is lost silently.
- **Recovery:** if the request dies part-way, the journal lets the next request (any admin or exchange request, or WP-Cron, once maintenance has expired) finish or reverse the commit under the same lock.
- **Rollback:** the same procedure in reverse; it first shows how many rows have been written since the commit.

## Talking between sites

([ADR 0002](decisions/0002-exchange-protocol.md))

- **Route:** `POST /wp-json/honeill-site-migration/v1/exchange` (and `?rest_route=`).
- **Encoding:** `application/json` body with the ciphertext base64-encoded (accepted by common web-application firewall rules, unlike `application/octet-stream`); `multipart/form-data` fallback found at the handshake; responses `application/json`.
- **Signed headers:** protocol version, connection ID, direction, receiving site's address, timestamp, **replay nonce** (128-bit, stored), job ID, lease generation, operation, part; HMAC-SHA-256 over these, the route and the body hash.
- **Body:** deflate (not for compressed types), then XChaCha20-Poly1305 with a fresh random 192-bit **AEAD nonce**, under per-direction subkeys (HKDF `req`/`resp`), associated data = the signed headers. Requires the `sodium` extension (RA6).
- **Checks in order:** size, version, timestamp, signature, replay nonce, lease generation, connection permission and switches, decrypt.
- **Size:** the handshake probes the largest body each way; `413` shrinks and retries; pushes start at 512 KB.
- **Compatibility mode (B7):** the must-use plugin verifies the signature, then limits plugins. If `mu-plugins` isn't writable, the plugin runs without it and says so.
- **Client:** WordPress's HTTP API (`WpOrg\Requests\Requests`), certificates checked except to local development addresses, no redirects on exchange, caps on size and time, basic auth (C4), up to three file requests at once.
- **Retries (R2):** back-off 2–32 s, `Retry-After` honoured; firewall blocks named (R7, R7a), `413` handled as above.
- **Rate limiting:** proxy-aware (`CF-Connecting-IP` only from Cloudflare's ranges); immediate `429`.
- **Failures (P2):** one table of known failures with detection, fix and Help-tab entry.

## Database

([ADR 0003](decisions/0003-database-temp-tables-and-atomic-swap.md), [ADR 0004](decisions/0004-row-transfer-format.md))

### Connection and bytes

- The plugin opens **its own `mysqli` connection** from the `DB_*` constants (the primary database, even when a `db.php` drop-in such as HyperDB is installed), with `SET NAMES binary` and a strict `sql_mode`. Rows are read and written on it, so values are the stored bytes both ways, and WordPress's own connection is never changed. **Spike:** confirm byte-for-byte round trips for `latin1` tables holding UTF-8, and how MySQL `JSON` columns accept binary-charset values (convert with `CONVERT(? USING utf8mb4)` if needed).
- Reads are unbuffered on this connection only; nothing else uses it.
- **Keyset paging:** `pk > :last`, composite keys expanded; cursors bound as binary. Tables without a key by `OFFSET`, with the row-offset rule above and a warning.
- **Generated columns** left out of reads and inserts; `BIT`, floating and `DECIMAL` types read exactly.
- **Very large values:** sent in pieces, appended idempotently (above); find and replace then runs on the assembled value in its own chunk if it fits within about a sixth of `memory_limit`, otherwise the value is left unchanged and listed (F3). Values over the receiving `max_allowed_packet` are found per chunk and stop the job naming the setting.

### Table definitions and names

- Rebuilt from an allow-list written from real schemas (core, WooCommerce, Action Scheduler, Yoast, Rank Math, Wordfence, Gravity Forms, WPML).
- **Collations:** full two-way mapping (`utf8mb4_0900_*`, `utf8mb4_uca1400_*`, `unicode_520`, `unicode`); unique-key collisions caught on write by the affected-rows rule, and in Plan where the serving site supports the target collation.
- **JSON columns:** mapped between MySQL `JSON` and MariaDB's `LONGTEXT` with `json_valid()`; compared as JSON.
- **Foreign keys:** constraint names get a job suffix (any earlier suffix stripped first); tables referencing a swapped table join the job.
- **Triggers and views** on swapped tables: listed in Check with a warning.
- **Own prefixes:** temp tables `hsmt{job}_…` and backups `hsmb{job}_…`, never starting with the site's prefix (Check refuses a site prefix that would make them collide); excluded from every table list, export and pull. Names over 64 characters are hashed short and recorded.
- **`AUTO_INCREMENT`:** for overwrites, the larger of the incoming `MAX(pk) + 1` and the receiving table's current counter, so order numbers never go backwards; `information_schema_stats_expiry = 0` wherever sizes are read.

### Prefixes, own data and shared databases

- **Different prefixes:** tables renamed to the receiving prefix; an explicit list of WordPress's prefixed names rewritten (`{prefix}user_roles`; `{prefix}capabilities`, `{prefix}user_level`, `{prefix}user-settings`, `{prefix}user-settings-time`, `{prefix}dashboard_quick_press_last_post_id`, `{prefix}persisted_preferences`; `{prefix}{blog_id}_` forms on multisite), extendable by filter.
- **Own data:** this plugin's options and tables are never read on the serving site and are kept on the receiving site.
- **Shared databases:** another install's tables under a longer prefix are detected; Check asks which tables are this site's.

### What the receiving site keeps (S4)

- Its address (`home`, `siteurl`), this plugin's options, `admin_email` and `new_admin_email`, and the chosen options (blog visibility, active plugins, any listed).
- **This plugin always stays active:** its own basename is added to the incoming `active_plugins` (or `active_sitewide_plugins` on multisite) whatever the sending site had, so the receiving site never loses the plugin during After or rollback.

### Backups and rollback (S2, S3, RA2)

- Replaced tables become the job's `hsmb…` backup with no copy; "all tables" or chosen tables also copied (B6). Database backups are protected by the database credentials (A11).
- At most 2 backups per site (setting 1–5), each up to 7 days, whichever first.
- Rollback: the commit procedure in reverse, under maintenance; it also deletes that job's baselines and ID-map rows on its site and marks the connection's baselines as needing a fresh start (ADR 0007).

### Leaving data out (B2, B3, M1)

- Row filters (B3) on the serving site; children follow their parents.
- **Kept rows (B2):** the receiving site's rows of left-out types, and their children, are copied into the temp tables with their IDs unchanged (no find and replace). Their references are assumed to point at the same IDs in the incoming data; references that point at nothing in the incoming data are listed on the plan. Incoming rows whose IDs clash with kept rows are renumbered from the reserved ID block (ADR 0010) and listed. New kept rows are re-copied before the commit (Drift). Term counts recounted in After.
- **"Only tables that changed" (M1):** each side compares a chunked digest of each table with its own digest from the last job with that connection; a table changed on either side is sent. The first job sends all chosen tables.

### Staying logged in (S5, A14)

- Before the commit, the initiating screen gets a one-time **sign-in token** (random, stored hashed in the plugin's table with the person's login and a browser-bound cookie, valid 15 minutes, single use).
- After the commit, the screen exchanges it on the receiving site: if the same login exists in the incoming users table and is an administrator, `wp_set_auth_cookie()` logs them in; otherwise the screen lists the incoming administrator logins.
- No exchange response ever sets a cookie; nothing is emailed.
- For a push (the receiving site is the other site), the screen shows a link to the receiving site that carries the token for the same exchange there.

## Find and replace

([ADR 0005](decisions/0005-find-and-replace-engine.md))

- **Pairs (F1):** from both sites' `home`, `siteurl`, `ABSPATH`, `WP_CONTENT_DIR`, `wp_upload_dir()`, in every form (`www`, `http`/`https`, protocol-relative, JSON-escaped, URL-encoded either case), longest first.
- **Address pairs:** one `preg_replace_callback` over an alternation of the escaped addresses, longest first, with the lookahead `(?![A-Za-z0-9-]|\.[A-Za-z0-9])`: a single left-to-right pass that never re-replaces its own output, doesn't touch `example.com.au`, and still matches `https://example.com.` at the end of a sentence. `preg_last_error()` checked; on error the value is left unchanged and listed.
- **Path pairs and custom literal pairs (F2):** `strtr()` (longest match, never re-replaced); custom regular expressions after, in order, with errors checked the same way; case-insensitive pairs matched case-insensitively.
- **Fast path:** parse only if a find string appears (case-insensitively where needed), the value has base64 shape, or a regular-expression pair is set.
- **Serialised walker:** edits `s:` strings and byte lengths, recursing into serialised, JSON and base64 strings; handles `a:`, `O:`, `E:`, `r:`/`R:`, `d:` (incl. `INF`, `NAN`); `C:` and anything unparseable left unchanged and listed. Never `unserialize()`.
- **JSON tokeniser:** validates and edits string tokens in place in their own escaping; nothing else changes. No `json_decode`.
- **Skips:** GUIDs unless chosen (B4), chosen columns (B5), this plugin's data.
- **Preview and dry run (F5, B5):** for a push or pull, a dry run streams the rows to the receiving site and runs the engine with no writes, recording counts per table and sample changes; the screen says it costs a full read. Find and replace on its own (F4) runs the preview first, then copies and swaps only the tables where it found matches.

## Files

([ADR 0006](decisions/0006-file-comparison-and-transfer.md))

- **Parts:** media, themes, plugins, must-use plugins, other `wp-content`, root files; base folders resolved once.
- **Never touched, by any rule:** this plugin's folder, its must-use plugin and its storage folder, on both sites.
- **Links:** followed only within the same part's resolved base; never to `wp-config.php`; loops detected; unresolvable means skipped and listed.
- **Manifests on both sides,** with **ignore rules applied on both sides**: a path ignored on either side is neither sent, replaced nor deleted. Walked with a sorted-name cursor per folder.
- **File checks (lazy):** a file's check is SHA-256 over the SHA-256 of each fixed 1 MiB block, computed only where sizes match on both sides, cached by path, size and modified time. The sending site computes it as it reads; the receiving site as it writes; they must match. After the last range the sender re-checks size and modified time and restarts the file if either changed.
- **Compare (M9):** keys folded to the receiving filesystem's behaviour (case and Unicode NFC where Check found it insensitive); a path that folds to an incoming path is never deleted; collisions listed.
- **Ignore rules (M8):** gitignore syntax; sources in order: starting rules (M8c, including host drop-ins, known host must-use plugins, `.user.ini`, `php.ini`, `wordfence-waf.php`, RA4), connection and site defaults, profile (adding or replacing, M8a), `.migrateignore` and optional `.gitignore` in folders (M8b). Each excluded path records the rule that excluded it, so the plan shows each rule's count and size (M8d).
- **Media refusals (A9):** names with a PHP-runnable extension anywhere, in any case, and server configuration files, never accepted in either direction; the receiving site's protective `.htaccess` files kept.
- **Transfer:** small files packed; large files in ranges (512 KB pushes, larger pulls, adapting); compressed types not deflated.
- **Staging:** outside the web root when on the same device as the part (checked with `stat()`), otherwise under `wp-content` with T7.1's protections. Incoming `.htaccess` files are staged under a temporary name so they can't override the staging folder's own rules, and renamed when moved into place.
- **Permissions:** a file or folder bound for the live site gets the mode of what it replaces, or `FS_CHMOD_FILE`/`FS_CHMOD_DIR`, when written (A10).
- **Code folders swapped whole (RA3):** for each theme, plugin and must-use plugin in the job, the new folder is built in staging from the transferred files, the receiving folder's unchanged files, and the receiving folder's ignored paths (`.git/`, `node_modules/`, caches: carried over untouched). Files the sending site no longer has are left out, unless ignored. Swapped in the commit with two renames each.
- **What can still be seen mid-swap:** a request already running when a folder is renamed may load files from the new folder; folders are swapped one after another within the maintenance window, so no new request sees a mix.
- **Media and other files:** new paths moved before the commit; replacements and M10 deletions by the journal inside it.
- **`wp-config.php`:** not served or accepted unless the site in question allows it (A6); backups of it only outside the web root, otherwise the job refuses to replace it.

## Merging

([ADR 0007](decisions/0007-three-way-merge.md), [ADR 0010](decisions/0010-cross-site-identity-and-id-map.md))

- **Baselines:** each site keeps, per connection, an 8-byte hash (`xxh3`) per row of the tables the registry knows, and per file, as it stood at the end of the last job in which that item was in step. Recorded only for connections with merging turned on (on by default; can be turned off to save space). Computed inline as rows are read and written.
- **Two-phase:** baseline and ID-map rows are written tagged with their job and marked confirmed at the next handshake between the two sites. Unconfirmed rows from a job that was rolled back or never confirmed are discarded.
- **Rollback** deletes its job's rows on its own site and marks the connection's baselines as needing a fresh start: the next merge behaves as if there were no baseline.
- **Classify:** changed on a side means different from that side's own baseline. Changed on one side: taken. Changed on both: conflict (X4), unless a cross-site comparison with addresses replaced by a placeholder shows the same change. New on both: clash, renumbered. Deleted on one side: deleted, or a conflict if changed on the other (X6). Conflicts are shown side by side; nothing is written while one is unanswered.
- **Identity and the ID map (ADR 0010):** natural keys where they exist, the ID map otherwise; children identified by parent, key and position; references translated through the map.
- **Renumbering:** rows already on the receiving site never change ID. In Plan, an **ID block** is reserved per table by raising the receiving table's `AUTO_INCREMENT` to `MAX(pk) + 1 + n` (n = incoming rows that need new IDs, plus margin); renumbered rows take IDs from the block, so live rows created during the job land above it and nothing has to be renumbered again. MySQL 5.7 can reset the counter on restart, so the commit checks it again.
- **References:** ID columns, known meta, ACF by field type, WooCommerce, content, options and theme mods (`page_on_front`, `page_for_posts`, `sticky_posts`, `site_icon`, `wp_page_for_privacy_policy`, `nav_menu_locations`, `custom_logo`, `widget_*`, `woocommerce_*_page_id`). Unregistered data: references can't be detected, and the screen says so.
- **Volatile data** never merged; the receiving site keeps its own.
- **Media path clashes:** renamed as WordPress does, attachment data and addresses updated.
- **No baseline yet:** differences are conflicts; "the newer one" available for posts and comments.

## Multisite (B12)

Built in milestone 10, on this design:

- **Whole network:** like a single site, with every table of every subsite and the network tables.
- **Subsite to single site:** the subsite's `{prefix}{blog_id}_` tables mapped to the single site's prefix; its users (those with a role on that subsite) and their meta copied into the single site's user tables.
- **Single site into a network, or subsite between networks:** the shared `users` and `usermeta` tables are rebuilt as temp tables holding the network's live rows plus the incoming users, matched by `user_login` (then email) through the ID map; new users renumbered from a reserved block; their `{prefix}{blog_id}_` capability keys mapped to the target subsite. These temp tables are swapped in the same `RENAME` as the subsite's tables. Users added to other subsites during the job are copied in by the drift step. `blogs`, `site` and `sitemeta` rows for the target subsite updated in the same way.
- Only super admins can run any of it (T8.1).

## Export, import and the installer

([ADR 0008](decisions/0008-export-archive-formats.md), [ADR 0009](decisions/0009-blank-server-installer.md))

- **ZIP (B9, E1):** `database.sql` (uncompressed) and `wp-content/` at the root, chosen extras, `honeill-site-migration.json`. Never encrypted. **Spike:** a 5 GB-plus ZIP64 export imported into Local by drag and drop.
- **`.hsm` (encrypted):** secretstream chunks; key from the password with Argon2id at the "interactive" limits (64 MiB), stored in the header; the derived key kept between requests only encrypted with the site's salts-derived key, deleted at the end.
- **SQL:** `.sql` or `.sql.gz`.
- **Writing across requests:** large files stored; others deflated in per-request segments ending in a full flush; local headers patched in place; resume truncates to the last committed offset.
- **Import (E2, E3):** chunked uploads or a server folder; SQL through the allow-list parser (A8) with names rewritten to the temp prefix; then the same steps as a pull.
- **Installer (E4, E4a):** generated per export; random names for installer and archive; requires `sodium` and says what to ask the host for; password strength enforced at export (or a generated passphrase); writes `wp-config.php` with new salts; WordPress's `sql_mode` clean-up; secrets between chunks in a `0600` file encrypted with a key held only in the browser's cookie; the derived archive key kept the same way; deletes itself, the archive and its files, and checks.

## Settings and switches

- **Site-wide switches (C7):** per action and part; `HONEILL_SM_DISABLE` and a filter lock them (C7a); checked on every request from signed headers (C7b).
- **Per connection:** accept pushes, serve pulls (A1), merging on or off.
- **`wp-config.php`:** serving and accepting both off on every site.
- **Secrets at rest:** encrypted with a key from the salts (T1.3); Check warns about missing or sample salts.
- **Profiles (W1–W1d):** every choice; validated against a schema when imported.
- **Alerts (T4.5, A7):** address captured at job start; sent when an incoming push or merge starts and ends.

## Progress

- Exact rows per table and bytes per file counted first (P1); bars of units done of planned; table sizes marked "about".
- No estimate before 30 seconds and 5%; then from the last two minutes' rate.
- A polite live region for screen readers, every 10% and each step.

## Logs

Redacted when written (T11.1, A12): no secrets, signatures, nonces, passwords, bodies or row data; quoted values stripped from MySQL errors.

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
| T4 permissions | per-connection accept/serve; `switches.php`; `wp-config.php` both ways; alerts |
| T5 incoming data | own `mysqli` connection with prepared statements, `schema.php`, `sql-parser.php`, `serialised.php`, `json-strings.php` |
| T6 files | `files.php`, `file-commit.php`, `zip.php` |
| T7 storage | same-device staging, protections, permissions, `.hsm`, clean-up |
| T8 admins | capability and nonce everywhere; super admins on multisite; typed address for production |
| T9 installer | ADR 0009 |
| T10 outbound | `client.php` |
| T11 logs | redaction when written |
| T12 integrity | fencing, `GET_LOCK`, journal, maintenance window, lock time-out, own data never read |
| T13 supply chain | no runtime dependencies; workspace controls; WordPress.org two-factor |
| T14 sign-in hand-over | one-time token, hashed, browser-bound, 15 minutes (A14) |

## What is stored

Provisional prefix `honeill_sm_`.

| Where | Name | Holds |
|---|---|---|
| Table | `honeill_sm_jobs`, `_job_steps` | Jobs, history, cursors, lease generation |
| Table | `honeill_sm_manifest`, `_journal` | Files per job and side; commit intent and progress |
| Table | `honeill_sm_hashes` | File check cache |
| Table | `honeill_sm_baselines`, `_id_map` | Per connection, tagged by job, confirmed or not |
| Table | `honeill_sm_nonces`, `_signin` | Replay nonces; sign-in tokens (hashed) |
| Table | `honeill_sm_log` | Shared logger |
| Option | `honeill_sm_settings`, `_switches`, `_connections`, `_profiles`, `_ignore_defaults` | Settings and encrypted connections |
| Tables | `hsmt{job}_…`, `hsmb{job}_…` | Temp and backup tables |
| Folder | Outside the web root on the same device, or `uploads/honeill-sm-{32 random}/` | Staging, file backups, exports |
| Must-use plugin | `honeill-site-migration-compat.php` | Compatibility mode and the commit lock check |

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

1. **Spikes, before real code** (staging, SiteGround, Local, a Cloudflare-fronted site): `RENAME` under load with a lock time-out; `.maintenance` commit timing; `sodium`; background requests and `fastcgi_finish_request`; JSON bodies through Cloudflare and ModSecurity; body limits; the own `mysqli` connection's byte round trips (`latin1`, `JSON` columns); a throughput run on the generated R5 site; a 5 GB-plus ZIP64 import into Local. Any failure changes this document first.
2. Pairing and transport. 3. Database. 4. Find and replace. 5. Safety (drift, commit, backups, rollback, sign-in). 6. Files. 7. Merging. 8. Export, import, installer. 9. WP-CLI and profiles. 10. Multisite. 11. Hardening, benchmark, security review.
