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
				'count'                  => '6',
				'category'               => '',
				'layout'                 => 'grid',
				'slides_per_view'        => '4',
				'slides_per_view_tablet' => '3',
				'slides_per_view_mobile' => '2.2',
				'arrows'                 => true,
				'dots'                   => true,
				'loop'                   => false,
				'autoplay'               => false,
			),
			is_array( $attributes ) ? $attributes : array(),
			'rj_products'
		);
		$count  = filter_var( $params['count'], FILTER_VALIDATE_INT );
		$slug   = is_string( $params['category'] ) ? trim( $params['category'] ) : '';

		return $this->render( is_int( $count ) ? $count : 6, $slug, 'slider' === $params['layout'] ? $params : null );
	}

	/**
	 * Renders a bounded product grid for any frontend adapter.
	 *
	 * @param int                      $count    Maximum number of cards.
	 * @param string                   $category Category slug or ID.
	 * @param array<string,mixed>|null $slider   Slider options, or null for grid layout.
	 * @return string
	 */
	public function render( int $count = 6, string $category = '', ?array $slider = null ): string {
		$items = array();

		foreach ( $this->query->select( $count, $category ) as $product ) {
			$card = $this->cards->render( $product );

			if ( '' !== $card ) {
				$items[] = '<li>' . $card . '</li>';
			}
		}

		if ( array() === $items ) {
			return '<p class="rj-product-grid-empty">No products found.</p>';
		}

		wp_enqueue_style( 'rj-product-grid', plugins_url( 'assets/product-grid.css', RJ_FILE ), array(), RJ_VERSION );

		return null === $slider ? '<ul class="rj-product-grid" role="list">' . implode( '', $items ) . '</ul>' : $this->slider( $items, $slider );
	}

	/**
	 * Wraps the shared product cards in an independently controlled slider.
	 *
	 * @param array<int,string>   $items   Rendered product cards.
	 * @param array<string,mixed> $options Slider settings.
	 * @return string
	 */
	private function slider( array $items, array $options ): string {
		wp_enqueue_style( 'rj-product-slider', plugins_url( 'assets/product-slider.css', RJ_FILE ), array( 'rj-product-grid' ), RJ_VERSION );
		wp_enqueue_script( 'rj-product-slider', plugins_url( 'assets/product-slider.js', RJ_FILE ), array(), RJ_VERSION, true );

		$style    = '--rj-slides-desktop:' . self::slides( $options['slides_per_view'] ?? null, 4.0 ) .
			';--rj-slides-tablet:' . self::slides( $options['slides_per_view_tablet'] ?? null, 3.0 ) .
			';--rj-slides-mobile:' . self::slides( $options['slides_per_view_mobile'] ?? null, 2.2 );
		$autoplay = filter_var( $options['autoplay'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$loop     = filter_var( $options['loop'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$arrows   = filter_var( $options['arrows'] ?? true, FILTER_VALIDATE_BOOLEAN );
		$dots     = filter_var( $options['dots'] ?? true, FILTER_VALIDATE_BOOLEAN );
		$track_id = wp_unique_id( 'rj-product-slider-' );
		$controls = '';

		if ( $arrows ) {
			$controls .= '<button type="button" data-rj-slide-previous aria-controls="' . esc_attr( $track_id ) . '">' .
				esc_html__( 'Previous', 'rameshwari' ) . '</button>' .
				'<button type="button" data-rj-slide-next aria-controls="' . esc_attr( $track_id ) . '">' .
				esc_html__( 'Next', 'rameshwari' ) . '</button>';
		}

		if ( $autoplay ) {
			$controls .= '<button type="button" data-rj-slide-pause hidden>' . esc_html__( 'Pause slideshow', 'rameshwari' ) . '</button>';
		}

		if ( $dots ) {
			foreach ( array_keys( $items ) as $index ) {
				/* translators: %d: Product position in the slider. */
				$label     = sprintf( __( 'Show product %d', 'rameshwari' ), $index + 1 );
				$controls .= '<button type="button" data-rj-slide-position aria-controls="' . esc_attr( $track_id ) .
					'" aria-label="' . esc_attr( $label ) . '"><span aria-hidden="true"></span></button>';
			}
		}

		return '<section class="rj-product-slider" aria-label="' . esc_attr__( 'Product slider', 'rameshwari' ) .
			'" style="' . esc_attr( $style ) . '"' . ( $autoplay ? ' data-rj-autoplay' : '' ) . ( $loop ? ' data-rj-loop' : '' ) . '>' .
			'<ul class="rj-product-slider-track" role="list" tabindex="0" id="' . esc_attr( $track_id ) . '">' . implode( '', $items ) . '</ul>' .
			( '' === $controls ? '' : '<div class="rj-product-slider-controls" hidden>' . $controls . '</div>' ) . '</section>';
	}

	/**
	 * Normalizes the responsive number of visible slides, including a partial next card.
	 *
	 * @param mixed $value    Value from a shortcode or an adapter.
	 * @param float $fallback Default visible slides.
	 * @return float
	 */
	private static function slides( mixed $value, float $fallback ): float {
		$count = filter_var( $value, FILTER_VALIDATE_FLOAT );

		return is_float( $count ) ? max( 1.0, min( 6.0, $count ) ) : $fallback;
	}
}
