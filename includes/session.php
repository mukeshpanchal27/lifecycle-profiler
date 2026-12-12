<?php
/**
 * Profiling sessions.
 *
 * While the plugin is active, every request by an administrator is profiled.
 * The profiler must decide before regular plugins load, when WordPress cannot
 * check the login yet. So the plugin sets its own signed cookie when an
 * administrator logs in, and removes it on logout. The cookie holds a user
 * ID, an expiry time and an HMAC signature.
 *
 * Until init, the check only verifies the signature and the expiry. After
 * init, it also checks that the current user matches the cookie and still
 * has the capability.
 *
 * @package LifecycleProfiler
 */

namespace LifecycleProfiler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Name of the session cookie. On multisite, get_session_cookie_name() adds the site ID.
 */
const SESSION_COOKIE = 'lifecycle_profiler_session';

/**
 * Option that stores the secret key for signing session cookies.
 */
const SESSION_SECRET_OPTION = 'lifecycle_profiler_session_secret';

/**
 * Capability a user needs to be profiled.
 */
const SESSION_CAPABILITY = 'manage_options';

/**
 * How long a session lasts when the login cookie gives no expiry, in seconds.
 */
const SESSION_FALLBACK_LENGTH = 2 * DAY_IN_SECONDS;

/**
 * Returns the secret key for signing session cookies.
 *
 * Creates the key on first use.
 *
 * @return string Secret key.
 */
function get_session_secret(): string {
	$secret = get_option( SESSION_SECRET_OPTION );

	if ( ! is_string( $secret ) || '' === $secret ) {
		$secret = bin2hex( random_bytes( 32 ) );
		update_option( SESSION_SECRET_OPTION, $secret, true );
	}

	return $secret;
}

/**
 * Creates a signed session token.
 *
 * @param int $user_id User ID.
 * @param int $expires Unix time when the session ends.
 * @return string Token in the form "user_id|expires|signature".
 */
function create_session_token( int $user_id, int $expires ): string {
	$data = $user_id . '|' . $expires;

	return $data . '|' . hash_hmac( 'sha256', $data, get_session_secret() );
}

/**
 * Reads and verifies a session token.
 *
 * @param string $token Token from the session cookie.
 * @return int|null User ID if the token is valid and not expired, otherwise null.
 */
function parse_session_token( string $token ): ?int {
	$parts = explode( '|', $token );

	if ( 3 !== count( $parts ) ) {
		return null;
	}

	list( $user_id, $expires, $signature ) = $parts;

	if ( ! preg_match( '/^\d+$/', $user_id ) || ! preg_match( '/^\d+$/', $expires ) || (int) $expires < time() ) {
		return null;
	}

	$expected = hash_hmac( 'sha256', $user_id . '|' . $expires, get_session_secret() );

	if ( ! hash_equals( $expected, $signature ) ) {
		return null;
	}

	return (int) $user_id;
}

/**
 * Returns the name of the session cookie for the current site.
 *
 * On a multisite network, sites can share the cookie path and domain, but
 * each site signs its cookie with its own secret. The site ID in the name
 * keeps one site from replacing the cookie of another.
 *
 * @return string Cookie name.
 */
function get_session_cookie_name(): string {
	return is_multisite() ? SESSION_COOKIE . '_' . get_current_blog_id() : SESSION_COOKIE;
}

/**
 * Checks whether the request sent a session cookie, valid or not.
 *
 * @return bool True if the cookie is present.
 */
function has_session_cookie(): bool {
	return isset( $_COOKIE[ get_session_cookie_name() ] );
}

/**
 * Returns the user ID of the current session.
 *
 * @return int|null User ID if the request has a valid session cookie, otherwise null.
 */
function get_session_user_id(): ?int {
	$name = get_session_cookie_name();

	if ( ! isset( $_COOKIE[ $name ] ) || ! is_string( $_COOKIE[ $name ] ) ) {
		return null;
	}

	return parse_session_token( sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) );
}

/**
 * Checks whether the current request should be profiled.
 *
 * Before init, only the cookie is checked. From init on, the current user
 * must also match the cookie and have the session capability.
 *
 * @return bool True if the request has an active session.
 */
function is_session_active(): bool {
	$user_id = get_session_user_id();

	if ( null === $user_id ) {
		return false;
	}

	if ( did_action( 'init' ) ) {
		return get_current_user_id() === $user_id && current_user_can( SESSION_CAPABILITY );
	}

	return true;
}

/**
 * Checks whether the request has a session for a confirmed user.
 *
 * Code that sends or saves results calls this instead of is_session_active().
 * Before init, a session is only a valid cookie. A request that ends before
 * init never confirms the user, so it gets no results.
 *
 * @return bool True if init ran and the request has an active session.
 */
function is_session_confirmed(): bool {
	return did_action( 'init' ) && is_session_active();
}

/**
 * Starts a session for a user by setting the session cookie.
 *
 * @param int $user_id        User ID.
 * @param int $expiration     Unix time when the session ends.
 * @param int $cookie_expires Unix time when the browser drops the cookie, or 0 when the browser closes.
 * @return bool True if the cookie was set.
 */
