<?php
/**
 * Which saved copy a request gets: query strings, paths, hosts, and the file names built from them.
 * A mistake here shows one visitor another visitor's page, or fills the disk with copies nobody reuses.
 */
class CacheKeysTest extends SLC_TestCase {

	/* ---------------------------------------------------------------- query_key() */

	public function test_empty_query_is_the_plain_copy() {
		$this->assertSame( '', SLC_Cache::query_key( '' ) );
	}

	public function test_tracking_parameters_alone_use_the_plain_copy() {
		$this->assertSame( '', SLC_Cache::query_key( 'utm_source=a&fbclid=b&gclid=c' ) );
	}

	public function test_ignore_list_is_case_insensitive() {
		$this->assertSame( '', SLC_Cache::query_key( 'UTM_Source=a' ) );
	}

	public function test_unknown_parameter_is_never_cached() {
		$this->assertFalse( SLC_Cache::query_key( 's=shoes' ) );
		$this->assertFalse( SLC_Cache::query_key( 'utm_source=a&s=shoes' ), 'one unknown parameter spoils the whole query' );
	}

	public function test_chosen_parameter_gets_its_own_copy() {
		$this->settings( array( 'cache_vary_params' => "lang" ) );
		$this->assertSame( 'lang=fr', SLC_Cache::query_key( 'lang=fr' ) );
	}

	public function test_parameter_order_does_not_matter_and_tracking_is_left_out() {
		$this->settings( array( 'cache_vary_params' => "lang\nsort" ) );
		$one = SLC_Cache::query_key( 'sort=asc&lang=fr' );
		$two = SLC_Cache::query_key( 'lang=fr&utm_source=x&sort=asc' );
		$this->assertSame( 'lang=fr&sort=asc', $one );
		$this->assertSame( $one, $two );
	}

	public function test_only_listed_values_are_cached() {
		$this->settings( array( 'cache_vary_params' => "lang=en,fr" ) );
		$this->assertSame( 'lang=fr', SLC_Cache::query_key( 'lang=fr' ) );
		$this->assertFalse( SLC_Cache::query_key( 'lang=de' ), 'a value that is not listed must not create copies' );
	}

	public function test_names_are_case_sensitive() {
		$this->settings( array( 'cache_vary_params' => 'lang' ) );
		$this->assertFalse( SLC_Cache::query_key( 'Lang=fr' ), 'WordPress sees ?Lang= and ?lang= as different parameters' );
	}

	/** @dataProvider unsafe_values */
	public function test_unsafe_values_are_never_cached( $query ) {
		$this->settings( array( 'cache_vary_params' => 'lang' ) );
		$this->assertFalse( SLC_Cache::query_key( $query ) );
	}

	public function unsafe_values() {
		return array(
			'empty value'      => array( 'lang=' ),
			'no value'         => array( 'lang' ),
			'array'            => array( 'lang[]=fr' ),
			'path traversal'   => array( 'lang=../x' ),
			'slash'            => array( 'lang=a/b' ),
			'space'            => array( 'lang=a%20b' ),
			'too long (65)'    => array( 'lang=' . str_repeat( 'a', 65 ) ),
		);
	}

	public function test_a_very_long_key_is_refused() {
		$this->settings( array( 'cache_vary_params' => "a\nb\nc" ) );
		$v = str_repeat( 'x', 60 );
		$this->assertFalse( SLC_Cache::query_key( "a=$v&b=$v&c=$v" ), 'the key becomes part of a file name' );
	}

	public function test_slc_switches_can_never_get_a_copy() {
		$this->settings( array( 'cache_vary_params' => "noslc\nslc_test\nlang" ) );
		$this->assertSame( array( 'lang' ), array_keys( SLC_Cache::vary_rules() ) );
		$this->assertFalse( SLC_Cache::query_key( 'noslc=1' ) );
	}

	public function test_vary_rules_merge_duplicate_lines_and_skip_bad_ones() {
		$this->settings( array( 'cache_vary_params' => "lang=en\nlang=fr\nbad name\ncolor=!!!\nplain" ) );
		$rules = SLC_Cache::vary_rules();
		$this->assertSame( array( 'en', 'fr' ), $rules['lang'] );
		$this->assertArrayNotHasKey( 'bad name', $rules );
		$this->assertArrayNotHasKey( 'color', $rules, 'only invalid values listed must not turn into "any value"' );
		$this->assertNull( $rules['plain'] );
	}

	public function test_query_ok_matches_query_key() {
		$this->assertTrue( SLC_Cache::query_ok( 'utm_source=a' ) );
		$this->assertFalse( SLC_Cache::query_ok( 'p=1' ) );
	}

