# 0011: The receiving site commits in one request under maintenance, after drift checks

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

S1, S3, X8, RA1. The first review found that a conductor-driven swap could be left half-done, that writes during a job were lost to the backup, and that stale chunks could race. The second review found that a write-only "freeze" can't be enforced reliably in WordPress (cron, WP-CLI, reads that run updaters, the plugin's own requests), and that drift checks on every table would stop nearly every overwrite of a live site.

## Problem

How is the change to the receiving site made complete, safe and visible, without taking it down for long?

## Options considered

1. **Conductor-driven swap.** Half-done swaps when the conductor disappears.
2. **A custom write freeze for the commit.** Leaks through cron, WP-CLI and updaters; blocks the plugin's own requests; its flag can be swapped away with the options table.
3. **Lock the site for the whole job.** Minutes of downtime.
4. **Drift checks with the site open, then the commit in one PHP request on the receiving site under WordPress's own `.maintenance`.**

## Decision

Option 4.

- **Drift, site open:** overwrites compare each swapped table (volatile data excluded) with the Plan snapshot by new keys and newer dates, and wait for the person if anything changed ("Commit anyway" records what it overwrites and doesn't ask again). Merges re-hash and re-classify in a chunked pass. Kept rows (B2) with new keys are copied again.
- **The commit:** one request on the receiving site, under `GET_LOCK`, that records the intent, writes `.maintenance` (every request gets WordPress's standard "briefly unavailable" page; it expires by itself after 10 minutes), runs a last quick drift check, renames the tables (2-second lock time-out, 5 tries), swaps code folders and moves media replacements, flushes the object cache and OPcache, and removes `.maintenance`. New media is moved beforehand.
- **Afterwards:** backup tables are scanned for rows newer than the last drift check and any are reported.
- **Recovery:** the journal lets the next request (after maintenance expires, if it crashed) finish or reverse the commit under the same lock.
- **Fencing:** every request carries the lease generation; lower generations are refused.
- **Rollback:** the same procedure in reverse, showing first how many rows were written since.

## Reasons

- `.maintenance` is WordPress's own mechanism, applied before plugins load, and cleans up after itself.
- One request means one place that owns the outcome.
- Writes are never lost silently: they are either waited for, merged in, or reported.

## Trade-offs

- Every visitor sees "briefly unavailable" for the seconds the commit takes (more for large media replacements).
- Drift checks by keys and dates can't see every change in an overwrite; the confirmation still names what will be replaced, and the post-commit scan reports anything newer that slipped through.

## Implications

- **Security:** fencing and the lock close races (T12).
- **Performance:** the window covers renames only. **Spike:** measured on SiteGround.
- **Operations:** the screen shows a commit in progress on both sites.

## Consequences

`includes/commit.php`, `drift.php`; tests that kill the commit at every stage, write orders during a job, and race two drivers.

## Revisit when

WordPress gains a supported way to hold writes without blocking reads.
