# SiteBridge AI — repo notes for Claude

Single-file WordPress plugin (`sitebridge-ai.php`, **v1.24.1**) that bridges AI tooling to any
WordPress site over REST. Scope: **JSON-LD schema**, **desktop ACF navigation**, **managed
redirects**, **byte-exact content search/replace**, **Yoast meta (canonical/robots +
title/description/focus keyword)**, **cache purging**, **safe ACF page-level (meta-box) field
reads + writes**, **read-only capability findings** (site viability discovery), **scheduled republish**
(Duplicate Post rewrite-copy staging with publish-date preservation). Self-updates from GitHub releases. Host- and site-agnostic by design.

## Where this sits (3 layers — don't conflate them)

1. **This plugin** — installed per site; exposes the REST endpoints below; self-updates.
2. **`wp-mcp-hosted`** — a separate hosted MCP server (on Railway) that *calls* this plugin's REST
   endpoints (and core WP/ACF REST). Different repo/deploy; changing routes or payloads can break it.
3. **Claude chat skills** (`content-publish`, `schema-deploy`, …) — live in Devon's Claude settings,
   not in any repo; they drive layer 2.

Posts / media READS the connector does are **core WP REST**, not this plugin. ACF-field WRITES
are this plugin's job since v1.17 (`POST /acf-fields`) — the core-REST `acf` write path corrupts
field reference rows on seamless-clone groups and must not be used (see the route's docblock) —
and ACF-field READS since v1.22 (`GET /acf-fields/{post_id}`), which removes the dependency on
the field group's "Show in REST API" setting (the connector falls back to core REST's `acf` key
on older plugins). (The theme's hero meta-box→block migration is unrelated to this plugin; its notes live
in the content-publish skill.)

## Heritage / compatibility (don't break)

Evolution of the old **`bam-schema-field`** plugin. The REST namespaces (`bam/*`) and storage keys
(`bam_*` / `_bam_*` — e.g. the `bam_redirects` option, ACF nav field `main_nav_settings_version_2`)
are **intentionally preserved** as a drop-in replacement, so the deployed connector and the data
already on live sites keep working. **Don't rename namespaces/keys** without a data migration + a
coordinated connector release. The connector's tool docs reference this plugin inconsistently
(`v1.4+` / `v1.5+` / `v1.9.0+`) — all the same lineage; normalize those in the connector repo when
you next touch tool descriptions, not here.

## REST surface (v1.24.1)

Namespaces: `SITEBRIDGE_NS` / `SITEBRIDGE_SCHEMA_NS` (both `bam/*`).
- **Schema**: `…/template/(post_type)` per-post-type JSON-LD templates + per-post schema.
  **v1.24 — render-time normalizer** (`sitebridge_schema_normalize()`, called from the
  `wp_head` printer `sitebridge_schema_print_head()` on the final string — per-post
  `_bam_schema_jsonld` or the rendered template — just before the `<script class="sitebridge-schema">`).
  Output only: stored meta/options and REST payloads are never touched. Looks at the top-level
  object, top-level array elements and their `@graph` members (not deeper — a Product nested in
  an ItemList is left alone). A Product with `aggregateRating` is untouched. With a non-empty
  `review` (array or single object) — **offers or not**, since Google's "Multiple reviews without
  aggregateRating" fires either way: ratings cast to numbers and an `aggregateRating`
  appended (mean to 1 decimal / count of rated reviews / `bestRating` 5) — skipped when a review
  declares a non-5 `bestRating`. With none of the three (`offers` blocks only this rule) and `@type` exactly `Product`: replaced
  by a Service (`#product`→`#service`, name/url/brand/description/image kept, `serviceType` =
  name, `provider` = first node whose type is in `SITEBRIDGE_SCHEMA_PROVIDER_TYPES` — filter
  `sitebridge_schema_provider_types` — everything else dropped). **No change → the original string
  is returned byte-for-byte** (no re-encode); a change re-encodes compact with
  `JSON_PRESERVE_ZERO_FRACTION` (so `5.0` stays `5.0`). Invalid JSON prints unchanged and is
  `error_log`ged. Kill switch: `SITEBRIDGE_SCHEMA_NORMALIZE` false in wp-config.
  **v1.24.1 — Rule 2 (Product → Service) is a per-site setting**; Rule 1 stays always on. Option
  `sitebridge_schema_product_to_service` (`'1'`/`'0'`; missing = off), checkbox on **SiteBridge AI →
  Settings** (new submenu; the top-level page is still Redirects), filter
  `sitebridge_schema_product_to_service` (code wins over the stored value). **New installs: off.**
  **Upgrades from ≤1.24.0: migrated on, once**, recorded under `sitebridge_migrations`
  [`1.24.1-schema-product-to-service`] = `{ran_at, plugin_version, context, kept_existing,
  product_to_service}`. ≤1.24.0 stored no version marker, so the upgrade is recognised by order: an
  update never fires the activation hook, so the first `init` with the record missing is an upgrade
  (`context:"upgrade"` → on); a fresh activation records first (`fresh_install` → off) — unless the
  site has a footprint of earlier use (`bam_redirects`, `sitebridge_republish_log`, a
  `bam_schema_template_*` option or `_bam_schema_jsonld` meta), i.e. it was updated while deactivated
  (`upgrade_on_activation` → on). An already-present value is never overwritten. A copy dropped in
  without activation (no hook) is treated as an upgrade (on) — the conservative side.
  **`bam/v1/settings`** (`manage_options`): `GET` → `{plugin_version, settings{}, effective{},
  overridden_by_filter{}, migrations{}}` (`effective.schema_normalize` reflects the wp-config kill
  switch); `POST {schema_product_to_service: bool}` (true/false/1/0/"on"/"off"…; anything else 400
  `invalid_setting`, no known key 400 `no_settings`, nothing written on error) → same payload +
  `saved`, `changed[]`. The admin screen and the route share `sitebridge_settings_save()`.
  **v1.24.1 — Rule 0, price-less Offers** (`sitebridge_schema_drop_priceless_offers()`), on
  every Product BEFORE Rules 1/2: an Offer in `offers` (object or array) with neither `price` nor
  `priceSpecification.price` (any element, if `priceSpecification` is an array) is dropped; an
  `AggregateOffer` counts as priced by `lowPrice`; `0` is a price; non-object entries are kept. No
  offers left → the key is removed (so Rule 2 can then turn the Product into a Service, if the
  setting is on); survivors keep their array/object shape. Every drop is `error_log`ged (post,
  Product `@id`/name, count) — on each render of that page, since nothing is stored. Priced offers
  are never touched; a page with only priced offers stays byte-identical.
