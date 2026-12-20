# 0003: Temp-prefix tables, one atomic RENAME swap, old tables kept as the backup

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

S1 says nothing is half-written; S2 says back up first; S3 says roll back in one click. WP Migrate writes into temp tables too, but its backup is a separate export, and a failure can leave a site broken. R5 needs speed: copying tables to back them up doubles the work.

## Problem

How are incoming tables written, swapped in and backed up?

## Options considered

1. **Write straight into the live tables.** Fastest to build. A failure leaves a broken site; fails S1.
2. **Temp tables, then drop live and rename temp, one table at a time; back up by copying first.** Safe per table, not across tables; the copy doubles disk writes and time.
3. **Temp tables, then one multi-table `RENAME TABLE` that moves every live table to a backup prefix and every temp table to live in a single statement.**

## Decision

Option 3. Incoming tables are written as `{temp prefix}{table}` (a short prefix unique to the job), checked, given what the receiving site keeps (S4), then swapped with one `RENAME TABLE a TO backup_a, temp_a TO a, …`. The old tables are the backup. Rollback is the reverse rename. Backups are dropped as R6 says.

## Reasons

- MySQL and MariaDB perform a multi-table `RENAME TABLE` as one atomic operation: every table moves or none does, and it takes milliseconds whatever the size.
- The backup costs no time and no copy.
- Rollback is as fast and as safe as the swap.

## Trade-offs

- Disk needs room for the old and new tables at once until backups expire (checked in S6, shown in R6).
- A host with a table-count or name-length limit could refuse; prefixes are kept short and the Check step tries a rename of an empty test table first.
- MySQL 5.7 and MariaDB before 10.6 don't have crash-safe DDL: a server crash in the middle of the rename could leave it part-done. The job records the intended renames first, and on resume checks which names exist and finishes or reverses them.
- Tables referenced by views or foreign keys need care; the Check step lists them and they are handled table by table with a warning.

## Implications

- **Security:** temp tables are created from rebuilt definitions only (T5.2).
- **Performance:** no backup copy; the swap is near instant.
- **Operations:** old tables appear in database tools under the backup prefix until cleaned up; the plugin's screen shows them and their size.

## Consequences

`includes/db-write.php`, `includes/db-swap.php`, `includes/schema.php`; tests that kill the job before, during and after the swap.

## Revisit when

A supported database version stops guaranteeing atomic multi-table renames.
