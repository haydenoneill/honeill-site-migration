# 0006: Manifest tables, lazy hashing, staged files with final permissions, whole-folder swaps for code

- **Date:** 2026-12-20
- **Status:** Accepted (2026-12-20)
- **Deciders:** Hayden

## Context

M0, M8, M9, R5, S1. The review (20 Dec) found: owner-only staging permissions would be carried into the live site (403s); swapping code file by file leaves plugins half old, half new and keeps removed files; renames across devices silently become copies; case and Unicode differences on macOS can delete files; links and `.htaccess`/`.user.ini` in media are risks; hashing everything up front slows R5.

## Problem

How are files compared, sent and put in place safely and quickly?

## Options considered

1. **Send everything.** Too slow.
2. **Size and modified time only.** Unreliable across hosts.
3. **Size, then hash only where sizes match; staged files with final permissions; whole-folder swaps for code; journalled moves for media.**
4. **rsync.** Needs SSH.

## Decision

Option 3.

- Manifests on both sides in a table, walked with a saved sorted-name cursor. Ignore rules apply on both sides: a path ignored on either side is never sent, replaced or deleted.
- A file's check is SHA-256 over the SHA-256 of each 1 MiB block, computed only where sizes match, cached by path, size and modified time; the sender computes it as it reads and the receiver as it writes. The sender re-checks size and modified time after the last range.
- Compare with keys folded to the receiving filesystem's behaviour (probed in Check); never delete a path that folds to an incoming one.
- Compressed types not deflated.
- Final permissions (the replaced file's, or `FS_CHMOD_FILE`/`FS_CHMOD_DIR`) set before moving into place.
- Staging on the same device as each part (checked by `stat()`), outside the web root where possible, otherwise inside `wp-content` with T7.1's protections; incoming `.htaccess` files staged under a temporary name.
- Themes, plugins and must-use plugins: the new folder built in staging from transferred files, the receiving folder's unchanged files and its ignored paths (`.git/`, `node_modules/`, caches, carried over untouched); swapped with two renames inside the commit's maintenance window; OPcache invalidated.
- This plugin's folder, its must-use plugin and its storage folder are never touched, on either site.
- Media and other files: journalled moves.
- Links followed only within the same part; media never accepts PHP-runnable or server-configuration files; starting ignore rules leave out host drop-ins and host must-use plugins.

## Reasons

- Only changed files are hashed or sent.
- No new request sees a half-updated plugin (a request already running at the rename may still load new files); removed files really go; a developer's `.git/` and build folders survive.
- Nothing becomes unreadable or runnable by accident.

## Trade-offs

- Building a whole plugin folder copies its unchanged files locally (fast on the same disk).
- Media moves are recoverable rather than atomic.

## Implications

- **Security:** T6, T7.
- **Performance:** the main reason R5 is reachable.
- **Operations:** the hash cache grows with the file count.

## Consequences

`includes/files.php`, `ignore.php`, `file-commit.php`; tests for permissions, folder swaps, case folding, links, refusals, ranges and recovery.

## Revisit when

Shared hosts commonly offer rsync.

## Amendments

- **2026-12-21, approved by Hayden:** linked code folders. [Spike 06](../spikes/06-zip64-into-local.md) found that a theme linked to its Git checkout (Hayden's own Local setup) was skipped by "links followed only within the same part", so an export or push from such a site left the theme out, and a pull into it would have swapped the link for a plain folder. Now, when sending or exporting, a theme, plugin or must-use plugin folder that is itself a link is read from its target (after checks that it is a real theme or plugin and isn't the WordPress root, `wp-config.php` or the plugin's storage), with ignore rules applied. When receiving, such a folder is never swapped or written through: it is left alone and listed. Everything else about links is unchanged.