	public function test_query_key_reads_the_server_query_string_by_default() {
		$_SERVER['QUERY_STRING'] = 'utm_medium=x';
		$this->assertSame( '', SLC_Cache::query_key() );
		$_SERVER['QUERY_STRING'] = 'p=1';
		$this->assertFalse( SLC_Cache::query_key() );
	}

	/* ---------------------------------------------------------------- file names */

	public function test_key_suffix() {
		$this->assertSame( '', SLC_Cache::key_suffix( '' ) );
		$this->assertSame( '', SLC_Cache::key_suffix( false ) );
		$this->assertSame( '.q-lang~fr+sort~asc', SLC_Cache::key_suffix( 'lang=fr&sort=asc' ) );
	}

	public function test_file_for_builds_the_page_path() {
		$this->assertSame( SLC_PAGES_DIR . '/example.test/index.html', SLC_Cache::file_for( 'example.test', '/', '' ) );
		$this->assertSame( SLC_PAGES_DIR . '/example.test/blog/post/index-https.html', SLC_Cache::file_for( 'example.test', '/blog/post/', '-https' ) );
	}

	public function test_file_for_url_separates_http_https_and_phone_copies() {
		$http   = SLC_Cache::file_for_url( 'http://example.test/a/' );
		$https  = SLC_Cache::file_for_url( 'https://example.test/a/' );
		$mobile = SLC_Cache::file_for_url( 'https://example.test/a/', false, true );
		$this->assertCount( 3, array_unique( array( $http, $https, $mobile ) ) );
		$this->assertStringEndsWith( '/a/index.html', $http );
		$this->assertStringEndsWith( '/a/index-https.html', $https );
		$this->assertStringEndsWith( '/a/index-https.mobile.html', $mobile );
	}

	public function test_file_for_url_without_a_trailing_slash_is_the_same_page() {
		$this->assertSame( SLC_Cache::file_for_url( 'https://example.test/a/' ), SLC_Cache::file_for_url( 'https://example.test/a' ) );
	}

	public function test_file_for_url_ignores_a_query_unless_asked() {
		$this->settings( array( 'cache_vary_params' => 'lang' ) );
		$this->assertFalse( SLC_Cache::file_for_url( 'https://example.test/a/?lang=fr' ) );
		$this->assertStringEndsWith( '/a/index-https.q-lang~fr.html', SLC_Cache::file_for_url( 'https://example.test/a/?lang=fr', true ) );
		$this->assertFalse( SLC_Cache::file_for_url( 'https://example.test/a/?other=1', true ) );
	}

	public function test_file_for_url_keeps_the_port_in_the_host_folder() {
		$this->assertStringContainsString( '/example.test:8080/', SLC_Cache::file_for_url( 'http://example.test:8080/' ) );
	}

	public function test_file_for_url_refuses_unsafe_paths() {
		$this->assertFalse( SLC_Cache::file_for_url( 'https://example.test/../etc/' ) );
		$this->assertFalse( SLC_Cache::file_for_url( 'https://example.test/a//b/' ) );
		$this->assertFalse( SLC_Cache::file_for_url( '/relative/only/' ) );
	}

	/* ---------------------------------------------------------------- request path */

	/** @dataProvider paths */
	public function test_normalize_path( $in, $expected ) {
		$this->assertSame( $expected, SLC_Cache::normalize_path( $in ) );
	}

	public function paths() {
		return array(
			'root'                    => array( '/', '/' ),
			'adds the slash'          => array( '/about', '/about/' ),
			'keeps the slash'         => array( '/about/', '/about/' ),
			'decodes'                 => array( '/caf%C3%A9/', '/café/' ),
			'unicode letters'         => array( '/日本語/', '/日本語/' ),
			'file with an extension'  => array( '/page.html', false ),
			'feed file'               => array( '/feed.xml', false ),
			'dot in a folder is fine' => array( '/v1.2/page/', '/v1.2/page/' ),
			'traversal'               => array( '/a/../b/', false ),
			'encoded traversal'       => array( '/a/%2e%2e/b/', false ),
			'double slash'            => array( '/a//b/', false ),
			'space'                   => array( '/a%20b/', false ),
			'null byte'               => array( "/a%00b/", false ),
			'empty'                   => array( '', false ),
			'not a string'            => array( null, false ),
		);
	}

	public function test_request_path_uses_the_request_uri_without_its_query() {
		$_SERVER['REQUEST_URI'] = '/shop/?utm_source=a';
		$this->assertSame( '/shop/', SLC_Cache::request_path() );
	}

	/* ---------------------------------------------------------------- hosts */

