<?php
/**
 * Product gallery integration coverage.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Tests\Integration\Frontend;

use Rameshwari\Core\Frontend\ProductGalleryRenderer;
use Rameshwari\Core\Plugin;
use Rameshwari\Core\Product\ProductData;
use Rameshwari\Core\Product\ProductModule;
use WP_UnitTestCase;

/** Verifies the shared product renderer and native content adapter. */
final class ProductGalleryTest extends WP_UnitTestCase {

	/**
	 * Uses native product and featured-image support.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Register the real product and media modules.
	}

	/**
	 * The shared gallery preserves order and keeps catalogue cards out of scope.
	 *
	 * @return void
	 */
	public function test_native_product_content_has_one_ordered_gallery(): void {
		$id     = $this->product();
		$front  = $this->photo( 'front.jpg' );
		$side   = $this->photo( 'side.jpg' );
		$detail = $this->photo( 'detail.jpg' );
		update_post_meta( $id, '_thumbnail_id', $front );
		update_post_meta( $id, '_rj_gallery', array( $detail, $front, $side ) );

		$this->go_to( home_url( '/?post_type=rj_product&p=' . $id ) );
		$this->assertTrue( is_singular( 'rj_product' ) );
		$GLOBALS['wp_query']->the_post();
		$html = apply_filters( 'the_content', 'Existing product description' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the native frontend adapter.
		$this->assertSame( 3, substr_count( $html, 'class="rj-gallery-slide"' ) );
		$this->assertSame( 3, substr_count( $html, 'class="rj-gallery-thumb"' ) );
		$this->assertMatchesRegularExpression( '#front\.jpg.*detail\.jpg.*side\.jpg#s', $html );
		$this->assertStringContainsString( 'Existing product description', $html );
		$this->assertStringNotContainsString( 'rj-product-gallery', do_shortcode( '[rj_products]' ) );
		$this->assertTrue( wp_script_is( 'rj-product-gallery' ) );
	}

	/**
	 * Single-cover and restricted products keep their existing public behaviour.
	 *
	 * @return void
	 */
	public function test_restricted_products_and_cover_only_path(): void {
		$gallery = Plugin::instance()?->container()->get( ProductGalleryRenderer::class );
		$this->assertInstanceOf( ProductGalleryRenderer::class, $gallery );
		$id    = $this->product();
		$front = $this->photo( 'cover.jpg' );
		update_post_meta( $id, '_thumbnail_id', $front );
		$this->assertSame( '', $gallery->render( $id, true ) );
		$this->assertSame( 1, substr_count( $gallery->render( $id ), 'class="rj-gallery-slide"' ) );
		$this->assertSame( '', $gallery->render( 0 ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_post_meta( $id, '_rj_gallery', array( $this->photo( 'detail.jpg' ) ) );
		$unavailable = array();
		foreach ( array( 'hidden', 'archived' ) as $visibility ) {
			update_post_meta( $id, '_rj_visibility', $visibility );
			$unavailable[] = $gallery->render( $id );
		}

		update_post_meta( $id, '_rj_visibility', 'public' );
		wp_update_post(
			array(
				'ID'            => $id,
				'post_password' => 'fixture',
			)
		);
		$unavailable[] = $gallery->render( $id );
		$this->assertSame( array( '', '', '' ), $unavailable );
	}

	/**
	 * Publishes a fixture with the required product facets.
	 *
	 * @return int
	 */
	private function product(): int {
		$root     = self::factory()->term->create( array( 'taxonomy' => 'rj_category' ) );
		$category = self::factory()->term->create(
			array(
				'taxonomy' => 'rj_category',
				'parent'   => $root,
			)
		);
		$id       = ProductModule::service()->save(
			ProductData::from_array(
				array(
					'code'       => 'GALLERY-NATH',
					'name_en'    => 'Nath gallery fixture',
					'name_hi'    => 'नथ',
					'metal'      => array( self::factory()->term->create( array( 'taxonomy' => 'rj_metal' ) ) ),
					'purity'     => array( self::factory()->term->create( array( 'taxonomy' => 'rj_purity' ) ) ),
					'categories' => array( $category ),
					'status'     => 'publish',
				)
			)
		);
		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * Registers a local attachment with dimensions for image markup.
	 *
	 * @param string $filename Fixture image name.
	 * @return int
	 */
	private function photo( string $filename ): int {
		$id = self::factory()->attachment->create(
			array(
				'post_mime_type' => 'image/jpeg',
				'guid'           => home_url( '/wp-content/uploads/' . $filename ),
			)
		);
		update_post_meta( $id, '_wp_attached_file', $filename );
		wp_update_attachment_metadata(
			$id,
			array(
				'file'   => $filename,
				'width'  => 640,
				'height' => 480,
			)
		);

		return $id;
	}
}
