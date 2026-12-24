# Honeill Site Migration: requirements

- **Stage:** Requirements (signed off by Hayden, 2026-12-20, including the changes after three independent reviews) · **Last updated:** 2026-12-20

## Problem

Developers copy WordPress sites between local, staging and live all the time: pull live down to work on it, push a finished build up, move a site to a new host. The tool most agencies use for this, WP Migrate, does the job but:

- **is slow** on big databases and media libraries;
- **fails with no reason given**, part-way through, leaving no clue what to fix;
- **can break the site it writes to**, with no simple way back;
- **shows percentages that aren't true** (jumping, stalling, sitting at 99%);
- keeps push, pull, media, themes and plugins behind a paid licence.

Honeill Site Migration does the same jobs, all of it free, and is built around the four problems above: fast, honest about what it is doing, never leaves a site half-written, and always says what went wrong and what to do about it. It also does something WP Migrate can't: bring two sites' changes together when both have moved on (a client editing content on live while a developer works on staging), without losing either side's work.

Priorities: it must work fully; after that, security comes first and usability second.

## Users

- **Hayden and Canny Creative first:** pulling live sites to Local, pushing builds to SiteGround staging and live, moving client sites between hosts.
- **Then the public, through WordPress.org:** developers and agencies doing the same, and site owners moving host who are less technical.

## Comparable products

| Product | Does well | Where this differs |
|---|---|---|
| WP Migrate (WP Engine) | Push and pull between two installs, serialised find and replace, profiles, WP-CLI | Free throughout; resumable and faster transfers; real progress; a reason for every failure; automatic backup and rollback |
| WP Synchro | Free database push and pull, encrypted direct transfer | Files are paid there; free here |
| All-in-One WP Migration, Duplicator | One-file export and import for moving host | Same export/import, plus live push and pull |
| Migrate Guru | No size limits (runs on its own servers) | No third-party server: data only goes between the two sites |

## Learning objectives

- Serialised and nested data handling (PHP serialisation, JSON, page-builder data) and proving it correct with tests.
- Resumable, chunked jobs within shared-hosting limits.
- Authenticated, signed server-to-server requests and the threat model for a plugin that can overwrite a site.
- Atomic database swaps and rollback.
- Three-way merging of database rows and files, and renumbering IDs that clash without breaking references.
- Measuring and reporting progress honestly.

## Functional requirements

Everything below is version 1, and every requirement is a Must: 1.0.0 does not ship without it.

### Starting point: everything WP Migrate (Lite and Pro) does

Version 1 does all of this, free, before any of the improvements below. Where WP Migrate's way causes problems, the improvement is noted.

| ID | WP Migrate feature | Here | Priority |
|---|---|---|---|
| B1 | Push, pull, export, import, find and replace as the five actions | The same five, plus rollback | Must |
| B2 | Choose tables; exclude post types | Same. **Improved:** WP Migrate deletes the post types you leave out from the receiving site; here, leaving a post type out leaves the receiving site's copies untouched by default, with deleting them as an explicit choice | Must |
| B3 | Leave out spam comments, revisions and transients | Same, plus trashed posts, orphaned meta and expired data | Must |
| B4 | GUIDs not replaced by default, with an option to replace them | Same | Must |
| B5 | Find and replace: serialised data, case sensitivity, regular expressions, preview, skip chosen columns | Same, plus JSON, escaped and encoded forms (F1–F3) | Must |
| B6 | Back up before migrating: all tables, chosen tables, or the tables being migrated | Same, plus files being replaced, and one-click rollback (S2, S3) | Must |
| B7 | Compatibility mode: other plugins don't load during migration requests, chosen ones can | Same, on by default, with the list of allowed plugins per site | Must |
| B8 | Profiles, the last 10 migrations saved automatically | Same, plus W1–W1d | Must |
| B9 | Full-site export as a ZIP (database, media, themes, plugins, other files), without needing a new address | Same, and the ZIP imports into Local by drag and drop as WP Migrate's does | Must |
| B10 | WordPress core files in an export | Same, as a choice | Must |
| B11 | Gzipped SQL export | Same | Must |
| B12 | Multisite: whole network; a subsite to a single site; a single site into a network; a subsite from one network to another | Same (replaces W4) | Must |
| B13 | WP-CLI: push, pull, export, import, find and replace, settings | Same, plus profiles and rollback (W2) | Must |

