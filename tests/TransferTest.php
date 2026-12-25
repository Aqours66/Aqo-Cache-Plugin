<?php
/**
 * Settings import: a bad or foreign file must not damage the settings the site has.
 */
class TransferTest extends SLC_TestCase {

	/** Saved settings (not override(), which would hide what apply() writes). */
	private function saved( array $values ) {
		update_option( SLC_Settings::OPTION, array_merge( array( 'cache_preload' => 0 ), $values ) );
		SLC_Settings::reset_cache();
	}

	private function parse( array $settings ) {
		return SLC_Transfer::parse( json_encode( array( 'settings' => $settings ) ) );
	}

	public function test_rejects_what_is_not_a_settings_file() {
		foreach ( array( '', '   ', 'not json', '"text"', '[1,2]', '{}', '{"nope":1}', null, array(), str_repeat( ' ', SLC_Transfer::MAX_BYTES ) . '{}' ) as $input ) {
			$this->assertFalse( SLC_Transfer::parse( $input ) );
		}
	}

	public function test_drops_secrets_unknown_keys_and_wrong_types() {
		$secrets = SLC_Settings::secret_keys();
		$this->assertNotEmpty( $secrets );
		$parsed = $this->parse(
			array(
				'cache_lifespan' => 5,
				'preload_limit'  => 'lots',
				'preload_order'  => 'random',
				'cache_enabled'  => array( 1 ),
				'made_up'        => 1,
				$secrets[0]      => 'stolen',
			)
		);
		$this->assertSame( array( 'cache_lifespan' => 5 ), $parsed['settings'] );
		$this->assertSame( 4, $parsed['ignored'] );
	}

	public function test_accepts_the_old_flat_format() {
		$this->assertSame( array( 'cache_lifespan' => 7 ), SLC_Transfer::parse( '{"cache_lifespan":7}' )['settings'] );
	}

	public function test_export_has_no_secrets_and_no_site_settings_unless_asked() {
		$secret = SLC_Settings::secret_keys()[0];
		$this->saved( array( $secret => 'TOP-SECRET', 'cdn_url' => 'https://cdn.example.test' ) );
		foreach ( array( false, true ) as $with_site ) {
			$json = SLC_Transfer::to_json( SLC_Transfer::build( $with_site ) );
			$this->assertStringNotContainsString( 'TOP-SECRET', $json );
			$this->assertSame( $with_site, array_key_exists( 'cdn_url', SLC_Transfer::parse( $json )['settings'] ) );
		}
	}

	public function test_importing_this_sites_own_export_changes_nothing() {
		$this->saved( array( 'cache_lifespan' => 3, 'cdn_url' => 'https://cdn.example.test' ) );
		$plan = SLC_Transfer::plan( SLC_Transfer::parse( SLC_Transfer::to_json( SLC_Transfer::build( true ) ) ) );
		$this->assertSame( array(), $plan['rows'] );
		$this->assertGreaterThan( 0, $plan['same'] );
	}

	public function test_site_settings_are_not_ticked_by_default() {
		$this->saved( array( 'cache_lifespan' => 3 ) );
		$plan = SLC_Transfer::plan( $this->parse( array( 'cache_lifespan' => 9, 'cdn_url' => 'https://other.example' ) ) );
		$this->assertSame( array( 'cache_lifespan' ), SLC_Transfer::default_keys( $plan ) );
		$this->assertEqualsCanonicalizing( array( 'cache_lifespan', 'cdn_url' ), SLC_Transfer::default_keys( $plan, true ) );
	}

	public function test_apply_changes_only_ticked_keys_keeps_secrets_and_can_be_undone() {
		$secret = SLC_Settings::secret_keys()[0];
		$this->saved( array( 'cache_lifespan' => 3, 'preload_limit' => 100, $secret => 'mine' ) );

		$this->assertSame( 1, SLC_Transfer::apply( array( 'cache_lifespan' => 9, 'preload_limit' => 5, $secret => 'theirs' ), array( 'cache_lifespan' ) ) );
		$this->assertSame( 9, SLC_Settings::get( 'cache_lifespan' ) );
		$this->assertSame( 100, SLC_Settings::get( 'preload_limit' ) );
		$this->assertSame( 'mine', SLC_Settings::get( $secret ) );

		$this->assertTrue( SLC_Snapshots::restore( SLC_Snapshots::all()[0]['id'] ) );
		$this->assertSame( 3, SLC_Settings::get( 'cache_lifespan' ) );
		$this->assertSame( 'mine', SLC_Settings::get( $secret ) );
	}

	public function test_apply_with_nothing_ticked_saves_nothing() {
		$this->saved( array( 'cache_lifespan' => 3 ) );
		$before = $GLOBALS['slc_options'];
		$this->assertSame( 0, SLC_Transfer::apply( array( 'cache_lifespan' => 9 ), array() ) );
		$this->assertSame( $before, $GLOBALS['slc_options'] );
	}

	public function test_a_stashed_file_is_only_for_the_user_who_uploaded_it() {
		$GLOBALS['slc_user'] = 1;
		$id = SLC_Transfer::stash( array( 'settings' => array( 'cache_lifespan' => 9 ) ) );
		$this->assertNotNull( SLC_Transfer::fetch( $id ) );
		$GLOBALS['slc_user'] = 2;
		$this->assertNull( SLC_Transfer::fetch( $id ) );
		$GLOBALS['slc_user'] = 1;
		SLC_Transfer::forget( $id );
		$this->assertNull( SLC_Transfer::fetch( $id ) );
	}

	public function test_apply_request_needs_permission() {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'wp_die' );
		SLC_Transfer::handle_apply();
	}

	public function test_text_off_and_false_do_not_switch_a_setting_on() {
		$this->saved( array( 'cache_lock' => 0 ) );
		foreach ( array( 'off', 'false' ) as $text ) {
			$plan = SLC_Transfer::plan( $this->parse( array( 'cache_lock' => $text ) ) );
			$this->assertSame( array(), $plan['rows'], $text );
			$this->assertSame( 1, $plan['same'] );
		}
		$this->saved( array( 'cache_lock' => 1 ) );
		SLC_Transfer::apply( array( 'cache_lock' => 'off' ), array( 'cache_lock' ) );
		$this->assertSame( 0, SLC_Settings::get( 'cache_lock' ) );
	}
}
