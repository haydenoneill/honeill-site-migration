# 0009: A generated single-file installer built from the plugin's own code

- **Date:** 2026-12-20
- **Status:** Accepted (2026-12-20)
- **Deciders:** Hayden

## Context

E4, E4a, T9. The review (20 Dec) found gaps: nothing checks `sodium` on the blank server; `wp-config.php` generation wasn't designed; raw `mysqli` lacks WordPress's `sql_mode` clean-up; secrets between chunks could land in shared session files; a predictable archive name allows offline password guessing.

## Problem

How is the installer built, kept in step with the plugin, and kept safe on a public server?

## Options considered

1. **A hand-maintained installer.** Duplicates the risky parsing code.
2. **A build step.** Tooling the plugin doesn't have; no per-export secrets.
3. **Generated per export from the plugin's own classes.**

## Decision

Option 3.

- One PHP file: a shell (screens, password attempts and lock-out, session lock, self-delete) plus the archive reader, SQL parser, find and replace and serialised walker, copied in at export time.
- Random names for the installer and the archive; password strength enforced at export (or a generated passphrase).
- Checks `sodium` first, with what to ask the host for.
- Writes `wp-config.php` with the new database details and fresh salts.
- `mysqli` with the same explicit `sql_mode` as the plugin's own connection (ADR 0004).
- Secrets between chunks in a `0600` file encrypted with a key held only in the browser's cookie.
- Runs in chunks from the browser; deletes itself, the archive and its files, and checks.

## Reasons

- One copy of the risky code.
- Each installer unique to its export.

## Trade-offs

- Copied classes must not call WordPress functions; a CI test loads them without WordPress.
- Its own small helpers for escaping and output.

## Implications

- **Security:** T9.
- **Performance:** same chunking as an import.
- **Operations:** two files to upload; the Help tab walks through it.

## Consequences

`includes/installer.php`, `installer/shell.php`; tests for every T9 state.

## Revisit when

Hosts commonly offer one-click installs from an archive.
