<?php
/**
 * The check after an update or settings change must notice a PHP error printed in a page, and must not
 * mistake ordinary text for one (a false alarm would undo a good change).
 */
require_once dirname( __DIR__ ) . '/includes/class-slc-postcheck.php';

if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $response, $name ) {
		return '';
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( $text ) );
	}
}

class PostcheckJudgeTest extends SLC_TestCase {

	private function verdict( $printed ) {
		$body = '<!DOCTYPE html><html><body>' . $printed . str_repeat( '<p>Ordinary page text.</p>', 20 ) . '</body></html>';
		$res  = SLC_Postcheck::judge( array( 'response' => array( 'code' => 200 ), 'body' => $body ) );
		return $res[0];
	}

	public function test_printed_php_errors_are_broken() {
		$trace = str_repeat( "#1 /home/site/public_html/wp-includes/class-wp-hook.php(324): do_something()\n", 30 );

		$this->assertSame( 'broken', $this->verdict( 'Fatal error: Uncaught Error: Call to undefined function x() in /a.php:12' ) );
		$this->assertSame( 'broken', $this->verdict( "<br />\n<b>Fatal error</b>:  Uncaught Error: Call to undefined function x() in /home/my site/a.php:12\nStack trace:\n" . $trace . '  thrown in <b>/home/my site/a.php</b> on line <b>12</b><br />' ) );
		$this->assertSame( 'broken', $this->verdict( '<b>Fatal error</b>:  Allowed memory size of 1 bytes exhausted in <b>/a.php</b> on line <b>7</b>' ) );
		$this->assertSame( 'broken', $this->verdict( '<b>Parse error</b>:  syntax error, unexpected end of file in <b>/a.php</b> on line <b>7</b>' ) );
	}

	public function test_text_about_errors_is_not_broken() {
		$this->assertSame( 'ok', $this->verdict( '<h1>Fatal error: how to fix it in WordPress</h1><p>Open index.php and look around.</p>' ) );
		$this->assertSame( 'ok', $this->verdict( '<p>A parse error: usually a missing bracket in your theme.</p>' ) );
	}
}
