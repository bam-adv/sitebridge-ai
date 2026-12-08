<?php
/**
 * Acceptance harness for the SCHEMA render-time normalizer (v1.24).
 *
 * No WordPress, no network. Drives the real wp_head printer
 * (sitebridge_schema_print_head) against stubbed post meta / options, and the
 * pure sitebridge_schema_normalize() directly. Covers the five spec tests
 * (3 reviews rated "5"; 5/4/5 → 4.7; bare Product → Service; Product with
 * offers + reviews gets aggregateRating, offers alone unchanged; no-Product
 * pages byte-identical) plus @graph / top-level
 * array / single-object shapes, the template path, invalid JSON (printed
 * unchanged + logged), the <\/ escape on re-encoded output, and stored data never written.
 *
 * Run:  php tests/schema-normalize-acceptance.php   (exit 0 = all passed)
 */

// ---------------------------------------------------------------- WP stubs --
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', __DIR__ );
define( 'SITEBRIDGE_NAV_OPTION_ID', 'option' );

function add_action( ...$a ) {}
function add_filter( ...$a ) {}
function register_rest_route( ...$a ) {}
function register_activation_hook( ...$a ) {}
function register_deactivation_hook( ...$a ) {}
function plugin_basename( $f ) { return basename( $f ); }
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function plugin_dir_url( $f ) { return ''; }
function do_action( ...$a ) {}
function current_user_can( $c ) { return true; }
function esc_url_raw( $u ) { return $u; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function wp_json_encode( $d, $f = 0 ) { return json_encode( $d, $f ); }
function __( $s, $d = null ) { return $s; }
function _e( $s, $d = null ) { echo $s; }
function is_admin() { return false; }
$GLOBALS['OPT'] = array(); $GLOBALS['OPT_WRITES'] = 0;
function get_option( $k, $default = false ) { return array_key_exists( $k, $GLOBALS['OPT'] ) ? $GLOBALS['OPT'][ $k ] : $default; }
function update_option( $k, $v ) { $GLOBALS['OPT'][ $k ] = $v; $GLOBALS['OPT_WRITES']++; return true; }
function user_trailingslashit( $s ) { return trailingslashit( $s ); }
function current_time( $t ) { return '2026-11-20 12:00:00'; }
function delete_option( $k ) { return true; }
function home_url( $p = '' ) { return 'https://example.com' . $p; }
function trailingslashit( $s ) { return rtrim( $s, '/' ) . '/'; }
function untrailingslashit( $s ) { return rtrim( $s, '/' ); }
function sanitize_text_field( $str ) {
	$str = (string) $str;
	$str = strip_tags( $str );
	$str = preg_replace( '/[\r\n\t ]+/u', ' ', $str );
	$str = preg_replace( '/%[a-f0-9]{2}/i', '', $str );
	return trim( $str );
}
function clean_post_cache( $id ) {}
function get_permalink( $id ) { return 'https://example.com/?p=' . $id; }
function wp_cache_flush() {}
function wp_using_ext_object_cache() { return false; }

class WP_Error {
	public $code;
	public $message;
	public $data;
	public function __construct( $code = '', $message = '', $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $t ) { return $t instanceof WP_Error; }

class WP_REST_Request implements ArrayAccess {
	private $p;
	public function __construct( array $params = array() ) { $this->p = $params; }
	#[\ReturnTypeWillChange] public function offsetExists( $k ) { return isset( $this->p[ $k ] ); }
	#[\ReturnTypeWillChange] public function offsetGet( $k ) { return array_key_exists( $k, $this->p ) ? $this->p[ $k ] : null; }
	#[\ReturnTypeWillChange] public function offsetSet( $k, $v ) { $this->p[ $k ] = $v; }
	#[\ReturnTypeWillChange] public function offsetUnset( $k ) { unset( $this->p[ $k ] ); }
	public function get_param( $k ) { return $this->offsetGet( $k ); }
}



class FakeWpdb {
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $content = '';
	public $writes = 0;
	public function prepare( $sql, ...$args ) { return $sql; }
	public function get_var( $q ) { return $this->content; }
	public function update( $table, $data, $where ) {
		$this->writes++;
		$this->content = $data['post_content'];
		return 1;
	}
}
$GLOBALS['wpdb'] = new FakeWpdb();
// Page state the printer reads.
$GLOBALS['META']  = array(); // post_id => _bam_schema_jsonld
$GLOBALS['PTYPE'] = 'page';
$GLOBALS['QID']   = 42;
$GLOBALS['META_WRITES'] = 0;
function apply_filters( $tag, $value ) { return $value; }
function is_singular() { return true; }
function get_queried_object_id() { return $GLOBALS['QID']; }
function get_post_type( $id ) { return $GLOBALS['PTYPE']; }
function get_post_meta( $post_id, $key = '', $single = false ) {
	if ( $key === '_bam_schema_jsonld' ) { return isset( $GLOBALS['META'][ $post_id ] ) ? $GLOBALS['META'][ $post_id ] : ''; }
	return $single ? '' : array();
}
function update_post_meta( ...$a ) { $GLOBALS['META_WRITES']++; return true; }
function delete_post_meta( ...$a ) { $GLOBALS['META_WRITES']++; return true; }
function get_post( $id ) {
	return (object) array( 'ID' => $id, 'post_title' => 'Water Softener', 'post_excerpt' => 'Soft water.', 'post_content' => '',
		'post_date_gmt' => '2026-01-01 00:00:00', 'post_modified_gmt' => '2026-01-02 00:00:00', 'post_author' => 1 );
}
function get_post_thumbnail_id( $id ) { return 0; }
function wp_get_attachment_image_url( ...$a ) { return ''; }
function wp_trim_words( $t, $n = 55 ) { return $t; }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
function get_user_by( ...$a ) { return (object) array( 'display_name' => 'Author' ); }
function mysql2date( $f, $d, $t = true ) { return '2026-01-01T00:00:00+00:00'; }

// Capture error_log() into a file we can read.
$LOG = sys_get_temp_dir() . '/sb-schema-test-' . getmypid() . '.log';
@unlink( $LOG );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $LOG );
function log_text() { global $LOG; clearstatcache(); return is_file( $LOG ) ? file_get_contents( $LOG ) : ''; }

require_once dirname( __DIR__ ) . '/sitebridge-ai.php';

$PASS = 0;
$FAIL = 0;
function ok( $cond, $label ) {
	global $PASS, $FAIL;
	if ( $cond ) { $PASS++; echo "  \033[32mok\033[0m   $label\n"; }
	else { $FAIL++; echo "  \033[31mFAIL\033[0m $label\n"; }
}
function section( $t ) { echo "\n\033[1m$t\033[0m\n"; }

/** What wp_head prints for $raw stored per-post schema. */
function printed( $raw, $template = null ) {
	$GLOBALS['META'] = $raw === null ? array() : array( 42 => $raw );
	$GLOBALS['OPT']  = $template === null ? array() : array( 'bam_schema_template_page' => $template );
	ob_start();
	sitebridge_schema_print_head();
	return ob_get_clean();
}
/** The v1.23 printer's output for the same string — the byte-identical baseline. */
function legacy_print( $jsonld ) {
	return "\n<script type=\"application/ld+json\" class=\"sitebridge-schema\">\n" . str_replace( '</', '<\/', $jsonld ) . "\n</script>\n";
}
/** Decode the JSON inside a printed <script>. */
function body( $html ) {
	$s = substr( $html, strlen( "\n<script type=\"application/ld+json\" class=\"sitebridge-schema\">\n" ) );
	$s = substr( $s, 0, -strlen( "\n</script>\n" ) );
	return str_replace( '<\/', '</', $s );
}
function dec( $html ) { return json_decode( body( $html ), true ); }
function review( $v, $best = null ) {
	$rr = array( '@type' => 'Rating', 'ratingValue' => $v );
	if ( $best !== null ) { $rr['bestRating'] = $best; }
	return array( '@type' => 'Review', 'author' => array( '@type' => 'Person', 'name' => 'A' ), 'reviewRating' => $rr );
}
function enc( $d ) { return json_encode( $d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); }

$BIZ = array( '@type' => 'HVACBusiness', '@id' => 'https://example.com/#localbusiness', 'name' => 'Acme Water' );

// ---------------------------------------------------------------------------
section( 'spec 1: Product with 3 reviews rated "5" → aggregateRating 5.0 / 3 / 5, numeric ratings' );
$raw = enc( array( '@context' => 'https://schema.org', '@type' => 'Product', '@id' => 'https://example.com/softener/#product',
	'name' => 'Softener', 'review' => array( review( '5', '5' ), review( '5', '5' ), review( '5' ) ) ) );
$out = printed( $raw );
$d   = dec( $out );
ok( isset( $d['aggregateRating'] ), 'aggregateRating added' );
ok( $d['aggregateRating'] === array( '@type' => 'AggregateRating', 'ratingValue' => 5.0, 'reviewCount' => 3, 'bestRating' => 5 ), 'aggregateRating = 5.0 / 3 / 5' );
ok( strpos( body( $out ), '"ratingValue":5.0,"reviewCount":3,"bestRating":5' ) !== false, 'printed literally as 5.0 / 3 / 5' );
$all_num = true;
foreach ( $d['review'] as $r ) {
	if ( ! is_int( $r['reviewRating']['ratingValue'] ) ) { $all_num = false; }
	if ( isset( $r['reviewRating']['bestRating'] ) && ! is_int( $r['reviewRating']['bestRating'] ) ) { $all_num = false; }
}
ok( $all_num, 'every reviewRating.ratingValue / bestRating is a JSON number' );
ok( strpos( body( $out ), '"ratingValue":"5"' ) === false && strpos( body( $out ), '"bestRating":"5"' ) === false, 'no quoted ratings remain' );
ok( $d['@id'] === 'https://example.com/softener/#product' && $d['@type'] === 'Product', 'still a Product, @id untouched' );
ok( $GLOBALS['META'][42] === $raw && $GLOBALS['META_WRITES'] === 0 && $GLOBALS['OPT_WRITES'] === 0, 'stored meta unchanged, nothing written' );

section( 'spec 2: reviews rated 5, 4, 5 → ratingValue 4.7' );
$d = dec( printed( enc( array( '@type' => 'Product', 'name' => 'X', 'review' => array( review( 5 ), review( '4' ), review( 5.0 ) ) ) ) ) );
ok( $d['aggregateRating']['ratingValue'] === 4.7, 'ratingValue 4.7' );
ok( $d['aggregateRating']['reviewCount'] === 3 && $d['aggregateRating']['bestRating'] === 5, 'reviewCount 3, bestRating 5' );
$d = dec( printed( enc( array( '@type' => 'Product', 'name' => 'X', 'review' => array( review( '4.5' ), review( '4' ) ) ) ) ) );
ok( $d['review'][0]['reviewRating']['ratingValue'] === 4.5 && $d['aggregateRating']['ratingValue'] === 4.3, '"4.5" → 4.5; mean 4.25 → 4.3' );

section( 'spec 3: Product with only name, brand, description → Service' );
$raw = enc( array( '@context' => 'https://schema.org', '@graph' => array(
	$BIZ,
	array( '@type' => 'Product', '@id' => 'https://example.com/softener/#product', 'name' => 'Water Softener Install',
		'brand' => array( '@type' => 'Brand', 'name' => 'Acme' ), 'description' => 'We install softeners.',
		'url' => 'https://example.com/softener/', 'image' => 'https://example.com/a.jpg',
		'mainEntityOfPage' => array( '@id' => 'https://example.com/softener/#webpage' ), 'sku' => 'S-1' ),
) ) );
$d   = dec( printed( $raw ) );
$svc = $d['@graph'][1];
ok( $svc['@type'] === 'Service', '@type Service' );
ok( $svc['@id'] === 'https://example.com/softener/#service', '@id #product → #service' );
ok( $svc['name'] === 'Water Softener Install' && $svc['brand'] === array( '@type' => 'Brand', 'name' => 'Acme' )
	&& $svc['description'] === 'We install softeners.' && $svc['url'] === 'https://example.com/softener/' && $svc['image'] === 'https://example.com/a.jpg', 'name, url, brand, description, image kept' );
ok( $svc['serviceType'] === 'Water Softener Install', 'serviceType = name' );
ok( $svc['provider'] === array( '@id' => 'https://example.com/#localbusiness' ), 'provider = the LocalBusiness @id' );
ok( ! isset( $svc['mainEntityOfPage'] ) && ! isset( $svc['sku'] ), 'mainEntityOfPage (and Product-only props) dropped' );
ok( $d['@graph'][0] === $BIZ && $d['@context'] === 'https://schema.org', 'sibling LocalBusiness node and @context untouched' );
// minimal form from the spec
$d = dec( printed( enc( array( '@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'Repair', 'brand' => 'Acme', 'description' => 'D' ) ) ) );
ok( $d === array( '@context' => 'https://schema.org', '@type' => 'Service', 'name' => 'Repair', 'brand' => 'Acme', 'description' => 'D', 'serviceType' => 'Repair' ),
	'single object, name/brand/description only → Service (no @id, no LocalBusiness → no provider)' );

section( 'spec 4: offers block only Rule 2; Rule 1 still runs with offers' );
$raw = json_encode( array( '@type' => 'Product', '@id' => '#product', 'name' => 'P', 'offers' => array( '@type' => 'Offer', 'price' => '10' ) ), JSON_PRETTY_PRINT );
ok( printed( $raw ) === legacy_print( $raw ), 'offers only (no reviews) → byte-identical, NOT converted to Service' );
$offer = array( '@type' => 'Offer', 'price' => '499.00', 'priceCurrency' => 'USD' );
$d = dec( printed( enc( array( '@type' => 'Product', '@id' => 'https://example.com/s/#product', 'name' => 'P', 'offers' => $offer,
	'review' => array( review( '5' ), review( '4' ), review( '5' ) ) ) ) ) );
ok( $d['@type'] === 'Product' && $d['@id'] === 'https://example.com/s/#product', 'offers + 3 reviews: stays a Product' );
ok( $d['offers'] === $offer, 'offers kept verbatim' );
ok( $d['aggregateRating'] === array( '@type' => 'AggregateRating', 'ratingValue' => 4.7, 'reviewCount' => 3, 'bestRating' => 5 ), 'offers + reviews 5/4/5: aggregateRating 4.7 / 3 / 5 added' );
ok( $d['review'][0]['reviewRating']['ratingValue'] === 5 && $d['review'][1]['reviewRating']['ratingValue'] === 4, 'offers + reviews: ratings cast to numbers' );
$raw = json_encode( array( '@type' => 'Product', 'name' => 'P', 'offers' => $offer, 'aggregateRating' => array( 'ratingValue' => '4' ), 'review' => array( review( '5' ) ) ), JSON_PRETTY_PRINT );
ok( printed( $raw ) === legacy_print( $raw ), 'existing aggregateRating (with offers + reviews) → byte-identical' );
$raw = json_encode( array( '@type' => 'Product', 'name' => 'P', 'aggregateRating' => array( 'ratingValue' => '4' ), 'review' => array( review( '5' ) ) ), JSON_PRETTY_PRINT );
ok( printed( $raw ) === legacy_print( $raw ), 'existing aggregateRating (no offers) → byte-identical' );

section( 'spec 5: pages with no Product node print byte-identical output' );
$cases = array(
	'LocalBusiness graph, pretty'  => json_encode( array( '@context' => 'https://schema.org', '@graph' => array( $BIZ, array( '@type' => 'WebPage', 'name' => 'Home </b>' ) ) ), JSON_PRETTY_PRINT ),
	'Article, escaped slashes'     => '{"@context":"https:\/\/schema.org","@type":"Article","headline":"Café","x":{},"n":1.50}',
	'top-level array'              => '[ {"@type":"FAQPage","mainEntity":[]}, {"@type":"BreadcrumbList"} ]',
	'Product nested, not top node' => '{"@type":"ItemList","itemListElement":[{"@type":"Product","name":"n"}]}',
);
foreach ( $cases as $label => $raw ) {
	ok( printed( $raw ) === legacy_print( $raw ), "$label → byte-identical" );
}
ok( printed( null ) === '', 'no schema at all → prints nothing (as before)' );

section( 'shapes: @graph, top-level array, single object' );
$raw = enc( array(
	array( '@context' => 'https://schema.org', '@graph' => array( array( '@type' => 'Product', 'name' => 'G', 'review' => array( review( '4' ) ) ) ) ),
	array( '@type' => 'Product', '@id' => 'https://example.com/#product', 'name' => 'Top' ),
	$BIZ,
) );
$d = dec( printed( $raw ) );
ok( $d[0]['@graph'][0]['aggregateRating']['ratingValue'] === 4.0, '@graph inside a top-level array: aggregate added' );
ok( $d[1]['@type'] === 'Service' && $d[1]['@id'] === 'https://example.com/#service', 'top-level array element: Product → Service' );
ok( $d[1]['provider']['@id'] === 'https://example.com/#localbusiness', 'provider found in a sibling array element' );
ok( $d[2] === $BIZ, 'other array element untouched' );
$d = dec( printed( enc( array( '@type' => array( 'Product', 'Car' ), 'name' => 'Multi' ) ) ) );
ok( $d['@type'] === array( 'Product', 'Car' ), 'multi-typed Product without offers is not converted (Service would drop Car)' );

section( 'rule 1 edges' );
$d = dec( printed( enc( array( '@type' => 'Product', 'name' => 'X', 'review' => array( review( '8', '10' ), review( '4', '5' ) ) ) ) ) );
ok( ! isset( $d['aggregateRating'] ) && $d['review'][0]['reviewRating']['ratingValue'] === 8 && $d['review'][0]['reviewRating']['bestRating'] === 10,
	'a review on a 10-point scale: ratings cast, but no 5-point aggregate synthesized' );
$raw = enc( array( '@type' => 'Product', 'name' => 'X', 'review' => array( array( '@type' => 'Review', 'reviewBody' => 'nice' ) ) ) );
ok( printed( $raw ) === legacy_print( $raw ), 'reviews with no rating → unchanged' );
$d = dec( printed( enc( array( '@type' => 'Product', 'name' => 'X', 'review' => review( '3' ) ) ) ) );
ok( $d['review']['reviewRating']['ratingValue'] === 3 && $d['aggregateRating']['reviewCount'] === 1, 'single Review object (not array) handled, shape kept' );
$d = dec( printed( enc( array( '@type' => 'Product', 'name' => 'X', 'review' => array() ) ) ) );
ok( $d['@type'] === 'Service', 'empty review array counts as no review → Service' );

section( 'template path' );
$tpl = '{"@context":"https://schema.org","@type":"Product","@id":"{{url}}#product","name":"{{title}}","review":[{"@type":"Review","reviewRating":{"@type":"Rating","ratingValue":"5"}}]}';
$GLOBALS['OPT_WRITES'] = 0;
$d = dec( printed( null, $tpl ) );
ok( $d['name'] === 'Water Softener' && $d['aggregateRating']['ratingValue'] === 5.0, 'post-type template output normalized too' );
ok( $GLOBALS['OPT']['bam_schema_template_page'] === $tpl && $GLOBALS['OPT_WRITES'] === 0, 'stored template unchanged, nothing written' );
$tpl2 = '{"@type":"WebPage","name":"{{title}}"}';
ok( printed( null, $tpl2 ) === legacy_print( sitebridge_schema_render_template( $tpl2, 42 ) ), 'template without Product → identical to v1.23 output' );

section( 'invalid JSON' );
$bad = '{"@type":"Product","name":"broken",}';
$before = log_text();
ok( printed( $bad ) === legacy_print( $bad ), 'invalid JSON printed unchanged' );
$new = substr( log_text(), strlen( $before ) );
ok( strpos( $new, 'not valid JSON' ) !== false && strpos( $new, 'post 42' ) !== false, 'and logged with the post ID' );

section( 'output safety' );
$d = dec( printed( enc( array( '@type' => 'Product', 'name' => 'a </script> b' ) ) ) );
ok( $d['name'] === 'a </script> b', 're-encoded output still goes through the </ escape (decodes back intact)' );
ok( strpos( printed( enc( array( '@type' => 'Product', 'name' => 'a </script> b' ) ) ), '</script> b' ) === false, 'no raw </script> inside the tag' );
ok( sitebridge_schema_normalize( '', 1 ) === '' && sitebridge_schema_normalize( '   ', 1 ) === '   ', 'empty input passes through' );

@unlink( $LOG );
echo "\n$PASS passed, $FAIL failed\n";
exit( $FAIL === 0 ? 0 : 1 );
