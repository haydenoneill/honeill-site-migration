# Design 02: Connections, a new migration, progress and the result

Draft for review, 24 Dec 2026 (lifecycle stage 5). This part covers four groups of screens:

1. Connections.
2. Setting up a push or pull, from choosing what to move through to the plan and confirmation.
3. Progress while a migration runs.
4. The result, including rollback.

Export and import, find and replace on its own, profiles, history, Settings, Diagnostics and Help are covered elsewhere. The plugin's single screen, **Tools → Honeill Site Migration**, has these tabs: **Migrate · Export · Import · Find and replace · Profiles · History · Connections · Settings · Diagnostics · Help**. A shortcut in the admin (top) bar opens the screen and shows the running job's progress while one runs.

## Rules for every screen here

- **Who can use it (M9):** single site: `manage_options`; multisite: `manage_network_options`, in Network Admin only, and the plugin refuses to run (with a notice) unless it is network-activated. The same check is made on every screen, form, request, progress poll, admin-bar item, notice and download, not just when the menu is drawn.
- **Every change is a POST (H2, T8.2):** each state-changing action is a form POST with its own nonce action and a capability check; no link ever changes anything. Row actions go to a confirmation page first. The full list is in "Actions and protection" at the end of this file.
- **Headers:** plugin screens keep WordPress's `X-Frame-Options: SAMEORIGIN` and add `Referrer-Policy: same-origin`. Pages that show a pairing code or a generated passphrase also send `Cache-Control: no-store`, so Back or the browser's page cache can't show it again.
- **Secrets in the browser (H5):** no secret is ever in a URL. Every password field (basic auth here; import unlock, export password and the installer in the export doc) uses `autocomplete="new-password"` (browsers often ignore `off` on password fields), so the browser can't fill in the admin's own WordPress password; the pairing code, typed confirmation and basic-auth username use `autocomplete="off"`. Stored passwords are never shown, not even their length: an empty field with **Replace**.
- **Data from the other site (M4):** everything that comes from the other site (versions, table prefix, sizes, theme, plugin, table and file names, author names, headers, error text) is checked against a strict format and escaped before it is shown. Bidi, zero-width and control characters are shown visibly (for example `[U+202E]`), so a file name can't disguise itself. Only an allow-list of response headers is ever shown (never `Set-Cookie` or `Authorization`), response bodies are never shown or logged (T11.1), links built from the other site's address use `esc_url()` with `http`/`https` only, and email subjects have newlines stripped.

- **Components:** native WordPress admin only:
  - `.wrap` heading;
  - `nav-tab-wrapper` tabs;
  - `WP_List_Table` lists;
  - `.notice` messages (`notice-error`, `-warning`, `-success`, `-info`);
  - `form-table` rows;
  - plain checkboxes, radios and `<select>`, with `<fieldset>` and `<legend>` for groups;
  - `.button` and `.button-primary`;
  - `<progress>` bars;
  - `<details>` for anything long and optional.

  No toggle switches, button groups, modals or custom widgets.
