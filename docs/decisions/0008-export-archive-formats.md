# 0008: Local-compatible ZIP by our own streaming writer, plus an encrypted .hsm archive

- **Date:** 2026-12-20
- **Status:** Accepted (2026-12-20)
- **Deciders:** Hayden

## Context

B9: drag-and-drop import into Local, whose documentation asks for a `wp-content` folder and a `.sql` file in a ZIP. T7.4 and T9.2: installer exports encrypted. R1: built across many requests. The review (20 Dec) found that PHP's deflate state can't be saved between requests, and that a resumed half-written entry corrupts an archive.

## Problem

What formats does an export use, and how is a large one written in chunks?

## Options considered

1. **`ZipArchive`.** Rewrites the whole archive on every close.
2. **tar.gz with `PharData`.** Local doesn't import it; `Phar` is disabled on some hosts.
3. **Our own streaming ZIP writer, and our own encrypted stream format.**

## Decision

Option 3.

- **ZIP:** `database.sql` (uncompressed) and `wp-content/` at the root, chosen extras, `honeill-site-migration.json`. Large files stored; others deflated in per-request segments ended with a full flush, the last block marked final only at the end. Local headers patched in place, no data descriptors. ZIP64 over 4 GB. Resume truncates to the last committed offset. Never encrypted.
- **`.hsm`:** libsodium secretstream chunks; key from the password with Argon2id (interactive limits, 64 MiB, in the header); the derived key kept between requests only encrypted with the salts-derived key, deleted at the end.
- **SQL:** `.sql` or `.sql.gz` (gzip members per segment).

## Reasons

- Linear writing; each byte written once.
- Tampering or a wrong password is caught before anything is written.

## Trade-offs

- A ZIP writer and reader to maintain, tested against `unzip`, macOS Archive Utility, Windows and Local.
- Encrypted exports can't go into Local.
- Argon2id needs the `sodium` extension.

## Implications

- **Security:** T7.4, T9.2, T9.7, T6.4.
- **Performance:** linear; compressed types stored.
- **Operations:** exports in the protected folder, downloaded through PHP.

## Consequences

`includes/zip.php`, `archive.php`; a 5 GB-plus ZIP64 Local import in milestone 1's spikes.

## Revisit when

`ZipArchive` gains true appending, or Local accepts other formats.
