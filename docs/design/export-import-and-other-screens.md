# Design 03: export, import, installer, find and replace, merge, history, profiles, settings, Diagnostics, Help, first run

Draft for Hayden's review (stage 5 Design). Requirement and threat IDs refer to `docs/requirements.md` and `docs/threat-model.md`.

## Conventions used on every screen here

- **Where:** one admin page, **Tools → Honeill Site Migration**, page title and `<h1>` "Honeill Site Migration", plus a shortcut in the admin (top) bar for users with `manage_options` (super admins in Network Admin on multisite), which shows the running job's progress when one runs. Tab bar: Migrate · Export · Import · Find and replace · Profiles · History · Connections · Settings · Diagnostics · Help. On multisite the page is in Network Admin, for super admins only (T8.1).
- **Components:** WordPress admin markup only: `.nav-tab-wrapper`, `.form-table`, plain `<input type="checkbox">`, `<select>`, `<input type="radio">` in a `<fieldset>` with a `<legend>`, `WP_List_Table`, `.notice` (`notice-error`, `notice-warning`, `notice-success`, `notice-info`), `.button` / `.button-primary`, `<progress>`, core `subsubsub` view links for list filters, checkbox lists with a plain filter text box (instead of multi-selects or trees). No toggle switches, button groups, modals or `<dialog>`, custom date pickers, or sticky elements that can hide focus (2.4.11).
- **Copy:** a one-line intro under each tab heading, then the controls. Field-level help text is left out; where people get stuck, a link reading "Help: <section name>" goes to the matching Help section (`honeill_sm_help_url( '…' )`).
- **Errors:** every error names the step, the site and what happened, and says what to do next (P2). Format: a bold one-line heading, then **What happened:** one sentence on the cause, then **What to do:** the fix, then a link to its entry on Diagnostics. Never "Something went wrong". Examples below give the heading and the two lines.
- **Disabled with a reason:** a control that can't be used yet is `disabled`, and its reason is the text right after it, linked with `aria-describedby`. The same pattern everywhere.
- **Typed confirmation (production, T8.3):** on the page, never in a modal. The button is always enabled; a mismatch shows an inline error linked to the field and moves focus to it; the server checks it too.
- **Accessibility (WCAG 2.2 AA), every screen:**
  - one `<h1>`, a `<h2>` per section, `<h3>` per group;
  - every control has a visible `<label>`; related radios and checkboxes sit in a `<fieldset>` with a `<legend>`;
  - errors are linked to their fields with `aria-describedby` and listed in a notice at the top; after a failed submit focus moves to that notice's heading (no extra live region or `role="alert"` for the same message);
  - status changes (checks finished, progress) go to one polite live region; progress is announced every 10% and at each step (architecture "Progress");
  - focus is visible (WordPress core focus styles kept) and nothing is reached only on hover;
  - targets at least 24 × 24 px (2.5.8); colour is never the only signal (icons plus words: "Error:", "Warning:");
  - tables have `<caption>`s and `scope` on headers; long tables are paged, not infinitely scrolled;
  - nothing times out without warning, except the installer's lock-out (T9.3), which says when it ends.
- **Security, every screen (T8):**
  - **Capability:** `manage_options` on a single site; on multisite `manage_network_options` on every screen, request, progress poll, admin-bar item, notice and download, and the plugin refuses to run (with a notice) unless it's network-activated.
  - **Actions:** every action that changes anything is a POST with its own nonce action and a capability check; no link changes state. Row actions (Delete export, Delete profile, Roll back, Delete backups, Clear log) open a confirmation page whose button does the POST. Every action on these screens has its row (method, nonce action, capability, confirmation, security event) in the "Actions and protection" table in [connect-migrate-progress.md](connect-migrate-progress.md); this file doesn't restate them.
  - **Secrets in the browser:** `autocomplete="new-password"` on every password field (export password, an export's password on Import, the installer's password and database password, basic auth), because browsers often ignore `off` on password fields; `autocomplete="off"` on typed confirmations and check strings. Stored passwords are never shown back. Pages that show a generated passphrase send `Cache-Control: no-store`. No secret ever goes in a URL. Plugin screens send `Referrer-Policy: same-origin` and keep WordPress's `X-Frame-Options: SAMEORIGIN`.
  - **Data from elsewhere** (an export's manifest, a profile file, the other site's names and errors) is checked against a strict format and escaped; bidi, zero-width and control characters are shown visibly (for example `⟪U+202E⟫`), never rendered.
