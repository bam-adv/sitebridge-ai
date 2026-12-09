<?php
/**
 * Plugin Name: SiteBridge AI
 * Plugin URI:  https://github.com/bam-adv/sitebridge-ai
 * Update URI:  https://github.com/bam-adv/sitebridge-ai
 * Description: Bridges AI tooling (the wp-mcp-hosted connector) to any WordPress site — JSON-LD schema, desktop ACF navigation, and managed redirects, all over REST. Self-updates from GitHub releases.
 * Version:     1.24.1
 * Author:      Devon Moore
 * Text Domain: sitebridge-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

/* ============================================================================
 * CONFIG / PROFILE  (the per-client / per-theme tailoring layer)
 * ----------------------------------------------------------------------------
 * Everything site- or theme-specific lives here so the rest of the plugin stays
 * generic. Override any of these via wp-config constants or the filters noted.
 *
 * NOTE: the *string values* below (the `bam/...` REST namespaces and the
 * `_bam_*` / `bam_*` storage keys) are intentionally preserved so this version
 * is a drop-in replacement — the deployed connector and the schema/redirect data
 * already on live sites keep working untouched. They can be renamed later in a
 * coordinated connector update + data migration. The constant *names* are
 * SiteBridge-branded; only their values stay legacy.
 * ========================================================================== */

define( 'SITEBRIDGE_VERSION', '1.24.1' );

// --- Self-update source: set this to your GitHub "owner/repo" ----------------
if ( ! defined( 'SITEBRIDGE_GH_REPO' ) ) {
	define( 'SITEBRIDGE_GH_REPO', 'bam-adv/sitebridge-ai' );
}

// --- Release signature verification (Ed25519 / libsodium) --------------------
// PUBLIC key only. Each release .zip is signed with the matching PRIVATE key,
// which is held offline by the maintainer and never lives in this repo. The
// updater refuses to install any release whose .zip does not verify against
// this key (fail-closed). Key rotation = ship a release carrying the new public
// key here, SIGNED WITH THE OLD KEY (sites verify it with the key they have),
// then sign all later releases with the new key.
//
// Rotated 2026-10-27 (v1.22.2): the previous key was exposed in a chat
// transcript during the v1.22.0 release. v1.22.2 is the last release signed
// with it; v1.22.3+ must verify against this key.
const SITEBRIDGE_UPDATE_PUBKEY = 'wyqOSyyz1b6q9WHI1q7T0+4jnC54bBWpJO2ovTeWmd4=';

// --- Schema storage (kept as legacy keys for data compatibility) -------------
const SITEBRIDGE_SCHEMA_META_KEY        = '_bam_schema_jsonld';
const SITEBRIDGE_SCHEMA_TEMPLATE_PREFIX = 'bam_schema_template_';

// --- Schema render-time normalizer (v1.24) -----------------------------------
// Rewrites Product nodes in the PRINTED JSON-LD only (stored data untouched):
// synthesizes aggregateRating from reviews, and turns a bare Product (no
// offers / review / aggregateRating) into a Service. Set to false in wp-config
// to print stored schema verbatim, as before v1.24.
if ( ! defined( 'SITEBRIDGE_SCHEMA_NORMALIZE' ) ) define( 'SITEBRIDGE_SCHEMA_NORMALIZE', true );
// Rule 2 (bare Product → Service) is a per-site setting since v1.24.1; Rule 1
// (aggregateRating from on-page reviews) stays always on. Stored as '1'/'0' in
// this option; edited on SiteBridge AI → Settings or via bam/v1/settings;
// overridable in code with the `sitebridge_schema_product_to_service` filter.
// New installs default OFF; installs upgrading from ≤1.24.0 are migrated ON
// once (recorded in SITEBRIDGE_MIGRATIONS_OPTION) so their output is unchanged.
const SITEBRIDGE_OPT_PRODUCT_TO_SERVICE = 'sitebridge_schema_product_to_service';
const SITEBRIDGE_MIGRATIONS_OPTION      = 'sitebridge_migrations';
const SITEBRIDGE_MIGRATION_P2S          = '1.24.1-schema-product-to-service';
// @type values that count as "the page's LocalBusiness" when a Product becomes
// a Service (its @id becomes the Service's provider). Filter:
// `sitebridge_schema_provider_types`.
const SITEBRIDGE_SCHEMA_PROVIDER_TYPES = array(
	'LocalBusiness', 'HomeAndConstructionBusiness', 'HVACBusiness', 'Plumber', 'Electrician',
	'GeneralContractor', 'RoofingContractor', 'HousePainter', 'Locksmith', 'MovingCompany',
	'AutomotiveBusiness', 'AutoDealer', 'AutoRepair', 'ProfessionalService', 'Store',
);

// --- Navigation (Profile A v4 theme profile) ----------------------------------
if ( ! defined( 'SITEBRIDGE_NAV_OPTION_ID' ) )     define( 'SITEBRIDGE_NAV_OPTION_ID', 'option' );
if ( ! defined( 'SITEBRIDGE_NAV_FIELD' ) )         define( 'SITEBRIDGE_NAV_FIELD', 'main_nav_settings_version_2' );
if ( ! defined( 'SITEBRIDGE_NAV_VERSION_FIELD' ) ) define( 'SITEBRIDGE_NAV_VERSION_FIELD', 'main_nav_version' );

// --- Redirects (kept as legacy option key for data compatibility) ------------
if ( ! defined( 'SITEBRIDGE_REDIRECTS_OPTION' ) )  define( 'SITEBRIDGE_REDIRECTS_OPTION', 'bam_redirects' );

// --- Hero exclusivity (Profile A v4 theme profile) -----------------------------
// A page renders its hero EITHER from an acf/hero-banner block in post_content
// OR from the page-level meta-box group toggled by show_hero_banner. Both at
// once double-renders the hero, so /acf-fields refuses to set the toggle true
// on a page that already carries the block. Set either constant to '' in
// wp-config to disable the guard on themes without this pattern.
if ( ! defined( 'SITEBRIDGE_HERO_BLOCK' ) )  define( 'SITEBRIDGE_HERO_BLOCK', 'acf/hero-banner' );
if ( ! defined( 'SITEBRIDGE_HERO_TOGGLE' ) ) define( 'SITEBRIDGE_HERO_TOGGLE', 'show_hero_banner' );

// --- REST namespaces (kept legacy so the deployed connector keeps working) ---
const SITEBRIDGE_NS        = 'bam/v1';
const SITEBRIDGE_SCHEMA_NS = 'bam-schema/v1';

/* ============================================================================
 * SELF-UPDATER  — checks GitHub Releases and feeds WordPress' update system,
 * so each site can one-click (or auto) update. Publish a GitHub Release with a
 * tag like v1.7.0 (and ideally attach the built zip as a release asset).
 * ========================================================================== */

add_filter( 'pre_set_site_transient_update_plugins', 'sitebridge_check_for_update' );
function sitebridge_check_for_update( $transient ) {
	if ( empty( $transient->checked ) ) {
		return $transient;
	}
	$release = sitebridge_get_latest_release();
	if ( ! $release || empty( $release->tag_name ) ) {
		return $transient;
	}
	$latest = ltrim( $release->tag_name, 'vV' );
	if ( version_compare( $latest, SITEBRIDGE_VERSION, '>' ) ) {
		// Use the signed release .zip asset — verified before install (see
		// sitebridge_verify_before_download). Fall back to the zipball only so an
		// update is still offered; it has no .sig and will be refused.
		$package = sitebridge_release_asset( $release, '.zip' );
		if ( $package === '' && ! empty( $release->zipball_url ) ) {
			$package = $release->zipball_url;
		}
		$file = plugin_basename( __FILE__ );
		$transient->response[ $file ] = (object) array(
			'slug'        => dirname( $file ),
			'plugin'      => $file,
			'new_version' => $latest,
			'package'     => $package,
			'url'         => 'https://github.com/' . SITEBRIDGE_GH_REPO,
		);
	}
	return $transient;
}

function sitebridge_get_latest_release() {
	$cached = get_transient( 'sitebridge_latest_release' );
	if ( $cached !== false ) {
		return $cached;
	}
	$resp = wp_remote_get(
		'https://api.github.com/repos/' . SITEBRIDGE_GH_REPO . '/releases/latest',
		array(
			'timeout' => 15,
			'headers' => array(
				'Accept'     => 'application/vnd.github+json',
				'User-Agent' => 'SiteBridge-AI',
			),
		)
	);
	if ( is_wp_error( $resp ) || wp_remote_retrieve_response_code( $resp ) !== 200 ) {
		return false;
	}
	$data = json_decode( wp_remote_retrieve_body( $resp ) );
	set_transient( 'sitebridge_latest_release', $data, 6 * HOUR_IN_SECONDS );
	return $data;
}

// GitHub source zipballs unpack to "repo-tag/"; rename to the plugin's real slug.
add_filter( 'upgrader_source_selection', 'sitebridge_fix_update_folder', 10, 4 );
function sitebridge_fix_update_folder( $source, $remote_source, $upgrader, $hook_extra ) {
	if ( empty( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== plugin_basename( __FILE__ ) ) {
		return $source;
	}
	global $wp_filesystem;
	$desired = trailingslashit( $remote_source ) . dirname( plugin_basename( __FILE__ ) ) . '/';
	if ( $source === $desired || ! $wp_filesystem ) {
		return $source;
	}
	return $wp_filesystem->move( $source, $desired ) ? $desired : $source;
}

// Opt this plugin into automatic background updates on every site — no per-site
// toggle needed. Install once; thereafter each site auto-applies new GitHub
// releases on its own update cron. Remove this filter if you ever want manual control.
add_filter( 'auto_update_plugin', function ( $update, $item ) {
	if ( isset( $item->plugin ) && $item->plugin === plugin_basename( __FILE__ ) ) {
		return true;
	}
	return $update;
}, 10, 2 );

/* ----------------------------------------------------------------------------
 * Release signature verification — refuse to install any release whose .zip
 * does not verify against SITEBRIDGE_UPDATE_PUBKEY. Runs for BOTH manual and
 * background auto-updates (upgrader_pre_download fires for both). Fail-closed:
 * a missing/bad/unverifiable signature aborts the install and logs a notice.
 * -------------------------------------------------------------------------- */

// Find a release asset URL whose name ends with $suffix (e.g. '.zip', '.sig').
function sitebridge_release_asset( $release, $suffix ) {
	if ( empty( $release->assets ) || ! is_array( $release->assets ) ) {
		return '';
	}
	$suffix = strtolower( $suffix );
	foreach ( $release->assets as $asset ) {
		if ( ! empty( $asset->name ) && ! empty( $asset->browser_download_url )
			&& substr( strtolower( $asset->name ), -strlen( $suffix ) ) === $suffix ) {
			return $asset->browser_download_url;
		}
	}
	return '';
}

add_filter( 'upgrader_pre_download', 'sitebridge_verify_before_download', 10, 4 );
function sitebridge_verify_before_download( $reply, $package, $upgrader, $hook_extra = array() ) {
	// Only gate OUR plugin's update; leave everything else to WordPress.
	if ( empty( $hook_extra['plugin'] ) || $hook_extra['plugin'] !== plugin_basename( __FILE__ ) ) {
		return $reply;
	}

	$refuse = function ( $why ) {
		error_log( 'SiteBridge AI: update refused — ' . $why );
		set_transient( 'sitebridge_update_sig_error', $why, DAY_IN_SECONDS );
		// Bust the 6-hour release cache: the refusal usually means the release
		// itself is bad (missing/unsigned asset), and the operator's fix — a
		// corrected release on GitHub — must be visible on the next check, not
		// after the cache expires (bit a production site in the v1.19.0 incident).
		delete_transient( 'sitebridge_latest_release' );
		return new WP_Error( 'sitebridge_bad_signature', 'SiteBridge AI update refused: ' . $why );
	};

	if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
		return $refuse( 'PHP libsodium is unavailable, so the release signature cannot be verified.' );
	}
	$pubkey = base64_decode( SITEBRIDGE_UPDATE_PUBKEY, true );
	if ( $pubkey === false || strlen( $pubkey ) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ) {
		return $refuse( 'the embedded public key is invalid.' );
	}

	$release = sitebridge_get_latest_release();
	$sig_url = $release ? sitebridge_release_asset( $release, '.zip.sig' ) : '';
	if ( $sig_url === '' && $release ) {
		$sig_url = sitebridge_release_asset( $release, '.sig' );
	}
	if ( $sig_url === '' ) {
		return $refuse( 'no ".sig" signature asset was found on the release.' );
	}

	if ( ! function_exists( 'download_url' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	$zip = download_url( $package );
	if ( is_wp_error( $zip ) ) {
		return $refuse( 'could not download the release package: ' . $zip->get_error_message() );
	}

	$resp = wp_remote_get( $sig_url, array(
		'timeout' => 15,
		'headers' => array( 'User-Agent' => 'SiteBridge-AI' ),
	) );
	if ( is_wp_error( $resp ) || wp_remote_retrieve_response_code( $resp ) !== 200 ) {
		@unlink( $zip );
		return $refuse( 'could not download the signature asset.' );
	}
	$sig = base64_decode( trim( wp_remote_retrieve_body( $resp ) ), true );
	if ( $sig === false || strlen( $sig ) !== SODIUM_CRYPTO_SIGN_BYTES ) {
		@unlink( $zip );
		return $refuse( 'the signature asset is malformed.' );
	}

	$bytes = file_get_contents( $zip );
	if ( $bytes === false || ! sodium_crypto_sign_verify_detached( $sig, $bytes, $pubkey ) ) {
		@unlink( $zip );
		return $refuse( 'the release .zip did NOT verify against the embedded public key (tampered or unsigned).' );
	}

	// Verified — hand WordPress the local file; it skips its own download.
	delete_transient( 'sitebridge_update_sig_error' );
	return $zip;
}

// Surface a refused update to admins (the background updater is otherwise silent).
add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'update_plugins' ) ) {
		return;
	}
	$why = get_transient( 'sitebridge_update_sig_error' );
	if ( $why ) {
		echo '<div class="notice notice-error"><p><strong>SiteBridge AI:</strong> an automatic update was refused — '
			. esc_html( $why )
			. ' The plugin was <strong>not</strong> updated. Confirm the release .zip is signed, then retry.</p></div>';
	}
} );

/* ============================================================================
 * SCHEMA MODULE  (JSON-LD per-post meta + per-post-type templates)
 * ========================================================================== */

add_action( 'init', function () {
	$post_types = get_post_types( array( 'show_in_rest' => true ), 'names' );
	foreach ( $post_types as $post_type ) {
		add_post_type_support( $post_type, 'custom-fields' );
		register_post_meta( $post_type, SITEBRIDGE_SCHEMA_META_KEY, array(
			'type'          => 'string',
			'single'        => true,
			'show_in_rest'  => true,
			'auth_callback' => function () { return current_user_can( 'edit_posts' ); },
		) );
	}
}, 999 );

function sitebridge_schema_clean_empty( $data ) {
	if ( is_array( $data ) ) {
		$is_assoc = array_keys( $data ) !== range( 0, count( $data ) - 1 );
		if ( $is_assoc ) {
			foreach ( $data as $k => $v ) {
				$cleaned = sitebridge_schema_clean_empty( $v );
				if ( $cleaned === '' || $cleaned === null || ( is_array( $cleaned ) && empty( $cleaned ) ) ) {
					unset( $data[ $k ] );
				} else {
					$data[ $k ] = $cleaned;
				}
			}
		} else {
			$out = array();
			foreach ( $data as $v ) {
				$cleaned = sitebridge_schema_clean_empty( $v );
				if ( $cleaned !== '' && $cleaned !== null && ! ( is_array( $cleaned ) && empty( $cleaned ) ) ) {
					$out[] = $cleaned;
				}
			}
			$data = $out;
		}
	}
	return $data;
}

