# 0001: Resumable jobs in tables, fenced leases, several drivers

- **Date:** 2026-12-20
- **Status:** Accepted (2026-12-20)
- **Deciders:** Hayden

## Context

Shared hosting cuts requests off after 30 to 120 seconds, proxies like Cloudflare after 100. A large migration takes many minutes. R1 needs chunked, adaptive, resumable steps; R3 needs migrations to carry on with the tab closed; P1 needs honest progress. The independent review (20 Dec) showed that a single job row can't hold large manifests, and that a plain lease lets a slow chunk act alongside its replacement.

## Problem

How is a long migration split up, where is its state kept, and what keeps it moving safely?

## Options considered

1. **The browser drives every chunk.** Simple. Stops when the tab closes; fails R3.
2. **WP-Cron only.** Needs page views, is often disabled or cached away; far too slow.
3. **A queue library such as Action Scheduler.** A dependency for one job type, still driven by WP-Cron and loopbacks.
4. **Our own job tables, several drivers, and a fenced lease.**

## Decision

Option 4.

- **State in tables:** `jobs`, `job_steps` (cursors), `manifest`, `journal`, `id_map`, `baselines`, `hashes`, `nonces`, `signin`, `pairing`. Nothing large is rewritten per chunk; comparisons are SQL joins.
- **Chunks** work from a saved cursor within a budget of time (5 → 20 s, capped at a third of the lower `max_execution_time` and 90 s end to end) and size (a quarter of the lower `memory_limit`, below the measured request-body limit), save the cursor and return. Every chunk is repeatable: upserts into keyed temp tables, an applied row offset stored in the same transaction for tables without a key (temp tables are always InnoDB), file writes by offset.
- **Fencing:** taking over a job increments a lease generation; cursor updates are conditional on it, and every exchange request carries it. The receiving site refuses lower generations.
- **Drivers:** the open screen; background (`fastcgi_finish_request()`/`litespeed_finish_request()` where available, otherwise a signed self-request through the exchange route); WP-Cron, scheduled only while a job exists, plus a lapsed-job check on the plugin's admin screens and every exchange request; WP-CLI.
- **Abandoned jobs** are cleaned up on the receiving site after 24 hours of inactivity, except jobs waiting for the person.
- **One job per site:** a site serves or receives one job at a time; the job row with a live lease is the lock.
- **Version skew:** protocol version in every envelope; automatic updates of WordPress, plugins and themes are held only while chunks or the commit run, and a version change since Plan makes the job plan again.

## Reasons

- Works on every host, with slower but working fallbacks.
- One state machine for screen, background and WP-CLI, on both sites.
- Fencing makes "two drivers at once" harmless rather than merely unlikely.

## Trade-offs

- Every step must be written to repeat from a cursor.
- More tables than a single job row.

## Implications

- **Security:** self-requests are signed with a site-local subkey (T3.5), not a bearer token.
- **Performance:** byte and time budgets keep requests inside limits without wasting time on tiny ones; joins instead of PHP loops over manifests.
- **Operations:** tables removed on uninstall; abandoned work cleaned up.

## Consequences

`includes/jobs.php`, `includes/drivers.php`; resume tests that kill a chunk at every step; fencing tests with two drivers racing.

## Revisit when

WordPress core ships a background-processing API.