- **Small screens (under 782 px, WordPress's breakpoint):** form tables stack (core behaviour); list tables collapse to the primary column with a "Show more details" toggle (core behaviour); **every button is full width**; side-by-side comparisons (merge conflicts) stack, "This site" first.

---

## 1. Export (B9, B10, B11, E1, E3, E4)

**Purpose:** save this site, or its database, as a file to download, move to Local, or install on a blank server.

```
Export
Save this site as a file you can download, import into another site, or install on a new server.  Help: Exporting

What to export                                    (fieldset, radios)
  (•) The whole site as a ZIP (database and files) — can be dragged into Local
  ( ) The whole site, encrypted (.hsm) — can't be imported into Local
      [ ] Add an installer for a new server     (only with encrypted exports, T9.2)
  ( ) The database only (.sql)

Database                                          (fieldset)
  [x] Include the database
  Tables: (•) All tables with the wp_ prefix  ( ) Choose tables  [list appears]
  Leave out: [x] Spam and trashed comments  [x] Post revisions  [x] Transients and expired data
             [x] Trashed posts  [x] Orphaned meta          (same defaults as Migrate, B3)
  Post types to leave out: [Filter: ____]  checkbox list
  [x] Compress the database file (.sql.gz)        (only for "database only")
  Find and replace in the export: [Add a pair]    (optional; none by default)

Files                                             (fieldset, hidden for "database only")
  [x] Media (uploads)         about 7.1 GB, 71,599 files
  [x] Themes                  3 themes; "portfolio" is a link to another folder and will be exported from there
  [x] Plugins                 14 plugins
  [x] Must-use plugins        2 files
  [x] Other files in wp-content    (a whole-site export includes them, B9)
  [ ] WordPress core files
  Ignore rules: Using this site's defaults (6 rules)  [Edit for this export]   Show what they leave out

Encryption                                        (only for "encrypted")
  Password  [______________]  Strength: Strong      (autocomplete="new-password")
  Confirm   [______________]
  or  [Generate a passphrase]   (shows it once, with "Copy" and "I've saved it" tick)

Before you export
  Free space needed here: about 8.9 GB (12.4 GB free)

[Export]   [Save as a profile]
```

**Visible copy (other than the above):**
- Option descriptions in the radio labels themselves, not below them.
- Passphrase panel: "Your passphrase: correct-horse-… Copy. Keep it somewhere safe: without it the export can't be opened, and it can't be recovered."; tick "I've saved this passphrase"; until it's ticked Export is disabled, with "Tick 'I've saved this passphrase' to export." after it.
- Weak password: **Choose a stronger password.** What happened: the password is too easy to guess, and this export can install a whole site on a public server. What to do: use at least 4 random words, or generate a passphrase. (T9.2)

**States:**
1. **Setting up** (above).
2. **Running:** the shared progress panel (defined in the migrate/progress draft): steps "Counting", "Database", "Media", "Themes", "Plugins", "Writing the archive", each "1.2 of 3.4 GB". Buttons: "Pause", "Cancel export". Leaving the page is safe: "You can leave this page; the export carries on in the background and is listed under History." (R3)
3. **Done:**
   ```
   ✓ Export ready
   site-export-2026-12-24.zip · 8.76 GB · 82,241 files · finished in 3 min 37 s
   [Download]    (encrypted: [Download the archive] [Download the installer])
   [x] Delete it from this site after the first download   (ticked by default for unencrypted ZIPs)
   Otherwise it's kept on this site until 31 December 2026, then deleted (Settings → Retention).  [Delete it now]
   To import it into Local, drag the ZIP onto Local's window.  Help: Moving a site to Local
   ```
   Encrypted done panel with the installer adds: "Upload both files to the new server's web folder and open the installer in a browser. You'll need the password." and a link to Help → Getting started → "Installing on a new server".
4. **Failed:** e.g. **Export stopped while writing the archive.** What happened: this site ran out of disk space (needed about 2.1 GB more). What to do: free up space or leave out media, then press Resume; the 5.1 GB already written is kept. [Resume] [Cancel and delete the partial export] · View this in Diagnostics
5. **Switched off:** if export is off (C7): the tab shows only a notice: "Exports are turned off on this site (Settings → Actions)." With C7a: "…turned off in code (`HONEILL_SM_DISABLE` in wp-config.php)." No form.

**Notes:**
- Every export is stored under a random name in the protected storage folder (T7.1, T9.1); the friendly name (`site-export-2026-12-24.zip`) is given only in the download's `Content-Disposition`. A download is a POST with a nonce bound to the user and a capability check, streamed through PHP (ADR 0008); there is no direct link to the file.
- The passphrase panel's page is sent with `Cache-Control: no-store`, so Back can't show it again.
- Retention: Settings → Retention, "Remove exports after [7] days" (default 7); the date is shown, not just a number of days.
- Linked theme/plugin folders: shown on the plan line for that part ("followed link", architecture "Linked code folders").
- Accessibility: Strength meter text is the label, not only a colour bar; the passphrase is shown in a `<code>` element with a "Copy" button that announces "Copied" in the live region.

---

## 2. Import (E2, E3)

**Purpose:** bring an export (from this plugin), or a plain `.sql` from elsewhere, into this site, with the same safety as a pull.

```
Import
Replace this site's database and files with an export.  Help: Importing

Choose the file                                   (fieldset, radios)
  (•) Upload a file      [Choose file]  .zip, .hsm, .sql, .sql.gz, up to any size
  ( ) Use a file already on this server   [select: files in the imports folder]
      Upload big files by SFTP to:
      /home/site/public_html/wp-content/honeill-site-migration-imports-7Hq2…(32 random characters)/
      They appear here.  [Refresh list]

[Upload and check]
```

- The imports folder has a random suffix, like the MaxMind database folder in the other Honeill plugins, plus a deny-all `.htaccess`, `web.config` and an empty `index.php`. The exact path is shown with a "Copy" button. If a test request shows it can be read from the web (Nginx ignores `.htaccess`), a warning notice: **Files in the imports folder can be downloaded from the web.** What happened: this server doesn't obey the folder's protection file. What to do: ask your host to deny web access to that folder, or upload through the "Upload a file" option instead. (T7.1)

**Upload state:** `<progress>` "Uploading: 1.2 of 8.8 GB (in 8 MB pieces). If the connection drops, choose the same file again to carry on." [Pause] [Cancel upload] (E3, R1)

**Checking state (after upload or choosing a server file):**
```
Checking the file
  ✓ It's a Honeill Site Migration export from https://staging.example (24 December 2026, plugin 1.0.0)
  ✓ It isn't damaged (every entry checked)
  ✓ Nothing in it would be written outside its folders
  ✓ Enough free space (needs 9.1 GB, 40 GB free)
  ✓ PHP, MySQL, character set and table prefix fit this site
Contains: database (26 tables, 1,026,737 rows), media (71,599 files), themes (3), plugins (14)
```
- Encrypted `.hsm`: a password field first: "This export is encrypted. Password [____] (autocomplete="new-password") [Unlock]". Wrong password: **That password didn't open the export.** What to do: check it and try again; nothing has been written. (The file is checked before anything is written, ADR 0008.)
- Plain `.sql` from elsewhere: "This is a plain database file, not an export from this plugin. Its tables will be read through a safe parser (only table definitions and rows are accepted)." with the old address to replace asked for: "Address of the site it came from [https://______]" (needed for F1; required).
- Any refusal stops here with the reason (S6, T6.4): **This file can't be imported.** What happened: an entry would be written outside its folder (`../../wp-config.php`), so the file may have been tampered with. What to do: make a new export on the original site.

**Then:** "Next: choose what to import" leads to the **same plan-and-confirm screens as a pull** (defined in the migrate draft): parts to take, find and replace (old address prefilled from the export), what's kept on this site (S4), backup (S2, on), confirmation naming this site's address, typed address for production (T8.3), progress, rollback. Import adds nothing of its own to those screens except the source line "From: export file site-export-2026-12-24.zip (staging.example)".

**After:** the uploaded file is deleted when the import ends or is cancelled, unless it came from the server folder, where the person chooses: "[x] Delete the file from the server when the import finishes" (default on).

**Switched off (C7):** notice only, as for Export.

---

## 3. Blank-server installer (E4, E4a, T9)

A standalone page, not WordPress admin, so it sets its own protection on every response (T9): `X-Frame-Options: DENY`, `Content-Security-Policy: default-src 'self'; frame-ancestors 'none'`, `Referrer-Policy: no-referrer` (its random address is a secret, so it loads nothing from elsewhere and links nowhere else), `Cache-Control: no-store`; its session cookie is `HttpOnly`, `SameSite=Strict` and, over HTTPS, `Secure`. Until the password is accepted it shows nothing about the server or the export (no checks, no file names): only the HTTPS warning, the sodium refusal if PHP can't decrypt, and the password field.

Its own minimal stylesheet in the WordPress admin look (system font, white panel, blue primary button), works without JavaScript for reading, needs JavaScript for the chunked steps. Title on every page: "Install a site from an export". `<html lang="en-GB">`. One panel, max reading width; fluid on phones; buttons full width under 782 px.

### 3.1 Unlock the export (before anything else)
```
Install a site from an export
Step 1 of 5: Unlock the export
Export password  [______________]  (autocomplete="new-password")   [Unlock]
```
- Wrong: **That password didn't unlock the export.** 4 tries left before the installer locks for 15 minutes.
- Locked: **The installer is locked until 14:32 (15 minutes) after 5 wrong passwords.** This protects the export from guessing. Wait, then try again. (T9.3) The time is shown as a clock time, not a countdown that changes under a screen reader.
- Session taken: **This install is already running in another browser.** For safety it can only be finished in the browser that unlocked it. (T9.3)
- Plain HTTP (shown on step 1, before the password is typed): warning notice **This page isn't using HTTPS.** Anything you type, including the database password, can be read on the way. [ ] I understand and want to carry on over HTTP. (T9.6) Until it's ticked, "Unlock" is disabled, with "Tick the box above to carry on over HTTP." after it.
- Missing sodium (checked before the password, because nothing can be decrypted without it; the message names nothing about the export): **This server can't open the export yet.** What happened: it needs PHP's sodium extension, which most hosts include. What to do: ask your host to "enable the PHP sodium extension for this site", or switch PHP version in the hosting panel, then reload this page. (T9.7)

### 3.2 Checking the server (after the password is accepted)
```
Step 2 of 5: Checking this server
  ✓ PHP 8.3 (8.1 or later needed)
  ✓ The export file is here (8.9 GB)
  ✓ This folder is writable
  ✓ No WordPress is installed here
```
- WordPress found or prefix tables found: **A site is already installed here, so the installer won't run.** What happened: it only installs into an empty folder and database, so it can't overwrite a live site. What to do: use an empty folder, or import the export from that site's WordPress admin instead. (T9.4) Then nothing else on the page.

### 3.3 Database and address
```
Step 3 of 5: Where should the site go?
Database
  Database name   [______]
  Username        [______]
  Password        [______]   (autocomplete="new-password")
  Host            [localhost]
  Table prefix    [wp_]          (from the export)
Address
  New address     [https://example.com]   (prefilled from this page's address)
  Old address     https://staging.example (from the export; replaced everywhere)
[Test and continue]
```
- Connection failure gives MySQL's message without quoted values (T11): **Couldn't connect to the database.** What happened: access was denied for this database user. What to do: check the username and password in your hosting panel's database section.
- Non-empty database with that prefix: as 3.2's refusal (T9.4).
- After the connection works, the checks E4 and S6 ask for, before anything is written:
  ```
  ✓ MySQL 8.0 (the export needs 5.7 or later)    ← the version the export records
  ✓ Every collation in the export is supported (or a listed substitute is used)
  ✓ Enough free disk for the files and database (needs 9.4 GB, 40 GB free)
  ```
  Any ✗ stops here with "What happened" and "What to do", e.g. "ask your host for more space".

### 3.4 Progress
Same layout and wording as the plugin's progress panel: steps "Checking the archive", "Database", "Files", "Find and replace", "Writing wp-config.php", "Tidying up", each with "of" figures; elapsed time; polite live region (each step and every 10%). "Keep this page open until it finishes. If it stops, reload the page and it carries on." (resumable chunks; secrets kept as T9.3).

### 3.5 Finished and self-deletion
```
✓ Your site is installed
  Address: https://example.com     [Open the site]  [Log in]
  Log in with the same username and password as the site you exported.

The installer has deleted itself and the export:
  ✓ installer-3f9c….php deleted
  ✓ 7b1e….hsm deleted
  ✓ temporary files deleted
```
- If anything remains (T9.5), large text (`font-size` ≥ 1.5em, error colour plus "Warning:"):
  **Delete these files now: they're still on the server.**
  `installer-3f9c….php` · `7b1e….hsm`
  Delete them with your host's file manager or SFTP. While they're there, anyone who finds them and knows the password could reinstall over your site.
- Any later visit to the installer URL (if it survived): "This installer has finished and won't run again." (T9.4)

---

## 4. Find and replace on its own (B5, F2–F5)

**Purpose:** change text across this site's database without migrating, with a preview first.

```
Find and replace
Change text across this site's database. Nothing is written until you've seen a preview.  Help: Find and replace

Replace                                           (repeater of rows; each row is a fieldset "Pair 1")
  Find [________________]  Replace with [________________]
  [ ] Match case   [ ] Regular expression     [Remove]
  [Add another pair]

Where                                             (fieldset)
  Tables: (•) All tables with the wp_ prefix  ( ) Choose tables
  Columns to skip: [guid]  [Add a column]    (guid listed by default, B4)

Before writing
  A backup of the tables that will change is always taken, so you can undo it (S2, S3).

[Preview changes]
```
- Regular expression invalid: **Pair 2's regular expression isn't valid.** What happened: missing ) at position 14. What to do: correct the pattern, or untick "Regular expression" to match the text exactly.
- Replacing with an empty string: warning (not blocking): "Pair 1 replaces text with nothing, so it deletes every match."