function sitebridge_schema_render_template( $template, $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post ) {
		return '';
	}
	$featured_image_id  = get_post_thumbnail_id( $post_id );
	$featured_image_url = $featured_image_id ? wp_get_attachment_image_url( $featured_image_id, 'full' ) : '';
	$yoast_desc  = get_post_meta( $post_id, '_yoast_wpseo_metadesc', true );
	$raw_excerpt = $post->post_excerpt ? $post->post_excerpt : wp_trim_words( wp_strip_all_tags( $post->post_content ), 30 );
	$description = $yoast_desc ? $yoast_desc : $raw_excerpt;
	$author      = get_user_by( 'id', $post->post_author );
	$author_name = $author ? $author->display_name : '';

	$values = array(
		'title'          => html_entity_decode( $post->post_title, ENT_QUOTES, 'UTF-8' ),
		'url'            => get_permalink( $post_id ),
		'date_published' => mysql2date( 'c', $post->post_date_gmt, false ),
		'date_modified'  => mysql2date( 'c', $post->post_modified_gmt, false ),
		'excerpt'        => wp_strip_all_tags( $raw_excerpt ),
		'description'    => wp_strip_all_tags( $description ),
		'featured_image' => $featured_image_url ? $featured_image_url : '',
		'author_name'    => $author_name,
		'post_id'        => (string) $post_id,
	);
	foreach ( $values as $key => $val ) {
		$encoded  = json_encode( (string) $val, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$escaped  = substr( $encoded, 1, -1 );
		$template = str_replace( '{{' . $key . '}}', $escaped, $template );
	}
	$decoded = json_decode( $template, true );
	if ( json_last_error() === JSON_ERROR_NONE ) {
		$template = json_encode( sitebridge_schema_clean_empty( $decoded ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
	return $template;
}

add_action( 'wp_head', 'sitebridge_schema_print_head', 20 );
function sitebridge_schema_print_head() {
	if ( ! is_singular() ) {
		return;
	}
	$post_id = get_queried_object_id();
	$jsonld  = get_post_meta( $post_id, SITEBRIDGE_SCHEMA_META_KEY, true );
	if ( empty( $jsonld ) ) {
		$template = get_option( SITEBRIDGE_SCHEMA_TEMPLATE_PREFIX . get_post_type( $post_id ), '' );
		if ( ! empty( $template ) ) {
			$jsonld = sitebridge_schema_render_template( $template, $post_id );
		}
	}
	if ( empty( $jsonld ) ) {
		return;
	}
	if ( SITEBRIDGE_SCHEMA_NORMALIZE ) {
		$jsonld = sitebridge_schema_normalize( $jsonld, $post_id );
	}
	$safe = str_replace( '</', '<\/', $jsonld );
	echo "\n<script type=\"application/ld+json\" class=\"sitebridge-schema\">\n" . $safe . "\n</script>\n";
}

/* ----------------------------------------------------------------------------
 * Render-time normalizer (v1.24). Applied to the final JSON-LD string — per-post
 * _bam_schema_jsonld or a rendered post-type template — just before printing.
 * Never writes: stored meta/options and the REST payloads are unchanged.
 *
 * Nodes considered: a single top-level object, each element of a top-level
 * array, and each element of any of those nodes' @graph. A node is a Product
 * when its @type is "Product" or an array containing "Product".
 *
 *  - Rule 0 (v1.24.1), every Product, before the rules below: drop each Offer
 *    in `offers` (single object or array) that has neither `price` nor
 *    `priceSpecification.price` (priceSpecification may be an array: any
 *    element with a price counts). An AggregateOffer counts as priced by
 *    `lowPrice`. A price of 0 is a price. Non-object entries are kept. If
 *    nothing is left, the `offers` key is removed; a surviving array stays an
 *    array. Each drop is error_log'ged. Priced offers are never touched.
 *  - aggregateRating present (non-empty) → no further rules.
 *  - review non-empty, no aggregateRating (offers or not — Google's "Multiple
 *    reviews without aggregateRating" fires either way) → every reviewRating.ratingValue and
 *    .bestRating cast to a number; aggregateRating appended: ratingValue = mean
 *    rounded to 1 decimal, reviewCount = reviews averaged, bestRating = 5.
 *    Skipped (casts still applied) when no review has a numeric rating, or a
 *    review declares a bestRating other than 5 (a mean across scales would be
 *    a false rating).
 *  - Rule 2, only when sitebridge_schema_product_to_service_enabled() (per-site
 *    setting, v1.24.1) — none of offers / review / aggregateRating, @type
 *    exactly Product →
 *    Service: @id "#product" → "#service"; name, url, brand, description,
 *    image kept; serviceType = name; provider = {"@id": first LocalBusiness-
 *    type node's @id in the same document} (omitted when there is none);
 *    everything else, mainEntityOfPage included, dropped.
 *
 * If nothing changes, the ORIGINAL string is returned byte-for-byte (no
 * re-encode), so pages without an affected Product print exactly as before.
 * Invalid JSON is returned unchanged and logged.
 * ------------------------------------------------------------------------- */
function sitebridge_schema_normalize( $jsonld, $post_id = 0 ) {
	if ( ! is_string( $jsonld ) || trim( $jsonld ) === '' ) {
		return $jsonld;
	}
	// Objects decode as stdClass so {} vs [] and key order survive a re-encode.
	$data = json_decode( $jsonld );
	if ( json_last_error() !== JSON_ERROR_NONE ) {
		error_log( sprintf(
			'SiteBridge AI: schema on post %d is not valid JSON (%s) — printed unchanged, not normalized.',
			(int) $post_id,
			json_last_error_msg()
		) );
		return $jsonld;
	}

	// Collect node references (top-level object / array elements / @graph).
	$nodes = array();
	$tops  = is_array( $data ) ? $data : array( $data );
	foreach ( $tops as $top ) {
		if ( ! is_object( $top ) ) {
			continue;
		}
		$nodes[] = $top;
		if ( isset( $top->{'@graph'} ) && is_array( $top->{'@graph'} ) ) {
			foreach ( $top->{'@graph'} as $g ) {
				if ( is_object( $g ) ) {
					$nodes[] = $g;
				}
			}
		}
	}

	$to_service  = sitebridge_schema_product_to_service_enabled();
	$provider_id = $to_service ? sitebridge_schema_find_provider_id( $nodes ) : '';
	$changed     = false;
	$replace     = array(); // spl_object_id(old Product) => new Service node

	foreach ( $nodes as $node ) {
		$types = isset( $node->{'@type'} ) ? (array) $node->{'@type'} : array();
		if ( ! in_array( 'Product', $types, true ) ) {
			continue;
		}
		$changed = sitebridge_schema_drop_priceless_offers( $node, $post_id ) || $changed; // Rule 0
		if ( sitebridge_schema_has( $node, 'aggregateRating' ) ) {
			continue; // the only thing that skips Rule 1
		}
		if ( sitebridge_schema_has( $node, 'review' ) ) {
			$changed = sitebridge_schema_add_aggregate( $node ) || $changed; // Rule 1, offers or not
			continue;
		}
		if ( $to_service && ! sitebridge_schema_has( $node, 'offers' ) && $types === array( 'Product' ) ) { // offers blocks Rule 2 only
			$replace[ spl_object_id( $node ) ] = sitebridge_schema_product_to_service( $node, $provider_id );
			$changed = true;
		}
	}

	if ( ! $changed ) {
		return $jsonld;
	}

	if ( $replace ) {
		$swap = function ( $n ) use ( $replace ) {
			return ( is_object( $n ) && isset( $replace[ spl_object_id( $n ) ] ) ) ? $replace[ spl_object_id( $n ) ] : $n;
		};
		$fix_graph = function ( $top ) use ( $swap ) {
			if ( is_object( $top ) && isset( $top->{'@graph'} ) && is_array( $top->{'@graph'} ) ) {
				$top->{'@graph'} = array_map( $swap, $top->{'@graph'} );
			}
			return $top;
		};
		if ( is_array( $data ) ) {
			$data = array_map( $fix_graph, array_map( $swap, $data ) );
		} else {
			$data = $fix_graph( $swap( $data ) );
		}
	}

	$out = json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
	if ( $out === false ) {
		error_log( sprintf( 'SiteBridge AI: schema on post %d could not be re-encoded (%s) — printed unchanged.', (int) $post_id, json_last_error_msg() ) );
		return $jsonld;
	}
	return $out;
}

/** True when an Offer carries a price (see Rule 0 in the normalize docblock). */
function sitebridge_schema_offer_has_price( $offer ) {
	if ( sitebridge_schema_has( $offer, 'price' ) ) {
		return true;
	}
	$types = isset( $offer->{'@type'} ) ? (array) $offer->{'@type'} : array();
	if ( in_array( 'AggregateOffer', $types, true ) && sitebridge_schema_has( $offer, 'lowPrice' ) ) {
		return true;
	}
	if ( isset( $offer->priceSpecification ) ) {
		$specs = is_array( $offer->priceSpecification ) ? $offer->priceSpecification : array( $offer->priceSpecification );
		foreach ( $specs as $spec ) {
			if ( is_object( $spec ) && sitebridge_schema_has( $spec, 'price' ) ) {
				return true;
			}
		}
	}
	return false;
}

/** Rule 0. Mutates $node; returns true when an Offer was dropped. */
function sitebridge_schema_drop_priceless_offers( $node, $post_id ) {
	if ( ! isset( $node->offers ) ) {
		return false;
	}
	$is_list = is_array( $node->offers );
	$offers  = $is_list ? $node->offers : array( $node->offers );
	$kept    = array();
	$dropped = 0;
	foreach ( $offers as $offer ) {
		if ( is_object( $offer ) && ! sitebridge_schema_offer_has_price( $offer ) ) {
			$dropped++;
		} else {
			$kept[] = $offer;
		}
	}
	if ( $dropped === 0 ) {
		return false;
	}
	if ( ! $kept ) {
		unset( $node->offers );
	} else {
		$node->offers = $is_list ? $kept : $kept[0];
	}
	$label = isset( $node->{'@id'} ) && is_string( $node->{'@id'} ) ? $node->{'@id'} : ( isset( $node->name ) && is_string( $node->name ) ? '"' . $node->name . '"' : '(no @id or name)' );
	error_log( sprintf(
		'SiteBridge AI: schema on post %d — dropped %d price-less Offer(s) from Product %s (%s).',
		(int) $post_id,
		$dropped,
		$label,
		$kept ? count( $kept ) . ' priced offer(s) kept' : 'offers key removed'
	) );
	return true;
}

/** A property is present when set and not null / "" / [] / {}. */
function sitebridge_schema_has( $node, $prop ) {
	if ( ! isset( $node->$prop ) ) {
		return false;
	}
	$v = $node->$prop;
	return ! ( $v === '' || $v === array() || ( is_object( $v ) && ! get_object_vars( $v ) ) );
}

/** "5" → 5, "4.5" → 4.5; anything non-numeric is returned as-is. */
function sitebridge_schema_num( $v ) {
	if ( is_int( $v ) || is_float( $v ) ) {
		return $v;
	}
	if ( is_string( $v ) && is_numeric( trim( $v ) ) ) {
		return trim( $v ) + 0;
	}
	return $v;
}

/** Rule 1. Mutates $node; returns true when anything changed. */
function sitebridge_schema_add_aggregate( $node ) {
	$reviews = is_array( $node->review ) ? $node->review : array( $node->review ); // a single Review object is legal JSON-LD
	$changed = false;
	$ratings = array();
	$scale_ok = true;
	foreach ( $reviews as $review ) {
		if ( ! is_object( $review ) || ! isset( $review->reviewRating ) || ! is_object( $review->reviewRating ) ) {
			continue;
		}
		$rr = $review->reviewRating;
		foreach ( array( 'ratingValue', 'bestRating' ) as $k ) {
			if ( isset( $rr->$k ) ) {
				$num = sitebridge_schema_num( $rr->$k );
				if ( $num !== $rr->$k ) {
					$rr->$k  = $num;
					$changed = true;
				}
			}
		}
		if ( isset( $rr->bestRating ) ) {
			$best_is_num = is_int( $rr->bestRating ) || is_float( $rr->bestRating );
			if ( ! $best_is_num || (float) $rr->bestRating !== 5.0 ) {
				$scale_ok = false;
			}
		}
		if ( isset( $rr->ratingValue ) && ( is_int( $rr->ratingValue ) || is_float( $rr->ratingValue ) ) ) {
			$ratings[] = $rr->ratingValue;
		}
	}
	if ( $ratings && $scale_ok ) {
		$node->aggregateRating = (object) array(
			'@type'       => 'AggregateRating',
			'ratingValue' => round( array_sum( $ratings ) / count( $ratings ), 1 ),
			'reviewCount' => count( $ratings ),
			'bestRating'  => 5,
		);
		$changed = true;
	}
	return $changed;
}

/** Rule 2. Returns a new Service node; the Product node is not mutated. */
function sitebridge_schema_product_to_service( $node, $provider_id ) {
	$svc = new stdClass();
	if ( isset( $node->{'@context'} ) ) {
		$svc->{'@context'} = $node->{'@context'};
	}
	$svc->{'@type'} = 'Service';
	if ( isset( $node->{'@id'} ) ) {
		$id = $node->{'@id'};
		$svc->{'@id'} = ( is_string( $id ) && substr( $id, -8 ) === '#product' ) ? substr( $id, 0, -8 ) . '#service' : $id;
	}
	foreach ( array( 'name', 'url', 'brand', 'description', 'image' ) as $k ) {
		if ( isset( $node->$k ) ) {
			$svc->$k = $node->$k;
		}
	}
	if ( isset( $node->name ) && is_string( $node->name ) && $node->name !== '' ) {
		$svc->serviceType = $node->name;
	}
	if ( $provider_id !== '' ) {
		$svc->provider = (object) array( '@id' => $provider_id );
	}
	return $svc;
}

/** @id of the first LocalBusiness-type node in the document, or ''. */
function sitebridge_schema_find_provider_id( array $nodes ) {
	$wanted = (array) apply_filters( 'sitebridge_schema_provider_types', SITEBRIDGE_SCHEMA_PROVIDER_TYPES );
	foreach ( $nodes as $node ) {
		$types = isset( $node->{'@type'} ) ? (array) $node->{'@type'} : array();
		if ( array_intersect( $types, $wanted ) && isset( $node->{'@id'} ) && is_string( $node->{'@id'} ) && $node->{'@id'} !== '' ) {
			return $node->{'@id'};
		}
	}
	return '';
}

/* ----------------------------------------------------------------------------
 * Rule 2 per-site setting (v1.24.1): storage, filter, one-time migration.
 * ------------------------------------------------------------------------- */

/** The site's stored value (option '1' = on). Missing → off, the new-install default. */
function sitebridge_schema_product_to_service_stored() {
	return (string) get_option( SITEBRIDGE_OPT_PRODUCT_TO_SERVICE, '0' ) === '1';
}

/** The value the normalizer uses: stored value, then the filter (code wins). */
function sitebridge_schema_product_to_service_enabled() {
	return (bool) apply_filters( 'sitebridge_schema_product_to_service', sitebridge_schema_product_to_service_stored() );
}

function sitebridge_migrations_done() {
	$m = get_option( SITEBRIDGE_MIGRATIONS_OPTION, array() );
	return is_array( $m ) ? $m : array();
}

function sitebridge_migration_record( $id, array $info ) {
	$m        = sitebridge_migrations_done();
	$m[ $id ] = array_merge( array( 'ran_at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'plugin_version' => SITEBRIDGE_VERSION ), $info );
	update_option( SITEBRIDGE_MIGRATIONS_OPTION, $m, true );
}

/**
 * Apply the Rule 2 migration once. $context 'upgrade' turns the setting ON
 * (keeps ≤1.24.0 output unchanged); 'fresh_install' sets it OFF. A value that
 * already exists (someone set it) is never overwritten — only recorded.
 */
function sitebridge_migrate_product_to_service( $context ) {
	if ( isset( sitebridge_migrations_done()[ SITEBRIDGE_MIGRATION_P2S ] ) ) {
		return false;
	}
	$existing = get_option( SITEBRIDGE_OPT_PRODUCT_TO_SERVICE, null );
	if ( $existing === null ) {
		update_option( SITEBRIDGE_OPT_PRODUCT_TO_SERVICE, $context === 'fresh_install' ? '0' : '1', true );
	}
	sitebridge_migration_record( SITEBRIDGE_MIGRATION_P2S, array(
		'context'            => $context,
		'kept_existing'      => $existing !== null,
		'product_to_service' => sitebridge_schema_product_to_service_stored(),
	) );
	return true;
}

/**
 * Upgrade path. Releases ≤1.24.0 store no version marker, so an upgrade is
 * recognised by ORDER: an update replaces the files of an already-active
 * plugin without firing the activation hook, so the first load of this code
 * reaches init with the migration unrecorded → 'upgrade' (ON). A fresh
 * activation records the migration first (activation hook below), so this
 * branch never runs for it. Cost once recorded: one autoloaded option read.
 */
add_action( 'init', 'sitebridge_run_migrations', 1 );
function sitebridge_run_migrations() {
	sitebridge_migrate_product_to_service( 'upgrade' );
}

/**
 * Activation. Normally a new install → OFF. But a site that ran ≤1.24.0, was
 * deactivated, had its files replaced and was then re-activated also lands
 * here, so any footprint of earlier use (redirects, republish log, a schema
 * template, per-post schema) classifies it as an upgrade → ON.
 */
register_activation_hook( __FILE__, 'sitebridge_activate_migrations' );
function sitebridge_activate_migrations() {
	sitebridge_migrate_product_to_service( sitebridge_has_prior_install_footprint() ? 'upgrade_on_activation' : 'fresh_install' );
}

function sitebridge_has_prior_install_footprint() {
	global $wpdb;
	if ( get_option( SITEBRIDGE_REDIRECTS_OPTION, null ) !== null || get_option( 'sitebridge_republish_log', null ) !== null ) {
		return true;
	}
	$tpl = $wpdb->get_var( $wpdb->prepare(
		"SELECT 1 FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1",
		$wpdb->esc_like( SITEBRIDGE_SCHEMA_TEMPLATE_PREFIX ) . '%'
	) );
	if ( $tpl ) {
		return true;
	}
	return (bool) $wpdb->get_var( $wpdb->prepare(
		"SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 1",
		SITEBRIDGE_SCHEMA_META_KEY
	) );
}

/* ----------------------------------------------------------------------------
 * Settings: one save path shared by the REST route and the admin screen.
 * ------------------------------------------------------------------------- */

/** Known settings: public key => option. */
function sitebridge_settings_map() {
	return array( 'schema_product_to_service' => SITEBRIDGE_OPT_PRODUCT_TO_SERVICE );
}

function sitebridge_settings_payload() {
	$stored    = sitebridge_schema_product_to_service_stored();
	$effective = sitebridge_schema_product_to_service_enabled();
	return array(
		'plugin_version'       => SITEBRIDGE_VERSION,
		'settings'             => array( 'schema_product_to_service' => $stored ),
		'effective'            => array(
			'schema_product_to_service' => $effective && SITEBRIDGE_SCHEMA_NORMALIZE,
			'schema_normalize'          => (bool) SITEBRIDGE_SCHEMA_NORMALIZE,
		),
		'overridden_by_filter' => array( 'schema_product_to_service' => $stored !== $effective ),
		'migrations'           => sitebridge_migrations_done(),
	);
}

/**
 * Save known settings from $in. Values must be boolean-ish (true/false, 1/0,
 * "true"/"false", "on"/"off", "yes"/"no"). Returns array( 'changed' => [keys] )
 * or WP_Error; nothing is written unless every given value is valid.
 */
function sitebridge_settings_save( array $in ) {
	$map   = sitebridge_settings_map();
	$given = array_intersect_key( $in, $map );
	if ( ! $given ) {
		return new WP_Error( 'no_settings', 'Pass at least one setting: ' . implode( ', ', array_keys( $map ) ) . '.', array( 'status' => 400 ) );
	}
	$values = array();
	foreach ( $given as $key => $raw ) {
		$bool = is_bool( $raw ) ? $raw : filter_var( $raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		if ( $bool === null ) {
			return new WP_Error( 'invalid_setting', sprintf( '%s must be a boolean.', $key ), array( 'status' => 400 ) );
		}
		$values[ $key ] = $bool;
	}
	$changed = array();
	foreach ( $values as $key => $bool ) {
		$new = $bool ? '1' : '0';
		if ( (string) get_option( $map[ $key ], '' ) !== $new ) {
			update_option( $map[ $key ], $new, true );
			$changed[] = $key;
		}
	}
	return array( 'changed' => $changed );
}

add_action( 'rest_api_init', function () {
	register_rest_route( SITEBRIDGE_NS, '/settings', array(
		array(
			'methods'             => 'GET',
			'callback'            => 'sitebridge_settings_rest_get',
			'permission_callback' => function () { return current_user_can( 'manage_options' ); },
		),
		array(
			'methods'             => 'POST',
			'callback'            => 'sitebridge_settings_rest_set',
			'permission_callback' => function () { return current_user_can( 'manage_options' ); },
			'args'                => array(
				'schema_product_to_service' => array( 'required' => false ),
			),
		),
	) );
} );

function sitebridge_settings_rest_get( $req ) {
	return sitebridge_settings_payload();
}

function sitebridge_settings_rest_set( $req ) {
	$in = array();
	foreach ( array_keys( sitebridge_settings_map() ) as $key ) {
		$v = $req->get_param( $key );
		if ( $v !== null ) {
			$in[ $key ] = $v;
		}
	}
	$res = sitebridge_settings_save( $in );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	return array_merge( array( 'saved' => true, 'changed' => $res['changed'] ), sitebridge_settings_payload() );
}

function sitebridge_admin_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$notice = '';
	if ( isset( $_POST['sitebridge_settings_action'] ) && check_admin_referer( 'sitebridge_settings' ) ) {
		$res    = sitebridge_settings_save( array( 'schema_product_to_service' => ! empty( $_POST['schema_product_to_service'] ) ) );
		$notice = is_wp_error( $res ) ? $res->get_error_message() : 'Settings saved.';
	}
	$p = sitebridge_settings_payload();
	?>
	<div class="wrap">
		<h1>SiteBridge AI — Settings</h1>
		<?php if ( $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
		<?php endif; ?>
		<form method="post">
			<?php wp_nonce_field( 'sitebridge_settings' ); ?>
			<input type="hidden" name="sitebridge_settings_action" value="save" />
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Schema output</th>
					<td>
						<label><input type="checkbox" name="schema_product_to_service" id="sb_product_to_service" value="1"<?php echo $p['settings']['schema_product_to_service'] ? ' checked="checked"' : ''; ?> />
						Print a Product with no offers, reviews or rating as a Service, with this site's LocalBusiness as provider.</label>
						<p class="description">Changes the printed JSON-LD only; stored schema is never edited. An aggregateRating is always added from on-page reviews, whatever this is set to.</p>
						<?php if ( $p['overridden_by_filter']['schema_product_to_service'] ) : ?>
							<p class="description"><strong>Overridden in code:</strong> the <code>sitebridge_schema_product_to_service</code> filter currently forces this <?php echo $p['effective']['schema_product_to_service'] ? 'ON' : 'OFF'; ?>.</p>
						<?php endif; ?>
						<?php if ( ! SITEBRIDGE_SCHEMA_NORMALIZE ) : ?>
							<p class="description"><strong>Inactive:</strong> <code>SITEBRIDGE_SCHEMA_NORMALIZE</code> is false in wp-config, so schema is printed verbatim.</p>
						<?php endif; ?>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Save settings' ); ?>
		</form>
	</div>
	<?php
}

add_action( 'rest_api_init', function () {
	register_rest_route( SITEBRIDGE_SCHEMA_NS, '/template/(?P<post_type>[a-zA-Z0-9_-]+)', array(
		array(
			'methods'             => 'GET',
			'callback'            => 'sitebridge_schema_rest_template_get',
			'permission_callback' => function () { return current_user_can( 'edit_posts' ); },
		),
		array(
			'methods'             => 'POST',
			'callback'            => 'sitebridge_schema_rest_template_set',
			'permission_callback' => function () { return current_user_can( 'edit_posts' ); },
			'args'                => array( 'template' => array( 'required' => true, 'type' => 'string' ) ),
		),
		array(
			'methods'             => 'DELETE',
			'callback'            => 'sitebridge_schema_rest_template_clear',
			'permission_callback' => function () { return current_user_can( 'edit_posts' ); },
		),
	) );
} );

function sitebridge_schema_rest_template_get( $req ) {
	$post_type = $req['post_type'];
	$template  = get_option( SITEBRIDGE_SCHEMA_TEMPLATE_PREFIX . $post_type, '' );
	return array( 'post_type' => $post_type, 'hasTemplate' => ! empty( $template ), 'template' => $template );
}

function sitebridge_schema_rest_template_set( $req ) {
	$post_type = $req['post_type'];
	$template  = (string) $req->get_param( 'template' );
	json_decode( $template );
	if ( json_last_error() !== JSON_ERROR_NONE ) {
		return new WP_Error( 'invalid_json', 'Template is not valid JSON: ' . json_last_error_msg(), array( 'status' => 400 ) );
	}
	update_option( SITEBRIDGE_SCHEMA_TEMPLATE_PREFIX . $post_type, $template );
	return array( 'post_type' => $post_type, 'saved' => true, 'template' => $template );
}

function sitebridge_schema_rest_template_clear( $req ) {
	$post_type = $req['post_type'];
	delete_option( SITEBRIDGE_SCHEMA_TEMPLATE_PREFIX . $post_type );
	return array( 'post_type' => $post_type, 'cleared' => true );
}

/* ============================================================================
 * NAVIGATION MODULE  (read / update the ACF Options desktop mega-menu)
 * ========================================================================== */

add_action( 'rest_api_init', function () {
	register_rest_route( SITEBRIDGE_NS, '/nav', array(
		'methods'             => 'GET',
		'callback'            => 'sitebridge_nav_rest_get',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
	) );
	register_rest_route( SITEBRIDGE_NS, '/nav/replace-link', array(
		'methods'             => 'POST',
		'callback'            => 'sitebridge_nav_rest_replace_link',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
		'args'                => array(
			'old_url'      => array( 'required' => true,  'type' => 'string' ),
			'new_url'      => array( 'required' => false, 'type' => 'string' ),
			'new_title'    => array( 'required' => false, 'type' => 'string' ),
			'parent_title' => array( 'required' => false, 'type' => 'string' ),
			'column_title' => array( 'required' => false, 'type' => 'string' ),
			'column_index' => array( 'required' => false, 'type' => 'integer' ),
		),
	) );
	register_rest_route( SITEBRIDGE_NS, '/nav/add-link', array(
		'methods'             => 'POST',
		'callback'            => 'sitebridge_nav_rest_add_link',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
		'args'                => array(
			'title'         => array( 'required' => true,  'type' => 'string' ),
			'url'           => array( 'required' => true,  'type' => 'string' ),
			'target'        => array( 'required' => false, 'type' => 'string' ),
			'link_style'    => array( 'required' => false, 'type' => 'string' ),
			'parent_title'  => array( 'required' => false, 'type' => 'string' ),
			'column_title'  => array( 'required' => false, 'type' => 'string' ),
			'column_index'  => array( 'required' => false, 'type' => 'integer' ),
			'create_column' => array( 'required' => false, 'type' => 'boolean' ),
			'force_new_column' => array( 'required' => false, 'type' => 'boolean' ),
			'position'      => array( 'required' => false, 'type' => 'integer' ),
		),
	) );
	register_rest_route( SITEBRIDGE_NS, '/nav/remove-link', array(
		'methods'             => 'POST',
		'callback'            => 'sitebridge_nav_rest_remove_link',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
		'args'                => array(
			'url'          => array( 'required' => true,  'type' => 'string' ),
			'parent_title' => array( 'required' => false, 'type' => 'string' ),
			'column_title' => array( 'required' => false, 'type' => 'string' ),
			'column_index' => array( 'required' => false, 'type' => 'integer' ),
		),
	) );
	register_rest_route( SITEBRIDGE_NS, '/nav/remove-item', array(
		'methods'             => 'POST',
		'callback'            => 'sitebridge_nav_rest_remove_item',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
		'args'                => array(
			'url'     => array( 'required' => false, 'type' => 'string' ),
			'title'   => array( 'required' => false, 'type' => 'string' ),
			'confirm' => array( 'required' => false, 'type' => 'boolean' ),
			'force'   => array( 'required' => false, 'type' => 'boolean' ),
		),
	) );
} );

function sitebridge_nav_rest_get() {
	if ( ! function_exists( 'get_field' ) ) {
		return new WP_Error( 'acf_missing', 'ACF is not active', array( 'status' => 500 ) );
	}
	$opt      = apply_filters( 'sitebridge_nav_option_id', SITEBRIDGE_NAV_OPTION_ID );
	$nav_data = get_field( SITEBRIDGE_NAV_FIELD, $opt );
	return array(
		'version'           => get_field( SITEBRIDGE_NAV_VERSION_FIELD, $opt ),
		'nav_field'         => SITEBRIDGE_NAV_FIELD,
		'nav'               => $nav_data,
		'_untrimmed_urls'   => sitebridge_nav_untrimmed_urls( $nav_data ),
		'_available_fields' => array_keys( (array) ( get_fields( $opt ) ?: array() ) ),
	);
}

/**
 * Feature 3 bonus: flag nav link URLs whose stored value carries surrounding
 * whitespace (stored !== trimmed). url_eq() now trims so these still match, but
 * surfacing them makes one-time cleanups auditable (e.g. " https://example-water.test/").
 */
function sitebridge_nav_untrimmed_urls( $nav ) {
	$flagged = array();
	if ( ! is_array( $nav ) || empty( $nav['nav_items'] ) || ! is_array( $nav['nav_items'] ) ) {
		return $flagged;
	}
	$check = function ( $url, $where ) use ( &$flagged ) {
		$url = (string) $url;
		if ( $url !== '' && $url !== trim( $url ) ) {
			$flagged[] = array( 'where' => $where, 'stored' => $url, 'trimmed' => trim( $url ) );
		}
	};
	foreach ( $nav['nav_items'] as $ni => $item ) {
		$label = isset( $item['nav_item_link']['title'] ) ? (string) $item['nav_item_link']['title'] : ( '#' . $ni );
		if ( isset( $item['nav_item_link']['url'] ) ) {
			$check( $item['nav_item_link']['url'], $label );
		}
		if ( empty( $item['nav_item_sub_items'] ) || ! is_array( $item['nav_item_sub_items'] ) ) {
			continue;
		}
		foreach ( $item['nav_item_sub_items'] as $col ) {
			$coltitle = isset( $col['sub_item_title'] ) ? (string) $col['sub_item_title'] : '';
			if ( empty( $col['sub_item_links'] ) || ! is_array( $col['sub_item_links'] ) ) {
				continue;
			}
			foreach ( $col['sub_item_links'] as $l ) {
				if ( ! isset( $l['link']['url'] ) ) {
					continue;
				}
				$ltitle = isset( $l['link']['title'] ) ? (string) $l['link']['title'] : '';
				$check( $l['link']['url'], trim( $label . ' › ' . $coltitle . ' › ' . $ltitle, ' ›' ) );
			}
		}
	}
	return $flagged;
}

/**
 * Replace mega-menu link URLs (trailing-slash tolerant), optionally scoped.
 *
 * - No scoping (default)     => replace every matching URL anywhere in the nav
 *   tree, including top-level items — the original behaviour, unchanged.
 * - parent_title / column_*  => restrict to one top-level item and/or a single
 *   column's sub_item_links, with the same disambiguation as remove-link:
 *   column_index (0-based) wins over column_title; out-of-range => 400; an
 *   ambiguous column_title => 409.
 *
 * v1.14: new_url is optional — pass new_title alone to rename a link without
 * touching its URL (e.g. "Commercial/Industrial" => "Commercial").
 */
function sitebridge_nav_rest_replace_link( WP_REST_Request $req ) {
	if ( ! function_exists( 'get_field' ) ) {
		return new WP_Error( 'acf_missing', 'ACF is not active', array( 'status' => 500 ) );
	}
	$opt       = apply_filters( 'sitebridge_nav_option_id', SITEBRIDGE_NAV_OPTION_ID );
	$old       = trim( (string) $req['old_url'] );
	$new       = ( $req['new_url'] !== null ) ? trim( (string) $req['new_url'] ) : '';
	$new_title = ( $req['new_title'] !== null ) ? sitebridge_nav_clean_title( $req['new_title'] ) : null;
	if ( $old === '' ) {
		return new WP_Error( 'bad_input', 'old_url is required', array( 'status' => 400 ) );
	}
	if ( $new === '' && ( $new_title === null || $new_title === '' ) ) {
		return new WP_Error( 'bad_input', 'new_url or new_title is required — pass new_title alone to rename a link without changing its URL', array( 'status' => 400 ) );
	}
	$parent_title = ( $req['parent_title'] !== null ) ? trim( (string) $req['parent_title'] ) : '';
	$column_title = ( $req['column_title'] !== null ) ? trim( (string) $req['column_title'] ) : null;
	$column_index = ( $req['column_index'] !== null ) ? (int) $req['column_index'] : null;
	$scoped       = ( $parent_title !== '' || $column_title !== null || $column_index !== null );

	$nav = get_field( SITEBRIDGE_NAV_FIELD, $opt );
	if ( ! is_array( $nav ) ) {
		return new WP_Error( 'no_nav', 'No data for field "' . SITEBRIDGE_NAV_FIELD . '" — check GET ' . SITEBRIDGE_NS . '/nav _available_fields', array( 'status' => 404 ) );
	}

	$count = 0;

	// Unscoped: preserve the original tree-wide replace (top-level items included).
	if ( ! $scoped ) {
		$walk = function ( &$node ) use ( &$walk, $old, $new, $new_title, &$count ) {
			if ( ! is_array( $node ) ) {
				return;
			}
			if ( isset( $node['url'] ) && is_string( $node['url'] ) ) {
				if ( sitebridge_nav_url_eq( $node['url'], $old ) ) {
					if ( $new !== '' ) {
						$node['url'] = $new;
					}
					if ( $new_title !== null && $new_title !== '' ) {
						$node['title'] = $new_title;
					}
					$count++;
				}
				return;
			}
			foreach ( $node as &$child ) {
				if ( is_array( $child ) ) {
					$walk( $child );
				}
			}
			unset( $child );
		};
		$walk( $nav );
		if ( $count > 0 ) {
			update_field( SITEBRIDGE_NAV_FIELD, $nav, $opt );
		}
		return array(
			'replaced'   => $count,
			'old_url'    => $old,
			'new_url'    => ( $new !== '' ) ? $new : null,
			'new_title'  => $new_title,
			'title_only' => ( $new === '' ),
			'scoped'     => false,
		);
	}

	// Scoped: only touch sub_item_links inside the matched parent/column(s).
	if ( empty( $nav['nav_items'] ) || ! is_array( $nav['nav_items'] ) ) {
		return new WP_Error( 'no_nav', 'No data for field "' . SITEBRIDGE_NAV_FIELD . '" — check GET ' . SITEBRIDGE_NS . '/nav _available_fields', array( 'status' => 404 ) );
	}
	foreach ( $nav['nav_items'] as &$item ) {
		if ( $parent_title !== '' && ( ! isset( $item['nav_item_link']['title'] ) || ! sitebridge_nav_title_eq( $item['nav_item_link']['title'], $parent_title ) ) ) {
			continue;
		}
		if ( ! is_array( $item['nav_item_sub_items'] ) ) {
			continue;
		}

		// Resolve which column(s) to touch — same rules as remove-link.
		$only_cols = null;
		if ( $column_index !== null ) {
			$col_count = count( $item['nav_item_sub_items'] );
			if ( $column_index < 0 || $column_index >= $col_count ) {
				return new WP_Error(
					'column_index_out_of_range',
					sprintf(
						'column_index %d is out of range for "%s" — it has %d column(s)%s. Columns: [%s]',
						$column_index,
						isset( $item['nav_item_link']['title'] ) ? trim( (string) $item['nav_item_link']['title'] ) : '',
						$col_count,
						$col_count > 0 ? ' (valid 0–' . ( $col_count - 1 ) . ')' : '',
						sitebridge_nav_columns_listing( $item['nav_item_sub_items'] )
					),
					array( 'status' => 400 )
				);
			}
			$only_cols = array( $column_index );
		} elseif ( $column_title !== null ) {
			$matches = array();
			foreach ( $item['nav_item_sub_items'] as $i => $col ) {
				if ( isset( $col['sub_item_title'] ) && sitebridge_nav_title_eq( $col['sub_item_title'], $column_title ) ) {
					$matches[] = $i;
				}
			}
			if ( count( $matches ) > 1 ) {
				return new WP_Error(
					'column_ambiguous',
					'column_title "' . $column_title . '" matches ' . count( $matches ) . ' columns — pass column_index to target one. Columns: [' . sitebridge_nav_columns_listing( $item['nav_item_sub_items'] ) . ']',
					array( 'status' => 409 )
				);
			}
			$only_cols = $matches; // 0 matches => nothing; 1 => that column
		}

		foreach ( $item['nav_item_sub_items'] as $ci => &$col ) {
			if ( $only_cols !== null && ! in_array( $ci, $only_cols, true ) ) {
				continue;
			}
			if ( empty( $col['sub_item_links'] ) || ! is_array( $col['sub_item_links'] ) ) {
				continue;
			}
			foreach ( $col['sub_item_links'] as &$l ) {
				if ( isset( $l['link']['url'] ) && sitebridge_nav_url_eq( $l['link']['url'], $old ) ) {
					if ( $new !== '' ) {
						$l['link']['url'] = $new;
					}
					if ( $new_title !== null && $new_title !== '' ) {
						$l['link']['title'] = $new_title;
					}
					$count++;
				}
			}
			unset( $l );
		}
		unset( $col );
	}
	unset( $item );

	if ( $count > 0 ) {
		update_field( SITEBRIDGE_NAV_FIELD, $nav, $opt );
	}
	return array(
		'replaced'   => $count,
		'old_url'    => $old,
		'new_url'    => ( $new !== '' ) ? $new : null,
		'new_title'  => $new_title,
		'title_only' => ( $new === '' ),
		'scoped'     => true,
	);
}

/**
 * Trailing-slash tolerant URL comparison (used by replace-link and remove-link).
 * Also trims surrounding whitespace first: some stored ACF nav URLs carry a stray
 * leading space (e.g. " https://example-water.test/"), which otherwise makes every
 * URL variant fail to match. trim() both sides, then ignore trailing slashes.
 */
function sitebridge_nav_url_eq( $a, $b ) {
	return rtrim( trim( (string) $a ), '/' ) === rtrim( trim( (string) $b ), '/' );
}

/**
 * Normalize a title on the way IN to storage: decode HTML entities, then the
 * usual sanitize + trim. Without the decode, a caller passing
 * "St. Johns &amp; Nassau Counties" stored the literal "&amp;" and the nav
 * rendered it that way (the theme escapes on output).
 */
function sitebridge_nav_clean_title( $title ) {
	return trim( sanitize_text_field( html_entity_decode( (string) $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
}

/**
 * Case-insensitive title comparison for MATCHING (parent_title / column_title /
 * remove-item title). Entity-decodes both sides so a caller's "&" matches a
 * stored "&amp;" (and vice versa) — sites hand-built in wp-admin, and calls
 * made before clean_title() existed, both have literal entities on record.
 */
function sitebridge_nav_title_eq( $a, $b ) {
	$norm = function ( $s ) {
		return trim( html_entity_decode( (string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	};
	return strcasecmp( $norm( $a ), $norm( $b ) ) === 0;
}

/** Human-readable `index="title"` column listing for disambiguation errors. */
function sitebridge_nav_columns_listing( $sub_items ) {
	$listing = array();
	if ( is_array( $sub_items ) ) {
		foreach ( $sub_items as $i => $col ) {
			$title = isset( $col['sub_item_title'] ) ? (string) $col['sub_item_title'] : '';
			$listing[] = $i . '="' . $title . '"';
		}
	}
	return implode( ' | ', $listing );
}

/**
 * Add a link to the desktop mega-menu (Profile A v4 theme shape:
 * nav_items[] -> nav_item_link / nav_item_sub_items[] (columns) -> sub_item_links[]).
 *
 * - No parent_title           => append/insert a new TOP-LEVEL nav item.
 * - parent_title + column     => insert into that column's sub_item_links.
 * - parent_title, one column  => column_title optional (unambiguous).
 * - column_index (0-based)    => targets a column directly; wins over column_title.
 * - column_title (ambiguous)  => 409 listing the columns instead of taking the first.
 * - create_column=true        => add the named column to the parent first.
 * - force_new_column=true     => always APPEND a new column, even when a column
 *   with that title (including a blank one) already exists. Without it, a blank
 *   or whitespace-only column_title normalizes to "" and matches the existing ""
 *   column instead of creating a second one, so blank columns can't be added.
 */
function sitebridge_nav_rest_add_link( WP_REST_Request $req ) {
	if ( ! function_exists( 'get_field' ) ) {
		return new WP_Error( 'acf_missing', 'ACF is not active', array( 'status' => 500 ) );
	}
	$opt = apply_filters( 'sitebridge_nav_option_id', SITEBRIDGE_NAV_OPTION_ID );
	$nav = get_field( SITEBRIDGE_NAV_FIELD, $opt );
	if ( ! is_array( $nav ) || empty( $nav['nav_items'] ) || ! is_array( $nav['nav_items'] ) ) {
		return new WP_Error( 'no_nav', 'No data for field "' . SITEBRIDGE_NAV_FIELD . '" — check GET ' . SITEBRIDGE_NS . '/nav _available_fields', array( 'status' => 404 ) );
	}

	$title = sitebridge_nav_clean_title( $req['title'] );
	$url   = trim( (string) $req['url'] );
	if ( $title === '' || $url === '' ) {
		return new WP_Error( 'bad_input', 'title and url are required', array( 'status' => 400 ) );
	}
	$link = array(
		'title'  => $title,
		'url'    => ( $url === '#' ) ? '#' : esc_url_raw( $url ),
		'target' => sanitize_text_field( (string) ( $req['target'] !== null ? $req['target'] : '' ) ),
	);
	$link_style   = ( $req['link_style'] !== null && $req['link_style'] !== '' ) ? sanitize_text_field( (string) $req['link_style'] ) : 'bold-caret';
	$parent_title = ( $req['parent_title'] !== null ) ? trim( (string) $req['parent_title'] ) : '';

	// ---- Case A: new top-level nav item -------------------------------------
	if ( $parent_title === '' ) {
		foreach ( $nav['nav_items'] as $item ) {
			if ( isset( $item['nav_item_link']['title'] ) && sitebridge_nav_title_eq( $item['nav_item_link']['title'], $title ) ) {
				return new WP_Error( 'duplicate', 'A top-level nav item with that title already exists', array( 'status' => 409 ) );
			}
		}
		$new_item = array(
			'nav_item_link'           => $link,
			'nav_item_link_css_class' => '',
			'nav_item_sub_items'      => false,
		);
		$pos = ( $req['position'] !== null )
			? max( 0, min( (int) $req['position'], count( $nav['nav_items'] ) ) )
			: count( $nav['nav_items'] );
		array_splice( $nav['nav_items'], $pos, 0, array( $new_item ) );
		update_field( SITEBRIDGE_NAV_FIELD, $nav, $opt );
		return array( 'added' => 'top_level', 'title' => $title, 'url' => $link['url'], 'position' => $pos );
	}

	// ---- Case B: link inside a parent item's mega-menu column ---------------
	foreach ( $nav['nav_items'] as &$item ) {
		if ( ! isset( $item['nav_item_link']['title'] ) || ! sitebridge_nav_title_eq( $item['nav_item_link']['title'], $parent_title ) ) {
			continue;
		}
		if ( ! is_array( $item['nav_item_sub_items'] ) ) {
			$item['nav_item_sub_items'] = array();
		}

		$column_title = ( $req['column_title'] !== null ) ? trim( (string) $req['column_title'] ) : null;
		$column_index = ( $req['column_index'] !== null ) ? (int) $req['column_index'] : null;
		$force_new    = ! empty( $req['force_new_column'] );
		$col_index    = null;
		if ( $force_new && $column_index !== null ) {
			return new WP_Error(
				'bad_input',
				'force_new_column appends a new column, so it cannot be combined with column_index (which targets an existing one).',
				array( 'status' => 400 )
			);
		}
		if ( $force_new ) {
			$col_index = null; // Skip resolution entirely — fall through to the create branch.
		} elseif ( $column_index !== null ) {
			// Direct 0-based targeting — wins over column_title; errors if out of range.
			$col_count = count( $item['nav_item_sub_items'] );
			if ( $column_index < 0 || $column_index >= $col_count ) {
				return new WP_Error(
					'column_index_out_of_range',
					sprintf(
						'column_index %d is out of range for "%s" — it has %d column(s)%s. Columns: [%s]',
						$column_index,
						trim( (string) $item['nav_item_link']['title'] ),
						$col_count,
						$col_count > 0 ? ' (valid 0–' . ( $col_count - 1 ) . ')' : '',
						sitebridge_nav_columns_listing( $item['nav_item_sub_items'] )
					),
					array( 'status' => 400 )
				);
			}
			$col_index = $column_index;
		} elseif ( $column_title !== null ) {
			$matches = array();
			foreach ( $item['nav_item_sub_items'] as $i => $col ) {
				if ( isset( $col['sub_item_title'] ) && sitebridge_nav_title_eq( $col['sub_item_title'], $column_title ) ) {
					$matches[] = $i;
				}
			}
			if ( count( $matches ) > 1 ) {
				return new WP_Error(
					'column_ambiguous',
					'column_title "' . $column_title . '" matches ' . count( $matches ) . ' columns — pass column_index to target one directly. Columns: [' . sitebridge_nav_columns_listing( $item['nav_item_sub_items'] ) . ']',
					array( 'status' => 409 )
				);
			}
			if ( count( $matches ) === 1 ) {
				$col_index = $matches[0];
			}
		} elseif ( count( $item['nav_item_sub_items'] ) === 1 ) {
			$col_index = 0; // only one column — unambiguous
		}

		if ( $col_index === null ) {
			if ( empty( $req['create_column'] ) && ! $force_new ) {
				$names = array();
				foreach ( $item['nav_item_sub_items'] as $col ) {
					$names[] = isset( $col['sub_item_title'] ) ? (string) $col['sub_item_title'] : '';
				}
				return new WP_Error(
					'column_not_found',
					'Column not found or ambiguous. Pass column_title matching one of: [' . implode( ' | ', $names ) . '] — or create_column=true to add it (force_new_column=true to append one even when the title already exists).',
					array( 'status' => 400 )
				);
			}
			$item['nav_item_sub_items'][] = array(
				'sub_item_title' => ( $column_title !== null ) ? sitebridge_nav_clean_title( $column_title ) : '',
				'sub_item_links' => array(),
			);
			$col_index = count( $item['nav_item_sub_items'] ) - 1;
		}

		if ( ! isset( $item['nav_item_sub_items'][ $col_index ]['sub_item_links'] ) || ! is_array( $item['nav_item_sub_items'][ $col_index ]['sub_item_links'] ) ) {
			$item['nav_item_sub_items'][ $col_index ]['sub_item_links'] = array();
		}
		$links = &$item['nav_item_sub_items'][ $col_index ]['sub_item_links'];

		foreach ( $links as $existing ) {
			if ( isset( $existing['link']['url'] ) && sitebridge_nav_url_eq( $existing['link']['url'], $link['url'] ) ) {
				return new WP_Error( 'duplicate', 'That URL already exists in this column', array( 'status' => 409 ) );
			}
		}

		$pos = ( $req['position'] !== null )
			? max( 0, min( (int) $req['position'], count( $links ) ) )
			: count( $links );
		array_splice( $links, $pos, 0, array( array( 'link' => $link, 'link_style' => $link_style ) ) );
		unset( $links );

		update_field( SITEBRIDGE_NAV_FIELD, $nav, $opt );
		return array(
			'added'        => 'sub_link',
			'parent'       => trim( (string) $item['nav_item_link']['title'] ),
			'column'       => (string) $item['nav_item_sub_items'][ $col_index ]['sub_item_title'],
			'column_index' => $col_index,
			'title'        => $title,
			'url'          => $link['url'],
			'position'     => $pos,
		);
	}
	unset( $item );

	return new WP_Error( 'parent_not_found', 'No top-level nav item matched parent_title "' . $parent_title . '"', array( 'status' => 404 ) );
}

/**
 * Remove mega-menu links whose URL matches (trailing-slash tolerant), optionally
 * scoped to one top-level item via parent_title and/or to a single column via
 * column_index (0-based, wins over column_title) or column_title (409 on an
 * ambiguous match). With no column scoping, every column is searched. Only removes
 * links inside columns (sub_item_links) — never removes top-level nav items.
 * Columns left empty are pruned; a parent left with zero columns gets sub_items=false.
 */
function sitebridge_nav_rest_remove_link( WP_REST_Request $req ) {
	if ( ! function_exists( 'get_field' ) ) {
		return new WP_Error( 'acf_missing', 'ACF is not active', array( 'status' => 500 ) );
	}
	$opt = apply_filters( 'sitebridge_nav_option_id', SITEBRIDGE_NAV_OPTION_ID );
	$nav = get_field( SITEBRIDGE_NAV_FIELD, $opt );
	if ( ! is_array( $nav ) || empty( $nav['nav_items'] ) || ! is_array( $nav['nav_items'] ) ) {
		return new WP_Error( 'no_nav', 'No data for field "' . SITEBRIDGE_NAV_FIELD . '" — check GET ' . SITEBRIDGE_NS . '/nav _available_fields', array( 'status' => 404 ) );
	}

	$url = trim( (string) $req['url'] );
	if ( $url === '' ) {
		return new WP_Error( 'bad_input', 'url is required', array( 'status' => 400 ) );
	}
	$parent_title = ( $req['parent_title'] !== null ) ? trim( (string) $req['parent_title'] ) : '';
	$column_title = ( $req['column_title'] !== null ) ? trim( (string) $req['column_title'] ) : null;
	$column_index = ( $req['column_index'] !== null ) ? (int) $req['column_index'] : null;

	$removed = 0;
	foreach ( $nav['nav_items'] as &$item ) {
		if ( $parent_title !== '' && ( ! isset( $item['nav_item_link']['title'] ) || ! sitebridge_nav_title_eq( $item['nav_item_link']['title'], $parent_title ) ) ) {
			continue;
		}
		if ( ! is_array( $item['nav_item_sub_items'] ) ) {
			continue;
		}

		// Optionally scope the removal to one column. column_index (0-based) targets a
		// column directly and wins over column_title; column_title errors on an ambiguous
		// (multi-column) match rather than silently taking the first. Neither set => all
		// columns, preserving the original behaviour.
		$only_cols = null;
		if ( $column_index !== null ) {
			$col_count = count( $item['nav_item_sub_items'] );
			if ( $column_index < 0 || $column_index >= $col_count ) {
				return new WP_Error(
					'column_index_out_of_range',
					sprintf(
						'column_index %d is out of range for "%s" — it has %d column(s)%s. Columns: [%s]',
						$column_index,
						isset( $item['nav_item_link']['title'] ) ? trim( (string) $item['nav_item_link']['title'] ) : '',
						$col_count,
						$col_count > 0 ? ' (valid 0–' . ( $col_count - 1 ) . ')' : '',
						sitebridge_nav_columns_listing( $item['nav_item_sub_items'] )
					),
					array( 'status' => 400 )
				);
			}
			$only_cols = array( $column_index );
		} elseif ( $column_title !== null ) {
			$matches = array();
			foreach ( $item['nav_item_sub_items'] as $i => $col ) {
				if ( isset( $col['sub_item_title'] ) && sitebridge_nav_title_eq( $col['sub_item_title'], $column_title ) ) {
					$matches[] = $i;
				}
			}
			if ( count( $matches ) > 1 ) {
				return new WP_Error(
					'column_ambiguous',
					'column_title "' . $column_title . '" matches ' . count( $matches ) . ' columns — pass column_index to target one. Columns: [' . sitebridge_nav_columns_listing( $item['nav_item_sub_items'] ) . ']',
					array( 'status' => 409 )
				);
			}
			$only_cols = $matches; // 0 matches => remove nothing; 1 => that column
		}

		foreach ( $item['nav_item_sub_items'] as $ci => &$col ) {
			if ( $only_cols !== null && ! in_array( $ci, $only_cols, true ) ) {
				continue;
			}
			if ( empty( $col['sub_item_links'] ) || ! is_array( $col['sub_item_links'] ) ) {
				continue;
			}
			$before = count( $col['sub_item_links'] );
			$col['sub_item_links'] = array_values( array_filter( $col['sub_item_links'], function ( $l ) use ( $url ) {
				return ! ( isset( $l['link']['url'] ) && sitebridge_nav_url_eq( $l['link']['url'], $url ) );
			} ) );
			$removed += $before - count( $col['sub_item_links'] );
		}
		unset( $col );
		// Prune columns emptied by the removal; false when no columns remain.
		$item['nav_item_sub_items'] = array_values( array_filter( $item['nav_item_sub_items'], function ( $c ) {
			return ! empty( $c['sub_item_links'] );
		} ) );
		if ( empty( $item['nav_item_sub_items'] ) ) {
			$item['nav_item_sub_items'] = false;
		}
	}
	unset( $item );

	if ( $removed > 0 ) {
		update_field( SITEBRIDGE_NAV_FIELD, $nav, $opt );
	}
	return array( 'removed' => $removed, 'url' => $url );
}

/** Column + link counts for a top-level item's dropdown (sub_items may be false). */
function sitebridge_nav_item_dropdown_size( $item ) {
	$cols = 0;
	$links = 0;
	if ( isset( $item['nav_item_sub_items'] ) && is_array( $item['nav_item_sub_items'] ) ) {
		foreach ( $item['nav_item_sub_items'] as $col ) {
			$cols++;
			if ( ! empty( $col['sub_item_links'] ) && is_array( $col['sub_item_links'] ) ) {
				$links += count( $col['sub_item_links'] );
			}
		}
	}
	return array( 'columns' => $cols, 'links' => $links );
}

/** Compact `index="Title" (url)` summary of one top-level item, for error/preview text. */
function sitebridge_nav_item_summary( $index, $item ) {
	$size = sitebridge_nav_item_dropdown_size( $item );
	return array(
		'index'   => $index,
		'title'   => isset( $item['nav_item_link']['title'] ) ? trim( (string) $item['nav_item_link']['title'] ) : '',
		'url'     => isset( $item['nav_item_link']['url'] ) ? trim( (string) $item['nav_item_link']['url'] ) : '',
		'columns' => $size['columns'],
		'links'   => $size['links'],
	);
}

/** Human-readable listing of item summaries for disambiguation errors. */
function sitebridge_nav_items_listing( $summaries ) {
	$parts = array();
	foreach ( $summaries as $s ) {
		$parts[] = $s['index'] . '="' . $s['title'] . '" (' . $s['url'] . ')';
	}
	return implode( ' | ', $parts );
}

/**
 * Remove ONE top-level nav item from nav_items — the thing remove-link
 * deliberately refuses to do. Deleting a top-level item can take a whole
 * mega-menu with it, so the destructive path is gated rather than open:
 *
 * - Matcher: url (trailing-slash + whitespace tolerant, same as replace-link)
 *   and/or title (case-insensitive, entity-tolerant). Both => the item must
 *   match both. Dropdown-only parents share url "#", so title is the usable
 *   matcher there.
 * - 0 matches => 404 listing the top-level items; >1 => 409 listing the matches.
 *   Never removes more than one item in a call.
 * - confirm !== true => PREVIEW only: returns the full item JSON (dropdown
 *   included) and changes nothing.
 * - A populated dropdown additionally requires force=true; the refusal reports
 *   how many columns/links would be destroyed.
 * - On success returns the removed item verbatim so the caller can rebuild it
 *   via add-link, plus the new top-level count.
 */
function sitebridge_nav_rest_remove_item( WP_REST_Request $req ) {
	if ( ! function_exists( 'get_field' ) ) {
		return new WP_Error( 'acf_missing', 'ACF is not active', array( 'status' => 500 ) );
	}
	$opt = apply_filters( 'sitebridge_nav_option_id', SITEBRIDGE_NAV_OPTION_ID );
	$nav = get_field( SITEBRIDGE_NAV_FIELD, $opt );
	if ( ! is_array( $nav ) || empty( $nav['nav_items'] ) || ! is_array( $nav['nav_items'] ) ) {
		return new WP_Error( 'no_nav', 'No data for field "' . SITEBRIDGE_NAV_FIELD . '" — check GET ' . SITEBRIDGE_NS . '/nav _available_fields', array( 'status' => 404 ) );
	}

	$url   = ( $req['url'] !== null ) ? trim( (string) $req['url'] ) : '';
	$title = ( $req['title'] !== null ) ? trim( (string) $req['title'] ) : '';
	if ( $url === '' && $title === '' ) {
		return new WP_Error( 'bad_input', 'Pass url and/or title to identify the top-level item to remove', array( 'status' => 400 ) );
	}
	$confirm = ! empty( $req['confirm'] );
	$force   = ! empty( $req['force'] );

	$items    = array_values( $nav['nav_items'] );
	$matches  = array();
	$all      = array();
	foreach ( $items as $i => $item ) {
		$all[] = sitebridge_nav_item_summary( $i, $item );
		if ( $url !== '' && ! ( isset( $item['nav_item_link']['url'] ) && sitebridge_nav_url_eq( $item['nav_item_link']['url'], $url ) ) ) {
			continue;
		}
		if ( $title !== '' && ! ( isset( $item['nav_item_link']['title'] ) && sitebridge_nav_title_eq( $item['nav_item_link']['title'], $title ) ) ) {
			continue;
		}
		$matches[] = $i;
	}

	$matcher = trim( ( $url !== '' ? 'url "' . $url . '"' : '' ) . ( $url !== '' && $title !== '' ? ' + ' : '' ) . ( $title !== '' ? 'title "' . $title . '"' : '' ) );

	if ( count( $matches ) === 0 ) {
		return new WP_Error(
			'item_not_found',
			'No top-level nav item matched ' . $matcher . '. Top-level items: [' . sitebridge_nav_items_listing( $all ) . ']',
			array( 'status' => 404, 'nav_items' => $all )
		);
	}
	if ( count( $matches ) > 1 ) {
		$matched_summaries = array();
		foreach ( $matches as $i ) {
			$matched_summaries[] = $all[ $i ];
		}
		return new WP_Error(
			'item_ambiguous',
			$matcher . ' matches ' . count( $matches ) . ' top-level items — narrow it (add title, or a more specific url) so exactly one matches. Matches: [' . sitebridge_nav_items_listing( $matched_summaries ) . ']',
			array( 'status' => 409, 'matches' => $matched_summaries )
		);
	}

	$index   = $matches[0];
	$item    = $items[ $index ];
	$size    = sitebridge_nav_item_dropdown_size( $item );
	$summary = $all[ $index ];

	// Preview: no confirm => report exactly what WOULD go, touch nothing.
	if ( ! $confirm ) {
		return array(
			'removed'          => 0,
			'confirm_required' => true,
			'force_required'   => ( $size['links'] > 0 || $size['columns'] > 0 ),
			'matched'          => $summary,
			'would_remove'     => $item,
			'nav_items_total'  => count( $items ),
			'message'          => sprintf(
				'Preview only — nothing was changed. Removing "%s" would delete %d column(s) and %d dropdown link(s). Re-send with confirm=true%s to apply.',
				$summary['title'],
				$size['columns'],
				$size['links'],
				( $size['links'] > 0 || $size['columns'] > 0 ) ? ' and force=true' : ''
			),
		);
	}

	// Dropdown protection: confirm alone never destroys a populated mega-menu.
	if ( ! $force && ( $size['links'] > 0 || $size['columns'] > 0 ) ) {
		return new WP_Error(
			'dropdown_protected',
			sprintf(
				'"%s" has a dropdown (%d column(s), %d link(s)) that would be destroyed with it — re-send with force=true to remove the item and its whole mega-menu.',
				$summary['title'],
				$size['columns'],
				$size['links']
			),
			array( 'status' => 409, 'matched' => $summary, 'would_remove' => $item )
		);
	}

	array_splice( $items, $index, 1 );
	$nav['nav_items'] = $items;
	update_field( SITEBRIDGE_NAV_FIELD, $nav, $opt );

	return array(
		'removed'              => 1,
		'index'                => $index,
		'title'                => $summary['title'],
		'url'                  => $summary['url'],
		'had_dropdown'         => ( $size['columns'] > 0 ),
		'columns_removed'      => $size['columns'],
		'links_removed'        => $size['links'],
		'removed_item'         => $item,
		'nav_items_remaining'  => count( $items ),
	);
}

/* ============================================================================
 * REDIRECTS MODULE  (301/302 store + template_redirect hook + REST + admin UI)
 * ========================================================================== */

/* ----------------------------------------------------------------------------
 * v1.23 — chain-safe redirects.
 *
 * Every write (REST add, REST import, admin page) goes through one planner,
 * sitebridge_redirects_plan(), which works on a copy of the stored list and
 * only touches the option when nothing in the batch failed and dry_run is off:
 *
 *   1. RESOLVE  — a target that is itself an exact-rule source is followed to
 *                 its end and the FINAL URL is stored (A → B with B → C stores
 *                 A → C; the response's `resolved[]` says so).
 *   2. REFUSE   — a self-redirect, or any chain that comes back to the source
 *                 or cycles, is refused (409 `redirect_loop` / `self_redirect`).
 *                 A batch with any refusal writes nothing.
 *   3. FLATTEN  — every existing rule X → A is rewritten to X → final when
 *                 A → … is added, and listed in `flattened[]`.
 *   4. NORMALIZE— sources and targets are compared regardless of trailing
 *                 slash, case, www, http/https, relative vs absolute form and
 *                 percent-encoding, with invisible characters (U+FFFC object
 *                 replacement, zero-width, BOM, NBSP, soft hyphen, controls…)
 *                 stripped — raw or percent-encoded.
 *   5. ABSOLUTE — targets are stored as absolute URLs. Same-site targets are
 *                 rebuilt on home_url() (so http:// or www. variants don't cost
 *                 an extra canonical hop) with the permalink trailing slash.
 *
 * Each rewritten rule records the intermediate URLs it was flattened through
 * in `via` (normalized paths), so deleting a redirect — typically because the
 * post is being restored — can report every rule that used to lead there
 * (`inbound[]` + `flattened_through[]`), and the caller decides.
 *
 * Regex ("regex:") rules: their targets are made absolute and resolved like
 * any other unless they use $n capture references; their sources are never
 * flattened into (a pattern has no single URL) and they are not followed as
 * chain hops — /redirects/chains counts them as `regex_rules_skipped`.
 * ------------------------------------------------------------------------- */

/** Strip invisible / format / control characters (raw UTF-8). */
function sitebridge_redirects_strip_invisible( $s ) {
	$s   = (string) $s;
	$out = @preg_replace(
		'/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{00A0}\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180E}\x{2000}-\x{200F}\x{2028}-\x{202F}\x{205F}-\x{206F}\x{3000}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF0}-\x{FFFC}]/u',
		'',
		$s
	);
	if ( $out === null ) {
		// Not valid UTF-8 — byte-level fallback for the common offenders.
		$out = str_replace(
			array( "\xEF\xBF\xBC", "\xE2\x80\x8B", "\xE2\x80\x8C", "\xE2\x80\x8D", "\xE2\x80\x8E", "\xE2\x80\x8F", "\xE2\x81\xA0", "\xEF\xBB\xBF", "\xC2\xA0", "\xC2\xAD" ),
			'',
			$s
		);
		$out = preg_replace( '/[\x00-\x1F\x7F]/', '', $out );
	}
	return $out;
}

/**
 * Storage scrub: strip invisible characters whether raw or percent-encoded,
 * WITHOUT decoding anything else (a legitimate %20 stays %20).
 */
function sitebridge_redirects_scrub( $s ) {
	$s = sitebridge_redirects_strip_invisible( $s );
	$s = preg_replace_callback( '/(?:%[0-9A-Fa-f]{2})+/', function ( $m ) {
		$decoded = rawurldecode( $m[0] );
		$clean   = sitebridge_redirects_strip_invisible( $decoded );
		if ( $clean === $decoded ) {
			return $m[0];
		}
		$enc = '';
		for ( $i = 0, $n = strlen( $clean ); $i < $n; $i++ ) {
			$enc .= '%' . strtoupper( bin2hex( $clean[ $i ] ) );
		}
		return $enc;
	}, $s );
	return trim( (string) $s );
}

/** Percent-decode (up to 3 layers, for double-encoded paths) and strip invisibles. */
function sitebridge_redirects_decode( $s ) {
	$s = (string) $s;
	for ( $i = 0; $i < 3 && preg_match( '/%[0-9A-Fa-f]{2}/', $s ); $i++ ) {
		$s = rawurldecode( $s );
	}
	return trim( sitebridge_redirects_strip_invisible( $s ) );
}

/** Host of home_url(), lowercased, without a leading www. */
function sitebridge_redirects_site_host() {
	static $memo = array();
	$home = home_url( '/' );
	if ( ! isset( $memo[ $home ] ) ) {
		$memo[ $home ] = preg_replace( '/^www\./', '', strtolower( (string) parse_url( $home, PHP_URL_HOST ) ) );
	}
	return $memo[ $home ];
}

/** home_url()'s path prefix ('' for a root install). */
function sitebridge_redirects_home_prefix() {
	$p = (string) parse_url( home_url( '/' ), PHP_URL_PATH );
	return rtrim( $p, '/' );
}

/**
 * Split a source/target into parts. `internal` is true for relative URLs and
 * absolute URLs on this site's host (www or not, any scheme).
 */
function sitebridge_redirects_split( $url ) {
	$url = sitebridge_redirects_scrub( $url );
	// "www.site.com/x" or "site.com/x" with no scheme → treat as protocol-relative.
	if ( $url !== '' && $url[0] !== '/' && ! preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $url ) ) {
		$first = strtolower( (string) strtok( $url, '/?#' ) );
		$bare  = preg_replace( '/^www\./', '', preg_replace( '/:\d+$/', '', $first ) );
		if ( strpos( $first, 'www.' ) === 0 || $bare === sitebridge_redirects_site_host() ) {
			$url = '//' . $url;
		}
	}
	$p    = parse_url( $url );
	$host = ( is_array( $p ) && isset( $p['host'] ) ) ? strtolower( $p['host'] ) : null;
	$path = ( is_array( $p ) && isset( $p['path'] ) ) ? $p['path'] : ( is_array( $p ) ? '' : $url );
	return array(
		'host'     => $host,
		'scheme'   => ( is_array( $p ) && isset( $p['scheme'] ) ) ? strtolower( $p['scheme'] ) : null,
		'internal' => $host === null || preg_replace( '/^www\./', '', $host ) === sitebridge_redirects_site_host(),
		'path'     => $path,
		'query'    => ( is_array( $p ) && isset( $p['query'] ) ) ? $p['query'] : null,
		'fragment' => ( is_array( $p ) && isset( $p['fragment'] ) ) ? $p['fragment'] : null,
	);
}

/**
 * Normalized comparison path: decoded, invisible-stripped, leading slash, no
 * trailing slash, lowercased. Host, scheme, query and fragment are ignored —
 * callers check `internal` separately where the host matters.
 */
function sitebridge_redirects_norm_path( $url ) {
	// Memoized per request: the front-end matcher normalizes every stored rule
	// on every page load. Keyed on input + host so a home_url change can't serve
	// a stale key; capped so a pathological request can't grow it unbounded.
	static $memo = array();
	$mk = sitebridge_redirects_site_host() . "\n" . (string) $url;
	if ( isset( $memo[ $mk ] ) ) {
		return $memo[ $mk ];
	}
	if ( count( $memo ) > 5000 ) {
		$memo = array();
	}
	return $memo[ $mk ] = sitebridge_redirects_norm_path_uncached( $url );
}

function sitebridge_redirects_norm_path_uncached( $url ) {
	$parts = sitebridge_redirects_split( $url );
	$path  = sitebridge_redirects_decode( $parts['path'] );
	$path  = rtrim( '/' . ltrim( $path, '/' ), '/' );
	$path  = $path === '' ? '/' : $path;
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $path, 'UTF-8' ) : strtolower( $path );
}

/** If a source uses the "regex:" prefix, return the bare pattern; else null. */
function sitebridge_redirects_regex_pattern( $source ) {
	$source = (string) $source;
	if ( stripos( $source, 'regex:' ) === 0 ) {
		return substr( $source, 6 );
	}
	return null;
}

/** True when a regex pattern compiles. */
function sitebridge_redirects_regex_valid( $pattern ) {
	$d = chr( 1 );
	return @preg_match( $d . str_replace( $d, '', (string) $pattern ) . $d, '' ) !== false;
}

/** Dedupe key for an entry: normalized path for exact rules, verbatim pattern for regex rules. */
function sitebridge_redirects_key( $source ) {
	$pattern = sitebridge_redirects_regex_pattern( $source );
	if ( $pattern !== null ) {
		return 'regex:' . $pattern;
	}
	return sitebridge_redirects_norm_path( $source );
}

/** True when a target uses regex capture references ($1 / ${1}). */
function sitebridge_redirects_has_captures( $target ) {
	return (bool) preg_match( '/\$\{?[0-9]/', (string) $target );
}

/**
 * Key of the page a target lands on, for chain-following: the normalized path
 * when the target is on this site, null when it is external or uses captures.
 */
function sitebridge_redirects_target_key( $target ) {
	if ( sitebridge_redirects_has_captures( $target ) ) {
		return null;
	}
	$parts = sitebridge_redirects_split( $target );
	return $parts['internal'] ? sitebridge_redirects_norm_path( $target ) : null;
}

/**
 * The one storage format for targets: an absolute URL. Same-site targets are
 * rebuilt on home_url() with the permalink trailing slash, so neither a
 * scheme/www variant nor a missing slash costs an extra canonical hop.
 */
function sitebridge_redirects_absolute( $target ) {
	$target = sitebridge_redirects_scrub( $target );
	if ( $target === '' ) {
		return '';
	}
	$parts = sitebridge_redirects_split( $target );
	if ( ! $parts['internal'] ) {
		return strpos( $target, '//' ) === 0 ? 'https:' . $target : $target;
	}
	$path = (string) $parts['path'];
	$path = '/' . ltrim( $path, '/' );
	$pre  = sitebridge_redirects_home_prefix();
	if ( $pre !== '' && ( $path === $pre || strpos( $path, $pre . '/' ) === 0 ) ) {
		$path = substr( $path, strlen( $pre ) );
		$path = $path === '' ? '/' : $path;
	}
	$last = basename( $path );
	if ( $path !== '/' && strpos( $last, '.' ) === false && ! sitebridge_redirects_has_captures( $path ) ) {
		$path = function_exists( 'user_trailingslashit' ) ? user_trailingslashit( rtrim( $path, '/' ) ) : $path;
	}
	$url = home_url( $path );
	if ( $parts['query'] !== null ) {
		$url .= '?' . $parts['query'];
	}
	if ( $parts['fragment'] !== null ) {
		$url .= '#' . $parts['fragment'];
	}
	return $url;
}

function sitebridge_redirects_all() {
	$r = get_option( SITEBRIDGE_REDIRECTS_OPTION, array() );
	return is_array( $r ) ? $r : array();
}

function sitebridge_redirects_valid_type( $type ) {
	return in_array( (int) $type, array( 301, 302, 307, 308 ), true ) ? (int) $type : 301;
}

/** Index of the exact rule whose source matches $key in $list, or -1. */
function sitebridge_redirects_find( $list, $key ) {
	foreach ( $list as $i => $r ) {
		if ( isset( $r['source'] ) && sitebridge_redirects_key( $r['source'] ) === $key ) {
			return $i;
		}
	}
	return -1;
}

/**
 * Follow $target through the exact rules in $list. $source_key (the rule being
 * written) counts as already visited: reaching it is a loop.
 * Returns {final, via[] (intermediate keys), hops[] (rule sources followed), error|null}.
 */
function sitebridge_redirects_resolve( $list, $target, $source_key ) {
	$cur  = sitebridge_redirects_absolute( $target );
	$seen = array();
	if ( $source_key !== null ) {
		$seen[ $source_key ] = true;
	}
	$via   = array();
	$hops  = array();
	$chain = array( $cur );
	for ( $n = 0; $n < 50; $n++ ) {
		$k = sitebridge_redirects_target_key( $cur );
		if ( $k === null ) {
			break;
		}
		if ( isset( $seen[ $k ] ) ) {
			$error = ( $k === $source_key && empty( $hops ) ) ? 'self_redirect' : 'redirect_loop';
			return array( 'final' => $cur, 'via' => $via, 'hops' => $hops, 'chain' => $chain, 'error' => $error );
		}
		$seen[ $k ] = true;
		$i = sitebridge_redirects_find( $list, $k );
		if ( $i < 0 || empty( $list[ $i ]['target'] ) ) {
			break;
		}
		$via[]   = $k;
		$hops[]  = $list[ $i ]['source'];
		$cur     = sitebridge_redirects_absolute( $list[ $i ]['target'] );
		$chain[] = $cur;
	}
	if ( $n >= 50 ) {
		return array( 'final' => $cur, 'via' => $via, 'hops' => $hops, 'chain' => $chain, 'error' => 'redirect_loop' );
	}
	return array( 'final' => $cur, 'via' => $via, 'hops' => $hops, 'chain' => $chain, 'error' => null );
}

/**
 * The planner every write goes through. Applies $entries in order to a copy of
 * $list (resolve → refuse → flatten → upsert). Pure: never reads or writes the
 * option. When `errors` is non-empty the caller must write nothing.
 */
function sitebridge_redirects_plan( $list, $entries ) {
	$list = array_values( is_array( $list ) ? $list : array() );
	$out  = array(
		'added' => 0, 'updated' => 0, 'skipped' => 0, 'skipped_details' => array(),
		'rules' => array(), 'flattened' => array(), 'resolved' => array(), 'errors' => array(),
	);
	foreach ( array_values( (array) $entries ) as $n => $e ) {
		$e      = is_array( $e ) ? $e : array();
		$source = isset( $e['source'] ) ? sitebridge_redirects_scrub( $e['source'] ) : '';
		$raw_t  = isset( $e['target'] ) ? trim( (string) $e['target'] ) : '';
		$type   = sitebridge_redirects_valid_type( isset( $e['type'] ) ? $e['type'] : 301 );
		if ( $source === '' || sitebridge_redirects_scrub( $raw_t ) === '' ) {
			$out['skipped']++;
			$out['skipped_details'][] = array( 'index' => $n, 'source' => $source, 'reason' => 'source and target are required' );
			continue;
		}
		$pattern = sitebridge_redirects_regex_pattern( $source );
		if ( $pattern !== null && ! sitebridge_redirects_regex_valid( $pattern ) ) {
			$out['skipped']++;
			$out['skipped_details'][] = array( 'index' => $n, 'source' => $source, 'reason' => 'invalid_regex' );
			continue;
		}
		$key = sitebridge_redirects_key( $source );

		// 1–2. Resolve the target to its end; refuse self-redirects and loops.
		if ( sitebridge_redirects_has_captures( $raw_t ) ) {
			$res = array( 'final' => sitebridge_redirects_absolute( $raw_t ), 'via' => array(), 'hops' => array(), 'chain' => array(), 'error' => null );
		} else {
			$res = sitebridge_redirects_resolve( $list, $raw_t, $pattern === null ? $key : null );
		}
		if ( $res['error'] !== null ) {
			$out['errors'][] = array(
				'index'  => $n,
				'source' => $source,
				'target' => $raw_t,
				'code'   => $res['error'],
				'chain'  => array_merge( array( $source ), $res['chain'] ),
				'message' => $res['error'] === 'self_redirect'
					? 'Source and target are the same URL.'
					: 'This redirect would create a loop: ' . implode( ' → ', array_merge( array( $source ), $res['chain'] ) ),
			);
			continue;
		}
		$final     = $res['final'];
		$final_key = sitebridge_redirects_target_key( $final );
		if ( ! empty( $res['via'] ) ) {
			$out['resolved'][] = array( 'source' => $source, 'requested_target' => $raw_t, 'via' => $res['hops'], 'stored_target' => $final );
		}

		// 3. Flatten: every exact rule X → (this source) now points at the final target.
		if ( $pattern === null ) {
			foreach ( $list as $i => $r ) {
				if ( empty( $r['source'] ) || empty( $r['target'] ) || sitebridge_redirects_key( $r['source'] ) === $key ) {
					continue;
				}
				if ( sitebridge_redirects_target_key( $r['target'] ) !== $key ) {
					continue;
				}
				if ( $final_key !== null && sitebridge_redirects_regex_pattern( $r['source'] ) === null
					&& sitebridge_redirects_key( $r['source'] ) === $final_key ) {
					// Guard (resolution should already have refused this): X → X.
					$out['errors'][] = array( 'index' => $n, 'source' => $source, 'target' => $raw_t, 'code' => 'redirect_loop',
						'chain' => array( $r['source'], $source, $final ),
						'message' => 'Flattening ' . $r['source'] . ' would make it redirect to itself.' );
					continue 2;
				}
				$old                  = $r['target'];
				$list[ $i ]['target'] = $final;
				$list[ $i ]['via']    = array_values( array_unique( array_merge(
					isset( $r['via'] ) && is_array( $r['via'] ) ? $r['via'] : array(),
					array( $key ),
					$res['via']
				) ) );
				$out['flattened'][] = array( 'source' => $r['source'], 'old_target' => $old, 'new_target' => $final, 'via' => $source );
			}
		}

		// 4. Upsert.
		$entry = array( 'source' => $source, 'target' => $final, 'type' => $type, 'created' => current_time( 'mysql' ) );
		if ( $pattern !== null ) {
			$entry['regex'] = true;
		}
		if ( ! empty( $res['via'] ) ) {
			$entry['via'] = $res['via'];
		}
		$i = sitebridge_redirects_find( $list, $key );
		if ( $i >= 0 ) {
			$list[ $i ] = $entry;
			$out['updated']++;
			$out['rules'][] = array_merge( array( 'action' => 'update' ), $entry );
		} else {
			$list[] = $entry;
			$out['added']++;
			$out['rules'][] = array_merge( array( 'action' => 'add' ), $entry );
		}
	}
	$out['list']  = array_values( $list );
	$out['total'] = count( $out['list'] );
	return $out;
}

/** Shared add/update logic (REST + admin page). */
function sitebridge_redirects_save( $source, $target, $type = 301, $dry_run = false ) {
	$plan = sitebridge_redirects_plan( sitebridge_redirects_all(), array( array( 'source' => $source, 'target' => $target, 'type' => $type ) ) );
	if ( ! empty( $plan['errors'] ) ) {
		return array( 'error' => $plan['errors'][0]['code'], 'detail' => $plan['errors'][0], 'entry' => null, 'updated' => false, 'count' => count( sitebridge_redirects_all() ) );
	}
	if ( $plan['skipped'] > 0 ) {
		return array( 'error' => $plan['skipped_details'][0]['reason'] === 'invalid_regex' ? 'invalid_regex' : 'bad_input', 'entry' => null, 'updated' => false, 'count' => count( sitebridge_redirects_all() ) );
	}
	if ( ! $dry_run ) {
		update_option( SITEBRIDGE_REDIRECTS_OPTION, $plan['list'] );
	}
	$rule = $plan['rules'][0];
	unset( $rule['action'] );
	return array(
		'entry'     => $rule,
		'updated'   => $plan['updated'] > 0,
		'count'     => $plan['total'],
		'flattened' => $plan['flattened'],
		'resolved'  => empty( $plan['resolved'] ) ? null : $plan['resolved'][0],
		'dry_run'   => (bool) $dry_run,
	);
}

/** Rules that lead to $source: directly (target) or historically (flattened through it). */
function sitebridge_redirects_leading_to( $list, $source ) {
	$key     = sitebridge_redirects_key( $source );
	$inbound = array();
	$through = array();
	foreach ( $list as $r ) {
		if ( empty( $r['source'] ) || sitebridge_redirects_key( $r['source'] ) === $key ) {
			continue;
		}
		if ( ! empty( $r['target'] ) && sitebridge_redirects_target_key( $r['target'] ) === $key ) {
			$inbound[] = $r;
		} elseif ( isset( $r['via'] ) && is_array( $r['via'] ) && in_array( $key, $r['via'], true ) ) {
			$through[] = $r;
		}
	}
	return array( 'inbound' => $inbound, 'flattened_through' => $through );
}

/** Shared delete logic. Returns number removed. */
function sitebridge_redirects_remove( $source ) {
	$redirects = sitebridge_redirects_all();
	$key    = sitebridge_redirects_key( $source );
	$before = count( $redirects );
	$redirects = array_values( array_filter( $redirects, function ( $r ) use ( $key ) {
		return sitebridge_redirects_key( isset( $r['source'] ) ? $r['source'] : '' ) !== $key;
	} ) );
	update_option( SITEBRIDGE_REDIRECTS_OPTION, $redirects );
	return $before - count( $redirects );
}

/**
 * Every chain, loop and self-redirect among the stored exact rules, plus
 * stored-format debt (non-absolute targets, duplicate sources). Read-only.
 */
function sitebridge_redirects_chains( $list = null ) {
	$list   = $list === null ? sitebridge_redirects_all() : array_values( $list );
	$chains = array(); $loops = array(); $self = array(); $loop_seen = array();
	$non_abs = array(); $dups = array(); $by_key = array(); $regex = 0;
	foreach ( $list as $r ) {
		if ( empty( $r['source'] ) ) {
			continue;
		}
		if ( sitebridge_redirects_regex_pattern( $r['source'] ) !== null ) {
			$regex++;
		} else {
			$by_key[ sitebridge_redirects_key( $r['source'] ) ][] = $r['source'];
		}
		if ( ! empty( $r['target'] ) && ! preg_match( '#^https?://#i', (string) $r['target'] ) ) {
			$non_abs[] = array( 'source' => $r['source'], 'target' => $r['target'] );
		}
	}
	foreach ( $by_key as $k => $sources ) {
		if ( count( $sources ) > 1 ) {
			$dups[] = array( 'key' => $k, 'sources' => $sources );
		}
	}
	foreach ( $list as $r ) {
		if ( empty( $r['source'] ) || empty( $r['target'] ) || sitebridge_redirects_regex_pattern( $r['source'] ) !== null ) {
			continue;
		}
		$k0 = sitebridge_redirects_key( $r['source'] );
		if ( sitebridge_redirects_target_key( $r['target'] ) === $k0 ) {
			$self[] = array( 'source' => $r['source'], 'target' => $r['target'] );
			continue;
		}
		$path = array( array( 'source' => $r['source'], 'target' => $r['target'] ) );
		$seen = array( $k0 => 0 );
		$cur  = $r['target'];
		while ( true ) {
			$k = sitebridge_redirects_target_key( $cur );
			if ( $k === null ) {
				break;
			}
			if ( isset( $seen[ $k ] ) ) {
				$cycle = array_map( function ( $h ) { return $h['source']; }, array_slice( $path, $seen[ $k ] ) );
				$sig   = $cycle;
				sort( $sig );
				$sig = implode( '|', array_map( 'sitebridge_redirects_key', $sig ) );
				if ( ! isset( $loop_seen[ $sig ] ) ) {
					$loop_seen[ $sig ] = true;
					$loops[] = array( 'cycle' => $cycle );
				}
				$path = null;
				break;
			}
			$i = sitebridge_redirects_find( $list, $k );
			if ( $i < 0 || empty( $list[ $i ]['target'] ) ) {
				break;
			}
			$seen[ $k ] = count( $path );
			$path[]     = array( 'source' => $list[ $i ]['source'], 'target' => $list[ $i ]['target'] );
			$cur        = $list[ $i ]['target'];
		}
		if ( $path !== null && count( $path ) > 1 ) {
			$chains[] = array( 'source' => $r['source'], 'hop_count' => count( $path ), 'hops' => $path, 'final' => sitebridge_redirects_absolute( $cur ) );
		}
	}
	return array(
		'clean'                => empty( $chains ) && empty( $loops ) && empty( $self ),
		'chains'               => $chains,
		'loops'                => $loops,
		'self_redirects'       => $self,
		'non_absolute_targets' => $non_abs,
		'duplicate_sources'    => $dups,
		'regex_rules_skipped'  => $regex,
		'total_rules'          => count( $list ),
	);
}

// Fire matching redirects on the front end, early.
add_action( 'template_redirect', function () {
	if ( is_admin() ) {
		return;
	}
	$redirects = sitebridge_redirects_all();
	if ( empty( $redirects ) ) {
		return;
	}
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
	$req      = sitebridge_redirects_norm_path( $request_uri );
	$raw_path = parse_url( $request_uri, PHP_URL_PATH );
	if ( $raw_path === null || $raw_path === false || $raw_path === '' ) {
		$raw_path = '/';
	}

	// Pass 1: exact-path rules (normalized: slash/case/encoding/invisible-char tolerant).
	foreach ( $redirects as $r ) {
		if ( empty( $r['source'] ) || empty( $r['target'] ) ) {
			continue;
		}
		if ( sitebridge_redirects_regex_pattern( $r['source'] ) !== null ) {
			continue; // regex rules run in pass 2
		}
		if ( sitebridge_redirects_norm_path( $r['source'] ) === $req ) {
			$type = sitebridge_redirects_valid_type( isset( $r['type'] ) ? $r['type'] : 301 );
			wp_redirect( (string) $r['target'], $type );
			exit;
		}
	}

	// Pass 2: regex rules ("regex:" prefixed sources), matched against the raw
	// request path in stored order. $1–$9 / ${1}–${9} in the target are replaced
	// with capture groups.
	$delim = chr( 1 );
	foreach ( $redirects as $r ) {
		if ( empty( $r['source'] ) || empty( $r['target'] ) ) {
			continue;
		}
		$pattern = sitebridge_redirects_regex_pattern( $r['source'] );
		if ( $pattern === null ) {
			continue;
		}
		$m = array();
		if ( @preg_match( $delim . str_replace( $delim, '', $pattern ) . $delim, $raw_path, $m ) ) {
			$target = (string) $r['target'];
			for ( $i = min( count( $m ) - 1, 9 ); $i >= 1; $i-- ) {
				$target = str_replace( array( '${' . $i . '}', '$' . $i ), $m[ $i ], $target );
			}
			$type = sitebridge_redirects_valid_type( isset( $r['type'] ) ? $r['type'] : 301 );
			wp_redirect( $target, $type );
			exit;
		}
	}
}, 1 );

add_action( 'rest_api_init', function () {
	$perm = function () { return current_user_can( 'manage_options' ); };
	register_rest_route( SITEBRIDGE_NS, '/redirects', array(
		array( 'methods' => 'GET',    'callback' => 'sitebridge_redirects_rest_list',   'permission_callback' => $perm ),
		array(
			'methods'             => 'POST',
			'callback'            => 'sitebridge_redirects_rest_add',
			'permission_callback' => $perm,
			'args'                => array(
				'source'  => array( 'required' => true,  'type' => 'string' ),
				'target'  => array( 'required' => true,  'type' => 'string' ),
				'type'    => array( 'required' => false, 'type' => 'integer' ),
				'dry_run' => array( 'required' => false, 'type' => 'boolean' ),
			),
		),
		array(
			'methods'             => 'DELETE',
			'callback'            => 'sitebridge_redirects_rest_delete',
			'permission_callback' => $perm,
			'args'                => array( 'source' => array( 'required' => true, 'type' => 'string' ) ),
		),
	) );
	register_rest_route( SITEBRIDGE_NS, '/redirects/import', array(
		'methods'             => 'POST',
		'callback'            => 'sitebridge_redirects_rest_import',
		'permission_callback' => $perm,
		'args'                => array(
			'redirects'   => array( 'required' => false ),
			'csv'         => array( 'required' => false, 'type' => 'string' ),
			'replace_all' => array( 'required' => false, 'type' => 'boolean' ),
			'dry_run'     => array( 'required' => false, 'type' => 'boolean' ),
		),
	) );
	register_rest_route( SITEBRIDGE_NS, '/redirects/chains', array(
		'methods'             => 'GET',
		'callback'            => 'sitebridge_redirects_rest_chains',
		'permission_callback' => $perm,
	) );
} );

function sitebridge_redirects_rest_list() {
	$redirects = sitebridge_redirects_all();
	return array( 'count' => count( $redirects ), 'redirects' => array_values( $redirects ) );
}

function sitebridge_redirects_rest_chains() {
	return array_merge( array( 'plugin_version' => SITEBRIDGE_VERSION ), sitebridge_redirects_chains() );
}

function sitebridge_redirects_loop_error( $err ) {
	return new WP_Error( $err['code'], $err['message'], array( 'status' => 409, 'source' => $err['source'], 'target' => $err['target'], 'chain' => $err['chain'] ) );
}

function sitebridge_redirects_rest_add( WP_REST_Request $req ) {
	$source = trim( (string) $req['source'] );
	$target = trim( (string) $req['target'] );
	if ( $source === '' || $target === '' ) {
		return new WP_Error( 'bad_input', 'source and target are required', array( 'status' => 400 ) );
	}
	$dry = ! empty( $req['dry_run'] );
	$res = sitebridge_redirects_save( $source, $target, $req['type'] !== null ? $req['type'] : 301, $dry );
	if ( ! empty( $res['error'] ) ) {
		if ( isset( $res['detail'] ) ) {
			return sitebridge_redirects_loop_error( $res['detail'] );
		}
		if ( $res['error'] === 'invalid_regex' ) {
			return new WP_Error( 'invalid_regex', 'The "regex:" source pattern does not compile', array( 'status' => 400 ) );
		}
		return new WP_Error( 'bad_input', 'source and target are required', array( 'status' => 400 ) );
	}
	return array(
		'saved'     => ! $dry,
		'dry_run'   => $dry,
		'updated'   => $res['updated'],
		'redirect'  => $res['entry'],
		'count'     => $res['count'],
		'flattened' => $res['flattened'],
		'resolved'  => $res['resolved'],
	);
}

function sitebridge_redirects_rest_delete( WP_REST_Request $req ) {
	$source = trim( (string) $req['source'] );
	if ( $source === '' ) {
		return new WP_Error( 'bad_input', 'source is required', array( 'status' => 400 ) );
	}
	$deleted = sitebridge_redirects_remove( $source );
	$lead    = sitebridge_redirects_leading_to( sitebridge_redirects_all(), $source );
	$out     = array( 'deleted' => $deleted, 'source' => $source, 'count' => count( sitebridge_redirects_all() ) );
	$out['inbound']           = $lead['inbound'];
	$out['flattened_through'] = $lead['flattened_through'];
	$n = count( $lead['inbound'] ) + count( $lead['flattened_through'] );
	$out['warning'] = $n > 0
		? sprintf( '%d other rule(s) lead to %s: `inbound` still targets it; `flattened_through` were repointed past it when it was redirected. Review them — if this URL is live again they may belong back on it.', $n, $source )
		: null;
	return $out;
}

/** Bulk import: one read + one write (none on dry_run or any refusal). */
function sitebridge_redirects_import( $entries, $replace_all = false, $dry_run = false ) {
	$plan = sitebridge_redirects_plan( $replace_all ? array() : sitebridge_redirects_all(), $entries );
	if ( empty( $plan['errors'] ) && ! $dry_run ) {
		update_option( SITEBRIDGE_REDIRECTS_OPTION, $plan['list'] );
	}
	unset( $plan['list'] );
	return $plan;
}

/** Parse CSV text (source,target,type per line; optional header row) into entries. */
function sitebridge_redirects_parse_csv( $csv ) {
	$entries = array();
	$lines   = preg_split( '/\r\n|\r|\n/', (string) $csv );
	foreach ( $lines as $idx => $line ) {
		$line = trim( $line );
		if ( $line === '' ) {
			continue;
		}
		$cols = str_getcsv( $line );
		if ( $idx === 0 && isset( $cols[0] ) && strtolower( trim( $cols[0] ) ) === 'source' ) {
			continue; // header row
		}
		$source = isset( $cols[0] ) ? trim( $cols[0] ) : '';
		$target = isset( $cols[1] ) ? trim( $cols[1] ) : '';
		$type   = isset( $cols[2] ) ? (int) trim( $cols[2] ) : 301;
		if ( $source === '' || $target === '' ) {
			continue;
		}
		$entries[] = array( 'source' => $source, 'target' => $target, 'type' => $type );
	}
	return $entries;
}

function sitebridge_redirects_rest_import( WP_REST_Request $req ) {
	$entries = $req['redirects'];
	if ( ! is_array( $entries ) ) {
		$csv     = $req['csv'];
		$entries = ( is_string( $csv ) && $csv !== '' ) ? sitebridge_redirects_parse_csv( $csv ) : array();
	}
	if ( empty( $entries ) ) {
		return new WP_Error( 'bad_input', 'Provide a non-empty "redirects" array or a "csv" string', array( 'status' => 400 ) );
	}
	$dry = ! empty( $req['dry_run'] );
	$res = sitebridge_redirects_import( $entries, ! empty( $req['replace_all'] ), $dry );
	if ( ! empty( $res['errors'] ) ) {
		return new WP_Error(
			'redirect_loop',
			sprintf( '%d entr%s would create a loop or self-redirect; nothing was written.', count( $res['errors'] ), count( $res['errors'] ) === 1 ? 'y' : 'ies' ),
			array( 'status' => 409, 'errors' => $res['errors'] )
		);
	}
	return array_merge( array( 'imported' => ! $dry, 'dry_run' => $dry ), $res );
}

/* ============================================================================
 * CONTENT: byte-exact search/replace + Yoast canonical/robots meta
 * ----------------------------------------------------------------------------
 * Two write paths the connector can't safely do through core REST:
 *   POST /bam/v1/search-replace  — surgical str_replace() on raw post_content.
 *   POST /bam/v1/yoast-meta      — canonical / robots-noindex (v1.13) plus
 *                                  seo_title / meta_description / focus_keyword
 *                                  (v1.15, page-safe) via *_post_meta.
 * Both are gated behind manage_options, same as the redirect endpoints.
 * ========================================================================== */

add_action( 'rest_api_init', function () {
	$perm = function () { return current_user_can( 'manage_options' ); };

	register_rest_route( SITEBRIDGE_NS, '/search-replace', array(
		'methods'             => 'POST',
		'callback'            => 'sitebridge_search_replace_rest',
		'permission_callback' => $perm,
		'args'                => array(
			'post_id'      => array( 'required' => true,  'type' => 'integer' ),
			'replacements' => array( 'required' => true ),
			'dry_run'      => array( 'required' => false, 'type' => 'boolean' ),
		),
	) );

	register_rest_route( SITEBRIDGE_NS, '/yoast-meta', array(
		'methods'             => 'POST',
		'callback'            => 'sitebridge_yoast_meta_rest',
		'permission_callback' => $perm,
		'args'                => array(
			'post_id'          => array( 'required' => true,  'type' => 'integer' ),
			'post_type'        => array( 'required' => false, 'type' => 'string' ),
			'canonical'        => array( 'required' => false ),
			'robots_noindex'   => array( 'required' => false, 'type' => 'string' ),
			'seo_title'        => array( 'required' => false ),
			'meta_description' => array( 'required' => false ),
			'focus_keyword'    => array( 'required' => false ),
		),
	) );
} );

/**
 * Byte-exact search/replace on raw post_content.
 *
 * The whole reason this exists: editing an href inside ACF block-comment JSON
 * via update_post / wp_update_post() round-trips post_content through
 * wp_slash()/kses, which re-normalizes the unicode escapes ACF stores ( \u0022,
 * \u003c, \r\n, … ). That silently strips block attributes and blanks live
 * sections (the "v1.1 blank-section trap"). So here we:
 *   1. read post_content straight from the DB (no the_content, no client copy),
 *   2. str_replace() each { old, new } pair sequentially on the raw bytes,
 *   3. write back with a raw $wpdb->update() — deliberately NOT wp_update_post().
 *
 * Guards: dry_run defaults true; every `old` must be >= 8 bytes and != `new`;
 * an `expect` count that doesn't match the actual match count aborts the WHOLE
 * request (409, nothing written); max 20 pairs. No transcoding anywhere, so a
 * literal multibyte needle (e.g. U+202F narrow no-break space) matches the exact
 * bytes stored in the row. Trade-off: no revision entry — the response returns
 * md5/byte counts before & after so the change stays reconstructable.
 *
 * OCCURRENCE (v1.20): a pair may carry `occurrence` (1-based) to replace only
 * the Nth match instead of all of them — the only way to fix one of several
 * identical windows without collateral edits. It indexes the working buffer at
 * that pair's turn (earlier pairs already applied), counting non-overlapping
 * matches left to right, exactly as substr_count() does. `expect` still asserts
 * the TOTAL match count; an `occurrence` beyond it aborts the whole request the
 * same way an `expect` mismatch does. Every pair row echoes `occurrence` (null
 * when omitted) so the connector can tell this plugin from one that would
 * silently ignore the key and replace all.
 */
function sitebridge_search_replace_rest( WP_REST_Request $req ) {
	global $wpdb;

	$post_id = (int) $req['post_id'];
	if ( $post_id <= 0 ) {
		return new WP_Error( 'bad_input', 'post_id is required', array( 'status' => 400 ) );
	}

	$replacements = $req['replacements'];
	if ( ! is_array( $replacements ) || empty( $replacements ) ) {
		return new WP_Error( 'bad_input', 'replacements must be a non-empty array', array( 'status' => 400 ) );
	}
	if ( count( $replacements ) > 20 ) {
		return new WP_Error( 'too_many_pairs', 'Maximum 20 replacement pairs per call', array( 'status' => 400 ) );
	}

	$dry_run = ( $req['dry_run'] === null ) ? true : (bool) $req['dry_run'];

	// Validate every pair up front so a bad pair aborts before any mutation.
	$pairs = array();
	foreach ( $replacements as $idx => $r ) {
		if ( ! is_array( $r ) || ! array_key_exists( 'old', $r ) || ! array_key_exists( 'new', $r ) ) {
			return new WP_Error( 'bad_pair', sprintf( 'replacements[%d] must have "old" and "new"', $idx ), array( 'status' => 400 ) );
		}
		$old = (string) $r['old'];
		$new = (string) $r['new'];
		if ( strlen( $old ) < 8 ) { // strlen() = bytes, which is what we want.
			return new WP_Error( 'old_too_short', sprintf( 'replacements[%d].old must be at least 8 bytes (got %d)', $idx, strlen( $old ) ), array( 'status' => 400 ) );
		}
		if ( $old === $new ) {
			return new WP_Error( 'noop_pair', sprintf( 'replacements[%d].old === replacements[%d].new (no-op)', $idx, $idx ), array( 'status' => 400 ) );
		}
		$expect = ( isset( $r['expect'] ) && $r['expect'] !== null && $r['expect'] !== '' ) ? (int) $r['expect'] : null;
		$occurrence = null;
		if ( isset( $r['occurrence'] ) && $r['occurrence'] !== null && $r['occurrence'] !== '' ) {
			$occurrence = filter_var( $r['occurrence'], FILTER_VALIDATE_INT );
			if ( false === $occurrence || $occurrence < 1 ) {
				return new WP_Error( 'bad_occurrence', sprintf( 'replacements[%d].occurrence must be an integer >= 1 (1 = first match)', $idx ), array( 'status' => 400 ) );
			}
		}
		$pairs[] = array( 'old' => $old, 'new' => $new, 'expect' => $expect, 'occurrence' => $occurrence );
	}

	// Read raw content straight from the DB — no filters, no client-supplied copy.
	$content = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
	if ( null === $content ) {
		return new WP_Error( 'not_found', sprintf( 'No post with ID %d', $post_id ), array( 'status' => 404 ) );
	}

	$md5_before   = md5( $content );
	$bytes_before = strlen( $content );

	// Single pass: count each pair against the working buffer (so a pair that
	// only appears AFTER an earlier pair applied still validates), advancing the
	// buffer as we go. Enforce every `expect` before deciding to write anything.
	$working  = $content;
	$report   = array();
	$mismatch = null; // first abort reason, if any
	foreach ( $pairs as $i => $p ) {
		$found = substr_count( $working, $p['old'] );
		$row   = array(
			'old_preview' => sitebridge_sr_preview( $p['old'] ),
			'found'       => $found,
			'expect'      => $p['expect'],
			'occurrence'  => $p['occurrence'],
			'replaced'    => 0,
		);
		if ( 0 === $found ) {
			// v1.21: say WHY nothing matched — escape-encoding or whitespace-class
			// near-miss vs genuine absence (null). Only on found:0 rows, so every
			// other row stays byte-identical to v1.20.
			$row['near_match'] = sitebridge_sr_near_match( $working, $p['old'] );
		}
		$report[] = $row;
		if ( $p['expect'] !== null && $found !== $p['expect'] ) {
			$mismatch = $mismatch ? $mismatch : 'expect_mismatch';
		}
		if ( $p['occurrence'] !== null ) {
			if ( $p['occurrence'] > $found ) {
				$report[ $i ]['occurrence_out_of_range'] = true;
				$mismatch = $mismatch ? $mismatch : 'occurrence_out_of_range';
				continue;
			}
			$working = sitebridge_sr_replace_nth( $working, $p['old'], $p['new'], $p['occurrence'] );
			$report[ $i ]['replaced'] = 1;
		} elseif ( $found > 0 ) {
			$working             = str_replace( $p['old'], $p['new'], $working );
			$report[ $i ]['replaced'] = $found;
		}
	}

	// Any expect mismatch / out-of-range occurrence → abort the whole request,
	// write nothing. Returned as HTTP 200 (not 4xx) on purpose: the connector
	// surfaces the body verbatim, and the per-pair `found` counts are exactly what
	// the caller needs to diagnose the mismatch. Callers must branch on
	// `applied` / `aborted`, not on status code.
	if ( $mismatch ) {
		foreach ( $report as &$row ) {
			$row['replaced'] = 0; // nothing was applied
		}
		unset( $row );
		return array(
			'post_id'      => $post_id,
			'dry_run'      => $dry_run,
			'applied'      => false,
			'aborted'      => true,
			'reason'       => $mismatch,
			'message'      => ( 'occurrence_out_of_range' === $mismatch )
				? 'A pair\'s occurrence exceeds its match count (see pairs[].found / occurrence_out_of_range). Nothing was written.'
				: 'A pair\'s match count differs from its expect (see pairs[].found). Nothing was written.',
			'pairs'        => $report,
			'md5_before'   => $md5_before,
			'md5_after'    => $md5_before,
			'bytes_before' => $bytes_before,
			'bytes_after'  => $bytes_before,
		);
	}

	$new_content = $working;
	$md5_after   = md5( $new_content );
	$bytes_after = strlen( $new_content );

	$applied = false;
	if ( ! $dry_run && $md5_after !== $md5_before ) {
		// Raw write — $wpdb->update() escapes for SQL only; it does NOT slash or
		// kses the value, so the stored bytes are exactly $new_content.
		$updated = $wpdb->update(
			$wpdb->posts,
			array( 'post_content' => $new_content ),
			array( 'ID' => $post_id )
		);
		if ( false === $updated ) {
			return new WP_Error( 'db_error', 'Database update failed', array( 'status' => 500 ) );
		}
		clean_post_cache( $post_id );
		$applied = true;
	}

	return array(
		'post_id'      => $post_id,
		'dry_run'      => $dry_run,
		'applied'      => $applied,
		'pairs'        => $report,
		'md5_before'   => $md5_before,
		'md5_after'    => $md5_after,
		'bytes_before' => $bytes_before,
		'bytes_after'  => $bytes_after,
	);
}

/**
 * Replace only the $n-th (1-based) non-overlapping occurrence of $old — the same
 * left-to-right, non-overlapping walk substr_count() uses, so `occurrence`
 * always agrees with `found`. Caller guarantees 1 <= $n <= found.
 */
function sitebridge_sr_replace_nth( $haystack, $old, $new, $n ) {
	$pos = -strlen( $old );
	for ( $k = 0; $k < $n; $k++ ) {
		$pos = strpos( $haystack, $old, $pos + strlen( $old ) );
		if ( false === $pos ) {
			return $haystack;
		}
	}
	return substr_replace( $haystack, $new, $pos, strlen( $old ) );
}

/** Short, safe preview of an `old` needle for the response (first ~60 bytes). */
function sitebridge_sr_preview( $s ) {
	$s = (string) $s;
	return ( strlen( $s ) <= 60 ) ? $s : substr( $s, 0, 60 ) . '…';
}

/**
 * Diagnose a found:0 pair (v1.21). Returns null when nothing resembling `old`
 * is in the content, otherwise an array describing the closest near-miss:
 *
 *   kind           block_json | block_json_pretty | unescaped | whitespace,
 *                  or "<escape kind>+whitespace" when both apply
 *   found          how many times the variant matches
 *   offset         byte offset of the first variant match in the stored content
 *   stored_preview the stored bytes around that match (exact — copy from here)
 *   hint           what to resend
 *
 * The three failure modes this separates were indistinguishable before: a
 * needle typed plainly against block-attribute JSON (which stores < > & " --
 * as backslash-u escapes in the compact form, or / and " backslash-escaped in
 * the older pretty-printed form), a needle carrying escapes the content does
 * not have, and an invisible whitespace-class difference (U+00A0 no-break
 * space, U+202F, a literal "\r\n" sequence, &nbsp;). Each one used to be a
 * bare found:0, and operators marked fixable pages as blocked over it.
 * Matching stays byte-exact; this only explains, it never widens what is
 * replaced.
 */
function sitebridge_sr_near_match( $content, $old ) {
	$bs = chr( 92 );

	// Escape-encoding variants of the needle, in the order they're worth trying.
	$variants = array( 'exact' => $old );
	$compact  = str_replace(
		array( '--', '<', '>', '&', '"' ),
		array( $bs . 'u002d' . $bs . 'u002d', $bs . 'u003c', $bs . 'u003e', $bs . 'u0026', $bs . 'u0022' ),
		$old
	);
	if ( $compact !== $old ) {
		$variants['block_json'] = $compact;
	}
	$pretty = str_replace( array( '/', '"' ), array( $bs . '/', $bs . '"' ), $old );
	if ( $pretty !== $old ) {
		$variants['block_json_pretty'] = $pretty;
	}
	$decoded = sitebridge_sr_unescape( $old );
	if ( $decoded !== $old ) {
		$variants['unescaped'] = $decoded;
	}

	$hints = array(
		'block_json'        => 'The stored bytes match once `old` gets compact block-JSON escaping (< > & " -- as backslash-u sequences). Resend the pair with escape:"block_json" (connector 2.14+), or send those escaped bytes yourself.',
		'block_json_pretty' => 'The stored bytes match once / and " in `old` are backslash-escaped (older pretty-printed block JSON). Resend the pair with escape:"block_json_pretty" (connector 2.14.1+).',
		'unescaped'         => '`old` carries backslash escapes the stored content does not have — the characters are stored plainly here. Resend without escaping (escape:"none").',
		'whitespace'        => 'The stored bytes differ from `old` only in whitespace class (e.g. U+00A0 no-break space, U+202F, a literal "\r\n" sequence, or &nbsp; where `old` has a plain space or newline). Copy the exact bytes from stored_preview.',
	);

	// 1. Exact byte match of an escape variant.
	foreach ( $variants as $kind => $needle ) {
		if ( 'exact' === $kind || '' === $needle ) {
			continue;
		}
		$pos = strpos( $content, $needle );
		if ( false !== $pos ) {
			return array(
				'kind'           => $kind,
				'found'          => substr_count( $content, $needle ),
				'offset'         => $pos,
				'stored_preview' => sitebridge_sr_stored_preview( $content, $pos, strlen( $needle ) ),
				'hint'           => $hints[ $kind ],
			);
		}
	}

	// 2. Whitespace-class-insensitive match of each variant: split the needle on
	//    whitespace runs and let any whitespace run (incl. NBSP / literal \r\n /
	//    &nbsp;) sit between the pieces. Byte-level regex, no /u.
	$ws = '(?:[ \t\r\n]|\xC2\xA0|\xE2\x80[\x80-\x8A\xAF]|\xE2\x81\x9F|\xE3\x80\x80|' . $bs . $bs . '[rnt]|&nbsp;)';
	foreach ( $variants as $kind => $needle ) {
		$pieces = preg_split( '/' . $ws . '+/', $needle, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $pieces ) || count( $pieces ) < 2 ) {
			continue; // no whitespace in the needle → nothing to relax
		}
		$pattern = '/' . implode( $ws . '+', array_map( 'preg_quote', $pieces, array_fill( 0, count( $pieces ), '/' ) ) ) . '/';
		$n = preg_match_all( $pattern, $content, $m, PREG_OFFSET_CAPTURE );
		if ( $n ) {
			$pos = $m[0][0][1];
			$len = strlen( $m[0][0][0] );
			$k   = ( 'exact' === $kind ) ? 'whitespace' : $kind . '+whitespace';
			return array(
				'kind'           => $k,
				'found'          => $n,
				'offset'         => $pos,
				'stored_preview' => sitebridge_sr_stored_preview( $content, $pos, $len ),
				'hint'           => ( 'exact' === $kind ) ? $hints['whitespace'] : $hints[ $kind ] . ' ' . $hints['whitespace'],
			);
		}
	}

	return null;
}

/** Decode the JSON-style escapes a caller may have typed: \uXXXX, \/ and \" . */
function sitebridge_sr_unescape( $s ) {
	$bs = chr( 92 );
	$s  = preg_replace_callback(
		'/' . $bs . $bs . 'u([0-9a-fA-F]{4})/',
		function ( $m ) {
			$ch = json_decode( '"' . chr( 92 ) . 'u' . $m[1] . '"' );
			return is_string( $ch ) ? $ch : $m[0]; // lone surrogate half → leave as-is
		},
		$s
	);
	return str_replace( array( $bs . '/', $bs . '"' ), array( '/', '"' ), $s );
}

/** Exact stored bytes around a match, trimmed to UTF-8 boundaries, ≤ ~200 bytes. */
function sitebridge_sr_stored_preview( $content, $pos, $len ) {
	$start = max( 0, $pos - 24 );
	$take  = min( $len + 48, 200 );
	return function_exists( 'mb_strcut' ) ? mb_strcut( $content, $start, $take, 'UTF-8' ) : substr( $content, $start, $take );
}

/**
 * Write Yoast meta server-side.
 *
 * canonical and robots-noindex have owned this path since v1.13 — they aren't
 * dependably core-REST-writable at all. v1.15 pulls seo_title /
 * meta_description / focus_keyword in as well: the core-REST route Yoast
 * exposes for them silently drops the write on `page` post types (HTTP 200,
 * meta never persists), so the connector needs a post-type-agnostic path with
 * a read-back it can trust. All five go through update_post_meta()/
 * delete_post_meta(); an empty string clears. Partial update: only params
 * actually passed are touched. canonical is normalized (single trailing slash
 * stripped unless the path is "/"). Response echoes the resulting effective
 * values READ BACK from the DB so the caller can verify the write landed.
 */
function sitebridge_yoast_meta_rest( WP_REST_Request $req ) {
	$post_id = (int) $req['post_id'];
	if ( $post_id <= 0 || ! get_post( $post_id ) ) {
		return new WP_Error( 'not_found', sprintf( 'No post with ID %d', $post_id ), array( 'status' => 404 ) );
	}

	$changed = array();

	if ( $req['canonical'] !== null ) {
		$canonical = (string) $req['canonical'];
		if ( trim( $canonical ) === '' ) {
			delete_post_meta( $post_id, '_yoast_wpseo_canonical' );
			$changed[] = 'canonical';
		} else {
			$canonical = sitebridge_normalize_canonical( $canonical );
			update_post_meta( $post_id, '_yoast_wpseo_canonical', $canonical );
			$changed[] = 'canonical';
		}
	}

	if ( $req['robots_noindex'] !== null ) {
		$mode = strtolower( trim( (string) $req['robots_noindex'] ) );
		$map  = array( 'noindex' => '1', 'index' => '2' ); // Yoast convention.
		if ( $mode === 'default' ) {
			delete_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex' );
			$changed[] = 'robots_noindex';
		} elseif ( isset( $map[ $mode ] ) ) {
			update_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', $map[ $mode ] );
			$changed[] = 'robots_noindex';
		} else {
			return new WP_Error( 'bad_input', 'robots_noindex must be one of: index, noindex, default', array( 'status' => 400 ) );
		}
	}

	// v1.15: title / metadesc / focuskw — post-type-agnostic, empty string clears.
	$text_fields = array(
		'seo_title'        => '_yoast_wpseo_title',
		'meta_description' => '_yoast_wpseo_metadesc',
		'focus_keyword'    => '_yoast_wpseo_focuskw',
	);
	foreach ( $text_fields as $param => $meta_key ) {
		if ( $req[ $param ] === null ) {
			continue;
		}
		$value = (string) $req[ $param ];
		if ( trim( $value ) === '' ) {
			delete_post_meta( $post_id, $meta_key );
		} else {
			update_post_meta( $post_id, $meta_key, sanitize_text_field( $value ) );
		}
		$changed[] = $param;
	}

	if ( empty( $changed ) ) {
		return new WP_Error( 'no_op', 'Pass at least one of: canonical, robots_noindex, seo_title, meta_description, focus_keyword', array( 'status' => 400 ) );
	}

	// Read back the stored values so the caller sees ground truth.
	$raw_robots       = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true );
	$robots_effective = ( $raw_robots === '1' ) ? 'noindex' : ( ( $raw_robots === '2' ) ? 'index' : 'default' );

	return array(
		'post_id'   => $post_id,
		'changed'   => $changed,
		'effective' => array(
			'canonical'        => (string) get_post_meta( $post_id, '_yoast_wpseo_canonical', true ),
			'robots_noindex'   => $robots_effective,
			'seo_title'        => (string) get_post_meta( $post_id, '_yoast_wpseo_title', true ),
			'meta_description' => (string) get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ),
			'focus_keyword'    => (string) get_post_meta( $post_id, '_yoast_wpseo_focuskw', true ),
		),
	);
}

/**
 * Canonical normalization guard (Feature 4). Strip a SINGLE trailing slash
 * unless the URL path is exactly "/" (root). Scheme/host/port/query/fragment are
 * preserved. Root-only URLs (https://example.com/) are left untouched.
 */
function sitebridge_normalize_canonical( $url ) {
	$url = trim( (string) $url );
	if ( $url === '' ) {
		return '';
	}
	$parts = wp_parse_url( $url );
	if ( ! is_array( $parts ) || ! isset( $parts['path'] ) ) {
		return $url;
	}
	$path = $parts['path'];
	if ( $path !== '/' && substr( $path, -1 ) === '/' ) {
		$parts['path'] = substr( $path, 0, -1 ); // one slash only
		return sitebridge_build_url( $parts );
	}
	return $url;
}

/** Reassemble a URL from wp_parse_url() parts (enough for canonical use). */
function sitebridge_build_url( $p ) {
	$url = '';
	if ( ! empty( $p['scheme'] ) ) {
		$url .= $p['scheme'] . '://';
	}
	if ( ! empty( $p['host'] ) ) {
		$url .= $p['host'];
		if ( ! empty( $p['port'] ) ) {
			$url .= ':' . $p['port'];
		}
	}
	if ( isset( $p['path'] ) ) {
		$url .= $p['path'];
	}
	if ( ! empty( $p['query'] ) ) {
		$url .= '?' . $p['query'];
	}
	if ( ! empty( $p['fragment'] ) ) {
		$url .= '#' . $p['fragment'];
	}
	return $url;
}

/* ============================================================================
 * ACF FIELDS: safe page-level (meta-box) field writes (v1.17)
 * ----------------------------------------------------------------------------
 * POST /bam/v1/acf-fields — body: post_id, fields { name-or-key: value },
 * optional clear_stale_rows (default true).
 *
 * Why core REST can't do this: ACF's REST layer resolves the sub-fields of a
 * seamless clone with COMPOSITE keys ("{cloneKey}_{subKey}"), and
 * acf_update_value() writes whatever key it was handed into the "_"-prefixed
 * reference row in postmeta. The front end resolves values THROUGH that
 * reference (get_field → "_hero_banner_badges" → acf_get_field(key)); a
 * composite key doesn't resolve outside the REST/clone loading context, so the
 * template renders nothing — while REST read-back, which re-derives fields from
 * the group schema and never consults the reference rows, keeps reporting the
 * written values as if all were well. Verified against ACF PRO 6.8.4
 * (rest-api/class-acf-rest-api.php::update_fields() resolves via
 * acf_search_fields() over the clone-flattened composite-key fields;
 * acf-value-functions.php::acf_update_value() stores $field['key'] as the
 * reference). Same root cause as the July 2026 hero-rollout pointer
 * corruption, where connector writes prepended the clone key as a prefix.
 *
 * So here we:
 *   1. resolve every incoming selector to its REAL field object up front
 *      (acf_get_field by key or by name; composite keys are refused) — any
 *      unresolvable selector aborts the whole request before a single write,
 *   2. write through update_field() with the field KEY, so ACF stores value
 *      AND reference rows exactly as an admin save does,
 *   3. repair any composite-corrupted reference row already on the post
 *      (damage left by past core-REST writes — every write self-heals the page),
 *   4. delete the stale higher-index rows a shrinking repeater leaves behind,
 *   5. read the result back THROUGH the reference rows — the same resolution
 *      path the front-end template uses — so `reference_ok` in the response is
 *      a render-truthful verification, not an input echo,
 *   6. return post_content md5 before/after to prove content was untouched.
 *
 * Partial update is guaranteed by construction: the loop only ever calls
 * update_field() for selectors present in `fields`.
 *
 * NULL VALUES (v1.17.1): JSON `null` is not something ACF can store. Passing it
 * for an empty image sub-field leaves a value/reference row pair the front end
 * resolves to nothing — the broken row observed during the Aug 2026 hero
 * rollout. The storable "no value" is `""`, so nulls anywhere in `fields` are
 * normalized to `""` before any write (a null repeater/group/flexible value
 * becomes `[]`), and the count is reported per field as `nulls_normalized`.
 * ========================================================================== */

add_action( 'rest_api_init', function () {
	register_rest_route( SITEBRIDGE_NS, '/acf-fields', array(
		'methods'             => 'POST',
		'callback'            => 'sitebridge_acf_fields_rest',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
		'args'                => array(
			'post_id'          => array( 'required' => true,  'type' => 'integer' ),
			'fields'           => array( 'required' => true ),
			'clear_stale_rows' => array( 'required' => false, 'type' => 'boolean' ),
		),
	) );
} );

function sitebridge_acf_fields_rest( WP_REST_Request $req ) {
	global $wpdb;

	if ( ! function_exists( 'update_field' ) || ! function_exists( 'acf_get_field' ) ) {
		return new WP_Error( 'acf_missing', 'ACF is not active', array( 'status' => 500 ) );
	}

	$post_id = (int) $req['post_id'];
	$post    = $post_id > 0 ? get_post( $post_id ) : null;
	if ( ! $post ) {
		return new WP_Error( 'not_found', sprintf( 'No post with ID %d', $post_id ), array( 'status' => 404 ) );
	}

	$fields = $req['fields'];
	if ( ! is_array( $fields ) || empty( $fields ) ) {
		return new WP_Error( 'bad_input', 'fields must be a non-empty object of { field-name-or-key: value }', array( 'status' => 400 ) );
	}
	if ( count( $fields ) > 20 ) {
		return new WP_Error( 'too_many_fields', 'Maximum 20 fields per call', array( 'status' => 400 ) );
	}

	$clear_stale = ( $req['clear_stale_rows'] === null ) ? true : (bool) $req['clear_stale_rows'];

	$md5_before = md5( (string) $post->post_content );

	// Resolve every selector up front — one bad selector aborts before any write.
	$resolved = array();
	foreach ( $fields as $selector => $value ) {
		$field = acf_get_field( $selector );
		if ( ! $field || empty( $field['key'] ) || empty( $field['name'] ) ) {
			return new WP_Error(
				'unknown_field',
				sprintf( '"%s" does not resolve to a registered ACF field on this site. Pass the field name (e.g. "hero_banner_badges") or its real field key.', $selector ),
				array( 'status' => 400 )
			);
		}
		// A composite clone key ("field_X_field_Y") is exactly the corruption
		// this route exists to prevent — refuse to write through one.
		if ( substr_count( $field['key'], 'field_' ) > 1 ) {
			return new WP_Error(
				'composite_key',
				sprintf( '"%s" resolved to composite clone key "%s". Refusing: writing through it corrupts the field reference rows. Use the field\'s own name or key.', $selector, $field['key'] ),
				array( 'status' => 409 )
			);
		}
		// A field whose group is located ONLY on blocks lives in the block
		// comment JSON inside post_content, not in postmeta. update_field() would
		// happily write an orphan meta row the block never reads — HTTP 200,
		// reference_ok:true, page unchanged. Refuse before any write.
		$block_group = sitebridge_acf_block_only_group( $field );
		if ( $block_group ) {
			return new WP_Error(
				'block_level_field',
				sprintf(
					'"%s" (%s) belongs to field group "%s", which is located only on blocks (%s). Its value is stored in the block\'s attribute JSON inside post_content, not in page-level postmeta, so writing it here would change nothing on the page. Edit it with search_replace_content (targeting the block JSON) or in the block editor. Nothing was written.',
					$selector,
					$field['key'],
					isset( $block_group['title'] ) ? $block_group['title'] : $block_group['key'],
					implode( ', ', $block_group['_blocks'] )
				),
				array( 'status' => 409, 'field_key' => $field['key'], 'field_group' => $block_group['key'], 'blocks' => $block_group['_blocks'] )
			);
		}
		// JSON null is not storable — normalize it to ACF's empty value before it
		// can write a reference row the front end resolves to nothing.
		$nulls = 0;
		if ( $value === null && in_array( $field['type'], array( 'repeater', 'flexible_content', 'group' ), true ) ) {
			$value = array();
			$nulls = 1;
		} else {
			$value = sitebridge_acf_normalize_nulls( $value, $nulls );
		}

		$resolved[] = array( 'field' => $field, 'value' => $value, 'nulls' => $nulls );
	}

	// Hero exclusivity guard (theme profile, see CONFIG): a page that renders the
	// hero from a block must not also enable the meta-box hero — double render.
	if ( SITEBRIDGE_HERO_BLOCK !== '' && SITEBRIDGE_HERO_TOGGLE !== '' ) {
		foreach ( $resolved as $r ) {
			if ( $r['field']['name'] === SITEBRIDGE_HERO_TOGGLE
				&& ! empty( $r['value'] )
				&& strpos( (string) $post->post_content, '<!-- wp:' . SITEBRIDGE_HERO_BLOCK ) !== false ) {
				return new WP_Error(
					'hero_conflict',
					sprintf( 'Post %d contains a %s block; enabling %s as well would render the hero twice. Leave the toggle false on block pages (the block is the hero).', $post_id, SITEBRIDGE_HERO_BLOCK, SITEBRIDGE_HERO_TOGGLE ),
					array( 'status' => 409 )
				);
			}
		}
	}

	$results = array();
	foreach ( $resolved as $r ) {
		$field = $r['field'];
		$name  = $field['name'];

		$is_repeater = ( $field['type'] === 'repeater' && is_array( $r['value'] ) );
		$after_count = $is_repeater ? count( $r['value'] ) : 0;

		// Rows above the incoming row count, measured BEFORE the write: what this
		// shrink actually strands, whoever ends up clearing it.
		$stale_found = $is_repeater
			? count( sitebridge_acf_repeater_rows_from( $post_id, $name, $after_count ) )
			: 0;

		// The write. Return value is NOT the verification (update_metadata()
		// returns false on an unchanged value) — the read-back below is.
		update_field( $field['key'], $r['value'], $post_id );

		// A shrinking repeater leaves its old higher-index rows behind. ACF's own
		// repeater update_value() already deletes the rows of sub-fields still in
		// the group schema, so this sweep normally finds nothing to do — which is
		// why `stale_rows_deleted` is legitimately 0 on a clean shrink and
		// `stale_rows_found` is the number a caller is actually asking for. What
		// the sweep does catch is what ACF cannot know about: rows of sub-fields
		// since removed from the group, and rows orphaned above a stale count row.
		$stale_delete = ( $clear_stale && $is_repeater )
			? sitebridge_acf_repeater_rows_from( $post_id, $name, $after_count )
			: array();

		$results[ $name ] = array(
			'field_key'          => $field['key'],
			'type'               => $field['type'],
			'stale_rows_found'   => $stale_found,
			'stale_rows_deleted' => $stale_delete ? sitebridge_acf_delete_meta_keys( $post_id, $stale_delete ) : 0,
			'nulls_normalized'   => (int) $r['nulls'],
		);
	}

	// Heal composite-corrupted reference rows anywhere on this post (including
	// fields this call didn't touch) left behind by past core-REST writes.
	$repaired = sitebridge_acf_repair_references( $post_id );

	clean_post_cache( $post_id );

	// Read back through the reference rows — the front end's resolution path.
	foreach ( $resolved as $r ) {
		$results[ $r['field']['name'] ]['state'] = sitebridge_acf_field_state( $post_id, $r['field'] );
	}

	// Fresh from the DB: prove post_content was untouched by the whole call.
	$content_after = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
	$md5_after     = md5( $content_after );

	return array(
		'post_id'             => $post_id,
		'fields'              => $results,
		'repaired_references' => $repaired,
		'content_md5_before'  => $md5_before,
		'content_md5_after'   => $md5_after,
		'content_untouched'   => ( $md5_before === $md5_after ),
	);
}

/**
 * The field group a field belongs to, IF that group's location rules place it
 * on blocks only (every OR-group carries a `block == …` rule) — i.e. its values
 * are block attributes in post_content and never page-level postmeta. Returns
 * the group with the matched block names in `_blocks`, or null (page-level,
 * mixed-location, or undeterminable — the route's pre-v1.20 behavior).
 * Sub-fields are walked up through their parent fields to the group.
 */
function sitebridge_acf_block_only_group( $field ) {
	if ( ! function_exists( 'acf_get_field_group' ) ) {
		return null;
	}
	$group  = null;
	$parent = isset( $field['parent'] ) ? $field['parent'] : null;
	for ( $depth = 0; $parent && $depth < 10; $depth++ ) {
		$group = acf_get_field_group( $parent );
		if ( $group ) {
			break;
		}
		$up     = acf_get_field( $parent );
		$parent = ( $up && isset( $up['parent'] ) ) ? $up['parent'] : null;
	}
	$blocks = sitebridge_acf_group_block_only_blocks( $group );
	if ( $blocks === null ) {
		return null;
	}
	$group['_blocks'] = $blocks;
	return $group;
}

/**
 * The REAL registered field behind a possibly clone-flattened one. ACF's
 * acf_get_fields() returns a seamless clone's sub-fields with composite keys
 * ("field_<clone>_field_<sub>"); the real field is the last "field_…" segment.
 * Returns the real field (with the caller's name preserved) or the input
 * unchanged when the key isn't composite or the tail doesn't resolve.
 */
function sitebridge_acf_real_field( $field ) {
	if ( empty( $field['key'] ) || substr_count( $field['key'], 'field_' ) < 2 ) {
		return $field;
	}
	$tail = 'field_' . substr( $field['key'], strrpos( $field['key'], 'field_' ) + 6 );
	$real = function_exists( 'acf_get_field' ) ? acf_get_field( $tail ) : false;
	if ( ! $real || empty( $real['key'] ) ) {
		return $field;
	}
	return $real;
}

/**
 * The block names a field group is located on, IF every OR-branch of its
 * location rules carries a `block == …` rule (block-only group); null for a
 * page-level, mixed-location, or undeterminable group. Shared by the write
 * route's v1.20 guard and the v1.22 read route.
 */
function sitebridge_acf_group_block_only_blocks( $group ) {
	if ( empty( $group ) || empty( $group['location'] ) || ! is_array( $group['location'] ) ) {
		return null;
	}
	$blocks = array();
	foreach ( $group['location'] as $and_rules ) {
		$has_block = false;
		foreach ( (array) $and_rules as $rule ) {
			if ( isset( $rule['param'], $rule['operator'] ) && 'block' === $rule['param'] && '==' === $rule['operator'] ) {
				$has_block = true;
				$blocks[]  = isset( $rule['value'] ) ? (string) $rule['value'] : 'block';
			}
		}
		if ( ! $has_block ) {
			return null; // this OR-branch targets something other than a block
		}
	}
	return array_values( array_unique( $blocks ) );
}

/* ============================================================================
 * ACF FIELDS: authenticated page-level (meta-box) field READS (v1.22)
 * ----------------------------------------------------------------------------
 * GET /bam/v1/acf-fields/{post_id} — query: group (key or title, optional),
 * format (bool, default false), verify (bool, default false).
 *
 * The read mirror of the POST route above. Until now the connector read
 * page-level ACF values through core REST's `acf` key, which only exists when
 * the field group has "Show in REST API" switched on — a manual, per-site,
 * per-group admin setting that also publishes the values to unauthenticated
 * readers. This route needs no such setting and is gated like the write
 * route (manage_options + Application Password), so a site is readable the
 * moment the plugin is installed, with nothing exposed publicly.
 *
 * Deliberately dumb: no group allowlist, no post-type assumptions. It returns
 * every page-level group whose location rules match the post, with values
 * read by FIELD KEY through get_field() — i.e. through the `_`-reference rows,
 * the same resolution the front end uses, so a corrupted reference reads back
 * empty here exactly as it renders empty on the page. Which fields matter is
 * the caller's judgment.
 *
 * Values are UNFORMATTED by default (raw stored shape — image fields are
 * attachment IDs, not arrays), so what this returns is what the POST route
 * accepts: read → modify → write round-trips. `format=1` opts into ACF's
 * formatting filters; it is off by default because theme value-filters can
 * fatal (the capability collector avoids get_field() for the same reason),
 * and each group's read is try/catch-guarded so one bad filter degrades to a
 * per-group error rather than a failed request.
 *
 * Block-only groups (every location branch is a `block == …` rule) are listed
 * by name under `block_only_groups` with NO values — their values are block
 * attributes inside post_content, read via the post content and edited via
 * /search-replace — so the caller is told where to look instead of seeing
 * silence. Read-only by construction: no option, transient, or meta write.
 * ========================================================================== */

add_action( 'rest_api_init', function () {
	register_rest_route( SITEBRIDGE_NS, '/acf-fields/(?P<post_id>\d+)', array(
		'methods'             => 'GET',
		'callback'            => 'sitebridge_acf_fields_read_rest',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
		'args'                => array(
			'post_id' => array( 'required' => true,  'type' => 'integer' ),
			'group'   => array( 'required' => false, 'type' => 'string' ),
			'format'  => array( 'required' => false, 'type' => 'boolean' ),
			'verify'  => array( 'required' => false, 'type' => 'boolean' ),
		),
	) );
} );

function sitebridge_acf_fields_read_rest( WP_REST_Request $req ) {
	if ( ! function_exists( 'get_field' ) || ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
		return new WP_Error( 'acf_missing', 'ACF is not active', array( 'status' => 500 ) );
	}

	$post_id = (int) $req['post_id'];
	$post    = $post_id > 0 ? get_post( $post_id ) : null;
	if ( ! $post ) {
		return new WP_Error( 'not_found', sprintf( 'No post with ID %d', $post_id ), array( 'status' => 404 ) );
	}

	$want   = ( $req['group'] !== null ) ? trim( (string) $req['group'] ) : '';
	$format = ( $req['format'] !== null ) && filter_var( $req['format'], FILTER_VALIDATE_BOOLEAN );
	$verify = ( $req['verify'] !== null ) && filter_var( $req['verify'], FILTER_VALIDATE_BOOLEAN );

	// Groups whose location rules match this post — ACF's own matcher, so
	// post type, template, taxonomy, page-parent rules etc. all apply.
	$matched = (array) acf_get_field_groups( array(
		'post_id'   => $post_id,
		'post_type' => $post->post_type,
	) );

	// Block-only groups never match a post context in ACF's matcher, so they
	// are found from the full group list instead, and listed only when one of
	// their blocks is actually present in this post's content.
	$block_only = array();
	foreach ( (array) acf_get_field_groups() as $group ) {
		if ( empty( $group['key'] ) ) {
			continue;
		}
		$blocks = sitebridge_acf_group_block_only_blocks( $group );
		if ( $blocks === null ) {
			continue;
		}
		$present = array();
		foreach ( $blocks as $b ) {
			if ( function_exists( 'has_block' ) ? has_block( $b, $post ) : ( strpos( (string) $post->post_content, '<!-- wp:' . $b ) !== false ) ) {
				$present[] = $b;
			}
		}
		if ( $present ) {
			$block_only[] = array(
				'key'    => $group['key'],
				'title'  => isset( $group['title'] ) ? (string) $group['title'] : '',
				'blocks' => $present,
			);
		}
	}

	$groups     = array();
	$found_want = false;

	foreach ( $matched as $group ) {
		if ( empty( $group['key'] ) ) {
			continue;
		}
		$title = isset( $group['title'] ) ? (string) $group['title'] : '';
		if ( $want !== '' && $want !== $group['key'] && strcasecmp( $want, $title ) !== 0 ) {
			continue;
		}
		$found_want = true;

		// Defensive: ACF shouldn't hand a block-only group back for a post
		// context, but if it does its values aren't in postmeta — skip it.
		if ( sitebridge_acf_group_block_only_blocks( $group ) !== null ) {
			continue;
		}

		$entry = array( 'key' => $group['key'], 'title' => $title, 'fields' => array(), 'types' => array(), 'keys' => array() );
		try {
			foreach ( (array) acf_get_fields( $group ) as $field ) {
				if ( empty( $field['key'] ) || empty( $field['name'] ) ) {
					continue;
				}
				// v1.22.1: a seamless clone's sub-fields arrive from acf_get_fields()
				// with COMPOSITE keys ("{cloneKey}_{subKey}") — the canary site
				// read every hero field as null because get_field() by a composite
				// key resolves nothing outside ACF's clone-loading context (the
				// same fact the write route refuses to write through). Reading by
				// NAME resolves through the post's "_{name}" reference row to the
				// REAL field, whether or not the clone prefixes names; the key we
				// report is that real key (what set_acf_fields accepts), falling
				// back to the composite only if the tail doesn't resolve.
				$real = sitebridge_acf_real_field( $field );
				$entry['types'][ $field['name'] ]  = isset( $real['type'] ) ? $real['type'] : ( isset( $field['type'] ) ? $field['type'] : '' );
				$entry['keys'][ $field['name'] ]   = $real['key'];
				$entry['fields'][ $field['name'] ] = ( substr_count( $field['key'], 'field_' ) > 1 )
					? get_field( $field['name'], $post_id, $format )   // composite: only the reference row can resolve it
					: get_field( $field['key'], $post_id, $format );
				if ( $verify ) {
					$entry['state'][ $field['name'] ] = sitebridge_acf_field_state( $post_id, array_merge( $real, array( 'name' => $field['name'] ) ) );
				}
			}
		} catch ( \Throwable $e ) {
			// A theme value-filter blew up inside get_field(); report the group
			// rather than failing the whole read.
			$entry['error'] = sprintf( '%s: %s', get_class( $e ), $e->getMessage() );
		}
		$groups[] = $entry;
	}

	if ( $want !== '' && ! $found_want ) {
		return new WP_Error(
			'group_not_found',
			sprintf( 'No field group "%s" is located on post %d. Groups here: %s', $want, $post_id,
				implode( ', ', array_map( function ( $g ) { return $g['key'] . ' (' . ( isset( $g['title'] ) ? $g['title'] : '' ) . ')'; }, $matched ) ) ?: 'none' ),
			array( 'status' => 404 )
		);
	}

	return array(
		'post_id'           => $post_id,
		'post_type'         => $post->post_type,
		'format'            => $format,
		'groups'            => $groups,
		'block_only_groups' => $block_only,
		'plugin_version'    => SITEBRIDGE_VERSION,
	);
}

/**
 * Recursively replace JSON `null` with ACF's storable empty value (`""`),
 * counting the substitutions. `null` reaches update_field() as "no value" but
 * ACF still writes the field's reference row, leaving a pair the front end
 * resolves to nothing; `""` is what an admin save stores for an emptied field.
 */
function sitebridge_acf_normalize_nulls( $value, &$count ) {
	if ( $value === null ) {
		$count++;
		return '';
	}
	if ( is_array( $value ) ) {
		foreach ( $value as $k => $v ) {
			$value[ $k ] = sitebridge_acf_normalize_nulls( $v, $count );
		}
	}
	return $value;
}

/**
 * Every postmeta key belonging to repeater {$name} at a row index >= $min_index,
 * value rows and their "_" references alike.
 *
 * Two guards keep a neighbouring field's rows out of the result: matching is
 * anchored on the digits that must follow the repeater name (so "{$name}_extra_…"
 * never matches at all), and an index whose "{$name}_{i}" prefix is itself a
 * registered field is skipped entirely — those rows are that field's, not row i
 * of this one. Anything else at or above the index is fair game, including rows
 * of sub-fields no longer in the group.
 */
function sitebridge_acf_repeater_rows_from( $post_id, $name, $min_index ) {
	global $wpdb;

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta}
		 WHERE post_id = %d AND ( meta_key LIKE %s OR meta_key LIKE %s )",
		$post_id,
		$wpdb->esc_like( $name . '_' ) . '%',
		$wpdb->esc_like( '_' . $name . '_' ) . '%'
	) );

	$keys       = array();
	$regex      = '/^_?' . preg_quote( $name, '/' ) . '_(\d+)_/';
	$is_sibling = array();
	foreach ( (array) $rows as $row ) {
		if ( ! preg_match( $regex, $row->meta_key, $m ) || (int) $m[1] < $min_index ) {
			continue;
		}
		$i = (int) $m[1];
		if ( ! isset( $is_sibling[ $i ] ) ) {
			$is_sibling[ $i ] = (bool) acf_get_field( $name . '_' . $i );
		}
		if ( ! $is_sibling[ $i ] ) {
			$keys[] = $row->meta_key;
		}
	}
	return $keys;
}

/** Delete the named postmeta keys off one post; returns the row count deleted. */
function sitebridge_acf_delete_meta_keys( $post_id, array $keys ) {
	global $wpdb;

	if ( empty( $keys ) ) {
		return 0;
	}
	$placeholders = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
	return (int) $wpdb->query( $wpdb->prepare(
		"DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ( $placeholders )",
		array_merge( array( $post_id ), array_values( $keys ) )
	) );
}

/**
 * Repair "_"-prefixed field reference rows corrupted with composite clone keys
 * ("field_X_field_Y..."). Legitimate references on this theme are single field
 * keys; a composite value is always damage from an ACF REST clone write. The
 * repair strips to the FINAL "field_..." segment, and only applies when that
 * candidate resolves to a registered field whose name matches the row it would
 * govern (the row key must end in "_{field name}", which holds for both
 * top-level rows like "_show_hero_banner" and repeater sub-rows like
 * "_hero_banner_badges_0_badge_image"). Anything that doesn't match both
 * checks is left alone and reported as skipped.
 */
function sitebridge_acf_repair_references( $post_id ) {
	global $wpdb;

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta}
		 WHERE post_id = %d AND meta_key LIKE %s AND meta_value LIKE %s",
		$post_id,
		$wpdb->esc_like( '_' ) . '%',
		$wpdb->esc_like( 'field_' ) . '%' . $wpdb->esc_like( '_field_' ) . '%'
	) );

	$repaired = array();
	foreach ( $rows as $row ) {
		$pos       = strrpos( $row->meta_value, 'field_' );
		$candidate = substr( $row->meta_value, $pos );
		$field     = ( $candidate !== $row->meta_value ) ? acf_get_field( $candidate ) : false;

		$entry = array(
			'meta_key' => $row->meta_key,
			'from'     => $row->meta_value,
			'to'       => $candidate,
		);

		if ( ! $field || $field['key'] !== $candidate
			|| substr( $row->meta_key, -strlen( '_' . $field['name'] ) ) !== '_' . $field['name'] ) {
			$entry['repaired'] = false;
			$repaired[]        = $entry;
			continue;
		}

		update_metadata_by_mid( 'post', $row->meta_id, $candidate );
		$entry['repaired'] = true;
		$repaired[]        = $entry;
	}
	return $repaired;
}

/**
 * Render-truthful state of one field on one post: the raw value row, the
 * reference row, and whether that reference resolves back to the field — i.e.
 * whether get_field() on the front end will find it. For repeaters, the same
 * per-row for every sub-field of every row the count says exists.
 */
function sitebridge_acf_field_state( $post_id, $field ) {
	$name      = $field['name'];
	$value     = get_post_meta( $post_id, $name, true );
	$reference = (string) get_post_meta( $post_id, '_' . $name, true );

	$state = array(
		'value'        => $value,
		'reference'    => $reference,
		'reference_ok' => ( $reference === $field['key'] ),
	);

	if ( $field['type'] === 'repeater' && ! empty( $field['sub_fields'] ) ) {
		$count         = (int) $value;
		$state['rows'] = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$row = array();
			foreach ( $field['sub_fields'] as $sub ) {
				$sub_name = $name . '_' . $i . '_' . $sub['name'];
				$sub_ref  = (string) get_post_meta( $post_id, '_' . $sub_name, true );
				$row[ $sub['name'] ] = array(
					'value'        => get_post_meta( $post_id, $sub_name, true ),
					'reference'    => $sub_ref,
					'reference_ok' => ( $sub_ref === $sub['key'] ),
				);
			}
			$state['rows'][] = $row;
		}
	}
	return $state;
}

