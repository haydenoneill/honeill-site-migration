# 0007: Three-way merge from per-side baselines

- **Date:** 2026-12-20
- **Status:** Accepted (2026-12-20)
- **Deciders:** Hayden

## Context

X1–X8. The review (20 Dec) found that one canonical cross-site hash is fragile (it depends on every address form matching), and that without a persistent identity map repeated merges duplicate content (ADR 0010).

## Problem

How does a merge know who changed what?

## Options considered

1. **Two-way compare.** Can't tell edits from deletions.
2. **Modified dates.** Missing for most data.
3. **Three-way with one canonical cross-site hash per row.** Fragile.
4. **Three-way with each site's own baseline, plus an ID map.**

## Decision

Option 4.

- Each site stores, per connection with merging on (the default), its own 8-byte `xxh3` hash of each row in the tables the registry knows (by identity, ADR 0010) and of each file, as it stood at the end of the last job in which that item was in step. Computed inline as rows are read and written.
- Baseline and ID-map rows are tagged with their job. The receiving site's journal is the authority: rows are kept while the job is committed and not rolled back; each handshake exchanges recent jobs' states, re-sends missing map rows, and passes rollbacks and "fresh start" marks to both sides; only jobs that never committed have their rows discarded. A rollback marks the connection's baselines as needing a fresh start, so the next merge treats everything that differs as a conflict.
- Changed on a side = differs from that side's own baseline.
- Unchanged / changed on one side (taken) / changed on both (conflict, unless a cross-site comparison with address forms replaced shows the same change) / new on both (clash, renumbered through the ID map) / deleted on one side (deleted, or a conflict if changed on the other).
- A row's baseline moves only when both sides hold the same content at the end of a job.
- Volatile data (`cron`, `rewrite_rules`, transients, sessions, Action Scheduler) is never merged.
- No baseline: everything that differs is a conflict, with "newer one" available for posts and comments.
- Rows changed on the receiving site during the job are re-classified before the commit (ADR 0011).

## Reasons

- Each side's own comparison doesn't depend on address forms.
- Cross-site guesses can only produce a conflict, never a silent overwrite.

## Trade-offs

- Baselines take roughly 30 bytes per row and file per connection with merging on.
- The first merge between two sites asks about more.

## Implications

- **Security:** conflicts shown escaped (T5.5).
- **Performance:** no separate hashing pass.
- **Operations:** baselines and the ID map removed with the connection.

## Consequences

`includes/merge.php`; fixtures for repeated merges in both directions, posts on both sides, ACF and page-builder references, menus, options and WooCommerce orders.

## Revisit when

WordPress core gains stable global content IDs.