**Preview (F5):**
```
Preview: 1,284 changes in 6 tables (nothing written yet)
[WP_List_Table, caption "Changes by table"]
  Table            Rows changed   Example
  wp_posts         1,102          …href="https://old.example/about"… → …href="https://new.example/about"…
  wp_postmeta        142          (serialised) a:2:{…old.example…} → a:2:{…new.example…}
  wp_options          31          siteurl: https://old.example → https://new.example
  …
Not changed, listed for you to check (F3):
  wp_postmeta row 8812 (meta_key _elementor_data): stored data couldn't be safely changed and was left as it is.
[Show every change in a table]
[Replace 1,284 matches]   [Change the pairs]
```
- Examples are escaped and trimmed to 160 characters around the match, with the match marked by `<mark>` plus the words "was / now" for screen readers (not colour only).
- The confirm button repeats the count and the site: "Replace 1,284 matches on https://example.com". Production sites need the typed address (T8.3), as in the conventions.
- **Running:** the progress panel ("Table wp_postmeta: 40,000 of 120,000 rows").
- **Done:** "✓ Replaced 1,284 matches in 6 tables in 12 s. [Undo] (restores the backup taken before)" → Undo is the rollback (S3): a confirmation page whose button does the POST, with the typed address on production.
- Switched off (C7): notice only.

