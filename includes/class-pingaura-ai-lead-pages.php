<?php
/**
 * Serving AuraLeads lead pages under a path on the site.
 *
 * @package PingAura_Telemetry
 */

defined( 'ABSPATH' ) || exit;

/**
 * Forwards requests under the AuraLeads path, for example /resources, to the
 * PingAura pages service and sends its answer back.
 *
 * PingAura says whether to serve lead pages, and where, in a signed response.
 * The plugin asks right after connecting, once an hour, and when an
 * administrator clicks Sync, and keeps the answer in an option.
 *
 * shortcut: no response cache, every lead page request goes to the pages service; add a transient cache keyed by
 * URI, honouring the service's Cache-Control, if lead page traffic starts to load PHP workers.
 */
final class PingAura_AI_Lead_Pages {

	const OPTION = 'pingaura_ai_lead_pages';

	const CRON_HOOK = 'pingaura_ai_sync_lead_pages';

	// Short: every lead page view is several PHP requests (page, pictures, fonts, beacon), each holding a worker while it waits.
	const TIMEOUT_SECONDS = 5;

	// A form submission gets longer: timing out after the lead was saved would invite a duplicate.
	const POST_TIMEOUT_SECONDS = 10;

	// After this many failed requests in a row, lead pages answer 503 at once for DOWN_SECONDS instead of each holding a PHP worker for the timeout.
	const DOWN_AFTER_FAILURES = 3;

	const DOWN_SECONDS = 30;

	// Counts failed requests in a row.
	const DOWN_TRANSIENT = 'pingaura_ai_lead_pages_failures';

	const MAX_BODY_BYTES = 65536;

	const METHODS = array( 'GET', 'HEAD', 'POST' );

	/**
	 * Visitor request headers passed on, with their $_SERVER keys. User-Agent
	 * goes through the user-agent argument, and Content-Type only with a POST.
	 */
	const REQUEST_HEADERS = array(
		'Accept'          => 'HTTP_ACCEPT',
		'Accept-Language' => 'HTTP_ACCEPT_LANGUAGE',
		'Referer'         => 'HTTP_REFERER',
	);

	/**
	 * Response headers sent back to the visitor. Others, such as Set-Cookie, are dropped.
	 */
	const RESPONSE_HEADERS = array( 'content-type', 'cache-control', 'content-security-policy', 'location', 'x-pa-route' );

	/**
	 * Registers hooks.
	 */
	public static function init() {
		// parse_request comes before WordPress sends its headers, queries posts and redirects canonical URLs; template_redirect comes after all three.
		add_action( 'parse_request', array( __CLASS__, 'serve' ), 0 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'sync' ), 10, 0 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_schedule' ) );
		// Sites updated from an earlier version never ran on_connected(); the daily page sync they already run schedules this one.
		add_action( PingAura_AI_Pages::CRON_HOOK, array( __CLASS__, 'maybe_schedule' ) );
	}

	/**
	 * Fetches the config right after a connect, and schedules the hourly sync.
	 */
	public static function on_connected() {
		self::sync();
		self::maybe_schedule();
	}

	/**
	 * Schedules the hourly sync while connected, for example for sites that
	 * connected before this sync existed.
	 */
	public static function maybe_schedule() {
		// Without a stored value, every page view of a site that never connected would look for one.
		if ( false === get_option( self::OPTION ) ) {
			self::save( null );
		}
		if ( false !== wp_next_scheduled( self::CRON_HOOK ) || ! PingAura_AI_Api::is_connected() ) {
			return;
		}
		wp_schedule_event( time(), 'hourly', self::CRON_HOOK );
	}

	/**
	 * Stops syncing and stops serving. Used on disconnect.
	 */
	public static function forget() {
		wp_unschedule_hook( self::CRON_HOOK );
		self::save( null );
	}

