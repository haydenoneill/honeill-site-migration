# 0003: Temp tables, one atomic RENAME with a lock timeout, old tables as the backup

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

S1 nothing half-written, S2 backup first, S3 rollback, R5 speed. The review (20 Dec) found that a `RENAME` waits indefinitely for metadata locks (MySQL's `lock_wait_timeout` defaults to a year) and queues every query behind it; that foreign keys need care; and that writes made between Plan and the swap would be lost.

## Problem

How are incoming tables written, swapped in safely on a busy site, and backed up?

## Options considered

1. **Write straight into live tables.** A failure leaves a broken site.
2. **Temp tables, swap table by table, copy to back up.** Not atomic across tables; the copy doubles the work.
3. **Temp tables, then one multi-table `RENAME TABLE` moving every live table to a backup prefix and every temp table to live, with a short lock timeout, run by the receiving site.**

## Decision

Option 3.

- Temp tables `hsmt{job}_…` and backups `hsmb{job}_…`, never starting with the site's prefix and excluded from every table list; foreign-key constraint names a job suffix (earlier suffixes stripped); tables referencing a swapped table join the job.
- The receiving site runs the commit from its journal under maintenance (ADR 0011): it records the intended renames, sets `lock_wait_timeout = 2` (MariaDB: `WAIT 2`), and runs one `RENAME`, live tables to backup first, then temp to live, in up to 5 tries with back-off, then reports "tables busy" with nothing changed. The same time-out applies to the `ALTER` that reserves ID blocks (ADR 0010).
- `wp_cache_flush()` straight after, in the same request.
- Drift since Plan is checked first (ADR 0011).
- Temp tables are InnoDB whatever the source engine. For every swapped table, `AUTO_INCREMENT` is set during the commit to the larger of the temp table's and the live table's counters, so order numbers never go backwards or reuse an ID.
- Old tables are the backup; rollback is the reverse rename. Retention: at most 2 backups per site, each up to 7 days (proposed R6 amendment).

## Reasons

- MySQL and MariaDB perform a multi-table `RENAME` as one operation: every table moves or none does.
- The short lock timeout means a busy table delays the commit, never takes the site down.
- The backup costs no time.

## Trade-offs

- Disk holds old and new tables until backups expire (shown on the plan).
- MySQL 5.7 and MariaDB before 10.6 lack crash-safe DDL; the recorded intent lets the receiving site finish or reverse a part-done rename.
- Triggers stay on the renamed backup tables and aren't recreated; Check warns.

## Implications

- **Security:** temp tables only from rebuilt definitions (T5.2).
- **Performance:** no copy; the rename is near instant once locks are free.
- **Operations:** backup tables visible in database tools; listed with sizes on the plugin's screen.

## Consequences

`includes/db-write.php`, `commit.php`, `schema.php`; tests with a long transaction holding a table, crashes before, during and after the rename, and foreign keys.

## Revisit when

A supported database version stops guaranteeing atomic multi-table renames.
