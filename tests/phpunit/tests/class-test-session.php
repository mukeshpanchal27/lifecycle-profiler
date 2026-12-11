<?php
/**
 * Tests for profiling sessions.
 *
 * @package LifecycleProfiler
 */

namespace LifecycleProfiler\Tests;

use WP_UnitTestCase;

use function LifecycleProfiler\create_session_token;
use function LifecycleProfiler\get_session_user_id;
use function LifecycleProfiler\is_session_active;
use function LifecycleProfiler\is_session_confirmed;
use function LifecycleProfiler\needs_session_cookie;
use function LifecycleProfiler\get_session_cookie_name;
use function LifecycleProfiler\end_invalid_session;
use function LifecycleProfiler\maybe_start_session;
use function LifecycleProfiler\render_blocked_session_notice;
use function LifecycleProfiler\add_admin_bar_item;
use function LifecycleProfiler\get_admin_page_url;
use function LifecycleProfiler\parse_session_token;
use const LifecycleProfiler\SESSION_SECRET_OPTION;

/**
 * Tests for includes/session.php.
 *
 * @covers ::LifecycleProfiler\create_session_token
 * @covers ::LifecycleProfiler\parse_session_token
 * @covers ::LifecycleProfiler\get_session_user_id
 * @covers ::LifecycleProfiler\is_session_active
 * @covers ::LifecycleProfiler\is_session_confirmed
 * @covers ::LifecycleProfiler\needs_session_cookie
 * @covers ::LifecycleProfiler\get_session_cookie_name
 * @covers ::LifecycleProfiler\end_invalid_session
 * @covers ::LifecycleProfiler\maybe_start_session
 * @covers ::LifecycleProfiler\render_blocked_session_notice
 * @covers ::LifecycleProfiler\add_admin_bar_item
 */
class Test_Session extends WP_UnitTestCase {

	/**
	 * An administrator.
	 *
	 * @var int
	 */
	private static $admin_id;

	/**
	 * A subscriber.
	 *
	 * @var int
	 */
	private static $subscriber_id;

	/**
	 * Creates the users.
	 *
	 * @param \WP_UnitTest_Factory $factory Test factory.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$admin_id      = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$subscriber_id = $factory->user->create( array( 'role' => 'subscriber' ) );

		if ( is_multisite() ) {
			grant_super_admin( self::$admin_id );
		}
	}

	/**
	 * Removes the session cookie after each test.
	 */
	public function tear_down() {
		unset( $_COOKIE[ get_session_cookie_name() ] );
		$GLOBALS['lifecycle_profiler_blocked_by_output'] = null;

		parent::tear_down();
	}

	/**
	 * Sets the session cookie of the current request.
	 *
	 * @param string $token Cookie value.
	 */
	private function set_cookie( string $token ): void {
		$_COOKIE[ get_session_cookie_name() ] = $token;
	}

