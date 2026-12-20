# 0008: Local-compatible ZIP written by our own streaming writer, plus an encrypted archive

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

B9 needs an export that imports into Local by drag and drop: Local needs a `wp-content` folder and an uncompressed `.sql` file at the root of a ZIP. T7.4 and T9.2 need exports used with the installer to be encrypted. Exports must be built in chunks across many requests (R1).

## Problem

What formats does an export use, and how is a large one written in chunks?

## Options considered

1. **`ZipArchive` for everything.** Built in. Rewrites the whole archive each time it is closed, so building a multi-gigabyte archive across hundreds of requests copies it hundreds of times. Its AES encryption isn't available everywhere and Local can't open encrypted ZIPs.
2. **tar.gz with `PharData`.** Built in. Local doesn't import it, and `Phar` is disabled on some hosts.
3. **Our own streaming ZIP writer for the Local-compatible export, and our own encrypted stream format for installer exports.**

## Decision

Option 3.

- **ZIP:** `database.sql`, `wp-content/`, chosen root and core files, and `honeill-site-migration.json` (what's inside, versions, addresses). Written by appending entries (deflate or stored) chunk by chunk, keeping the central directory in a side file and writing it at the end; ZIP64 for over 4 GB. Read back by the plugin's own reader for imports.
- **Encrypted archive (`.hsm`):** the same contents as a stream of encrypted, authenticated chunks (libsodium secretstream), with the key from the export password via Argon2id. Used with the installer, and whenever the person wants an encrypted export.
- **SQL:** `.sql` or `.sql.gz`.

## Reasons

- Appending is linear: each byte is written once.
- The ZIP layout is the one Local is documented to accept.
- The encrypted format is authenticated chunk by chunk, so tampering or the wrong password is caught before anything is written (T9.7).

## Trade-offs

- A ZIP writer and reader to maintain, with ZIP64. Tested against `unzip`, macOS Archive Utility, Windows and Local itself.
- An encrypted export can't be dragged into Local; the screen says so.
- Argon2id needs the `sodium` extension (`sodium_compat` doesn't provide it); the Check step names it.

## Implications

- **Security:** T7.4, T9.2, T9.7; archive paths checked on import (T6.4).
- **Performance:** linear writing and reading; deflate level chosen for speed.
- **Operations:** exports stored in the protected folder (T7.1) and downloaded through PHP (T7.3).

## Consequences

`includes/zip.php`, `includes/archive.php`; an import test in Local before milestone 7 closes.

## Revisit when

`ZipArchive` gains true appending, or Local accepts other formats.
