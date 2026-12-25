<?php
/**
 * The version is written in four places. They must agree, or support and upgrades get confused.
 */
use PHPUnit\Framework\TestCase;

class VersionTest extends TestCase {

	private function find( $file, $pattern ) {
		$text = file_get_contents( dirname( __DIR__ ) . '/' . $file );
		$this->assertSame( 1, preg_match( $pattern, $text, $m ), "No version found in $file" );
		return $m[1];
	}

	public function test_every_file_states_the_same_version() {
		$header = $this->find( 'speedlane-cache.php', '/^ \* Version:\s*([0-9.]+)\s*$/m' );

		$this->assertSame( $header, $this->find( 'speedlane-cache.php', "/define\(\s*'SLC_VERSION',\s*'([0-9.]+)'/" ), 'SLC_VERSION differs from the plugin header' );
		$this->assertSame( $header, $this->find( 'readme.txt', '/^Stable tag:\s*([0-9.]+)\s*$/m' ), 'readme.txt Stable tag differs from the plugin header' );
		$this->assertSame( $header, $this->find( 'README.md', '/\A# Speedlane Cache \(v([0-9.]+)\)/' ), 'README.md title differs from the plugin header' );
	}
}