### Connecting sites

| ID | Requirement | Acceptance criteria | Priority |
|---|---|---|---|
| C1 | Connect two sites with the plugin on both | Given a pairing code shown on the other site (it works once and expires after 30 minutes), when I enter it, then the plugin checks both sites can talk and shows each one's WordPress, PHP, MySQL, table prefix, sizes and limits before anything runs | Must |
| C2 | Push and pull | Either site can start a push to, or a pull from, the other | Must |
| C3 | Sites the other can't reach | Given a Local site that live can't reach, when I pull from live, then it works (the local site makes every request); pushing from live to local is not offered, with the reason | Must |
| C4 | Password-protected staging | Basic-auth credentials can be given for the other site | Must |
| C5 | Managing connections | Each site lists its connections and can remove or re-pair each one on its own (the old secret stops working at once); for each connection it chooses whether to accept pushes from it and whether to serve pulls to it, both off at first | Must |
| C6 | Saved connections | Connections are saved by name; connection secrets and passwords stored encrypted at rest | Must |
| C7 | Turning things off in settings | Each site's settings tab can turn off any action for that site, per direction and per part: e.g. refuse a database push into this site, refuse a pull of its media, no import, no find and replace on its own, no export. Given live refuses database pushes, when a local site tries to push its database to live, then the push is refused by live before anything is sent, and the local site shows which setting on which site refused it | Must |
| C7a | Turning things off in code | The same switches can be set in code (constants in `wp-config.php` and a filter), so they hold whatever is chosen in the admin; a switch set in code shows as locked in the settings tab, with where it was set | Must |
| C7b | Enforced where it matters | Every switch is checked on the site that would be read from or written to, on every request, not only hidden in the screens; a blocked part is shown greyed out with the reason before a migration is set up, and WP-CLI obeys the same switches | Must |

### What can be moved

| ID | Requirement | Acceptance criteria | Priority |
|---|---|---|---|
| M0 | Full choice for every part | For the database and each kind of file below, the person chooses: **everything**, **only what changed** (not on the other site, or different there), or **chosen items only** (picked from a list of what the site has, with search). The choices combine, e.g. only changed files within chosen folders. Every choice is saved in profiles and available in WP-CLI | Must |
| M1 | Database | Everything, only tables that changed (row count or checksum differs from the other site), or chosen tables included or excluded, by list or pattern; data from post types, revisions, transients, spam and trashed comments can be left out | Must |
| M2 | Media | Everything, only changed files, or chosen year/month folders or files; also by date (newer than) | Must |
| M3 | Themes | Everything, only changed, the active theme (and its parent) only, or chosen themes | Must |
| M4 | Plugins | Everything, only changed, active only, or chosen plugins; this plugin is never overwritten | Must |
| M5 | Must-use plugins | Everything, only changed, or chosen ones | Must |
| M6 | Other wp-content files and folders | Everything, only changed, or chosen files and folders (e.g. languages, fonts, custom folders); caches and backups left out by default | Must |
| M7 | WordPress root files | Chosen files such as `.htaccess` and `robots.txt`; `wp-config.php` never sent unless chosen explicitly, with a warning | Must |
| M8 | Ignore rules per part | Each part (media, themes, plugins, must-use plugins, other files) has its own ignore list written like a `.gitignore` (`node_modules/`, `*.map`, `!dist/`, `**/.cache/`), plus a size limit (e.g. nothing over 500 MB) | Must |
| M8a | Where ignore rules are kept | Ignore lists are saved in profiles, and as defaults per connection and per site, so they apply without setting them each time; a profile can add to or replace the defaults | Must |
| M8b | Ignore files in the folder | A `.migrateignore` file in a theme, plugin or folder is followed, and its `.gitignore` can be followed too (a choice per part), so a theme's own build cache is never sent | Must |
| M8c | Sensible starting rules | New sites start with `.git/`, `node_modules/`, `.DS_Store`, `*.log`, common cache and backup folders, host drop-ins (`object-cache.php`, `advanced-cache.php`, `db.php`), known hosts' must-use plugins, `.user.ini`, `php.ini` and `wordfence-waf.php` ignored, each host-specific one listed on the plan with a way to include it; the starting rules can be changed | Must |
| M8d | Seeing what is ignored | Before sending, the list shows what each rule left out (count and size), so a rule that ignores too much is obvious | Must |
| M9 | How "changed" is worked out | Files are compared by size, then by hash where sizes match; the comparison is listed (new, different, missing on this side) and can be reviewed and edited before sending | Must |
| M10 | Delete on the other side | A theme, plugin or must-use plugin that is migrated is replaced as a whole folder: files the sending site no longer has are removed from it, while anything ignored on either site (such as `.git/` and `node_modules/`) is kept. Outside those folders, optionally remove files on the receiving site that the sending site doesn't have, listed before confirming | Must |

