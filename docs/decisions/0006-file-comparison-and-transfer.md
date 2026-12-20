# 0006: Manifest tables, lazy hashing, staged files with final permissions, whole-folder swaps for code

- **Date:** 2026-12-20
- **Status:** Proposed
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

- Manifests in a table, walked with a saved sorted-name cursor; hashes only where sizes match, cached by path, size and modified time.
- Compare with keys folded to the receiving filesystem's behaviour (probed in Check); never delete a path that folds to an incoming one.
- Ranges hashed and checked; compressed types not deflated.
- Final permissions (the replaced file's, or `FS_CHMOD_FILE`/`FS_CHMOD_DIR`) set before moving into place.
- Staging on the same device as each part (checked by `stat()`), outside the web root where possible; inside `wp-content` otherwise, with runnable files suffixed `.hsmbak` until moved.
- Themes, plugins and must-use plugins: complete new folder built in staging, swapped with two renames, OPcache invalidated.
- Media and other files: journalled moves.
- Links followed only within the same part; media never accepts PHP-runnable or server-configuration files; starting ignore rules leave out host drop-ins and host must-use plugins.

## Reasons

- Only changed files are hashed or sent.
- No request sees a half-updated plugin; removed files really go.
- Nothing becomes unreadable or runnable by accident.

## Trade-offs

- Building a whole plugin folder copies its unchanged files locally (fast on the same disk).
- Media moves are recoverable rather than atomic.

## Implications

- **Security:** T6, T7 (amended T6.3, T7.4).
- **Performance:** the main reason R5 is reachable.
- **Operations:** the hash cache grows with the file count.

## Consequences

`includes/files.php`, `ignore.php`, `file-commit.php`; tests for permissions, folder swaps, case folding, links, refusals, ranges and recovery.

## Revisit when

Shared hosts commonly offer rsync.
