<?php
/**
 * Tests for PingAura_AI_Lead_Pages. Run with: php tests/test-lead-pages.php
 *
 * @package PingAura_Telemetry
 */

define( 'ABSPATH', __DIR__ . '/' );

// Just enough WordPress for the helpers and sync() to run outside it.
$GLOBALS['pa_options']  = array();
$GLOBALS['pa_response'] = null;

/**
 * Stands in for WordPress's status text table, which stops at 511.
 *
 * @param int $code Status.
 * @return string
 */
function get_status_header_desc( $code ) {
	$known = array(
		200 => 'OK',
		303 => 'See Other',
		404 => 'Not Found',
		429 => 'Too Many Requests',
		503 => 'Service Unavailable',
	);
	return isset( $known[ $code ] ) ? $known[ $code ] : '';
}

/** Minimal WP_Error. */
class WP_Error {
	/**
	 * Error code.
	 *
	 * @var string
	 */
	public $code;

	/**
	 * Constructor.
	 *
	 * @param string $code Code.
	 */
	public function __construct( $code = '' ) {
		$this->code = $code;
	}

	/**
	 * Error code.
	 *
	 * @return string
	 */
	public function get_error_code() {
		return $this->code;
	}
}

/**
 * Stub.
 *
 * @param mixed $thing Value.
 * @return bool
 */
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

/**
 * Stub.
 *
 * @param string $text Text.
 * @return string
 */
function __( $text ) {
	return $text;
}

/**
 * Stub.
 *
 * @param string $name Option.
 * @return mixed
 */
function get_option( $name ) {
	return isset( $GLOBALS['pa_options'][ $name ] ) ? $GLOBALS['pa_options'][ $name ] : false;
}

/**
 * Stub.
 *
 * @param string $name  Option.
 * @param mixed  $value Value.
 */
function update_option( $name, $value ) {
	$GLOBALS['pa_options'][ $name ] = $value;
}

/** Stub. */
function wp_unschedule_hook() {}

/** The PingAura API, answering what the test sets. */
final class PingAura_AI_Api {
	/**
	 * Connected.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return true;
	}

	/**
	 * The lead pages answer.
	 *
	 * @return mixed
	 */
	public static function lead_pages() {
		return $GLOBALS['pa_response'];
	}
}

/**
 * Stub.
 *
 * @param string $value Value.
 * @return string
 */
function wp_unslash( $value ) {
	return $value;
}

/**
 * Stub.
 *
 * @param string $value Value.
 * @return string
 */
function sanitize_text_field( $value ) {
	return trim( $value );
}

/**
 * Stub: no filters registered.
 *
 * @param string $hook  Hook.
 * @param mixed  $value Value.
 * @return mixed
 */
function apply_filters( $hook, $value ) {
	return $value;
}

require dirname( __DIR__ ) . '/includes/class-pingaura-telemetry-settings.php';
require dirname( __DIR__ ) . '/includes/class-pingaura-ai-lead-pages.php';
require dirname( __DIR__ ) . '/includes/class-pingaura-telemetry-tracker.php';

$failures = 0;
$count    = 0;

/**
 * Compares two values and prints the result.
 *
 * @param string $name     Test name.
 * @param mixed  $expected Expected value.
 * @param mixed  $actual   Actual value.
 */
function check( $name, $expected, $actual ) {
	global $failures, $count;
	++$count;
	if ( $expected === $actual ) {
		return;
	}
	++$failures;
	fwrite( STDERR, "FAIL: $name\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n" );
}

$l = 'PingAura_AI_Lead_Pages';

