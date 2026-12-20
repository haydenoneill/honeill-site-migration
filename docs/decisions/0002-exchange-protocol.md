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

- **Credential:** pairing creates one secret per connection. Subkeys by HKDF: signing, `req` encryption, `resp` encryption, and a separate site-local subkey for self-requests. Each direction of a connection is approved separately on the site it lets in.
- **Route:** `POST /wp-json/honeill-site-migration/v1/exchange` (and `?rest_route=`).
- **Signed headers:** protocol version, connection ID, direction, receiving site's address, timestamp, nonce, job ID, lease generation, operation, part; HMAC-SHA-256 over them, the route and the body hash.
- **Body:** deflate (skipped for compressed types), then XChaCha20-Poly1305 with a fresh random 192-bit nonce per message under the direction's subkey, associated data = the signed header string. Sent as base64 in an `application/json` body; `multipart/form-data` fallback found at the handshake.
- **Checks in order:** size, version, timestamp, signature, nonce (unique-key insert), lease generation, switches, decrypt.
- **Size:** the handshake probes the largest body each way; `413` shrinks and retries.
- **Client:** WordPress's HTTP API, no redirects on exchange POSTs, up to three file requests at once.

## Reasons

- One path to allow and protect.
- Unsigned or unauthorised requests are refused before decryption.
- Per-connection secrets make revocation, attribution and R7b work.
- JSON bodies pass default firewall rules; firewalls see base64, not SQL.
- libsodium is in PHP, with WordPress's `sodium_compat` as fallback for AEAD.

## Trade-offs

- Base64 adds a third to the encrypted body (ciphertext doesn't compress); compressing before encrypting more than makes up for it.
- Compressing before encrypting can leak through sizes when an attacker can both place text in the data (a comment) and watch sizes (a proxy). The risk is low because the secrets that matter aren't in the same messages as attacker-chosen text; accepted and listed for the security review.
- `sodium_compat` is slow; Check warns if the `sodium` extension is missing.

## Implications

- **Security:** T1, T2, T3, T10, with the amendments to T1.2, T1.4, T2.6 and T3.
- **Performance:** compression cuts SQL and text several times; encryption costs little next to the network.
- **Operations:** one firewall rule; the handshake names host limits.

## Consequences

`includes/exchange.php`, `client.php`, `keys.php`; tests for every T2 case, reflection, fencing and the size probe.

## Revisit when

A flaw is found in the construction, or hosts' firewalls start refusing JSON bodies of this size.
