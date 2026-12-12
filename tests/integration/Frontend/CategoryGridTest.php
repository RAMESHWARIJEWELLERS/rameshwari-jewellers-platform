<?php
/**
 * Integration coverage for the public category grid.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Tests\Integration\Frontend;

use Rameshwari\Core\Frontend\CategoryGridRenderer;
use Rameshwari\Core\Plugin;
use WP_UnitTestCase;

/** Uses real categories and canonical URLs through the shortcode and renderer. */
final class CategoryGridTest extends WP_UnitTestCase {

	/**
	 * Restores the category registry and native category permalinks.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Use production registries.
		get_taxonomy( 'rj_category' )?->add_rewrite_rules();
		flush_rewrite_rules( false );
	}

	/**
	 * Hidden branches stay hidden for both guests and staff.
	 *
	 * @return void
	 */
	public function test_public_tree_order_depth_and_links_are_shared(): void {
		$parent   = $this->term( 'grid-jewellery' );
		$last     = $this->term( 'grid-rings', $parent );
		$first    = $this->term( 'grid-earrings', $parent );
		$nested   = $this->term( 'grid-studs', $first );
		$hidden   = $this->term( 'grid-hidden', $parent );
		$descends = $this->term( 'grid-hidden-child', $hidden );
		update_term_meta( $last, '_rj_order', 2 );
		update_term_meta( $first, '_rj_order', 1 );
		update_term_meta( $hidden, '_rj_visible', false );
		$first_url = get_term_link( $first, 'rj_category' );
		$last_url  = get_term_link( $last, 'rj_category' );
		$this->assertSame( home_url( '/c/grid-jewellery/grid-earrings/' ), $first_url );
		$this->assertIsString( $last_url );

		$renderer = Plugin::instance()?->container()->get( CategoryGridRenderer::class );
		$this->assertInstanceOf( CategoryGridRenderer::class, $renderer );

		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'administrator' ) ) ) as $id ) {
			wp_set_current_user( $id );
			$html = do_shortcode( '[rj_categories parent="grid-jewellery"]' );
			$this->assertSame( $html, $renderer->render( array( 'parent' => $parent ) ) );
			$this->assertSame( 2, substr_count( $html, 'class="rj-category-card"' ) );
			$this->assertLessThan( strpos( $html, $last_url ), strpos( $html, $first_url ) );
			$this->assertStringNotContainsString( (string) get_term_link( $nested, 'rj_category' ), $html );

			$html = do_shortcode( '[rj_categories parent="grid-jewellery" depth="2" layout="slider"]' );
			$this->assertStringContainsString( 'rj-category-grid--slider', $html );
			$this->assertSame( 3, substr_count( $html, 'class="rj-category-card"' ) );
			$this->assertStringContainsString( 'grid-earrings/grid-studs/', $html );
			$this->assertStringNotContainsString( 'grid-hidden', $html );
			$this->assertStringContainsString( 'No categories found.', $renderer->render( array( 'parent' => $hidden ) ) );
			$this->assertStringContainsString( 'No categories found.', $renderer->render( array( 'parent' => $descends ) ) );
			$this->assertStringContainsString( 'No categories found.', do_shortcode( '[rj_categories parent="missing/grid"]' ) );
		}
	}

	/**
	 * Featured and count controls read stored values, including real zero.
	 *
	 * @return void
	 */
	public function test_featured_and_count_controls_use_the_stored_meta(): void {
		$root    = $this->term( 'grid-counts' );
		$main    = $this->term( 'grid-featured-full', $root );
		$empty   = $this->term( 'grid-featured-empty', $root );
		$unknown = $this->term( 'grid-featured-unknown', $root );
		$other   = $this->term( 'grid-regular', $root );

		foreach ( array( $main, $empty, $unknown ) as $term ) {
			update_term_meta( $term, '_rj_featured', true );
		}

		update_term_meta( $main, '_rj_name_en', 'Earrings & Rings' );
		update_term_meta( $main, '_rj_name_hi', 'झुमके' );
		update_term_meta( $main, '_rj_count_deep', 1 );
		update_term_meta( $empty, '_rj_count_deep', 0 );
		update_term_meta( $other, '_rj_count_deep', 5 );

		$html = do_shortcode( '[rj_categories parent="grid-counts" featured_only="1" hide_empty="yes" show_count="true" show_hindi="1" columns="999"]' );
		$this->assertSame( 1, substr_count( $html, 'class="rj-category-card"' ) );
		$this->assertStringContainsString( 'Earrings &amp; Rings', $html );
		$this->assertStringContainsString( 'lang="hi">झुमके', $html );
		$this->assertStringContainsString( '>1 product<', $html );
		$this->assertStringContainsString( '--rj-category-columns:6', $html );
		$this->assertStringNotContainsString( 'grid-regular', $html );

		$html = do_shortcode( '[rj_categories parent="grid-counts" featured_only="true" show_count="true" layout="slider"]' );
		$this->assertSame( 3, substr_count( $html, 'class="rj-category-card"' ) );
		$this->assertSame( 2, substr_count( $html, 'class="rj-category-card-count"' ) );
		$this->assertStringContainsString( '>0 products<', $html );
		$this->assertStringNotContainsString( 'झुमके', $html );
	}

	/**
	 * Shortcode output remains bounded even when an editor requests every item.
	 *
	 * @return void
	 */
	public function test_shortcode_card_limit(): void {
		$root = $this->term( 'grid-cap' );

		for ( $i = 1; $i <= 13; ++$i ) {
			$this->term( 'grid-cap-' . $i, $root );
		}

		$html = do_shortcode( '[rj_categories parent="grid-cap" count="1000"]' );
		$this->assertSame( 12, substr_count( $html, 'class="rj-category-card"' ) );
	}

	/**
	 * Creates an editorial category fixture through WordPress.
	 *
	 * @param string $slug Category slug.
	 * @param int    $parent_id Parent term ID.
	 * @return int
	 */
	private function term( string $slug, int $parent_id = 0 ): int {
		return self::factory()->term->create(
			array(
				'taxonomy' => 'rj_category',
				'name'     => $slug,
				'slug'     => $slug,
				'parent'   => $parent_id,
			)
		);
	}
}