### Find and replace

| ID | Requirement | Acceptance criteria | Priority |
|---|---|---|---|
| F1 | Address and path replaced automatically | Site URL (with and without `www`, `http`/`https`, protocol-relative, JSON-escaped and URL-encoded forms) and file path are replaced without being typed | Must |
| F2 | Custom find and replace | Any number of extra pairs, optional regular expressions, optional case sensitivity | Must |
| F3 | Safe with stored data | Serialised PHP (nested, objects), JSON and base64-encoded values are unpacked, replaced and repacked; a value that can't be safely changed is left as it is and listed | Must |
| F4 | Run on its own | Find and replace on the current site with no migration, with a preview | Must |
| F5 | Preview | A dry run lists tables, rows and a sample of each change before anything is written | Must |

### Merging changes from both sites

For when both sites have changed since they were last in step: a client has edited content on live while the developer has been working on staging. Merging is an option on a push or a pull, never the default; overwriting everything stays available and works as before.

| ID | Requirement | Acceptance criteria | Priority |
|---|---|---|---|
| X1 | Merge as an option | A push or pull can be set to **merge** instead of overwrite, for the database and for each kind of file, and saved in profiles and WP-CLI like every other choice. The merged result is written only to the receiving site; the other site is left untouched, and making it match is a separate push or pull | Must |
| X2 | Knowing who changed what | Each migration between two sites records the state both were left in, so the next merge can tell what changed on each side since then; with no earlier migration between them, anything that differs and can't be told apart (e.g. by modified dates) is listed as a conflict rather than guessed | Must |
| X3 | Changes on one side | A row, post, setting or file changed on only one side since the last migration is taken from that side | Must |
| X4 | Changes on both sides | Anything changed on both sides is a conflict, shown side by side (both versions and when each changed); the person chooses per item, or sets a rule (this site, the other site, or the newer one) for all of them; nothing is written while a conflict is unanswered | Must |
| X5 | New content on both sides | Posts, pages, terms, comments, users and media added on both sides are all kept; IDs that clash are renumbered and every reference to them (post meta, term relationships, featured images, menus, IDs in blocks, shortcodes, ACF and page-builder data) is updated; a reference that can't be safely updated is listed | Must |
| X6 | Deletions | Something deleted on one side and unchanged on the other is deleted; deleted on one side and changed on the other is a conflict | Must |
| X7 | Preview | Before anything is written, the merge lists what comes from each side, what is renumbered, what is deleted and every conflict, with counts | Must |
| X8 | Same safety | A merge has the same checks, backup, temporary-prefix writing and rollback as any other migration (S1–S7) | Must |

### Export and import

| ID | Requirement | Acceptance criteria | Priority |
|---|---|---|---|
| E1 | Export | The same choices as a push, saved as one archive (database and files) or a database-only `.sql` (optionally gzipped) | Must |
| E2 | Import | An archive or `.sql` from this plugin, or a plain `.sql` from elsewhere, imported with the same find and replace and safety as a pull | Must |
| E3 | Big files | Uploads in chunks that resume; an archive can also be read from a folder on the server for files too big to upload | Must |
| E4 | Blank server | Given an export and its installer file uploaded to a server with no WordPress, when the installer is opened, then it asks for the database details and the new address and installs the site with the same find and replace, checks and progress as an import | Must |
| E4a | Installer security | The installer only works with a password set when the export was made, has a random file name, refuses to run once the site is installed, and deletes itself and the export when finished (and tells the person to check they are gone) | Must |