/* ============================================================================
 * CACHE: purge page caches after a content / redirect / nav change (v1.15)
 * ----------------------------------------------------------------------------
 * POST /bam/v1/purge-cache — body: optional `url` (path or absolute; per-URL
 * purge where the engine supports it) and/or `post_id` (resolves the permalink
 * and cleans that post's WP cache); neither = full-site purge.
 *
 * Why: rebuilt pages sit invisible behind cached stale renders, and some hosts
 * ignore query-string cache-busters entirely. Detects whichever cache layers
 * are present in THIS WordPress and fires their purge APIs. Anything upstream
 * of PHP (CDN, external proxy) is invisible from here — an empty `detected`
 * array is the caller's signal that the stale layer is upstream and needs a
 * host-level purge instead.
 * ========================================================================== */

add_action( 'rest_api_init', function () {
	register_rest_route( SITEBRIDGE_NS, '/purge-cache', array(
		'methods'             => 'POST',
		'callback'            => 'sitebridge_purge_cache_rest',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
		'args'                => array(
			'url'     => array( 'required' => false, 'type' => 'string' ),
			'post_id' => array( 'required' => false, 'type' => 'integer' ),
		),
	) );
} );

function sitebridge_purge_cache_rest( WP_REST_Request $req ) {
	$url     = ( $req['url'] !== null ) ? trim( (string) $req['url'] ) : '';
	$post_id = ( $req['post_id'] !== null ) ? (int) $req['post_id'] : 0;

	if ( $post_id > 0 && ! get_post( $post_id ) ) {
		return new WP_Error( 'not_found', sprintf( 'No post with ID %d', $post_id ), array( 'status' => 404 ) );
	}

	return sitebridge_purge_cache_run( $url, $post_id );
}