---

## 5. Merge preview and conflicts (X1–X8)

Merge is chosen on the migrate plan ("Overwrite" / "Merge" per part, defined there). After the comparison, the merge preview replaces the overwrite plan and must be answered before the confirmation.

### 5.1 Merge summary (X7)
```
Merge preview: pulling from https://live.example into this site (https://staging.example)
Nothing has been written. Only this site changes; live is left as it is.

[Summary table, caption "What the merge will do"]
                               Database   Media   Themes   Plugins
  Taken from live                 412        38       1        0
  Kept from this site              57         4       0        1
  New on both, renumbered          12         0       –        –
  Deleted                           3         1       0        0
  Conflicts to answer               9         2       0        0

Links to: Conflicts (11) · Renumbered (12) · Deleted (4) · References that couldn't be updated (2) · Everything taken (450)
```
- No baseline (first merge between these sites, or after a rollback, X2): info notice: "This is the first merge between these sites, so anything that differs is listed as a conflict rather than guessed. Later merges ask about less." "Newer one" rule available for posts and comments only.

### 5.2 Conflicts (X4, X6)
```
Conflicts (11)                     Answer all:  [select: Choose each one | This site | Live | The newer one]  [Apply to all]

Conflict 1 of 11: Post "About us" (ID 42 here, 42 on live)
  This site                              | Live
  Changed 23 Dec 2026, 16:02 by Hayden   | Changed 24 Dec 2026, 09:15 by Sam
  (author shown only where WordPress records one: posts and comments; files and options show
   "Changed on this site" / "Changed on live" and the date)
  Title: About us                        | Title: About our team
  Content (diff of changed lines)        | Content (diff)
  (fieldset "Keep which version?")  ( ) This site's  ( ) Live's
  [Show the whole post]

Conflict 7 of 11: deleted on live, changed here: Page "Old offers"
  ( ) Keep this site's changed version   ( ) Delete it, as live did
```
- Paged, 20 per page; the count "9 of 11 answered" is in the section heading (not sticky) and announced in the polite live region when it changes.
- Nothing proceeds while any are unanswered: "Continue to confirmation" is disabled, with "Answer 2 more conflicts to continue." after it (and a link to the first unanswered one).
- Content is escaped (T5.5); diffs show changed lines with "+"/"−" prefixes and words "added/removed" for assistive tech.
- Volatile data is never shown (cron, transients, etc.): a line under the summary: "Not merged: scheduled tasks, transients, sessions and caches (they're rebuilt)."
- Small screens: the two versions stack, "This site" first, each with its own heading.

