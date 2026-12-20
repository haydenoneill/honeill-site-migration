# 0007: Three-way merge from recorded baselines, with registries for identity and references

- **Date:** 2026-12-20
- **Status:** Proposed
- **Deciders:** Hayden

## Context

X1–X8: when both sites have changed (a client on live, a developer on staging), bring them together without losing either side's work; conflicts always asked; clashing IDs renumbered with references updated; anything unsafe listed.

## Problem

How does the plugin know who changed what, and how are clashes resolved without breaking content?

## Options considered

1. **Compare the two sites only (two-way).** No extra storage. Can't tell an edit from a deletion or which side changed; almost everything becomes a conflict.
2. **Modified dates.** Cheap. Only posts and comments have them; options, meta, terms and files don't reliably.
3. **Three-way: record a baseline (a hash per row and file) whenever the two sites finish a job together, then compare base, this side and that side.**

## Decision

Option 3. Both sites store the baseline for each connection. Each site hashes rows with its own address and path forms swapped for a placeholder, so the same content has the same hash on both sites. A row's baseline moves on only when both sites hold the same content for it at the end of a job. A merge classifies each row and file: unchanged; changed on one side (taken from it); changed on both (conflict, asked); new on both with the same key (clash); deleted on one side (deleted, or a conflict if the other side changed it). With no baseline, every difference is a conflict; for posts and comments "the newer one" can be chosen for all at once.

Two registries make it safe:

- **Identity:** how to recognise "the same row" per table: a natural unique key where one exists (`option_name`, `user_login`, term slug plus taxonomy), otherwise the primary key.
- **References:** every place an ID is used: ID columns, known meta keys, ACF fields by their field type, WooCommerce data, and content (block attributes, `wp-image-N`, gallery shortcodes, `?p=N`).

Media files added on both sites at the same path are renamed, with their attachment data and addresses updated. Clashing posts, terms, comments, users and attachments are given IDs above both sites' highest, and the reference registry rewrites every use. Tables not in the registry use their primary key, and their clashes are always conflicts, never renumbered.

## Reasons

- The only option that can tell "changed here" from "changed there" for every kind of data.
- Registries keep the rules in one place that tests can cover table by table.
- Unknown data is never guessed at.

## Trade-offs

- Baselines take space: about 40 bytes per row and file per connection.
- The first merge between two sites has no baseline and asks about more.
- Registries need updating as plugins change how they store data; unknown references are listed, not fixed.

## Implications

- **Security:** none beyond the normal job; conflicts are shown escaped (T5.5).
- **Performance:** classification is a hash comparison per row; the plan step does it in chunks.
- **Operations:** the baselines table; removed when a connection is deleted.

## Consequences

`includes/merge.php`, `includes/merge-registry.php`, the baselines table; merge fixtures covering posts added on both sides, ACF and page-builder references, menus and WooCommerce orders.

## Revisit when

WordPress core gains stable global IDs for content.