// Engine-firing core, callable outside REST (the scheduled-republish merge hook
// purges the republished URL through this exact path).
function sitebridge_purge_cache_run( $url = '', $post_id = 0 ) {
	if ( $post_id > 0 ) {
		clean_post_cache( $post_id );
		if ( $url === '' ) {
			$url = get_permalink( $post_id );
		}
	}

	// A bare path becomes absolute against this site — per-URL engine APIs want
	// the full URL.
	if ( $url !== '' && strpos( $url, 'http://' ) !== 0 && strpos( $url, 'https://' ) !== 0 ) {
		$url = home_url( '/' . ltrim( $url, '/' ) );
	}

	$scope    = ( $url !== '' ) ? 'url' : 'site';
	$detected = array();
	$fired    = array();
	$partial  = array(); // engines detected where only a FULL purge could be fired for a url-scoped request

	// --- WP Engine (mu-plugin). Varnish purge is per-post when given an ID. ----
	if ( class_exists( 'WpeCommon' ) ) {
		$detected[] = 'wpengine';
		if ( method_exists( 'WpeCommon', 'purge_memcached' ) ) {
			WpeCommon::purge_memcached();
		}
		if ( method_exists( 'WpeCommon', 'purge_varnish_cache' ) ) {
			if ( $scope === 'url' && $post_id > 0 ) {
				WpeCommon::purge_varnish_cache( $post_id );
			} else {
				WpeCommon::purge_varnish_cache();
				if ( $scope === 'url' ) {
					$partial[] = 'wpengine';
				}
			}
			$fired[] = 'wpengine';
		}
	}

	// --- Kinsta (mu-plugin). No public per-URL API — always full. -------------
	if ( class_exists( '\Kinsta\Cache' ) ) {
		$detected[] = 'kinsta';
		global $kinsta_cache;
		if ( is_object( $kinsta_cache ) && isset( $kinsta_cache->kinsta_cache_purge )
			&& method_exists( $kinsta_cache->kinsta_cache_purge, 'purge_complete_caches' ) ) {
			$kinsta_cache->kinsta_cache_purge->purge_complete_caches();
			$fired[] = 'kinsta';
			if ( $scope === 'url' ) {
				$partial[] = 'kinsta';
			}
		}
	}

	// --- W3 Total Cache --------------------------------------------------------
	if ( function_exists( 'w3tc_flush_all' ) ) {
		$detected[] = 'w3-total-cache';
		if ( $scope === 'url' && function_exists( 'w3tc_flush_url' ) ) {
			w3tc_flush_url( $url );
		} else {
			w3tc_flush_all();
			if ( $scope === 'url' ) {
				$partial[] = 'w3-total-cache';
			}
		}
		$fired[] = 'w3-total-cache';
	}

	// --- WP Rocket -------------------------------------------------------------
	if ( function_exists( 'rocket_clean_domain' ) ) {
		$detected[] = 'wp-rocket';
		if ( $scope === 'url' && function_exists( 'rocket_clean_files' ) ) {
			rocket_clean_files( array( $url ) );
		} else {
			rocket_clean_domain();
			if ( $scope === 'url' ) {
				$partial[] = 'wp-rocket';
			}
		}
		$fired[] = 'wp-rocket';
	}

	// --- WP Super Cache --------------------------------------------------------
	if ( function_exists( 'wp_cache_clear_cache' ) ) {
		$detected[] = 'wp-super-cache';
		if ( $scope === 'url' && function_exists( 'wpsc_delete_url_cache' ) ) {
			wpsc_delete_url_cache( $url );
		} else {
			wp_cache_clear_cache();
			if ( $scope === 'url' ) {
				$partial[] = 'wp-super-cache';
			}
		}
		$fired[] = 'wp-super-cache';
	}

	// --- LiteSpeed Cache (action API — safe no-op if the listener is gone) -----
	if ( defined( 'LSCWP_V' ) || class_exists( '\LiteSpeed\Purge' ) ) {
		$detected[] = 'litespeed';
		if ( $scope === 'url' ) {
			do_action( 'litespeed_purge_url', $url );
		} else {
			do_action( 'litespeed_purge_all' );
		}
		$fired[] = 'litespeed';
	}

	// --- SiteGround Optimizer (empty arg = purge everything) -------------------
	if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
		$detected[] = 'sg-optimizer';
		sg_cachepress_purge_cache( ( $scope === 'url' ) ? $url : '' );
		$fired[] = 'sg-optimizer';
	}

	// --- Breeze (Cloudways). Action API — full purge only. ---------------------
	if ( class_exists( 'Breeze_PurgeCache' ) ) {
		$detected[] = 'breeze';
		do_action( 'breeze_clear_all_cache' );
		$fired[] = 'breeze';
		if ( $scope === 'url' ) {
			$partial[] = 'breeze';
		}
	}

	// --- NitroPack. Its advanced-cache.php drop-in serves stored pages before
	// WordPress loads, and its own auto-invalidation only hooks post saves, so
	// options-level changes (nav, schema, redirects, Yoast meta) never trigger
	// it. Purge explicitly — for BOTH scopes. nitropack_sdk_purge() purges the
	// local drop-in cache AND calls NitroPack's remote API; the API call can
	// throw, and an unreachable NitroPack must not 500 the rest of the chain.
	// Returns false when the plugin is installed but not connected. -------------
	if ( defined( 'NITROPACK_VERSION' )
		&& ( function_exists( 'nitropack_sdk_purge' ) || function_exists( 'nitropack_purge' ) ) ) {
		$detected[] = 'nitropack';
		$np_ok = false;
		try {
			if ( function_exists( 'nitropack_sdk_purge' ) ) {
				// Per-URL purge is real here (local + remote), so no $partial entry.
				$np_ok = (bool) nitropack_sdk_purge( ( $scope === 'url' ) ? $url : null, null, 'SiteBridge purge_cache' );
			} else {
				// Pre-SDK NitroPack: queues a purge the plugin flushes at shutdown.
				nitropack_purge( ( $scope === 'url' ) ? $url : null, null, 'SiteBridge purge_cache' );
				$np_ok = true;
			}
		} catch ( \Throwable $e ) {
			$np_ok = false;
		}
		if ( $np_ok ) {
			$fired[] = 'nitropack';
		}
	}

	// --- External object cache (Redis/Memcached drop-in). Full purge only:
	// per-URL requests already ran clean_post_cache() above when post_id given. --
	if ( $scope === 'site' && wp_using_ext_object_cache() ) {
		$detected[] = 'object-cache';
		wp_cache_flush();
		$fired[] = 'object-cache';
	}

	if ( empty( $detected ) ) {
		$note = 'No purgeable cache layer detected in WordPress — if the page is still stale, the layer is upstream (CDN/proxy) and needs a host-level purge.';
	} elseif ( ! empty( $partial ) ) {
		$note = sprintf( 'No per-URL purge API for: %s — fired a full-site purge there instead.', implode( ', ', array_unique( $partial ) ) );
	} else {
		$note = null;
	}

	// Detected-but-not-fired must be visible: a NitroPack miss looks exactly
	// like a successful purge to the caller otherwise.
	if ( in_array( 'nitropack', $detected, true ) && ! in_array( 'nitropack', $fired, true ) ) {
		$np_note = 'NitroPack detected but its purge did not fire (plugin not connected, or its API unreachable) — pages may stay stale until NitroPack is purged from its own dashboard.';
		$note    = ( $note === null ) ? $np_note : $note . ' ' . $np_note;
	}

	return array(
		'scope'    => $scope,
		'url'      => ( $url !== '' ) ? $url : null,
		'detected' => $detected,
		'fired'    => $fired,
		'note'     => $note,
	);
}

