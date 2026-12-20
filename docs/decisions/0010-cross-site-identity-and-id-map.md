# 0010: Cross-site identity: registries and a persistent ID map

- **Date:** 2026-12-20
- **Status:** Accepted (2026-12-20)
- **Deciders:** Hayden

## Context

X3, X5, B2 and B12 all need to know when a row on one site is "the same" as a row on the other, and to translate IDs in references. The review (20 Dec) showed that keying only by table and primary key makes repeated merges duplicate content, that natural-key matches need every reference translated even without a clash, that meta rows clash on `meta_id`, and that multisite subsite imports need the same machinery for users.

## Problem

How is identity across two sites recorded and used?

## Options considered

1. **Primary keys only.** Duplicates on repeated merges.
2. **Natural keys only.** Most content has none.
3. **An identity registry per table, a reference registry, and a persistent ID map per connection.**

## Decision

Option 3.

- **Identity registry:** natural keys where they exist (`option_name`, `user_login`, term slug plus taxonomy); otherwise the primary key through the ID map. Children (meta, term relationships, comment meta, order items and their meta) are identified by (parent identity, key, position) and move with their parent.
- **ID map:** (connection, table, ID here, ID there, job), written whenever rows are matched by natural key or renumbered, kept while the job is committed and not rolled back (the receiving site's journal is the authority, ADR 0007), read by every classification and reference translation, kept on both sites.
- **Which side changes:** rows already on the receiving site keep their IDs. After Confirm (which shows how far post and order numbers will jump) an ID block is reserved per table by raising the receiving table's `AUTO_INCREMENT`, with a 2-second lock time-out and retries like the rename; incoming rows that clash take IDs from the block, so rows created on the receiving site during the job land above it. A second block is reserved if the first runs out; on cancel the counter is lowered if nothing sits above the block. The commit stops ("renumber needed") if any live row sits in the block, since MySQL 5.7 can reset the counter on restart.
- **Kept rows (B2):** keep their IDs; their references are assumed to point at the same IDs; dangling ones are listed; incoming rows clashing with them are renumbered from the block.
- **Reference registry:** ID columns, known meta, ACF fields by type, WooCommerce data, content (block attributes, `wp-image-N`, gallery shortcodes, `?p=N`), and options and theme mods (`page_on_front`, `page_for_posts`, `sticky_posts`, `site_icon`, `wp_page_for_privacy_policy`, `nav_menu_locations`, `custom_logo`, `widget_*`, `woocommerce_*_page_id`). Extendable by filter.
- **Volatile class:** data never merged; the receiving site keeps its own.
- **Unknown tables:** primary key only, never renumbered; clashes are conflicts; the screen says references there can't be detected.
- **Multisite (B12):** the network's shared `users` and `usermeta` tables are never swapped. New users are inserted in place during the commit with IDs from a reserved block, plus capability keys for the target subsite (the main site uses the base prefix), every insert journalled so rollback removes exactly those rows. An incoming user matches an existing account only when login and email both match; otherwise a new user is created with a changed login and listed.

## Reasons

- Repeated merges in either direction recognise what they did before.
- One mechanism for merges, kept rows (B2) and multisite.

## Trade-offs

- Registries must be maintained as plugins change.
- The map grows with renumbered and matched rows (small: only those).

## Implications

- **Security:** none new.
- **Performance:** map lookups are indexed joins.
- **Operations:** removed with the connection.

## Consequences

`includes/identity.php`, `registry-*.php`, the `id_map` table; fixtures for repeated merges, natural-key translation, meta children and multisite users.

## Revisit when

WordPress core gains stable global IDs.
