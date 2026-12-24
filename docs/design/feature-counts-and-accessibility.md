# Design 04: feature counts, accessibility and responsive layout

Draft for Hayden's review (design stage, 24 Dec 2026), updated after an independent review and Hayden's answers. Part A is what the plugin sends when a site has agreed to feature counts (requirements decision 4, threat model T11.3). Part B applies to every screen.

## A. Feature counts

### Rules followed

- The same three kinds the telemetry site already accepts: `count`, `bool`, or a fixed list of words. **Nothing new is needed on the telemetry site**: `parseMetrics` and `summariseMetrics` handle all of these as they are.
- Windows of **30 days** (Hayden, 24 Dec), as Media Duplicate Manager does for occasional actions. Migrations are occasional, so a 7-day window would mostly be zero. Each report sends the current 30-day totals, never a running log.
- Settings people choose are sent the way the other plugins send theirs: a fixed list of words, a yes/no, or a whole number (like Update Log's `retention_days`).
- Nothing that names or points at a site: no addresses, connection names, table or prefix names, paths, file names, profile names, user names, error text or timings tied to a date. Sizes only as coarse bands.
- Each key is something the author would act on. Anything that's only interesting is left out.

### Proposed `METRICS` entry

Replaces the empty `'honeill-site-migration': {}` in `lib/metrics.ts`:

```ts
'honeill-site-migration': {
  pushes_30d: { kind: 'count', label: 'Pushes, including pushes carried as a pull (30 days)' },
  pulls_30d: { kind: 'count', label: 'Pulls (30 days)' },
  merges_30d: { kind: 'count', label: 'Merges (30 days)' },
  exports_zip_30d: { kind: 'count', label: 'ZIP exports (30 days)' },
  exports_encrypted_30d: { kind: 'count', label: 'Encrypted exports (30 days)' },
  exports_sql_30d: { kind: 'count', label: 'SQL exports (30 days)' },
  imports_30d: { kind: 'count', label: 'Imports (30 days)' },
  installer_exports_30d: { kind: 'count', label: 'Exports with the installer (30 days)' },
  find_replace_30d: { kind: 'count', label: 'Find and replace on its own (30 days)' },
  failed_30d: { kind: 'count', label: 'Migrations that stopped with an error (30 days)' },
  cancelled_30d: { kind: 'count', label: 'Migrations cancelled (30 days)' },
  rollbacks_30d: { kind: 'count', label: 'Rollbacks (30 days)' },
  profiles_run_30d: { kind: 'count', label: 'Migrations run from a profile (30 days)' },
  wp_cli_30d: { kind: 'count', label: 'Migrations run with WP-CLI (30 days)' },
  largest_30d: { kind: ['under 100 MB', '100 MB to 1 GB', '1 to 10 GB', 'over 10 GB'], label: 'Largest migration (30 days)' },
  connections: { kind: 'count', label: 'Connected sites' },
  multisite: { kind: ['single', 'network', 'subsite moved'], label: 'Multisite use' },
  history_days: { kind: 'count', label: 'History kept (days)' },
  export_hours: { kind: 'count', label: 'Exports kept (hours)' },
},
```

### Why each one, and why it's safe

All of these are numbers, yes/no answers or one of a fixed set of words, so none can carry a name, address, path or content.

| Key | Why it's worth knowing |
|---|---|
| `pushes_30d`, `pulls_30d`, `merges_30d` | Which actions people use, and so where testing and support effort should go. Merging is opt-in and the riskiest, so its uptake decides how much more it gets. |
| `exports_zip_30d`, `exports_encrypted_30d`, `exports_sql_30d` | Which export formats are used (B9, B11, the encrypted format). The SQL one counts `.sql` and `.sql.gz` together. |
| `imports_30d` | Import against export: whether files actually get moved between sites this way. |
| `installer_exports_30d` | Whether the blank-server installer (E4) is worth its security cost. |
| `find_replace_30d` | Use of find and replace on its own (F4), separate from the automatic one in every migration. |
| `failed_30d`, `cancelled_30d` | The plugin's reliability in the field (P2). Only the number: never the error, the step or the host. |
| `rollbacks_30d` | How often people undo a migration (S3), which is a quality signal in its own right. |
| `profiles_run_30d`, `wp_cli_30d` | Whether profiles (W1) and WP-CLI (W2) earn their upkeep. |
| `largest_30d` | Whether R5-sized sites are real for users. Four wide bands can't identify a site. |
| `connections` | Typical setup (one staging site, or many). It's only a number, never which sites. |
| `multisite` | Which of the B12 modes is used. `single` means the plugin isn't running on a network. |
| `history_days`, `export_hours` | Whether the retention defaults (90 days and 24 hours) suit people, as Update Log reports its retention. |

**Left out on purpose:**
- Per-part sizes and table counts: they're fingerprintable when combined.
- Timings and errors by name or step: the logs on the site cover those.
- Find-and-replace pattern types: these can describe content.
- Anything about the other site in a connection.
- Merge conflict counts: too revealing about content activity.
- Anything about a site's security setup (Cloudflare blocks, pushes carried as a pull, password-protected connections, switches turned off or locked in code), dropped after the security review on 24 December: together they would describe how a site is defended.

### Privacy-policy bullet

For "Feature counts" in `app/privacy/page.tsx`, in the existing voice:

> **Site Migration:** how many pushes, pulls, merges, exports (by format: ZIP, encrypted or SQL), imports and runs of find and replace on its own there were in the last 30 days, how many of them stopped with an error, were cancelled or were rolled back, and how many were run from a saved profile or with WP-CLI; the size of the largest migration in the last 30 days, as one of four bands; how many sites it is connected to; how it is used on a multisite network; and how long history and exports are kept (never which sites, addresses, tables, files, content or settings).

### What changes together (when the counts are added)

1. **Telemetry site, one pull request:**
   - the `METRICS` entry above and a test in `lib/metrics.test.ts`;
   - the privacy bullet, with a new "Last updated" date. This goes live **before** the plugin release that asks sites about the counts.
2. **Plugin:**
   - the `honeill_sm_telemetry_metrics` callback, which sends only when `shares_list()` says the site agreed to the list that includes these counts;
   - the list passed to `boot()`;
   - the readme.txt "External services" section, with the two lines **Privacy policy** and **Terms of use**, each with the `utm_medium=wordpress-org` tags;
   - the disclaimer at the end of Description, plus a sentence about backing up the destination site first;
   - the README.md "Usage statistics" paragraph, ending "Full details: the External services section of `readme.txt`, the privacy policy and [terms](…)";
   - the shared `includes/telemetry.php` `PRIVACY_URL` line, exactly as the other plugins have it;
   - the Help tab's "Privacy and your data" section;
   - the changelog.
3. **Where the counts come from:** the job history table (P4), which already holds action, outcome (including "blocked by Cloudflare"), size, profile and source, and the plugin's own settings. The 30-day figures are queries over the history, so no extra counters or options are stored.

## B. Accessibility (WCAG 2.2 AA) and responsive layout

These apply to every screen: Migrate, Connections, History, Settings, Diagnostics, Help, the progress view, the installer and the pairing screens.

### Structure and keyboard

- WordPress admin markup throughout: one `h1` per screen (the plugin's full name), `nav-tab-wrapper` tabs with `aria-current="page"` on the active tab, real `<button>`, `<fieldset>`/`<legend>` and `<label>` elements, and no clickable `div`s.
- Everything can be reached and used with the keyboard in reading order. Focus is always visible, using WordPress's own focus ring and never removed (2.4.7).
- **Nothing sticky:** no sticky headers, columns, counts or action bars, so the focused element can never be hidden behind one (2.4.11).
- **Native controls only:** list filters are WordPress's `subsubsub` view links; choosing several items (post types, plugins, folders) is a checkbox list with a plain labelled filter text box above it, never a multi-select, tree or button group.
- No keyboard traps. Disclosure panels (ignore rules, preview rows, error details) use `<details>`/`<summary>` or a button with `aria-expanded`.
- There are no drag-and-drop-only controls (2.5.7). Anything reorderable also has move up and move down buttons.

### Focus after things change

- **Moving between steps of a migration:** focus moves to the new step's heading (`tabindex="-1"`), so a screen reader announces where the person is.
- **When validation fails:** an error summary at the top, headed "What happened" and "What to do", links to each field. Focus moves to the summary's heading (`tabindex="-1"`); it is not also a live region or `role="alert"`, so it is announced once. Each field gets `aria-invalid="true"` and `aria-describedby` pointing at its own message, and the message says what to do next (P2).
- **When a job finishes, fails or is cancelled:** focus moves to the result or error heading, and that move is the only announcement. Its first action (View the site, Roll back, Copy for support) comes next in tab order. Errors link to their entry on Diagnostics.
- **No dialogs or modals.** The typed confirmation, rollback and "Delete all backups" are ordinary pages or page sections with their own heading; focus moves to that heading, and Cancel returns to where the person came from.

### Progress (P1, architecture "Progress")

- The visible bars are `<progress>` elements with a text label. The live region is separate from them: one `aria-live="polite"` region per job.
- **What gets announced:** each step change ("Copying the database: step 3 of 7"), and every 10% of the whole job. Never more than once every 5 seconds.
- **What doesn't:** byte counters, per-table rows and time estimates. These stay on screen without being announced.
- Completion and "waiting for the other site" are announced once in the polite region. A failure isn't put in the live region: focus moves to the error heading instead (above), so it is announced once and the person is where they need to act.
- The screen never relies on colour alone (1.4.1): status has a word and an icon with text ("Done", "Failed", "Skipped").
- Text contrast is at least 4.5:1, and 3:1 for bar fills and icons (1.4.11).

### Typed confirmation (S7, T8)

- This is a normal labelled text input. Its label names the exact text to type ("Type the site's address, `example.com`, to confirm"), and the text is also programmatically associated with the input.
- It is on the page, not in a modal or `<dialog>`. Pasting is allowed, with autocomplete and spellcheck off. The confirm button is always enabled. A mismatch shows an inline error linked to the field (`aria-invalid`, `aria-describedby`) and focus moves to the field. The server checks the typed text again, so the check can't be skipped by changing the page.
- The consequence ("This replaces the database and files on …") is written as text above the input, not only shown in red.

### Disabled with a reason (C7b and elsewhere)

- One pattern everywhere: the control is disabled, and its reason is the text immediately after it, linked with `aria-describedby` ("Turned off in Settings", "Locked in code by `HONEILL_SM_DISABLE`", "Not yet checked: confirm the check string first"). Reasons are never only in a tooltip or `title`.

### Secrets in forms (H5 of the security review)

- `autocomplete="new-password"` on every password field the plugin shows: the basic-auth password, the export password and the installer's database password, so the browser never fills in this site's own login.
- `autocomplete="off"` on the pairing code, the typed confirmation and the basic-auth username.
- A stored password is never shown or hinted at (not even its length): the field is empty with a **Replace** button.
- Pages that show a pairing code or a generated passphrase are sent with `Cache-Control: no-store`, so Back and the browser's page cache can't show them again. No secret is ever put in a URL.

### Check strings (pairing, T1.1)

- An 80-bit check string from a commitment-based exchange, shown as four groups of four base32 characters in large monospace text. The person confirms by typing the whole check string shown on the other site, a normal labelled input with the same error pattern as the typed confirmation.
- Shown with the full value also in visually hidden text read as single characters (for example "A 7, F 3, …"), not as an `aria-label` on `<code>`, which isn't reliably read.

### Targets, motion and timing

- Every target is at least **24 × 24 px**, with spacing (2.5.8). WordPress's default buttons meet this. Small icon buttons (remove a rule, copy) are padded up to it.
- Under `prefers-reduced-motion`, spinners and progress animation are replaced with static states. Nothing flashes.
- Nothing is timed against the person. Pairing codes expire after 30 minutes (T1); the screen shows the clock time they expire (no countdown) and offers "Make a new code" without losing anything typed (2.2.1).
- The page refresh during a background job updates only the live region and the bars, never the whole page, so focus and reading position are kept.

### Small screens

- Layouts flow with the content, with no fixed widths or heights. They reflow at 320 px wide with no sideways scrolling, except inside data tables (1.4.10).
- **Buttons go full width on small screens** (below WordPress's 782 px admin breakpoint), with primary actions first.
- Tables (History, connections, the preview of what will change) become stacked rows below 782 px, with WordPress's `.wp-list-table` responsive pattern: each cell shows its column label. Wide previews keep a horizontal scroll container that is labelled and can be focused with the keyboard.
- Text can be zoomed to 200% and text spacing raised (1.4.4, 1.4.12) with nothing clipped.

### How it's tested

This is not left as "needs a manual check". Every screen gets all of the following, recorded in the review stage (lifecycle 9):

1. **Automated:** axe-core, via `@axe-core/playwright` in the end-to-end suite, on every screen and state: empty, filled, error, disabled with a reason, progress, done, failed, the confirmation and rollback pages, and 320 px and 1280 px wide. Any violation fails CI.
2. **Keyboard:** a full pass of each journey (pair, push, pull, export, import, find and replace, merge, rollback, the installer) with the keyboard only, checking order, visible focus, where focus lands after each step and error, and that Escape works.
3. **Screen reader, on every release** (Hayden, 24 Dec): the same journeys with VoiceOver and Safari on macOS, and NVDA and Firefox on Windows, checking headings, labels, errors, and that progress announcements are useful and not flooding.
4. **Zoom, reflow and motion:** 200% zoom, 320 px width, increased text spacing, and reduced motion on.
5. **Contrast:** checked on every status colour and bar in light admin colour schemes, and in the high-contrast "Midnight" scheme.

Findings are fixed before release, and the results are recorded with dates.

## Decided (Hayden, 24 Dec 2026)

- 30-day windows; the coarse size band `largest_30d` is sent; the NVDA pass runs on every release; otherwise counts follow what the other plugins do.

## Open questions for Hayden

None. Decided 24 December 2026: follow the other plugins, so `history_days` and `export_hours` are sent as Update Log sends `retention_days`. After the security review, the four counts describing a site's security setup were dropped.