/* ============================================================================
 * SCHEDULED REPUBLISH  (v1.19.0) — stage a plain staging draft as a Yoast
 * Duplicate Post "Rewrite & Republish" copy of a live post and schedule the
 * merge. The original stays live the whole time; at the scheduled datetime
 * Duplicate Post merges the copy's content into the original (same post ID,
 * slug, permalink, comments) and deletes the copy.
 *
 * Core WP can't do this: post_status=future on a published post takes the URL
 * dark until the schedule fires. Duplicate Post can, but scheduling its copy
 * the normal way re-dates the original — the copy's future post_date rides
 * into the original on merge (Post_Republisher::republish_post_elements clones
 * the copy, dates included, onto the original's ID). So this module captures
 * the original's post_date/post_date_gmt at schedule time and restores them
 * right after the merge, unless the caller opts into re-dating.
 *
 * All Duplicate Post integration below was verified against the 4.7 source
 * (the fleet's installed version):
 *   copy meta:     _dp_original (original ID), _dp_is_rewrite_republish_copy=1,
 *                  _dp_creation_date_gmt
 *   original meta: _dp_has_rewrite_republish_copy (copy ID)
 *   merge trigger: future_to_publish → Post_Republisher::republish_scheduled_post
 *                  → republish() → fires duplicate_post_after_republish (4.6+)
 *                  → delete_copy() (unconditional — hence no delete_copy_after:false)
 * ========================================================================== */

