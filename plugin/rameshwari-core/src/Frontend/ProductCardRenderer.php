<?php
/**
 * Shared public product card.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Product\ProductRepository;

/** Renders a card for public catalog surfaces. */
final class ProductCardRenderer {

	/**
	 * Reuses the Stage 13 enquiry renderer.
	 *
	 * @param EnquiryRenderer $enquiry Product enquiry action.
	 */
	public function __construct( private EnquiryRenderer $enquiry ) {
	}

	/**
	 * Renders an escaped product card, or an empty string for an unavailable item.
	 *
	 * @param \WP_Post $product Product post.
	 * @return string
	 */
	public function render( \WP_Post $product ): string {
		if ( ProductRepository::TYPE !== $product->post_type || 'publish' !== $product->post_status || '' !== $product->post_password ) {
			return '';
		}

		$id         = $product->ID;
		$visibility = (string) get_post_meta( $id, '_rj_visibility', true );

		if ( '' !== $visibility && 'public' !== $visibility ) {
			return '';
		}

		$url = get_permalink( $product );

		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}

		$code = (string) get_post_meta( $id, '_rj_code', true );
		$name = get_the_title( $product );

		return '<article class="rj-product-card"><a class="rj-product-card-details" href="' . esc_url( $url ) . '">' .
			wp_kses_post( get_the_post_thumbnail( $product, 'medium', array( 'class' => 'rj-product-card-image' ) ) ) .
			'<h3 class="rj-product-card-title">' . esc_html( $name ) . '</h3></a>' .
			( '' === $code ? '' : '<p class="rj-product-card-code">' . esc_html( $code ) . '</p>' ) .
			$this->enquiry->render( $id ) . '</article>';
	}
}
