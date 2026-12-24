# Honeill Site Migration: threat model

- **Stage:** Threat model (signed off by Hayden, 2026-12-20, including the changes after three independent reviews) · **Last updated:** 2026-12-20
- **Covers:** [requirements](requirements.md) as signed off on 2026-12-20. Written before any transfer code, as the requirements ask. The [architecture](architecture.md) must meet every control here; anything it can't meet comes back here first.

## Why this matters

This plugin can read a whole site and overwrite a whole site, including its PHP code. Anyone who can make it do that for them owns the site, and the server account it runs on. So the plugin is treated as a remote administration tool: every way in is closed unless it carries proof that an administrator of one of the two sites asked for it.

## What we protect

| Asset | Why it matters |
|---|---|
| Each site's database | Users and password hashes, email addresses, orders and other personal data, every setting |
| Each site's files | Plugin and theme code (writing it is code execution), `wp-config.php` (database password, salts), uploads |
| Connection secrets | A secret is the power to do whatever the other site allows that one connection to do |
| Pairing codes and sign-in tokens | Short-lived, but each opens a connection or a login while it lasts |
| Saved basic-auth passwords (C4) | Open the other site's password-protected staging |
| Backups, export archives and temporary files | A full copy of a site sitting on disk or in backup tables |
| The blank-server installer (E4) | A PHP file on a public server that installs a site and takes database credentials |
| A working receiving site | A half-written or wrongly written site is an outage |
| Our release pipeline | A tampered release would reach every site that runs the plugin |

## Who might attack

| Actor | Can do | Wants |
|---|---|---|
| Anyone on the internet | Send any request to any site running the plugin; find files left in public folders | Read a database, plant code, take a site over |
| Someone holding a stolen connection secret | Send correctly signed requests as one connected site | The same, without needing a flaw |
| Someone who finds a pairing code (in chat or email) | Try to pair before or after it is used | A connection of their own |
| A logged-in user below administrator (editor, shop manager, subscriber) | Use wp-admin and AJAX with their own nonces | Reach migration actions they shouldn't |
| A web page an administrator visits | Make the admin's browser send requests (CSRF) | Start a migration or change a setting |
| A network attacker, or a proxy in the middle (including a CDN like Cloudflare that ends TLS) | Read, record or alter traffic between the sites | Read the data, feed in their own, or work out a secret |
| The other site in a connection, if it is compromised or its admin is hostile | Send signed requests and signed responses | Use the connection to attack this site beyond what was agreed |
| Someone with a copy of a file this plugin made (an export, a backup, an SQL file, a profile) | Hand it to an administrator to import | Get their content or code into a site |
| Another account on the same shared server | Read world-readable files; share the MySQL server | Copy backups and exports; interfere with locks |

