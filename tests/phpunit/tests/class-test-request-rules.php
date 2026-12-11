<?php
/**
 * Tests for the rules that decide which requests are profiled.
 *
 * @package LifecycleProfiler
 */

namespace LifecycleProfiler\Tests;

use WP_UnitTestCase;

use function LifecycleProfiler\is_profilable_request;
use function LifecycleProfiler\is_profilable_url;

/**
 * Tests for includes/request-rules.php.
 *
 * @covers ::LifecycleProfiler\is_profilable_request
 * @covers ::LifecycleProfiler\is_profilable_url
 * @covers ::LifecycleProfiler\is_admin_profiling_enabled
 */
class Test_Request_Rules extends WP_UnitTestCase {

	/**
	 * Loads the file. Only the mu-plugin loader loads it outside tests.
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();

		require_once dirname( __DIR__, 3 ) . '/includes/request-rules.php';
	}

	/**
	 * Resets the screen and the request URI.
	 */
	public function tear_down() {
		set_current_screen( 'front' );
		$_SERVER['REQUEST_URI'] = '/';

		parent::tear_down();
	}

	/**
	 * Returns URLs and whether each one is profiled.
	 *
	 * @return array<string, array{string, string, string, bool}>
	 */
	public function data_urls() {
		return array(
			'front page'                 => array( '/', '/index.php', '/', true ),
			'post'                       => array( '/2026/10/30/hello-world/', '/index.php', '/', true ),
			'search with a dot'          => array( '/?s=v1.2', '/index.php', '/', true ),
			'sitemap'                    => array( '/wp-sitemap.xml', '/index.php', '/', true ),
			'REST pretty URL'            => array( '/wp-json/wp/v2/posts', '/index.php', '/', false ),
			'REST index'                 => array( '/wp-json', '/index.php', '/', false ),
			'REST query argument'        => array( '/?rest_route=/wp/v2/posts', '/index.php', '/', false ),
			'REST in a subfolder'        => array( '/blog/wp-json/wp/v2/posts', '/blog/index.php', '/blog/', false ),
			'page that starts like REST' => array( '/wp-jsonish/', '/index.php', '/', true ),
			'missing image'              => array( '/wp-content/uploads/2026/10/photo.JPG', '/index.php', '/', false ),
			'favicon'                    => array( '/favicon.ico', '/index.php', '/', false ),
			'robots.txt'                 => array( '/robots.txt', '/index.php', '/', false ),
			'export download'            => array( '/wp-admin/export.php?download=true&content=all', '/wp-admin/export.php', '/', false ),
			'export screen'              => array( '/wp-admin/export.php', '/wp-admin/export.php', '/', true ),
		);
	}

	/**
	 * REST requests, static files and export downloads are not profiled.
	 *
	 * @dataProvider data_urls
	 *
	 * @param string $uri      Request URI.
	 * @param string $script   Script path.
	 * @param string $home     Home path.
	 * @param bool   $expected Whether the URL is profiled.
	 */
	public function test_profilable_url( $uri, $script, $home, $expected ) {
		$this->assertSame( $expected, is_profilable_url( $uri, $script, $home, 'wp-json' ) );
	}

	/**
	 * A normal front-end request is profiled.
	 */
	public function test_front_end_request_is_profilable() {
		$this->assertTrue( is_profilable_request() );
	}

	/**
	 * Requests to wp-admin are not profiled by default.
	 */
	public function test_admin_request_is_not_profilable() {
		set_current_screen( 'dashboard' );

		$this->assertFalse( is_profilable_request() );
	}

	/**
	 * AJAX requests are not profiled.
	 */
	public function test_ajax_request_is_not_profilable() {
		add_filter( 'wp_doing_ajax', '__return_true' );

		$this->assertFalse( is_profilable_request() );
	}

	/**
	 * Static files are not profiled.
	 */
	public function test_static_file_request_is_not_profilable() {
		$_SERVER['REQUEST_URI'] = '/favicon.ico';

		$this->assertFalse( is_profilable_request() );
	}
}
