# Information architecture and user journeys

Draft for the design stage (lifecycle stage 5). IDs are from [requirements](../requirements.md) and the [threat model](../threat-model.md).

## Where it lives

- **Single site:** a submenu under **Tools**, labelled **Honeill Site Migration**, with the same page title and heading (plugin standard, item 23). It's an occasional tool, so a top-level menu would be clutter (decided by Hayden, 24 Dec). The Plugins screen row has a **Settings** link to it (plugin standard, item 20).
- **Admin bar shortcut:** a **Site Migration** item in the admin (top) bar for users with the plugin's capability (below; on multisite it points at Network Admin). While a job runs it shows the job and its progress ("Pull from Live: 42%") and links to it.
- **Multisite:** **Network Admin → Settings → Honeill Site Migration** only. No subsite admin screen is registered, because only super admins may use it (T8.1) and a subsite job can touch network tables. All four B12 cases start here, with the subsite chosen on the screen. The plugin must be network-activated; activated on a single subsite it refuses to run and shows a notice saying so.
- **Who can use it:** `manage_options` on a single site, `manage_network_options` on multisite. The same check guards every screen, request, progress poll, admin-bar item, notice and download (T8.1).
- **Protection on every screen:** every action that changes anything is a POST with its own nonce and the capability check; nothing changes on a GET link. Every action's row (method, nonce action, capability, confirmation, security event) is in the "Actions and protection" table in [connect-migrate-progress.md](connect-migrate-progress.md). Row actions (Re-pair, Remove, Delete export, Delete profile, Clear log, Roll back) open a confirmation page first (T8.2). Plugin screens send `Referrer-Policy: same-origin` and keep WordPress admin's `X-Frame-Options: SAMEORIGIN`. Anything that comes from the other site (names, versions, table and file names, errors) is format-checked and escaped, with hidden bidi, zero-width and control characters shown visibly.
- **One page, one tab bar.** Every tab is a URL (`&tab=…`), so the browser's Back button works, it can be bookmarked and Help links can point at it. Running jobs have their own URL (`&job=…`), so a closed tab can be reopened onto the same progress (R3).

### Tab bar, in order

| # | Tab | What it is for |
|---|---|---|
| 1 | **Migrate** | Push or pull with a connection: choose parts, then Check, Plan, Confirm and Progress. Merge is an option here, not a separate tab (X1) |
| 2 | **Export** | ZIP, encrypted `.hsm`, `.sql` or `.sql.gz`, with the same part choices as a push; optional installer (E1, E4) |
| 3 | **Import** | Upload with resume, or a file already on the server; then the same Plan, Confirm and Progress as a pull (E2, E3) |
| 4 | **Find and replace** | On this site only, with a preview (F4, F5); always keeps a rollback backup |
| 5 | **Profiles** | A WP list table: run, edit, duplicate, rename, delete, export and import profiles (W1–W1d), plus a **Recent** view of the last 10 migrations (B8). Empty state: "No profiles yet. Save one from Confirm on Migrate." |
| 6 | **History** | A list table of past jobs, incoming ones included (P4, T4.5). Filters are core `subsubsub` view links (All · Into this site · From this site · Failed). Each row opens the job: steps, timings, the result, links to its log entries on Diagnostics, and Roll back (receiving site only). Also shows the backups kept and their size (S3, R6). Kept for 90 days by default (a setting). Empty state: "No migrations yet." |
| 7 | **Connections** | Pairing codes, saved connections, each one's state (Not yet checked, Ready, Salts changed: re-pair needed), its permissions and its merge baselines setting (C1, C4–C6, T1.3, T4.1, T4.4) |
| 8 | **Settings** | Site-wide switches, default ignore rules, what this site keeps, backups, retention (exports 7 days, history 90 days by default), compatibility mode, alerts, usage statistics as rendered by the shared `telemetry.php` (C7–C7b, M8a, M8c, S4, B7, R6, T4.5) |
| 9 | **Diagnostics** | The shared logger tab, unchanged (plugin standard); job pages link to their entries |
| 10 | **Help** | The standard sections, in the standard order |