### 5.3 Renumbered and unresolvable references (X5)
```
New on both sites, renumbered (12)
  [table] Item | ID on live | New ID here | References updated
  Post "Spring sale" | 310 | 1,204 | featured image, 2 menus, 3 blocks
References that couldn't be updated (2)
  Post 1,204, Elementor data: an ID inside encoded data couldn't be safely changed. Check the "Spring sale" page after the merge.
```
Then: "[Continue to confirmation]" → the normal confirmation (X8, S7), which repeats the counts and names this site.

---

## 6. History (P4, T4.5, S3)

```
History
Every migration into or out of this site, and every security change, newest first. Migrations are kept for 90 days (Settings → Retention); security events for at least a year.
All (24) | Into this site (9) | Out of this site (15) | Failed (2) | Security (5)        (core subsubsub view links)

[WP_List_Table, caption "Past migrations"]
  When               What                         Other site              Result                     Took
  24 Dec 2026 09:30  Pull (merge): database, media  https://live.example   ✓ Finished                 7 min 42 s
  23 Dec 2026 22:10  Push into this site: database  https://local.test     ✓ Finished · [Roll back]   1 min 05 s
                     Verified by connection "Local (Hayden)"
  23 Dec 2026 18:02  Export: whole site (ZIP)       –                      ✗ Stopped: out of disk space  2 min 10 s
  Row actions: View details · Download log · Run again (if from a profile)
```
- **Empty:** "No migrations yet. Start one from Migrate, or export this site." with links to both tabs.
- **Details view** (same tab, `&job=…`): plan (parts, counts, sizes), find and replace pairs, what was kept, backup taken (size, expires on), each step's time, outcome, the full failure text if failed (P2), the connection name for incoming jobs (T4.5), links to this job's entries on Diagnostics, "Download log" (redacted, P3).
- **Roll back** appears on every migration into this site whose backup is still kept, not only the latest (S3); the **clean point** (the backup from before the first incoming push or merge since the last job started on this site) is marked "Clean point" so the person can go back past a run of unwanted pushes. Rollback always happens on the receiving site, so a push shows here only on the site it went into. It opens a confirmation page: "Roll back the push of 23 Dec 22:10? This site's database and the files it replaced go back to how they were before it. Anything changed since then is lost." Typed address for production (T8.3).
- Incoming jobs from other sites are labelled "Into this site", making unwanted pushes visible (threat model "What to do").
- **Security view (H4)** — the canonical list of security events (other documents point here): a list table, newest first, of:
  - a connection confirmed, re-paired or removed;
  - "Accept pushes from this site" or "Serve pulls to this site" turned on;
  - alerts turned off or the alert address changed;
  - accepting `wp-config.php` turned on, or "Send wp-config.php when pulled from" turned on (it gives the other site this site's database password and salts);
  - pushes into must-use plugins or root files allowed;
  - certificate checks turned off for a connection;
  - backups deleted, or an incoming push allowed to remove the only clean point;
  - retention lowered;
  - switches locked or unlocked in code.
   Each row: when, what, who (user login), and the connection's name. Nothing can clear these: not "Clear log", not retention (always kept at least 365 days), not deleting a connection. Each event is also emailed to the alert address that was set before the change, so turning alerts off or changing the address is itself reported to the old address.
- **Row actions** "View details" and "Download log" only read (the log download is nonce-bound and redacted); "Roll back" opens the confirmation page below.

---

## 7. Profiles (W1–W1d, B8)

```
Profiles
Saved set-ups you can run again in one click. The last 10 migrations are saved here too, as "Recent", and can be picked from Migrate's "Start from" list.  Help: Profiles
[Import a profile]

[WP_List_Table, caption "Saved profiles"]
  Name                    Connection         Direction        Last run                  
  Staging from live       live.example       Pull (merge)     24 Dec 09:30 · ✓ Finished
  Recent: Push 23 Dec     local.test         Push             23 Dec 22:10 · ✓ Finished
  Row actions: Run · Edit · Duplicate · Rename · Export · Delete
```
- **Empty:** "No profiles yet. When you run a migration it's saved here as a recent one; you can also save any set-up as a profile." [Import a profile]
- "Recent" profiles are the automatic last 10 (B8), shown with a "Recent:" prefix and a "Save as a profile" row action instead of Rename.
- **Run (W1a):** opens the normal plan screen prefilled, with the checks and the confirmation naming the site that will be overwritten. Never runs straight from the list. Confirm lists every non-default option that can do damage in its own block headed **From profile "Staging from live"**: no backup, removing files the sender doesn't have (M10), root files, `wp-config.php`, regular-expression replacements and after-migration actions, so nothing risky arrives unseen (M8).
- **No longer fits (W1c):** on Run or Edit, and as a warning icon with text in the list: "Needs attention: the plugin 'old-forms' and the table wp_old_log no longer exist." The plan opens with those items unticked and a notice listing them: **This profile mentions things that no longer exist.** They've been left out. Save the profile to remove them for good.
- **Edit:** the plan screen in edit mode with "Save profile" instead of "Start".
- **Export (W1d):** downloads `profile-staging-from-live.json`. Notice in the confirmation: "Connection secrets and passwords are never included. The other site will need its own connection with the same name."
- **Import:** file input, then validation (architecture "Settings and switches": schema): **This file isn't a valid profile.** What happened: "parts.media.scope" must be one of everything, chosen, leave out. What to do: export the profile again from the site it came from; nothing was imported. Import success shows which connection it needs and whether this site has one with that name, and lists any of the risky options above that the profile turns on.
- **Delete:** no browser "Are you sure?" dialog; a confirmation page naming the profile with [Delete profile] [Keep it], nonce-protected (also for the bulk action).

---

## 8. Settings (C7, C7a, C7b, T4.2, T4.3, T4.5, P5, R6, M8, M8a, M8c, B7, S4, telemetry)

One `form-table` page with `<h2>` sections; one "Save changes" at the bottom.

```
Settings
Choose what this site allows and how migrations behave. These apply to every connection.  Help: Settings explained

What this site allows                            (C7; a table of plain checkboxes, caption "Allowed actions")
                              Database  Media  Themes  Plugins  Must-use  Other files  Root files
  Be pushed into               [x]      [x]    [x]     [x]      [ ]       [x]          [ ]
  Be pulled from               [x]      [x]    [x]     [x]      [x]       [x]          [x]
  Export                       [x]      [x]    [x]     [x]      [x]       [x]          [x]
  Import                       [x]      [x]    [x]     [x]      [x]       [x]          [x]
  (Allowed here doesn't mean included: root files are left out of each migration and export
   unless chosen there, M7. Pushes into must-use plugins and root files are off by default:
   they run before everything else, so turn them on only while you need them.)
  [x] Find and replace on its own
  wp-config.php:  [ ] Send it when pulled from   [ ] Accept it when pushed into   (T4.3, both off)

  Locked rows:   🔒 Be pushed into → Database   Locked in code: HONEILL_SM_DISABLE in wp-config.php
  When DISALLOW_FILE_MODS is set: Themes, Plugins, Must-use and Root files columns show 🔒
  (The lock is decorative, `aria-hidden`; every locked checkbox is disabled and its reason, e.g. "Locked in code: HONEILL_SM_DISABLE in wp-config.php", is the text linked with aria-describedby, so nothing relies on the icon.)
                 "Locked because DISALLOW_FILE_MODS is set in wp-config.php."

Each connection also has its own "Accept pushes from this site" and "Serve pulls to this site" (Connections tab).

Alerts                                           (T4.5, P5)
  [x] Email when another site pushes or merges into this site (start and end)
      Send to: [admin@example.com]   (default: the site's admin email)
  Security events (History → Security) are always emailed to this address; if it's changed or
  alerts are turned off, the email goes to the address that was set before.
  "Email me when it ends" is chosen per migration on Migrate and goes to the person who started it.

Backups                                          (S2, R6)
  Default for new migrations: [The tables being migrated ▾]   (All tables · Chosen tables · The tables being migrated)
  Pushes and merges into this site always back up at least the tables and files they change,
  whatever the sending site chose (S2). "No backup" can only be chosen for a pull or an import
  that overwrites, started on this site; never for a merge, push or find and replace, never as the
  default, and on production it needs an extra tick on Confirm.
  Keep at most [2 ▾] backups (1–5), each for up to 7 days. The clean point counts towards this.
  Using 3.4 GB now.  [Delete all backups]
  Clean point: the backup from before the first incoming push or merge since the last job started
  on this site. Later incoming jobs don't remove it before it expires. An incoming push that would
  need to remove the only clean point waits on this site's screen until an administrator here
  allows it ("Allow and remove the clean point" / "Refuse this push"), recorded in History → Security.
  "Delete all backups" opens a confirmation page: "Delete 2 backups (3.4 GB), including the clean point? Migrations into this site can't be rolled back after this." [Delete backups] [Keep them]

Retention
  Remove exports from this site after [7] days
  Keep history for [90] days   (30 at least; security events are kept for at least a year)

While migrating                                  (B7)
  [x] Don't load other plugins during migration requests (compatibility mode)
      Plugins that may still load: [Filter: ____]  checkbox list
  Kept on this site when it's overwritten (S4): [x] Active plugins  [x] Search engine visibility
      Always kept: the admin email, this plugin's settings and connections, and the site address.

Ignore rules                                     (M8, M8a, M8c; one textarea per part)
  Media        [textarea, 4 rows, gitignore syntax]
  Themes       [textarea]   [x] Also follow each theme's .gitignore
  Plugins      [textarea]   [x] Also follow each plugin's .gitignore
  Must-use     [textarea]
  Other files  [textarea]
  Skip files larger than [500] MB
  [Restore the starting rules]

Diagnostics level    [Errors and warnings ▾]      (shared logger)

Usage statistics                                 (the block the shared telemetry.php renders, as in the other Honeill plugins)

[Save changes]
```
- A locked checkbox is `disabled` with the lock reason in its accessible description and as visible text; screen readers hear "Be pushed into, Database, checked, unavailable, locked in code: HONEILL_SM_DISABLE in wp-config.php".
- Lowering history below 30 days: **Keep history for at least 30 days.** What happened: a shorter time would hide recent migrations into this site. What to do: choose 30 or more; nothing was saved.
- Settings changes that are security events (see the canonical list in §6 History → Security view) are recorded there and emailed (H4).
- Certificate checks are never a Settings option: they can only be turned off per connection, for local addresses (Connections tab).
- Turning on "Accept wp-config.php": warning on save: "**This site will now accept wp-config.php from other sites.** A pushed wp-config.php can change this site's database and keys. Turn this off again when you've finished." (T4.3)
- Invalid ignore pattern: **Themes ignore rules aren't valid.** What happened: on line 3, "!" must be followed by a pattern. What to do: fix that line; nothing was saved.
- Small screens: the switches table scrolls horizontally inside a region with `tabindex="0"` and the caption as its label (1.4.10 exception for data tables); nothing is sticky.

---

## 9. Diagnostics and Help

### 9.1 Diagnostics (plugin standard, shared logger)
The shared Diagnostics tab unchanged (no extra filters): level and date filters, expandable context, "Copy for support", "Clear log". A job's details page on History links to that job's entries instead. Copy for support adds: plugin and WordPress versions, PHP, MySQL, web server, `sodium`, memory and time limits, the last job's step and failure, and the number of connections. Everything copied is masked, since support text is often pasted in public forums: addresses and host names (`https://l***.example`), server paths (`/home/***/public_html`, so the hosting username doesn't show), table and file names other than WordPress's own, and email addresses.