- **Nav**: `/nav`, `/nav/add-link`, `/nav/remove-link`, `/nav/replace-link`, `/nav/remove-item` —
  edits the desktop ACF nav option `main_nav_settings_version_2`. (`main_nav_version` is only READ,
  by `GET /nav` — no writer bumps it, and never has. If the theme ever keys a nav cache off that
  field, every one of these writers needs to start bumping it.) URL
  matching is trailing-slash AND whitespace tolerant (`sitebridge_nav_url_eq` trims both sides);
  `GET /nav` also returns `_untrimmed_urls` flagging any stored link URL with stray surrounding
  whitespace. Title matching (`parent_title` / `column_title` / remove-item `title`) goes through
  `sitebridge_nav_title_eq` — case-insensitive and entity-decoding on BOTH sides, so a caller's `&`
  matches a stored `&amp;`; titles written to storage go through `sitebridge_nav_clean_title`
  (entity-decode → `sanitize_text_field` → trim) so `&amp;` is stored as a literal `&`.
- **Top-level nav removal** (v1.14+): `POST /nav/remove-item` — the one destructive nav operation,
  so it is **two-key gated**. `remove-link` still never touches top-level items (unchanged). Body:
  `url` and/or `title` (at least one), `confirm`, `force`. Without `confirm:true` it returns a
  PREVIEW (`removed:0`, full item JSON, nothing written). An item with a populated dropdown also
  needs `force:true` — the 409 names the column/link counts that would be destroyed. A matcher
  hitting >1 item aborts 409 with the match list; 0 matches is a 404 listing all top-level items.
  Dropdown-only parents share `url:"#"`, which is why `title` exists as a matcher. Success returns
  `removed_item` (verbatim, dropdown included — the undo path via `/nav/add-link`) and
  `nav_items_remaining`.
- **Nav quirk fixes** (v1.14): `/nav/replace-link` `new_url` is now OPTIONAL — pass `new_title`
  alone for a title-only rename (response carries `title_only:true`). `/nav/add-link` takes
  `force_new_column:true`, which appends a new column instead of matching one by title — the only
  way to add a second blank-titled column, since a blank/whitespace `column_title` normalizes to
  `""` and either matches the existing `""` column or 409s as ambiguous. It can't be combined with
  `column_index`; `add-link` now also returns the resulting `column_index`.
