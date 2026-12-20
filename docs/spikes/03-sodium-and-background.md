# Spike: sodium and background requests

Issue #6. Tests [ADR 0001](../decisions/0001-resumable-jobs-and-drivers.md) (drivers) and [ADR 0002](../decisions/0002-exchange-protocol.md) (encryption) on real hosts. Test plugin: `spikes/06-sodium-background/` on the `spike/06-sodium-background` branch (never merged).

**Status:** SiteGround and Local done (20 Dec 2026). Still to do: a Cloudflare-fronted site, with and without the R7a rule.

## Hosts

| | SiteGround (staging) | Local |
|---|---|---|
| PHP | 8.4.29, Apache module (`apache2handler`) behind nginx | 8.4.28, PHP-FPM (`fpm-fcgi`) under nginx 1.26 |
| `max_execution_time` | 120 s | 1200 s |
| `DISABLE_WP_CRON` | off | off |

## Results

### Encryption (`sodium`)

The `sodium` extension itself is loaded on both (libsodium 1.0.22 on SiteGround, 1.0.20 on Local), not `sodium_compat`. Every primitive the design uses works:

| Check | SiteGround | Local |
|---|---|---|
| `sodium_crypto_kx` key exchange | ✓ | ✓ |
| XChaCha20-Poly1305: 1 MB deflated, encrypted and back | ✓ 20–25 ms | ✓ 21 ms |
| Tampered associated data rejected | ✓ | ✓ |
| secretstream, with the final tag | ✓ | ✓ |
| Argon2id (interactive limits) | 42–49 ms | 54 ms |

### Carrying on after replying

| | SiteGround | Local |
|---|---|---|
| `fastcgi_finish_request` / `litespeed_finish_request` | neither exists (Apache module) | `fastcgi_finish_request` |
| Caller waited | the full 20 s | 0.03 s |
| Kept working after replying | 20 s, but only because the caller waited | 20 s after the reply had gone |

### Signed requests to itself

All three kinds returned `200` on both hosts, with no certificate or loopback problems on Local's `.local` certificate. The plugin's own signature and replay checks passed each time.

| | SiteGround | Local |
|---|---|---|
| Waiting for the reply | 0.07 s | 0.05 s |
| Fire and forget (arrived after) | 0.05–0.06 s | 0.03 s |

### WP-Cron

A single event due in 60 seconds ran 1 s late on SiteGround and 3 s late on Local, each time set off by the next page load (on SiteGround, the open admin tab's background check-in). WP-Cron only ever runs when a page loads, so on a site with no visitors a lapsed job waits for the next visit, however long that is; no test changes that.

### Cloudflare

Not yet run.

## What this means for the design

- **No change to the architecture or ADRs.** Both background routes in ADR 0001 are confirmed: `fastcgi_finish_request` where PHP runs under FastCGI (Local, and hosts like it), and the chain of signed fire-and-forget requests to itself where it doesn't (SiteGround). On SiteGround the second is the main route, not a rare fallback, so it gets the same testing as the first.
- SiteGround's 120-second limit is covered by the chunk budget (a third of the lower `max_execution_time`, so 40 s there).
- WP-Cron stays a backstop only. For the screens (design stage): a job left with no tab open on a quiet site resumes only on the next visit, so the screen should say so.
- `sodium` can stay a hard requirement (requirements decision 16).
