<?php
class NewFeaturesTest extends PHPUnit\Framework\TestCase {

	public function test_hero_background_per_screen_size() {
		$css  = '.elementor-5 .elementor-element.elementor-element-abc:not(.elementor-motion-effects-element-type-background){background-image:url("../img/big.jpg");}'
			. '@media(max-width:767px){.elementor-5 .elementor-element.elementor-element-abc{background-image:url("https://x.test/small.jpg");}}'
			. '.elementor-element-abc > .elementor-background-overlay{background-image:url("overlay.png");}';
		$html = '<html><head><link rel="stylesheet" href="https://x.test/css/post.css?v=1"></head><body><div class="e-parent" data-id="abc"></div></body></html>';
		$out  = SLC_HeroBg::apply( $html, function () use ( $css ) {
			return $css;
		} );
		$this->assertStringContainsString( 'href="https://x.test/img/big.jpg" fetchpriority="high" media="(min-width: 768px)"', $out );
		$this->assertStringContainsString( 'href="https://x.test/small.jpg" fetchpriority="high" media="(max-width: 767px)"', $out );
		$this->assertStringNotContainsString( 'overlay.png', $out );
	}

	public function test_asset_rules_by_path() {
		$rules = array( '/a/' => array( 'css:one' ), '/a/*' => array( 'js:two' ) );
		$this->assertSame( array( 'css:one', 'js:two' ), SLC_Assets::for_path( $rules, '/a/' ) );
		$this->assertSame( array( 'js:two' ), SLC_Assets::for_path( $rules, '/a/b/' ) );
		$this->assertSame( array(), SLC_Assets::for_path( $rules, '/c/' ) );
	}

	public function test_browser_reports_switch_nothing_off_by_default() {
		$this->assertSame( 0, SLC_Settings::defaults()['guard_auto'] );
	}
}
