<?php
/**
 * When WebP or AVIF cannot be written, the plugin must say why, in words a host can act on.
 */
use PHPUnit\Framework\TestCase;

class ImageReasonTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! class_exists( 'SLC_Images' ) ) {
			require_once dirname( __DIR__ ) . '/includes/class-slc-images.php';
		}
	}

	/** A format the server can write has no reason; one it cannot write always has one. */
	public function test_reason_matches_support() {
		foreach ( array( 'webp', 'avif' ) as $fmt ) {
			$why = SLC_Images::why_unavailable( $fmt );
			if ( SLC_Images::engines( $fmt ) ) {
				$this->assertSame( '', $why, "$fmt works here, so there is nothing to explain" );
			} else {
				$this->assertNotSame( '', $why, "$fmt does not work here, so a reason is needed" );
				$this->assertStringContainsString( 'Imagick', $why, 'The reason names the Imagick side' );
				$this->assertStringContainsString( 'GD', $why, 'The reason names the GD side' );
				$this->assertStringEndsWith( '.', $why );
			}
		}
	}

	public function test_unknown_format_is_explained_not_fatal() {
		$why = SLC_Images::why_unavailable( 'jxl' );
		$this->assertIsString( $why );
		$this->assertStringContainsString( 'JXL', $why );
	}
}