While a job runs, a notice shows on every admin screen of **both** sites, to users with the plugin's capability only: "A pull from Live is running: Database, 1.2 of 3.4 GB. View" (decided by Hayden, 24 Dec; T8.1). Only one job can run per site (T12.1), so starting a second job is refused with that notice.

Shared conventions on every screen: a disabled control has its reason as the text right after it, linked with `aria-describedby`; errors read **What happened** then **What to do**, with a link to the log entry on Diagnostics; Help links read "Help: <section name>"; no modals.

### Requirements to screens

| Group | Served by |
|---|---|
| B1 five actions + rollback | Migrate (push, pull), Export, Import, Find and replace; Rollback on History |
| B2–B5, B7 | Migrate parts panel (database options, find-and-replace pairs); B7 defaults on Settings |
| B6 | Migrate and Import, the "Back up first" part of Confirm; limits on Settings |
| B8, W1–W1d | Profiles (with a Recent view of the last 10 migrations); the Migrate tab's "Start from" select lists profiles and recent migrations; "Save as profile" on Confirm. History is the full log |
| B9–B11 | Export |
| B12 | Network Admin page: a subsite picker on Migrate, Export and Import |
| B13, W2 | WP-CLI (no screen); commands listed under Help → For developers |
| C1, C3, C4, C5, C6 | Connections (states, check-string confirmation, permissions, re-pair) |
| C2 | Migrate (direction) |
| C7, C7a, C7b | Settings (switches, with locked ones showing where they're set in code); a blocked part is greyed out on Migrate, Export and Import with the reason |
| M0–M10 | Migrate parts panel: per part a scope (Everything / Chosen / Leave out) plus "Only what changed"; M10 "Remove files on the receiving site that the sending site doesn't have" per part; the Plan review (M8d, M9, M10 lists); M8a, M8c defaults on Settings and per connection |
| F1–F3, F5 | Migrate parts panel (pairs) and the Plan preview |
| F4 | Find and replace |
| X1–X8 | Migrate: the "Merge" choice per part; conflicts step between Plan and Confirm; merge baselines per connection on Connections → Edit, on by default |
| E1–E3 | Export, Import |
| E4, E4a | Export (installer option, encrypted `.hsm` only, password); the installer itself is a standalone page outside WordPress |
| S1 | Progress: the Drift wait ("Commit anyway" / "Cancel") and the commit status |
| S2, S3 | Confirm (one backup choice; "No backup (can't be rolled back)" only for pulls and imports that overwrite, started on the receiving site (never merges, pushes or find and replace), never a default, with an extra tick on production); the receiving site enforces its own minimum backup for incoming pushes and merges; History on the receiving site (Roll back to any kept backup; the clean point from before the first incoming push or merge is kept until it expires, and a push that would remove the only clean point waits for an administrator there) |
| S4 | Settings ("What this site keeps"; the admin email is always kept); the Plan shows kept rows and any ID changes |
| S5 | Progress, at the end of a pull (sign-in hand-over, T14) |
| S6, S7 | Check and Confirm steps on Migrate, Import and Find and replace |
| R1–R4, R6 | Progress (pause, resume, cancel, retries shown); R6 limits on Settings |
| R5 | No screen (benchmarks) |
| R7, R7a, R7b | Progress error panel naming the block, with the fix and Help → Troubleshooting; "Push as a pull instead" offered there |
| P1 | Progress |
| P2 | Every error panel; Help → Troubleshooting |
| P3 | History → job → its log entries on Diagnostics |
| P4 | History |
| Security events (T4.5, T8.2) | History → **Security** view; the canonical list of events is in [export-import-and-other-screens.md §6](export-import-and-other-screens.md). Can't be cleared, kept at least 365 days whatever the retention setting, and each event is emailed to the alert address set before the change |
| P5 | Settings (alert address); option on Confirm ("Email me when it ends", sent to the person who started the job) |
| W3 | Migrate parts panel ("After it finishes"); defaults on Settings |
| W5 | Help → For developers |
| T1.3, T2.2, T2.5, T7.1 | Connections states and pairing errors; Settings warning for certificate checks off on local addresses; Settings and Site Health warning when storage or the imports folder is web-readable |

Nothing is orphaned. W4 was replaced by B12.

## First run

The plugin standard asks for a checklist, not a blank page. Until the checklist is done or dismissed, **Migrate** shows it instead of the form:

1. **This site's checks:** salts set and not sample text; HTTPS; the environment type set (if it isn't, the site counts as production, T8.3); the `mu-plugins` folder writable (needed for commits); the storage folder protected (not web-readable, T7.1). Each item shows pass or fail, and every fail has a fix and a Help link. The same checks run as a Site Health test (with `sodium`).
2. **Connect another site:** a link to Connections, explaining that the plugin must be on both sites.
3. **Choose what this site allows:** a link to the Connections permissions and Settings switches, explaining that pushes and pulls are both off until turned on (T4.1).
4. **Usage statistics:** the standard opt-in, with feature counts as a separate box (Privacy requirement).