const SITEBRIDGE_V1_NS = 'sitebridge/v1'; // same namespace as capability-findings (new surface; bam/* stays legacy-frozen)

const SITEBRIDGE_REPUBLISH_LOG_OPTION = 'sitebridge_republish_log';

// Staging markers on the copy. _sitebridge_republish_scheduled gates the merge
// hook so manual Duplicate Post use is never touched by this module.
const SITEBRIDGE_REPUBLISH_MARKER_KEY     = '_sitebridge_republish_scheduled';
const SITEBRIDGE_REPUBLISH_YOAST_KEY      = '_sitebridge_copy_yoast_meta';
const SITEBRIDGE_REPUBLISH_DATE_KEY       = '_sitebridge_restore_post_date';
const SITEBRIDGE_REPUBLISH_DATE_GMT_KEY   = '_sitebridge_restore_post_date_gmt';

add_action( 'rest_api_init', function () {
	register_rest_route( SITEBRIDGE_V1_NS, '/schedule-republish', array(
		'methods'             => 'POST',
		'callback'            => 'sitebridge_schedule_republish_rest',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
		'args'                => array(
			'draft_id'              => array( 'required' => true,  'type' => 'integer' ),
			'target_id'             => array( 'required' => true,  'type' => 'integer' ),
			'publish_at'            => array( 'required' => true,  'type' => 'string' ),
			'timezone'              => array( 'required' => false, 'type' => 'string' ),
			'preserve_publish_date' => array( 'required' => false, 'type' => 'boolean' ),
			'copy_yoast_meta'       => array( 'required' => false, 'type' => 'boolean' ),
			'delete_copy_after'     => array( 'required' => false, 'type' => 'boolean' ),
		),
	) );
	register_rest_route( SITEBRIDGE_V1_NS, '/scheduled-republishes', array(
		'methods'             => 'GET',
		'callback'            => 'sitebridge_list_republishes_rest',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
	) );
	register_rest_route( SITEBRIDGE_V1_NS, '/scheduled-republish/(?P<draft_id>\d+)', array(
		'methods'             => 'DELETE',
		'callback'            => 'sitebridge_cancel_republish_rest',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
	) );
} );

function sitebridge_republish_dp_active() {
	// Autoloads via Duplicate Post's composer autoloader when the plugin is active.
	return class_exists( '\Yoast\WP\Duplicate_Post\Post_Republisher' );
}