- **Help:** no description under each field. Where people get stuck there is one "Help: …" link to the matching Help tab section (`honeill_sm_help_url( '…' )`).
- **Site names:** every site is shown by its verified address, in monospace (`<code>`), with the connection's name before it. It is never shown by the name alone.
- **Which site changes:** the site that will be written to is always named in words ("This will overwrite **staging.example.com**"). It is never shown only by an arrow or a colour.
- **Errors (P2):** every error reads **What happened** (including the step and site), then **What to do** (one or more steps and a "Help: …" link), with the status and PHP or MySQL message in a `<details>` element (quoted values stripped, T11) and a **View in Diagnostics** link to its log entry. The words "Something went wrong" never appear.
- **Disabled with a reason:** a control that can't be used is disabled, and the reason is the text right after it, starting "Blocked:" and linked with `aria-describedby`. The same pattern is used on every screen.
- **Storage folder:** if the plugin's storage folder can be read from the web (for example on Nginx, T7.1), every screen of the plugin shows a `notice-error` saying so, with the fix on Settings and in Site Health.
- **Small screens (< 782 px, WordPress's breakpoint):**
  - buttons and selects go full width and stack in reading order, with the primary action first;
  - list tables collapse into WordPress's own stacked rows;
  - nothing scrolls sideways apart from `<code>` blocks, which wrap.
- **Accessibility (WCAG 2.2 AA):**
  - every control has a visible `<label>`, and groups use `<fieldset>` and `<legend>`;
  - focus order follows the visual order;
  - focus is visible and never hidden behind sticky elements (2.4.11);
  - targets are at least 24 × 24 px (WordPress buttons already are);
  - status is never shown by colour alone: notices have their text heading, and blocked items say "Blocked:" in text;
  - after a form submit with errors, focus moves to the error summary at the top, which links to each field;
  - when something fails, focus moves to the error's heading; the same message isn't also sent to a live region or `role="alert"`, so it's announced once;
  - there are no sticky headers or bars;
  - nothing times out without warning. The pairing code shows the clock time it expires (no countdown), and the page doesn't expire it while it's open: the server refuses the code once it has expired.

---

## 1. Connections

### 1.1 Connections tab: the list

**Purpose:** see every site this one is paired with, what each is allowed to do, and add, change, re-pair or remove one (C5, C6, T4.1).

```
Honeill Site Migration
[Migrate] [Export] [Import] [Find and replace] [Profiles] [History] [Connections] [Settings] [Diagnostics] [Help]

Connections
Sites this site can push to, pull from or merge with.        [Add a connection]

┌ Name            │ Address                  │ This site…                         │ Last used        ┐
│ Live            │ example.com              │ Serves pulls to it: Yes            │ 23 Dec, 14:02    │
│ Edit · Re-pair · Remove                    │ Accepts pushes from it: No         │ Pull, finished   │
│ Local           │ example.local            │ Not yet checked: compare the       │ Never            │
│                                            │ check string (Edit)                │                  │
└───────────────────────────────────────────────────────────────────────────────────────────────────┘
```

**Columns:**
- **Name:** row actions **Edit**, **Re-pair** and **Remove**.
- **Address:** the verified canonical address.
- **This site…:** two lines in words, using T4.1's wording ("Accepts pushes from it", "Serves pulls to it"). These are this site's own permissions for that connection; the other site's permissions aren't shown, because only that site knows them.
- **Last used:** the date and the result.

**States:**
- **Empty:** a `notice-info` reading "No connections yet. To connect, install Honeill Site Migration on the other site too, then add a connection here." followed by the **Add a connection** button.
- **Not yet checked:** a new or re-paired connection whose check string hasn't been confirmed on this site (1.5). Both permissions stay off and can't be turned on until it is.
- **Salts changed, re-pair needed (T1.3):** if this site's `wp-config.php` salts changed, its stored secrets can't be read. The row says "Re-pair needed: this site's security keys changed" with a **Re-pair** link, and the connection can't be used until then.
- **A permission is off on this site:** shown as "No", which is the default (T4.1). A one-time `notice-info` explains it: "New connections can't push to or pull from this site until you allow it here. The other site needs the same on its side."
- **Certificate not checked (T2.5, L1):** a connection to a local development address whose certificate check was turned off keeps a lasting "Certificate not checked" line in the row and on Edit, until it is re-paired with checks on.
- **Locked by code:** if a C7a constant or filter locks something, the line reads "Accepts pushes from it: No (locked in wp-config.php)". The Edit screen shows the same.

**Remove:** clicking **Remove** opens a confirmation page, not a JavaScript dialog. It reads:

> **Remove "Live" (example.com)?**
>
> This site will stop accepting requests from it straight away. The other site keeps its side of the connection until someone removes it there, but it can no longer reach this site with it.

The confirmation page posts with its own nonce. Removing a connection is recorded under History → Security and emailed to the alert address (H4).

Buttons: **Remove connection** and **Cancel**.

**Accessibility:** a real `<table>` with a `<caption>` ("Connections") that is visually hidden. Row actions are always visible, not only on hover, so keyboard and touch users can reach them.

**Small screens:** WordPress's stacked rows; **Add a connection** goes full width under the heading.

### 1.2 Add a connection: choosing the side

Pairing always starts on the site that can be **reached**. It shows the code, and the site that can't be reached enters it (C3). The first screen asks which side this site is:

```
Add a connection

Which site are you on?
( ) This site can be reached by the other site (for example live or staging)
    → show a pairing code here, and enter it on the other site
( ) This site can't be reached from the internet (for example a Local site on your computer)
    → enter the code shown on the other site

[Continue]                     Help: Which site shows the code?
```

The second option is pre-selected when this site's address is a local development address (`.local`, `.test`, `localhost` or a private IP range).

### 1.3 Show a pairing code

```
Pairing code

Enter this code on the other site, in Connections → Add a connection.

  ┌──────────────────────────────────────────────────────────┐
  │ HSM1-7F3K-Q9ZD-M2XW-…                         [Copy code] │
  └──────────────────────────────────────────────────────────┘
It works once and expires at 14:32 (30 minutes from when it was made).

This code lets the site that enters it ask to connect. It can't push or pull
until you allow that on this site afterwards.

[Make a new code]   [Done]
```

**How the code works:**
- The code holds this site's canonical address and at least 128 random bits (T1.1). Only its hash is stored on this site.
- It is shown once and is never in the URL, a cookie or the log (T11). The page sends `Cache-Control: no-store`, so Back can't show it again.
- **Show code**, **Make a new code** and **Check now** are POSTs with nonces.
- **Make a new code** cancels the old one.

**States:**
- **Waiting.** A **Check now** button sits beside the code (no polling: no background traffic, and nothing to announce). Once the other site has entered the code, **Check now** shows the 1.5 check.
- **Expired.** A `notice-warning` reads "This code has expired. Make a new code to try again." The code text is replaced with "Expired", so nobody copies a dead code.
- **Rate-limited (T3.4).** If repeated failures have come from the site that entered the code, this site answers with an immediate `429`. The person entering the code sees the message for it in 1.4.

**Accessibility:**
- The code is in `<code>` with spaces between groups so it is easy to read.
- **Copy code** announces "Copied" in a polite live region (`role="status"`).
- The expiry is plain text, so it can be read without a timer.

### 1.4 Enter a pairing code

```
Enter the pairing code

Pairing code   [______________________________]   (autocomplete off)
Name for this connection   [Live__________]         (suggested from the address in the code)

The other site is password-protected (for example staging)
[ ] It asks for a username and password before showing the site
    Username [________]   Password [________]       (shown only when ticked;
                                                      username autocomplete off,
                                                      password autocomplete new-password)

[ ] Don't check the other site's certificate     (this connection only; shown only for
                                                  local development addresses, T2.5)
    ← when ticked: "Only for sites on your own computer. Anyone who can intercept the
       connection could read and change what's sent."

[Connect]
```

**What Connect does:** it makes a GET to the address held in the code for discovery (T10.1), then runs the key exchange. Discovery is strict (M2):
- a non-local `http://` address is refused before anything is sent;
- redirects are followed one hop at a time, each confirmed by the person (below), never automatically;
- basic-auth details are only ever sent to the code's original host, never to a redirect's host;
- private and reserved IP addresses are refused unless the address is a local development one (the `wp_safe_remote_get()` rules);
- only the status class is shown when discovery fails, never a response body.

Internationalised addresses are shown as punycode (`xn--…`) with a warning ("This address uses non-Latin letters, which can imitate another site's name"), and the registrable domain (for example **example.com** in `staging.example.com`) is shown in bold on every pairing screen.

**Redirect confirmation (C1, T10.1).** If the address redirected, the page stops before pairing:

```
The other site's address redirected

The code says:      https://example.com
It redirected to:   https://www.example.com

Connect to https://www.example.com?
[Use https://www.example.com]   [Cancel]
```

**Use …** is a POST with a nonce and follows that one hop only. When a redirect changes the registrable domain (not just adding or removing `www.`), a `notice-error` above the buttons says: "This sends you to a different domain. Only continue if you expected example.org to host this site." Any password for the original host is not sent to the new one; it must be entered again.

**Errors (P2), each in a `notice-error` with the four parts:**

| What happened | What to do |
|---|---|
| The code isn't valid (wrong format or typo) | Check you copied the whole code, including `HSM1-` at the start. |
| The code has expired | Make a new code on the other site (Connections → Add a connection) and enter that. |
| The code was already used | Someone else may have used it. On the other site, remove any "Not yet checked" connection you don't recognise (Connections), then make a new code. |
| The other site couldn't be reached (DNS or connection error; only the status class is shown) | Check the address in the code opens in your browser. If this site is the one that can't be reached, pair the other way round. Help: Which site shows the code? |
| The address is a private or reserved IP that isn't a local development address | Use the site's public address. Private addresses are only allowed for local development sites. |
| The other site asked for a password (`401` with `WWW-Authenticate`) | Tick "It asks for a username and password" and enter them. |
| Blocked by Cloudflare or a firewall (403 with `cf-mitigated`, or HTML where JSON was expected) | Named as in 3.5, with the rule to add. |
| Too many attempts (`429`) | Wait 15 minutes, or make a new code. Repeated wrong codes are blocked for a while to stop guessing. |
| The other site's plugin version doesn't match this protocol | Update Honeill Site Migration on example.com (it has version 1.0.0; this site needs 1.1.0 or later). |
| `sodium` is missing on either site | Ask your host to enable PHP's sodium extension on example.com. It's standard in PHP, and this plugin needs it to encrypt everything it sends. |
| HTTPS is required (`http://` to an address that isn't a local development address) | Use the site's `https://` address. Plain HTTP is only allowed to local development sites. |
| The two sites' clocks differ too much (T2.2) | The message shows both times and the difference ("example.com is 7 minutes ahead"). Ask the host to correct the server clock on the site that's wrong; signed requests are refused beyond the allowed difference. |
| The certificate couldn't be checked | Fix the certificate on the other site. For a local development address only, you can tick "Don't check the other site's certificate". |

**Basic-auth details (C4):** stored encrypted (C6), sent only to the original host, never shown again (not even their length), and replaceable on Edit.

### 1.5 Check the other site: both screens

After the exchange, **both** sites show this before any permission can be turned on (T1.1, C1):

```
Check this is the right site

Connected to       https://www.**example.com**
                   (on the site that showed the code, when the other site couldn't be
                   reached: "Address the other site gives (can't be checked from here)")
Check string      K7Q2 9MXD RT4P 2W8C

The other site shows a check string too. Type the whole check string shown on the
other site here:   [___________________]   (autocomplete off)

If the check strings differ, remove this connection on both sites: something between
them may have changed the request.

About the other site
  WordPress 7.2 · PHP 8.4.11 · MySQL 8.4.11 · table prefix wp_
  Database about 1.1 GB · Media about 7.2 GB · Largest request 8 MB in / 16 MB out

[Confirm the check string]     [They don't match: remove]
```

**How the check string works (M1, T1.7):** the site that showed the code commits to its key (sends a hash of it) before it sees the other site's key, then both sites derive the same 80-bit check string, shown as four groups of four base32 characters. Because of the commitment, someone in the middle who has the code gets one guess per pairing attempt (about one in a trillion), and attempts are rate-limited (T3.4).

**Confirming (M1):** the person must type the whole check string from the other site's screen (spaces and case don't matter); a one-click "they match" button is too easy to press without looking. A wrong string shows an inline error linked to the field and nothing is confirmed; three wrong tries remove the connection and say why. The confirmation is a POST with a nonce, and it is recorded under History → Security and emailed to the alert address (H4).

**About the other site** comes from the other site, so each value is format-checked and escaped (M4).

**Until this is confirmed** the connection is "Not yet checked" on this site and its permissions can't be turned on. Each site confirms for itself: the site that showed the code sees this check through **Check now** (1.3) or on Edit.

**After continuing:** the person goes to the connection's Edit page (1.6), with the one-time notice from 1.1.

**WP-CLI:** pairing prints the check string and needs the other site's check string typed (or passed with `--check-string=`) before any permission can be set.

**Accessibility:** the check string is shown in spaced groups, with the full value as visually hidden text spelled out character by character (not an `aria-label` on `<code>`, which screen readers don't reliably read).

### 1.6 Edit a connection

```
Edit connection: Live (https://www.example.com)

Name   [Live__________]

What this site allows Live to do               Help: Permissions explained
[ ] Accept pushes from this site: Live can overwrite this site's database and files
[ ] Serve pulls to this site: Live can read this site's database and chosen files
    (while "Not yet checked": both disabled, "Blocked: compare the check string first" [Check now])

Merging
[x] Keep a record of each migration with Live, so changes made on both sites can be
    told apart (needed to merge)

Allowed addresses (optional)
[ ] Only accept requests from these IP addresses
    [_____________________]   one per line

Password for Live (if it asks for one)
    Username [________]  Password [________]  [Replace]   (stored value never shown,
                                                            new-password autocomplete)

[Save changes]

Danger zone
[Re-pair]  [Remove connection]        (each goes to a confirmation page)
```

**Save changes** is a POST with a nonce. Turning on either permission, changing allowed addresses, turning certificate checks off or re-pairing (the full list is in the export doc §6) is recorded under History → Security and emailed to the alert address that was set before the change (H4).

**Turning on "Accept pushes" on a production site** (environment type `production`, or none set) also needs the site's address typed, as in 2.5 (H4).

**Ticking "Accept pushes from this site" (T4.1):** an inline `notice-warning` appears before saving, under the checkbox and not in a dialog:

> Anyone who can sign in to Live as an administrator will be able to replace this whole site. This site always takes its own backup first, whatever Live asks for, and you'll be emailed when a push starts and ends.

**When the switch is off site-wide:** if a C7 switch turns pushes off for the whole site, the checkbox is disabled and reads "Blocked: pushes into this site are turned off in Settings (or wp-config.php, locked)", with a link to Settings.

**Re-pair** goes to a confirmation page, then shows a new pairing code (1.3) or the enter-a-code form (1.4) for the same connection:
- the old secret stops working at once (C5);
- both permissions are suspended until the new check string is confirmed on this site (1.5);
- if the other site's verified address is different from before, it is treated as a new connection: both permissions stay off (H3);
- if the address is the same, "Serve pulls" comes back once the check string is confirmed, but "Accept pushes" is always left off and must be ticked again (with the typed address on production);
- re-pairing is recorded under History → Security and emailed to the alert address (H4).

**Accessibility:** each permission is one checkbox whose label includes what it allows, so it reads fully in a screen reader's forms list.

---

## 2. A new push or pull (Migrate tab)

One page, built up top to bottom, with three steps shown as a heading list: **1 Set up → 2 Plan → 3 Confirm**. "Step 1 of 3" is in text; it is not a coloured stepper. Set up is a normal form. **Make the plan** runs Connect, Check and Plan (architecture steps 1–3) on the progress screen's pattern, then shows Plan and Confirm.

### 2.1 Set up: what and where

```
Migrate

Step 1 of 3: Set up

Start from a profile  [— None —  ▾]   (Profiles you've saved and your last 10 migrations, B8)

What do you want to do?
( ) Pull: copy from another site into this one
( ) Push: copy from this site to another one

Other site   [Live (https://www.example.com) ▾]

This will change: this site (example.local)          ← updated as the choices change
```

**The "This will change" line:** a polite live region, announced only when the direction or connection changes. It is never colour-coded.

**When an action isn't possible:**
- **Push from a site that can't be reached:** if the other site can't make requests back to this one, the push radio is disabled with the reason in text, for example "Blocked: example.com can't reach this site, so push from example.com with a pull instead" (C3).
- **A permission or switch blocks it:** the disabled option names which site and which setting, for example "Blocked: Live doesn't allow pushes from this site (Connections → Edit on example.com)" or "Blocked: pushes into this site are turned off in Settings". This comes from the handshake's switches (C7b).

**Empty state:** with no connections, a `notice-info` says "Add a connection first." and links to the Connections tab.

### 2.2 Set up: what to move (M0–M10)

One `<fieldset>` per part. Every part has the same scope radios (M0): **Everything**, **Chosen**, **Leave out**, plus an **Only what changed** checkbox that works with either of the first two ("only what changed within the chosen folders"). **Chosen** shows a checkbox list of what the serving site has (fetched at handshake), with a plain "Filter" text box above it. File parts also have **Remove files on the receiving site that the sending site doesn't have** (M10), unticked by default; what it would remove is listed on the plan.

```
What to move

Database                                       Help: Choosing tables
( ) Everything  ( ) Chosen tables  ( ) Leave out     [ ] Only tables that changed
    Chosen tables: Filter [______]  [x] wp_posts  [x] wp_postmeta  [ ] wp_wc_orders …
                   or a pattern [wp_*_log______]  ( ) include ( ) exclude
    Leave out these kinds of data
    [x] Spam and trashed comments  [x] Revisions  [x] Transients and expired data
    [x] Trashed posts  [x] Orphaned meta
    Post types to leave out: Filter [______]  [ ] shop_order  [ ] attachment …
    For post types left out, the receiving site's own copies are
      (•) kept  ( ) deleted  (B2)
    [ ] Replace GUIDs (B4)

Media                    ( ) Everything ( ) Chosen folders ( ) Leave out   [x] Only what changed
    Chosen folders: Filter [______]  [ ] 2024/01  [ ] 2024/02 …   Only files newer than [date]
    [ ] Remove media on example.local that example.com doesn't have (M10)

Themes                   ( ) Everything ( ) Active theme and its parent ( ) Chosen ( ) Leave out   [x] Only what changed
Plugins                  ( ) Everything ( ) Active plugins ( ) Chosen ( ) Leave out   [x] Only what changed
    Honeill Site Migration itself is never copied or replaced.
Must-use plugins         ( ) Everything ( ) Chosen ( ) Leave out   [x] Only what changed
Other wp-content files and folders   ( ) Everything ( ) Chosen ( ) Leave out   [x] Only what changed
    Caches and backups are left out by default.
    (each file part has its own "Remove … that example.com doesn't have" checkbox, unticked)
WordPress root files (left out unless chosen, M7)   [ ] .htaccess  [ ] robots.txt  [ ] Other: [____]
    [ ] wp-config.php
        Blocked: neither site allows it (Settings on each site).
```

**Names from the other site** (tables, folders, themes, plugins) are format-checked and escaped, with hidden characters shown visibly (M4).

**Defaults:** a normal pull needs nothing changed:
- database: everything, with B3's exclusions ticked (trashed posts and orphaned meta left out, the same as on Export);
- media: everything, only what changed;
- themes, plugins, must-use plugins and other `wp-content`: everything, only what changed;
- removing files the sender lacks (M10): off for every part;
- root files: left out.

**Blocked parts (C7b):** shown, not hidden. The radios are disabled, and the "Blocked:" line after them names the site and the setting:

> Blocked: example.com doesn't serve its media (Settings on example.com).

Settings locked in code say "locked in wp-config.php on example.com".

**Ignore rules (M8, M8a, M8b, M8d):** a `<details>` element per file part:

```
▸ Ignore rules for themes (4 rules: starting rules + this connection's)
    [textarea: .git/ node_modules/ *.map …]          one rule per line, like .gitignore
    [x] Also follow each folder's .gitignore         (.migrateignore files are always followed)
    Skip files larger than [500] MB
    Rules come from: starting rules · this connection (Settings) · this profile (adds to them / replaces them)
```

"What each rule left out" (M8d) isn't known until the plan is made, so it's shown in 2.4. A rule that left out more than 25% of a part's size is flagged there.

**Linked code folders:** these are only known once the plan is made, so they are shown there too (2.4).

### 2.3 Set up: options

```
Find and replace                               Help: Find and replace
The other site's address and file path are replaced automatically:
  https://www.example.com → https://example.local     /home/… → /Users/…   (F1)
Extra pairs (F2)
  Find [____________]  Replace with [____________]  [ ] Regular expression  [ ] Match case   [Remove]
  [Add a pair]
[ ] Leave these columns alone: Filter [______]  [ ] wp_options.option_value …   (B5)

Backup before overwriting (S2, B6)
(•) The tables and files being replaced (recommended)
( ) All tables, plus the files being replaced
( ) Chosen tables: Filter [______]  [ ] wp_posts …
( ) No backup (can't be rolled back)     (only on a pull that overwrites; imports offer it
                                          too; never a merge, push or find and replace)
Backups are kept for up to 7 days; this site keeps at most 2, counting its clean point (Settings).

Overwrite or merge (X1)                        Help: Merging
(•) Overwrite: the receiving site ends up the same as the sending site
( ) Merge: keep changes made on both sites since they were last in step
    (Blocked: merging is turned off for this connection — Connections → Edit)

Compatibility mode (B7)
[x] Don't load other plugins while transferring (recommended)
    Plugins to load anyway: Filter [______]  [ ] … (this site; example.com sets its own)

After the migration (W3)
[x] Clear caches   [x] Flush permalinks   [ ] Run: [chosen actions ▾]
[x] Email me (hayden@example.com) when it finishes (P5)

Keep on the receiving site (S4)
Always kept: its address, this plugin and its connections, the admin email address.
[x] Search engine visibility   [x] Active plugins   [ ] Other options: [____]

[ ] Save as a profile  Name [________]   (W1)

[Make the plan]
```

**Choosing "No backup"** shows an inline `notice-warning`:

> Without a backup, this migration can't be rolled back. Only choose this if you have your own backup of example.local.

**Who decides the backup (H1, S2):** the receiving site does.
- "No backup" is offered only for pulls and imports that overwrite (jobs started on the receiving site). Never for a merge, a push or find and replace, which always keep their backup.
- For a **push or merge**, this choice is a request: the receiving site always takes at least its own minimum backup (the tables and files being replaced), whatever the sending site asked for, so a stolen connection can't push without one. On a push the radio reads "Backup on example.com: at least the tables and files being replaced (example.com decides)", and "No backup" isn't shown.
- "No backup" can never be a site-wide default (Settings doesn't offer it).

**Make the plan:**
- it is the primary button, full width on small screens;
- client-side validation is only for required fields; everything else is checked on the server (C7b, W1c);
- if the server finds an error, focus moves to an error summary at the top that links to each field.

### 2.4 Plan (with Checks)

Shown after **Make the plan**. While the plan is running, the progress pattern (3.1) runs inline, with the steps **Connecting**, **Checking both sites** and **Planning**. Planning counts the rows and files first (P1).

**If a check fails (S6), the page shows one `notice-error` per failure,** each with the four parts. For example:

> **Not enough disk space on example.local**
>
> This migration needs about 9.4 GB free on example.local (the incoming files, their staging copy and the backup). There is 6.1 GB free.
>
> **What to do:** free up space, leave media out, or tick "Only what changed". Help: Disk space.

No **Confirm** button is shown while any check fails. Warnings that don't stop it (`notice-warning`) are listed and need nothing from the person. An example is a plugin on the incoming list that needs a newer PHP.

**The plan:**

```
Step 2 of 3: Plan

Pull from Live (https://www.example.com) into this site (example.local)

┌ Part                │ Will change on example.local                    │ Size      ┐
│ Database            │ 26 tables replaced (1,026,737 rows)             │ about 1.1 GB│
│ Media               │ 812 new, 40 different, 0 removed                │ 640 MB    │
│ Themes              │ portfolio: followed link (from your Git checkout) │ 3.1 MB  │
│ Plugins             │ 3 changed; acf-pro left out (Blocked: …)        │ 22 MB     │
│ Must-use plugins    │ nothing changed                                 │ —         │
└─────────────────────────────────────────────────────────────────────────────────────┘

▸ Left out by ignore rules (M8d)
    node_modules/      themes   1,204 files   86 MB
    *.log              other    12 files      3 MB
    object-cache.php   other    1 file        host-specific  [Include it]   (M8c)
▸ Files compared (M9): 812 new, 40 different, 3 missing on this side   [Review and edit the list]
▸ Removed from example.local because example.com doesn't have them (M10): none chosen
▸ Linked folders
    themes/portfolio on example.local is linked to your own copy: left alone, not replaced
▸ Numbering: rows kept on example.local (orders) move post numbers on by about 40
▸ Kept on example.local: address, this plugin, search engine visibility, active plugins
▸ Database growth: about +120 MB on example.local
▸ Find and replace: 2 automatic pairs, 1 extra pair   [Preview changes] (F5)

[Back to set-up]                                   [Continue to confirm]
```

**Merges** add a section (X7):
- what comes from each side, with counts;
- renumbered items;
- deletions;
- **conflicts**, which must all be answered first: **Continue to confirm** is disabled, with "Blocked: answer the 4 conflicts first" after it (the standard pattern). The conflict screen is covered by the merge part.

**Numbers that jump (architecture step 4):** whenever kept rows (S4) or a merge mean IDs move on, the plan and Confirm say so in words, for example "Post and order numbers will jump by about 40".

**Dangerous options from a profile (M8):** when a profile was used, every option it set that isn't the default and could lose data or widen access (no backup, removing files the sender lacks, root files, `wp-config.php`, regular-expression replacements, after-migration actions) is listed in its own `notice-warning` block marked "From profile <name>", here and again on Confirm.

**Profile items that no longer exist (W1c):** shown as a `notice-warning` at the top, naming each item, for example "The profile chose theme 'old-theme', which example.com no longer has." The person can continue without it or go back to set-up.

### 2.5 Confirm (S7, T8.2, T8.3)

```
Step 3 of 3: Confirm

  ╔════════════════════════════════════════════════════════╗
  ║ This will overwrite example.local                       ║
  ║ (this site)                                              ║
  ╚════════════════════════════════════════════════════════╝

Replaced on example.local:
  • The whole database (26 tables), except what is kept (listed in the plan)
  • 852 media files, 1 theme, 3 plugins
Not changed: Live (https://www.example.com) is only read from.
Themes and plugins are code. Copying them means trusting the administrator of
https://www.example.com.        ← shown when themes, plugins or must-use plugins are included (T6.3)
Backup: the 26 tables and 856 files being replaced, kept for 7 days. You can roll back.
  (or, on a pull that overwrites) No backup: this can't be rolled back.
      [ ] I understand this can't be rolled back      ← production sites only (H1)
From profile "Weekly pull": removes media example.com doesn't have   ← only when a
                                                                      profile set it (M8)
During the final swap, example.local shows "Briefly unavailable for scheduled maintenance"
for a few seconds.

[Start the pull]        [Back to the plan]
```

**Typed confirmation (T8.3):** for any job writing into a site whose environment type is `production`, or that has no type set:

```
example.com is a production site (sites without an environment type count as production).
To confirm, type its address:   [_______________________]
[Start the push]
```

The button is always enabled. If the typed address doesn't match (case-insensitive, without `https://`), the page shows an inline error linked to the field ("Type example.com exactly to confirm"), focus moves to the field, and nothing starts. The server checks it again. It's part of the page, never a modal or `<dialog>`.

**Multisite:** "The whole network shows the maintenance page during the swap, not just this site."

**When it can start:**
- starting needs the nonce from this screen (T8.2);
- the button posts a form, never a link;
- with "No backup" on a production site, the "I understand this can't be rolled back" box must be ticked too (checked on the server).

**Accessibility:**
- the overwrite box is a heading level 2 followed by plain text, with no colour-only emphasis;
- the address input's label names the address to type;
- the mismatch error is linked to the input with `aria-describedby`.

**Small screens:** the box is full width, the input is full width, and the start button sits above **Back**.

---

## 3. Progress

### 3.1 Running

```
Pulling from Live (https://www.example.com) into example.local
Started 14:05 · 3 min 12 s elapsed · Estimate: about 4 minutes left   ← only after 30 s and 5% (P1)

Overall      [████████░░░░░░░░░░░░] 41%   3.0 of 7.3 GB
Steps
  ✓ Connect   ✓ Check   ✓ Plan
  ► Database  [██████████████░░░░░░] 1.2 of 3.4 GB · table wp_postmeta (about)
    Media     [░░░░░░░░░░░░░░░░░░░░] waiting · 640 MB
    Themes, plugins   waiting
    Verify · Swap · After · Clean up   waiting

You can close this tab: the migration carries on in the background (R3).
We'll email you (hayden@example.com) when it ends.

[Pause]   [Cancel]                         Download the log so far
(Pause and Resume are POSTs with nonces; Cancel goes to a confirmation page.)
```

**Progress bars:** each bar is a `<progress>` with a visible text value and a `<label>`.

**The estimate (P1):** it uses the last two minutes' rate. Until there's enough data, the text says "Estimate: after the first 30 seconds".

**Step markers:** shown as words for screen readers ("done", "in progress", "waiting"), not only the ✓ and ► symbols.

**Live region (P1, accessibility):** one visually hidden `role="status"` (`aria-live="polite"`). It announces:
- each step starting or ending ("Database started", "Database done");
- every 10% overall;
- pauses and retries.

It never announces each chunk. Errors aren't sent to it: focus moves to the error's heading instead (3.4).

**Retries (R2):** shown in text under the step and announced once:

> Retrying: example.com didn't answer (timeout). Trying again in 8 seconds (attempt 2 of 5).

**Pause:** finishes the current chunk, then shows "Paused at 41%" and swaps the buttons for **Resume** and **Cancel**.

**Cancel:** goes to a confirmation page, not a dialog:

> **Cancel this migration?**
>
> Nothing has been changed on example.local yet. Everything copied so far will be deleted.

Buttons: **Cancel the migration** and **Keep going**.

Once the swap has started, cancel isn't offered. The text reads:

> The swap has started; it finishes on its own in a few seconds.

**Background (R3):**
- closing and reopening the tab, or opening the Migrate tab, shows this same screen for the running job;
- a running job shows an admin notice on every admin screen of both sites, only to users who can use the plugin (see "Who can use it"), for example "A migration into this site is running (41%). View progress"; the admin bar shortcut shows the same percentage;
- one job per site (T12.1): starting another job while one is running is blocked, with "A migration is already running on example.com. Wait for it to finish or cancel it there."

### 3.2 Waiting for the person: drift before the swap (S1)

```
Changes were made on example.local since the plan

Since 14:05, 3 posts and 12 comments were added or edited on example.local.
An overwrite would remove them (they're in the backup, and listed in the log).
▸ What changed (list: type, title or ID, when)

[Commit anyway]   [Cancel]                  Help: Changes during a migration
```

**Behaviour:**
- **Commit anyway** is a POST that goes back through Confirm (2.5) with a fresh nonce, and the typed address on production (H2);
- the job waits with the site fully open, with no time limit;
- an admin notice on both sites says it's waiting;
- the email (P5) says so too;
- after **Commit anyway** it never asks again.

### 3.3 The swap (S1)

During the swap the step reads:

> Swapping: example.local shows "Briefly unavailable for scheduled maintenance" for a few seconds.

**When this site is the receiving site:**
- this screen's own requests can hit the maintenance page;
- the screen polls every 2–5 seconds and shows "Waiting for example.local to finish the swap…" rather than an error;
- the live region announces it once.

**Anything that slipped in during the swap** is reported on the result screen, never silently lost.

### 3.4 Stopped with an error (P2)

```
The migration stopped

What happened   example.com refused the request: HTTP 503 (Service Unavailable),
                after 5 attempts over 2 minutes.
Where           Step: Media (file 412 of 852) · Site: example.com
Details         ▸ Status and the allowed response headers (never the body, M4)
What to do      1. Check example.com opens in your browser.
                2. If your host limits requests, try again later; the migration resumes
                   where it stopped.
                Help: HTTP 503 · View in Diagnostics

Nothing has been changed on example.local. Everything copied so far is kept for 24 hours
so you can resume.

[Resume]   [Cancel and clean up]   Download the log
```

**Rate limits (L4):** if the other site's own limit (T3.4) answers `429` during a job, the error names it: "example.com is limiting requests from this site (429). It resumes on its own after the wait it asked for."

**Accessibility:** focus moves to the "The migration stopped" heading, which is announced once (no live region for the same message).

### 3.5 Blocked by a firewall or Cloudflare (R7, R7a, R7b)

**Recognising a Cloudflare challenge:** a `403` with `cf-mitigated: challenge`, or HTML where JSON was expected, is named as Cloudflare. A `cf-ray` header on its own only shows Cloudflare is in front, so it isn't treated as the cause.

```
Cloudflare blocked the request to example.com

What happened   Cloudflare challenged the request (HTTP 403, cf-mitigated: challenge),
                so it never reached WordPress on example.com.
Where           Step: Database · Site: example.com (behind Cloudflare)
What to do      Add this rule in Cloudflare for example.com, then wait a minute and resume:
                  Security → WAF → Custom rules → Create rule
                  Name:     Honeill Site Migration
                  Match:    (expression, [Copy])
                  When this site has a stable public IP address (shown first):
                            starts_with(http.request.uri.path, "/wp-json/honeill-site-migration/v1/")
                            and ip.src eq 203.0.113.7
                  Otherwise (Local, home broadband, addresses that change):
                            starts_with(http.request.uri.path, "/wp-json/honeill-site-migration/v1/")
                            and len(http.request.headers["x-hsm-ts"]) > 0
                  Action:   Skip → all remaining custom rules, all managed rules,
                            Super Bot Fight Mode
                  Place it: first
                Also add a rate-limiting rule on the same path, and turn the skip rule
                off when the migration is finished.
                On the free plan, Bot Fight Mode can't be skipped by a rule: turn it off
                while the migration runs (Security → Bots), and back on after.
                Every request on this path is still signature-checked before
                anything runs. The header version lets anyone past Cloudflare on
                this one path, so the plugin's own size and rate limits face them
                directly: that's why the rate-limit rule and turning it off after
                matter (the accepted risk is in the threat model).
                Help: Cloudflare

Other ways through
  [Run this push as a pull instead]   (R7b: example.com makes the requests; offered because a
                                       pull between these sites works)
  Or export from this site and import on example.com.

[Resume]   [Cancel and clean up]
```

**The IP shown in the IP rule** is this site's public address as seen by a request it makes itself at that moment; it is shown only on this screen, never stored (T3.4).

**Resume** and **Run this push as a pull instead** always go back through Confirm (2.5) with a fresh nonce (and the typed address on production), because the job's shape or route may have changed (H2).

**Running the push as a pull (R7b):**
- the button is only shown when it applies (the receiving site can reach the sending site, and a pull between them works);
- it still needs "accept pushes" on the receiving site and "serve pulls" on the sending site (T4.1);
- if either is off, the button is disabled with the reason in text.

**Another host or plugin blocking (R7):**
- ModSecurity or another security plugin is named where the response shows it, with what to change and where;
- the plugin never tries to get round a block.

**Background self-requests behind Cloudflare** go to the same path with the same header, so the header rule covers them; with the IP rule, this site's own address must be in it too, and the screen adds it when this site is the one behind Cloudflare.

**Accessibility:** the rule expression is in a `<pre><code>` block with a Copy button. "Copied" is announced politely.

---

## 4. Result

### 4.1 Finished

```
Pull finished

example.local now has Live's database and chosen files (from https://www.example.com).
Took 7 min 42 s · 1.1 GB database · 852 files · 0 retries        ▸ Full summary

Kept on example.local: its address, this plugin and its connections, search engine
visibility, active plugins.
Left alone: themes/portfolio (linked to your own copy).

Signing in
  You're still signed in as hayden.                  ← S5: token exchanged (T14)
  (or) Your account "hayden" isn't an administrator in the copied data. Sign in with
       one of these administrator accounts from Live: admin, jo.bloggs   [Go to sign-in]

After the migration (W3)
  ✓ Caches cleared  ✓ Permalinks flushed  ✓ Page builder CSS regenerated
  ! Couldn't clear the SiteGround cache: purge it in Site Tools → Speed → Caching.

Written during the swap: 1 comment on example.local (kept in the backup) ▸ details    (S1)

[View the site]   [Roll back]   Download the log   Save as a profile
(Roll back goes to its confirmation page; Download the log is a nonce-checked POST.)
```

**The sign-in hand-over (T14.1):**
- it happens automatically when the page loads after the swap, from the browser that started the job;
- the token is never shown and never in a URL: it travels only in a POST body or an `HttpOnly` cookie (L3);
- if it has expired (15 minutes), the text says so and lists the administrator logins.

**Pushes** show the destination instead:

> example.com now has this site's database and chosen files.

"The administrator of example.com was emailed" is added only when example.com has alerts on (T4.5). Pushes have no sign-in hand-over. Rollback belongs to the receiving site, so a push shows **Roll back on example.com → History** (a link to that site's History tab) instead of a Roll back button.

**Partial After failures:** shown as `notice-warning` items, each with a fix. The migration itself still counts as finished.

**Accessibility:** focus moves to the "Pull finished" heading. Statuses are words ("done", "couldn't") with the icons for decoration only (`aria-hidden`).

### 4.2 Roll back (S3)

Rollback is done on the receiving site. The **Roll back** button is shown there on:
- the result screen of a pull (a push's result links to the receiving site's History instead);
- History, for **any backup still kept**: each row shows what it was taken before, and the **clean point** is marked.

**The clean point (S2, S3, T12.9):** the backup taken before the first incoming push or merge since the last job this site started itself. Later incoming jobs never remove it; it goes only when it expires or an administrator here deletes it. So a stolen connection that pushes several times can't replace the last good state. If an incoming push would need to remove the only clean point to make room, it is refused and waits on this site's screen: "example.com wants to push, but this site has no room for its backup without removing the backup from before 24 Dec 14:05. [Allow and remove it] [Refuse]" (Allow is a POST with its own nonce, a confirmation page, and a security event).

It goes to:

```
Roll back example.local to before the pull at 14:05 on 24 Dec?

This puts back the database and files as they were before the pull at 14:05 on 24 Dec.
Since then, 18 rows have been written on example.local (posts, comments, orders);
they'll be lost, except in this rollback's own backup. ▸ What was written
example.local shows "Briefly unavailable" for a few seconds during the swap.
Merges after this one will start fresh, because the record of what each site changed is reset.
(When rolling back to an older backup, every migration since then is listed, and all of
them are undone.)

[Roll back]   [Cancel]
```

**Typed confirmation:** production sites need their address typed, as in 2.5. **Roll back** is a POST with its own nonce; the page is reached only from a POST or a confirmation link that changes nothing.

**Progress and result:** these use the same screens as 3.1 and 4.1, with "Rolling back" and "Rolled back" in place of the pull wording.

**When rollback isn't possible,** the reason is shown in text, for example "Can't roll back: the backup from 24 Dec expired on 31 Dec (backups are kept for 7 days)" or "…: this migration was run without a backup".

---

## Actions and protection (H2, T8.2)

Every action below is a form POST to the plugin's admin page (or `admin-post.php`), checked in this order: capability (`manage_options`, or `manage_network_options` on multisite), then the nonce for that action, then the action's own rules on the server. Nonce action names are provisional (prefix fixed at scaffolding). "Confirm page" means a separate page that changes nothing until its own button is posted. "Security log" means History → Security plus an email to the alert address set before the change (H4).

| Action | Where | Nonce action | Confirm page | Security log |
|---|---|---|---|---|
| Show a pairing code | 1.2–1.3 | `hsm_pair_show` | — | — |
| Make a new code | 1.3 | `hsm_pair_new` | — | — |
| Check now | 1.3 | `hsm_pair_check` | — | — |
| Connect (enter code) | 1.4 | `hsm_pair_connect` | — | — |
| Use the redirected address | 1.4 | `hsm_pair_redirect` | the redirect page itself | — |
| Confirm the check string | 1.5 | `hsm_pair_confirm` | — (whole check string typed) | yes |
| They don't match: remove | 1.5 | `hsm_conn_remove` | yes | yes |
| Save connection (name, permissions, allowed addresses, merging, password) | 1.6 | `hsm_conn_save` | typed address when turning on Accept pushes on production | yes, for permissions, allowed addresses, merging, and certificate checks turned off |
| Re-pair | 1.1, 1.6 | `hsm_conn_repair` | yes | yes |
| Remove connection | 1.1, 1.6 | `hsm_conn_remove` | yes | yes |
| Make the plan | 2.3 | `hsm_job_plan` | — | — |
| Include an ignored host-specific file | 2.4 | `hsm_job_plan` (replans) | — | — |
| Start (push, pull, merge) | 2.5 | `hsm_job_start` | Confirm (2.5), typed address on production | — (job history) |
| Pause / Resume | 3.1 | `hsm_job_pause` / `hsm_job_resume` | — | — |
| Cancel | 3.1, 3.4, 3.5 | `hsm_job_cancel` | yes | — |
| Commit anyway (drift) | 3.2 | `hsm_job_commit` | back through Confirm | — |
| Resume after a block | 3.4, 3.5 | `hsm_job_resume` | always back through Confirm | — |
| Run this push as a pull instead | 3.5 | `hsm_job_reroute` | back through Confirm | — |
| Download the log | 3.1, 3.4, 4.1 | `hsm_log_download` | — | — |
| Roll back | 4.1, 4.2 | `hsm_job_rollback` | yes, typed address on production | — (job history) |
| Allow an incoming push to remove the clean point | 4.2 | `hsm_backup_allow` | yes | yes |
| Dismiss a notice | any | `hsm_notice_dismiss` | — | — |
| **Export** (export doc §1) | | | | |
| Start an export | Export | `hsm_export_start` | — | — |
| Pause / Resume / Cancel an export | Export | `hsm_export_pause` / `hsm_export_resume` / `hsm_export_cancel` | Cancel: yes | — |
| Download the archive or installer | Export, History | `hsm_export_download` (POST; also checks the export belongs to this user) | — | — |
| Delete it now | Export, History | `hsm_export_delete` | yes | — |
| "Delete after first download" (set when exporting) | Export | part of `hsm_export_start` | — | — |
| **Import** (export doc §2) | | | | |
| Upload a chunk | Import | `hsm_import_upload` (per upload, checked on every chunk) | — | — |
| Cancel upload | Import | `hsm_import_cancel` | — | — |
| Unlock an encrypted archive | Import | `hsm_import_unlock` | — | — |
| Refresh list (server folder) | Import | `hsm_import_list` | — | — |
| Start the import | Import | `hsm_job_start` | Confirm (2.5), typed address on production | — (job history) |
| **Find and replace** (export doc §4) | | | | |
| Preview changes | Find and replace | `hsm_replace_preview` | — | — |
| Replace | Find and replace | `hsm_replace_run` | Confirm, typed address on production | — (job history) |
| Undo | Find and replace | `hsm_replace_undo` | its own confirmation page | — (job history) |
| **Merge conflicts** (export doc §5) | | | | |
| Answer a conflict (Keep this site's / Keep the other site's) | Merge | `hsm_merge_answer` | — | — |
| Apply to all | Merge | `hsm_merge_answer_all` | — | — |
| Continue to confirmation | Merge | `hsm_job_plan` | Confirm (2.5) | — |
| **Profiles** (export doc §7) | | | | |
| Run a profile | Profiles | `hsm_profile_run` | goes to Plan and Confirm (2.4–2.5) | — |
| Edit / duplicate / rename | Profiles | `hsm_profile_save` / `hsm_profile_duplicate` / `hsm_profile_rename` | — | — |
| Export a profile (download) | Profiles | `hsm_profile_export` | — | — |
| Import a profile | Profiles | `hsm_profile_import` | — (validated; dangerous options listed, M8) | — |
| Delete / bulk delete | Profiles | `hsm_profile_delete` | yes | — |
| **History** (export doc §6) | | | | |
| Delete backups (one job's) | History | `hsm_backup_delete` | yes | yes |
| **Settings** (export doc §8) | | | | |
| Save settings | Settings | `hsm_settings_save` | typed address when allowing pushes into must-use plugins or root files on production | yes, for each change in the security-event list (export doc §6) |
| Delete all backups | Settings | `hsm_backup_delete_all` | yes | yes |
| Restore the starting rules (ignore rules) | Settings | `hsm_rules_restore` | yes | — |
| Usage statistics opt-ins | Settings | the shared telemetry nonce (`telemetry.php`, as in the other plugins) | — | — |
| **Diagnostics and first run** | | | | |
| Clear log | Diagnostics | the shared logger's nonce | yes | — |
| Copy for support | Diagnostics | none needed (reads only; built in the page, masked, M6) | — | — |
| Dismiss the first-run checklist ("Skip, I'll look around") | Migrate | `hsm_firstrun_dismiss` | — | — |
| **Installer (outside WordPress, export doc §3)** | | | | |
| Unlock / Test and continue / Install / Log in | Installer | a per-session CSRF token tied to the installer's `HttpOnly; SameSite=Strict` cookie (no WordPress nonces exist there) | — | — |

The canonical list of security events is in the export doc §6 (History → Security); this table marks which actions create them.

## Open questions for Hayden

None. Decided on 24 Dec 2026: the Cloudflare rule is offered IP-scoped first when the site has a stable public IP, and as the plugin's path plus the `x-hsm-ts` header otherwise (requirements decision 19, R7a amended), always with a rate-limit rule and turned off after the migration; every request on that path is still signature-checked before anything runs (T3.1).