### Safety

| ID | Requirement | Acceptance criteria | Priority |
|---|---|---|---|
| S1 | Nothing half-written, nothing lost | Incoming tables are written under a temporary prefix and swapped in only when all of them have arrived and been checked; files are written to a temporary folder and moved into place at the end. Anything written to the receiving site since the plan was made is found before the swap, with the site still open: an overwrite waits and shows it ("Commit anyway" or "Cancel"), a merge brings it in. The swap runs under WordPress's standard "briefly unavailable" page for the seconds it takes, and anything that slipped in during those seconds is reported. Rollback says how many rows were written since before it runs | Must |
| S2 | Backup first | Before a push, pull, merge or import overwrites anything, the tables and files it will replace are backed up, on by default | Must |
| S3 | Rollback | The last migration into a site can be rolled back from its screen and from WP-CLI | Must |
| S4 | Kept on the receiving site | This plugin's settings and connections, the receiving site's address, and chosen options (e.g. active plugins, blog visibility) are kept | Must |
| S5 | Logged-in user | The person running a pull stays logged in afterwards, or is told exactly what to log in with | Must |
| S6 | Checks before starting | Disk space, PHP and MySQL versions, charset and collation, table prefix, multisite type and file permissions are checked; anything that would fail stops the migration before it starts, with the reason | Must |
| S7 | Confirmation | What will be overwritten is named on the confirmation, with the receiving site's address shown prominently | Must |

### Speed and reliability

| ID | Requirement | Acceptance criteria | Priority |
|---|---|---|---|
| R1 | Chunked and resumable | Every step works in chunks sized to the hosts' limits, adapts the chunk size to how long the last one took, and resumes where it stopped after a timeout, a closed tab or a dropped connection | Must |
| R2 | Retries | A failed request is retried with back-off before the migration is stopped | Must |
| R3 | Background | A migration keeps running with the tab closed, with pause, resume and cancel | Must |
| R4 | Compression | Data is compressed in transit where both servers support it | Must |
| R5 | Performance target | A full pull of a site with a large database and a heavy media library, which takes WP Migrate about 45 minutes in Hayden's experience, takes under half that. Measured by us on a generated test site of that size on staging, with WP Migrate timed on the same site; results in `docs/benchmarks.md` | Must |
| R6 | Easy on hosts | Requests are small, ordinary HTTPS requests; rate limits are respected (back off on 429 and 503, following `Retry-After`); no work runs outside a migration; temporary files are removed when a step ends; at most 2 backups (S2) are kept per site (a setting from 1 to 5), each for up to 7 days, whichever limit is reached first, with their size shown | Must |
| R7 | Blocked by a host or firewall | When a host, CDN or security plugin blocks a request, the plugin says which (from the status, headers and response), what to change and where, and offers pulling instead of pushing or export and import where those would get through. It never tries to get round a host's or firewall's block | Must |
| R7a | Cloudflare | Every request between sites goes to one fixed path, so one Cloudflare rule can let it through. A Cloudflare block or challenge (the `cf-mitigated: challenge` header, a Cloudflare error page, a `cf-ray` header on a 403) is named as Cloudflare, with which feature blocked it where that can be told, and step-by-step fixes: a custom rule that skips the WAF and Super Bot Fight Mode for that path: from the other site's IP address when it has a stable public one, otherwise when the request carries the plugin's `x-hsm-ts` header (for sites whose address changes, such as Local; every request on that path is still signature-checked before anything runs, T3.1), with a Cloudflare rate-limit rule on the path and the skip rule turned off after the migration, or, on the free plan, turning Bot Fight Mode off for the migration because rules can't skip it | Must |
| R7b | Push carried as a pull | Where the receiving site can reach the sending site (e.g. staging to live, not Local to live), a push can run with the receiving site making the requests and the data coming back in responses, as a pull does, because firewalls inspect what is sent to a site far more than what it sends back; offered automatically when a push is blocked and a pull between the same sites works | Must |