## User journeys

The terms used: **here** is the site the person is signed in to; **Live**, **Staging** and **Local** are example connection names. Every journey goes through Check, Plan and Confirm, and Confirm always opens with one line in large text naming the site that will be changed: "This will overwrite **https://staging.example.com** (Staging): database and 2 themes" (S7).

### 1. Pairing two sites (C1, C3, C4, C5, T1, T4.1)

The code is always shown on the site that can be reached, and typed into the site that can reach it.

1. **On Live** (reachable from anywhere): Connections → **Show a pairing code**. The screen shows the code, the clock time it expires ("Expires at 14:32", 30 minutes), and "Enter this on the other site. It works once." The page is sent with `Cache-Control: no-store`, so Back can't show the code again, and the code is never put in a URL.
2. **On Local:** Connections → **Enter a pairing code**. Paste the code. If the other site is behind basic auth (password-protected staging, C4), tick "The other site needs a username and password" and enter them (`autocomplete="off"` on the username, `new-password` on the password, so the browser can't fill in this site's own login). Codes for a non-local `http://` address are refused.
3. Local does a GET discovery. Redirects are followed one hop at a time, each confirmed; a redirect to another domain gets a strong warning; the username and password only ever go to the original host; private or reserved addresses are refused unless the address is a local development one (C1, T10).
4. Local shows Live's **verified address** and the **check string** at once. On Live, the new connection is listed as **Not yet checked**; the person presses **Check now** on the code screen to see Local's address and the same check string. Live can't reach Local, so Live labels it "Address the other site gives (can't be checked from here)". Internationalised addresses are shown as punycode with a warning, and the registrable domain is highlighted. The site that showed the code committed to its key before seeing Local's, so both sites show the same 80-bit **check string** in four groups of four ("K7Q2 9MXD RT4P 2W8C"), with the full text visually hidden for screen readers; someone in the middle gets one guess per pairing attempt, and attempts are rate-limited (T3.4).
5. On **each** site, the person confirms by typing the whole check string shown on the other site (a one-click button would be clicked without comparing). Until then the connection stays Not yet checked and its permission checkboxes are disabled, with the reason after them (T1.1).
6. Name the connection on each site ("Live", "Local").
7. **Permissions, on each site separately:** "Accept pushes from this site" and "Serve pulls to this site", both unticked (T4.1). Merge baselines are on by default for the connection (Connections → Edit, ADR 0007). On Live, the person ticks "Serve pulls". Live can't reach Local, so "Accept pushes from Local" can still be ticked on Local, but Live will never be able to start a push to Local: Live's Migrate tab shows "Push to Local: not available. Local can't be reached from here; pull from Live on Local instead" (C3).

