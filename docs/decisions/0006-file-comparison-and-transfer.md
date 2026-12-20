# 0006: File manifests with a hash cache, ranged transfer to staging, journalled swap

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

M0 and M9 need "only what changed" by size then hash; M8 needs gitignore-style rules; R5 needs speed on heavy media libraries; S1 needs nothing half-written.

## Problem

How are files compared, sent and put in place?

## Options considered

1. **Send everything every time.** Simplest. Far too slow for R5.
2. **Compare by size and modified time only.** Fast. Modified times differ between hosts after copies, so unchanged files get sent; changed files of the same size can be missed.
3. **Size, then SHA-256 where sizes match, with hashes cached by path, size and modified time.**
4. **rsync.** Fast and proven. Needs shell access and SSH, which shared hosting rarely has.

## Decision

Option 3. Each site lists path, size, modified time and hash, reusing cached hashes unless size or modified time changed. Small files go many to a request; large ones in adaptive ranges (from 2 MB), each range checked, so transfers resume. Files land in a staging folder on the same disk, then move into place by rename, with each move recorded in a journal so a stopped job can finish or undo it. Ignore rules use the plugin's own gitignore-syntax matcher.

## Reasons

- After the first run, only new and changed files are hashed or sent.
- Renames on the same disk are instant and make the swap short.
- Works on any host with PHP; nothing to install.

## Trade-offs

- The first run hashes everything once.
- Moving many files is not one atomic operation like the database rename; the journal makes it recoverable instead.

## Implications

- **Security:** T6.1–T6.4, T7.
- **Performance:** the main reason R5 is reachable: unchanged media is never sent.
- **Operations:** the hash cache table grows with the number of files (about 150 bytes each).

## Consequences

`includes/files.php`, `includes/ignore.php`, `includes/file-swap.php`, the hashes table; tests for ranges, resume, ignore syntax and swap recovery.

## Revisit when

Shared hosts commonly offer rsync, or profiling shows hashing as the bottleneck.
