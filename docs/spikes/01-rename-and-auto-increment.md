# Spike: table rename and ID-block reservation under load

Issue #4. Tests [ADR 0003](../decisions/0003-database-temp-tables-and-atomic-swap.md) (temp tables and one `RENAME`) and [ADR 0010](../decisions/0010-cross-site-identity-and-id-map.md) (ID blocks reserved by raising `AUTO_INCREMENT`). Test plugin: `spikes/04-rename/` on the `spike/04-rename` branch (never merged).

**Status:** done (21 Dec 2026).

## Set-up

- **Tables:** each site got 12 `InnoDB` tables of 1,000 rows plus 12 temp copies, under the plugin's own prefix. They were dropped afterwards, and both sites were checked clean.
- **Rename:** one `RENAME TABLE` of 24 pairs, every live table to backup first, then every temp table to live. It was run with `SET SESSION lock_wait_timeout = 2` on the plugin's own `new wpdb` connection, and on MariaDB with `WAIT 2` as well.
- **ID block:** `ALTER TABLE … AUTO_INCREMENT = MAX(id) + 5001`, then one insert to check the next ID.
- **Held:** a second connection opened a transaction and read one row from one table, holding a shared metadata lock until it rolled back. While the rename or `ALTER` waited, the browser sent three reads of that table (at 0.3, 0.6 and 0.9 s) and one read of `options`, standing in for visitors.

## Hosts

| | SiteGround staging | Local | Workspace (reference) |
|---|---|---|---|
| Server | **MySQL 8.4.11** (Percona build `8.4.11-12`), not MariaDB | MySQL 8.4.0 | MariaDB 10.11.14 |
| Default `lock_wait_timeout` | 31,536,000 s (one year) | 31,536,000 s | 86,400 s (server default) |

The defaults show why the design sets its own time-out: left alone, a rename stuck behind a long query would wait indefinitely while every new query on that table queued behind it.

## Results

| | SiteGround | Local | MariaDB |
|---|---|---|---|
| 24-pair rename, nothing held (3 runs) | 0.079–0.085 s | 0.017–0.018 s | 0.011–0.015 s |
| ID-block `ALTER`, nothing held | 0.007 s, next ID = target | 0.002 s, next ID = target | 0.002 s, next ID = target (session and `WAIT 2`) |
| Rename with a table held | failed at 2.000 s, "Lock wait timeout exceeded", **every name unchanged** | failed at 2.002 s, names unchanged | failed at 2.001 s (session and `WAIT 2`), names unchanged |
| `ALTER` with a table held | failed at 2.001 s | failed at 2.004 s | failed at 2.002 s (session and `WAIT 2`) |
| Reads of the held table during the wait | waited until the time-out (1.09–1.68 s), then ran | finished by the time-out | 1.39–1.71 s, finished by the time-out |
| Read of another table during the wait | not delayed | not delayed in the database | — |
| Counter after a restart | can't restart | not restarted | **kept** (5004 after restart) |

- **The rename is all or nothing.** When it times out, no table has moved, so a failed try leaves the site exactly as it was. When it succeeds, the whole swap is one statement.
- **Visitors wait at most the time-out.** A pending rename or `ALTER` queues new reads of *that table* behind it, which is the risk the time-out exists for. They waited no longer than the 2 seconds, then ran normally. Other tables weren't affected.
- On Local, two of the reads queued in its small pool of PHP workers rather than in the database. They still finished by the time-out.
- **Counter after a restart:**
  - Tested on MariaDB 10.11 here: the raised counter survived a restart.
  - MySQL 8.0 and later keep the counter across restarts by design. This was not tested on SiteGround, which can't be restarted, or on Local, which wasn't.
  - The design already guards against MySQL 5.7, which can reset the counter on restart, by checking for live rows inside the block during the commit.

## What this means for the design

- **No change to the architecture or ADRs.** Both statements behave as ADR 0003 and ADR 0010 assume: fast when free, a clean failure at 2 seconds when blocked, and nothing half-done.
- **SiteGround is MySQL 8.4**, so the session `lock_wait_timeout` is the path that matters there. `WAIT 2` is still needed only for MariaDB hosts, where it behaves the same.
- **For implementation:** each blocked try can hold up reads of that one table for up to 2 seconds, and there are up to 5 tries. Leave a short pause between tries (a second or two) so queued visitors get through before the next attempt. This matters most for the ID-block `ALTER`, which runs after Confirm while the site is still open to visitors.
