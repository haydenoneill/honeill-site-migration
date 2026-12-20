# 0011: The receiving site owns the commit; freeze and drift checks; fenced requests

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

S1, S3, X8. The review (20 Dec) found three critical problems: the conductor drove the swap, so a sleeping laptop or a regenerated key could leave the receiving site half-written; anything written to the receiving site between Plan and swap was silently lost to the backup; and a stale chunk could act alongside its replacement.

## Problem

Who finishes a commit, and how are writes made during a job protected?

## Options considered

1. **Conductor-driven swap (as first drafted).** Fails all three.
2. **Receiving site owns the commit; drift detection; an optional freeze; fenced requests.**
3. **Lock the receiving site for the whole job.** Safe but takes live sites down for minutes.

## Decision

Option 2.

- **Commit as one handover:** the conductor sends a signed `commit`; the receiving site records the intent (renames and moves), then runs it with its own drivers (self-request, its WP-Cron, and a recovery check early in every admin and exchange request) until it is finished or undone. Losing the connection, regenerating the key or the conductor disappearing can stop transfers, never a commit in progress.
- **Drift detection:** before committing, each swapped table is compared with the Plan snapshot (`MAX(pk)`, counts, newest dates). Overwrites with drift stop and show it ("Commit anyway" or "Cancel"); merges re-classify the drift.
- **Freeze:** from the final drift check to the end of the commit, visitor writes (form posts, REST and AJAX writes, logins, checkout) get `503` with `Retry-After`; reads continue. Proposed default: on for `production` sites. Also used by rollback and by find and replace on its own.
- **Fencing:** every request carries the job's lease generation; the receiving site refuses lower generations, so `commit`, `rollback` and writes can't come from a stale chunk.
- **After** runs on the receiving site in a request with all plugins loaded.

## Reasons

- The site that is changed is the one that guarantees it ends whole.
- New orders and edits are never lost silently.
- The freeze lasts seconds, not the whole job.

## Trade-offs

- Visitors may see a short "briefly unavailable" during the commit on production sites.
- Drift detection is per table; it can't see every kind of change (for example an option edited without a date), so overwrites still name what they will replace.

## Implications

- **Security:** fencing closes races; commits continue even after key regeneration (amended T1.4).
- **Performance:** the freeze covers only the rename and file moves.
- **Operations:** the receiving site needs its own driver; the screen shows a commit in progress on both sites.

## Consequences

`includes/commit.php`, `freeze.php`; tests that kill the conductor mid-commit, regenerate the key mid-commit, write orders during a job, and race two drivers.

## Revisit when

Hosts commonly allow long-running background processes.
