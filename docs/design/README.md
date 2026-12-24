# Design (lifecycle stage 5)

**Status: decisions made; ready for sign-off after the prototype check.** Written on 24 December 2026 from the signed-off [requirements](../requirements.md), [threat model](../threat-model.md), [architecture](../architecture.md) and the [spike results](../spikes/). The only change to those documents is requirements R7a (decision 19, below).

| Document | Covers |
|---|---|
| [Information architecture and user journeys](ia-and-journeys.md) | Where the plugin sits in wp-admin, the tab bar, which screen serves each requirement, first run, and 12 journeys with their failure branches |
| [Connections, migrate, progress and result](connect-migrate-progress.md) | Pairing and connections, setting up a push or pull, checks, plan and confirm, progress, the result and rollback |
| [Export, import and other screens](export-import-and-other-screens.md) | Export, import, the blank-server installer, find and replace, merge conflicts, history, profiles, settings, Diagnostics, Help and the first-run checklist |
| [Feature counts and accessibility](feature-counts-and-accessibility.md) | The usage-statistics feature counts and privacy wording, and the accessibility (WCAG 2.2 AA) and small-screen rules for every screen |

## Decided (24 December 2026)

Tools → Honeill Site Migration plus an admin-bar shortcut; media on a pull defaults to only changed files; export and history retention are settings (7 and 90 days by default); the "migration running" notice shows on both sites to administrators only; pairing uses a "Check now" button; server-folder imports go to a protected folder with a random suffix; "Email me when it ends" goes to whoever started the job. Feature counts follow the other plugins' pattern with this plugin's own counts: a 30-day window, a coarse size band, and the retention settings reported the way Update Log reports its own; the NVDA pass runs every release.

Also decided, 24 December 2026:
- **Cloudflare skip rule (R7a):** the fixed path plus the `x-hsm-ts` header, as spike 04 proved. It works for Local and changing home addresses, and every request on the path is still signature-checked before anything runs (T3.1). Requirements R7a was amended to match (decision 19).
- **"Copy for support"** masks connection addresses by default.
- **Merge "answer all with the newer one":** posts and comments only when there's no baseline; everything when there is one.
- **WP-CLI merges with unanswered conflicts** stop with a list, exit non-zero and point to `--conflicts=`.
- **The installer** comes only with encrypted `.hsm` exports (T9.2).

An independent review of the first draft found 13 control gaps and a set of inconsistencies between the documents; all were fixed in this version, followed by a consistency pass across all five files.

## Open questions

None.