**When it goes wrong:**
- **Code expired:** "This code has expired (codes last 30 minutes). Show a new one on the other site."
- **Code already used:** "This code has already been used, possibly by someone else. On the other site, remove any connection you don't recognise that shows Not yet checked, then show a new code."
- **Can't reach the other site:** shows the address tried and what kind of failure it was (DNS, timeout, TLS, or the HTTP status class; never the response body), plus "If this site is on your computer and the other isn't, show the code here and enter it on the other site instead" (C3).
- **401 from basic auth:** "The other site asked for a username and password", and the person can enter them.
- **Too many attempts:** "Pairing is paused on the other site for N minutes after too many wrong codes" (T3.4).
- **Check strings differ:** "Stop. Don't turn on any permissions. Remove this connection on both sites and pair again", with a link to Help on why (something in between may be listening).
- **Clocks too far apart:** "This site's clock and Live's differ by 9 minutes. Fix the server time on one of them, then try again" (T2.2).
- **Certificate not trusted** (a local address): the pairing fails with the certificate error. For a local address only, that connection can be set to skip certificate checks, with a warning; the Connections list then shows **Certificate not checked** for it (T2.5). Recorded as a security event.
- **Later, salts changed:** the connection shows **Salts changed: re-pair needed** and can't be used until re-paired (T1.3).
- **Re-pair:** if the new verified address differs from the old one, it's a new connection with both permissions off. If it matches, Serve pulls comes back once the new check string is confirmed on that site, but Accept pushes always needs ticking again (recorded as a security event).

### 2. A normal pull from Live to Local, with defaults

On Local. Live has "Serve pulls to Local" ticked.

1. Migrate → **Pull from**: Live. Defaults: database everything; media, themes, plugins, must-use plugins and other wp-content files everything with **Only what changed** ticked (minus the starting ignore rules, M8c); root files left out (M7); find and replace automatic (F1); backup of what's replaced (S2).
2. **Check** (both sites, S6). Blocked parts are shown greyed out with the reason, e.g. "Media: Live refuses media pulls (Settings on Live)" (C7b).
3. **Plan:** the counts and sizes per part, then "Left out by ignore rules: 1,204 files, 380 MB" with a link to the list (M8d), the file comparison for review (M9), any files to be removed (M10, only if chosen), rows kept on Local and any ID changes (S4), and linked code folders ("themes/portfolio: linked to your own copy, left alone").
4. **Confirm:** "This will overwrite **https://site.local** (Local, this site): the whole database, 1,820 media files, 3 plugins. A backup of what's replaced is kept for 7 days." If code parts are included: "Themes and plugins are code. Sending them means trusting the administrator of Live" (T6.3). If Local's environment type is production or unset, the person types the address (T8.3): the button stays enabled, a mismatch shows an error linked to the field and moves focus to it, and the server checks it too. Then **Start pull**.
5. **Progress** (P1): each step with units done of planned, the elapsed time, and an estimate only after 30 s and 5%. The tab can be closed (R3). Pause, Resume and Cancel are available.
6. **Drift:** a pull writes into Local, so if anything changed on Local since Plan, it waits: "12 posts changed here since the plan was made. Commit anyway or Cancel" (S1).
7. **Done:** "Pulled from Live in 7 min 42 s." The **sign-in hand-over** logs the person back in if their login is an administrator in the pulled data; otherwise it lists the administrator logins that came across (S5, T14). Then the result, links to its log entries, and **Roll back**.

**When it goes wrong:** every failure panel names the step and the site, then **What happened** (status, PHP or MySQL message) and **What to do** (P2), with "Help: Troubleshooting" and a link to the log entry. Focus moves to the error heading. Retries are shown inline ("Retrying in 8 s, attempt 2 of 5", R2). If retries run out, the job pauses rather than failing, with Resume (R1). Cancel before the commit leaves Local untouched.

### 3. A push to Live (T8.3, T4.5)

On Staging. Live has "Accept pushes from Staging" ticked. Turning that on for a production site needed the typed address, and was recorded and emailed as a security event.

