# 0010: Cross-site identity: registries and a persistent ID map

- **Date:** 2026-12-20
- **Status:** Proposed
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
- **ID map:** (connection, table, ID here, ID there), written whenever rows are matched by natural key or renumbered, read by every classification and reference translation, kept on both sites.
- **Which side changes:** rows already on the receiving site keep their IDs; incoming rows that clash get `MAX(pk) + 1` on the receiving site, re-read during the freeze.
- **Reference registry:** ID columns, known meta, ACF fields by type, WooCommerce data, content (block attributes, `wp-image-N`, gallery shortcodes, `?p=N`), and options and theme mods (`page_on_front`, `page_for_posts`, `sticky_posts`, `site_icon`, `wp_page_for_privacy_policy`, `nav_menu_locations`, `custom_logo`, `widget_*`, `woocommerce_*_page_id`). Extendable by filter.
- **Volatile class:** data never merged; the receiving site keeps its own.
- **Unknown tables:** primary key only, never renumbered; clashes are conflicts; the screen says references there can't be detected.
- **Multisite (B12):** users are matched by `user_login` (then email) into the network's shared tables through the same map; subsite tables are mapped between `{prefix}{blog_id}_` prefixes; `blogs` and `sitemeta` are handled in milestone 10 on this basis.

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
