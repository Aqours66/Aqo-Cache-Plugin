<?php
/**
 * A batch must not overwrite what other requests add to its queue while it is working.
 */
class QueueRaceTest extends SLC_TestCase {

	protected function setUp(): void {
		parent::setUp();
		update_option( 'home', 'http://example.test' );
		SLC_Cache::reset_runtime();
	}

	public function test_a_second_batch_cannot_start_while_one_runs() {
		$lock = SLC_Queue::lock( 'refresh' );
		$this->assertNotFalse( $lock );
		update_option( SLC_Refresh::QUEUE, array( 'http://example.test/a/' ), false );

		$this->assertSame( 0, SLC_Refresh::run_batch( 1, false ) );
		$this->assertTrue( SLC_Refresh::deferred() );
		$this->assertSame( array( 'http://example.test/a/' ), get_option( SLC_Refresh::QUEUE ) );
		SLC_Queue::unlock( $lock );
	}

	public function test_urls_queued_during_a_refresh_are_kept() {
		$this->queue_during_batch( 'SLC_Refresh' );
	}

	public function test_urls_queued_during_a_preload_are_kept() {
		$this->queue_during_batch( 'SLC_Preload' );
	}

	private function queue_during_batch( $class ) {
		$old = 'http://example.test/old/';
		$new = 'http://example.test/new/';
		update_option( $class::QUEUE, array( $old ), false );
		$GLOBALS['slc_http']['during'] = function () use ( $class, $new ) {
			update_option( $class::QUEUE, array( $new ), false );
		};

		$class::run_batch( 1, false );
		unset( $GLOBALS['slc_http']['during'] );

		$this->assertSame( array( $new ), get_option( $class::QUEUE ) );
	}
}