### 9.2 Help tab outline (sections in the standard's order)

1. **Getting started**
   1. Install and activate the plugin on both sites.
   2. Connect the sites: on the site the other can reach, open Connections → "Show a pairing code"; on the other site, Connections → "Add a connection" and enter it. Type the check string shown on the other site, on both sites.
   3. On each site, choose what the connection may do ("Accept pushes from this site", "Serve pulls to this site").
   4. Run your first pull or push from Migrate; read the confirmation (it names the site that will change).
   5. Roll back from History if you need to.
   Sub-sections: Moving a site to Local (export ZIP, drag into Local) · Installing on a new server (encrypted export, upload both files, open the installer) · Importing a database from elsewhere · Merging instead of overwriting.
2. **Settings explained:** History → Security and why it can't be cleared; each Settings section in plain English; Connections' "Accept pushes from this site", "Serve pulls to this site", allowed addresses and merge baselines; switches locked in code and `DISALLOW_FILE_MODS`; ignore rules syntax with examples (`node_modules/`, `*.map`, `!dist/`); backups and how long they're kept; retention of exports and history; compatibility mode; what's kept on the receiving site.
3. **Troubleshooting** (symptom → cause → fix):
   - Blocked by Cloudflare (403 with a challenge or Cloudflare error page): a custom rule, placed first, that skips custom rules, managed rules and Super Bot Fight Mode for the plugin's one path. When the other site has a fixed public IP address, the rule matches that address (the tighter rule, shown first); otherwise (Local, home broadband) it matches the path plus the `x-hsm-ts` header, as spike 04 proved (requirements decision 19). Either way: add a Cloudflare rate-limiting rule on the same path, and turn the skip rule off when the migration is done. Every request on that path is still signature-checked before anything runs (T3.1). Or push as a pull (R7a, R7b).
   - "Too many refused requests": the plugin locked the route after repeated bad signatures (T3.4); the progress screen names it and when it lifts; Site Health shows the count.
   - Blocked by the host's firewall or a security plugin (ModSecurity 403/406, Wordfence, Imunify): which response means which, what to ask the host (R7).
   - "Too many requests" (429/503): the plugin backs off and resumes; how to lower the pace (R6).
   - Local: imports or the site show "502 Bad Gateway" on macOS: Local's PHP 8.2 loads Imagick, and macOS stops PHP workers that use it after forking. Switch the site to PHP 8.3 or later in Local (spike 06).
   - Local site can't be reached by live: pair from Local (it makes the requests) (C3).
   - Password-protected staging (basic auth) (C4).
   - The migration waited because the receiving site changed ("Commit anyway / Start again") (S1).
   - Pairing code expired or already used; salts changed so connections need re-pairing (T1.3).
   - Not enough disk space; PHP or MySQL versions don't fit; collation not supported (S6).
   - Installer: sodium missing; locked after wrong passwords; files left behind.
   - After a pull you're logged out (S5).
   - Someone pushed into this site unexpectedly: revoke the connection, check History, roll back (threat model "What to do").
