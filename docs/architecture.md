# Honeill Site Migration: architecture

- **Stage:** Architecture (draft for review) · **Last updated:** 2026-12-20 (revised after the independent review)
- **Meets:** [requirements](requirements.md) and [threat model](threat-model.md). Requirement IDs (B, C, M, F, E, S, R, P, W, X) and control IDs (T) are referred to throughout. Where the review showed a signed-off control or requirement can't be met as written, the change is proposed in that document's "Amendments" section for Hayden to sign off; this architecture assumes them.
- **Standard:** workspace [WordPress plugin standard](https://github.com/haydenoneill/personal-workspace/blob/main/docs/wordpress-plugin-standard.md) and ADR 0013.
- **Decisions:** [docs/decisions/](decisions/). Everything here is **provisional** until Hayden signs off.

## Overview

```
 Site A                                                        Site B
 ──────                                                        ──────
 Screen / WP-CLI ── job ──▶ Conductor ══ signed + encrypted ══▶ Exchange endpoint (one REST route)
                           (transfers,   requests              │ size, time, signature, nonce,
                            in chunks,   ◀══ signed responses ═╡ protocol version, lease, switches
                            resumable)                         ▼
                                                     Receiving site's own work:
                                                     temp tables, staging folder, find and replace,
                                                     checks, FREEZE + final changes, COMMIT
                                                     (owned and finished by the receiving site,
                                                      whatever happens to the conductor)
   Database: rows (raw bytes) ─▶ find and replace ─▶ temp tables ─▶ checked per chunk ─▶ one RENAME
   Files: manifest tables ─▶ compare ─▶ ignore rules ─▶ staging (same disk, final permissions)
          ─▶ whole-folder swaps for code, journalled moves for media
   Old tables and files are the backup; rollback swaps them back.
```

Every action is a **job** of **steps**, each done in **chunks** that fit one PHP request. Transfers are driven by the conductor; everything that changes the receiving site's live data (freeze, final changes, commit, rollback) is owned and finished by the receiving site itself.

## Roles and connections

- **Initiating site:** where the person started the job. Owns its profile and history entry.
- **Conductor:** makes the HTTP requests for the transfer. Normally the initiating site; for a push carried as a pull (R7b), the receiving site. Local sites that live can't reach are always the conductor (C3).
- **Serving site:** read from. **Receiving site:** written to; it alone decides what it accepts (C7b, T4), and it alone does find and replace, the checks, the freeze, the commit and rollback.
- **Connections (ADR 0002, amended T1.2):** pairing creates a **secret per connection**, not one per site. Each site stores, for each peer, the peer's ID, address and the shared connection secret. Regenerating a connection's secret affects only that connection. History and emails name the peer by the connection the request was verified with, not by what it claims.
- **Directions:** a connection is set up from one side and is one-directional until the other site's administrator approves the reverse direction on their own screen (needed for R7b and for "tests both directions" in C1). Approval is a separate switch per direction, off by default (T4.1).
- **Canonical address (C1):** connecting does a GET discovery and stores the address the other site reports for itself (`home` and its REST URL), so `example.com` for a `www` site works. Exchange POSTs never follow redirects (T10.1).

## Jobs, steps and chunks

([ADR 0001](decisions/0001-resumable-jobs-and-drivers.md), [ADR 0011](decisions/0011-receiving-site-commit-and-fencing.md))

- **State lives in tables, not one row:** `jobs` (one row: status, step, counters, lease), `job_steps` (cursor per step), `manifest` (files on each side, with compare result and the rule that excluded them), `journal` (commit moves), `id_map` (ADR 0010). Comparisons are SQL joins; nothing large is rewritten per chunk.
- **Chunk:** works from its saved cursor until its budget, saves the cursor and returns. Every chunk is safe to repeat:
  - rows are written with `INSERT … ON DUPLICATE KEY UPDATE` into temp tables;
  - tables with no unique key record a per-table "last applied chunk number" in the same transaction as the insert (temp tables are InnoDB), so a repeated chunk is skipped, not inserted twice;
  - file ranges are written by offset.
- **Budget:** time and size. Time starts at 5 seconds and moves towards 20, capped at a third of the lower `max_execution_time` and a 90-second end-to-end ceiling. Size is capped at a quarter of the lower `memory_limit` (a chunk exists as rows, JSON, compressed and encrypted copies at once) and below the measured request-body limit (see Talking between sites). Rows are read unbuffered so a result set is never held twice.
- **Leases with fencing (ADR 0011):** taking over a job increments a lease generation. Every cursor update is `UPDATE … WHERE lease_gen = mine`, and every exchange request carries the generation; the receiving site refuses any request with a generation lower than the highest it has seen for that job. A chunk that overran its lease can't act alongside its replacement.
- **Drivers:**
  - **The open screen:** asks for the next chunk as soon as the last returns.
  - **Background (R3):** where available, the chunk replies first and keeps working (`fastcgi_finish_request()`, `litespeed_finish_request()`). Otherwise the next chunk is started with a request to its own site through the exchange route, signed with a site-local subkey (T3.5, amended), with a 1-second connect timeout and certificate checks off for this request only, as WordPress core does for its own loopbacks. It goes through compatibility mode like any exchange request.
  - **WP-Cron:** an event scheduled only while a job exists restarts a job whose lease has lapsed. Behind full-page caching or Cloudflare, where WP-Cron may never fire, the plugin's admin screens and every exchange request also check for lapsed jobs.
  - **WP-CLI:** chunks in a loop in one process.
- **Pause, resume, cancel:** flags the next chunk reads. Cancel before the commit leaves the receiving site untouched; its temp tables and staging are removed.
- **Abandoned jobs:** the receiving site's daily clean-up removes temp tables and staging folders of jobs inactive for 24 hours (never backups), and the plugin screen lists any that exist.
- **Version skew:** every envelope carries a protocol version; a mismatch stops at the handshake naming which site to update. While a job holds the site's lock, automatic updates of this plugin are held back (`auto_update_plugin`, `upgrader_pre_install`) and resume afterwards.

### Steps of a push or pull

| # | Step | Where | What happens | Requirements |
|---|---|---|---|---|
| 1 | Connect | both | Signed handshake: protocol version, WordPress and PHP versions, `db_version`, prefix, limits, clocks, switches, the largest request body each way gets through (probed with growing test requests) | C1, C3, T2.2, T4 |
| 2 | Check | both | S6 plus: database permissions (create, alter, rename, drop on an empty test table), the receiving filesystem's case and Unicode behaviour (probe file), staging on the same device as each part, `db_version` not newer than the receiving core, active plugins' "Requires PHP" and "Requires at least" met, foreign keys and triggers on swapped tables, `sodium`, salts not sample text, another install sharing the database (a longer prefix with its own `options` table) | S6, W1c |
| 3 | Plan | both | Exact row counts (`COUNT(*)` per table in chunks), file manifests, compare, ignore rules, collation mapping and unique-key collisions, merge classification | M0–M10, M8d, X2–X7, P1 |
| 4 | Confirm | initiating | Counts, sizes, estimated database growth (old plus new tables), what each rule left out, what is overwritten, the receiving site's address (typed for production) | S7, T8.3 |
| 5 | Database | both | Rows read as raw bytes on the serving site, sent, replaced and written to temp tables; each chunk verified end to end (row count and a hash of the bytes sent) before it is acknowledged | M1, F1–F3, S1 |
| 6 | Files | both | Changed files into staging with their final permissions; each range hashed and checked | M2–M9 |
| 7 | Verify | receiving | Rows written equal rows sent per table; files equal their manifest hashes (from the range hashes, not re-read) | S1 |
| 8 | Freeze and final changes | receiving | Writes to the receiving site are briefly held (see Freeze); drift since Plan is measured and, for a merge, re-classified; for an overwrite, drift stops the job and is shown | S1, X8 |
| 9 | Keep | receiving | What the receiving site keeps (S4) copied into the temp tables | S4 |
| 10 | Commit | receiving | One signed `commit` request hands over; the receiving site runs the database rename and the file journal with its own drivers and finishes or undoes it on its own | S1, S2 |
| 11 | After | receiving | Object cache flushed in the commit request; then, in a request with all plugins loaded: caches, permalinks, page builders' generated CSS, OPcache, term counts, chosen actions, history, baselines, email | W3, P4, P5, X2, T4.5 |
| 12 | Clean up | receiving | Temp files now; backups as R6 says | R6, T7.5 |

Export, import, find and replace on its own, merge and rollback use the subset they need. Find and replace on its own (F4) on a live site also freezes for its final rename.

### Freeze (proposed amendment to S1)

The swap replaces whole tables, so anything written to the receiving site between Plan and Commit would otherwise end up only in the backup. To prevent that silently:

- **Drift detection, always:** just before the commit, the receiving site compares each swapped table with the Plan step's snapshot (`MAX(pk)`, row count, and the newest `post_modified_gmt`, `comment_date_gmt`, `user_registered`, order dates). Any change is shown by table and type.
- **Freeze window:** from the final drift check to the end of the commit (normally seconds), the receiving site answers visitor writes with WordPress's maintenance response (`503`, `Retry-After`): front-end form posts, REST and AJAX writes, logins, WooCommerce checkout. Reads continue. Proposed default: on for sites whose environment type is `production`, off for others.
- **Merges** re-classify the drifted rows during the freeze, so new orders and edits are merged, not lost.
- **Overwrites** (push, pull, import) with drift stop before the commit and show what changed, with "Commit anyway" or "Cancel".
- **Rollback** shows how many rows were written since the commit before it runs, and freezes the same way.

## Talking between sites

([ADR 0002](decisions/0002-exchange-protocol.md))

- **Route:** `POST /wp-json/honeill-site-migration/v1/exchange` (and `?rest_route=`), one path for a firewall rule (R7a, T3.1).
- **Encoding:** the body is JSON (`application/json`, which web-application firewalls such as ModSecurity's default rules accept; `application/octet-stream` is often blocked) with the ciphertext base64-encoded. If the handshake finds JSON bodies refused, it falls back to `multipart/form-data`. Responses are `application/json` so CDNs don't rewrite them.
- **Headers (signed):** protocol version, connection ID, direction (`req`/`resp`), receiving site's address, timestamp, nonce, job ID, lease generation, operation and part, and the HMAC-SHA-256 over all of those, the route and the body's hash. Carrying the operation and part in signed headers lets the switches be checked before decryption (amended T2.6).
- **Body:** compressed (deflate, skipped for already-compressed types: images, video, archives), then XChaCha20-Poly1305 with a fresh random 192-bit nonce per message, under a subkey per direction (HKDF info `req`/`resp`), with the signed header string as associated data. A request can't be reflected back as a response.
- **Order of checks:** size, protocol version, timestamp, signature, nonce (unique-key insert), lease generation, switches, then decrypt (T2.6).
- **Request size:** the handshake probes the largest body each way; chunks stay under it. A `413` shrinks the chunk and retries; it is never reported as a firewall block. Push ranges start at 512 KB (Nginx's default limit is 1 MB).
- **Compatibility mode (B7, T3.2):** the must-use plugin verifies the signature, then limits plugins for that request. If `mu-plugins` isn't writable, the plugin runs without it and says so. Anything that needs other plugins (the After step) runs in a request with all plugins loaded.
- **REST blocked:** plugin-based blocks are lifted by compatibility mode for signed requests; host-level blocks are detected at the handshake and named (P2, R7).
- **Client:** WordPress's HTTP API (`WpOrg\Requests\Requests` since WordPress 6.2), certificates checked except for local development addresses (T2.5), no redirects followed on exchange requests, response size and time capped, basic auth (C4). Up to three file requests at once.
- **Retries (R2):** back-off 2–32 s, `Retry-After` honoured (R6); firewall blocks named, not retried (R7, R7a).
- **Rate limiting (T3.4):** behind Cloudflare, the visitor's address comes from `CF-Connecting-IP` only when the request arrives from Cloudflare's published ranges (configurable for other proxies). Too many failed signatures get an immediate `429`, never a `sleep()`.
- **Failures (P2):** one table of known failures (kind, detection, fix, Help-tab entry); every error becomes a structured record before reaching the screen.

## Database

([ADR 0003](decisions/0003-database-temp-tables-and-atomic-swap.md), [ADR 0004](decisions/0004-row-transfer-format.md))

### Reading and writing rows

- **Raw bytes:** rows are read on a connection with `character_set_results = binary`, so every value travels as the bytes stored, whatever the table's declared charset (old `latin1` tables holding UTF-8 included). Each column's declared charset travels with the table definition. The receiving site writes with prepared statements on WordPress's own `mysqli` connection (`$wpdb->dbh`) using binary-safe parameters, not `$wpdb->query()`, whose invalid-text stripping would refuse or alter them.
- **Keyset paging:** `WHERE pk > :last ORDER BY pk LIMIT n`; composite keys expanded as `(a > :a) OR (a = :a AND b > :b)`; cursor values bound as binary. Tables with no key are read by `OFFSET` with a warning (and their writes de-duplicated by chunk number).
- **Generated columns** are left out of reads and inserts and rebuilt by the definition. `BIT`, `FLOAT`, `DOUBLE` and `DECIMAL` are read as exact text or binary.
- **Very large values:** a value bigger than the chunk's size budget is sent in pieces and written piece by piece (`UPDATE … SET col = CONCAT(col, ?)`). One bigger than the receiving `max_allowed_packet` is found by a per-chunk length check (not a whole-table scan) and stops the job naming the table, row and setting.
- **A site that changes while it is read:** rows written to the serving site during the read may be missed or arrive without their meta; Verify reports tables that grew (P1, P2).

### Table definitions

- Parsed and rebuilt from an allow-list (T5.2), written from a corpus of real schemas: core, WooCommerce, Action Scheduler, Yoast, Rank Math, Wordfence, Gravity Forms, WPML.
- **Collations:** a full mapping in both directions (MySQL 8's `utf8mb4_0900_*`, MariaDB 11's `utf8mb4_uca1400_*`, back to `utf8mb4_unicode_520_ci` and `utf8mb4_unicode_ci`). Where a unique index's collation changes, Plan runs a collision query on the serving site (`GROUP BY … COLLATE target HAVING COUNT(*) > 1`) and lists collisions before anything is written.
- **JSON columns** map to MySQL `JSON` or MariaDB's `LONGTEXT` with `json_valid()`; values in MySQL `JSON` columns are normalised by MySQL itself and are compared as JSON, not bytes.
- **Foreign keys** are accepted (amended T5.2). Constraint names in temp tables get a job suffix (they are unique per database). If a swapped table is referenced by a table outside the job, that table joins the job, so the whole set still swaps in one `RENAME`.
- **Triggers and views** on swapped tables are listed in Check and warned about; triggers aren't recreated (T5.3).
- **Names:** a temp or backup name that would pass 64 characters gets a short hashed name, recorded in the job.
- **`AUTO_INCREMENT`:** taken from `MAX(pk) + 1` (MySQL 8 caches `information_schema` values for up to 24 hours; the session sets `information_schema_stats_expiry = 0` wherever sizes are read).

### Prefixes, own data and shared databases

- **Different prefixes:** tables are renamed to the receiving prefix, and an explicit list of WordPress's prefixed names is rewritten: the `{prefix}user_roles` option; user meta `{prefix}capabilities`, `{prefix}user_level`, `{prefix}user-settings`, `{prefix}user-settings-time`, `{prefix}dashboard_quick_press_last_post_id`, `{prefix}persisted_preferences`; and their `{prefix}{blog_id}_` forms on multisite. Plugins can add to the list with a filter. Nothing else beginning with the prefix (such as `wp_rocket_…`) is touched.
- **This plugin's own data** (options and tables) is excluded at read time on the serving site, for every action, and kept on the receiving site (S4, T1.5).
- **Shared databases:** if another install's tables share the prefix's start (`wp_` and `wp_shop_`), Check asks which tables belong to this site.

### Commit, backups and rollback

- **Commit (ADR 0011):** run by the receiving site. It records the intended renames and moves first; then `SET SESSION lock_wait_timeout = 5` (and `RENAME TABLE … WAIT 5` on MariaDB) so a long query holding a table can't make the rename queue every page load behind it; retried up to 5 times with back-off, then "tables busy" (P2) with nothing changed. The object cache is flushed (`wp_cache_flush()`) in the same request, straight after the rename.
- **Crash safety:** MySQL 5.7 and MariaDB before 10.6 lack crash-safe DDL; the recorded intent lets the receiving site finish or reverse a part-done rename on its next request.
- **Backups:** the replaced tables are renamed to a backup prefix unique to the job, with no copy. Database backups are protected by the same database credentials as the live tables (amended T7.4). "Back up all tables" or chosen tables also copies the others (B6).
- **Retention (proposed amendment to R6):** keep at most 2 backups per site (configurable 1–5), each for up to 7 days, whichever limit is reached first; shown with their size.
- **Rollback (S3):** the reverse rename, frozen and fenced the same way.

### Leaving data out (B2, B3, M1)

- Row filters (B3) are applied on the serving site as rows are read; children (meta, comments, term relationships, order items) follow their parent.
- **Kept rows (B2):** when a post type is left out, the receiving site's rows of that type and their children are copied table to table into the temp tables (no find and replace). Their outbound references (attachments, terms, authors, parents, WooCommerce lookup tables) are checked against the incoming data using the reference registry (ADR 0010): an entity they point at is kept too, renumbered through the ID map if its ID clashes, and anything that still can't be resolved is listed on the plan for confirmation. Term counts are recounted after the commit.
- **"Only tables that changed" (M1):** decided per table from a canonical digest computed in chunks (the merge's per-row hashes, ADR 0007), not `CHECKSUM TABLE`, whose result differs between versions for identical data.

### Staying logged in (S5)

- Before the commit, if the person's login exists in the incoming users table, their current `session_tokens` are copied into the incoming user meta.
- The response to the commit request itself sets a fresh login cookie, so the screen's next request is accepted.
- If the commit was run in the background, a one-time sign-in link (hashed in the plugin's table, valid 15 minutes, single use) is shown on the initiating site and emailed to the address captured at the start.

## Find and replace

([ADR 0005](decisions/0005-find-and-replace-engine.md))

- **Pairs (F1):** from both sites' `home`, `siteurl`, `ABSPATH`, `WP_CONTENT_DIR` and `wp_upload_dir()` (addresses and paths), in every form: with and without `www`, `http`/`https`, protocol-relative, JSON-escaped, URL-encoded (`%2F` and `%2f`). Sorted longest first.
- **One pass:** all literal pairs are applied together with `strtr()`, which takes the longest match at each position and never re-replaces its own output, so `example.com` to `staging.example.com` can't become `staging.staging.example.com`.
- **Host boundary:** an address pair only matches when the next character can't continue a host name (not `[A-Za-z0-9.-]`), so `example.com` never rewrites `example.com.au`.
- **Custom pairs (F2):** applied after, in order; case-insensitive pairs use case-insensitive matching; regular expressions run with a backtrack limit and `preg_last_error()` checked every time: on any error the value is left unchanged and listed (F3).
- **Fast path:** a value goes to the parsers only if it contains a find string (case-insensitively where needed), looks like base64 (`^[A-Za-z0-9+/\r\n]+={0,2}$`, at least 16 characters, length a multiple of 4), or a regular-expression pair is set.
- **Serialised PHP:** the plugin's own walker edits `s:` strings and rewrites their byte lengths, recursing into strings that hold serialised data, JSON or base64; handles `a:`, `O:`, `E:` (enums), `r:`/`R:`, `d:` (including `INF` and `NAN`); treats `C:` payloads and anything unparseable as unchangeable, listed. Never `unserialize()` (T5.4).
- **JSON:** `json_decode` only detects JSON; a tokeniser edits string tokens in place (unescape, replace, re-escape that string in its own style, splice back), so numbers, `{}` and `[]`, key order and whitespace are untouched.
- **Byte-safe:** replacement works on bytes; serialised lengths are byte counts.
- **Very large values** above a threshold (default 64 MB) are skipped and listed rather than risking memory (F3).
- **Skips:** GUIDs unless chosen (B4), chosen columns (B5), this plugin's data.

## Files

([ADR 0006](decisions/0006-file-comparison-and-transfer.md))

- **Parts:** media, themes, plugins, must-use plugins, other `wp-content`, root files. Each part's base folder is resolved once (it may itself be a link to another volume).
- **Links:** followed only if the target stays inside the same part's resolved base; never to `wp-config.php`; visited real paths remembered to stop loops; `realpath()` failing (for example under `open_basedir`) means skipped and listed.
- **Manifest:** walked with a saved sorted-name cursor per folder (folders with 100,000 entries aren't re-listed from the start each chunk); stored in the `manifest` table. Hashes are computed lazily: only where sizes match on both sides, cached by path, size and modified time. A pull into an empty site hashes nothing.
- **Compare (M9):** with keys folded to the receiving filesystem's behaviour (case-folding and Unicode NFC where Check found it insensitive). A path that folds to an incoming path is never deleted under M10. Collisions within the serving site's list are listed.
- **Ignore rules (M8):** gitignore syntax, own matcher, sources in order: starting rules, connection and site defaults, profile (adding or replacing, M8a), `.migrateignore` and optional `.gitignore` in folders (M8b). **Starting rules (M8c)** also leave out host drop-ins (`object-cache.php`, `advanced-cache.php`, `db.php`), known host must-use plugins (SiteGround, WP Engine, Kinsta, GoDaddy and others in a maintained list), `.user.ini`, `php.ini` and `wordfence-waf.php`, each shown on the plan with the reason and a way to include it.
- **Never accepted into media, either direction:** PHP-runnable extensions anywhere in the name and in any case (`.php`, `.php3`–`.php8`, `.phtml`, `.pht`, `.phps`, `.phar`, `.shtml`), and server configuration files (`.htaccess`, `.user.ini`, `php.ini`, `web.config`). The receiving site's existing protective `.htaccess` files in uploads are kept (T6.3, amended).
- **Transfer:** small files packed many to a request; large files in ranges (512 KB pushes, larger pulls, adapting), each range hashed. Already-compressed types aren't deflated.
- **Permissions:** a file or folder bound for the live tree is given the mode of the one it replaces, or WordPress's `FS_CHMOD_FILE` / `FS_CHMOD_DIR`, when its last range is written. Owner-only modes are only for the staging folder itself, backups, exports and logs.
- **Same device:** staging and file backups go outside the web root only when that is on the same device as the part (`stat()` device compared). Otherwise under `wp-content` with T7.1's protections, and backed-up or staged files that could run as code get a `.hsmbak` suffix until they are moved into place or restored (amended T7.4).
- **Code parts swap whole folders:** for each theme, plugin and must-use plugin in the job, the complete new folder is built in staging (unchanged files copied from the live folder, changed files from the transfer; files the sending site no longer has left out) and swapped with two renames. No request ever sees a half-old, half-new plugin, and files a new version removed are gone (proposed default; M10 still governs files outside code folders). Each replaced PHP file is then invalidated in OPcache (`opcache_invalidate()`, or `opcache_reset()` where allowed).
- **Media and other files:** moved one by one through the journal (intent written in bulk, progress marked every 500 moves, recovery checks which files exist).
- **Never touched:** this plugin's folder and its must-use plugin.
- **`wp-config.php`:** never served unless the serving site allows it (T4.3) and never accepted unless the receiving site allows it (amended T4.3). Never kept as a copy under the web root.

## Merging

([ADR 0007](decisions/0007-three-way-merge.md), [ADR 0010](decisions/0010-cross-site-identity-and-id-map.md))

- **Per-side baselines:** each site stores, per connection, its own hash of each row (by identity) and file as it stood at the end of the last job in which that item was in step. "Changed on this side" compares a side only with its own baseline, so differing addresses never matter. A cross-site comparison (with each side's address forms replaced by a placeholder) is used only to spot the same change made on both sides, and for the first merge; if it gets one wrong, the result is a conflict to answer, never a silent overwrite.
- **Hashes are computed inline** as rows are read and written, not in a separate pass.
- **Identity (ADR 0010):** a persistent **ID map** per connection records (table, ID on this site) ↔ (ID on the other site) whenever rows are matched by natural key or renumbered. Classification and every reference translation go through it. Matching by natural key (`user_login`, term slug and taxonomy, `option_name`) translates every reference to that entity (`post_author`, user meta, `term_relationships`, ACF term fields, menu locations) even when nothing clashes.
- **Children:** meta rows, term relationships and order items belong to their parent; their identity is (parent identity, key, position) and they are renumbered with it, so they don't clash on `meta_id`.
- **Which side is renumbered:** rows already on the receiving site never change ID (order numbers are seen by customers and held by payment gateways). Incoming clashing rows get IDs from `MAX(pk) + 1` on the receiving site, re-read during the freeze.
- **References (registry):** ID columns; known meta; ACF fields by type; WooCommerce; content (block attributes, `wp-image-N`, gallery shortcodes, `?p=N`); and IDs held in options and theme mods (`page_on_front`, `page_for_posts`, `sticky_posts`, `site_icon`, `wp_page_for_privacy_policy`, `nav_menu_locations`, `custom_logo`, `widget_*`, `woocommerce_*_page_id`). References in data the registry doesn't describe can't be detected; the merge screen says so for those tables.
- **Volatile data:** `cron`, `rewrite_rules`, transients, sessions (`wc_sessions`, `woocommerce_sessions`) and Action Scheduler tables are never merged; the receiving site keeps its own.
- **Media path clashes:** renamed as WordPress does (`photo-1.jpg`), attachment data and every use of the address updated.
- **Conflicts (X4)** are shown side by side with when each side changed; nothing is written while one is unanswered. **Deletions (X6)** follow the same three-way rule.
- **No baseline yet:** differences are conflicts; "the newer one" can be applied to all posts and comments at once.
- **Result:** written into temp tables, frozen, drift re-classified, committed like any job (X8). The other site is untouched.

## Export, import and the installer

([ADR 0008](decisions/0008-export-archive-formats.md), [ADR 0009](decisions/0009-blank-server-installer.md))

- **ZIP (B9, E1):** `database.sql` (uncompressed) and `wp-content/` at the root, chosen root and core files, and `honeill-site-migration.json`. Local's documentation needs a `wp-content` folder and a `.sql` file; a 5 GB-plus ZIP64 export is drag-and-drop tested in Local during milestone 1's spikes. No encrypted ZIPs: an encrypted export is always `.hsm`.
- **Encrypted archive (`.hsm`):** libsodium secretstream chunks, key from the export password with Argon2id (moderate limits, stored in the header). The derived key is kept between requests only encrypted with the site's salts-derived key, and deleted when the job ends.
- **SQL:** `.sql` or `.sql.gz`.
- **Writing across requests:** large files are stored without compression; other entries are deflated in per-request segments ended with a full flush, the final block marked last only at the end (PHP's deflate state can't be saved between requests). Local headers are patched in place, no data descriptors. The job keeps the last committed offset; a resumed chunk truncates the file to it first.
- **Import (E2, E3):** chunked, resumable uploads or a server folder; SQL through the allow-list parser (amended T5.3: phpMyAdmin, Adminer, mysqldump and WP-CLI exports accepted) with table names rewritten to the temp prefix; then the same find and replace, checks, freeze and commit as a pull.
- **Installer (E4, E4a):**
  - generated per export, random name, archive given a random name too (T9.1);
  - checks for `sodium` first and explains what to ask the host for;
  - asks for the password (with a minimum strength enforced when exporting, or a generated passphrase), database details and new address;
  - writes `wp-config.php` with the new database details and fresh salts;
  - applies WordPress's `sql_mode` clean-up on its `mysqli` connection;
  - keeps the database password between chunks in a `0600` file encrypted with a key held only in the browser's cookie;
  - deletes itself, the archive and its files, and checks (T9).

## Settings, switches and profiles

- **Switches (C5, C7):** per action, part and direction; `HONEILL_SM_DISABLE` in `wp-config.php` and a filter lock them (C7a); checked from signed headers on every request (C7b, T4.2). Accepting pushes, serving pulls and each reverse direction start off (T4.1). Sending and receiving `wp-config.php` are off on every site.
- **Connections (C6):** per-connection secrets and basic-auth passwords encrypted with a key from the salts (T1.3); the Check step warns if the salts are missing or sample text.
- **Profiles (W1–W1d):** every choice; validated against a schema when imported (T5.5).
- **Alerts (T4.5):** the recipient address is captured when the job starts (the incoming database could change `admin_email`); `admin_email` and `new_admin_email` are on the default keep list (S4). The alert is sent when an incoming push or merge starts and when it ends.

## Progress

- **Counted first (P1):** exact rows per table and bytes per file. Bars are units done of planned units, rows shown with the table's size marked "about".
- **Estimates:** none until a step has run 30 seconds and done 5%; then from the last two minutes' rate.
- **Screen readers:** a polite live region, every 10% and each step.

## Logs

- Redacted **when written**, never later (T11.1): keys, secrets, signatures, nonces, passwords, bodies and row data never reach the log. MySQL error text is stored with quoted values replaced (`Duplicate entry '…'`).

## Other requirements

- **Five actions plus rollback (B1):** all are jobs as above.
- **Push and pull from either site (C2):** same code on both; the conductor rule decides who makes requests.
- **Parts (M3–M7, B10):** themes (all, changed, active and parent, chosen), plugins (all, changed, active, chosen; this plugin never, M4), must-use plugins, other `wp-content`, root files (`wp-config.php` per A6); core files only in exports.
- **SQL exports (B11), compression in transit (R4):** see Export and Talking between sites.
- **History and recent jobs (B8, P4):** every job stays in the jobs table; any of the last 10 can be saved as a profile in one click.
- **Running and managing profiles (W1a, W1b):** one click (or WP-CLI by name) still goes through Check and Confirm; the list edits, duplicates, renames, deletes and shows last run and result.
- **Logs (P3):** shared logger plus a per-job log, downloadable, redacted when written.
- **WP-CLI (B13, W2):** `wp honeill-sm push|pull|merge|export|import|find-replace|rollback|profile|log`, same options, switches and confirmation (`--yes`, T8.4).
- **Developer hooks (W5):** `honeill_sm_before_step` and `honeill_sm_after_step` for every step (fired in the After request where other plugins are loaded; under compatibility mode only this plugin's hooks run), filters for switches, ignore rules, kept options, pairs, prefixed names and the registries. Listed as public API in the README.

## Where each security control lives

| Controls | Where |
|---|---|
| T1 secrets | `keys.php`: per-connection secrets, HKDF subkeys, at-rest encryption from the salts, regenerate (stops transfers, never a commit) |
| T2 messages | `exchange.php` (ADR 0002) |
| T3 endpoint | `exchange.php`; `mu-plugin/compat.php` verifies before limiting plugins; signed self-requests; proxy-aware `429`s |
| T4 switches | `switches.php`; `wp-config.php` off both ways; allowed addresses; alerts captured at start |
| T5 incoming data | `db-write.php`, `schema.php`, `sql-parser.php`, `serialised.php`, `json-strings.php`; profiles and ignore files validated |
| T6 files | `files.php`, `file-commit.php`, `zip.php`: part-bound links, media refusals, path checks |
| T7 files on disk | same-device staging outside the web root where possible, `.hsmbak` for code, permissions per A10, downloads through PHP, `.hsm` exports, clean-up |
| T8 admins | `manage_options` (super admins on multisite), nonces, typed address for production, WP-CLI confirmation |
| T9 installer | ADR 0009 |
| T10 outbound | `client.php`: canonical address from discovery, no redirects on exchange, caps, basic auth only to its host |
| T11 logs | redaction when written; generic refusal to unsigned callers; telemetry counts only |
| T12 integrity | fencing, receiving-site commit, drift and freeze, lock time-out, own data never read (ADR 0011) |
| T13 supply chain | no runtime dependencies; workspace repository controls; WordPress.org two-factor; `wp-release` |

## What is stored

Provisional prefix `honeill_sm_`.

| Where | Name | Holds |
|---|---|---|
| Table | `honeill_sm_jobs` | Jobs and history: status, step, counters, lease generation, result |
| Table | `honeill_sm_job_steps` | Cursor per step |
| Table | `honeill_sm_manifest` | Files per job and side: path hash, path, size, modified time, hash, compare result, ignore rule |
| Table | `honeill_sm_journal` | Commit intent and progress: renames and moves |
| Table | `honeill_sm_hashes` | File hash cache |
| Table | `honeill_sm_baselines` | Per connection: identity and this side's hash per row and file |
| Table | `honeill_sm_id_map` | Per connection: table, ID here, ID there |
| Table | `honeill_sm_nonces` | Seen nonces until expiry |
| Table | `honeill_sm_signin` | One-time sign-in links (hashed) |
| Table | `honeill_sm_log` | Shared logger |
| Option | `honeill_sm_settings`, `_switches`, `_connections`, `_profiles`, `_ignore_defaults` | Settings and encrypted connections |
| Folder | Outside the web root on the same device, or `uploads/honeill-sm-{32 random}/` | Staging, file backups, exports |
| Must-use plugin | `honeill-site-migration-compat.php` | Compatibility mode |

Uninstall removes all of it, including backup and temp tables.

## Code layout

The plugin standard's layout. Final classes per area, none over about 800 lines:

| File | Area |
|---|---|
| `includes/jobs.php`, `drivers.php` | Jobs, steps, leases and fencing, drivers |
| `includes/exchange.php`, `client.php`, `keys.php` | Envelope, route, HTTP client, secrets and subkeys |
| `includes/switches.php`, `checks.php`, `errors.php` | Switches, Check step, known failures |
| `includes/db-read.php`, `db-write.php`, `schema.php`, `collations.php` | Rows, definitions, collation map |
| `includes/commit.php`, `freeze.php` | Commit, rollback, drift and freeze |
| `includes/sql-parser.php` | SQL allow-list parser |
| `includes/replace.php`, `serialised.php`, `json-strings.php` | Find and replace, serialised walker, JSON string tokeniser |
| `includes/files.php`, `ignore.php`, `file-commit.php` | Manifests and transfer, ignore rules, folder swaps and journal |
| `includes/merge.php`, `identity.php`, `registry-*.php` | Classification, ID map, identity and reference registries (core, WooCommerce, ACF, options) |
| `includes/zip.php`, `archive.php`, `installer.php`, `installer/shell.php` | Archives and the installer |
| `includes/screen-*.php`, `cli.php`, `help.php` | Screens, `wp honeill-sm`, Help tab |
| `mu-plugin/compat.php` | Compatibility mode |

## Testing

- **Without WordPress (`tests/run.php`, CI):** serialised walker and JSON tokeniser corpora; find-and-replace pairs (chaining, host boundary, regex errors, base64); SQL parser corpus of real exports (accepted and refused); schema allow-list corpus; collation map; path checks and media refusals; ignore rules; the envelope (every T2 case, reflection, fencing); ZIP writer and reader; `.hsm`; merge classification, ID map and renumbering fixtures.
- **With WordPress (staging, Local, and SiteGround):** every acceptance criterion; commit under load (a long query holding a table); drift during a job; permissions after a push; latin1 tables; prefix changes; S5 login.
- **Security:** the threat model's tests, then `docs/security-review.md` before 1.0.0.

## Milestones

1. **Spikes, before real code**, on staging, SiteGround, Local and a Cloudflare-fronted site: multi-table `RENAME` under load with `lock_wait_timeout`; `sodium` availability; background requests and `fastcgi_finish_request`; JSON-body requests through Cloudflare and ModSecurity; request-body limits; a throughput run on the generated R5 test site; a 5 GB-plus ZIP64 import into Local. Any failure changes this document first.
2. Connection and transport. 3. Database. 4. Find and replace. 5. Safety (freeze, commit, backups, rollback). 6. Files. 7. Merging. 8. Export, import and installer. 9. WP-CLI and profiles. 10. Multisite (users through the ID map, `{prefix}{blog_id}_` mapping, `blogs` and `sitemeta`; ADR 0010 already covers identity). 11. Hardening, benchmark and security review.