1. Migrate → **Push to**: Live. Choose parts.
2. Check, then Plan.
3. **Confirm:** "This will overwrite **https://www.example.com** (Live, **production**): the whole database, the theme "client-theme"." Then "Themes and plugins are code. Sending them means trusting the administrator of Staging" (T6.3). Backup: Live enforces its own minimum backup for incoming pushes whatever Staging chose, so the confirmation says "Live keeps a backup of what's replaced" (S2). If the job came from a profile, every non-default risky option (removals, root files, `wp-config.php`, regex replacements, after-migration actions) is listed in its own block marked "From profile <name>". Type the address to confirm (T8.3). If Live has alerts on, the screen notes that Live's administrator will be emailed when it starts and ends (T4.5).
4. Progress. Drift is checked on Live: if a client edited content since Plan, the push waits on Staging's screen with what changed, and Live stays fully open (S1).
5. **Done:** "Pushed to Live." No sign-in hand-over is needed for a push. Live's History records it, naming the connection (T4.5). Rollback lives on the receiving site, so the result says "Roll back on Live → History".

**When it goes wrong:**
- **Live refuses pushes:** "Live doesn't accept pushes from Staging. On Live: Connections → Staging → tick Accept pushes."
- **A switch refuses one part:** names the setting, the site, and whether it's locked in code (C7, C7a).

### 4. Push blocked by Cloudflare, then the push carried as a pull (R7, R7a, R7b)

1. A push to Live fails at its first data request with `403` + `cf-mitigated: challenge`.
2. The error panel: "**Cloudflare** on www.example.com blocked this push (a challenge from Bot Fight Mode or a WAF rule). Nothing on Live was changed."
3. It offers two ways forward:
   - **"Push it as a pull instead"** (R7b), offered when Live can reach Staging and a pull already works. Live does the requests and the data comes back in responses. It is still a push for every permission, alert and confirmation: it needs Live's "Accept pushes" and Staging's "Serve pulls", and the typed address on Confirm.
   - **"Let it through in Cloudflare"** (R7a): step-by-step instructions for a custom rule, placed first, that skips custom rules, managed rules and Super Bot Fight Mode for the exchange path. When the other site has a stable public IP, the rule is scoped to that IP and offered first; otherwise it matches the `x-hsm-ts` header ([spike 04](../spikes/04-requests-through-firewalls.md), decision 19). Both versions say to add a Cloudflare rate-limit rule on the path and to turn the skip rule off after the migration. Shows the exact rule to paste and a **Try again** button, which goes back through Confirm with a fresh nonce. The rule takes a few seconds to apply. Every request on that path is still signature-checked before anything runs (T3.1).
4. Local to Live: R7b isn't offered, because Live can't reach Local (C3). Instead the panel offers the Cloudflare steps, or **Export** then **Import** on Live (R7).

The plugin never tries to get round the block itself (R7).

### 5. Export a ZIP and drag it into Local (B9, E1)

On Live.

1. Export → Format: **ZIP** (the default; works in Local; the full site, other wp-content files included, B9). Choose parts. Optional: WordPress core files (B10).
2. Check, Plan (sizes), then **Export**. Progress. The file is built in short steps and survives a closed tab.
3. **Done:** a **Download** button and the file size, plus "Remove the export from the server" (it is also removed automatically after 7 days by default; a setting).
4. On the Mac: drag the ZIP into Local.
5. If the site uses a theme or plugin linked to a Git checkout, the Plan says "themes/portfolio: followed link" ([spike 06](../spikes/06-zip64-into-local.md)).

**When it goes wrong:** not enough disk space is caught at Check, with the space needed and the space free (S6). A Local import that gets 502 errors is covered in Help → Troubleshooting (use PHP 8.3 or later in Local on macOS).

### 6. Import (E2, E3)

On the receiving site.