**Trusted by design:** an administrator of a site (they can already change everything on it), anyone with shell access running WP-CLI, and the server itself. If either server is fully compromised, its secrets and data are exposed; that is accepted (see [Accepted risks](#accepted-risks)).

## Ways in

1. **wp-admin screens, AJAX and admin REST calls** from a logged-in browser.
2. **The site-to-site endpoint:** one fixed REST route that the other site calls, including pairing requests.
3. **The must-use plugin**, which runs before other plugins on every request (compatibility mode, commit recovery).
4. **WP-CLI.**
5. **Files the plugin reads:** imported archives and SQL, imported profiles, `.migrateignore` and `.gitignore` files, data arriving in a push or a pull.
6. **What the plugin leaves behind:** temporary files and tables, backups (tables and files), exports.
7. **The blank-server installer**, a standalone PHP file reachable by URL.
8. **Outbound requests** to the address an administrator confirmed for the other site.
9. **The sign-in hand-over** after a pull (T14).

## Controls

Each control has an ID so the architecture, tests and issues can point at it.

### T1 Pairing and connection secrets

- **T1.1** A site shows a pairing code: single use, valid 30 minutes, holding the site's canonical address and at least 128 random bits from `random_bytes()`, stored hashed with its expiry. The administrator enters it on the other site, which makes the pairing request. The two sites do an X25519 key exchange (`sodium_crypto_kx`) authenticated with a key derived from the code; the **connection secret** is derived (HKDF) from the key exchange, the code and the exchange's transcript and is never sent. Someone who recorded the exchange and later finds the code still can't work out the secret. Pairing attempts are rate-limited (T3.4). Both sites show the peer's verified address and a short fingerprint before any permission can be turned on. The code is dead after use.
- **T1.2** There is one secret per connection, not one key per site. Subkeys are derived from it (HKDF) for signing, for encrypting requests and for encrypting responses, so none is used for two purposes. A separate random **site secret** (never a connection secret) is used only for the site's requests to itself (T3.5).
- **T1.3** Secrets are stored encrypted at rest, with a key derived from the site's `wp-config.php` salts, not stored in the database. A database leak alone (a stolen SQL dump, an SQL injection in another plugin) then does not reveal secrets. If the salts change, connections are re-paired, with that reason. Missing or sample salts are warned about.
- **T1.4** Revoking or re-pairing a connection (C5) stops its transfers at once. It never stops a commit already in progress: the receiving site finishes or undoes that on its own (T12.5).
- **T1.5** Secrets are never shown, logged, exported, put in profiles (W1d) or "Copy for support", or put in URLs.

### T2 Signed and encrypted messages

- **T2.1** Every request between sites carries, in signed headers: protocol version, connection ID, direction, the receiving site's address, timestamp, a 128-bit random **replay nonce**, job ID, lease generation, operation and part; and an HMAC-SHA-256 over all of those plus the method, route and a hash of the body. Signatures are compared with `hash_equals()`.
- **T2.2** A request is refused if the timestamp is more than 5 minutes from the receiving server's clock, if the replay nonce has been seen before (nonces kept until they expire, with a unique key so racing replays fail too), or if it is addressed to a different site. Pairing measures the clock difference and refuses, with the difference shown, if it is too large to work.
- **T2.3** **Responses are signed and encrypted too**, and their associated data holds the request's replay nonce and operation, so a recorded response can't be replayed for another request. A pull never accepts data it can't verify came from the connected site.
- **T2.4** **Every body is encrypted end to end** with XChaCha20-Poly1305 (libsodium), a fresh random 192-bit AEAD nonce per message, under the subkey for its direction, with the signed headers as associated data, on top of HTTPS. HTTPS alone is not enough: a CDN such as Cloudflare ends TLS and would see the whole database in plain text. It also covers local addresses where plain HTTP is allowed. A request can't be reflected back as a response.
- **T2.5** HTTPS with certificate checks is required, except to local development addresses (localhost, `127.0.0.1/8`, `::1`, `.test`, `.local`, `.localhost`), where checks can be turned off with a warning, and the site's requests to itself (T3.5).
- **T2.6** Checks run cheapest first, before any database or file work: size, protocol version, timestamp, signature, replay nonce, lease generation, then the connection's permissions and the switches (read from the signed headers), and only then decryption. An unsigned or wrongly signed request gets the same short refusal every time and costs almost nothing.

### T3 The endpoint, the must-use plugin and self-requests

- **T3.1** One fixed route (R7a). Its permission check is the signature check (for pairing, the code-authenticated key exchange); nothing behind it runs without one. No other route, AJAX action or query variable does migration work without a logged-in administrator.
- **T3.2** Compatibility mode (B7) skips other plugins only after the must-use plugin has verified the signature itself. An unsigned request loads the site normally, so it can't be used to switch off a security plugin.
- **T3.3** The endpoint only does what the connection and the switches allow (T4), reads and writes only inside the parts being migrated (T6), and never runs SQL or PHP sent by the other side (T5).
- **T3.4** Repeated failures (signatures, pairing) from one address get an immediate `429` for 15 minutes, never a delay that ties up PHP. The address comes from `CF-Connecting-IP` (or a configured proxy header) only when the request arrives from that proxy's published ranges; it is kept only as a keyed hash in a short-lived counter, never stored or logged (plugin standard).
- **T3.5** The background driver's requests to its own site go through the same route, signed with a subkey from the site secret, timestamped and with replay nonces. There is no bearer token anywhere.

### T4 What each site allows (C5, C7)

- **T4.1** On every site, per connection, **"accept pushes from this site" and "serve pulls to this site" are off until that site's administrator turns them on**. A push carried as a pull (R7b) is a push for every permission, switch, alert and confirmation: it needs the receiving site's "accept pushes" and the sending site's "serve pulls"; the receiving site checks its own setting when told to conduct and on every chunk.
- **T4.2** Every switch (C7) is enforced on the site being read from or written to, on every request (C7b). Switches set in code can't be changed from the admin. When `DISALLOW_FILE_MODS` is set, themes, plugins, must-use plugins and root files are locked off as if set in code.
- **T4.3** **Serving and accepting `wp-config.php` are off on every site**; each can only be turned on by that site's own administrator. A copy of it is only ever kept outside the web root; if that isn't possible, the job refuses to replace it.
- **T4.4** An optional list of addresses allowed to use a connection, per connection, worked out as in T3.4. Off by default, because many hosts and home connections change address.
- **T4.5** Every incoming push, pull and merge is recorded in the receiving or serving site's history (P4), naming the connection it was verified with. The site's administrator is emailed when another site pushes or merges into it, when it starts and when it ends; the address is captured when the job starts, and `admin_email` is kept on the receiving site by default (S4). On by default; can be turned off.

### T5 Data arriving at a site

- **T5.1** **The other site never sends SQL to be run.** Data arrives as rows and values, and the receiving site builds every statement itself with prepared values, under the temporary prefix (S1).
- **T5.2** Table definitions from the other site are parsed and checked against an allow-list (column types, keys including foreign keys, engine, charset, collation, table names under the site's prefix), then rebuilt by the receiving site, with foreign-key constraint names given a job suffix. Anything outside the list stops the migration with the table and the reason.
- **T5.3** Importing an `.sql` file (E2) runs it through the same parser, including statements inside `/*! … */` comments, which are checked like any other. Accepted: table creation and dropping, row inserts and `REPLACE INTO`, and for tables created in the same file `ALTER TABLE … ADD [PRIMARY|UNIQUE|FULLTEXT] KEY` and `MODIFY … AUTO_INCREMENT`; ignored: comments, a short list of harmless session settings, `LOCK`/`UNLOCK TABLES`, `DISABLE`/`ENABLE KEYS`, `START TRANSACTION` and `COMMIT`. Table names are rewritten to the temporary prefix. Anything else (another database, `GRANT`, `LOAD DATA`, `INTO OUTFILE`, functions, triggers, procedures, events) is refused with its line number.
- **T5.4** **Serialised data is never passed to `unserialize()`, and JSON is never decoded.** Find and replace (F3) edits serialised strings with its own walker, which changes strings and recalculates lengths without creating any object, and edits JSON string tokens in place with its own tokeniser. Base64 is decoded only to look for serialised data or JSON inside.
- **T5.5** Imported profiles (W1d), ignore files (M8b) and everything shown from the other site (table names, file names, error text) are untrusted: checked against their format, size-limited and escaped on output.

### T6 Files

- **T6.1** Every path, sent or received, is normalised and checked to be inside the part's own folder: no `..`, absolute paths, drive letters or null bytes. Links are followed only when their target stays inside the same part, never to `wp-config.php`, except linked code folders (T6.5). The receiving site refuses anything else and names it.
- **T6.2** This plugin's folder, its must-use plugin and its storage folder are never read for transfer, replaced or deleted, on either site (M4). `wp-config.php` follows T4.3.
- **T6.3** Media never accepts, in either direction, a name with a PHP-runnable extension anywhere in it, in any case (`.php`, `.php3`–`.php8`, `.phtml`, `.pht`, `.phps`, `.phar`, `.shtml`), or server configuration files (`.htaccess`, `.user.ini`, `php.ini`, `web.config`). The receiving site's protective `.htaccess` files in uploads are kept. Incoming `.htaccess` files elsewhere are staged under a temporary name. Themes, plugins and must-use plugins are code by nature, so sending them means trusting the sending site's administrator; the confirmation says so.
- **T6.4** Archives (E1–E4) are checked before extracting: every entry passes T6.1 (no "zip slip"), with limits on entry count, total size and compression ratio. Totals are checked against the free disk space first (S6).
- **T6.5** A theme, plugin or must-use plugin folder that is itself a link is read from its target only when sending or exporting, and only if the target is a readable folder holding a real theme or plugin header and is not, and does not contain, the WordPress root, `wp-config.php` or this plugin's storage; links inside it are held to T6.1 from the target. It is listed on the plan as a followed link. On the receiving site such a folder is never swapped, renamed, deleted or written through.

### T7 What the plugin leaves behind

- **T7.1** Staging, file backups and exports go outside the web root when that is on the same device as the part. Otherwise they go in a folder under `uploads` with a random 32-character name, an `index.php`, and deny rules for Apache, LiteSpeed and IIS. The plugin checks whether that folder can be read over the web; if it can (e.g. Nginx), it says so and names the fix.
- **T7.2** The staging folder itself, backups, exports and logs are owner-only (`0600`, folders `0700`) where the host allows. Files bound for the live site get the mode of what they replace, or WordPress's defaults.
- **T7.3** Downloads (exports, logs) go through PHP with a capability and nonce check, never as a direct URL.
- **T7.4** Exports used with the installer are encrypted as `.hsm` with a password chosen when exporting (optional for other exports, which are plain ZIP or SQL; there are no encrypted ZIPs). Database backups are tables protected by the same database credentials as the live tables. This plugin's temp and backup tables are never read for any action.
- **T7.5** Temporary files and tables are removed when their job ends or is abandoned, and backups as set in R6. Uninstall removes all of them (plugin standard).

### T8 Administrators, browsers and WP-CLI

- **T8.1** Every screen, AJAX action and admin REST call checks `manage_options`. On multisite, **only super admins** can use the plugin, because a subsite's migration can touch network tables (users).
- **T8.2** Every action that changes anything checks a nonce (CSRF). Starting a migration needs a fresh nonce from the confirmation screen (S7), so it can't be started by a link.
- **T8.3** The confirmation names the receiving site and what will be overwritten. For any job that writes into a site whose environment type is `production` (pulls and R7b pushes included), the administrator types that site's address to confirm; the screen notes that sites without an environment type count as production.
- **T8.4** WP-CLI is trusted (shell access already owns the site) but obeys every switch (C7b), and asks for the same confirmation unless `--yes` is given.

### T9 The blank-server installer (E4, E4a)

The highest-risk part: a PHP file on a public server, with no WordPress around it to protect it.

- **T9.1** The installer's file name and the archive's file name each hold 128 random bits, so neither can be found by guessing.
- **T9.2** The archive is encrypted with a key derived from the export password (Argon2id); a minimum password strength is enforced when exporting, or a passphrase is generated. Without the password the installer can do nothing, and a found archive reveals nothing.
- **T9.3** Wrong passwords are slowed down, then locked for 15 minutes after 5 failures. A correct password ties the install to that browser session; another browser can't take over part-way. Secrets kept between steps are in an owner-only file encrypted with a key held only in the browser's cookie.
- **T9.4** It refuses to run if WordPress is already installed in that folder or the database already has tables with the chosen prefix, and stops for good once it has finished.
- **T9.5** When finished, it deletes itself, the archive and its temporary files, then checks they are gone. If any remain, it says which, in large text, with how to remove them.
- **T9.6** Database details are entered over HTTPS. Over plain HTTP (common on a new server before its domain points at it) the installer warns and needs a tick to go on.
- **T9.7** The installer depends on nothing outside itself and the archive (the `sodium` extension apart, which it checks first), and checks the archive's integrity before writing anything.

### T10 Outbound requests

- **T10.1** Requests go only to the address confirmed for the connection: connecting shows any redirect's destination for the administrator to confirm, then stores the address the site reports for itself. Exchange requests never follow redirects.
- **T10.2** Response size and time are limited per request.
- **T10.3** Basic-auth passwords (C4) are stored encrypted like secrets (T1.3) and sent only to that connection's host, never over plain HTTP except to local addresses.

### T11 Logs, errors and telemetry

- **T11.1** Redacted when written, never afterwards. Never logged at any level: secrets, subkeys, pairing codes, sign-in tokens, signatures, nonces, basic-auth passwords, export passwords, database passwords, request bodies, row data, IP addresses (plugin standard §3). Quoted values are stripped from MySQL error text, which can contain row data.
- **T11.2** Errors sent back to the other site are only sent after the request's signature has been verified; unsigned callers get the generic refusal (T2.6). Error text shown in admin is escaped (T5.5).
- **T11.3** Telemetry follows the other plugins: opt-in, counts only, never addresses, content or secrets.

### T12 Integrity of the receiving site during a job

- **T12.1** A site serves or receives one job at a time: the job row with a live lease is the site's lock. The commit also holds a database lock named for that site's database and prefix, so unrelated sites on the same MySQL server never share it.
- **T12.2** Nothing replaces live tables or files until everything has arrived and passed its checks (S1). A failure or a cancel leaves the site as it was, including new media moved in early.
- **T12.3** Request sizes are capped and every step is time-limited (R1), so one request can't exhaust a host.
- **T12.4** Every request carries the job's lease generation; lower generations are refused, so a stale chunk can't write, commit or roll back.
- **T12.5** The receiving site runs the commit from its journal in time-budgeted requests under WordPress's `.maintenance` (with its own marker, and a heartbeat so a stalled commit ends maintenance in about a minute) and the database lock. The must-use plugin finishes or reverses an interrupted commit on the next request of any kind. The plugin never removes a `.maintenance` it didn't write.
- **T12.6** Before a commit, changes on the receiving site since the plan are measured: an overwrite with changes waits for the person, a merge re-classifies them. Requests already running get up to 10 seconds to finish once maintenance starts. After the commit, backup tables and new live tables are scanned for anything that slipped through, and it is reported.
- **T12.7** The table rename and the `AUTO_INCREMENT` change that reserves ID blocks each wait at most 2 seconds for locks and retry, so a busy table can't hang the site.
- **T12.8** This plugin's own options, tables, temp and backup tables are never read for any action, so secrets and connections can't travel in a pull or export.

### T13 Supply chain and releases

- **T13.1** No third-party code at runtime unless it is reviewed, pinned and listed. libsodium is part of PHP; the `sodium` extension is required.
- **T13.2** The repository controls in the workspace security standard: signed commits and tags, pinned GitHub Actions, Dependabot, gitleaks, secret scanning.
- **T13.3** The WordPress.org account has two-factor authentication. Releases go through the existing `wp-release` route only.

### T14 Sign-in hand-over after a pull (S5)

- **T14.1** The commit of a pull mints a one-time token: random, stored hashed with the person's login, tied to a cookie set on the browser that started the job, valid 15 minutes, used once. The screen exchanges it for a normal login as the same administrator, only if that login is an administrator in the incoming data; otherwise it lists the incoming administrator logins. Pushes have no hand-over. No exchange response sets a cookie and nothing is emailed.

## What a stolen connection secret allows

A secret belongs to one connection. With it, an attacker can act as that connected site, but only within what the other site allows that connection (T4).

| The other site allows this connection | The attacker can | Limits |
|---|---|---|
| Nothing (the default, T4.1) | Nothing | — |
| Serving pulls | Read the database and the chosen file parts | Not `wp-config.php` (T4.3); not this plugin's data (T12.8); the pull shows in history (T4.5) |
| Accepting pushes | Overwrite the database and code: full takeover | Backup and rollback (S2, S3); emailed alert at start and end (T4.5); allowed addresses if on (T4.4) |

**What to do:** revoke or re-pair the connection (T1.4), which stops it at once; check the history (P4); roll back an unwanted push (S3). The Help tab covers this under Troubleshooting.

## Accepted risks

- A full compromise of either server exposes that site's secrets, saved passwords and data. Encrypting secrets at rest (T1.3) only protects against a database-only leak.
- An administrator of one connected site can, by design, read or overwrite the other site within what that site allows. Connecting two sites is trusting both sites' administrators.
- Plain HTTP to local development addresses (T2.5). Bodies are still encrypted (T2.4).
- On hosts where staging can't go outside the web root on the same device, file backups and staging rely on the random folder name and deny rules (T7.1). The plugin tells the administrator.
- Sending themes and plugins sends code; the receiving site trusts the sending site's administrator for it (T6.3).
- Compressing before encrypting can in theory leak something through message sizes to someone who can both put text into the data and watch sizes. The secrets that matter never share a message with such text; noted for the security review.

## Security tests

Each control gets tests in the milestone that builds it. As a minimum:

- **Pairing:** wrong code, expired code, reused code, a replayed transcript, a recorded exchange plus a later-leaked code.
- **Messages:** wrong secret, altered body, altered headers, replayed nonce, old and future timestamps, addressed to another site, reflected requests, replayed responses, unsigned and wrongly signed responses.
- **Compatibility mode:** an unsigned request to the route loads every plugin.
- **Permissions and switches:** every switch and per-connection setting refused on the serving or receiving site, set in the admin and in code; R7b without the receiving site's "accept pushes"; `DISALLOW_FILE_MODS`.
- **Paths and media:** traversal, absolute, link and encoded paths; every refused media name; archive "zip slip" and size bombs.
- **SQL:** a corpus of real exports, and statements that must be refused, each with its line number.
- **Serialised data and JSON:** object-injection payloads are edited as text and never create objects.
- **Integrity:** a stale lease generation on write, commit and rollback; a commit killed at every journal entry; a foreign `.maintenance`; a request running across the rename; another site on the same MySQL server committing at the same time.
- **Sign-in hand-over:** reuse, expiry, another browser, a login that isn't an administrator.
- **Installer:** wrong password lock, second browser, already installed, self-delete and leftover warnings.
- **Storage:** the storage folder is checked for web access, and permissions are right.
- **Before 1.0.0:** a full review of the code against this document, with every control checked off and the result recorded in `docs/security-review.md`.

## Decisions (20 December 2026, approved by Hayden)

1. Every body is encrypted end to end on top of HTTPS (T2.4).
2. Accepting pushes and serving pulls are off until turned on, per connection (T4.1).
3. `wp-config.php` is neither served nor accepted unless that site turns it on (T4.3).
4. Email the administrator on every incoming push or merge, on by default (T4.5).
5. Typing the site's address to confirm any job writing into a production site (T8.3).
6. Only super admins on multisite (T8.1).
7. Secrets stored encrypted with the `wp-config.php` salts; changing the salts means re-pairing (T1.3).
8. The installer allows plain HTTP after a warning and a tick (T9.6).
9. Optional allowed-address list per connection, off by default (T4.4).

### Changes after three independent reviews of the architecture (also approved, 20 December 2026)

Pairing codes and a secret per connection with a code-authenticated key exchange (T1); exact message construction, response binding and the order of checks (T2); proxy-aware `429`s and signed self-requests (T3); per-connection permissions, R7b as a push, `wp-config.php` both ways, `DISALLOW_FILE_MODS`, alerts at start and end (T4); foreign keys and real-world SQL exports, no JSON decoding (T5); links within a part, the plugin's storage never touched, full media refusals (T6); backups as tables, permissions for live files, no encrypted ZIPs (T7); typed confirmation for any write into production (T8); random archive names and secrets between installer steps (T9); confirmed addresses and no redirects (T10); redaction when written (T11); one job per site, fencing, the journalled commit under maintenance with a heartbeat, drift checks, lock time-outs and own data never read (T12); `sodium` required (T13); the sign-in hand-over for pulls (T14). The proposals and reasoning are in pull request #3's history.

## Open questions

None.

## Amendments (21 December 2026, approved by Hayden)

10. Linked code folders (T6.5): followed from their target when sending or exporting, after checks; never swapped or written through when receiving. Found by [spike 06](spikes/06-zip64-into-local.md).

## Amendments (24 December 2026, from the design's independent security review; decided under Hayden's instruction to make the decisions, security first)

11. **T1.7 Check string:** the site that showed the code commits to its key (a hash of it) before it sees the other site's key, so someone in the middle gets one guess per pairing attempt (and attempts are rate-limited, T3.4). Both sites then show the same 80-bit check string, four groups of four characters, and the person confirms by typing the whole string shown on the other site (WP-CLI the same). On the site that showed the code, an address that couldn't be reached is labelled as the other site's claim. Internationalised addresses are shown as punycode with a warning.
12. **T1.8 Re-pairing:** a different verified address is a new connection with both permissions off; the same address may get "serve pulls" back after the check, but "accept pushes" always needs a fresh tick (and the typed address on production).
13. **T3.7 Cloudflare skip rule:** the header rule (requirements decision 19) is an accepted risk: anyone can send the header and skip the WAF on that one path, so everything before the signature check (size limits, parsing, pairing) must hold up on its own; the help adds a rate-limit rule and says to turn the skip rule off afterwards; the IP rule is offered first when it can work.
14. **T4.6 Security events:** recorded in a History view that can't be cleared, kept at least 365 days, and emailed to the alert address set before the change; history retention can't go below 30 days.
15. **T8.5 Every change is a POST with its own nonce and capability check** (`manage_options`, or `manage_network_options` on multisite, where the plugin must be network-activated); no state-changing links; row actions go to a confirmation page; "run as a pull", "undo", "resume" and "commit anyway" go back through Confirm.
16. **T8.6 Browser secrets:** `autocomplete` set to `new-password` or `off` on every secret field; stored passwords never shown; pages with a pairing code or passphrase sent `Cache-Control: no-store`; no secret in any URL (the sign-in hand-over token included).
17. **T9.8 Installer headers:** `X-Frame-Options: DENY`, CSP `frame-ancestors 'none'; default-src 'self'`, `Referrer-Policy: no-referrer`, `no-store`, a session cookie `HttpOnly; SameSite=Strict` (and `Secure` on HTTPS); nothing shown before the password is accepted.
18. **T10.4 Discovery:** non-local `http://` refused; redirects followed one hop at a time with confirmation and a warning when the domain changes; credentials sent only to the original host; private and reserved addresses refused unless the address is a local development one; only the status class shown, never a body.
19. **T11.4 Data from the other site:** checked against strict formats, escaped, control/bidi/zero-width characters shown visibly, headers allow-listed, bodies never shown or logged; "Copy for support" masks every address, host, server path, table and file name.
20. **T12.9 Backups:** the receiving site enforces its own backup for incoming pushes and merges (requirements decision 20). The backup from before the first incoming job since the site's own last job is the clean point: later incoming jobs can't remove it before it expires, rollback can restore any kept backup, and an incoming push that would need to remove the only clean point waits for an administrator on the receiving site to allow it.
21. **T7.6 Exports:** stored under random names in the protected storage folder, downloaded by an authenticated, nonce-checked request with the friendly name only in `Content-Disposition`; "delete after first download" is ticked by default for unencrypted ZIPs.
22. **Telemetry:** no counts that describe a site's security set-up (locked switches, parts turned off, basic auth, Cloudflare blocks).
23. **T4.7 Further security events:** sending `wp-config.php` when pulled from turned on, pushes into must-use plugins or root files allowed, switches locked or unlocked in code, and certificate checks turned off are recorded and alerted as T4.6.
24. **T8.7 Every action** on every screen is listed in the design's "Actions and protection" table with its method, nonce action, capability, confirmation and whether it is a security event; anything not in the table doesn't exist.
