<?php
/**
 * Public product grid and shared card integration tests.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Tests\Integration\Frontend;

use Rameshwari\Core\Data\Capabilities;
use Rameshwari\Core\Data\Options;
use Rameshwari\Core\Frontend\ProductCardRenderer;
use Rameshwari\Core\Frontend\ProductGridQuery;
use Rameshwari\Core\Plugin;
use Rameshwari\Core\Product\ProductData;
use Rameshwari\Core\Product\ProductModule;
use WP_UnitTestCase;

/** Exercises the shortcode through WordPress and the established product services. */
final class ProductGridTest extends WP_UnitTestCase {

	/**
	 * Metal facet shared by the fixtures.
	 *
	 * @var int
	 */
	private int $metal;

	/**
	 * Purity facet shared by the fixtures.
	 *
	 * @var int
	 */
	private int $purity;

	/** Enables a real lab-only enquiry link and creates shared product facets. */
	public function set_up(): void {
		parent::set_up();
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the normal product registry after other integration tests.
		Capabilities::apply();
		$settings                  = (array) Options::defaults( 'rj_whatsapp' );
		$settings['active_number'] = '9876543210';
		update_option( 'rj_whatsapp', $settings );
		$this->metal  = self::factory()->term->create( array( 'taxonomy' => 'rj_metal' ) );
		$this->purity = self::factory()->term->create( array( 'taxonomy' => 'rj_purity' ) );
	}

	/**
	 * Public visibility and password restrictions apply to staff previews too.
	 *
	 * @return void
	 */
	public function test_staff_and_guests_see_only_public_published_unprotected_products(): void {
		$category = $this->category( 'rings' );
		$this->product( 'GRID-PUBLIC', $category );
		$hidden = $this->product( 'GRID-HIDDEN', $category, 'publish', 'hidden' );
		$this->product( 'GRID-ARCHIVED', $category, 'publish', 'archived' );
		$this->product( 'GRID-DRAFT', $category, 'draft' );
		$private  = $this->product( 'GRID-PRIVATE', $category );
		$password = $this->product( 'GRID-PASSWORD', $category );
		wp_update_post(
			array(
				'ID'          => $private,
				'post_status' => 'private',
			)
		);
		wp_update_post(
			array(
				'ID'            => $password,
				'post_password' => 'test-only',
			)
		);

		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'administrator' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			$html = do_shortcode( '[rj_products]' );
			$this->assertSame( 1, substr_count( $html, 'class="rj-product-card"' ) );
			$this->assertStringContainsString( 'GRID-PUBLIC', $html );
			$this->assertStringContainsString( 'WhatsApp Enquiry', $html );
			$this->assertStringNotContainsString( 'rj_nonce', $html );
			$this->assertStringNotContainsString( 'rj_intent', $html );
		}

		$card = Plugin::instance()?->container()->get( ProductCardRenderer::class );
		$this->assertInstanceOf( ProductCardRenderer::class, $card );
		$this->assertSame( '', $card->render( get_post( $hidden ) ) );
	}

	/**
	 * Category slugs and IDs restrict selection. Unknown categories stay empty.
	 *
	 * @return void
	 */
	public function test_category_and_limit_are_applied_by_the_query(): void {
		$rings = $this->category( 'rings' );
		$other = $this->category( 'pendants' );
		$this->product( 'GRID-PENDANT', $other );

		for ( $i = 1; $i <= ProductGridQuery::MAX_ITEMS + 2; ++$i ) {
			$this->product( 'GRID-RING-' . $i, $rings );
		}

		$by_slug = do_shortcode( '[rj_products category="rings" count="2"]' );
		$by_id   = do_shortcode( '[rj_products category="' . $rings . '" count="2"]' );
		$this->assertSame( $by_slug, $by_id );
		$this->assertSame( 2, substr_count( $by_slug, 'class="rj-product-card"' ) );
		$this->assertStringContainsString( 'GRID-RING-10', $by_slug );
		$this->assertStringNotContainsString( 'GRID-PENDANT', $by_slug );
		$this->assertStringContainsString( 'No products found.', do_shortcode( '[rj_products category="missing"]' ) );
		$this->assertSame( ProductGridQuery::MAX_ITEMS, substr_count( do_shortcode( '[rj_products count="1000"]' ), 'class="rj-product-card"' ) );
	}

	/**
	 * Creates a category with an editorial parent.
	 *
	 * @param string $slug Category slug.
	 * @return int
	 */
	private function category( string $slug ): int {
		$parent = self::factory()->term->create( array( 'taxonomy' => 'rj_category' ) );

		return self::factory()->term->create(
			array(
				'taxonomy' => 'rj_category',
				'parent'   => $parent,
				'slug'     => $slug,
			)
		);
	}

	/**
	 * Creates one product through the real write service.
	 *
	 * @param string $code       Product code.
	 * @param int    $category   Editorial category.
	 * @param string $status     Product status.
	 * @param string $visibility Catalogue visibility.
	 * @return int
	 */
	private function product( string $code, int $category, string $status = 'publish', string $visibility = 'public' ): int {
		$id = ProductModule::service()->save(
			ProductData::from_array(
				array(
					'code'       => $code,
					'name_en'    => 'Product ' . $code,
					'name_hi'    => 'आभूषण',
					'metal'      => array( $this->metal ),
					'purity'     => array( $this->purity ),
					'categories' => array( $category ),
					'status'     => $status,
					'visibility' => $visibility,
				)
			)
		);
		$this->assertIsInt( $id );

		return $id;
	}
}
