# Spike: encrypted requests through Cloudflare and host firewalls

Issue #7. Tests [ADR 0002](../decisions/0002-exchange-protocol.md) (exchange protocol) and R7–R7b (hosts and firewalls) on real hosts. Test plugin: `spikes/07-firewalls/` on the `spike/07-firewalls` branch (never merged; its test key was built into the zip and never committed).

**Status:** done (21 Dec 2026).

## Set-up

- **Sender:** a Local site (PHP-FPM).
- **Receivers:**
  - SiteGround staging, with ModSecurity and Security Optimizer active, and not behind Cloudflare;
  - a SiteGround site behind Cloudflare (free plan), on its normal settings.
- **Requests:** each was signed (HMAC headers, timestamp, nonce) and was an XChaCha20-Poly1305 encrypted, base64 JSON body, the same shape as the exchange route.
  - **Push:** a large request body and a small reply.
  - **Pull:** a small request and a large encrypted reply.
- Sizes ran 0.5, 1, 2, 4, 8 and 16 MB of payload, which is about 1.35 times that on the wire after base64. Each request ran on its own, so a failure could not stop the rest.
- The temporary Cloudflare rules used for the challenge and skip tests were deleted afterwards.

## Results

### Sizes

| | SiteGround | Behind Cloudflare |
|---|---|---|
| Push 0.5–16 MB | all passed | all passed |
| Pull 0.5–16 MB | all passed | all passed |
| 16 MB push | 3.3 s | 3.7 s |
| 16 MB pull | 1.2 s | 1.9 s |
| Receiver limits | `post_max_size` 256M, `memory_limit` 768M, `max_execution_time` 120 | (same host type) |

Nothing failed, so the probe had nothing to narrow down: the largest body each way is at least 16 MB on both. Cloudflare's own request-body limit (100 MB on the free plan) and the receiver's `post_max_size` sit well above any chunk the design sends.

The first version of the test sent everything from one PHP request and ran out of memory on Local at 32 MB. It was holding the payload, its ciphertext, the base64 copy and the JSON copy at once. That backs the design's rule that a chunk stays below a fraction of the lower `memory_limit`.

### What Cloudflare blocks, and why WP Migrate's pushes failed

- On normal settings, Cloudflare challenged nothing.
- An unencrypted, form-encoded body of raw SQL also got through. It contained `INSERT … VALUES`, `UNION SELECT … FROM wp_users` and a `<script>` tag, like the bodies other migration tools send. Cloudflare passed it and WordPress rejected it (`401`).
- So the WP Migrate block Hayden saw came from a zone with stricter settings: managed WAF rules, Bot Fight Mode or "I'm Under Attack". It wasn't reproducible here.
- Managed WAF rules work by matching request content against attack signatures. A raw SQL body is exactly what they look for, while our bodies are ciphertext with nothing to match. Encryption therefore takes away the main reason a push gets blocked. Bot checks and challenges don't look at content, so R7a's skip rule is still needed for zones that use them.

### Recognising a block, and the skip rule (R7a)

With a temporary custom rule challenging the route:

| Request | Status | `cf-mitigated` | `content-type` | Body |
|---|---|---|---|---|
| Without our signature header | `403` | `challenge` | `text/html` | "Just a moment..." page |
| With it, after the skip rule was added (small and 8 MB) | reached WordPress (`404`: the test route wasn't installed) | none | `application/json` | WordPress JSON |

- A Cloudflare challenge is recognisable from `cf-mitigated` together with an HTML body where JSON was expected. `cf-ray` is present on every response through Cloudflare, so it shows only that Cloudflare is in front, not that it blocked anything.
- **The skip rule that worked:**
  - **Matches:** the route's path *and* the signature header (`starts_with(http.request.uri.path, "/wp-json/…/") and len(http.request.headers["x-hsm-ts"]) > 0`).
  - **Skips:** all remaining custom rules, all managed rules and Super Bot Fight Mode.
  - **Placed:** first.
  - Requests without the header were still challenged.
- The rule took a few seconds to take effect: one request sent straight after deploying it was still challenged.

## What this means for the design

- **No change to the architecture or ADRs.** Encrypted JSON bodies get through SiteGround's firewall and Cloudflare at every size the design uses, in both directions.
- **For the screens and the R7a help text (design stage):**
  - Give the exact skip rule: path plus signature header, skipping custom rules, managed rules and Super Bot Fight Mode, placed first.
  - Say to wait a minute after adding it before retrying.
  - When a response has `cf-mitigated` or an HTML body where JSON was expected, name Cloudflare as the cause and point to that rule, rather than reporting a generic failure.
- Rate-limiting rules weren't skipped and weren't tested. A zone with a strict rate limit on `/wp-json/` could still slow a job, which the protocol's proxy-aware `429` handling already covers.
