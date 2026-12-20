# 0002: One signed, encrypted exchange route over WordPress's HTTP client

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

The threat model (T2, T3) requires signed requests and responses, replay protection, end-to-end encryption on top of HTTPS (Cloudflare ends TLS), cheap checks first, and one fixed path so one firewall rule can allow it (R7a).

## Problem

What does a request between the sites look like, and what carries it?

## Options considered

1. **Several REST routes, one per operation, HTTPS only.** Familiar. Many paths to protect and allow; the database visible to any proxy that ends TLS.
2. **admin-ajax actions.** Works everywhere. Loads the whole admin, slower, and still several actions.
3. **One REST route, with an envelope: HMAC-signed headers and an encrypted, compressed body naming the operation.**
4. **A separate PHP file called directly, outside WordPress.** Fastest start-up. Has to rebuild WordPress's database access and security, and some hosts block direct PHP files in `wp-content`.

## Decision

Option 3. `POST /wp-json/honeill-site-migration/v1/exchange` (with the `?rest_route=` form for plain permalinks). Headers: connection ID, receiving site's address, timestamp, 128-bit nonce, HMAC-SHA-256 over those plus the route and the body's hash. Body: deflate, then XChaCha20-Poly1305 (libsodium) with the signed header string as associated data. Responses use the same envelope bound to the request's nonce. Keys: 256-bit, with signing and encryption subkeys derived with HKDF. Nonces are inserted into a table with a unique key, so a replay fails even when two requests race. The client is WordPress's own (`wp_remote_post`, and `Requests::request_multiple` for up to three file requests at once).

## Reasons

- One path to allow in a firewall and to protect in code.
- Signing the headers lets an unsigned request be refused before the body is even read (T2.6).
- Encrypting the body keeps the database private through any CDN and over plain HTTP to local sites, and as a side effect firewalls see no SQL-like text in a push.
- libsodium is in PHP, and WordPress ships a fallback (`sodium_compat`), so nothing is added.

## Trade-offs

- Two layers (HMAC and AEAD) where AEAD alone would authenticate the body: kept because the header check is cheap and runs first.
- Compressing before encrypting can, in theory, leak something through sizes when attacker-chosen text sits next to a secret in one message. Here the attacker can't choose the content of the other site's database rows and observe sizes at the same time; accepted, and noted for the security review.
- `sodium_compat` is slow; the Check step warns if the `sodium` extension is missing.

## Implications

- **Security:** T2.1–T2.6, T3.1, T10.
- **Performance:** compression cuts transfer sizes several times for SQL and text; encryption with XChaCha20 costs little next to the network.
- **Operations:** a firewall needs one rule for one path.

## Consequences

`includes/exchange.php`, `includes/keys.php`, the nonces table, envelope tests for every T2 case.

## Revisit when

A flaw is found in the construction, or PHP drops libsodium.