1. Import → **Upload a file** (chunked and resumable, E3) or **Use a file already on the server**: the screen shows the exact folder to upload to by SFTP, `wp-content/honeill-site-migration-imports-<random 32 characters>/`, which is protected (denies web access, has an `index.php`) and warned about on Nginx if it is web-readable (T7.1). Encrypted `.hsm` files ask for their password.
2. The file is checked before anything is written: entries, sizes and ratio (T6.4), and SQL through the allow-list parser (T5.3).
3. Find and replace: the old address comes from the archive's manifest (or is typed for a plain `.sql`), and the new address is this site's.
4. Plan, Confirm (S7, T8.3 typed if production), Progress, Drift, Done, as in journey 2, including the sign-in hand-over.

**When it goes wrong:** "This file isn't a Honeill Site Migration export or a plain SQL dump"; "Line 4,812 of the SQL uses a statement that isn't allowed (CREATE TRIGGER). Nothing was written"; an upload that drops resumes from the last chunk.

### 7. Blank-server installer (E4, E4a, T9)

1. On Live: Export → Format: **Encrypted (.hsm)** → tick **"Include an installer for a server without WordPress"** (the installer is offered with encrypted exports only, T9.2). This needs an export password (strength enforced) or **Generate a passphrase** (T9.2). The screen says to keep the password somewhere safe because it can't be recovered.
2. Download the archive and the installer. Both have random names (T9.1).
3. Upload both to the new server's web folder and open the installer's address. The installer sends `X-Frame-Options: DENY`, a CSP with `frame-ancestors 'none'` and `default-src 'self'`, `Referrer-Policy: no-referrer` and `Cache-Control: no-store`, loads nothing external, and its session cookie is `HttpOnly`, `SameSite=Strict` (and `Secure` over HTTPS). It shows nothing about the server or the archive until the password is accepted.
4. After the password (step 5), the installer checks `sodium`, PHP, free disk space, the MySQL or MariaDB version and collation support (S6), and the archive's integrity (T9.7). Over plain HTTP it warns, and needs a tick to go on (T9.6).
5. Enter the export password first (`autocomplete="new-password"`). Wrong attempts are slowed, then locked for 15 minutes after 5 (T9.3).
6. Enter the database details (the password field `autocomplete="new-password"`) and the new address. It refuses if WordPress or tables with that prefix already exist (T9.4).
7. Progress, the same as an import.
8. **Done:** it deletes itself, the archive and its temporary files, then checks they're gone. If any remain, it lists them in large text with how to remove them (T9.5, E4a). Then a link to log in.

### 8. Find and replace on its own (F4, F5)

1. Find and replace → add pairs (regular expressions and case sensitivity optional, F2), choose tables, and skip any columns (B5).
2. **Preview** (F5): tables, rows and a sample of each change, plus values that can't be safely changed, which are left as they are and listed (F3).
3. Confirm. A backup of the changed tables is always kept, so it can be rolled back (S2). Typed if production (T8.3).
4. Progress, then Done, with Roll back.

**When it goes wrong:** a regular expression that doesn't compile is caught at Plan, naming the pair.

### 9. Merge with conflicts (X1–X8)

On Staging, pulling Live's content edits while keeping Staging's build changes.

1. Migrate → Pull from Live → for the database, choose **Merge** instead of **Overwrite** (X1). Files can be merged per part too. The connection must have merge baselines on (Connections → Edit; on by default).
2. Check, then Plan. The Plan classifies everything: taken from Live, kept from Staging, renumbered, deleted, conflicts (X7).
3. **Conflicts** step, only if there are any: a list table of conflicts. Each one opens side by side, showing both versions, when each changed and, for posts and comments, who changed it (files and options show "changed on <site>" and the date) (X4). Choose per item, or set a rule for all of them: this site, the other site, or the newer one. **Continue** is disabled while any conflict is unanswered, with the count of unanswered conflicts as its reason. With no earlier migration between the two sites, the screen says so first: "These sites haven't been migrated between before, so every difference is shown as a conflict" (X2).
4. **Confirm:** the counts from each side, how many are renumbered (and "post and order numbers will jump by up to 340"), deletions, and the receiving site's address (X7, X8).
5. Progress. Drift is re-hashed and new changes are brought in (S1). Done, with Roll back.