// Path matching.
check( 'prefix root', true, $l::matches_path( '/resources', '/resources' ) );
check( 'prefix root with slash', true, $l::matches_path( '/resources/', '/resources' ) );
check( 'child page', true, $l::matches_path( '/resources/best-crm-tools', '/resources' ) );
check( 'lead form post', true, $l::matches_path( '/resources/_lead', '/resources' ) );
check( 'lookalike', false, $l::matches_path( '/resourcesfoo', '/resources' ) );
check( 'lookalike with dash', false, $l::matches_path( '/resources-old/page', '/resources' ) );
check( 'query ignored on root', true, $l::matches_path( '/resources?utm_source=chatgpt', '/resources' ) );
check( 'query ignored on child', true, $l::matches_path( '/resources/page?a=1&b=/x', '/resources' ) );
check( 'prefix only in query', false, $l::matches_path( '/contact?next=/resources/page', '/resources' ) );
check( 'other path', false, $l::matches_path( '/blog/resources/page', '/resources' ) );
check( 'site root', false, $l::matches_path( '/', '/resources' ) );
check( 'two-segment prefix root', true, $l::matches_path( '/apps/brand', '/apps/brand' ) );
check( 'two-segment prefix child', true, $l::matches_path( '/apps/brand/pricing?x=1', '/apps/brand' ) );
check( 'two-segment lookalike', false, $l::matches_path( '/apps/brandx', '/apps/brand' ) );
check( 'two-segment parent', false, $l::matches_path( '/apps', '/apps/brand' ) );
check( 'raw space', false, $l::matches_path( '/resources/a b', '/resources' ) );
check( 'newline', false, $l::matches_path( "/resources/a\r\nX-Evil: 1", '/resources' ) );
check( 'empty prefix', false, $l::matches_path( '/resources', '' ) );

// Config validation.
$valid = array(
	'enabled'     => true,
	'hostname'    => 'brand.com',
	'path_prefix' => '/resources',
	'origin'      => 'https://pages.pingaura.ai',
	'edge_key'    => str_repeat( 'ab12', 16 ),
);
check(
	'valid config',
	array(
		'enabled'     => true,
		'hostname'    => 'brand.com',
		'path_prefix' => '/resources',
		'origin'      => 'https://pages.pingaura.ai',
		'edge_key'    => str_repeat( 'ab12', 16 ),
	),
	$l::validate_config( $valid )
);
check( 'disabled', null, $l::validate_config( array( 'enabled' => false ) ) );
check( 'enabled as string', null, $l::validate_config( array_merge( $valid, array( 'enabled' => 'true' ) ) ) );
check( 'not an array', null, $l::validate_config( false ) );
check( 'missing key', null, $l::validate_config( array_diff_key( $valid, array( 'edge_key' => 1 ) ) ) );
check( 'apex origin', true, null !== $l::validate_config( array_merge( $valid, array( 'origin' => 'https://pingaura.ai' ) ) ) );

$bad = array(
	'non-pingaura origin'       => array( 'origin' => 'https://pages.example.com' ),
	'lookalike origin'          => array( 'origin' => 'https://evilpingaura.ai' ),
	'pingaura as subdomain'     => array( 'origin' => 'https://pages.pingaura.ai.evil.com' ),
	'userinfo origin'           => array( 'origin' => 'https://pages.pingaura.ai@evil.com' ),
	'http origin'               => array( 'origin' => 'http://pages.pingaura.ai' ),
	'origin with path'          => array( 'origin' => 'https://pages.pingaura.ai/x' ),
	'origin with newline'       => array( 'origin' => "https://pages.pingaura.ai\n" ),
	'upper-case prefix'         => array( 'path_prefix' => '/Resources' ),
	'prefix with slash'         => array( 'path_prefix' => '/resources/' ),
	'two segments'              => array( 'path_prefix' => '/resources/guides' ),
	'empty prefix'              => array( 'path_prefix' => '' ),
	'root prefix'               => array( 'path_prefix' => '/' ),
	'leading dash'              => array( 'path_prefix' => '/-resources' ),
	'double dash'               => array( 'path_prefix' => '/lead--pages' ),
	'unknown two-segment'       => array( 'path_prefix' => '/x/brand' ),
	'two-segment without slug'  => array( 'path_prefix' => '/apps/' ),
	'two-segment slug too long' => array( 'path_prefix' => '/a/' . str_repeat( 'b', 31 ) ),
	'prefix with newline'       => array( 'path_prefix' => "/resources\n" ),
	'short key'                 => array( 'edge_key' => str_repeat( 'a', 63 ) ),
	'long key'                  => array( 'edge_key' => str_repeat( 'a', 65 ) ),
	'non-hex key'               => array( 'edge_key' => str_repeat( 'g', 64 ) ),
	'key with newline'          => array( 'edge_key' => str_repeat( 'a', 64 ) . "\n" ),
	'hostname with newline'     => array( 'hostname' => "brand.com\r\nX-Evil: 1" ),
	'hostname without dot'      => array( 'hostname' => 'localhost' ),
);
foreach ( $bad as $name => $override ) {
	check( $name, null, $l::validate_config( array_merge( $valid, $override ) ) );
}

