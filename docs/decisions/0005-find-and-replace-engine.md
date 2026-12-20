# 0005: Our own find-and-replace engine: one-pass literal pairs, a serialised walker, a JSON string tokeniser

- **Date:** 2026-12-20
- **Status:** Accepted (2026-12-20)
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
- **Address pairs:** `preg_replace_callback` over alternations of the escaped addresses (no trailing slash), longest first, host case-insensitive, with the lookahead `(?![A-Za-z0-9_-]|\.[A-Za-z0-9]|:[0-9])` (port part dropped when the find has a port): one left-to-right pass that never re-replaces its output; skips `example.com.au`, `example.com:8080` and `/blog_old`; still matches before a full stop ending a sentence. Every old form maps to the new canonical address. Patterns compiled once in Plan, split by host to stay within PCRE's limits (100-subsite fixture); a pattern that can't compile stops the job there. Per-value errors checked; on error the value is unchanged and listed.
- **Multisite:** pairs per subsite; `blogs` domains and paths rewritten from the subsite mapping, not by find and replace.
- **Path pairs and custom literal pairs:** `strtr()` (longest match, never re-replaced).
- **Custom pairs** after, in order; case-insensitive where chosen; regular expressions with `preg_last_error()` checked, leaving the value unchanged and listed on error.
- **Fast path:** parse a value only if it contains a find string (case-insensitively where needed), has base64 shape, or a regular-expression pair is set.
- **Serialised walker:** edits `s:` strings and their byte lengths, recursing into strings that hold serialised data, JSON or base64; handles `a:`, `O:`, `E:`, `r:`/`R:`, `d:`; leaves `C:` and anything unparseable unchanged and listed.
- **JSON tokeniser:** validates and edits string tokens in place in their own escaping; everything else byte for byte; no `json_decode`.
- **Limits:** values larger than about a sixth of `memory_limit` are left unchanged and listed.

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
