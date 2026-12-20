# 0004: Rows travel as raw bytes in JSON lines, written idempotently, never as SQL

- **Date:** 2026-12-20
- **Status:** Proposed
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

- Read with `character_set_results = binary`, so values are the stored bytes; declared charsets travel with the definition.
- One JSON array per row; values that aren't valid UTF-8 as `{"b64": "…"}`.
- Generated columns left out; `BIT` and floating-point types read as exact text or binary.
- Written with prepared statements on `$wpdb->dbh` (`mysqli`) as `INSERT … ON DUPLICATE KEY UPDATE`; tables without a unique key de-duplicated by an applied-chunk number in the same transaction.
- Each chunk carries a row count and a hash of its bytes, checked before it is acknowledged.
- Values above the chunk's size budget go in pieces and are appended with `CONCAT`.

## Reasons

- Nothing runnable crosses between sites.
- Bytes in, bytes out: no charset conversion anywhere.
- Retries are harmless.

## Trade-offs

- Bypassing `$wpdb->query()` means the plugin handles its own errors and logging for these writes.
- JSON is larger than binary before compression.

## Implications

- **Security:** T5.1, T5.4.
- **Performance:** multi-row upserts sized to `max_allowed_packet`.
- **Operations:** none.

## Consequences

`includes/db-read.php`, `db-write.php`; round-trip tests with binary, emoji, `latin1` tables holding UTF-8, broken UTF-8, very long values, generated columns, `BIT` and retries.

## Revisit when

Profiling shows encoding as the bottleneck for R5.
