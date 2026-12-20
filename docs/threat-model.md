# Honeill Site Migration: threat model

- **Stage:** Threat model (signed off by Hayden, 2026-12-20; amendments A1–A20 below proposed after the independent reviews, awaiting sign-off) · **Last updated:** 2026-12-20
- **Covers:** [requirements](requirements.md) as signed off on 2026-12-20. Written before any transfer code, as the requirements ask. The architecture must meet every control here; anything it can't meet comes back here first.

## Why this matters

This plugin can read a whole site and overwrite a whole site, including its PHP code. Anyone who can make it do that for them owns the site, and the server account it runs on. So the plugin is treated as a remote administration tool: every way in is closed unless it carries proof that an administrator of one of the two sites asked for it.

## What we protect

| Asset | Why it matters |
|---|---|
| Each site's database | Users and password hashes, email addresses, orders and other personal data, every setting |
| Each site's files | Plugin and theme code (writing it is code execution), `wp-config.php` (database password, salts), uploads |
| Connection keys | A key is the power to do whatever that site allows connected sites to do |
| Saved basic-auth passwords (C4) | Open the other site's password-protected staging |
| Backups, export archives and temporary files | A full copy of a site sitting on disk |
| The blank-server installer (E4) | A PHP file on a public server that installs a site and takes database credentials |
| A working receiving site | A half-written or wrongly written site is an outage |
| Our release pipeline | A tampered release would reach every site that runs the plugin |

## Who might attack

| Actor | Can do | Wants |
|---|---|---|
| Anyone on the internet | Send any request to any site running the plugin; find files left in public folders | Read a database, plant code, take a site over |
| Someone holding a stolen connection key | Send correctly signed requests as one connected site | The same, without needing a flaw |
| A logged-in user below administrator (editor, shop manager, subscriber) | Use wp-admin and AJAX with their own nonces | Reach migration actions they shouldn't |
| A web page an administrator visits | Make the admin's browser send requests (CSRF) | Start a migration or change a setting |
| A network attacker, or a proxy in the middle (including a CDN like Cloudflare that ends TLS) | Read or alter traffic between the sites | Read the data or feed in their own |
| The other site in a connection, if it is compromised or its admin is hostile | Send signed requests and signed responses | Use the connection to attack this site beyond what was agreed |
| Someone with a copy of a file this plugin made (an export, a backup, an SQL file, a profile) | Hand it to an administrator to import | Get their content or code into a site |
| Another account on the same shared server | Read world-readable files | Copy backups, exports and keys |

