<?php
/**
 * A stylesheet that was edited without a new ?ver= is noticed through the short hash of its file.
 */
class UnusedHashTest extends SLC_TestCase {

	private $dir;

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
		SLC_Cache::reset_runtime();
		$this->dir = WP_CONTENT_DIR . '/themes/t';
		mkdir( $this->dir, 0777, true );
	}

	private function href( $name ) {
		return '//example.test/wp-content/themes/t/' . $name . '.css?ver=1';
	}

	private function link( $name ) {
		return '<link rel="stylesheet" href="http:' . $this->href( $name ) . '">';
	}

	private function write( $name, $css ) {
		file_put_contents( $this->dir . '/' . $name . '.css', $css );
	}

	private function store( array $parts ) {
		if ( ! is_dir( SLC_UNUSED_DIR ) ) {
			mkdir( SLC_UNUSED_DIR, 0777, true );
		}
		file_put_contents( SLC_UNUSED_DIR . '/' . SLC_Critical::key( 'example.test', '/' ) . '.json', json_encode( array( 'v' => 2, 'url' => 'http://example.test/', 'parts' => $parts ) ) );
	}

	public function test_hash_is_short_stable_and_follows_the_content() {
		$this->write( 'a', 'a{color:red}' );
		$h = SLC_Unused::file_hash( $this->href( 'a' ) );

		$this->assertSame( 12, strlen( $h ) );
		$this->assertSame( $h, SLC_Unused::file_hash( $this->href( 'a' ) ) );

		$this->write( 'a', 'a{color:blue;margin:0}' );
		$this->assertNotSame( $h, SLC_Unused::file_hash( $this->href( 'a' ) ) );
	}

	public function test_no_hash_for_a_file_that_is_not_on_this_server() {
		$this->assertSame( '', SLC_Unused::file_hash( '//cdn.other.test/wp-content/themes/t/a.css?ver=1' ) );
		$this->assertSame( '', SLC_Unused::file_hash( $this->href( 'missing' ) ) );
	}

	public function test_a_file_edited_without_a_new_version_loads_in_full() {
		$this->write( 'a', 'a{color:red}' );
		$this->write( 'b', 'b{color:red}' );
		$this->store(
			array(
				array( 'href' => $this->href( 'a' ), 'css' => 'a{x:1}', 'h' => SLC_Unused::file_hash( $this->href( 'a' ) ) ),
				array( 'href' => $this->href( 'b' ), 'css' => 'b{x:1}', 'h' => SLC_Unused::file_hash( $this->href( 'b' ) ) ),
			)
		);
		$this->write( 'b', 'b{color:red}.new{margin:0}' ); // Edited in place, same ?ver=.

		$out = SLC_Unused::apply( '<head>' . $this->link( 'a' ) . $this->link( 'b' ) . '</head>' );

		$this->assertTrue( SLC_Unused::applied() );
		$this->assertSame( '<head><style data-slc-used="1">a{x:1}</style>' . $this->link( 'b' ) . '</head>', $out );
		$this->assertSame( array( 'http://example.test/' ), array_values( SLC_Unused::stale() ) );
	}

	public function test_unchanged_files_are_all_reduced() {
		$this->write( 'a', 'a{color:red}' );
		$this->store( array( array( 'href' => $this->href( 'a' ), 'css' => 'a{x:1}', 'h' => SLC_Unused::file_hash( $this->href( 'a' ) ) ) ) );

		$out = SLC_Unused::apply( '<head>' . $this->link( 'a' ) . '</head>' );

		$this->assertSame( '<head><style data-slc-used="1">a{x:1}</style></head>', $out );
		$this->assertSame( array(), SLC_Unused::stale() );
	}

	public function test_a_result_without_hashes_still_works_by_version_only() {
		$this->write( 'a', 'a{color:red}' );
		$this->store( array( array( 'href' => $this->href( 'a' ), 'css' => 'a{x:1}' ) ) ); // Saved before hashes existed.
		$this->write( 'a', 'a{color:blue}' );

		$out = SLC_Unused::apply( '<head>' . $this->link( 'a' ) . '</head>' );

		$this->assertSame( '<head><style data-slc-used="1">a{x:1}</style></head>', $out );
	}

	public function test_the_test_tab_explanation_names_an_edited_file() {
		$this->write( 'a', 'a{color:red}' );
		$h = SLC_Unused::file_hash( $this->href( 'a' ) );
		$this->write( 'a', 'a{color:red}.more{x:1}' );

		$r = SLC_Unused::explain( '<head>' . $this->link( 'a' ) . '</head>', array( $this->href( 'a' ) ), array( $this->href( 'a' ) => $h ) );

		$this->assertSame( array( 'edited', '' ), $r[ $this->href( 'a' ) ] );
	}

	public function test_saving_a_result_stores_the_format_and_the_hash() {
		$this->write( 'a', 'a{color:red}' );
		SLC_Settings::override( array() );
		$json = json_encode( array( 'parts' => array( array( 'href' => 'http:' . $this->href( 'a' ), 'css' => 'a{color:red}' ), array( 'href' => 'https://fonts.other.test/x.css?ver=1', 'css' => 'x{y:1}' ) ), 'before' => 100 ) );

		$res = SLC_Unused::save( 'http://example.test/', $json );

		$this->assertFalse( is_wp_error( $res ) );
		$doc = json_decode( file_get_contents( SLC_UNUSED_DIR . '/' . SLC_Critical::key( 'example.test', '/' ) . '.json' ), true );
		$this->assertSame( 2, $doc['v'] );
		$this->assertSame( SLC_Unused::file_hash( $this->href( 'a' ) ), $doc['parts'][0]['h'] );
		$this->assertArrayNotHasKey( 'h', $doc['parts'][1] ); // Not on this server: no hash, the version decides.
	}
}

