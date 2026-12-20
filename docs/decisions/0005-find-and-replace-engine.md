# 0005: Our own find-and-replace engine: one-pass literal pairs, a serialised walker, a JSON string tokeniser

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

F1–F5, T5.4 (never `unserialize()`), nothing copied from other plugins. The review (20 Dec) found that decoding and re-encoding JSON changes unrelated data (`{}` → `[]`, large integers → floats), that sequential replacement can chain (`staging.staging.example.com`), that substring matching rewrites other hosts (`example.com.au`), that regex failures can erase values, and that a substring fast path skips base64.

## Problem

How are values found and replaced exactly, and only where intended?

## Options considered

1. **`unserialize()`/`json_decode()`, replace, encode again.** Object injection; changes data it didn't need to.
2. **Regular expressions with length fixing.** Fragile.
3. **Own walkers that edit only string contents in place, with one-pass literal replacement and a host boundary.**

## Decision

Option 3, on the receiving site as rows are written.

- **Pairs:** from `home`, `siteurl`, `ABSPATH`, `WP_CONTENT_DIR`, `wp_upload_dir()`, in every form, longest first.
- **Literal pairs** applied together with `strtr()` (longest match, never re-replaced), with a host boundary: an address only matches when the next character can't continue a host name.
- **Custom pairs** after, in order; case-insensitive where chosen; regular expressions with `preg_last_error()` checked, leaving the value unchanged and listed on error.
- **Fast path:** parse a value only if it contains a find string (case-insensitively where needed), has base64 shape, or a regular-expression pair is set.
- **Serialised walker:** edits `s:` strings and their byte lengths, recursing into strings that hold serialised data, JSON or base64; handles `a:`, `O:`, `E:`, `r:`/`R:`, `d:`; leaves `C:` and anything unparseable unchanged and listed.
- **JSON tokeniser:** `json_decode` only to detect; string tokens edited in place in their own escaping; everything else byte for byte.
- **Limits:** values over 64 MB are skipped and listed.

## Reasons

- No object ever created; no byte changed outside a matched string.
- Correct for staging subdomains of the live domain, the most common case.

## Trade-offs

The most intricate code in the plugin; it carries the largest test corpus.

## Implications

- **Security:** T5.4; regular expressions bounded.
- **Performance:** most values never reach a parser.
- **Operations:** none.

## Consequences

`includes/replace.php`, `serialised.php`, `json-strings.php`; corpora for page builders, ACF, WooCommerce, widgets, Yoast, nested, broken, chained and suffix cases, regex failures and base64.

## Revisit when

PHP adds a safe way to edit serialised data without creating objects.
