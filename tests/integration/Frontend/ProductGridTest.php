<?php
/**
 * Public product grid and shared card integration tests.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Tests\Integration\Frontend;

use Rameshwari\Core\Category\CategoryRepository;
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
		$this->set_permalink_structure( '/%postname%/' );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the normal product registry after other integration tests.
		get_taxonomy( 'rj_category' )?->add_rewrite_rules();
		flush_rewrite_rules( false );
		Capabilities::apply();
		$settings                  = (array) Options::defaults( 'rj_whatsapp' );
		$settings['active_number'] = '9876543210';
		update_option( 'rj_whatsapp', $settings );
		$this->metal  = self::factory()->term->create(
			array(
				'taxonomy' => 'rj_metal',
				'slug'     => 'lab-grid-metal',
			)
		);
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
	 * Slider and grid share the same cards and public category selection.
	 *
	 * @return void
	 */
	public function test_slider_reuses_public_cards_and_supports_responsive_controls(): void {
		$rings = $this->category( 'slider-rings' );
		$this->product( 'SLIDER-PUBLIC', $rings );
		$this->product( 'SLIDER-HIDDEN', $rings, 'publish', 'hidden' );
		$this->product( 'SLIDER-DRAFT', $rings, 'draft' );
		$this->product( 'SLIDER-OTHER', $this->category( 'slider-other' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$grid   = do_shortcode( '[rj_products category="slider-rings"]' );
		$slider = do_shortcode( '[rj_products layout="slider" category="slider-rings" slides_per_view="99" slides_per_view_mobile="1.5"]' );
		$this->assertSame( 1, substr_count( $slider, 'class="rj-product-card"' ) );
		$this->assertStringContainsString( 'SLIDER-PUBLIC', $slider );
		$this->assertStringContainsString( 'WhatsApp Enquiry', $slider );
		$this->assertStringNotContainsString( 'SLIDER-HIDDEN', $slider );
		$this->assertStringNotContainsString( 'SLIDER-DRAFT', $slider );
		$this->assertStringNotContainsString( 'SLIDER-OTHER', $slider );
		$match = array();
		$this->assertSame( 1, preg_match( '#<article class="rj-product-card".*?</article>#s', $grid, $match ) );
		$this->assertStringContainsString( $match[0], $slider );
		$this->assertStringContainsString( '--rj-slides-desktop:6', $slider );
		$this->assertStringContainsString( '--rj-slides-mobile:1.5', $slider );
		$this->assertStringContainsString( 'data-rj-slide-next', $slider );
		$this->assertStringContainsString( 'data-rj-slide-position', $slider );
		$this->assertStringNotContainsString( 'data-rj-autoplay', $slider );
		$this->assertStringNotContainsString( 'rj-product-slider', $grid );

		$manual = do_shortcode( '[rj_products layout="slider" category="slider-rings" arrows="0" dots="0" loop="1" autoplay="1"]' );
		$this->assertStringNotContainsString( 'data-rj-slide-next', $manual );
		$this->assertStringNotContainsString( 'data-rj-slide-position', $manual );
		$this->assertStringContainsString( 'data-rj-loop', $manual );
		$this->assertStringContainsString( 'data-rj-autoplay', $manual );
		$this->assertStringContainsString( 'data-rj-slide-pause', $manual );
		$this->assertSame(
			do_shortcode( '[rj_products category="missing"]' ),
			do_shortcode( '[rj_products layout="slider" category="missing"]' )
		);
	}

	/**
	 * The native facet route and the shortcode use the same public selection.
	 *
	 * @return void
	 */
	public function test_facet_resolver_keeps_category_identity_and_product_visibility(): void {
		$facet = get_term( $this->metal, 'rj_metal' );
		$this->assertInstanceOf( \WP_Term::class, $facet );
		$resolver = $this->category( 'facet-metals' );
		update_term_meta(
			$resolver,
			'_rj_resolver',
			array(
				'tax'  => 'rj_metal',
				'slug' => $facet->slug,
			)
		);

		$rings    = $this->category( 'facet-rings' );
		$matching = $this->product( 'FACET-MATCH', $rings );
		$this->product( 'FACET-DRAFT', $rings, 'draft' );
		$this->product( 'FACET-HIDDEN', $rings, 'publish', 'hidden' );
		$this->product( 'FACET-ARCHIVE', $rings, 'publish', 'archived' );
		wp_update_post(
			array(
				'ID'            => $this->product( 'FACET-PASSWORD', $rings ),
				'post_password' => 'fixture',
			)
		);
		wp_update_post(
			array(
				'ID'          => $this->product( 'FACET-PRIVATE', $rings ),
				'post_status' => 'private',
			)
		);
		$this->metal = self::factory()->term->create( array( 'taxonomy' => 'rj_metal' ) );
		$this->product( 'FACET-OTHER', $rings );

		$url = get_term_link( $resolver, 'rj_category' );
		$this->assertIsString( $url );
		$this->assertStringContainsString( '/c/', $url );

		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'administrator' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			$this->go_to( $url );
			$this->assertTrue( is_tax( 'rj_category' ), (string) wp_json_encode( $GLOBALS['wp_query']->query_vars ) );
			$this->assertSame( $resolver, get_queried_object_id() );
			$this->assertSame( array( $matching ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
			$html = do_shortcode( '[rj_products category="facet-metals"]' );
			$this->assertSame( 1, substr_count( $html, 'class="rj-product-card"' ) );
			$this->assertStringContainsString( 'FACET-MATCH', $html );
			$this->assertStringContainsString( 'WhatsApp Enquiry', $html );
		}
	}

	/**
	 * A union preserves native pagination and returns 404 for unavailable archives.
	 *
	 * @return void
	 */
	public function test_union_archive_paginates_and_empty_or_broken_resolvers_return_404(): void {
		update_option( 'posts_per_page', 1 );
		$first      = $this->category( 'union-rings' );
		$second     = $this->category( 'union-pendants' );
		$resolver   = $this->category( 'union-selection' );
		$repository = new CategoryRepository();
		update_term_meta(
			$resolver,
			'_rj_resolver',
			array(
				'paths' => array( $repository->path_of( $first ), $repository->path_of( $second ) ),
				'terms' => array( $first, $second ),
			)
		);
		$url = get_term_link( $resolver, 'rj_category' );
		$this->assertIsString( $url );
		$this->go_to( $url );
		$this->assertTrue( is_404() );

		$a = $this->product( 'UNION-FIRST', $first );
		$b = $this->product( 'UNION-SECOND', $second );
		wp_set_object_terms( $b, $first, 'rj_category', true );
		$this->product( 'UNION-OUTSIDE', $this->category( 'union-outside' ) );

		$this->go_to( $url );
		$this->assertFalse( is_404(), (string) wp_json_encode( $GLOBALS['wp_query']->query_vars ) );
		$this->assertSame( 2, (int) $GLOBALS['wp_query']->found_posts );
		$this->assertSame( 2, $GLOBALS['wp_query']->max_num_pages );
		$this->assertSame( array( $b ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		$this->go_to( trailingslashit( $url ) . 'page/2/' );
		$this->assertSame( array( $a ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		$this->go_to( trailingslashit( $url ) . 'page/3/' );
		$this->assertTrue( is_404() );

		$html = do_shortcode( '[rj_products category="' . $resolver . '"]' );
		$this->assertSame( 2, substr_count( $html, 'class="rj-product-card"' ) );
		$this->assertStringNotContainsString( 'UNION-OUTSIDE', $html );

		wp_delete_term( $second, 'rj_category' );
		$this->go_to( $url );
		$this->assertTrue( is_404() );
		$this->assertSame( array(), $GLOBALS['wp_query']->posts );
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
