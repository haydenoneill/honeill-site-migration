# 0005: Our own find-and-replace engine with a serialised-data parser, on the receiving site

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

F1–F5 need serialised PHP, JSON, escaped, URL-encoded and base64 forms handled, and values that can't be changed safely left alone and listed. T5.4 forbids `unserialize()`, which also prevents PHP object injection. Nothing may be copied from other plugins.

## Problem

How are values found and replaced, and on which site?

## Options considered

1. **`unserialize()`, replace, `serialize()`.** Common. Creates objects from untrusted data (object injection); changes values it can't restore exactly; fails on broken data.
2. **Regular expressions that fix string lengths after replacing.** Short. Fragile with nested and escaped data.
3. **Our own parser that walks serialised text, replaces inside strings and rewrites their lengths, recursing into strings that hold serialised data, JSON or base64.**

Where: on the serving site (spreads the work), or on the receiving site (one path for pulls, pushes, imports and find and replace on its own).

## Decision

Option 3, run on the receiving site as rows are written. Values are tried as serialised PHP, then JSON (decoded to arrays and re-encoded keeping its escaping), then base64 holding either, then plain text. Address and path pairs are generated in every form (F1); custom pairs can be regular expressions or case-sensitive (F2). Anything that doesn't parse cleanly is left untouched and listed.

## Reasons

- No object is ever created (T5.4).
- Values round-trip byte for byte when nothing matched.
- One engine for every action, so they can't behave differently.

## Trade-offs

- The most intricate code in the plugin; it needs the largest test corpus.
- The receiving site does all the replacing; the chunk budget accounts for it.

## Implications

- **Security:** T5.4.
- **Performance:** values are checked with a quick search for any of the find strings first; most values never reach the parser.
- **Operations:** none.

## Consequences

`includes/replace.php`, `includes/serialised.php`; a corpus of real values (page builders, ACF, WooCommerce, widgets, Yoast, nested and broken data) with expected outputs.

## Revisit when

PHP adds a safe way to edit serialised data without creating objects.