- **Redirects**: `/redirects` — `GET` list, `POST` add (`source`, `target`, `type`, `dry_run`),
  `DELETE` remove by `source`; `/redirects/import` (`POST`: `redirects`/`csv`, `replace_all`,
  `dry_run`); `/redirects/chains` (`GET`, read-only, v1.23). Stored in the `bam_redirects` option.
  **v1.23 — chain-safe writes.** Add, import and the admin page all go through one pure planner,
  `sitebridge_redirects_plan()`, applied entry by entry to a copy of the list: (1) **resolve** —
  a target that is itself an exact-rule source is followed to the end and the final URL stored
  (`resolved[]`); (2) **refuse** self-redirects and anything that returns to the source or cycles
  (409 `self_redirect` / `redirect_loop` with the `chain`; an import with any refusal writes
  NOTHING); (3) **flatten** — every existing X → A becomes X → final when A → … is written
  (`flattened[]` of `{source, old_target, new_target, via}`); (4) upsert. Matching
  (`sitebridge_redirects_norm_path`, also used by the front-end `template_redirect` matcher)
  ignores trailing slash, case, www, http/https, relative vs absolute, and percent-encoding
  (decoded up to 3 layers), after stripping invisible characters raw or encoded (U+FFFC,
  zero-width, BOM, NBSP, soft hyphen, controls — `sitebridge_redirects_strip_invisible`). A host
  other than the site's (www-insensitive) is never treated as the same URL. **Targets are stored
  absolute** (`sitebridge_redirects_absolute`): same-site targets rebuilt on `home_url()` with
  `user_trailingslashit()` (no slash on file paths or `$n` captures), so an http/www variant or a
  missing slash can't add a canonical hop; legit `%20` survives (`sitebridge_redirects_scrub`
  removes only invisible sequences). Each flattened/resolved rule records the normalized paths it
  was routed past in `via[]`; `DELETE` returns `inbound[]` (rules still targeting the source),
  `flattened_through[]` (rules whose `via` contains it) and a `warning` — the restore-a-post case,
  where the caller decides. `dry_run:true` on add/import returns the same report (`rules[]` with
  `action` add/update, `flattened[]`, `resolved[]`) and writes nothing. `/redirects/chains`
  returns `clean`, `chains[]` (`source`, `hop_count`, `hops[]`, `final`), `loops[]`,
  `self_redirects[]`, plus format debt that does NOT affect `clean`: `non_absolute_targets[]`
  (pre-1.23 rows) and `duplicate_sources[]` (rows that collide under the new normalization), and
  `regex_rules_skipped` — regex SOURCES are never chain hops or flatten targets (a pattern has no
  single URL); regex TARGETS without `$n` are resolved/flattened like any other. To fix existing
  chains, re-import each chain's `source` with its `final` as target. Responses only ever ADD
  keys; `saved`/`updated`/`redirect`/`count` and `imported`/`added`/`updated`/`skipped`/`total`
  are unchanged, so older connectors keep working.
- **Content search/replace** (v1.13+): `POST /search-replace` — byte-exact `str_replace()` on **raw**
  `post_content`. Reads via `$wpdb->get_var` (no `the_content`, no client content), writes via raw
  `$wpdb->update` + `clean_post_cache` — deliberately NOT `wp_update_post()`, which re-normalizes ACF
  block-comment JSON escapes and blanks blocks. Body: `post_id`, `replacements[{old,new,expect?}]`,
  `dry_run` (default true). Per-pair `expect` mismatch aborts the WHOLE request (returned as HTTP 200
  with `aborted:true` so the connector surfaces the per-pair `found` counts). Guards: `old` ≥ 8 bytes,
  `old !== new`, ≤ 20 pairs. Returns `md5`/`bytes` before & after (no revision entry is created).
  **v1.20** — per-pair **`occurrence`** (1-based): replace only the Nth non-overlapping match
  (same walk as `substr_count`), indexed against the working buffer at that pair's turn. Composes
  with `expect` (which still asserts the TOTAL count); `occurrence` > found aborts the whole request
  like an `expect` mismatch (`reason:"occurrence_out_of_range"`, pair flagged, nothing written);
  non-integer / < 1 → 400 `bad_occurrence`. Every pair row now echoes `occurrence` (null when
  omitted) — the connector uses the key's presence to refuse `occurrence` against older plugins,
  which would silently replace ALL. Omitting it is byte-identical to before.
  **Escapes are NOT decoded here, and never were** (2026-09-25 trace): matching is byte-exact
  against the stored `\u003c`/`\r\n` bytes. The observed "decoding" happens in the MCP client's tool-call
  layer, which rewrites `\uXXXX` in tool arguments before they reach the connector (it leaves
  `\r\n` alone). The connector's `escape:"block_json"` mode is the answer to that, not a plugin change.
  **v1.21** — a `found:0` row carries **`near_match`**: `null` for genuine absence, otherwise
  `{kind, found, offset, stored_preview, hint}` naming the closest near-miss — `block_json`
  (needle matches once compact block-JSON escaping is applied), `block_json_pretty` (older
  pretty-printed form: `/` and `"` backslash-escaped), `unescaped` (needle carries escapes the
  content doesn't), `whitespace` (U+00A0 / U+202F / literal `\r\n` / `&nbsp;` where the needle has
  a plain space), or `<escape kind>+whitespace`. `stored_preview` is the exact stored bytes around
  the first variant match, so the caller can copy them. Rows with `found > 0` are unchanged.
  Diagnosis only — matching is still byte-exact and nothing is ever replaced via a variant.
