# 0004: Rows travel as raw bytes in JSON lines, written idempotently, never as SQL

- **Date:** 2026-12-20
- **Status:** Accepted (2026-12-20)
- **Deciders:** Hayden

## Context

T5.1: the other site never sends SQL to run. Rows must arrive unchanged. The review (20 Dec) found that reading through WordPress's `utf8mb4` connection double-encodes old `latin1` tables holding UTF-8, that `$wpdb->query()` refuses or strips bytes invalid for a column, and that a retried chunk must not fail or duplicate.

## Problem

In what form do rows travel and how are they written?

## Options considered

1. **SQL `INSERT` statements.** Forbidden by T5.1.
2. **PHP `serialize()`.** Needs `unserialize()` (T5.4).
3. **JSON lines of raw bytes, base64 where not UTF-8, written with prepared binary-safe statements as upserts.**
4. **MessagePack.** Needs an extension.

## Decision

Option 3.

- Read and written on the plugin's own connection, made with WordPress's own connection code (`new wpdb(…)` from the `DB_*` constants, `p:` stripped), then `SET NAMES binary` and the explicit `sql_mode` `STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,NO_AUTO_VALUE_ON_ZERO` (shared with the installer). Values are the stored bytes both ways and WordPress's connection is untouched; declared charsets travel with the definition. Opened only in requests that move rows or commit, closed at the end of the chunk. Spike: byte round trips for `latin1` tables holding UTF-8.
- MySQL `JSON` columns are written with `CONVERT(? USING utf8mb4)` and compared as JSON (MySQL refuses binary-charset values for them and normalises them).
- Keyset cursors are compared in the key column's own collation, so the comparison matches `ORDER BY` and uses the index.
- One JSON array per row; values that aren't valid UTF-8 as `{"b64": "…"}`.
- Generated columns left out; `BIT` and floating-point types read as exact text or binary.
- Written with prepared statements as `INSERT … ON DUPLICATE KEY UPDATE`; an affected-rows count of 2 outside a retry means a unique-key collision and stops the job naming the row. Tables without a unique key record the applied row offset in the same transaction.
- Each chunk carries a row count, checked before it is acknowledged (Poly1305 already proves the bytes).
- Values above the chunk's size budget go in pieces, appended with `… WHERE pk = ? AND LENGTH(col) = :offset` so a repeated piece does nothing.

## Reasons

- Nothing runnable crosses between sites.
- Bytes in, bytes out: no charset conversion anywhere.
- Retries are harmless.

## Trade-offs

- A second database connection per request, and its own error handling and logging.
- JSON is larger than binary before compression.

## Implications

- **Security:** T5.1, T5.4.
- **Performance:** multi-row upserts sized to `max_allowed_packet`.
- **Operations:** none.

## Consequences

`includes/db-read.php`, `db-write.php`; round-trip tests with binary, emoji, `latin1` tables holding UTF-8, broken UTF-8, very long values, generated columns, `BIT` and retries.

## Revisit when

Profiling shows encoding as the bottleneck for R5.