$good = array(
	'dashed prefix'          => array( 'path_prefix' => '/lead-pages' ),
	'shopify app proxy'      => array( 'path_prefix' => '/apps/brand_shop-1' ),
	'shopify community'      => array( 'path_prefix' => '/community/a' ),
	'two-segment 30 chars'   => array( 'path_prefix' => '/tools/' . str_repeat( 'b', 30 ) ),
	'upper-case hex key'     => array( 'edge_key' => str_repeat( 'AB12', 16 ) ),
	'upper-case hostname'    => array( 'hostname' => 'Brand.COM' ),
	'nested pingaura origin' => array( 'origin' => 'https://eu.pages.pingaura.ai' ),
);
foreach ( $good as $name => $override ) {
	check( $name, true, null !== $l::validate_config( array_merge( $valid, $override ) ) );
}
check( 'hostname lower-cased', 'brand.com', $l::validate_config( array_merge( $valid, array( 'hostname' => 'Brand.COM' ) ) )['hostname'] );

// Visitor IP header: X-PA-Client-IP only, never X-Forwarded-For.

// Response header allowlist.
check(
	'response headers',
	array(
		'content-type'            => array( 'text/html; charset=utf-8' ),
		'cache-control'           => array( 'public, max-age=300' ),
		'content-security-policy' => array( "default-src 'self'", "frame-ancestors 'none'" ),
		'location'                => array( '/resources/new-slug' ),
		'x-pa-route'              => array( 'lead-page' ),
	),
	$l::filter_response_headers(
		array(
			'content-type'            => 'text/html; charset=utf-8',
			'Cache-Control'           => 'public, max-age=300',
			'content-security-policy' => array( "default-src 'self'", "frame-ancestors 'none'" ),
			'location'                => '/resources/new-slug',
			'X-PA-Route'              => 'lead-page',
			'set-cookie'              => 'session=abc',
			'content-encoding'        => 'gzip',
			'content-length'          => '1234',
			'transfer-encoding'       => 'chunked',
			'x-pa-origin-secret'      => 'leak',
			'access-control-allow-origin' => '*',
		)
	)
);
check( 'no headers', array(), $l::filter_response_headers( array() ) );

// Upstream status: a code WordPress has no text for would go out as 200.
check( 'relays 200', 200, $l::relay_status( 200 ) );
check( 'relays the lead form redirect', 303, $l::relay_status( 303 ) );
check( 'relays not found', 404, $l::relay_status( 404 ) );
check( 'cloudflare 522 becomes 502', 502, $l::relay_status( 522 ) );
check( 'cloudflare 530 becomes 502', 502, $l::relay_status( 530 ) );
check( 'no status becomes 502', 502, $l::relay_status( 0 ) );

// What a CDN can inject into the pages service's HTML.
$page = '<html><head><script type="application/ld+json">{"@type":"Article"}</script></head>'
	. '<body><a href="https://pages.pingaura.ai/cdn-cgi/l/trap" style="display:none">x</a>'
	. '<h1>Best CRM</h1><script data-pa src="/resources/_b.js"></script>'
	. '<script>(function(){var a=document.createElement("iframe");a.src="/cdn-cgi/challenge-platform/scripts/jsd/main.js"})();</script>'
	. '<a href="/resources/other">Other</a></body></html>';
$clean = $l::sanitise_html( $page );
check( 'keeps the JSON-LD', true, false !== strpos( $clean, 'application/ld+json' ) );
check( 'keeps the beacon', true, false !== strpos( $clean, 'data-pa src="/resources/_b.js"' ) );
check( 'drops the detection script', false, strpos( $clean, 'challenge-platform' ) );
check( 'drops the honeypot link', false, strpos( $clean, 'cdn-cgi/l/trap' ) );
check( 'keeps our own links', true, false !== strpos( $clean, '<a href="/resources/other">Other</a>' ) );
check( 'keeps the content', true, false !== strpos( $clean, '<h1>Best CRM</h1>' ) );

// Same site, as serve() compares it: a staging or local copy must not serve the live pages.
$s       = 'PingAura_Telemetry_Settings';
$is_same = static function ( $home, $hostname ) use ( $s ) {
	return $s::normalize_domain( $home ) === $s::normalize_domain( $hostname );
};
check( 'same host', true, $is_same( 'brand.com', 'brand.com' ) );
check( 'www either way', true, $is_same( 'www.brand.com', 'brand.com' ) );
check( 'case', true, $is_same( 'Brand.COM', 'brand.com' ) );
check( 'staging copy', false, $is_same( 'staging.brand.com', 'brand.com' ) );
check( 'local copy', false, $is_same( 'brand.local', 'brand.com' ) );
check( 'no host', false, $is_same( '', 'brand.com' ) );