- **Yoast meta** (v1.13+, extended v1.15): `POST /yoast-meta` — writes `_yoast_wpseo_canonical` and
  `_yoast_wpseo_meta-robots-noindex` via `update_post_meta`/`delete_post_meta` (these two keys aren't
  dependably core-REST-writable). `canonical:""` clears; robots `index|noindex|default` maps to
  `2|1|delete`. Canonical is normalized (one trailing slash stripped unless path is `/`). **v1.15
  adds `seo_title` / `meta_description` / `focus_keyword`** — the core-REST path Yoast exposes for
  these silently drops the write on `page` post types (HTTP 200, meta never persists), so they now
  also go through `update_post_meta` here, post-type-agnostic; empty string clears. Partial update;
  response returns `effective` values **read back from the DB**, not an input echo.
- **ACF fields** (v1.17+): `POST /acf-fields` — body: `post_id`, `fields` `{name-or-key: value}`
  (max 20), optional `clear_stale_rows` (default true). The ONLY safe write path for page-level
  (meta-box) ACF fields: core REST's `acf` key resolves seamless-clone sub-fields with COMPOSITE
  keys (`{cloneKey}_{subKey}`) and stores them into the `_`-prefixed reference rows, which the
  front end can't resolve — repeaters render nothing while REST read-back (which never consults
  the reference rows) reports success (verified against ACF PRO 6.8.4; the July 2026 hero-rollout
  "pointer prefix" corruption is the same bug). The route resolves each selector to its REAL field
  via `acf_get_field()` (composite keys refused, unknown selectors abort the whole request before
  any write), writes through `update_field()` with the field KEY, deletes stale higher-index rows
  when a repeater shrinks, and **repairs** any composite-corrupted reference row on the post
  (self-healing, reported in `repaired_references` — only when the composite's tail resolves to a
  registered field whose name matches the row). Partial update by construction. Response verifies
  **through the reference rows** (the front end's resolution path): per-field `state` with
  `reference_ok` (+ per-row sub-field states for repeaters), plus `content_md5_before/after` +
  `content_untouched` proving `post_content` wasn't touched.
  **v1.17.1** — two fixes from the fleet hero rollout: (a) **`null` is normalized** to ACF's empty
  value (`""`, or `[]` for repeater/group/flexible) everywhere in `fields` before any write —
  passing `null` for an empty image sub-field used to leave a value/reference pair the front end
  resolves to nothing; the count comes back per field as `nulls_normalized`. (b) The stale-row
  counter told the truth but not the whole one: ACF PRO's own repeater `update_value()` deletes
  rows `[new..old)` for sub-fields still in the group *before* this route's sweep runs, so
  `stale_rows_deleted` is legitimately **0** on a clean shrink. The response now also carries
  **`stale_rows_found`** — rows above the incoming row count, measured pre-write — which is the
  number a caller actually wants; `stale_rows_deleted` stays what the route itself removed, i.e.
  what ACF can't see: sub-fields since dropped from the group, and rows orphaned above a stale
  count row (the sweep now scans by real row index, not the old `[after,before)` window). Rows of
  a neighbouring field whose name collides with a row index (`{name}_2_…` vs field `{name}_2`) are
  excluded — the index is skipped when `{name}_{i}` resolves to a registered field. Hero exclusivity guard (CONFIG:
  `SITEBRIDGE_HERO_BLOCK`/`SITEBRIDGE_HERO_TOGGLE`, defaults suit one common theme profile, '' disables): setting the
  toggle true on a post whose content carries the hero block → 409 `hero_conflict` (double
  render); setting it false is the sanctioned state on block pages.
  **v1.20** — **block-level field guard**: a field whose group is located ONLY on blocks (every
  location OR-branch has a `block ==` rule; sub-fields walk up via `parent`) is stored in the
  block-comment JSON in `post_content`, not postmeta — `update_field()` used to write an orphan
  meta row and report `reference_ok:true` with the page unchanged. Now refused in preflight: 409
  `block_level_field` naming the group/blocks and pointing at `search_replace_content`; nothing is
  written (all-or-nothing, like unknown selectors). Mixed-location groups (block OR page) and
  undeterminable groups keep the old behavior. Writing block attributes for real (parse block
  JSON, re-serialize with the exact escaping) is scoped separately.
  **v1.22** — **`GET /acf-fields/(?P<post_id>\d+)`**, the read mirror (issue #21). Query:
  `group` (key or title, case-insensitive; 404 `group_not_found` names the groups that ARE
  there), `format` (default false), `verify` (default false). Same `manage_options` gate as the
  write route, so a site is readable the moment the plugin is installed and nothing is published
  to unauthenticated readers — the reason this exists: core REST's `acf` key needs the group's
  "Show in REST API" toggle, a manual per-site click that also makes the values public.
  Returns `groups[]` = every page-level group whose location rules match the post (ACF's own
  matcher via `acf_get_field_groups(['post_id','post_type'])`), each with `fields{name:value}`,
  `keys{name:key}`, `types{name:type}` — values read by **field key** through `get_field()` so
  they travel the `_`-reference rows like the front end (a corrupted reference reads `null` here
  as it renders nothing there); `verify=1` adds `state{}` per field from
  `sitebridge_acf_field_state()`. Unformatted by default so the shape round-trips into the POST
  route (image = attachment ID); `format=1` runs ACF's formatting filters inside a per-group
  try/catch — a fataling theme filter lands as `error` on that group, the request still returns.
  `block_only_groups[]` lists block-only groups (`sitebridge_acf_group_block_only_blocks()`, the
  helper the v1.20 write guard now shares) whose block is actually in the post's content
  (`has_block()`), by key/title/blocks with NO values — those live in block JSON. No allowlist,
  no post-type assumptions: which fields matter is the caller's judgment. Read-only by
  construction (no option/transient/meta writes).
  **v1.22.1** — the canary site read every hero field as `null`: the theme's Hero Banner
  group is a **seamless clone** inside "Pages"/"Problems", and `acf_get_fields(group)` returns
  clone sub-fields with COMPOSITE keys (`field_<clone>_field_<sub>`), which `get_field()` by key
  can't resolve outside ACF's clone-loading context (the same fact the write route refuses to
  write through). Composite-keyed fields are now read **by name** — ACF resolves a name through
  the post's `_{name}` reference row to the real field, prefixed clone or not — and `keys{}`
  reports the REAL key (`sitebridge_acf_real_field()`: last `field_…` segment, when it
  resolves), i.e. what `set_acf_fields` accepts. Non-composite fields are still read by key.
- **Cache purge** (v1.15+): `POST /purge-cache` — optional `url` (path or absolute; per-URL purge
  where the engine supports it) and/or `post_id` (resolves permalink + `clean_post_cache`); neither
  = full-site purge. Detects and fires: WP Engine, Kinsta, W3TC, WP Rocket, WP Super Cache,
  LiteSpeed, SG Optimizer, Breeze, NitroPack (v1.16+), external object cache. Returns
  `{scope, url, detected[], fired[], note}` — empty `detected` means the stale layer is upstream
  (CDN/proxy) and needs a host-level purge; `note` also flags engines where a url-scoped request
  could only fire a full purge. **NitroPack is special**: its drop-in serves pages before WP loads
  and its auto-invalidation only hooks post saves, so options-level changes need this explicit
  purge; the purge calls NitroPack's remote API, so the branch is `try/catch`-guarded — on failure
  (or plugin-installed-but-not-connected) `nitropack` appears in `detected` but not `fired`, and
  the `note` says so. Its per-URL purge is real (local drop-in + remote), so no `partial` there.

- **Capability findings** (v1.18+): `GET sitebridge/v1/capability-findings` — the one route on the
  NEW `sitebridge/v1` namespace (new surface only; `bam/*` stays legacy-frozen). Read-only site
  fingerprint for the connector's `capability_report` tool: environment, hosting signatures,
  plugin inventory (SEO/ACF/builders/cache/security/multilingual), redirect handler + hidden-
  redirect-plugin suspect scan, content-storage classification (raw `get_post_meta()` only — the
  collector NEVER calls `get_field()`, theme value-filters can fatal), empty published pages,
  schema emitters (output-buffer `wp_head` primary, cache-busted self-fetch fallback), nav
  mechanisms, sitemap. The plugin collects, never judges — verdicts live in the connector's
  rulebook. Provably read-only: zero writes/transients, per-request `$wpdb` query monitor ships a
  write count as `read_only_attestation`; rate limiting deliberately omitted (a transient
  throttle would itself write). Sections run in individual try/catch under a 50s deadline —
  failures land in `collection_status.failed_sections`, the run still returns.

- **Scheduled republish** (v1.19+, `sitebridge/v1` namespace): `POST /schedule-republish`,
  `GET /scheduled-republishes`, `DELETE /scheduled-republish/{draft_id}` — stages an existing
  plain staging draft as a **Yoast Duplicate Post** Rewrite & Republish copy of a live post and
  schedules the merge (live URL never goes dark; same post ID/slug/permalink/comments after).
  All DP integration verified against the **4.7 source**: copy meta `_dp_original`,
  `_dp_is_rewrite_republish_copy`, `_dp_creation_date_gmt`; original meta
  `_dp_has_rewrite_republish_copy` (copy ID); merge = `future_to_publish` →
  `Post_Republisher::republish_scheduled_post` → fires `duplicate_post_after_republish` (4.6+)
  → deletes the copy unconditionally (hence `delete_copy_after:false` is refused, 400).
  **The re-dating trap**: DP's merge clones the copy's row — future `post_date` included — onto
  the original, so the module stashes the original's dates on the copy
  (`_sitebridge_restore_post_date{,_gmt}`) and restores them in a
  `duplicate_post_after_republish` hook via **direct `$wpdb->update` on the two date columns**
  (NOT `wp_update_post` — that would round-trip `post_content` through the ACF-block-JSON
  re-normalization and touch `post_modified`, which must stay at merge time so `dateModified`
  moves while `datePublished` doesn't). `preserve_publish_date` defaults **true**; re-dating is
  explicit opt-in. The same hook copies the three Yoast keys explicitly
  (belt-and-braces — 4.7's merge copies all copy meta itself with `use_filters=false`), fires
  the standard cache purge for the target URL (`sitebridge_purge_cache_run()`, extracted from
  the purge route in v1.19), and appends to a capped 50-entry option log
  (`sitebridge_republish_log`) that `GET /scheduled-republishes` returns — how a later session
  confirms a queued batch shipped. The hook is **gated on `_sitebridge_republish_scheduled`**,
  so manual Duplicate Post use is untouched. Preflights (all before any write): draft is
  `draft` (or a sitebridge copy of the same target → reschedule in one call), target is
  `publish`, same post type, `publish_at` future (site tz default, IANA opt-in), draft not
  linked elsewhere, one pending copy per target. Cancel = copy back to `draft`, `_dp_original`
  kept, cron event cleared. A **daily sweep** (`sitebridge_republish_sweep`) republishes any
  copy stuck in `future` >15 min past due via `check_and_publish_future_post()` (the normal
  cron path) and logs it. **Taxonomy wipe defense** (a gap the build spec missed): DP's merge
  sets the original's terms to the COPY's terms for every taxonomy (category cleared first) —
  a genuine DP clone carries the original's terms, but our staging drafts are fresh posts, so
  scheduling mirrors the target's terms onto any taxonomy where the draft has none (only the
  auto-assigned default category counts as none; deliberately chosen draft terms win). Reported
  as `taxonomies_mirrored` in the schedule response.
  **v1.19.1** — the scheduling write now passes **`edit_date => true`**: without it, core's
  `wp_update_post()` discards the dates on a never-published draft (floating
  `post_date_gmt 0000-00-00` — "Drafts shouldn't be assigned a date unless explicitly done so by
  the user"), substitutes "now", and then demotes `future`→`publish` immediately — the copy went
  publicly live at its own URL with no cron event and invisible to the list route (the v1.19.0
  live-acceptance failure on a production site, 2026-09-08). Hardening: after the scheduling write
  the endpoint verifies the copy actually landed in `future`; anything else (any plugin's save
  hook can demote) is rolled back to `draft`, cron cleared, and returned as `schedule_not_future`
  (500) **before** any DP/staging meta is written — `scheduled:true` now guarantees a live
  `future` copy.

Site-/theme-specific tailoring is centralized in the **CONFIG/PROFILE** block at the top of the
file, overridable via `wp-config` constants / filters. Keep new tailoring there, not scattered
through the code.

## Tests

`php tests/nav-acceptance.php` — 89 assertions over the whole nav module, WP/ACF stubbed in-file
(no WordPress, no PHPUnit, no network). Covers remove-item's gates, the byte-for-byte preservation
of untouched siblings, the add/remove round-trip, and regressions on remove-link. Run it after any
nav change. It does NOT replace a live pass on staging — real ACF serialization and the theme's
render are out of its reach.

`php tests/acf-fields-acceptance.php` — 98 assertions over the `/acf-fields` routes with an ACF
storage emulation faithful to real persistence (value rows, `_`-reference rows holding field
keys, repeater count + `{name}_{i}_{sub}` rows, **and ACF's own shrink cleanup** — the stub
deletes rows `[new..old)` for registered sub-fields, as `acf-field-repeater.php::delete_row`
does, which is what makes the v1.17.1 counter behavior testable). Covers the five handoff
acceptance criteria in logic form, reference-row repair (healed + skipped), the hero guard,
all-or-nothing input validation, null normalization, and the stale-row sweep (orphans ACF can't
see, the same-prefix sibling field it must not touch, `clear_stale_rows:false`), and the v1.20
block-level guard (block sub-field + repeater refused with zero meta writes, all-or-nothing,
page-level and mixed-location groups still writable), and (v1.22) the GET route — the stub's
`get_field()` now resolves through the reference rows like the front end (corrupted reference →
null) and rebuilds repeater rows from row meta: raw values + keys/types, every read by key with
`format_value=false`, zero meta writes, `verify` state, block-only group listed only when its
block is in the content, `group` filter by key/title + 404, `format=1` with a fataling filter
degrading to a per-group `error`; (v1.22.1) a clone-flattened group with composite keys — values
read by name, real keys reported, an unresolvable composite reads null and keeps its key — with
the stub's by-name `get_field()` resolving through the reference row as ACF does. Its live
assumptions (sub-field keys resolve individually via `acf_get_field()`; composite keys return
false) were verified against ACF PRO 6.8.4 on a live install 2026-08-13.

`php tests/search-replace-acceptance.php` — 41 assertions over `/search-replace` with a one-row
`$wpdb` and a real ACF-block-JSON fixture (built with `chr(92)` so no tool in the authoring chain
can decode its escapes — see the v1.20 note above; the same client-side decoding bit this very
file while it was being written). Covers byte-exact escape matching + the 40-byte round trip,
`occurrence` (middle-of-3, sequential indexing, out-of-range abort with zero writes, validation,
composition with `expect`), the no-`occurrence` regression, and (v1.21) `near_match` for every
kind — compact / pretty / unescaped / whitespace (NBSP) / combined — plus null on genuine absence,
absence of the key on `found > 0` rows, and presence on an `expect`-aborted row.

`php tests/redirects-acceptance.php` — 59 assertions over the redirects module with an in-memory
options table: the five 2026-11-20 acceptance tests (flatten on insert, resolve to final, loop /
self refusal incl. in-batch loops and all-or-nothing import, normalized matching — slash / www /
case / http(s) / relative / raw and percent-encoded U+FFFC / zero-width / double encoding, other
host NOT matched — and the chains report incl. fixing via re-import), absolute-target storage,
`dry_run` on both writers (zero option writes), the delete warning (`inbound` vs
`flattened_through`), and regressions (invalid regex, in-place update, regex sources never
flatten).

`php tests/schema-normalize-acceptance.php` — 100 assertions over the v1.24 schema normalizer,
driving the real `wp_head` printer against stubbed meta/options: the five spec tests (3×"5" →
5.0/3/5 with numeric ratings; 5/4/5 → 4.7; bare Product → Service; offers + reviews gets aggregateRating, offers alone unchanged; no-Product
pages byte-identical to the v1.23 printer), `@graph` / top-level array / single-object shapes,
the template path, rule-1 edges (10-point scale, unrated, single Review object), invalid JSON
printed unchanged + logged, and zero meta/option writes. (v1.24.1) Rule 2 as a setting: fresh install off (Product unchanged),
upgrade migrated on once and recorded (Service), activation footprint detection, turning it off
restores Product output byte-identically, `bam/v1/settings` GET/POST + validation, filter
override both ways, the settings screen — Rule 1 asserted in every state. The existing sections
run as an upgraded install (setting on). Rule 0: price-less Offer + no reviews → Service (logged),
price-less Offer + 3 reviews → Product with aggregateRating and no `offers`, priced Offer
byte-identical (incl. `priceSpecification.price`, array specs, price 0, AggregateOffer
`lowPrice`), mixed arrays, existing aggregateRating, and the setting off.

`php tests/purge-acceptance.php` — the purge route's NitroPack branch, one subprocess per
`function_exists()`/`defined()` state (present/connected, disconnected, API-throws, legacy
`nitropack_purge()`, absent). The absent scenario doubles as the no-behavior-change check for
non-NitroPack hosts (WP Engine sites must return byte-identical purge responses).

`php tests/republish-acceptance.php` — 82 assertions over the scheduled-republish module, two
subprocess scenarios (main, no-Duplicate-Post). The stub carries a real add_action/do_action
dispatcher plus a mini-emulation of DP 4.7's scheduled-republish flow that faithfully reproduces
the re-dating trap (the merge clones the copy's dates onto the original), so the date restore is
asserted against the actual clobber. Since v1.19.1 the `wp_update_post` stub also emulates the
two core date rules that hid the v1.19.0 scheduling bug — floating-date drafts have their dates
cleared unless `edit_date` is passed, and a `future` post whose date isn't past "now:59" is
demoted straight to `publish` — and the draft fixtures carry the realistic
`post_date_gmt 0000-00-00` a never-published `create_post` draft actually has. Covers every
preflight, schedule/reschedule/cancel, the merge (content swapped, slug/ID/publish-date kept,
modified moved, Yoast landed, copy deleted, log written), the opt-in re-dating path, list +
past_due, the sweep, and the v1.19.1 rollback hardening (a demoted copy → `schedule_not_future`,
nothing staged). Its live assumptions (DP 4.7 meta keys and hook order) were read from the 4.7
source 2026-09-08; the spec's live acceptance pass on one real post is still the release gate.

`php tests/capability-acceptance.php` — 96 assertions over the capability-findings route, five
subprocess scenarios (profile-a-shaped, no-ACF, builder, schema-fetch fallback, section failure).
Every scenario asserts read-only at the SQL/options layer and that `get_field()` is never called.
Its live assumptions (real query log shows zero writes; pre-audit diffs on two production sites) are the
release acceptance pass.

## Self-updater

`pre_set_site_transient_update_plugins` → polls `api.github.com/repos/{SITEBRIDGE_GH_REPO}/releases/latest`,
offers the release's `.zip` asset, renames the unpacked `repo-tag/` dir to the plugin slug.
`SITEBRIDGE_GH_REPO = 'bam-adv/sitebridge-ai'`. Runs for manual AND background auto-updates.

The release lookup is cached 6 hours (`sitebridge_latest_release` transient). **v1.19.2**: a
signature refusal deletes that transient, so once the operator publishes a corrected release
the next update check re-polls GitHub fresh — the admin notice's "confirm the release .zip is
signed, then retry" actually works. Before this, a retry kept hitting the cached (broken)
release listing for up to 6 hours (bit a production site during the 2026-09-09 v1.19.0→v1.19.1
incident). No test touches the updater yet; if one ever does, cover this cache-bust.

### Signed releases (required since v1.11.0)

Every release `.zip` is verified against the embedded Ed25519 public key (`SITEBRIDGE_UPDATE_PUBKEY`)
in an `upgrader_pre_download` hook **before install** (`sodium_crypto_sign_verify_detached`). A
missing / invalid / unverifiable signature is **refused** (fail-closed) with an admin notice +
`error_log`; the source-zipball fallback carries no `.sig`, so it's refused too. The **private key is
held offline** by the maintainer (password manager) — never in this repo or CI. (A checksum published
in the same release would not help: whoever can publish the zip can publish its checksum; only a
signature they can't forge defends a compromised release channel.)

**To cut a release (v1.11.0 onward):**
1. Bump `Version:` (header) + `SITEBRIDGE_VERSION`.
2. Build the plugin `.zip` (must unpack to a `sitebridge-ai/` directory).
3. Sign it: `SB_SIGN_KEY='<base64 secret from your password manager>' scripts/sign-release.sh sitebridge-ai.zip` → writes `sitebridge-ai.zip.sig`.
4. Publish the GitHub release with **both** `sitebridge-ai.zip` and `sitebridge-ai.zip.sig` attached.

Every release from v1.11.0 on **must** be signed or sites refuse it. Existing v1.10.0 installs upgrade
to v1.11.0 without verification (old updater) — that's the graceful cutover; they verify everything
after. **Key rotation:** ship a release carrying a new `SITEBRIDGE_UPDATE_PUBKEY`, **signed with the
old key** (that's what installed sites verify against), then sign all later releases with the new
private key. Done once so far — **v1.22.2 (2026-10-27)**: the original key was exposed in a chat
transcript; v1.22.2 is the last release signed with it, v1.22.3+ verify against the new key. A site
that skips v1.22.2 (e.g. installed fresh from an older zip) will refuse everything after it until
it is manually updated to ≥1.22.2.

## Deployment / fleet — intentionally NOT listed here

This plugin is host-agnostic and runs on whatever sites/environments it's installed on (WP Engine,
Kinsta, staging, new dealerships, …). That roster — domains, hosting, SSH slugs — **changes over
time, so it is deliberately not hardcoded in this repo.** For the current live roster, enumerate it
from the connector's **`list_sites`** (the source of truth). Any host-specific access detail (e.g.
WP Engine SSH slug conventions) belongs with fleet operations, not with the plugin code.