	/**
	 * Fetches the config from PingAura and stores it. A failed or unverified
	 * request keeps the stored config, so a short outage does not take the
	 * pages down. A 401 is not an outage: PingAura no longer accepts this site,
	 * for example because it was disconnected there, so lead pages stop.
	 *
	 * @return true|WP_Error
	 */
	public static function sync() {
		if ( ! PingAura_AI_Api::is_connected() ) {
			self::forget();
			return true;
		}

		$data = PingAura_AI_Api::lead_pages();
		if ( is_wp_error( $data ) ) {
			if ( 'pingaura_ai_http_401' === $data->get_error_code() ) {
				self::save( null );
			}
			return $data;
		}

		$config = self::validate_config( $data );
		self::save( $config );
		if ( null === $config && ! empty( $data['enabled'] ) ) {
			return new WP_Error( 'pingaura_ai_bad_response', __( 'PingAura sent lead page settings this plugin cannot use, so lead pages are off.', 'pingaura-telemetry' ) );
		}

		return true;
	}

	/**
	 * The stored config, or null when lead pages are off.
	 *
	 * @return array{enabled: true, hostname: string, path_prefix: string, origin: string, edge_key: string}|null
	 */
	public static function config() {
		return self::validate_config( get_option( self::OPTION ) );
	}

	/**
	 * Checks a config from PingAura or the option. The origin must be an https
	 * address on pingaura.ai, the prefix one to three lowercase segments, as
	 * PingAura allows, or a Shopify-style /a, /apps, /community or /tools path,
	 * and the edge key 64 hex characters.
	 *
	 * @param mixed $data Decoded response or stored option.
	 * @return array{enabled: true, hostname: string, path_prefix: string, origin: string, edge_key: string}|null Null unless enabled and valid.
	 */
	public static function validate_config( $data ) {
		if ( ! is_array( $data ) || ! isset( $data['enabled'] ) || true !== $data['enabled'] ) {
			return null;
		}

		$config = array( 'enabled' => true );
		foreach ( array( 'hostname', 'path_prefix', 'origin', 'edge_key' ) as $key ) {
			if ( ! isset( $data[ $key ] ) || ! is_string( $data[ $key ] ) ) {
				return null;
			}
			$config[ $key ] = $data[ $key ];
		}
		$config['hostname'] = strtolower( $config['hostname'] );

		// \z, not $, so a trailing newline cannot slip into a header.
		$valid = strlen( $config['hostname'] ) <= 253
			&& 1 === preg_match( '/^[a-z0-9-]+(\.[a-z0-9-]+)+\z/', $config['hostname'] )
			&& 1 === preg_match( '#^https://([a-z0-9-]+\.)*pingaura\.ai\z#', $config['origin'] )
			&& 1 === preg_match( '#^/([a-z0-9]+(-[a-z0-9]+)*(/[a-z0-9]+(-[a-z0-9]+)*){0,2}|(a|apps|community|tools)/[a-z0-9][a-z0-9_-]{0,29})\z#', $config['path_prefix'] )
			&& 1 === preg_match( '/^[0-9a-f]{64}\z/i', $config['edge_key'] );

		return $valid ? $config : null;
	}

	/**
	 * Whether a request URI is under the prefix: its path, without the query,
	 * is the prefix or starts with the prefix and a slash. A URI with anything
	 * but printable ASCII never matches, because it is forwarded unchanged, and
	 * neither does one with dot segments, which would lead out of the prefix.
	 *
	 * @param string $uri    Request URI.
	 * @param string $prefix Path prefix, such as /resources.
	 * @return bool
	 */
	public static function matches_path( $uri, $prefix ) {
		if ( '' === $prefix || ! is_string( $uri ) || 1 !== preg_match( '/^[\x21-\x7e]+\z/', $uri ) ) {
			return false;
		}
		$path = explode( '?', $uri, 2 )[0];
		if ( 1 === preg_match( '#/(\.|%2e){1,2}(/|\z)#i', $path ) ) {
			return false;
		}
		return $path === $prefix || 0 === strpos( $path, $prefix . '/' );
	}

	/**
	 * The response headers to send back, by lower-case name, each with its values.
	 *
	 * @param iterable $headers Response headers, a value or a list of values per name.
	 * @return array<string, string[]>
	 */
	public static function filter_response_headers( $headers ) {
		$kept = array();
		foreach ( $headers as $name => $values ) {
			$name = strtolower( (string) $name );
			if ( in_array( $name, self::RESPONSE_HEADERS, true ) ) {
				$kept[ $name ] = array_map( 'strval', array_values( (array) $values ) );
			}
		}
		return $kept;
	}