### Honest progress and errors

| ID | Requirement | Acceptance criteria | Priority |
|---|---|---|---|
| P1 | True progress | Progress is measured in what is known up front (rows and bytes per step, counted before starting) and shown per step: "Database: 1.2 of 3.4 GB, table wp_postmeta", with time elapsed; no estimate is shown until there is enough data for it | Must |
| P2 | Every failure explained | A failure says which step, which site, what happened (the HTTP status, PHP error or MySQL message) and what to do; there is no "something went wrong" | Must |
| P3 | Logs | Every migration has a log (shared logger, verbosity as in the plugin standard) that can be downloaded, with keys and passwords removed | Must |
| P4 | History | A list of past migrations with what was moved, how long it took and how it ended | Must |
| P5 | Notifications | An email when a background migration ends | Must |

### Workflow

| ID | Requirement | Acceptance criteria | Priority |
|---|---|---|---|
| W1 | Profiles | Every choice in a migration (direction, connection, each part's everything / changed / chosen, exclusions, find and replace pairs, after-migration actions) is saved as a named profile | Must |
| W1a | Running a profile | A profile runs again in one click from the profile list, still with the checks and the confirmation naming the site it will overwrite; it also runs from WP-CLI by name | Must |
| W1b | Managing profiles | Profiles can be edited, duplicated, renamed and deleted; the list shows each one's connection, direction and when it last ran and how it ended | Must |
| W1c | Profiles that still fit | If a chosen table, folder, theme or plugin no longer exists, the profile says so before running instead of failing part-way | Must |
| W1d | Sharing profiles | Profiles export and import as a file (connection secrets and passwords never included), so a team or another site can use the same set-up | Must |
| W2 | WP-CLI | Push, pull, export, import, find and replace, profiles and rollback all work from WP-CLI, with the same options | Must |
| W3 | After a migration | Clear caches (popular cache plugins and the object cache), flush permalinks, and optionally run chosen actions | Must |
| W5 | Developer hooks | Actions and filters before and after each step, and filters for the C7 switches, documented as public API | Must |

## Non-functional requirements

- **Priorities:** working fully first, then security, then usability. Where security and convenience pull apart, security wins and the screen explains why.
- **Security:** sites connect with a single-use pairing code; every request between sites is signed with the connection's secret (HMAC), carries a timestamp and a one-time nonce, and is refused if old or replayed; HTTPS required except to local development addresses; only administrators can use the plugin; nothing is reachable without a valid signature; no data passes through any third-party server. A threat model is written before the transfer code.
- **Usability:** every screen says what will happen to which site before it happens; sensible defaults so a normal push or pull needs no settings changed; plain words, no jargon without explanation; errors say what to do next.
- **Accessibility:** WCAG 2.2 AA; progress announced to screen readers without flooding them.
- **Performance:** see R5; no work on front-end page loads.
- **Reliability:** S1–S3; tests for every find and replace case, for resuming at every step, and for rollback.
- **Privacy:** no data leaves the two sites. Telemetry as in the other plugins: the basic opt-in (active installs, versions), and a separate opt-in for feature counts (e.g. migrations run and how they ended); never site content or addresses.
- **Compatibility:** PHP 8.1 or later with the `sodium` extension (standard in PHP; a host without it is told what to ask for); WordPress per the plugin standard; MySQL 5.7+ and MariaDB 10.4+; Apache, Nginx and LiteSpeed; SiteGround tested first.
- **Maintainability:** the plugin standard, ADR 0013 naming and structure, shared files kept in step with the other plugins.

## Out of scope

- Scheduled backups to cloud storage (this is a migration tool, not a backup service).
- Paid tiers or licences.
- Anything not listed here for now. Version 1 is complete as we understand complete today; features found or asked for later are added in later releases.

## Constraints

- GPL-2.0-or-later and WordPress.org guidelines (no locked features, no licence checks).
- No code is copied from WP Migrate or other plugins; its name and branding are not used.
- Shared hosting limits: request time limits, memory, upload size and security firewalls.

## Dependencies and risks

| Risk / dependency | Impact | Mitigation |
|---|---|---|
| A migration damages a live site | Severe | S1–S3, confirmation naming the target, tests, staging-first rollout |
| The connection is abused to read or overwrite a site | Severe | Pairing codes, signed and encrypted requests, replay protection, per-connection accept and serve settings, threat model and security review before release |
| Host firewalls block requests between sites | High | Detect and name the block, document the fix per host, small request sizes |
| Find and replace corrupts data | High | Test suite of real-world data (page builders, ACF, WooCommerce) before release |
| A merge loses or mixes up content | Severe | Never the default; conflicts always asked, never guessed; full preview; backup and rollback; test suite of real merge cases (posts added on both sides, ACF and page-builder references, WooCommerce orders) |
| Scope is very large | High | Milestones in order: database, find and replace, safety, files, merging, export/import, CLI, multisite |

## Decisions (15 December 2026)

1. PHP 8.1 or later.
2. Moving to a blank server is in version 1 (E4, E4a).
3. No benchmarking by Hayden: the R5 baseline is his experience (about 45 minutes for a large database and heavy media library), checked by us against WP Migrate on a generated test site.
4. Telemetry as in the other plugins: basic opt-in, plus a separate opt-in for feature counts.
5. Version 1 is complete as complete means today; more can be added in later releases as it is found.

## Decisions (20 December 2026)

6. Every requirement is a Must: the former Should and Could items (B10, M7, M10, R3, P5, W1d) are in 1.0.0.
7. Priorities after working fully: security first, usability second.
8. Any action or part can be turned off per site, in the settings tab and in code (C7–C7b).
9. Merging changes from both sites is in version 1, as an option, never the default (X1–X8). This replaces the earlier "two-way sync is out of scope".
10. Hosts' and firewalls' blocks are named and worked with, never got round (R6, R7, R7a). Cloudflare is the first one handled, as it is the block Hayden has hit.

## Decisions (20 December 2026, after three independent reviews of the architecture)

11. Nothing written to a site during a job is lost; the swap shows "briefly unavailable" for a few seconds (S1).
12. Backups are capped at 2 per site by default, each up to 7 days (R6).
13. Migrated themes, plugins and must-use plugins are replaced as whole folders, keeping ignored files (M10).
14. Host-specific files are left out by default (M8c).
15. Sites connect with single-use pairing codes; pushes and pulls are allowed per connection (C1, C5, C6).
16. The `sodium` PHP extension is required.
17. A backup is taken before every kind of overwrite: push, pull, merge or import (S2).

## Decisions (21 December 2026, from the spikes)

18. A theme, plugin or must-use plugin folder that is a link (a development setup linked to a Git checkout) is sent and exported from its target, and is left alone, never replaced, on a receiving site (M10, T6.5).

## Decisions (24 December 2026, design stage)

19. The Cloudflare skip rule (R7a) is offered from the other site's IP address when it has a stable public one, and otherwise on the fixed path plus the `x-hsm-ts` header, as [spike 04](spikes/04-requests-through-firewalls.md) proved (it also works for Local and changing home addresses; the route still refuses anything unsigned, T3.1). Either way the help adds a rate-limit rule on the path and says to turn the skip rule off afterwards (threat model T3.7). Decided by Hayden on 24 December 2026, narrowed after the design's security review.
20. The receiving site enforces its own backup for incoming pushes and merges; the sending site can't turn it off. "No backup" is only for jobs started on the receiving site, never a default, never for merges, and needs an extra tick on a production site; the backup from before the first incoming job is kept as a clean point that later incoming jobs can't push out (S2, S3, T12.9).
21. Security changes (connections, permissions, alerts, `wp-config.php` accepting, certificate checks, backups deleted, retention lowered) are kept in a History "Security" view that can't be cleared, for at least 365 days, and each is emailed to the alert address set before the change (P4, T4.6).

## Open questions

None.