4. **Privacy and your data:** what's stored (connections with encrypted secrets, history 90 days by default (security events at least a year), logs, backups up to 7 days, exports 7 days by default, merge baselines per connection); what leaves the site (only to sites you connected, encrypted; alerts to the admin email; nothing else); the standard usage statistics paragraph, and the feature-count list.
5. **For developers:** WP-CLI (`wp honeill-site-migration push|pull|export|import|find-replace|rollback|profile|connection|settings|log|log clear`, with `--merge` on push and pull (unanswered conflicts stop with a list and a non-zero exit unless `--conflicts=` is given); the command keeps the slug, as the plugin standard says), constants (`HONEILL_SM_DISABLE`), filters for the switches, actions before and after each step (W5), profile JSON schema, ignore file `.migrateignore`.
6. **Get help:** the standard text (support forum, Copy for support, private security reports on GitHub).

---

## 10. First run (plugin standard "First run")

Shown instead of the Migrate tab until dismissed or finished; reachable later from Help → Getting started.

```
Welcome to Honeill Site Migration
Check this site, then connect another one.

This site                                         (a list; each item's state in words)
  Done    Security keys and salts are set (not missing or the samples)      (T1.3)
  Done    The site uses HTTPS
  To do   Environment type isn't set, so this site counts as production    Help: Environment type
  Done    The must-use plugins folder can be written to
  Done    The plugin's storage folder is protected from the web             (T7.1)

Next
  [Connect a site]   then choose what each connection may do (on each site; nothing is allowed until you say so)

[Skip, I'll look around]
```
- Each item has its state as words ("Done", "To do"), not only an icon; a "To do" item says what to do next and links to Help.
- Also asks, once, the shared usage statistics question as the other Honeill plugins do (own screens only; one "No thanks" covers all).
- Production sites (environment type `production` or unset) show a notice: "This site counts as production, so anything that writes into it asks you to type its address first." (T8.3)

