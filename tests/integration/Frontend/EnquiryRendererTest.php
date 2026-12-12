<?php
/**
 * Stage 13 public enquiry markup against the registered product module.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Tests\Integration\Frontend;

use Rameshwari\Core\Data\Options;
use Rameshwari\Core\Frontend\EnquiryRenderer;
use Rameshwari\Core\Product\ProductData;
use Rameshwari\Core\Product\ProductModule;
use WP_UnitTestCase;

/** Exercises the shortcode with the real resolver and WhatsApp engine. */
final class EnquiryRendererTest extends WP_UnitTestCase {

	/** Restores the registry and gives the engine a lab-only number. */
	public function set_up(): void {
		parent::set_up();

		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Restores normal product registration in the shared test process.
		$settings                  = (array) Options::defaults( 'rj_whatsapp' );
		$settings['active_number'] = '9876543210';
		update_option( 'rj_whatsapp', $settings );
	}

	/**
	 * Tests the fallback link and cacheable shortcode markup.
	 *
	 * @return void
	 */
	public function test_cached_markup_contains_no_capture_credentials(): void {
		$id   = $this->product( 'publish', 'public' );
		$html = $this->shortcode( $id );

		$this->assertStringContainsString( 'WhatsApp Enquiry', $html );
		$this->assertStringContainsString( 'https://wa.me/919876543210', $html );
		$this->assertStringContainsString( EnquiryRenderer::FIELDS_ACTION, $html );
		$this->assertStringContainsString( 'admin-post.php', $html );
		$this->assertStringNotContainsString( 'rj_nonce', $html );
		$this->assertStringNotContainsString( 'rj_intent', $html );
		$this->assertTrue( wp_script_is( 'rj-product-enquiry', 'enqueued' ) );
	}

	/**
	 * The existing public resolver keeps unpublished and hidden items private.
	 *
	 * @return void
	 */
	public function test_shortcode_hides_drafts_hidden_products_and_invalid_ids(): void {
		$this->assertSame( '', $this->shortcode( $this->product( 'draft', 'public' ) ) );
		$this->assertSame( '', $this->shortcode( $this->product( 'publish', 'hidden' ) ) );
		$this->assertSame( '', do_shortcode( '[rj_whatsapp id="-1"]' ) );
		$this->assertSame( '', $this->shortcode( self::factory()->post->create() ) );
	}

	/**
	 * Creates a product through the Stage 11 write path.
	 *
	 * @param string $status     Product status.
	 * @param string $visibility Product visibility.
	 * @return int
	 */
	private function product( string $status, string $visibility ): int {
		$root = self::factory()->term->create( array( 'taxonomy' => 'rj_category' ) );
		$leaf = self::factory()->term->create(
			array(
				'taxonomy' => 'rj_category',
				'parent'   => $root,
			)
		);
		$id   = ProductModule::service()->save(
			ProductData::from_array(
				array(
					'code'       => 'RJ-ENQUIRY-' . $root,
					'name_en'    => 'Lab ring',
					'name_hi'    => 'अंगूठी',
					'metal'      => array( self::factory()->term->create( array( 'taxonomy' => 'rj_metal' ) ) ),
					'purity'     => array( self::factory()->term->create( array( 'taxonomy' => 'rj_purity' ) ) ),
					'categories' => array( $leaf ),
					'status'     => $status,
					'visibility' => $visibility,
				)
			)
		);
		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * Renders one explicit product on a normal WordPress page.
	 *
	 * @param int $id Product ID.
	 * @return string
	 */
	private function shortcode( int $id ): string {
		return do_shortcode( '[rj_whatsapp id="' . $id . '"]' );
	}
}
