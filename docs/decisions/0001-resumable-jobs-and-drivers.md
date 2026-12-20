# 0001: Resumable jobs driven by the screen, a background chain and WP-Cron

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

Shared hosting cuts requests off after 30 to 120 seconds, proxies like Cloudflare after 100. A migration of a large site takes many minutes. R1 needs chunked, adaptive, resumable steps; R3 needs migrations to carry on with the tab closed; P1 needs honest progress. WP Migrate only runs while its tab is open.

## Problem

How is a long migration split up, and what keeps it moving?

## Options considered

1. **The browser drives every chunk.** Simple, live progress. Stops when the tab closes; fails R3.
2. **WP-Cron only.** Runs without a tab. Only fires on page views (a Local site with no visitors never moves), often disabled, one run a minute at best: far too slow.
3. **A queue library such as Action Scheduler.** Proven. A dependency for one job type, still driven by WP-Cron and requests to itself, and its tables and admin screens come with it.
4. **Our own job table with several drivers.** Any driver can run the next chunk; a lease stops two running at once.

## Decision

Option 4. A job is a row with its steps and each step's cursor. A chunk works from the cursor until its time budget, saves the cursor and returns; every chunk is safe to repeat. Drivers: the open screen (fastest, live progress), a background chain (each chunk starts the next with a non-blocking signed request to its own site), WP-Cron every minute to restart a job whose lease has lapsed, and WP-CLI looping in one process. The time budget adapts from 5 towards 20 seconds, capped by both sites' limits and a 90-second end-to-end ceiling.

## Reasons

- Meets R1 and R3 on every host, with a slower but working fallback where requests to itself are blocked.
- One state machine for every action, all three interfaces (screen, background, WP-CLI) and both sites.
- The same pattern as Media Duplicate Manager's runs, already tested at scale.

## Trade-offs

- Every step must be written to be repeatable from a cursor, which is more work than a loop.
- A background chain is a request to itself that some hosts block; then WP-Cron's minute-by-minute restarts are slower.

## Implications

- **Security:** the background chain's requests carry a per-job token, compared with `hash_equals()`, valid only for that job's next chunk.
- **Performance:** chunks sized from the last chunk's time keep requests well inside limits without wasting time on tiny ones.
- **Operations:** no new dependency or table beyond the jobs table.

## Consequences

`includes/jobs.php`; the jobs table; resume tests that kill a chunk at every step and check the result is the same.

## Revisit when

WordPress core ships a background-processing API, or hosts commonly block both requests to themselves and WP-Cron.