**When it goes wrong:** "This reference can't be safely updated" items are listed after the merge (X5). Rollback marks the connection's baselines as needing a fresh start (ADR 0007).

### 10. Rollback (S3)

On the site that was changed.

1. History → the job → **Roll back**, which opens a confirmation page (POST with its own nonce). This is only offered on the receiving site, for any job into it whose backup is still kept (and not if that job ran with "No backup"); the clean point, from before the first incoming push or merge, is marked so a run of unwanted pushes can be undone in one step.
2. Confirm: "This will put **https://site.local** back to how it was before the pull at 14:02. 37 rows have been written since then and will be lost" (S1). Typed if production.
3. Progress (under the maintenance page for a few seconds), then Done.

**When it goes wrong:** "The backup for this job was removed after 7 days (Settings → Backups)." Deleting backups by hand (Settings → "Delete all backups") goes through its own confirmation page.

### 11. Running a saved profile (W1a, W1c)

1. Profiles → "Pull Live to Local" → **Run**.
2. Check runs first. If something the profile names no longer exists: "The theme 'old-theme' in this profile no longer exists on Live. Edit the profile, or run without it" (W1c).
3. Plan and **Confirm are never skipped**, including the typed address for production (W1a). Confirm lists every non-default risky option the profile sets (no backup, removals, root files, `wp-config.php`, regex replacements, after-migration actions) in its own block marked "From profile Pull Live to Local".
4. Progress and Done, as usual.

### 12. WP-CLI equivalents (B13, W2, T8.4)

Commands keep the plugin's slug (plugin standard). Every command obeys the switches (C7b) and asks for confirmation unless `--yes` is given.

- Pair: `wp honeill-site-migration connection code` (show; the code only on the terminal, never logged) / `wp honeill-site-migration connection add <code> --name=Live`. `add` prints the check string and asks for the other site's check string to be typed in full before any permission can be set; `connection permissions` refuses until it is confirmed (T1.1).
- Pull: `wp honeill-site-migration pull Live`
- Push: `wp honeill-site-migration push Live` (`--as-pull` for R7b)
- Export: `wp honeill-site-migration export --format=zip` / `--format=hsm [--installer]`
- Import: `wp honeill-site-migration import <file>`
- Find and replace: `wp honeill-site-migration find-replace <from> <to> [--dry-run]`
- Merge: `wp honeill-site-migration pull Live --merge=database --conflicts=newer`. Without `--conflicts=`, a merge with unanswered conflicts writes nothing, prints the list and exits non-zero, pointing to `--conflicts=this|other|newer` (X4); `newer` follows the same rule as the screen (posts and comments only without a baseline).
- Rollback: `wp honeill-site-migration rollback`
- Profile: `wp honeill-site-migration profile run "Pull Live to Local"`
- Settings: `wp honeill-site-migration settings get|set …`
- Log: `wp honeill-site-migration log` / `log clear` (plugin standard)

## Open questions for Hayden

None. Decided on 24 Dec 2026 and applied above: Tools menu plus an admin bar shortcut; media on a pull defaults to only changed files; retention as settings (exports 7 days, history 90); the running notice on both sites; Check now on the pairing screen; the random-suffix imports folder; "Email me when it ends" to the person who started the job; the Cloudflare rule is IP-scoped first when the other site has a stable public IP, otherwise the path plus the `x-hsm-ts` header, with a rate-limit rule and turned off afterwards (requirements decision 19, R7a amended); WP-CLI merges with unanswered conflicts stop with a list, exit non-zero and point to `--conflicts=`; "Copy for support" masks every address, host, server path, table and file name.

After the security review (24 Dec), applied here: capability and nonce rules on every action, the Security history view, the receiving site's minimum backup, re-pair rules, typed check-string confirmation (commitment-based, 80 bits), discovery and redirect limits, the IP-scoped Cloudflare rule first, installer headers and profile warnings. Open for Hayden: the reviewer recommends exports kept 24 hours by default instead of 7 days (see the export screens).