	/**
	 * Proxies the request when lead pages are on and it is under the prefix.
	 *
	 * @param WP $wp Current request.
	 */
	public static function serve( $wp ) {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ! empty( $wp->query_vars['rest_route'] ) || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		$config = self::config();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Forwarded unchanged; matches_path() admits only printable ASCII under the prefix.
		$uri = wp_unslash( $_SERVER['REQUEST_URI'] );
		if ( null === $config || ! self::matches_path( $uri, $config['path_prefix'] ) ) {
			return;
		}

		// A staging or local copy of the site carries the same option and edge key; serving there would send its test leads to the live inbox.
		if ( PingAura_Telemetry_Settings::site_domain() !== PingAura_Telemetry_Settings::normalize_domain( $config['hostname'] ) ) {
			return;
		}

		// A sync still running during a disconnect can store the settings again, with no later sync to clear them.
		if ( ! PingAura_AI_Api::is_connected() ) {
			return;
		}

		self::proxy( $config, $uri );
	}

	/**
	 * Forwards the request to the pages service, relays its answer and exits.
	 *
	 * @param array  $config Validated config.
	 * @param string $uri    Request URI: path and query, unchanged.
	 */
	private static function proxy( array $config, $uri ) {
		// Page cache plugins would store the relayed page without the service's headers.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by page cache plugins.
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( ! in_array( $method, self::METHODS, true ) ) {
			header( 'Allow: ' . implode( ', ', self::METHODS ) );
			self::send_plain( 405, 'Method not allowed' );
		}

		$failures = (int) get_transient( self::DOWN_TRANSIENT );
		if ( self::fail_fast( $method, $failures ) ) {
			header( 'Retry-After: ' . self::DOWN_SECONDS );
			self::send_plain( 503, 'Temporarily unavailable' );
		}

		// The pages service rate-limits by X-PA-Client-IP. client_ip() is REMOTE_ADDR, or behind a local proxy the address that proxy added, never an entry the visitor wrote.
		$headers = array(
			'X-PA-Tenant'        => $config['hostname'],
			'X-PA-Origin-Secret' => $config['edge_key'],
		);
		$ip      = PingAura_Telemetry_Tracker::client_ip();
		if ( null !== $ip ) {
			$headers['X-PA-Client-IP'] = $ip;
		}
		$pass = self::REQUEST_HEADERS;
		if ( 'POST' === $method ) {
			$pass['Content-Type'] = 'CONTENT_TYPE';
		}
		foreach ( $pass as $name => $key ) {
			$value = self::server_header( $key );
			if ( '' !== $value ) {
				$headers[ $name ] = $value;
			}
		}

		$args = array(
			'method'      => $method,
			'timeout'     => 'POST' === $method ? self::POST_TIMEOUT_SECONDS : self::TIMEOUT_SECONDS,
			'redirection' => 0,
			'sslverify'   => true,
			'user-agent'  => self::server_header( 'HTTP_USER_AGENT' ),
			'headers'     => $headers,
		);
		if ( 'POST' === $method ) {
			$body = file_get_contents( 'php://input', false, null, 0, self::MAX_BODY_BYTES + 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the raw request body.
			if ( is_string( $body ) && strlen( $body ) > self::MAX_BODY_BYTES ) {
				self::send_plain( 413, 'Request too large' );
			}
			$args['body'] = is_string( $body ) ? $body : '';
		}

		$response = wp_remote_request( $config['origin'] . $uri, $args );
		self::count_result( is_wp_error( $response ), $failures );
		if ( is_wp_error( $response ) ) {
			self::send_plain( 502, 'Bad gateway' );
		}

		$status = self::relay_status( (int) wp_remote_retrieve_response_code( $response ) );
		if ( 502 === $status ) {
			self::send_plain( 502, 'Bad gateway' );
		}

		// The status goes first: PHP turns a Location header into a 302 unless a 3xx is already set.
		status_header( $status );
		$headers = self::filter_response_headers( wp_remote_retrieve_headers( $response ) );
		foreach ( $headers as $name => $values ) {
			foreach ( $values as $index => $value ) {
				header( $name . ': ' . $value, 0 === $index );
			}
		}
		$body = wp_remote_retrieve_body( $response );
		if ( isset( $headers['content-type'][0] ) && false !== stripos( $headers['content-type'][0], 'text/html' ) ) {
			$body = self::sanitise_html( $body );
		}
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The pages service's page, relayed with its own content type and CSP.
		exit;
	}

	/**
	 * Adds a failure to the count, or starts it again after an answer.
	 *
	 * @param bool $failed   Whether the request got no answer.
	 * @param int  $failures Failed requests in a row before this one.
	 */
	public static function count_result( $failed, $failures ) {
		if ( $failed ) {
			set_transient( self::DOWN_TRANSIENT, $failures + 1, self::DOWN_SECONDS );
		} elseif ( $failures > 0 ) {
			delete_transient( self::DOWN_TRANSIENT );
		}
	}

	/**
	 * Whether to answer 503 at once: only after several failures in a row, and
	 * never for a form submission, which always gets a real attempt.
	 *
	 * @param string $method   Request method.
	 * @param int    $failures Failed requests in a row.
	 * @return bool
	 */
	public static function fail_fast( $method, $failures ) {
		return 'POST' !== $method && $failures >= self::DOWN_AFTER_FAILURES;
	}

	/**
	 * The status to send for the pages service's answer. WordPress's
	 * status_header() sends nothing for a code it has no text for, such as
	 * Cloudflare's 52x, which would leave PHP's default 200 on an error page.
	 *
	 * @param int $status Upstream status.
	 * @return int
	 */
	public static function relay_status( $status ) {
		return $status < 100 || $status > 599 || '' === get_status_header_desc( $status ) ? 502 : $status;
	}

	/**
	 * Removes what a CDN can inject into the pages service's HTML, such as a
	 * hidden link or a bot-detection script. The only scripts on a lead page
	 * are its JSON-LD and its own beacon (data-pa).
	 *
	 * @param string $html Page HTML.
	 * @return string
	 */
	public static function sanitise_html( $html ) {
		$original = $html;
		$html     = preg_replace_callback(
			'#<script\b([^>]*)>.*?</script\s*>#is',
			static function ( $script ) {
				$keep = 1 === preg_match( '#\btype\s*=\s*["\']?application/ld\+json#i', $script[1] ) || 1 === preg_match( '#\bdata-pa\b#i', $script[1] );
				return $keep ? $script[0] : '';
			},
			$html
		);

		$html = is_string( $html ) ? preg_replace( '#<a\b[^>]*\bhref\s*=\s*["\']?[^"\'>\s]*/cdn-cgi/[^>]*>.*?</a\s*>#is', '', $html ) : null;
		// A regex failure (backtrack limit) serves the page as it came rather than an empty one.
		return is_string( $html ) ? $html : $original;
	}

	/**
	 * A visitor request header, or an empty string when it is missing or holds
	 * anything but printable ASCII.
	 *
	 * @param string $key $_SERVER key.
	 * @return string
	 */
	private static function server_header( $key ) {
		if ( ! isset( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Passed on unchanged as a header; only printable ASCII is kept.
		$value = wp_unslash( $_SERVER[ $key ] );
		return 1 === preg_match( '/^[\x20-\x7e]*\z/', $value ) ? $value : '';
	}

	/**
	 * Sends a short plain-text answer and exits.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $message Body.
	 */
	private static function send_plain( $status, $message ) {
		status_header( $status );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		echo esc_html( $message );
		exit;
	}

	/**
	 * Stores a config, or that lead pages are off. Autoloaded, because serve()
	 * reads it on every page view.
	 *
	 * @param array|null $config Validated config, or null for off.
	 */
	private static function save( $config ) {
		update_option( self::OPTION, null === $config ? array( 'enabled' => false ) : $config, true );
	}
}
