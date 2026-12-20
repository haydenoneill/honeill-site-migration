# 0004: Rows travel as JSON lines with binary values marked, never as SQL

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

T5.1 says the other site never sends SQL to run. Rows must arrive unchanged: binary columns, odd encodings and huge values included.

## Problem

What format do rows take between the sites?

## Options considered

1. **SQL `INSERT` statements.** Easy to produce. Running them is exactly what T5.1 forbids; parsing them back is slow.
2. **PHP `serialize()`.** Compact. Needs `unserialize()` on the receiving side, which T5.4 forbids.
3. **JSON lines: one array per row, with non-UTF-8 values as `{"b64": "…"}`.**
4. **A binary format such as MessagePack.** Smaller. Needs an extension or a library.

## Decision

Option 3. The column list is sent once per chunk; then one JSON array per row. Strings, numbers as strings, `null`; any value that isn't valid UTF-8 is base64 in `{"b64": …}`. The receiving site writes them with prepared multi-row `INSERT`s it builds itself.

## Reasons

- Nothing runnable crosses between sites.
- `json_decode` is fast and safe, and built in.
- Compression (ADR 0002) removes most of JSON's size overhead.

## Trade-offs

Slightly larger than a binary format before compression.

## Implications

- **Security:** T5.1, T5.4.
- **Performance:** prepared multi-row inserts sized to `max_allowed_packet`.
- **Operations:** none.

## Consequences

`includes/db-read.php`, `includes/db-write.php`; round-trip tests with binary, emoji, broken UTF-8 and very long values.

## Revisit when

Profiling shows encoding as the bottleneck for R5.