**Trusted by design:** an administrator of a site (they can already change everything on it), anyone with shell access running WP-CLI, and the server itself. If either server is fully compromised, its keys and data are exposed; that is accepted (see [Accepted risks](#accepted-risks)).

## Ways in

1. **wp-admin screens, AJAX and admin REST calls** from a logged-in browser.
2. **The site-to-site endpoint:** one fixed REST route that the other site calls.
3. **The compatibility-mode must-use plugin**, which runs before other plugins on site-to-site requests.
4. **WP-CLI.**
5. **Files the plugin reads:** imported archives and SQL, imported profiles, `.migrateignore` and `.gitignore` files, data arriving in a push or a pull.
6. **Files the plugin leaves on disk:** temporary files, backups, exports, the merge baselines (X2).
7. **The blank-server installer**, a standalone PHP file reachable by URL.
8. **Outbound requests** to the address an administrator entered for the other site.

## Controls

Each control has an ID so the architecture, tests and issues can point at it.

### T1 Connection keys

- **T1.1** A key is 256 bits from `random_bytes()`. It is never derived from anything guessable and never built into the plugin.
- **T1.2** Each site has its own key; connecting stores the other site's key. Separate subkeys are derived (HKDF) for signing and for encrypting, so one is never used for both.
- **T1.3** Keys are stored encrypted at rest, with a key derived from the site's `wp-config.php` salts, not stored in the database. A database leak alone (a stolen SQL dump, an SQL injection in another plugin) then does not reveal keys. If the salts change, saved connections ask to be re-entered, with that reason.
- **T1.4** Regenerating a key (C5) stops the old one at once, including any migration in progress, which ends with a reason.
- **T1.5** Keys are shown only to administrators on the plugin's own screen, never logged, never in exports, profiles (W1d) or "Copy for support", and never in URLs.

### T2 Signed and encrypted requests

- **T2.1** Every request between sites carries: the sending site's ID, the intended receiving site's address, a timestamp, a 128-bit random nonce and an HMAC-SHA-256 over all of those plus the method, route and a hash of the body. Signatures are compared with `hash_equals()`.
- **T2.2** A request is refused if the timestamp is more than 5 minutes from the receiving server's clock, if the nonce has been seen before (nonces kept until they expire), or if it is addressed to a different site. Connecting (C1) measures the clock difference and refuses, with the difference shown, if it is too large to work.
- **T2.3** **Responses are signed too**, bound to the request's nonce. A pull never accepts data it can't verify came from the connected site, so a proxy, a DNS mistake or a look-alike site can't feed a database into the receiving site.
- **T2.4** **Every body is encrypted end to end** (authenticated encryption, libsodium, built into PHP) with the connection's encryption subkey, on top of HTTPS. HTTPS alone is not enough here: a CDN such as Cloudflare ends TLS and would see the whole database in plain text, which breaks "no data passes through any third-party server". It also covers local addresses where plain HTTP is allowed.
- **T2.5** HTTPS with certificate checks is required, except to local development addresses (localhost, `127.0.0.0/8`, `::1`, `.test`, `.local`, `.localhost`). Certificate checks can be turned off only for those, with a warning.
- **T2.6** Checks run cheapest first, before any database or file work: size limit, timestamp, signature, nonce, then the site's switches (T4). An unsigned or wrongly signed request gets the same short refusal every time and costs almost nothing.

### T3 The site-to-site endpoint and compatibility mode

- **T3.1** One fixed route (R7a). Its permission check is the signature check; nothing behind it runs without a valid signature. No other route, AJAX action or query variable does migration work without a logged-in administrator.
- **T3.2** Compatibility mode (B7) skips other plugins only after the must-use plugin has verified the signature itself. An unsigned request to the route loads the site normally, so it can't be used to switch off a security plugin.
- **T3.3** The endpoint only does what the receiving site's switches allow (T4), reads and writes only inside the parts being migrated (T6), and never runs SQL or PHP sent by the other side (T5).
- **T3.4** Repeated failed signatures from one address are slowed down for 15 minutes, using a short-lived counter keyed by a keyed hash of the address. The address itself is never stored or logged (plugin standard). A key can't realistically be guessed; this is to stop wasted work.

### T4 What each site allows (C5, C7)

- **T4.1** On every site, **accepting pushes and serving pulls are both off until an administrator turns them on**, each on its own. The connect screen says which one the other site needs and why.
- **T4.2** Every switch (C7) is enforced on the site being read from or written to, on every request (C7b). Switches set in code can't be changed from the admin.
- **T4.3** **Serving `wp-config.php` is off on every site**, and can only be turned on by that site's own administrator. Choosing it on the other site (M7) is not enough, so a stolen key can't read the database password.
- **T4.4** An optional list of addresses allowed to connect, per site. Off by default, because many hosts and home connections change address.
- **T4.5** Every incoming push, pull and merge is recorded in the receiving or serving site's history (P4), naming the other site. Each site's administrator is emailed when another site pushes into it or merges into it, on by default and can be turned off.

### T5 Data arriving at a site

- **T5.1** **The other site never sends SQL to be run.** Data arrives as rows and values, and the receiving site builds every statement itself with prepared values, under the temporary prefix (S1).
- **T5.2** Table definitions from the other site are parsed and checked against an allow-list (column types, keys, engine, charset, collation, table names under the site's prefix), then rebuilt by the receiving site. Anything outside the list stops the migration with the table and the reason.
- **T5.3** Importing an `.sql` file (E2) runs it through the same parser, including the statements MySQL runs from inside `/*! … */` comments (common in `mysqldump` files), which are checked like any other statement, never skipped as comments: only table creation and dropping under the temporary prefix, row inserts, comments and a short list of harmless session settings. Anything else (another database, `GRANT`, `LOAD DATA`, `INTO OUTFILE`, functions, triggers, procedures, events) is refused with its line number.
- **T5.4** **Serialised data is never passed to `unserialize()`.** Find and replace (F3) edits serialised strings with its own parser, which changes the strings and recalculates lengths without creating any object, so PHP object injection can't happen. JSON is decoded as arrays, never objects with behaviour. Base64 is decoded only to look for serialised data or JSON inside.
- **T5.5** Imported profiles (W1d), ignore files (M8b) and everything shown from the other site (table names, file names, error text) are treated as untrusted: checked against their format, size-limited and escaped on output.

### T6 Files

- **T6.1** Every path, sent or received, is normalised and checked to be inside the part's own folder: no `..`, absolute paths, drive letters, null bytes, or links pointing outside. The receiving site refuses anything else and names it.
- **T6.2** This plugin's own folder and its must-use plugin are never overwritten (M4). `wp-config.php` follows T4.3.
- **T6.3** The media part refuses files PHP would run (`.php`, `.phtml`, `.phar` and similar) and lists them. Themes, plugins and must-use plugins are code by nature, so pushing them means trusting the sending site's administrator; the confirmation says so.
- **T6.4** Archives (E1–E4) are checked before extracting: every entry passes T6.1 (no "zip slip"), with limits on entry count, total size and compression ratio. Totals are checked against the free disk space first (S6).

### T7 Files the plugin leaves on disk

- **T7.1** Temporary files, backups, exports and merge baselines go outside the web root where the host allows. Otherwise they go in a folder under `uploads` with a random 32-character name, an `index.php`, and deny rules for Apache, LiteSpeed and IIS. The plugin checks at start-up whether that folder can be read over the web; if it can (e.g. Nginx), it says so and names the fix.
- **T7.2** Files are created readable by the owner only (`0600`, folders `0700`) where the host allows.
- **T7.3** Downloads (exports, logs) go through PHP with a capability and nonce check, never as a direct URL.
- **T7.4** Exports are encrypted with a password chosen when exporting (required for archives that will use the installer, optional otherwise), so a leaked archive is unreadable. Backups are encrypted with the site's own key.
- **T7.5** Temporary files are removed when their step ends, and backups as set in R6. Uninstall removes all of them (plugin standard).

### T8 Administrators, browsers and WP-CLI

- **T8.1** Every screen, AJAX action and admin REST call checks `manage_options`. On multisite, **only super admins** can use the plugin, because a subsite's migration can touch network tables (users).
- **T8.2** Every action that changes anything checks a nonce (CSRF). Starting a migration needs a fresh nonce from the confirmation screen (S7), so it can't be started by a link.
- **T8.3** The confirmation names the receiving site and what will be overwritten. For a push into a site whose environment type is `production`, the administrator types that site's address to confirm.
- **T8.4** WP-CLI is trusted (shell access already owns the site) but obeys every switch (C7b), and asks for the same confirmation unless `--yes` is given.

### T9 The blank-server installer (E4, E4a)

The highest-risk part: a PHP file on a public server, with no WordPress around it to protect it.

- **T9.1** The file name holds 128 random bits, so it can't be found by guessing.
- **T9.2** The archive is encrypted with a key derived from the export password (Argon2id). Without the password the installer can do nothing, and a found archive reveals nothing.
- **T9.3** Wrong passwords are slowed down, then locked for 15 minutes after 5 failures. A correct password ties the install to that browser session; another browser can't take over part-way.
- **T9.4** It refuses to run if WordPress is already installed in that folder or the database already has tables with the chosen prefix, and stops for good once it has finished.
- **T9.5** When finished, it deletes itself, the archive and its temporary files, then checks they are gone. If any remain, it says which, in large text, with how to remove them.
- **T9.6** Database details are entered over HTTPS. Over plain HTTP (common on a new server before its domain points at it) the installer warns and needs a tick to go on.
- **T9.7** The installer depends on nothing outside itself and the archive, and checks the archive's integrity before writing anything.

### T10 Outbound requests

- **T10.1** Requests go only to the address an administrator saved for the connection. Redirects are followed only to the same host (e.g. `http` to `https`). Other redirects stop with the address shown.
- **T10.2** Response size and time are limited per request.
- **T10.3** Basic-auth passwords (C4) are stored encrypted like keys (T1.3) and sent only to that connection's host, never over plain HTTP except to local addresses.

### T11 Logs, errors and telemetry

- **T11.1** Never logged at any level: keys, subkeys, signatures, nonces, basic-auth passwords, export passwords, database passwords, request bodies, row data, IP addresses (plugin standard §3).
- **T11.2** Errors sent back to the other site are only sent after the request's signature has been verified; unsigned callers get the generic refusal (T2.6). Error text shown in admin is escaped (T5.5).
- **T11.3** Telemetry follows the other plugins: opt-in, counts only, never addresses, content or keys.

### T12 Availability and integrity of the receiving site

- **T12.1** One migration at a time per site, with a lock that expires if its owner stops responding, so two can't write at once.
- **T12.2** Nothing replaces live tables or files until everything has arrived and passed its checks (S1). A failure or a cancel leaves the site as it was.
- **T12.3** Request sizes are capped and every step is time-limited (R1), so one request can't exhaust a host.

### T13 Supply chain and releases

- **T13.1** No third-party code at runtime unless it is reviewed, pinned and listed. libsodium is part of PHP.
- **T13.2** The repository controls in the workspace security standard: signed commits and tags, pinned GitHub Actions, Dependabot, gitleaks, secret scanning.
- **T13.3** The WordPress.org account has two-factor authentication. Releases go through the existing `wp-release` route only.

## What a stolen key allows

A key belongs to one connection. With it, an attacker can act as that connected site, but only within what the other site allows (T4).

| The site whose key leaked allows | The attacker can | Limits |
|---|---|---|
| Nothing (the default, T4.1) | Nothing | — |
| Serving pulls | Read the database and the chosen file parts | Not `wp-config.php` (T4.3); the pull shows in history (T4.5) |
| Accepting pushes | Overwrite the database and code: full takeover | Backup and rollback (S2, S3); emailed alert (T4.5); address list if on (T4.4) |

**What to do:** regenerate the key (T1.4), which stops it at once; check the history (P4); roll back an unwanted push (S3). The Help tab covers this under Troubleshooting.

## Accepted risks

- A full compromise of either server exposes that site's keys, saved passwords and data. Encrypting keys at rest (T1.3) only protects against a database-only leak.
- An administrator of one connected site can, by design, read or overwrite the other site within what that site allows. Connecting two sites is trusting both sites' administrators.
- Plain HTTP to local development addresses (T2.5). Bodies are still encrypted (T2.4).
- On hosts where a folder under `uploads` can't be protected and the web root can't be avoided, backups rely on a random folder name and on encryption (T7.1, T7.4). The plugin tells the administrator.
- Pushing themes and plugins sends code; the receiving site trusts the sending site's administrator for it (T6.3).

## Security tests

Each control gets tests in the milestone that builds it. As a minimum:

- **Signing:** wrong key, altered body, altered route, replayed nonce, old and future timestamps, addressed to another site, unsigned and wrongly signed responses.
- **Compatibility mode:** an unsigned request to the route loads every plugin.
- **Switches:** every switch refused on the serving or receiving site, set in the admin and in code.
- **Paths:** a corpus of traversal, absolute, link and encoded paths; archive "zip slip" and size bombs.
- **SQL:** an allow-list corpus of statements that must be refused, each with its line number.
- **Serialised data:** object-injection payloads are edited as text and never create objects.
- **Installer:** wrong password lock, second browser, already installed, self-delete and leftover warnings.
- **Files on disk:** the storage folder is checked for web access, and file permissions are right.
- **Before 1.0.0:** a full review of the code against this document, with every control checked off and the result recorded in `docs/security-review.md`.

## Decisions (20 December 2026, all approved by Hayden)

1. Every body is encrypted end to end with the connection key, on top of HTTPS (T2.4).
2. Accepting pushes and serving pulls are off on every site until turned on there (T4.1).
3. Serving `wp-config.php` is off on every site and can only be turned on by that site (T4.3).
4. Email the administrator on every incoming push or merge, on by default (T4.5).
5. Typing the site's address to confirm a push into a production site (T8.3).
6. Only super admins on multisite (T8.1).
7. Keys stored encrypted with the `wp-config.php` salts; changing the salts means re-entering connections (T1.3).
8. The installer allows plain HTTP after a warning and a tick (T9.6).
9. Optional allowed-address list per site, off by default (T4.4).

## Amendments proposed after the independent reviews (20 December 2026)

Two independent reviews of the architecture found places where these controls couldn't be met as written, or weren't strict enough. Each amendment replaces or adds to the control named; once signed off, the controls above are rewritten to match.

- **A1 (T1.2, T4.1, T4.4) A secret per connection.** Pairing creates one secret per connection (see A15), not one key per site, so a secret can be revoked for one peer, and history and alerts name the peer the request was verified with. On each site, per connection, "accept pushes" and "serve pulls" are off until that site's administrator turns them on, and the optional allowed-address list (T4.4) is per connection, proxy-aware as A5. A push carried as a pull (R7b) is a push for every permission, switch, alert and confirmation: it needs the receiving site's "accept pushes" as well as the sending site's "serve pulls", and the receiving site checks its own setting when told to conduct and on every chunk.
- **A2 (T1.3, T1.4) Revoke and re-pair.** "Regenerating a key" becomes revoking or re-pairing a connection. It stops transfers at once but never a commit already in progress; the receiving site finishes or undoes it on its own. If the salts change, connections are re-paired.
- **A3 (T2.1, T2.4, T2.6) Exact construction.** Two different nonces: the **replay nonce** (128-bit, in the signed headers, stored until expiry) and the **AEAD nonce** (192-bit, random per message). Separate encryption subkeys for requests and responses, so a request can't be reflected as a response. The operation, part, job and lease generation travel in the signed headers, so permissions and switches are checked after the signature and replay nonce and before decryption.
- **A4 (T2.5, T3.1, new T3.5) Self-requests.** The background driver's requests to its own site go through the exchange route, signed with a subkey derived from a random site secret (stored as T1.3 describes, never a connection secret), timestamped and with replay nonces. There is no bearer token anywhere. Certificate checks are turned off for these requests only, the one exception to T2.5.
- **A5 (T3.4) Rate limiting behind proxies.** A visitor's address is taken from `CF-Connecting-IP` (or a configured proxy header) only when the request comes from that proxy's published ranges. Repeated failures get an immediate `429`, never a delay that ties up PHP.
- **A6 (T4.3) `wp-config.php` both ways.** Accepting `wp-config.php` is also off on every site and can only be turned on by the receiving site. A copy of it is only ever kept outside the web root; if that isn't possible, the job refuses to replace it.
- **A7 (T4.5) Alerts reach the right person.** The alert address is captured when the job starts; alerts are sent when an incoming push or merge starts and when it ends; `admin_email` is kept by default (S4).
- **A8 (T5.2, T5.3) Real-world SQL.** Foreign keys are accepted, with constraint names given a job suffix. The import allow-list also accepts, for tables created in the same file, `ALTER TABLE … ADD [PRIMARY|UNIQUE|FULLTEXT] KEY`, `MODIFY … AUTO_INCREMENT` and `REPLACE INTO`, and ignores `LOCK`/`UNLOCK TABLES`, `DISABLE`/`ENABLE KEYS`, `START TRANSACTION` and `COMMIT`. Statements inside `/*! … */` are checked like any other. Table names are rewritten to the temporary prefix. Everything else stays refused.
- **A9 (T6.1, T6.2, T6.3) Links, storage and media.** Links are followed only when they stay inside the same part, never to `wp-config.php`. This plugin's folder, must-use plugin and storage folder are never read for transfer, replaced or deleted. Media never accepts, in either direction, a name with a PHP-runnable extension anywhere in it, in any case (`.php`, `.php3`–`.php8`, `.phtml`, `.pht`, `.phps`, `.phar`, `.shtml`), or server configuration files (`.htaccess`, `.user.ini`, `php.ini`, `web.config`). The receiving site's protective `.htaccess` files in uploads are kept. Incoming `.htaccess` files elsewhere are staged under a temporary name so they can't weaken the staging folder's rules.
- **A10 (T7.2) Permissions.** Owner-only modes apply to the staging folder itself, backups, exports and logs. Files bound for the live site get the mode of what they replace, or WordPress's defaults.
- **A11 (T7.1, T7.4) Backups.** Database backups are tables protected by the same database credentials as the live tables, not encrypted. File backups and staging go outside the web root when that is on the same device, otherwise inside `wp-content` with T7.1's protections (random name, deny rules, `index.php`, the web-access check). Exports are encrypted only as `.hsm` (required for the installer, optional otherwise); there are no encrypted ZIPs. The fourth accepted risk is reworded to match: on such hosts, file backups and staging rely on the random folder name and deny rules.
- **A12 (T11.1) Redaction when written.** Logs are redacted when written, never afterwards; quoted values are stripped from MySQL error text, which can contain row data. Pairing codes and sign-in tokens join the list of things never logged.
- **A13 (new T12.4–T12.8) Integrity during a job.**
  - **T12.1 (reworded)** A site serves or receives one job at a time: the job row with a live lease is the site's lock; the commit also holds a database lock named for that database and prefix, so unrelated sites on one MySQL server never share it.
  - **T12.4** Every request carries the job's lease generation; lower generations are refused, so a stale chunk can't write, commit or roll back.
  - **T12.5** The receiving site runs the commit from its journal in time-budgeted requests under WordPress's `.maintenance` (with a heartbeat so a stalled commit ends maintenance in about a minute) and the database lock; the must-use plugin finishes or reverses an interrupted commit on the next request of any kind.
  - **T12.6** Before a commit, changes on the receiving site since the plan are measured; an overwrite with changes waits for the person, a merge re-classifies them; after the commit, backup tables are scanned for anything newer and it is reported.
  - **T12.7** The table rename and the `AUTO_INCREMENT` change that reserves ID blocks each wait at most 2 seconds for locks and retry, so a busy table can't hang the site.
  - **T12.8** This plugin's own options, tables, temp and backup tables are never read for any action, so secrets and connections can't travel in a pull or export.
- **A14 (new T14, Ways in) Sign-in hand-over (S5, pulls only).** The commit of a pull mints a one-time token: random, stored hashed with the person's login and tied to a cookie set on the browser that started the job, valid 15 minutes, used once. The screen exchanges it for a normal login as the same administrator, if that login is an administrator in the incoming data. Pushes have no hand-over. No exchange response sets a cookie and nothing is emailed.
- **A15 (T1.1, T1.5, T3.1) Pairing.** A site shows a pairing code (single use, valid 30 minutes) holding its canonical address and at least 128 random bits; it is stored hashed with its expiry. The site the code is entered on makes the request. The two sites do an X25519 key exchange authenticated with a key derived from the code (the pairing request's signature, so T3.1 holds), and the connection secret is derived from the key exchange, the code and the transcript; it is never sent, so a recorded exchange (for example at a CDN) plus a later-leaked code reveals nothing. Pairing attempts are rate-limited (A5). Both sites show the peer's verified address and a short fingerprint before any permission can be turned on. Secrets are never shown.
- **A16 (T8.3, T10.1, other) Smaller corrections.**
  - The typed-address confirmation applies to any job that writes into a production site, including pulls and R7b pushes; the screen notes that sites without an environment type count as production.
  - Connecting shows a redirect's destination for the administrator to confirm, then stores the address the site reports for itself; exchange requests never follow redirects.
  - The `sodium` extension is required (RA6); there is no `sodium_compat` fallback.

- **A17 (wording throughout) Secrets, not site keys.** The Assets and Actors tables, the T1 heading, T1.3, "What a stolen key allows" and Decision 7 are reworded from a per-site key to a per-connection secret, and from "regenerate" to "revoke or re-pair". "What a stolen key allows" becomes "What a stolen connection secret allows": it grants only what the other site allows that one connection.
- **A18 (T2.3) Responses bound to requests.** A response's associated data holds its request's replay nonce and operation, so a recorded response can't be replayed for another request.
- **A19 (T5.4, Ways in 6, T7.1) Matching the design.** JSON is never decoded: a tokeniser edits its string tokens in place. Merge baselines are rows in the plugin's table, not files on disk.
- **A20 (T4.2, C7a) Owners' file locks respected.** When `DISALLOW_FILE_MODS` is set, themes, plugins, must-use plugins and root files can't be written by this plugin, as if locked in code. The plugin never deletes or overwrites a `.maintenance` file it didn't write.
- **Security tests added:** pairing (wrong code, expired code, replayed transcript, a recorded exchange plus a leaked code), sign-in tokens (reuse, expiry, another browser), fencing (a stale generation on write, commit and rollback), the commit (killed at every journal entry, a foreign `.maintenance`, a request running across the rename), replayed responses, and R7b without the receiving site's "accept pushes".

## Open questions

None.
