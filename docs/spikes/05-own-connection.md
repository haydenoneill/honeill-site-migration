# Spike: own database connection, exact bytes and collation-aware paging

Issue #8. Tests [ADR 0004](../decisions/0004-row-transfer-format.md) (rows as raw bytes, written with prepared binary-safe statements) and the database section of the architecture (own connection, `JSON` columns, keyset paging). Test plugin: `spikes/08-own-connection/` on the `spike/08-own-connection` branch (never merged).

**Status:** done (21 Dec 2026).

## Set-up

- **Connection:** opened as the design says, with `new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST)` (a `p:` prefix stripped), then `SET NAMES binary` and `sql_mode` `STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,NO_AUTO_VALUE_ON_ZERO`.
- **Writes:** rows were written with prepared statements on that connection's own `mysqli` handle, every value bound as raw bytes.
- **Tables:** each site got its own test tables, dropped afterwards; both sites were checked clean.
- **Hosts:**
  - SiteGround staging: MySQL 8.4.11, connecting by host name;
  - Local: MySQL 8.4.0, `localhost` over its socket;
  - the workspace: MariaDB 10.11, also used to try every `DB_HOST` form.

## Results

### The connection

| | SiteGround | Local | MariaDB |
|---|---|---|---|
| Connects, client/connection/results all `binary` | yes | yes | yes |
| `sql_mode` exactly as set | yes | yes | yes |
| WordPress's own connection left unchanged | yes | yes | yes |

`DB_HOST` forms tried in the workspace: `localhost:/path/to/mysqld.sock` (socket), `127.0.0.1:3306` (TCP with port), `127.0.0.1` and `p:localhost` all connected through `new wpdb` and took `SET NAMES binary`.

### Exact bytes (copy from one table to another on the own connection)

The test rows held, in one table:
- UTF-8 text stored in a `latin1` column, as on older WordPress sites;
- `utf8mb4` text with emoji;
- a `BLOB` of random bytes including `00`, `FF`, quotes and backslashes;
- the bytes `80 81 8D 8F 90 9D A0 FF` in `latin1`;
- `'0000-00-00 00:00:00'` and `'0000-00-00'` dates, and a `NULL`.

| | SiteGround | Local | MariaDB |
|---|---|---|---|
| Copy byte-identical (`HEX()` of every column) | yes | yes | yes |
| Values read equal the original bytes | yes | yes | yes |
| Zero dates kept | yes | yes | yes |

**Why the plugin needs its own connection:** the same `latin1` row read through WordPress's normal connection came back double-encoded (`é` as `C3 83 C2 A9`). Through the plugin's own connection it came back as the original bytes (`C3 A9`).

**Found: hex literals change meaning on MySQL.** In the first version of the test, values were written as hex literals (`X'31'`) instead of bound parameters.
- MariaDB treated them as strings; MySQL 8.4 treated them as numbers in a numeric column, so `X'31'` (the text "1") was stored as 49.
- The design never uses literals; ADR 0004 already specifies prepared statements, which gave exact results everywhere.
- **Implementation rule:** never build row values as hex literals; always bind them.

### `JSON` columns

| | SiteGround | Local | MariaDB |
|---|---|---|---|
| `JSON` is a real type | yes | yes | no (alias for `LONGTEXT`) |
| Binary value bound without `CONVERT` | **refused**: "Cannot create a JSON value from a string with CHARACTER SET 'binary'" | refused, same error | accepted |
| Bound with `CONVERT(? USING utf8mb4)` | accepted | accepted | accepted |
| Stored bytes equal the original | no (normalised) | no (normalised) | yes |
| Equal to the original compared as JSON (`JSON_CONTAINS` both ways) | yes | yes | yes |

This is exactly the exception the architecture describes: `JSON` columns are written with `CONVERT(? USING utf8mb4)` and compared as JSON, not as bytes.

### Keyset paging on text keys

The key table held 325 `VARCHAR` primary keys: mixed case, accents (`Éclair`, `zèbre`, `über`, `Ångström`, `Straße`), emoji, punctuation and number-like strings. It was paged 7 rows at a time with the cursor bound as a parameter.

| Collation | Designed form: `k > CONVERT(? USING utf8mb4) COLLATE …` | `EXPLAIN` | Plain `k > ?` |
|---|---|---|---|
| `utf8mb4_unicode_520_ci` (SiteGround, Local, MariaDB) | 325 rows, each once | `range` on `PRIMARY`, `Using index` | 325 rows, each once |
| `utf8mb4_0900_ai_ci` (SiteGround, Local) | 325 rows, each once | `range` on `PRIMARY`, `Using index` | 325 rows, each once |
| `utf8mb4_uca1400_ai_ci` (MariaDB) | 325 rows, each once | `range` on `PRIMARY`, `Using index` | 325 rows, each once |

- The designed comparison returned every row exactly once in every collation and used the primary key's index.
- The plain comparison happened to work too on these servers. The design keeps the explicit `CONVERT … COLLATE`, because it states the collation instead of relying on each server's coercion rules.

## What this means for the design

- **No change to the architecture or ADRs.** The own connection, exact bytes, zero dates, the `JSON` exception and collation-aware keyset paging all behave as designed on SiteGround, Local and MariaDB.
- **For implementation:**
  - Bind every row value through prepared statements (ADR 0004), never as hex or other literals.
  - Wrap `JSON` columns in `CONVERT(? USING utf8mb4)` on MySQL.
  - Reach the connection's `mysqli` handle through `wpdb` for the prepared statements.
