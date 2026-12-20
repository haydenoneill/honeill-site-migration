# 0009: A generated single-file installer built from the plugin's own code

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

E4 needs a site installed on a server with no WordPress; E4a and T9 set its security: random name, password-encrypted archive, lock-out, refuses on an installed site, deletes itself, warns on plain HTTP, depends on nothing.

## Problem

How is the installer built and kept in step with the plugin?

## Options considered

1. **A separate installer maintained by hand.** Independent. Two copies of the SQL parser and find and replace that will drift apart.
2. **A build step that bundles the installer into the release.** One source. A build tool in a plugin that has none; a static file with no per-export secrets.
3. **Generated at export time from the plugin's own files: a small installer shell plus the classes it needs, copied into one PHP file with the export's random name and its Argon2id salt and settings.**

## Decision

Option 3. The installer is one file: the shell (screens, session lock, password attempts, self-delete) and the plugin's archive reader, SQL parser, find and replace and serialised parser, copied in when the export is made. It uses `mysqli` directly. It runs its steps in chunks from the browser, like the screen driver.

## Reasons

- One copy of the risky code (parsing SQL and serialised data), tested once.
- Each installer is unique to its export.
- No build tooling in the plugin.

## Trade-offs

- The classes it copies must not call WordPress functions; that boundary is enforced by a CI test that loads them without WordPress.
- The installer can't use WordPress's helpers (escaping, HTTP); it has its own small, tested set.

## Implications

- **Security:** T9.1–T9.7.
- **Performance:** same chunking as an import.
- **Operations:** the person uploads two files (installer and `.hsm`); the Help tab walks through it.

## Consequences

`includes/installer.php` and `installer/shell.php`; tests for every T9 state.

## Revisit when

Hosts commonly offer one-click WordPress installs that accept an archive.
