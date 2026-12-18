<?php
/**
 * Tests for saving reports.
 *
 * @package LifecycleProfiler
 */

namespace LifecycleProfiler\Tests;

use WP_UnitTestCase;

use function LifecycleProfiler\add_saved_report;
use function LifecycleProfiler\get_report_index;
use function LifecycleProfiler\get_total_time;
use function LifecycleProfiler\render_report_list;
use function LifecycleProfiler\update_report_label;

/**
 * Tests for includes/storage.php.
 *
 * @covers ::LifecycleProfiler\get_total_time
 * @covers ::LifecycleProfiler\delete_old_reports
 * @covers ::LifecycleProfiler\render_report_list
 */
class Test_Storage extends WP_UnitTestCase {

	/**
	 * Loads the files. Only the mu-plugin loader loads them outside tests.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		require_once dirname( __DIR__, 3 ) . '/includes/class-clock.php';
		require_once dirname( __DIR__, 3 ) . '/includes/report.php';
		require_once dirname( __DIR__, 3 ) . '/includes/storage.php';
	}

	/**
	 * The total ends where the shutdown phase ends, so the phases add up to it.
	 */
	public function test_total_ends_with_shutdown_phase() {
		$report = array(
			'phases' => array(
				'bootstrap' => array(
					'start'    => 0.0,
					'duration' => 10.5,
				),
				'shutdown'  => array(
					'start'    => 40.25,
					'duration' => 2.125,
				),
			),
		);

		$this->assertSame( 42.375, get_total_time( $report, 50.0 ) );
	}

	/**
	 * Without a shutdown phase, the total is the time given.
	 */
	public function test_total_without_shutdown_phase() {
		$this->assertSame( 50.0, get_total_time( array( 'phases' => array() ), 50.0 ) );
		$this->assertSame( 50.0, get_total_time( array(), 50.0 ) );
	}

	/**
	 * Reports with a label are never deleted to stay within the limit, and do not count.
	 */
	public function test_labelled_reports_are_kept() {
		add_filter(
			'lifecycle_profiler_max_reports',
			static function () {
				return 3;
			}
		);

		$time     = microtime( true );
		$baseline = add_saved_report( array( 'meta' => array( 'url' => '/baseline/' ) ), $time );
		update_report_label( $baseline, 'Baseline' );

		$ids = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$ids[] = add_saved_report( array( 'meta' => array( 'url' => '/page-' . $i . '/' ) ), $time + $i );
		}

		$index = get_report_index();

		$this->assertArrayHasKey( $baseline, $index, 'The labelled report stays.' );
		$this->assertCount( 4, $index, 'Three reports without a label, plus the labelled one.' );
		$this->assertSame( array_reverse( array_slice( $ids, 2 ) ), array_values( array_diff( array_map( 'strval', array_keys( $index ) ), array( $baseline ) ) ), 'The newest three reports without a label stay.' );
	}

	/**
	 * A report ID with only digits becomes an integer array key, and the list still marks it.
	 */
	public function test_report_list_marks_report_with_digit_id() {
		$id    = '470089958836';
		$index = array(
			$id => array(
				'url'  => '/',
				'time' => time(),
			),
		);

		$this->assertIsInt( array_key_first( $index ), 'PHP stores the ID as an integer key.' );

		ob_start();
		render_report_list( $index, $id );
		$html = ob_get_clean();

		$this->assertStringContainsString( '<strong>Showing</strong>', $html );
	}
}
