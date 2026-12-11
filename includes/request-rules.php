<?php
/**
 * Decides which requests by an administrator are profiled.
 *
 * Runs from the mu-plugin loader, before regular plugins load. Requests that
 * would not save a report are not profiled at all, so they do not pay for
 * the timers.
 *
 * @package LifecycleProfiler
 */

namespace LifecycleProfiler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * File extensions of static files. When WordPress handles such a request, the
 * file is usually missing and WordPress serves a 404 page. Those requests
 * would fill the report list.
 */
const STATIC_FILE_EXTENSIONS = array( 'avif', 'css', 'eot', 'gif', 'ico', 'jpeg', 'jpg', 'js', 'map', 'mp3', 'mp4', 'otf', 'pdf', 'png', 'svg', 'ttf', 'txt', 'webm', 'webp', 'woff', 'woff2' );

/**
 * Checks whether wp-admin requests are profiled.
 *
 * They are not by default, so working in wp-admin stays at full speed and
 * does not push front-end reports out of the report list. Define
 * LIFECYCLE_PROFILER_PROFILE_ADMIN as true in wp-config.php to profile them.
 * A filter cannot do this, because the decision is made before plugins load.
 *
 * @return bool True if wp-admin requests are profiled.
 */
function is_admin_profiling_enabled(): bool {
	return defined( 'LIFECYCLE_PROFILER_PROFILE_ADMIN' ) && LIFECYCLE_PROFILER_PROFILE_ADMIN;
}

/**
 * Checks whether the current request is one that the profiler times.
 *
 * AJAX, cron, REST and XML-RPC requests, static files and, by default,
 * wp-admin are skipped.
 *
 * @return bool True if the request can be profiled.
 */
function is_profilable_request(): bool {
	if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
		return false;
	}

	if ( is_admin() && ! is_admin_profiling_enabled() ) {
		return false;
	}

	$uri    = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared with fixed strings.
	$script = isset( $_SERVER['SCRIPT_NAME'] ) && is_string( $_SERVER['SCRIPT_NAME'] ) ? wp_unslash( $_SERVER['SCRIPT_NAME'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared with fixed strings.

	return is_profilable_url( $uri, $script, (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), rest_get_url_prefix() );
}

/**
 * Checks whether a request URL is one that the profiler times.
 *
 * @param string $uri         Request URI, with the query string.
 * @param string $script      Path of the PHP file that handles the request.
 * @param string $home_path   Path of the home URL, such as "/" or "/blog/".
 * @param string $rest_prefix REST API URL prefix, such as "wp-json".
 * @return bool False for REST requests, static files and export downloads.
 */
function is_profilable_url( string $uri, string $script, string $home_path, string $rest_prefix ): bool {
	$path  = (string) wp_parse_url( $uri, PHP_URL_PATH );
	$query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
	$args  = array();
	wp_parse_str( $query, $args );

	// REST requests: pretty URLs and the rest_route query argument.
	$rest_base = trailingslashit( $home_path ) . trim( $rest_prefix, '/' ) . '/';
	if ( isset( $args['rest_route'] ) || 0 === strpos( trailingslashit( $path ), $rest_base ) ) {
		return false;
	}

	$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
	if ( in_array( $extension, STATIC_FILE_EXTENSIONS, true ) ) {
		return false;
	}

	// Tools > Export streams the whole file. Buffering it could run out of memory.
	if ( 'export.php' === basename( $script ) && isset( $args['download'] ) ) {
		return false;
	}

	return true;
}
