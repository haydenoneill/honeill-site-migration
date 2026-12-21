# Spike 06: a 5 GB+ export into Local (issue #10)

**Question:** can the streaming ZIP writer (ADR 0008) produce an archive over 4 GiB, in short resumable steps, that ordinary tools open and that Local imports by drag and drop?

**Answer:** yes, with one design gap found and fixed (linked code folders, below).

## What was run

- A prototype of the writer: local headers patched in place, no data descriptors, ZIP64 extra fields where needed, deflate per segment with a full flush (finish only on the last), the CRC carried between requests, and resume by truncating the archive and the central-directory side file to their committed lengths.
- Database dump in batches of 200 rows; the item list in its own file, read line by line.

## Results

| Check | Result |
|---|---|
| Container test (45,520 entries, 5.04 GB, one interrupt) | `unzip -t` and Python `testzip` pass; 3,000 files match by MD5; all 12 tables' checksums match after import |
| Resume stress (0.05 s steps, three interrupts) | valid archive |
| Memory at a 256 MB limit | peak 84 MB |
| Local, generated 8 GB site (67,350 posts, 24,586 images) | 79,178 entries, 8,717,347,589 bytes, 13 steps, 194 s, one interrupt at 5.1 GB |
| `unzip -tq` on macOS | no errors |
| Archive Utility | unpacked all 79,178 files |
| Dragged into Local | imported; posts, media, thumbnails, feed and sitemap all correct |
| Windows Explorer | not tested |

## Findings

1. **Linked code folders.** The front end came back blank: the site's theme folder is a link to its Git checkout, and the writer skipped links, so the theme wasn't in the archive. Fixed in the design (architecture "Linked code folders", ADR 0006 amendment, threat model T6.5, requirements decision 18): a theme, plugin or must-use plugin folder that is a link is exported from its target after checks, and a receiving site never replaces one. Re-run with the fix: the linked theme was followed (82,241 entries, 8,756,352,994 bytes, 15 steps, 217 s, one interrupt, no failures), and after importing into Local the home page renders with the theme.
2. **Local and PHP 8.2 on macOS.** Local's default PHP 8.2 loads Imagick, and macOS stops a forked PHP worker that has used it ("fork() … Crashing instead"), so every request returned 502. PHP 8.4 in Local works. This is Local's setup, not the archive; the plugin's help should mention it.
3. Batching the dump and keeping the item list out of the job state were needed to stay under a 256 MB memory limit.