// Small capped run log in an option so a LATER session (or the list route) can
// confirm a queued batch actually shipped without reading server logs.
function sitebridge_republish_log_append( $entry ) {
	$log = get_option( SITEBRIDGE_REPUBLISH_LOG_OPTION, array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}
	$log[] = $entry;
	if ( count( $log ) > 50 ) {
		$log = array_slice( $log, -50 );
	}
	update_option( SITEBRIDGE_REPUBLISH_LOG_OPTION, $log, false );
	error_log( 'SiteBridge schedule-republish: ' . wp_json_encode( $entry ) );
}

/**
 * Parse publish_at against the requested timezone. Returns DateTimeImmutable
 * or WP_Error. 'site' (or empty) = the WP timezone setting; otherwise an IANA
 * name. A publish_at carrying its own explicit offset/Z wins over both (PHP
 * semantics), which is the least surprising reading of such an input.
 */
function sitebridge_republish_parse_when( $publish_at, $timezone ) {
	$timezone = ( $timezone === null ) ? 'site' : trim( (string) $timezone );
	if ( $timezone === '' || $timezone === 'site' ) {
		$tz = wp_timezone();
	} else {
		try {
			$tz = new DateTimeZone( $timezone );
		} catch ( \Exception $e ) {
			return new WP_Error( 'bad_timezone', sprintf( '"%s" is not a valid IANA timezone (or "site").', $timezone ), array( 'status' => 400 ) );
		}
	}
	try {
		return new DateTimeImmutable( (string) $publish_at, $tz );
	} catch ( \Exception $e ) {
		return new WP_Error( 'bad_datetime', sprintf( 'Could not parse publish_at "%s" — use e.g. "2026-09-15T09:00:00".', (string) $publish_at ), array( 'status' => 400 ) );
	}
}

function sitebridge_schedule_republish_rest( WP_REST_Request $req ) {
	if ( ! sitebridge_republish_dp_active() ) {
		return new WP_Error(
			'duplicate_post_missing',
			'Yoast Duplicate Post is not active on this site — schedule-republish stages its Rewrite & Republish copies and cannot work without it.',
			array( 'status' => 501 )
		);
	}

	$draft_id   = (int) $req['draft_id'];
	$target_id  = (int) $req['target_id'];
	$preserve   = ( $req['preserve_publish_date'] === null ) ? true : (bool) $req['preserve_publish_date'];
	$copy_yoast = ( $req['copy_yoast_meta'] === null ) ? true : (bool) $req['copy_yoast_meta'];

	if ( $req['delete_copy_after'] !== null && ! $req['delete_copy_after'] ) {
		return new WP_Error(
			'unsupported_option',
			'delete_copy_after:false is not supported — Duplicate Post itself always deletes the copy after a scheduled merge (Post_Republisher::republish_scheduled_post), and this endpoint cannot prevent that.',
			array( 'status' => 400 )
		);
	}

	if ( $draft_id === $target_id ) {
		return new WP_Error( 'same_post', 'draft_id and target_id are the same post.', array( 'status' => 400 ) );
	}

	$draft  = get_post( $draft_id );
	$target = get_post( $target_id );
	if ( ! $draft ) {
		return new WP_Error( 'draft_not_found', sprintf( 'No post with ID %d (draft_id).', $draft_id ), array( 'status' => 404 ) );
	}
	if ( ! $target ) {
		return new WP_Error( 'target_not_found', sprintf( 'No post with ID %d (target_id).', $target_id ), array( 'status' => 404 ) );
	}
	if ( $target->post_status !== 'publish' ) {
		return new WP_Error( 'target_not_published', sprintf( 'Target #%d has status "%s" — the merge target must be a published post.', $target_id, $target->post_status ), array( 'status' => 409 ) );
	}
	if ( $draft->post_type !== $target->post_type ) {
		return new WP_Error( 'post_type_mismatch', sprintf( 'Draft is a "%s" but target is a "%s" — the merge only works within one post type.', $draft->post_type, $target->post_type ), array( 'status' => 409 ) );
	}

	// Link conflict first — it's the more informative error when a copy is
	// already scheduled against some OTHER post.
	$linked = (int) get_post_meta( $draft_id, '_dp_original', true );
	if ( $linked && $linked !== $target_id ) {
		return new WP_Error( 'draft_linked_elsewhere', sprintf( 'Draft #%d is already a rewrite copy of post #%d — it cannot be scheduled against #%d.', $draft_id, $linked, $target_id ), array( 'status' => 409 ) );
	}

	// Rescheduling: a copy this module already staged against the SAME target
	// may be re-scheduled directly (no cancel round-trip needed).
	$already_ours = ( (int) get_post_meta( $draft_id, SITEBRIDGE_REPUBLISH_MARKER_KEY, true ) === 1 )
		&& ( $linked === $target_id );
	$rescheduling = ( $draft->post_status === 'future' && $already_ours );
	if ( $draft->post_status !== 'draft' && ! $rescheduling ) {
		return new WP_Error( 'draft_not_draft', sprintf( 'Post #%d has status "%s" — it must be a draft (or a sitebridge-scheduled copy of the same target, to reschedule).', $draft_id, $draft->post_status ), array( 'status' => 409 ) );
	}

	$notes        = array();
	$pending_copy = (int) get_post_meta( $target_id, '_dp_has_rewrite_republish_copy', true );
	if ( $pending_copy && $pending_copy !== $draft_id ) {
		$c = get_post( $pending_copy );
		if ( $c && in_array( $c->post_status, array( 'draft', 'future', 'dp-rewrite-republish' ), true ) ) {
			return new WP_Error( 'target_has_pending_copy', sprintf( 'Target #%d already has a pending rewrite copy: #%d (status "%s"). Merge or cancel that one first.', $target_id, $pending_copy, $c->post_status ), array( 'status' => 409 ) );
		}
		$notes[] = sprintf( 'Target carried a stale rewrite-copy pointer to post #%d (deleted or finished) — replaced.', $pending_copy );
	}

	$when = sitebridge_republish_parse_when( $req['publish_at'], $req['timezone'] );
	if ( is_wp_error( $when ) ) {
		return $when;
	}
	if ( $when->getTimestamp() <= time() ) {
		return new WP_Error( 'publish_at_past', sprintf( 'publish_at resolves to %s UTC, which is not in the future.', $when->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) ), array( 'status' => 400 ) );
	}

	$post_date_gmt = $when->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	$post_date     = $when->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );

	// Capture the original's dates BEFORE anything is written — this is what
	// the merge hook restores (the re-dating trap; see the module header).
	$original_date     = $target->post_date;
	$original_date_gmt = $target->post_date_gmt;

	// Schedule the copy first: the one write that can realistically fail, so a
	// failure here leaves nothing half-staged. Core's _transition_post_status
	// schedules the publish_future_post cron event off this same update.
	// edit_date is REQUIRED: a never-published draft has a floating date
	// (post_date_gmt 0000-00-00), and without edit_date wp_update_post()
	// silently discards the dates passed here ("Drafts shouldn't be assigned
	// a date unless explicitly done so by the user"), substitutes "now", and
	// core then demotes future→publish on the spot — the copy goes live as a
	// duplicate URL immediately and nothing ever fires.
	$updated = wp_update_post( array(
		'ID'            => $draft_id,
		'post_status'   => 'future',
		'post_date'     => $post_date,
		'post_date_gmt' => $post_date_gmt,
		'edit_date'     => true,
	), true );
	if ( is_wp_error( $updated ) ) {
		return new WP_Error( 'schedule_failed', sprintf( 'Could not schedule draft #%d: %s', $draft_id, $updated->get_error_message() ), array( 'status' => 500 ) );
	}

	// Never report scheduled:true unless the copy actually landed in `future` —
	// core (or another plugin's save hook) can demote it straight to publish,
	// and a published copy is a live duplicate-content URL. Roll back and fail.
	$landed_status = get_post_status( $draft_id );
	if ( $landed_status !== 'future' ) {
		wp_update_post( array( 'ID' => $draft_id, 'post_status' => 'draft' ) );
		wp_clear_scheduled_hook( 'publish_future_post', array( $draft_id ) );
		return new WP_Error(
			'schedule_not_future',
			sprintf( 'Draft #%d ended up status "%s" instead of "future" after the scheduling write — rolled back to draft, nothing is scheduled or staged.', $draft_id, $landed_status ?: 'deleted' ),
			array( 'status' => 500 )
		);
	}

	// Duplicate Post staging meta (keys verified against the 4.7 source).
	update_post_meta( $draft_id, '_dp_original', $target_id );
	update_post_meta( $draft_id, '_dp_is_rewrite_republish_copy', 1 );
	if ( ! get_post_meta( $draft_id, '_dp_creation_date_gmt', true ) ) {
		update_post_meta( $draft_id, '_dp_creation_date_gmt', current_time( 'mysql', 1 ) );
	}
	update_post_meta( $target_id, '_dp_has_rewrite_republish_copy', $draft_id );

	// SiteBridge staging meta (gates the merge hook + carries the restore dates).
	update_post_meta( $draft_id, SITEBRIDGE_REPUBLISH_MARKER_KEY, 1 );
	update_post_meta( $draft_id, SITEBRIDGE_REPUBLISH_YOAST_KEY, $copy_yoast ? 1 : 0 );
	if ( $preserve ) {
		update_post_meta( $draft_id, SITEBRIDGE_REPUBLISH_DATE_KEY, $original_date );
		update_post_meta( $draft_id, SITEBRIDGE_REPUBLISH_DATE_GMT_KEY, $original_date_gmt );
	} else {
		delete_post_meta( $draft_id, SITEBRIDGE_REPUBLISH_DATE_KEY );
		delete_post_meta( $draft_id, SITEBRIDGE_REPUBLISH_DATE_GMT_KEY );
	}

	// Mirror the target's taxonomy terms onto the draft where the draft has
	// none. DP's merge sets the original's terms to the COPY's terms for every
	// taxonomy (category is explicitly cleared first) — a real DP clone carries
	// the original's terms, but our staging drafts are fresh posts, so without
	// this an unmirrored draft would WIPE the live post's categories/tags at
	// merge time. A draft with deliberately chosen terms is left alone (only
	// the auto-assigned default category counts as "none").
	$mirrored = array();
	foreach ( get_object_taxonomies( $target->post_type ) as $tax ) {
		$draft_terms = wp_get_object_terms( $draft_id, $tax, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $draft_terms ) ) {
			continue;
		}
		$only_default = ( $tax === 'category' && count( $draft_terms ) === 1
			&& (int) $draft_terms[0] === (int) get_option( 'default_category' ) );
		if ( ! empty( $draft_terms ) && ! $only_default ) {
			continue;
		}
		$target_terms = wp_get_object_terms( $target_id, $tax, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $target_terms ) || empty( $target_terms ) ) {
			continue;
		}
		wp_set_object_terms( $draft_id, array_map( 'intval', $target_terms ), $tax );
		$mirrored[] = $tax;
	}

	$cron_ts = wp_next_scheduled( 'publish_future_post', array( $draft_id ) );
	if ( ! $cron_ts ) {
		$notes[] = 'WARNING: WordPress reports no publish_future_post cron event for this copy — the daily sitebridge_republish_sweep will still merge it after the scheduled time passes.';
	}

	return array(
		'scheduled'             => true,
		'rescheduled'           => $rescheduling,
		'draft_id'              => $draft_id,
		'target_id'             => $target_id,
		'target_url'            => get_permalink( $target_id ),
		'publish_at_utc'        => str_replace( ' ', 'T', $post_date_gmt ) . 'Z',
		'publish_at_site'       => str_replace( ' ', 'T', $post_date ),
		'copy_status'           => get_post_status( $draft_id ),
		'dp_original_set'       => ( (int) get_post_meta( $draft_id, '_dp_original', true ) === $target_id ),
		'preserve_publish_date' => $preserve,
		'copy_yoast_meta'       => $copy_yoast,
		'original_post_date'    => str_replace( ' ', 'T', $original_date ),
		'taxonomies_mirrored'   => $mirrored,
		'cron_event_utc'        => $cron_ts ? gmdate( 'Y-m-d\TH:i:s\Z', $cron_ts ) : null,
		'notes'                 => $notes,
	);
}

/**
 * Post-merge hook. Fires inside Post_Republisher::republish(), AFTER the
 * copy's row (dates included) was written onto the original and before
 * Duplicate Post deletes the copy — so the copy's meta is still readable.
 * Only acts on copies this module staged; manual Duplicate Post use is
 * untouched.
 */
add_action( 'duplicate_post_after_republish', 'sitebridge_republish_after_merge', 20, 2 );
function sitebridge_republish_after_merge( $copy, $original ) {
	if ( ! ( $copy instanceof WP_Post ) || ! ( $original instanceof WP_Post ) ) {
		return;
	}
	if ( (int) get_post_meta( $copy->ID, SITEBRIDGE_REPUBLISH_MARKER_KEY, true ) !== 1 ) {
		return;
	}

	$restore_requested = false;
	$restored          = false;
	$rd  = (string) get_post_meta( $copy->ID, SITEBRIDGE_REPUBLISH_DATE_KEY, true );
	$rdg = (string) get_post_meta( $copy->ID, SITEBRIDGE_REPUBLISH_DATE_GMT_KEY, true );
	if ( $rd !== '' && $rdg !== '' ) {
		$restore_requested = true;
		// Restore with a direct column write, NOT wp_update_post(): a full
		// re-save round-trips post_content (which re-normalizes ACF block JSON
		// — the same reason /search-replace writes raw) and would also touch
		// post_modified, which must stay at merge time so dateModified moves
		// while datePublished does not.
		global $wpdb;
		$ok = $wpdb->update(
			$wpdb->posts,
			array( 'post_date' => $rd, 'post_date_gmt' => $rdg ),
			array( 'ID' => $original->ID ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		clean_post_cache( $original->ID );
		$check    = get_post( $original->ID );
		$restored = ( $ok !== false ) && $check && ( $check->post_date_gmt === $rdg );
	}

	$yoast_copied = array();
	if ( (int) get_post_meta( $copy->ID, SITEBRIDGE_REPUBLISH_YOAST_KEY, true ) === 1 ) {
		// Belt-and-braces: 4.7's republish path copies the copy's meta itself
		// with use_filters=false (admin excludelist settings NOT consulted),
		// but that's an implementation detail of the merge — copy the three
		// Yoast keys explicitly so a future Duplicate Post version consulting
		// its global, human-editable settings can't silently drop them.
		foreach ( array( '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw' ) as $k ) {
			$v = get_post_meta( $copy->ID, $k, true );
			if ( $v !== '' && $v !== false && $v !== null ) {
				update_post_meta( $original->ID, $k, $v );
				$yoast_copied[] = $k;
			}
		}
	}

	// A republished post behind a stale edge cache looks like the merge failed
	// — purge the target URL through the same path purge-cache uses.
	$url   = get_permalink( $original->ID );
	$purge = sitebridge_purge_cache_run( $url, $original->ID );

	sitebridge_republish_log_append( array(
		'time'                    => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'event'                   => 'merged',
		'draft_id'                => $copy->ID,
		'target_id'               => $original->ID,
		'url'                     => $url,
		'publish_date_preserved'  => $restore_requested ? $restored : 'off',
		'yoast_meta_copied'       => $yoast_copied,
		'cache_purge_fired'       => isset( $purge['fired'] ) ? $purge['fired'] : array(),
	) );

	if ( $restore_requested && ! $restored ) {
		error_log( sprintf( 'SiteBridge schedule-republish: FAILED to restore post_date on #%d after merge — the post now carries the scheduled date.', $original->ID ) );
	}
}

function sitebridge_list_republishes_rest( $req ) {
	$copies = get_posts( array(
		'post_type'   => 'any',
		'post_status' => array( 'future', 'draft', 'dp-rewrite-republish' ),
		'numberposts' => 200,
		'meta_key'    => '_dp_is_rewrite_republish_copy',
		'meta_value'  => 1,
		'orderby'     => 'date',
		'order'       => 'ASC',
	) );

	$now   = time();
	$items = array();
	foreach ( $copies as $c ) {
		$target_id = (int) get_post_meta( $c->ID, '_dp_original', true );
		$sched_ts  = ( $c->post_date_gmt && $c->post_date_gmt !== '0000-00-00 00:00:00' )
			? strtotime( $c->post_date_gmt . ' UTC' )
			: false;
		$items[] = array(
			'draft_id'              => $c->ID,
			'post_type'             => $c->post_type,
			'target_id'             => $target_id ? $target_id : null,
			'target_url'            => $target_id ? get_permalink( $target_id ) : null,
			'copy_status'           => $c->post_status,
			'scheduled_at_utc'      => ( $c->post_status === 'future' && $sched_ts ) ? str_replace( ' ', 'T', $c->post_date_gmt ) . 'Z' : null,
			'past_due'              => ( $c->post_status === 'future' && $sched_ts && $sched_ts < ( $now - 5 * MINUTE_IN_SECONDS ) ),
			'staged_by_sitebridge'  => ( (int) get_post_meta( $c->ID, SITEBRIDGE_REPUBLISH_MARKER_KEY, true ) === 1 ),
			'preserve_publish_date' => ( (string) get_post_meta( $c->ID, SITEBRIDGE_REPUBLISH_DATE_GMT_KEY, true ) !== '' ),
		);
	}

	return array(
		'count'      => count( $items ),
		'scheduled'  => $items,
		'recent_log' => array_slice( (array) get_option( SITEBRIDGE_REPUBLISH_LOG_OPTION, array() ), -20 ),
	);
}

function sitebridge_cancel_republish_rest( WP_REST_Request $req ) {
	$draft_id = (int) $req['draft_id'];
	$copy     = get_post( $draft_id );
	if ( ! $copy ) {
		return new WP_Error( 'not_found', sprintf( 'No post with ID %d.', $draft_id ), array( 'status' => 404 ) );
	}
	if ( (int) get_post_meta( $draft_id, '_dp_is_rewrite_republish_copy', true ) !== 1 ) {
		return new WP_Error( 'not_a_rewrite_copy', sprintf( 'Post #%d is not a rewrite-and-republish copy.', $draft_id ), array( 'status' => 409 ) );
	}
	if ( $copy->post_status !== 'future' ) {
		return new WP_Error( 'not_scheduled', sprintf( 'Copy #%d has status "%s" — only a scheduled (future) copy can be canceled.', $draft_id, $copy->post_status ), array( 'status' => 409 ) );
	}

	$res = wp_update_post( array( 'ID' => $draft_id, 'post_status' => 'draft' ), true );
	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'cancel_failed', sprintf( 'Could not cancel copy #%d: %s', $draft_id, $res->get_error_message() ), array( 'status' => 500 ) );
	}
	wp_clear_scheduled_hook( 'publish_future_post', array( $draft_id ) );

	$target_id = (int) get_post_meta( $draft_id, '_dp_original', true );
	sitebridge_republish_log_append( array(
		'time'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'event'     => 'canceled',
		'draft_id'  => $draft_id,
		'target_id' => $target_id ? $target_id : null,
	) );

	return array(
		'canceled'    => true,
		'draft_id'    => $draft_id,
		'target_id'   => $target_id ? $target_id : null,
		'copy_status' => get_post_status( $draft_id ),
		'note'        => 'The _dp_original link is intact — reschedule with schedule-republish at any time.',
	);
}

/* ---- Daily sweep: a missed cron leaves a copy stuck in `future` forever ---- */

add_action( 'init', 'sitebridge_republish_schedule_sweep' );
function sitebridge_republish_schedule_sweep() {
	if ( ! wp_next_scheduled( 'sitebridge_republish_sweep' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'sitebridge_republish_sweep' );
	}
}

add_action( 'sitebridge_republish_sweep', 'sitebridge_republish_sweep_run' );
function sitebridge_republish_sweep_run() {
	if ( ! sitebridge_republish_dp_active() ) {
		return;
	}
	$stuck = get_posts( array(
		'post_type'   => 'any',
		'post_status' => 'future',
		'numberposts' => 50,
		'meta_key'    => '_dp_is_rewrite_republish_copy',
		'meta_value'  => 1,
	) );
	$grace = 15 * MINUTE_IN_SECONDS;
	foreach ( $stuck as $c ) {
		$ts = ( $c->post_date_gmt && $c->post_date_gmt !== '0000-00-00 00:00:00' )
			? strtotime( $c->post_date_gmt . ' UTC' )
			: false;
		if ( ! $ts || $ts > ( time() - $grace ) ) {
			continue;
		}
		sitebridge_republish_log_append( array(
			'time'              => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'event'             => 'sweep_republish',
			'draft_id'          => $c->ID,
			'target_id'         => (int) get_post_meta( $c->ID, '_dp_original', true ),
			'scheduled_for_utc' => str_replace( ' ', 'T', $c->post_date_gmt ) . 'Z',
		) );
		// Same code path core cron runs: publish the copy → future_to_publish →
		// Duplicate Post merges it into the original and deletes the copy.
		check_and_publish_future_post( $c->ID );
	}
}

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'sitebridge_republish_sweep' );
} );

/* ---- Admin page: Redirects dashboard (so humans can manage them too) ------- */

add_action( 'admin_menu', function () {
	add_menu_page(
		'SiteBridge AI',
		'SiteBridge AI',
		'manage_options',
		'sitebridge-ai',
		'sitebridge_admin_redirects_page',
		'dashicons-randomize',
		80
	);
	// Same slug as the top-level page, so the first submenu reads "Redirects"
	// instead of repeating "SiteBridge AI".
	add_submenu_page( 'sitebridge-ai', 'SiteBridge AI — Redirects', 'Redirects', 'manage_options', 'sitebridge-ai', 'sitebridge_admin_redirects_page' );
	add_submenu_page( 'sitebridge-ai', 'SiteBridge AI — Settings', 'Settings', 'manage_options', 'sitebridge-ai-settings', 'sitebridge_admin_settings_page' );
} );

function sitebridge_admin_redirects_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$notice = '';

	if ( isset( $_POST['sitebridge_action'] ) && check_admin_referer( 'sitebridge_redirects' ) ) {
		if ( $_POST['sitebridge_action'] === 'add' ) {
			$source = isset( $_POST['source'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['source'] ) ) ) : '';
			$target = isset( $_POST['target'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['target'] ) ) ) : '';
			$type   = isset( $_POST['type'] ) ? (int) $_POST['type'] : 301;
			if ( $source !== '' && $target !== '' ) {
				$res = sitebridge_redirects_save( $source, $target, $type );
				if ( ! empty( $res['error'] ) ) {
					$notice = isset( $res['detail'] ) ? 'Not saved — ' . $res['detail']['message'] : 'Not saved — check the source and target.';
				} else {
					$notice = ( $res['updated'] ? 'Redirect updated.' : 'Redirect added.' )
						. ( ! empty( $res['resolved'] ) ? ' Target was itself redirected, so the final URL was stored.' : '' )
						. ( ! empty( $res['flattened'] ) ? sprintf( ' %d existing rule(s) repointed to the same final URL.', count( $res['flattened'] ) ) : '' );
				}
			} else {
				$notice = 'Source and target are both required.';
			}
		} elseif ( $_POST['sitebridge_action'] === 'delete' && isset( $_POST['source'] ) ) {
			$src = trim( sanitize_text_field( wp_unslash( $_POST['source'] ) ) );
			sitebridge_redirects_remove( $src );
			$notice = 'Redirect deleted.';
		} elseif ( $_POST['sitebridge_action'] === 'import' ) {
			$csv = '';
			if ( ! empty( $_FILES['csv_file']['tmp_name'] ) && is_uploaded_file( $_FILES['csv_file']['tmp_name'] ) ) {
				$csv = file_get_contents( $_FILES['csv_file']['tmp_name'] );
			} elseif ( ! empty( $_POST['csv_text'] ) ) {
				$csv = wp_unslash( $_POST['csv_text'] );
			}
			$entries = ( $csv !== '' ) ? sitebridge_redirects_parse_csv( $csv ) : array();
			if ( ! empty( $entries ) ) {
				$res = sitebridge_redirects_import( $entries, ! empty( $_POST['replace_all'] ) );
				if ( ! empty( $res['errors'] ) ) {
					$notice = sprintf( 'Nothing imported — %d row(s) would create a loop or self-redirect (first: %s).', count( $res['errors'] ), $res['errors'][0]['message'] );
				} else {
					$notice = sprintf( 'Imported: %d added, %d updated, %d skipped, %d existing rule(s) flattened (%d total).', $res['added'], $res['updated'], $res['skipped'], count( $res['flattened'] ), $res['total'] );
				}
			} else {
				$notice = 'No valid rows found — upload a CSV file or paste rows (source,target,type).';
			}
		}
	}

	$redirects = sitebridge_redirects_all();
	?>
	<div class="wrap">
		<h1>SiteBridge AI — Redirects</h1>
		<?php if ( $notice ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
		<?php endif; ?>

		<h2>Add / update a redirect</h2>
		<form method="post">
			<?php wp_nonce_field( 'sitebridge_redirects' ); ?>
			<input type="hidden" name="sitebridge_action" value="add" />
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="sb_source">From (path)</label></th>
					<td><input name="source" id="sb_source" type="text" class="regular-text" placeholder="/old-page/" required />
					<p class="description">Exact path, or a regex rule: prefix with <code>regex:</code> (e.g. <code>regex:^/blog/[0-9]{4}/[0-9]{2}/[0-9]{2}/(.+)$</code>). Use <code>$1</code>&hellip;<code>$9</code> in the target for capture groups.</p></td>
				</tr>
				<tr>
					<th scope="row"><label for="sb_target">To (URL or path)</label></th>
					<td><input name="target" id="sb_target" type="text" class="regular-text" placeholder="/new-page/" required /></td>
				</tr>
				<tr>
					<th scope="row"><label for="sb_type">Type</label></th>
					<td>
						<select name="type" id="sb_type">
							<option value="301">301 (permanent)</option>
							<option value="302">302 (temporary)</option>
							<option value="307">307</option>
							<option value="308">308</option>
						</select>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Save redirect' ); ?>
		</form>

		<h2>Bulk import (CSV)</h2>
		<form method="post" enctype="multipart/form-data">
			<?php wp_nonce_field( 'sitebridge_redirects' ); ?>
			<input type="hidden" name="sitebridge_action" value="import" />
			<p class="description">Upload a <code>.csv</code> file or paste rows below — <code>source,target,type</code> per line (type optional, defaults to 301; a header row is fine).</p>
			<p><input type="file" name="csv_file" accept=".csv,text/csv" /></p>
			<p><textarea name="csv_text" rows="6" class="large-text code" placeholder="/old-page/,/new-page/,301&#10;/legacy-url/,https://example.com/new/,301"></textarea></p>
			<p><label><input type="checkbox" name="replace_all" value="1" /> Replace all existing redirects first (wipe before import)</label></p>
			<?php submit_button( 'Import CSV', 'secondary' ); ?>
		</form>

		<h2>Current redirects (<?php echo count( $redirects ); ?>)</h2>
		<table class="widefat striped">
			<thead><tr><th>From</th><th>To</th><th>Type</th><th>Added</th><th></th></tr></thead>
			<tbody>
			<?php if ( empty( $redirects ) ) : ?>
				<tr><td colspan="5"><em>No redirects yet.</em></td></tr>
			<?php else : ?>
				<?php foreach ( $redirects as $r ) : ?>
					<tr>
						<td><code><?php echo esc_html( $r['source'] ); ?></code></td>
						<td><code><?php echo esc_html( $r['target'] ); ?></code></td>
						<td><?php echo esc_html( isset( $r['type'] ) ? $r['type'] : 301 ); ?></td>
						<td><?php echo esc_html( isset( $r['created'] ) ? $r['created'] : '' ); ?></td>
						<td>
							<form method="post" onsubmit="return confirm('Delete this redirect?');">
								<?php wp_nonce_field( 'sitebridge_redirects' ); ?>
								<input type="hidden" name="sitebridge_action" value="delete" />
								<input type="hidden" name="source" value="<?php echo esc_attr( $r['source'] ); ?>" />
								<button type="submit" class="button button-small button-link-delete">Delete</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		<p class="description">These are also managed automatically by the AI connector (e.g. after a slug rename). Both edit the same list.</p>
	</div>
	<?php
}

/* ============================================================================
 * CAPABILITY REPORT MODULE  (v1.18.0) — read-only site discovery
 * ----------------------------------------------------------------------------
 * One authenticated route, GET sitebridge/v1/capability-findings, that
 * fingerprints the site and returns raw findings JSON. The plugin COLLECTS,
 * NEVER JUDGES: all verdict logic lives in the wp-mcp-hosted connector, so it
 * can evolve without a fleet release. The new `sitebridge/v1` namespace is for
 * new surface only — the legacy `bam/*` namespaces stay untouched.
 *
 * Read-only guarantee: this module performs no update_*, insert, or transient calls
 * and keeps no state between requests. A $wpdb 'query' monitor counts any
 * write-verb SQL issued while collecting (third-party hooks firing during the
 * wp_head buffer can write; ours never do) and the count ships in the payload
 * as read_only_attestation. Rate limiting is deliberately OMITTED: a transient
 * throttle would itself violate the zero-write guarantee, and the route is
 * already admin-auth-gated.
 *
 * Every collector section runs in its own try/catch under a shared deadline;
 * a failed section lands in collection_status.failed_sections and the run
 * still returns — the connector renders those modules UNKNOWN, never guessed.
 * ========================================================================== */