	public function test_request_host_accepts_the_site_host_and_its_www_twin() {
		update_option( 'home', 'https://example.test' );
		update_option( 'siteurl', 'https://example.test' );
		SLC_Cache::reset_runtime();
		$_SERVER['HTTP_HOST'] = 'Example.Test';
		$this->assertSame( 'example.test', SLC_Cache::request_host(), 'host names are lower-cased' );
		$_SERVER['HTTP_HOST'] = 'www.example.test';
		$this->assertSame( 'www.example.test', SLC_Cache::request_host() );
	}

	public function test_request_host_refuses_made_up_hosts() {
		update_option( 'home', 'https://example.test' );
		SLC_Cache::reset_runtime();
		foreach ( array( 'evil.test', 'example.test.evil.test', '../x', 'a b', '' ) as $host ) {
			$_SERVER['HTTP_HOST'] = $host;
			$this->assertFalse( SLC_Cache::request_host(), "'$host' must never get a folder" );
		}
	}

	public function test_extra_hostnames_setting_is_allowed() {
		update_option( 'home', 'https://example.test' );
		$this->settings( array( 'cache_extra_hosts' => "Shop.Example.Test" ) );
		$_SERVER['HTTP_HOST'] = 'shop.example.test';
		$this->assertSame( 'shop.example.test', SLC_Cache::request_host() );
	}

	public function test_current_file_combines_host_path_and_variant() {
		update_option( 'home', 'https://example.test' );
		$this->settings( array( 'cache_vary_params' => 'lang' ) );
		$_SERVER['HTTP_HOST']    = 'example.test';
		$_SERVER['REQUEST_URI']  = '/about/?lang=fr';
		$_SERVER['QUERY_STRING'] = 'lang=fr';
		$_SERVER['HTTPS']        = 'on';
		$this->assertSame( SLC_PAGES_DIR . '/example.test/about/index-https.q-lang~fr.html', SLC_Cache::current_file() );
	}

	public function test_current_file_is_false_for_an_uncacheable_request() {
		update_option( 'home', 'https://example.test' );
		SLC_Cache::reset_runtime();
		$_SERVER['REQUEST_URI'] = '/file.php';
		$this->assertFalse( SLC_Cache::current_file() );
	}

	/* ---------------------------------------------------------------- https / phone variants */

	public function test_forwarded_proto_is_not_believed_from_a_public_address() {
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
		$_SERVER['REMOTE_ADDR']            = '203.0.113.9';
		$this->assertFalse( SLC_Cache::is_https(), 'anyone can send this header; it decides which copy is written' );
	}

	public function test_forwarded_proto_is_believed_from_a_private_address() {
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
		$_SERVER['REMOTE_ADDR']            = '10.0.0.5';
		$this->assertTrue( SLC_Cache::is_https() );
	}

	public function test_forwarded_proto_is_believed_from_anywhere_when_trusted() {
		$this->settings( array( 'cache_trust_proto' => 1 ) );
		$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
		$_SERVER['REMOTE_ADDR']            = '203.0.113.9';
		$this->assertTrue( SLC_Cache::is_https() );
	}

	public function test_phone_copy_is_off_by_default() {
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone) Mobile';
		$this->assertFalse( SLC_Cache::is_mobile_request() );
		$this->assertSame( '', SLC_Cache::variant_suffix() );
	}

	public function test_phone_copy_when_on() {
		$this->settings( array( 'cache_mobile' => 1 ) );
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) Mobile Safari';
		$this->assertTrue( SLC_Cache::is_mobile_request() );
		$this->assertSame( '.mobile', SLC_Cache::variant_suffix() );
		$this->assertTrue( SLC_Cache::is_mobile_file( 'x/index.mobile.html' ) );
		$this->assertFalse( SLC_Cache::is_mobile_file( 'x/index.html' ) );
	}

	public function test_desktop_browser_gets_the_desktop_copy_when_phone_copy_is_on() {
		$this->settings( array( 'cache_mobile' => 1 ) );
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120';
		$this->assertFalse( SLC_Cache::is_mobile_request() );
	}

	public function test_own_preload_agents_build_the_phone_copy() {
		$this->settings( array( 'cache_mobile' => 1 ) );
		$_SERVER['HTTP_USER_AGENT'] = 'SpeedlanePreload-Mobile/1.0';
		$this->assertTrue( SLC_Cache::is_mobile_request() );
	}

	public function test_variant_suffix_order_is_https_then_query_then_phone() {
		$this->settings( array( 'cache_mobile' => 1, 'cache_vary_params' => 'lang' ) );
		$_SERVER['HTTPS']           = 'on';
		$_SERVER['QUERY_STRING']    = 'lang=fr';
		$_SERVER['HTTP_USER_AGENT'] = 'Android Mobile';
		$this->assertSame( '-https.q-lang~fr.mobile', SLC_Cache::variant_suffix(), 'the Apache rules build the same name' );
	}
}
