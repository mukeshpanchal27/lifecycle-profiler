<?php
/**
 * Custom spans recorded through the timing API.
 *
 * @package LifecycleProfiler
 */

namespace LifecycleProfiler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns the start times of open spans by reference.
 *
 * @return array<string, float[]> Start times, by span name. Nested spans with the same name stack up.
 */
function &span_starts(): array {
	static $starts = array();

	return $starts;
}

/**
 * Checks whether the current request is being profiled.
 *
 * The mu-plugin loader defines the constant during a session. This check is
 * cheap, so the timing API can call it every time.
 *
 * @return bool True during a session.
 */
function is_profiling(): bool {
	return defined( 'LIFECYCLE_PROFILER_PROFILING' ) && LIFECYCLE_PROFILER_PROFILING && ! is_profiling_stopped();
}

/**
 * Returns whether profiling was stopped during the request.
 *
 * @param bool $stop True to mark profiling as stopped.
 * @return bool True if profiling was stopped.
 */
function is_profiling_stopped( bool $stop = false ): bool {
	static $stopped = false;

	if ( $stop ) {
		$stopped = true;
	}

	return $stopped;
}

/**
 * Stops profiling for the rest of the request.
 *
 * The timers started before WordPress knew the user. When init shows that the
 * user may not be profiled, the timers remove their hooks, so the rest of the
 * request runs at almost full speed.
 */
function stop_profiling(): void {
	if ( ! is_profiling() ) {
		return;
	}

	is_profiling_stopped( true );

	/**
	 * Fires when profiling stops during a request. The timers remove their hooks.
	 */
	do_action( 'lifecycle_profiler_stop' );
}

/**
 * Starts a span.
 *
 * @param string $name Span name.
 */
function start_span( string $name ): void {
	$starts = &span_starts();

	$starts[ $name ][] = Clock::now();
}

/**
 * Stops the most recent open span with this name and adds it to the report.
 *
 * Spans with the same name add up into one report entry.
 *
 * @param string $name Span name.
 * @return float|null Duration of this span in milliseconds, or null if no span with this name is open.
 */
function stop_span( string $name ): ?float {
	$starts = &span_starts();

	if ( empty( $starts[ $name ] ) ) {
		return null;
	}

	$start    = array_pop( $starts[ $name ] );
	$duration = seconds_to_ms( Clock::now() - $start );

	$entry = get_report()['spans'][ $name ] ?? array(
		'start'      => ms_since_request_start( $start ),
		'calls'      => 0,
		'total_time' => 0.0,
	);

	++$entry['calls'];
	$entry['total_time'] = round( $entry['total_time'] + $duration, 3 );

	add_report_entry( 'spans', $name, $entry );

	return $duration;
}
