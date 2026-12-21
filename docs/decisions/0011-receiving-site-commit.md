# 0011: The receiving site commits from a journal under maintenance, after drift checks

- **Date:** 2026-12-20
- **Status:** Accepted (2026-12-20)
- **Deciders:** Hayden

## Context

S1, S3, X8, S1. Three reviews shaped this. The first found that a conductor-driven swap could be left half-done and that writes during a job were lost to the backup. The second found that a custom write freeze can't be enforced in WordPress, and that drift checks on every table would stop nearly every overwrite. The third found that one PHP request can't be relied on, that `.maintenance` only stops requests that start after it and blocks recovery for ten minutes after a crash, that WP-CLI ignores it, and that the commit lock name is shared across a whole MySQL server.

## Problem

How is the change to the receiving site made complete, safe and visible, with as little downtime as possible?

## Options considered

1. **Conductor-driven swap.** Half-done swaps when the conductor disappears.
2. **A custom write freeze.** Leaks through cron, WP-CLI and updaters; blocks the plugin's own requests.
3. **Lock the site for the whole job.** Minutes of downtime.
4. **Drift checks with the site open, then a journal-driven commit on the receiving site under WordPress's `.maintenance`, with a heartbeat, a quiet wait and must-use-plugin recovery.**

## Decision

Option 4.

- **Drift, site open:** overwrites compare each swapped table (volatile data excluded) with the Plan snapshot by new keys and newer dates and wait for the person if anything changed ("Commit anyway" records what it overwrites and doesn't ask again). Merges re-hash and re-classify in a chunked pass. Kept rows (B2) with new keys are copied again.
- **The commit** runs from the journal under `GET_LOCK` named for this database and prefix, on the plugin's own non-persistent connection, in time-budgeted requests that continue from the journal:
  1. intent recorded;
  2. `.maintenance` written with the plugin's marker (refused if a foreign one exists; only its own is deleted), its start time taken from a heartbeat file touched at every journal entry, so it ends about a minute after the commit stops rather than ten; the must-use plugin holds WP-CLI and cron runs that start meanwhile;
  3. up to 10 seconds' wait for requests already running against the database to finish;
  4. a last quick drift check (bounded: too many rows lifts maintenance and goes back to a drift pass);
  5. counters set on every swapped table, and a stop if a live row sits in a reserved ID block;
  6. the `RENAME` (2-second lock time-out, up to 5 tries);
  7. code folders swapped, media replacements moved;
  8. object cache flushed, OPcache invalidated, page caches purged (see Amendments);
  9. `.maintenance` removed.
- **Afterwards:** backup tables are scanned for rows newer than the last drift check, and new live tables for keys that weren't in the incoming or merged data; anything found is reported. After flushes the object cache again.
- **Recovery:** the must-use plugin checks the journal on every request and finishes or reverses an interrupted commit; it is required for jobs that commit.
- **The conductor** recognises the maintenance page of its own job's receiving site and polls every few seconds.
- **Fencing:** every request carries the lease generation; lower generations are refused.
- **Rollback:** the same procedure in reverse, showing first how many rows were written since.
- **Find and replace on its own** doesn't use this: it updates matched rows in place with compare-and-set, keeping old values for rollback.

## Reasons

- `.maintenance` is WordPress's own mechanism, applied before plugins load; the heartbeat keeps a failure's outage to about a minute.
- The journal, not one request, owns the outcome.
- Writes are never lost silently: they are waited for, merged in, or reported.

## Trade-offs

- Every visitor sees "briefly unavailable" for the seconds the commit takes (more for large media replacements); on multisite, the whole network.
- Drift by keys and dates can't see every change in an overwrite; the confirmation names what will be replaced, and the post-commit scans report what slipped through.
- Hosts where the web root can't be written (`.maintenance`) or `mu-plugins` can't be written can't commit; Check says so before anything runs.

## Implications

- **Security:** fencing and the per-database lock close races (T12).
- **Performance:** the window covers renames only. **Spike:** measured on SiteGround.
- **Operations:** the screen shows a commit in progress on both sites.

## Consequences

`includes/commit.php`, `drift.php`, `mu-plugin/compat.php`; tests that kill the commit at every stage, write orders during a job, run a long request across the commit, race two drivers, and leave a foreign `.maintenance` in place.

## Revisit when

WordPress gains a supported way to hold writes without blocking reads.

## Amendments

- **2026-12-21, approved by Hayden:** step 8 also purges page caches (the host and CDN purges After uses). [Spike 02](../spikes/02-maintenance-commit.md) found SiteGround's page cache serving the old front page during maintenance, and nothing purged it until After. The decision itself is unchanged.
