<?php
/**
 * Every function the tested classes call has a stand-in.
 */
class StandinsTest extends SLC_TestCase {

	public function test_no_stand_in_is_missing() {
		$scan = SLC_Standins::scan();
		$this->assertNotEmpty( $scan['classes'] );
		$this->assertSame( array(), $scan['missing'], 'Add these to tests/wp-stubs.php.' );
	}

	public function test_calls_are_told_apart_from_methods_and_definitions() {
		$code = '<?php function a() {} $x->b(); C::d(); new E(); new \F(); \g(); h ( 1 ); // i()';
		$this->assertSame( array( 'g', 'h' ), SLC_Standins::calls( $code ) );
	}
}
