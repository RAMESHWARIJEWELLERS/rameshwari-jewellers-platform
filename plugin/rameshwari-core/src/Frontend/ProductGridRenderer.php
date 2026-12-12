<?php
/**
 * Renders the product grid and its shortcode.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

/** Uses one selection and one card renderer for frontend adapters. */
final class ProductGridRenderer {

	/**
	 * Sets the query and card rendering dependencies.
	 *
	 * @param ProductGridQuery    $query Public product selection.
	 * @param ProductCardRenderer $cards Shared card renderer.
	 */
	public function __construct( private ProductGridQuery $query, private ProductCardRenderer $cards ) {
	}

	/**
	 * Adapts [rj_products count="6" category="rings"] to the grid.
	 *
	 * @param array<string,mixed>|string $attributes Shortcode attributes.
	 * @return string
	 */
	public function shortcode( array|string $attributes ): string {
		$params = shortcode_atts(
			array(
				'count'    => '6',
				'category' => '',
			),
			is_array( $attributes ) ? $attributes : array(),
			'rj_products'
		);
		$count  = filter_var( $params['count'], FILTER_VALIDATE_INT );
		$slug   = is_string( $params['category'] ) ? trim( $params['category'] ) : '';

		return $this->render( is_int( $count ) ? $count : 6, $slug );
	}

	/**
	 * Renders a bounded product grid for any frontend adapter.
	 *
	 * @param int    $count    Maximum number of cards.
	 * @param string $category Category slug or ID.
	 * @return string
	 */
	public function render( int $count = 6, string $category = '' ): string {
		$items = '';

		foreach ( $this->query->select( $count, $category ) as $product ) {
			$card = $this->cards->render( $product );

			if ( '' !== $card ) {
				$items .= '<li>' . $card . '</li>';
			}
		}

		if ( '' === $items ) {
			return '<p class="rj-product-grid-empty">No products found.</p>';
		}

		wp_enqueue_style( 'rj-product-grid', plugins_url( 'assets/product-grid.css', RJ_FILE ), array(), RJ_VERSION );

		return '<ul class="rj-product-grid" role="list">' . $items . '</ul>';
	}
}