const SITEBRIDGE_CAP_NS             = 'sitebridge/v1';
const SITEBRIDGE_CAP_SCHEMA_VERSION = '1.0';

add_action( 'rest_api_init', function () {
	register_rest_route( SITEBRIDGE_CAP_NS, '/capability-findings', array(
		'methods'             => 'GET',
		'callback'            => 'sitebridge_capability_findings_rest',
		'permission_callback' => function () { return current_user_can( 'manage_options' ); },
	) );
} );

function sitebridge_capability_findings_rest( $req ) {
	$deadline = microtime( true ) + 50; // < 60s budget, headroom for transport.

	// -- write monitor (attestation, not enforcement) --------------------------
	$writes  = array();
	$monitor = function ( $query ) use ( &$writes ) {
		if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i', (string) $query ) ) {
			$writes[] = substr( trim( (string) $query ), 0, 120 );
		}
		return $query;
	};
	add_filter( 'query', $monitor );

	$status   = array( 'complete' => true, 'failed_sections' => array(), 'notes' => array() );
	$findings = array(
		'schema_version' => SITEBRIDGE_CAP_SCHEMA_VERSION,
		'collected_at'   => gmdate( 'c' ),
		'site'           => array( 'url' => home_url( '/' ) ),
	);

	$sections = array(
		'environment'   => 'sitebridge_cap_environment',
		'editor'        => 'sitebridge_cap_editor',
		'plugins'       => 'sitebridge_cap_plugins',
		'hosting'       => 'sitebridge_cap_hosting',
		'nav'           => 'sitebridge_cap_nav',
		'sitemap'       => 'sitebridge_cap_sitemap',
		'content_model' => 'sitebridge_cap_content_model',
		'schema_output' => 'sitebridge_cap_schema_output', // last: may self-fetch (network)
	);
	foreach ( $sections as $key => $fn ) {
		if ( microtime( true ) > $deadline ) {
			$status['complete']          = false;
			$status['failed_sections'][] = $key;
			$status['notes'][]           = $key . ': skipped — time budget exhausted';
			continue;
		}
		try {
			$findings[ $key ] = call_user_func( $fn, $deadline );
		} catch ( Throwable $e ) {
			$status['complete']          = false;
			$status['failed_sections'][] = $key;
			$status['notes'][]           = $key . ': ' . substr( $e->getMessage(), 0, 160 );
		}
	}

	remove_filter( 'query', $monitor );
	$findings['read_only_attestation'] = array(
		'writes_performed' => count( $writes ),
		'method'           => 'no update_*/insert/transient calls; $wpdb query monitor during collection',
	);
	if ( $writes ) {
		// Not ours — the collector issues none — but worth surfacing: something
		// else on this site writes during passive collection (heartbeat loggers,
		// stat counters hooked to wp_head, …).
		$status['notes'][] = 'write queries observed during collection (third-party hooks): '
			. implode( ' | ', array_slice( $writes, 0, 3 ) );
	}
	$findings['collection_status'] = $status;

	return rest_ensure_response( $findings );
}

/* ------------------------------------------------------------- environment -- */

function sitebridge_cap_environment( $deadline ) {
	$theme  = wp_get_theme();
	$parent = $theme->parent();
	return array(
		'wp_version'   => get_bloginfo( 'version' ),
		'php_version'  => phpversion(),
		'https'        => ( strpos( home_url( '/' ), 'https://' ) === 0 ) || is_ssl(),
		'multisite'    => is_multisite(),
		'memory_limit' => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : ini_get( 'memory_limit' ),
		'theme'        => array(
			'name'    => $theme->get( 'Name' ),
			'version' => $theme->get( 'Version' ),
			'parent'  => $parent ? $parent->get( 'Name' ) : null,
		),
	);
}

/* ------------------------------------------------------------------ editor -- */

function sitebridge_cap_editor( $deadline ) {
	$classic = sitebridge_cap_plugin_active( 'classic-editor' );
	$block   = function_exists( 'use_block_editor_for_post_type' ) && use_block_editor_for_post_type( 'post' );
	$default = 'block';
	if ( $classic ) {
		$default = ( get_option( 'classic-editor-replace', 'classic' ) === 'block' ) ? 'block' : 'classic';
	} elseif ( ! $block ) {
		$default = 'classic';
	}
	return array(
		'gutenberg_available'   => $block,
		'classic_editor_plugin' => $classic,
		'default_editor'        => $default,
	);
}

/* ----------------------------------------------------------------- plugins -- */

// Active plugins as [ [slug, file, name, version], … ] — slug is the directory
// (or basename for single-file plugins), headers read straight from the file.
function sitebridge_cap_active_plugins() {
	static $list = null;
	if ( $list !== null ) {
		return $list;
	}
	$list   = array();
	$active = (array) get_option( 'active_plugins', array() );
	foreach ( $active as $file ) {
		$slug = ( strpos( $file, '/' ) !== false ) ? dirname( $file ) : basename( $file, '.php' );
		$row  = array( 'slug' => $slug, 'file' => $file, 'name' => $slug, 'version' => '' );
		$path = WP_PLUGIN_DIR . '/' . $file;
		if ( function_exists( 'get_file_data' ) && is_readable( $path ) ) {
			$head = get_file_data( $path, array( 'Name' => 'Plugin Name', 'Version' => 'Version' ) );
			if ( ! empty( $head['Name'] ) )    { $row['name'] = $head['Name']; }
			if ( ! empty( $head['Version'] ) ) { $row['version'] = $head['Version']; }
		}
		$list[] = $row;
	}
	return $list;
}

function sitebridge_cap_plugin_active( $slug ) {
	foreach ( sitebridge_cap_active_plugins() as $p ) {
		if ( $p['slug'] === $slug ) {
			return $p;
		}
	}
	return false;
}

function sitebridge_cap_plugins( $deadline ) {
	global $wpdb;
	$active = sitebridge_cap_active_plugins();

	$first_match = function ( $map ) use ( $active ) {
		foreach ( $active as $p ) {
			if ( isset( $map[ $p['slug'] ] ) ) {
				return array( $map[ $p['slug'] ], $p );
			}
		}
		return array( null, null );
	};
	$all_matches = function ( $map ) use ( $active ) {
		$out = array();
		foreach ( $active as $p ) {
			if ( isset( $map[ $p['slug'] ] ) && ! in_array( $map[ $p['slug'] ], $out, true ) ) {
				$out[] = $map[ $p['slug'] ];
			}
		}
		return $out ? $out : array( 'none' );
	};

	list( $seo, $seo_p ) = $first_match( array(
		'wordpress-seo' => 'yoast', 'wordpress-seo-premium' => 'yoast',
		'seo-by-rank-math' => 'rankmath', 'all-in-one-seo-pack' => 'aioseo',
		'aioseo-pro' => 'aioseo', 'wp-seopress' => 'seopress', 'wp-seopress-pro' => 'seopress',
	) );

	$builder_map = array(
		'elementor' => 'elementor', 'elementor-pro' => 'elementor',
		'divi-builder' => 'divi', 'js_composer' => 'wpbakery',
		'beaver-builder-lite-version' => 'beaver', 'bb-plugin' => 'beaver',
	);
	$builders = $all_matches( $builder_map );
	$theme    = wp_get_theme();
	if ( in_array( strtolower( (string) $theme->get_template() ), array( 'divi', 'extra' ), true )
		&& ! in_array( 'divi', $builders, true ) ) {
		$builders   = array_diff( $builders, array( 'none' ) );
		$builders[] = 'divi';
		$builders   = array_values( $builders );
	}

	// --- redirects: SiteBridge first, then known plugins, then suspects -------
	$sb_rules  = get_option( SITEBRIDGE_REDIRECTS_OPTION, array() );
	$handler   = 'none_detected';
	$rules     = 0;
	$handled_slug = null;
	if ( is_array( $sb_rules ) && count( $sb_rules ) > 0 ) {
		$handler = 'sitebridge';
		$rules   = count( $sb_rules );
	} elseif ( sitebridge_cap_plugin_active( 'redirection' ) ) {
		$handler      = 'redirection';
		$handled_slug = 'redirection';
		$table        = $wpdb->prefix . 'redirection_items';
		$exists       = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		$rules        = $exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ) : 0;
	} elseif ( sitebridge_cap_plugin_active( 'wordpress-seo-premium' ) ) {
		$handler      = 'yoast_premium';
		$handled_slug = 'wordpress-seo-premium';
		$yr           = get_option( 'wpseo-premium-redirects-base', array() );
		$rules        = is_array( $yr ) ? count( $yr ) : 0;
	} elseif ( sitebridge_cap_plugin_active( 'safe-redirect-manager' ) ) {
		$handler      = 'safe_redirect';
		$handled_slug = 'safe-redirect-manager';
		$counts       = wp_count_posts( 'redirect_rule' );
		$rules        = isset( $counts->publish ) ? (int) $counts->publish : 0;
	}

	// Suspect scan: redirect-ish slugs/names not already classified. A hidden
	// redirect plugin is a proven fleet failure mode — an unknown handler must
	// surface here, never collapse into none_detected.
	$suspects = array();
	foreach ( $active as $p ) {
		if ( $p['slug'] === $handled_slug || $p['slug'] === 'sitebridge-ai' ) {
			continue;
		}
		$why = '';
		if ( preg_match( '/redirect|301|url.?rewrit/i', $p['slug'] ) ) {
			$why = 'slug matches redirect pattern';
		} elseif ( preg_match( '/redirect|301|url.?rewrit/i', $p['name'] ) ) {
			$why = 'name matches redirect pattern';
		}
		if ( $why ) {
			$suspects[] = array( 'slug' => $p['slug'], 'name' => $p['name'], 'match_reason' => $why );
		}
	}

	// --- ACF ------------------------------------------------------------------
	$acf = array( 'present' => false, 'version' => '', 'pro' => false, 'field_group_count' => 0, 'local_json' => false );
	if ( function_exists( 'acf_get_field_groups' ) ) {
		$acf['present'] = true;
		$acf['version'] = defined( 'ACF_VERSION' ) ? ACF_VERSION : '';
		$acf['pro']     = class_exists( 'acf_pro' ) || defined( 'ACF_PRO' );
		$groups         = (array) acf_get_field_groups();
		$acf['field_group_count'] = count( $groups );
		if ( function_exists( 'acf_get_setting' ) ) {
			$json = acf_get_setting( 'load_json' );
			$acf['local_json'] = is_array( $json ) && count( array_filter( (array) $json, function ( $d ) {
				return is_string( $d ) && is_dir( $d ) && glob( trailingslashit( $d ) . '*.json' );
			} ) ) > 0;
		}
	}

	return array(
		'active'     => array_map( function ( $p ) {
			return array( 'slug' => $p['slug'], 'name' => $p['name'], 'version' => $p['version'] );
		}, $active ),
		'sitebridge' => array( 'present' => true, 'version' => SITEBRIDGE_VERSION ),
		'seo'        => array( 'detected' => $seo ? $seo : 'none', 'version' => $seo_p ? $seo_p['version'] : '' ),
		'acf'        => $acf,
		'builders'   => $builders,
		'redirects'  => array(
			'handler'                     => $handler,
			'rule_count'                  => $rules,
			'suspect_plugins'             => $suspects,
			'host_level_rules_detectable' => false, // WPE/Kinsta portal rules are edge-evaluated — invisible from WP.
		),
		'cache'        => $all_matches( array(
			'nitropack' => 'nitropack', 'wp-rocket' => 'wprocket', 'w3-total-cache' => 'w3tc',
			'cloudflare' => 'cloudflare_plugin', 'wp-super-cache' => 'wpsupercache',
			'litespeed-cache' => 'litespeed', 'sg-cachepress' => 'sg_optimizer', 'breeze' => 'breeze',
		) ),
		'security'     => $all_matches( array(
			'wordfence' => 'wordfence', 'better-wp-security' => 'ithemes', 'sucuri-scanner' => 'sucuri',
		) ),
		'multilingual' => $all_matches( array(
			'sitepress-multilingual-cms' => 'wpml', 'polylang' => 'polylang', 'polylang-pro' => 'polylang',
		) ),
	);
}

/* ----------------------------------------------------------------- hosting -- */

function sitebridge_cap_hosting( $deadline ) {
	$signals = array();
	$mu      = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : ( WP_CONTENT_DIR . '/mu-plugins' );
	if ( defined( 'WPE_APIKEY' ) || function_exists( 'wpe_param' ) )      { $signals['wpengine'][] = 'WPE constant/function'; }
	if ( is_dir( $mu . '/wpengine-common' ) )                             { $signals['wpengine'][] = 'mu-plugin: wpengine-common'; }
	if ( defined( 'KINSTAMU_VERSION' ) )                                  { $signals['kinsta'][] = 'KINSTAMU_VERSION'; }
	if ( is_dir( $mu . '/kinsta-mu-plugins' ) )                           { $signals['kinsta'][] = 'mu-plugin: kinsta-mu-plugins'; }
	if ( defined( 'FLYWHEEL_CONFIG_DIR' ) || defined( 'FLYWHEEL_PLUGIN_DIR' ) ) { $signals['flywheel'][] = 'FLYWHEEL constant'; }
	if ( is_dir( WP_CONTENT_DIR . '/.fw-config' ) )                       { $signals['flywheel'][] = 'dropin: .fw-config'; }

	$provider = 'unknown';
	$flat     = array();
	foreach ( $signals as $host => $sigs ) {
		if ( $provider === 'unknown' ) {
			$provider = $host;
		}
		foreach ( $sigs as $s ) {
			$flat[] = $host . ': ' . $s;
		}
	}
	return array( 'provider_detected' => $provider, 'signals' => $flat );
}

/* ---------------------------------------------------- ACF field-type maps  -- */

// Walk registered field groups once and map field NAME → type, split into
// simple content types (wysiwyg/textarea) and complex structures
// (repeater/flexible_content/group). Local-JSON groups register on init, so
// this sees them. NEVER uses get_field() — value retrieval runs theme filters
// that can fatal (profile-a-v4's decrypt filter is the proven case).
function sitebridge_cap_acf_field_maps() {
	static $maps = null;
	if ( $maps !== null ) {
		return $maps;
	}
	$maps = array( 'simple' => array(), 'complex' => array(), 'groups' => array() );
	if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
		return $maps;
	}
	$walk = function ( $fields ) use ( &$walk, &$maps ) {
		foreach ( (array) $fields as $f ) {
			if ( empty( $f['name'] ) || empty( $f['type'] ) ) {
				continue;
			}
			if ( in_array( $f['type'], array( 'wysiwyg', 'textarea' ), true ) ) {
				$maps['simple'][ $f['name'] ] = $f['type'];
			} elseif ( in_array( $f['type'], array( 'repeater', 'flexible_content', 'group' ), true ) ) {
				$maps['complex'][ $f['name'] ] = $f['type'];
			}
			if ( ! empty( $f['sub_fields'] ) ) {
				$walk( $f['sub_fields'] );
			}
			if ( ! empty( $f['layouts'] ) ) {
				foreach ( (array) $f['layouts'] as $layout ) {
					if ( ! empty( $layout['sub_fields'] ) ) {
						$walk( $layout['sub_fields'] );
					}
				}
			}
		}
	};
	foreach ( (array) acf_get_field_groups() as $g ) {
		$fields = (array) acf_get_fields( $g );
		$walk( $fields );
		$types = array();
		$scan  = function ( $fs ) use ( &$scan, &$types ) {
			foreach ( (array) $fs as $f ) {
				if ( ! empty( $f['type'] ) && in_array( $f['type'], array( 'wysiwyg', 'textarea', 'flexible_content', 'repeater' ), true )
					&& ! in_array( $f['type'], $types, true ) ) {
					$types[] = $f['type'];
				}
				if ( ! empty( $f['sub_fields'] ) ) { $scan( $f['sub_fields'] ); }
			}
		};
		$scan( $fields );
		$loc = array();
		foreach ( (array) ( isset( $g['location'] ) ? $g['location'] : array() ) as $rule_group ) {
			$parts = array();
			foreach ( (array) $rule_group as $rule ) {
				if ( isset( $rule['param'], $rule['operator'], $rule['value'] ) ) {
					$parts[] = $rule['param'] . ' ' . $rule['operator'] . ' ' . $rule['value'];
				}
			}
			if ( $parts ) { $loc[] = implode( ' AND ', $parts ); }
		}
		$maps['groups'][] = array(
			'key'                    => isset( $g['key'] ) ? $g['key'] : '',
			'title'                  => isset( $g['title'] ) ? $g['title'] : '',
			'location_rules_summary' => implode( ' OR ', $loc ),
			'content_field_types'    => $types,
			'_location_raw'          => isset( $g['location'] ) ? $g['location'] : array(),
		);
	}
	return $maps;
}

/* ----------------------------------------------------------- content model -- */

function sitebridge_cap_content_model( $deadline ) {
	global $wpdb;
	$maps  = sitebridge_cap_acf_field_maps();
	$types = get_post_types( array( 'public' => true ), 'objects' );
	unset( $types['attachment'] );

	$out_types = array();
	foreach ( $types as $t ) {
		if ( microtime( true ) > $deadline ) {
			break;
		}
		$counts  = wp_count_posts( $t->name );
		$count   = isset( $counts->publish ) ? (int) $counts->publish : 0;
		$ids     = get_posts( array(
			'post_type'      => $t->name,
			'post_status'    => 'publish',
			'numberposts'    => 25,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'DESC',
		) );
		$votes   = array( 'post_content' => 0, 'acf_simple' => 0, 'acf_complex' => 0, 'mixed' => 0, 'builder' => 0, 'empty' => 0 );
		$complex_seen = array();
		foreach ( $ids as $id ) {
			$post    = get_post( $id );
			$content = $post ? trim( (string) $post->post_content ) : '';
			$meta    = (array) get_post_meta( $id );

			$has_builder = (bool) preg_match( '/\[et_pb_|\[vc_row|<!-- wp:elementor|<!-- wp:divi/', $content )
				|| ( isset( $meta['_elementor_data'][0] ) && strlen( (string) $meta['_elementor_data'][0] ) > 10 );

			$has_simple  = false;
			foreach ( $maps['simple'] as $name => $type ) {
				if ( ! empty( $meta[ $name ][0] ) ) { $has_simple = true; break; }
			}
			$has_complex = false;
			foreach ( $maps['complex'] as $name => $type ) {
				// Repeater/flexible storage: the value row is the row COUNT (or
				// layout list); non-empty / >0 means real rows exist.
				if ( isset( $meta[ $name ][0] ) && $meta[ $name ][0] !== '' && $meta[ $name ][0] !== '0' ) {
					$has_complex = true;
					if ( ! in_array( $maps['complex'][ $name ], $complex_seen, true ) ) {
						$complex_seen[] = $maps['complex'][ $name ];
					}
				}
			}

			$len = strlen( $content );
			if ( $has_builder ) {
				$votes['builder']++;
			} elseif ( $len > 200 && ( $has_simple || $has_complex ) ) {
				$votes['mixed']++;
			} elseif ( $has_complex ) {
				$votes['acf_complex']++;
			} elseif ( $has_simple ) {
				$votes['acf_simple']++;
			} elseif ( $len > 0 ) {
				$votes['post_content']++;
			} else {
				$votes['empty']++;
			}
		}
		$sampled = count( $ids );
		arsort( $votes );
		reset( $votes );
		$label      = $sampled ? key( $votes ) : 'empty';
		$confidence = $sampled ? round( $votes[ $label ] / $sampled, 2 ) : 0.0;

		$out_types[] = array(
			'name'                   => $t->name,
			'rest_base'              => ! empty( $t->rest_base ) ? $t->rest_base : $t->name,
			'label'                  => $t->label,
			'public'                 => true,
			'count'                  => $count,
			'body_storage'           => $label,
			'acf_complex_types_seen' => $complex_seen,
			'storage_confidence'     => $confidence,
			'sample_size'            => $sampled,
		);
	}

	// Published pages with zero-length content — proven to masquerade as a
	// homepage redirect (reads as a mystery 301 in crawls).
	$empty_count = (int) $wpdb->get_var(
		"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND TRIM(post_content) = ''"
	);
	$empty_ids = array_map( 'intval', (array) $wpdb->get_col(
		"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND TRIM(post_content) = '' ORDER BY ID ASC LIMIT 10"
	) );

	// Any ACF block JSON in sampled content? (search_replace escaped-quote trap)
	$acf_block = (bool) $wpdb->get_var(
		"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_content LIKE '%<!-- wp:acf/%' LIMIT 1"
	);

	$groups = array();
	foreach ( $maps['groups'] as $g ) {
		unset( $g['_location_raw'] );
		$groups[] = $g;
	}

	return array(
		'post_type_naming'      => array( 'slug_convention' => 'post_type_name', 'also_emitted' => 'rest_base' ),
		'post_types'            => $out_types,
		'empty_published_pages' => array( 'count' => $empty_count, 'sample_ids' => $empty_ids ),
		'acf_block_json_present' => $acf_block,
		'acf_field_groups'      => $groups,
	);
}

/* ----------------------------------------------------------- schema output -- */

function sitebridge_cap_parse_jsonld( $html ) {
	$blocks = array();
	if ( preg_match_all( '#<script\b[^>]*type\s*=\s*["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', (string) $html, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $hit ) {
			$blocks[] = array( 'tag' => $hit[0], 'json' => trim( $hit[1] ) );
		}
	}
	return $blocks;
}

function sitebridge_cap_schema_output( $deadline ) {
	// Primary: output-buffer wp_head in a controlled context — immune to
	// page-cache rewrites (cached HTML can move/rewrite inline JSON-LD).
	$html   = '';
	$method = 'output_buffer';
	$level  = ob_get_level();
	try {
		ob_start();
		do_action( 'wp_head' );
		$html = (string) ob_get_clean();
	} catch ( Throwable $e ) {
		$html = '';
	}
	// Drop only buffers we opened; pre-existing ones stay.
	while ( ob_get_level() > $level ) {
		ob_end_clean();
	}
	$blocks = sitebridge_cap_parse_jsonld( $html );

	// Zero blocks from the buffer is ambiguous — either the site truly emits
	// none, or emitters bailed outside a real front-end query. The cache-busted
	// self-fetch settles it.
	if ( ! $blocks ) {
		$url  = add_query_arg( 'sb_cap_nocache', (string) time(), home_url( '/' ) );
		$resp = wp_remote_get( $url, array(
			'timeout'   => 10,
			'headers'   => array( 'Cache-Control' => 'no-cache', 'Pragma' => 'no-cache', 'User-Agent' => 'SiteBridge-Capability/1.0' ),
			'sslverify' => true,
		) );
		if ( ! is_wp_error( $resp ) && wp_remote_retrieve_response_code( $resp ) === 200 ) {
			$body   = wp_remote_retrieve_body( $resp );
			$head   = ( preg_match( '#^(.*?)</head>#is', $body, $hm ) ) ? $hm[1] : $body;
			$blocks = sitebridge_cap_parse_jsonld( $head );
			$html   = $head;
			$method = 'self_fetch_cachebusted';
		}
	}

	$emitters = array();
	$sb_found = ( strpos( $html, 'sitebridge-schema' ) !== false ) || ( strpos( $html, 'bam-schema' ) !== false );
	if ( $sb_found ) { $emitters[] = 'sitebridge'; }
	if ( strpos( $html, 'yoast-schema-graph' ) !== false )        { $emitters[] = 'yoast'; }
	if ( stripos( $html, 'saswp' ) !== false )                    { $emitters[] = 'saswp'; }
	if ( preg_match( '/schema[-_ ]?pro/i', $html ) )              { $emitters[] = 'schema_pro'; }
	// Blocks not attributable to a known emitter = theme/inline.
	$attributed = 0;
	foreach ( $blocks as $b ) {
		if ( strpos( $b['tag'], 'sitebridge-schema' ) !== false || strpos( $b['tag'], 'bam-schema' ) !== false
			|| strpos( $b['tag'], 'yoast-schema-graph' ) !== false || stripos( $b['tag'], 'saswp' ) !== false ) {
			$attributed++;
		}
	}
	if ( count( $blocks ) > $attributed ) { $emitters[] = 'theme_inline'; }
	if ( ! $emitters ) { $emitters[] = 'none'; }

	$types = array();
	foreach ( $blocks as $b ) {
		$data = json_decode( $b['json'], true );
		if ( ! is_array( $data ) ) { continue; }
		$nodes = isset( $data['@graph'] ) && is_array( $data['@graph'] ) ? $data['@graph'] : array( $data );
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || ! isset( $node['@type'] ) ) { continue; }
			foreach ( (array) $node['@type'] as $tn ) {
				if ( is_string( $tn ) && ! in_array( $tn, $types, true ) && count( $types ) < 20 ) {
					$types[] = $tn;
				}
			}
		}
	}

	return array(
		'emitters_detected'         => $emitters,
		'sitebridge_signature_found' => $sb_found,
		'head_jsonld_block_count'   => count( $blocks ),
		'types_seen'                => $types,
		'fetch_method'              => $method,
	);
}

/* --------------------------------------------------------------------- nav -- */

function sitebridge_cap_nav( $deadline ) {
	global $wpdb;
	$mechanisms = array();
	$menus      = function_exists( 'wp_get_nav_menus' ) ? (array) wp_get_nav_menus() : array();
	if ( count( $menus ) > 0 ) {
		$mechanisms[] = 'wp_menus';
	}

	// Generic ACF options-page nav: a field group located on an options page
	// with a repeater/group/flexible field named like nav/menu — confirmed by
	// raw options rows (existence only; never get_field()). A profile-A
	// mega-menu (main_nav_settings_version_2) is one instance of this.
	$acf_nav = false;
	$maps    = sitebridge_cap_acf_field_maps();
	foreach ( $maps['groups'] as $g ) {
		$on_options = false;
		foreach ( (array) $g['_location_raw'] as $rule_group ) {
			foreach ( (array) $rule_group as $rule ) {
				if ( isset( $rule['param'] ) && $rule['param'] === 'options_page' ) {
					$on_options = true;
				}
			}
		}
		if ( ! $on_options ) { continue; }
		foreach ( $maps['complex'] as $name => $type ) {
			if ( preg_match( '/nav|menu/i', $name ) ) {
				$row = $wpdb->get_var( $wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1",
					'options_' . $wpdb->esc_like( $name ) . '%'
				) );
				if ( $row ) { $acf_nav = true; break 2; }
			}
		}
	}
	// Data probe even when groups aren't discoverable in this context.
	if ( ! $acf_nav ) {
		$row = $wpdb->get_var(
			"SELECT option_name FROM {$wpdb->options}
			 WHERE ( option_name LIKE 'options\\_%nav%' OR option_name LIKE 'options\\_%menu%' )
			 LIMIT 1"
		);
		if ( $row ) { $acf_nav = true; }
	}
	if ( $acf_nav ) {
		$mechanisms[] = 'acf_options_nav';
	}

	// Builder-managed nav: a builder is active and neither classic menus nor
	// ACF nav data exist.
	if ( ! $mechanisms ) {
		foreach ( sitebridge_cap_active_plugins() as $p ) {
			if ( preg_match( '/elementor|divi|js_composer|beaver|bb-plugin/', $p['slug'] ) ) {
				$mechanisms[] = 'builder';
				break;
			}
		}
	}

	return array( 'mechanisms' => $mechanisms, 'menu_count' => count( $menus ) );
}

/* ----------------------------------------------------------------- sitemap -- */

function sitebridge_cap_sitemap( $deadline ) {
	if ( defined( 'WPSEO_VERSION' ) ) {
		$opt     = get_option( 'wpseo', array() );
		$enabled = ! is_array( $opt ) || ! isset( $opt['enable_xml_sitemap'] ) || $opt['enable_xml_sitemap'];
		return array( 'present' => (bool) $enabled, 'source' => 'yoast' );
	}
	if ( function_exists( 'wp_sitemaps_get_server' ) ) {
		return array( 'present' => (bool) apply_filters( 'wp_sitemaps_enabled', true ), 'source' => 'core' );
	}
	return array( 'present' => false, 'source' => 'other' );
}
