# 0002: One signed, encrypted exchange route; a secret per connection

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

The threat model (T1–T3) requires signed requests and responses, replay protection, end-to-end encryption on top of HTTPS (Cloudflare ends TLS), cheap checks first, and one path for a firewall rule (R7a). The review (20 Dec) found: one key per site can't be revoked per peer or attributed reliably; R7b needs the receiving site to sign requests too; `application/octet-stream` bodies are blocked by common web-application firewalls; Nginx limits bodies to 1 MB by default; the AEAD construction was underspecified.

## Problem

What does a message between the sites look like, what credential signs it, and how does it get through hosts' defences?

## Options considered

1. **Several REST routes, HTTPS only.** Many paths to protect; data visible to any TLS-ending proxy.
2. **admin-ajax actions.** Loads the whole admin; still several actions.
3. **One REST route, signed headers, encrypted body, a secret per connection.**
4. **A standalone PHP endpoint.** Rebuilds WordPress's database access and is blocked by some hosts.

## Decision

Option 3.

- **Pairing:** a single-use code (30 minutes) holding the issuing site's canonical address and at least 128 random bits, shown on one site and entered on the other, which makes the request. The two sites do an X25519 key exchange (`sodium_crypto_kx`), authenticated with a key derived from the code (this is the pairing request's signature, T3.1). The connection secret is HKDF(key-exchange secret, code, transcript) and is never sent, so a recorded exchange plus a later-leaked code reveals nothing. Pairing attempts are rate-limited; both screens show the peer's verified address and a short fingerprint before any permission can be turned on.
- **Credential:** one secret per connection. Subkeys by HKDF: signing, `req` encryption and `resp` encryption from the connection secret; the self-request subkey from a separate random site secret, stored encrypted as T1.3 describes. What a connection may do (accept pushes, serve pulls) is set per connection on the site it would affect, off by default.
- **Route:** `POST /wp-json/honeill-site-migration/v1/exchange` (and `?rest_route=`).
- **Signed headers:** protocol version, connection ID, direction, receiving site's address, timestamp, replay nonce (128-bit, stored), job ID, lease generation, operation, part; HMAC-SHA-256 over them, the route and the body hash.
- **Body:** deflate (skipped for compressed types), then XChaCha20-Poly1305 with a fresh random 192-bit AEAD nonce per message under the direction's subkey, associated data = the signed header string (for responses, also the request's replay nonce and operation, so an old response can't be replayed, T2.3). Sent as base64 in an `application/json` body; `multipart/form-data` fallback found at the handshake.
- **Checks in order:** size, version, timestamp, signature, replay nonce (unique-key insert), lease generation, connection permission and switches, decrypt.
- **Size:** the handshake probes the largest body each way; `413` shrinks and retries.
- **Client:** WordPress's HTTP API, no redirects on exchange POSTs, up to three file requests at once.

## Reasons

- One path to allow and protect.
- Unsigned or unauthorised requests are refused before decryption.
- Per-connection secrets make revocation, attribution and R7b work.
- JSON bodies pass default firewall rules; firewalls see base64, not SQL.
- libsodium is part of PHP; the `sodium` extension is required (RA6), since `sodium_compat` is too slow for R5 and has no Argon2id.

## Trade-offs

- Base64 adds a third to the encrypted body (ciphertext doesn't compress); compressing before encrypting more than makes up for it.
- Compressing before encrypting can leak through sizes when an attacker can both place text in the data (a comment) and watch sizes (a proxy). The risk is low because the secrets that matter aren't in the same messages as attacker-chosen text; accepted and listed for the security review.
- Hosts without the `sodium` extension can't run the plugin; Check says what to ask the host for.

## Implications

- **Security:** T1, T2, T3, T10, with amendments A1–A5 and A15 (T1.1, T1.2, T1.4, T1.5, T2.1, T2.3, T2.4, T2.6, T3).
- **Performance:** compression cuts SQL and text several times; encryption costs little next to the network.
- **Operations:** one firewall rule; the handshake names host limits.

## Consequences

`includes/exchange.php`, `client.php`, `keys.php`; tests for every T2 case, reflection, fencing and the size probe.

## Revisit when

A flaw is found in the construction, or hosts' firewalls start refusing JSON bodies of this size.
