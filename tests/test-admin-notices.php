<?php
/**
 * Tests for the notices on the PingAura AI pages. Run with: php tests/test-admin-notices.php
 *
 * @package PingAura_Telemetry
 */

define( 'ABSPATH', __DIR__ . '/' );

// Just enough WordPress for the pages to print outside it.
$GLOBALS['pa_transients'] = array();
$GLOBALS['pa_answer']     = null;

/** Minimal WP_Error. */
class WP_Error {
	/**
	 * Error code.
	 *
	 * @var string
	 */
	private $code;

	/**
	 * Error message.
	 *
	 * @var string
	 */
	private $message;

	/**
	 * Constructor.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 */
	public function __construct( $code, $message ) {
		$this->code    = $code;
		$this->message = $message;
	}

	/**
	 * Error code.
	 *
	 * @return string
	 */
	public function get_error_code() {
		return $this->code;
	}

	/**
	 * Error message.
	 *
	 * @return string
	 */
	public function get_error_message() {
		return $this->message;
	}
}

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
	 * The connected site.
	 *
	 * @return array
	 */
	public static function site() {
		return array( 'domain' => 'example.com' );
	}

	/**
	 * The panel address.
	 *
	 * @return string|WP_Error
	 */
	public static function panel_session() {
		return $GLOBALS['pa_answer'];
	}

	/**
	 * The fixes.
	 *
	 * @return array|WP_Error
	 */
	public static function fixes() {
		return $GLOBALS['pa_answer'];
	}
}

/** No pages sent yet. */
final class PingAura_AI_Pages {
	/** Stub. */
	public static function last_sent() {
		return null;
	}
}

/** Not serving lead pages. */
final class PingAura_AI_Lead_Pages {
	/** Stub. */
	public static function config() {
		return null;
	}
}

/** No fixes applied. */
final class PingAura_AI_Fixes {
	/** Stub. */
	public static function applied() {
		return array();
	}
}

// phpcs:disable -- One-line WordPress stubs.
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function current_user_can() { return true; }
function get_current_user_id() { return 1; }
function get_user_locale() { return 'en_US'; }
function get_transient( $key ) { return isset( $GLOBALS['pa_transients'][ $key ] ) ? $GLOBALS['pa_transients'][ $key ] : false; }
function delete_transient( $key ) { unset( $GLOBALS['pa_transients'][ $key ] ); }
function admin_url( $path = '' ) { return 'https://example.com/wp-admin/' . $path; }
function add_query_arg( $key, $value, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . $value; }
function wp_nonce_field() {}
function __( $text ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_attr( $text ) { return htmlspecialchars( $text, ENT_QUOTES ); }
function esc_url( $text ) { return $text; }
function esc_html__( $text ) { return esc_html( $text ); }
function esc_html_e( $text ) { echo esc_html( $text ); }
function esc_attr_e( $text ) { echo esc_attr( $text ); }
// phpcs:enable

require dirname( __DIR__ ) . '/includes/class-pingaura-ai-admin.php';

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

/**
 * Prints a page after an action left a one-time notice.
 *
 * @param string $page   render_panel or render_fixes.
 * @param mixed  $answer What PingAura answers.
 * @param string $notice The one-time notice.
 * @return string
 */
function page( $page, $answer, $notice ) {
	$GLOBALS['pa_answer']     = $answer;
	$GLOBALS['pa_transients'] = array(
		PingAura_AI_Admin::NOTICE_TRANSIENT . '_1' => array(
			'message' => $notice,
			'type'    => 'error',
		),
	);
	ob_start();
	PingAura_AI_Admin::$page();
	return ob_get_clean();
}

$refused = new WP_Error( 'pingaura_ai_http_401', 'PingAura no longer accepts this connection.' );
$down    = new WP_Error( 'pingaura_ai_connection', 'Could not reach PingAura.' );

// Disconnected in PingAura, then Sync clicked: both the sync and the panel answer 401.
$html = page( 'render_panel', $refused, $refused->get_error_message() );
check( 'a refused connection is said once', 1, substr_count( $html, $refused->get_error_message() ) );
check( 'a refused connection is not called connected', false, strpos( $html, 'Connected as' ) );
check( 'Disconnect stays, as the message asks for it', 1, substr_count( $html, 'value="pingaura_ai_disconnect"' ) );
check( 'the one-time notice is used up', array(), $GLOBALS['pa_transients'] );

$html = page( 'render_fixes', $refused, $refused->get_error_message() );
check( 'a refused connection is said once on Fixes', 1, substr_count( $html, $refused->get_error_message() ) );

// Different messages both matter.
$html = page( 'render_panel', $down, 'Another notice.' );
check( 'another notice still shows', 1, substr_count( $html, 'Another notice.' ) );
check( 'the panel error still shows', 1, substr_count( $html, $down->get_error_message() ) );
check( 'an outage is not a disconnect', 1, substr_count( $html, 'Connected as' ) );

$html = page( 'render_panel', 'https://www.pingaura.ai/panel', 'AuraLeads synced.' );
check( 'a working panel shows the notice', 1, substr_count( $html, 'AuraLeads synced.' ) );
check( 'a working panel says connected', 1, substr_count( $html, 'Connected as' ) );
check( 'a working panel loads', 1, substr_count( $html, '<iframe' ) );

if ( $failures ) {
	fwrite( STDERR, "$failures of $count checks failed.\n" );
	exit( 1 );
}
echo "All $count checks passed.\n";