	/**
	 * Runs a callback as if init has not fired yet.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed What the callback returns.
	 */
	private function before_init( callable $callback ) {
		global $wp_actions;

		$count = $wp_actions['init'] ?? null;
		unset( $wp_actions['init'] );

		try {
			return $callback();
		} finally {
			if ( null !== $count ) {
				$wp_actions['init'] = $count; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}
	}

	/**
	 * A token made by the plugin reads back as its user ID.
	 */
	public function test_valid_token() {
		$this->assertSame( 7, parse_session_token( create_session_token( 7, time() + 60 ) ) );
	}

	/**
	 * Returns tokens that must not start a session.
	 *
	 * @return array<string, array{0: callable}> Token builders.
	 */
	public function data_invalid_tokens() {
		return array(
			'expired'        => array(
				static function () {
					return create_session_token( 1, time() - 1 );
				},
			),
			'changed user'   => array(
				static function () {
					return '2' . substr( create_session_token( 1, time() + 60 ), 1 );
				},
			),
			'changed expiry' => array(
				static function () {
					list( $user, $expires, $signature ) = explode( '|', create_session_token( 1, time() + 60 ) );

					return $user . '|' . ( $expires + 3600 ) . '|' . $signature;
				},
			),
			'other secret'   => array(
				static function () {
					$token = create_session_token( 1, time() + 60 );
					update_option( SESSION_SECRET_OPTION, 'another-secret' );

					return $token;
				},
			),
			'too few parts'  => array(
				static function () {
					return '1|' . ( time() + 60 );
				},
			),
			'not a number'   => array(
				static function () {
					return 'one|two|three';
				},
			),
			'empty'          => array(
				static function () {
					return '';
				},
			),
		);
	}

	/**
	 * Expired, changed and broken tokens read as no session.
	 *
	 * @dataProvider data_invalid_tokens
	 *
	 * @param callable $token Returns the token.
	 */
	public function test_invalid_token( $token ) {
		$this->assertNull( parse_session_token( $token() ) );
	}

	/**
	 * A request without the cookie has no session.
	 */
	public function test_no_cookie_is_no_session() {
		wp_set_current_user( self::$admin_id );

		$this->assertNull( get_session_user_id() );
		$this->assertFalse( is_session_active() );
	}

	/**
	 * A cookie that is not a string has no session.
	 */
	public function test_array_cookie_is_no_session() {
		$_COOKIE[ get_session_cookie_name() ] = array( 'x' );

		$this->assertNull( get_session_user_id() );
	}

	/**
	 * After init, a valid cookie of the current administrator is a session.
	 */
	public function test_session_for_current_admin() {
		wp_set_current_user( self::$admin_id );
		$this->set_cookie( create_session_token( self::$admin_id, time() + 60 ) );

		$this->assertTrue( is_session_active() );
	}

	/**
	 * After init, a cookie of another user is no session.
	 */
	public function test_no_session_for_other_user() {
		wp_set_current_user( self::$admin_id );
		$this->set_cookie( create_session_token( self::$subscriber_id, time() + 60 ) );

		$this->assertFalse( is_session_active() );
	}

	/**
	 * After init, a user without the capability has no session, even with a cookie for that user.
	 */
	public function test_no_session_without_capability() {
		wp_set_current_user( self::$subscriber_id );
		$this->set_cookie( create_session_token( self::$subscriber_id, time() + 60 ) );

		$this->assertFalse( is_session_active() );
	}

	/**
	 * After init, a logged-out visitor with a copied cookie has no session.
	 */
	public function test_no_session_when_logged_out() {
		wp_set_current_user( 0 );
		$this->set_cookie( create_session_token( self::$admin_id, time() + 60 ) );

		$this->assertFalse( is_session_active() );
	}

	/**
	 * Before init, only the cookie is checked, because users are not loaded yet.
	 */
	public function test_before_init_checks_only_the_cookie() {
		wp_set_current_user( 0 );
		$this->set_cookie( create_session_token( self::$admin_id, time() + 60 ) );

		$this->assertTrue( $this->before_init( 'LifecycleProfiler\is_session_active' ) );
	}

	/**
	 * A confirmed session needs init, so a request that ends before init gets no results.
	 */
	public function test_confirmed_session_needs_init() {
		wp_set_current_user( self::$admin_id );
		$this->set_cookie( create_session_token( self::$admin_id, time() + 60 ) );

		$this->assertTrue( is_session_confirmed() );
		$this->assertFalse( $this->before_init( 'LifecycleProfiler\is_session_confirmed' ) );
	}

	/**
	 * Before init, an invalid cookie is still no session.
	 */
	public function test_before_init_rejects_invalid_cookie() {
		$this->set_cookie( create_session_token( self::$admin_id, time() - 1 ) );

		$this->assertFalse( $this->before_init( 'LifecycleProfiler\is_session_active' ) );
	}

	/**
	 * A logged-in administrator without a cookie needs one.
	 */
	public function test_admin_without_cookie_needs_cookie() {
		wp_set_current_user( self::$admin_id );

		$this->assertTrue( needs_session_cookie() );
	}

	/**
	 * An administrator with their own valid cookie needs no new one.
	 */
	public function test_admin_with_cookie_needs_no_cookie() {
		wp_set_current_user( self::$admin_id );
		$this->set_cookie( create_session_token( self::$admin_id, time() + 60 ) );

		$this->assertFalse( needs_session_cookie() );
	}

	/**
	 * An administrator with an expired cookie, or the cookie of another user, needs a new one.
	 */
	public function test_admin_with_wrong_cookie_needs_cookie() {
		wp_set_current_user( self::$admin_id );

		$this->set_cookie( create_session_token( self::$admin_id, time() - 1 ) );
		$this->assertTrue( needs_session_cookie(), 'Expired cookie.' );

		$this->set_cookie( create_session_token( self::$subscriber_id, time() + 60 ) );
		$this->assertTrue( needs_session_cookie(), 'Cookie of another user.' );
	}

	/**
	 * Visitors and users without the capability never get a cookie.
	 */
	public function test_others_need_no_cookie() {
		wp_set_current_user( 0 );
		$this->assertFalse( needs_session_cookie(), 'Visitor.' );

		wp_set_current_user( self::$subscriber_id );
		$this->assertFalse( needs_session_cookie(), 'Subscriber.' );
	}

	/**
	 * Returns the admin bar after the plugin added its item.
	 *
	 * @return \WP_Admin_Bar Admin bar.
	 */
	private function admin_bar(): \WP_Admin_Bar {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';

		$bar = new \WP_Admin_Bar();
		add_admin_bar_item( $bar );

		return $bar;
	}

	/**
	 * Without a profiled request, the admin bar item opens the saved reports.
	 */
	public function test_admin_bar_item_links_to_reports() {
		wp_set_current_user( self::$admin_id );

		$node = $this->admin_bar()->get_node( 'lifecycle-profiler' );

		$this->assertNotNull( $node );
		$this->assertSame( get_admin_page_url(), $node->href );
		$this->assertStringNotContainsString( 'lifecycle_profiler_toggle', $node->href, 'The item no longer turns profiling on or off.' );
	}

	/**
	 * Users without the capability get no admin bar item.
	 */
	public function test_no_admin_bar_item_for_subscriber() {
		wp_set_current_user( self::$subscriber_id );

		$this->assertNull( $this->admin_bar()->get_node( 'lifecycle-profiler' ) );
	}

	/**
	 * A cookie of a user who may not be profiled is removed at init.
	 */
	public function test_invalid_cookie_is_removed() {
		wp_set_current_user( self::$subscriber_id );
		$this->set_cookie( create_session_token( self::$admin_id, time() + 60 ) );

		end_invalid_session();

		$this->assertArrayNotHasKey( get_session_cookie_name(), $_COOKIE );
	}

	/**
	 * A cookie that the current administrator may use stays.
	 */
	public function test_valid_cookie_stays() {
		wp_set_current_user( self::$admin_id );
		$this->set_cookie( create_session_token( self::$admin_id, time() + 60 ) );

		end_invalid_session();

		$this->assertArrayHasKey( get_session_cookie_name(), $_COOKIE );
	}

	/**
	 * On multisite, each site has its own cookie name.
	 */
	public function test_cookie_name() {
		$expected = is_multisite() ? 'lifecycle_profiler_session_' . get_current_blog_id() : 'lifecycle_profiler_session';

		$this->assertSame( $expected, get_session_cookie_name() );
	}

	/**
	 * When output started before init, the administrator gets a notice that says where.
	 */
	public function test_notice_when_output_blocks_the_cookie() {
		if ( ! headers_sent() ) {
			$this->markTestSkipped( 'Needs output before the test, as PHPUnit prints it on the command line.' );
		}

		wp_set_current_user( self::$admin_id );

		maybe_start_session();

		$this->assertIsArray( $GLOBALS['lifecycle_profiler_blocked_by_output'] );
		$this->assertArrayNotHasKey( get_session_cookie_name(), $_COOKIE, 'No cookie can be sent.' );

		ob_start();
		render_blocked_session_notice();
		$notice = (string) ob_get_clean();

		$this->assertStringContainsString( 'cannot start profiling', $notice );
	}
}
