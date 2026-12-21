# Benchmarks

Performance results for R5 ("a full pull of a large site takes under half of WP Migrate's time"). Spike #9 recorded the first ones on 21 Dec 2026. Test code: `spikes/09-r5/` on the `spike/09-r5` branch (never merged; the test key was built into the zip and never committed).

## The test site (R5)

Size agreed with Hayden: **about 8 GB**, split as about 1 GB of database and 7 GB of media, like his largest real sites. It was generated on SiteGround staging (MySQL 8.4, PHP 8.4 under Apache) and removed again afterwards. Deleting the rows didn't give the space back: InnoDB kept it, so the staging database stood at about 1,351 MB against SiteGround's 1,000 MB limit until Hayden ran `OPTIMIZE TABLE` on the posts and postmeta tables on 21 December 2026, after SiteGround's warning. The space was reclaimed then. Future runs follow the clean-up in the [spike runbook](spikes/README.md).

| | |
|---|---|
| Posts | 66,350, each about 12 KB of block content with links, plus 13 meta rows (text, serialised arrays, UTF-8 and emoji) |
| Images | 23,859 attachments, each a real 1600×1067 JPEG with its 300×200 and 150×150 sizes and full attachment metadata |
| Files | 71,599, 7.2 GB |
| Tables and rows | 26 tables, 1,026,737 rows |
| Generation time | about 3 minutes (database) and about 2 minutes (media), in 20-second steps |

## Baseline: WP Migrate

Hayden's reported experience, not a timed run here:

- a WP Migrate pull of a site of about 8 GB takes **about 25 minutes** (21 Dec 2026);
- R5's original wording quotes about 45 minutes for "a large database and heavy media library".

A measured WP Migrate run on this test site needs a WP Migrate Pro licence (pull is a Pro feature) and wasn't done. If one is run later, its time and setup replace this section.

## Prototype pull

A minimal prototype of the design's transfer path pulled the whole test site from staging to Local (macOS, Local with PHP-FPM, Hayden's home connection):

- **Signing and encryption:** every request was HMAC-signed with a replay nonce, and every response was encrypted with XChaCha20-Poly1305.
- **Rows:** read on the plugin's own `SET NAMES binary` connection, paged by primary key (`OFFSET` for composite keys), sent as JSON lines (base64 only where not UTF-8) and deflated. On Local they were written into temp tables with multi-row prepared statements, every value bound.
- **Files:** sent as raw bytes in batches of up to 6 MB behind a small header, not deflated, since JPEGs don't compress.
- **Workers:** four in parallel from the admin page, one copying tables in order and three fetching files.

| | |
|---|---|
| **Total** | **462.5 s (7 min 42 s)** |
| Database (26 tables, 1,026,737 rows; ran alongside the files) | 154.6 s |
| File manifest (71,599 files) | 2.7 s |
| Files copied | 71,599 of 71,599, 7,217 MB, none missing |
| Rows copied | 1,026,737 of 1,026,737 |
| On the wire | 7,453 MB, 16.1 MB/s on average |
| Failed requests retried | 0 |

A small run in the workspace (WordPress 7.2, MariaDB 10.11) checked correctness. Every table matched by `CHECKSUM TABLE` except `wp_options`, which the prototype's own nonce transients changed during the pull, and every file matched by MD5.

## R5

| | Time | Prototype as a share |
|---|---|---|
| WP Migrate, about 8 GB (Hayden, 21 Dec) | about 25 min | **31%** |
| WP Migrate, "large site" (R5's original figure) | about 45 min | 17% |
| R5 target (under half) | under 12.5 min | met with 4.8 min to spare |

**The R5 target looks reachable.** The prototype leaves out work the real plugin does:
- find and replace;
- manifests and comparison on both sides;
- file checks;
- the commit;
- progress and leases.

It also ran on a quiet staging server over one home connection. The real plugin will spend some of the remaining margin on that work. Transfer speed was set by the connection, not by PHP or MySQL: files ran at about 16 MB/s while the database copy ran alongside them.

## Notes for implementation

- Send file contents as raw bytes inside the encrypted body. Base64 would add a third to every image.
- Copy the database alongside the files rather than before them: here it finished well inside the file transfer.
- Batch small files together, up to a few MB per request. One request per file would spend most of the time on round trips.