function start_session( int $user_id, int $expiration, int $cookie_expires = 0 ): bool {
	if ( ! user_can( $user_id, SESSION_CAPABILITY ) || headers_sent() ) {
		return false;
	}

	$token = create_session_token( $user_id, $expiration );

	set_session_cookie( $token, $cookie_expires );
	$_COOKIE[ get_session_cookie_name() ] = $token;

	return true;
}

/**
 * Starts a session when an administrator logs in.
 *
 * The session ends when the login does, and the cookie lasts as long as the
 * login cookie.
 *
 * @param string $logged_in_cookie Login cookie value. Not used.
 * @param int    $cookie_expires   Unix time when the browser drops the login cookie, or 0.
 * @param int    $expiration       Unix time when the login ends.
 * @param int    $user_id          User ID.
 */
function start_session_on_login( $logged_in_cookie, $cookie_expires, $expiration, $user_id ): void {
	start_session( (int) $user_id, (int) $expiration, (int) $cookie_expires );
}
add_action( 'set_logged_in_cookie', __NAMESPACE__ . '\start_session_on_login', 10, 4 );

/**
 * Checks whether the current user needs a new session cookie.
 *
 * That is the case for an administrator who logged in before the plugin was
 * active, whose cookie expired, or who has the cookie of another user.
 *
 * @return bool True if the current user can be profiled but has no session for themselves.
 */
function needs_session_cookie(): bool {
	$user_id = get_current_user_id();

	return 0 !== $user_id && current_user_can( SESSION_CAPABILITY ) && get_session_user_id() !== $user_id;
}

/**
 * Removes a session cookie that is no longer valid, and stops the timers.
 *
 * Before init, the profiler checks only the signature and the expiry. So a
 * cookie can start the timers for a user who has since lost the capability,
 * logged out on another device, or whose login ended. From init on, such a
 * request gets no results. This function also removes the cookie and stops
 * the timers, so the next requests do not pay for profiling.
 */
function end_invalid_session(): void {
	if ( ! has_session_cookie() || is_session_active() ) {
		return;
	}

	end_session();
	stop_profiling();
}
add_action( 'init', __NAMESPACE__ . '\end_invalid_session', 1 );

/**
 * Where output started before a session cookie could be set.
 *
 * @var array{file: string, line: int}|null
 */
$GLOBALS['lifecycle_profiler_blocked_by_output'] = null;

/**
 * Starts a session for a logged-in administrator who has none.
 *
 * The current request is not profiled, because the timers start before
 * WordPress knows the user. Profiling starts with the next request.
 */
function maybe_start_session(): void {
	if ( ! needs_session_cookie() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
		return;
	}

	if ( headers_sent( $file, $line ) ) {
		$GLOBALS['lifecycle_profiler_blocked_by_output'] = array(
			'file' => (string) $file,
			'line' => (int) $line,
		);
		return;
	}

	$login      = wp_parse_auth_cookie( '', 'logged_in' );
	$expiration = is_array( $login ) && ! empty( $login['expiration'] ) ? (int) $login['expiration'] : time() + SESSION_FALLBACK_LENGTH;

	start_session( get_current_user_id(), $expiration );
}
add_action( 'init', __NAMESPACE__ . '\maybe_start_session' );
add_action( 'clear_auth_cookie', __NAMESPACE__ . '\end_session' );

/**
 * Tells the administrator why profiling cannot start.
 *
 * The cookie must be sent before any output. If a plugin or theme prints
 * something before init, for example a PHP notice, the cookie is never set.
 */
function render_blocked_session_notice(): void {
	$where = $GLOBALS['lifecycle_profiler_blocked_by_output'] ?? null;

	if ( ! is_array( $where ) || ! current_user_can( SESSION_CAPABILITY ) ) {
		return;
	}

	wp_admin_notice(
		sprintf(
			/* translators: 1: File path. 2: Line number. */
			esc_html__( 'Lifecycle Profiler cannot start profiling, because output started in %1$s on line %2$s before WordPress loaded the user. Remove that output, for example a PHP notice, and load a page again.', 'lifecycle-profiler' ),
			'<code>' . esc_html( str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $where['file'] ) ) ) . '</code>',
			esc_html( number_format_i18n( $where['line'] ) )
		),
		array( 'type' => 'warning' )
	);
}
add_action( 'admin_notices', __NAMESPACE__ . '\render_blocked_session_notice' );

/**
 * Ends the current session by removing the session cookie.
 */
function end_session(): void {
	if ( ! headers_sent() ) {
		set_session_cookie( '', time() - YEAR_IN_SECONDS );
	}

	unset( $_COOKIE[ get_session_cookie_name() ] );
}

/**
 * Sends the session cookie.
 *
 * Like the WordPress login cookie, it is sent for the home path and for the
 * path WordPress runs in, when they differ. It is secure only when the home
 * URL uses HTTPS, so a site with an HTTPS admin and an HTTP front end still
 * gets the cookie on front-end pages.
 *
 * @param string $value   Cookie value.
 * @param int    $expires Unix time when the cookie expires.
 */
function set_session_cookie( string $value, int $expires ): void {
	$secure = is_ssl() && 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );

	foreach ( array_unique( array( COOKIEPATH, SITECOOKIEPATH ) ) as $path ) {
		setcookie(
			get_session_cookie_name(),
			$value,
			array(
				'expires'  => $expires,
				'path'     => $path,
				'domain'   => COOKIE_DOMAIN,
				'secure'   => $secure,
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}
}