// Failing fast: only after several failures, and never for a form submission.
check( 'one failure still tries', false, $l::fail_fast( 'GET', 1 ) );
check( 'two failures still try', false, $l::fail_fast( 'GET', 2 ) );
check( 'three failures fail fast', true, $l::fail_fast( 'GET', 3 ) );
check( 'head fails fast too', true, $l::fail_fast( 'HEAD', 5 ) );
check( 'a form submission always tries', false, $l::fail_fast( 'POST', 10 ) );

// sync(): an outage keeps what was stored; PingAura turning pages off is obeyed.
$GLOBALS['pa_options'][ $l::OPTION ] = $valid;
$GLOBALS['pa_response']              = new WP_Error( 'http_request_failed' );
check( 'outage returns the error', true, is_wp_error( $l::sync() ) );
check( 'outage keeps serving', 'brand.com', $l::config()['hostname'] );

$GLOBALS['pa_response'] = new WP_Error( 'pingaura_ai_signature' );
$l::sync();
check( 'unverified answer keeps serving', 'brand.com', $l::config()['hostname'] );

$GLOBALS['pa_response'] = new WP_Error( 'pingaura_ai_http_401' );
check( 'disconnected in PingAura returns the error', true, is_wp_error( $l::sync() ) );
check( 'disconnected in PingAura stops serving', null, $l::config() );

$GLOBALS['pa_options'][ $l::OPTION ] = $valid;
$GLOBALS['pa_response']              = array( 'enabled' => false );
check( 'signed off is obeyed', true, $l::sync() );
check( 'off means not serving', null, $l::config() );

$GLOBALS['pa_response'] = array_merge( $valid, array( 'origin' => 'https://evil.example.com' ) );
check( 'unusable answer is refused', true, is_wp_error( $l::sync() ) );
check( 'unusable answer turns pages off', null, $l::config() );

// Visitor IP behind Cloudflare: CF-Connecting-IP only when the request came from Cloudflare.
$t = 'PingAura_Telemetry_Tracker';
check( 'cloudflare v4 edge', true, $t::in_ranges( '172.70.1.2', $t::CLOUDFLARE_RANGES ) );
check( 'cloudflare v6 edge', true, $t::in_ranges( '2a06:98c0:3600::103', $t::CLOUDFLARE_RANGES ) );
check( 'range edge, odd mask', true, $t::in_ranges( '131.0.75.255', $t::CLOUDFLARE_RANGES ) );
check( 'just outside a range', false, $t::in_ranges( '131.0.76.0', $t::CLOUDFLARE_RANGES ) );
check( 'not cloudflare', false, $t::in_ranges( '203.0.113.7', $t::CLOUDFLARE_RANGES ) );
check( 'not an ip', false, $t::in_ranges( 'brand.com', $t::CLOUDFLARE_RANGES ) );

$_SERVER = array(
	'REMOTE_ADDR'           => '172.70.1.2',
	'HTTP_CF_CONNECTING_IP' => '198.51.100.23',
);
check( 'behind cloudflare, the visitor', '198.51.100.23', $t::client_ip() );

$_SERVER = array(
	'REMOTE_ADDR'           => '203.0.113.7',
	'HTTP_CF_CONNECTING_IP' => '198.51.100.23',
);
check( 'not from cloudflare, the header is ignored', '203.0.113.7', $t::client_ip() );

$_SERVER = array(
	'REMOTE_ADDR'           => '10.0.0.2',
	'HTTP_X_FORWARDED_FOR'  => '6.6.6.6, 172.70.1.2',
	'HTTP_CF_CONNECTING_IP' => '198.51.100.23',
);
check( 'cloudflare behind a local proxy, the visitor', '198.51.100.23', $t::client_ip() );

$_SERVER = array(
	'REMOTE_ADDR'           => '172.70.1.2',
	'HTTP_CF_CONNECTING_IP' => '10.1.1.1',
);
check( 'a private CF-Connecting-IP is not used', '172.70.1.2', $t::client_ip() );
$_SERVER = array();

if ( $failures ) {
	fwrite( STDERR, "$failures of $count checks failed.\n" );
	exit( 1 );
}
echo "All $count checks passed.\n";