---

## 11. Elsewhere in wp-admin

- **Admin bar shortcut:** "Site Migration" for users with `manage_options` (`manage_network_options` on multisite), linking to the page; while a job runs it reads "Site Migration: pull 42%" and links to the job.
- **Plugins screen:** a "Settings" link on the plugin's row (plugin standard).
- **Site Health test:** salts set and not the samples, `sodium` available, storage folder protected from the web (T7.1, Nginx included); refused-signature and "too many requests" counts for the last 7 days, with no IP addresses (T3.4); each failing test says what to do and links to Help.
- **Site Health Info:** versions, limits and the number of connections only; never connection addresses, names or secrets.
- **"Migration running" notice:** on both sites' admin screens, only for users with `manage_options` (`manage_network_options` on multisite).

---

## Open questions for Hayden

None. Decided on 24 Dec 2026: "answer all with the newer one" is offered for posts and comments only when there's no baseline, and for everything when there is one; "Copy for support" masks every address, host, server path, table and file name; the Help gives the IP rule first when the other site has a stable public IP and the path plus `x-hsm-ts` header rule otherwise, with a rate-limit rule and turned off afterwards (requirements decision 19, R7a amended); the installer comes only with encrypted `.hsm` exports (T9.2).

1. **Export retention:** Hayden chose 7 days. The security review recommends 24 hours by default, since an unencrypted ZIP is a whole site on the server. Exports now use random names, nonce-bound downloads and "Delete after the first download" ticked by default for ZIPs; keep 7 days, or lower the default?
