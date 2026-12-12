<?php
/**
 * Bounded public product selection for the shared frontend grid.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Product\ProductModule;
use Rameshwari\Core\Product\ProductRepository;

/** Builds the product list independently of the current viewer's capabilities. */
final class ProductGridQuery {

	/** Caps the work performed by one shortcode. */
	public const MAX_ITEMS = 8;

	/**
	 * Selects public products with an optional editorial category.
	 *
	 * @param int    $count    Number of cards requested.
	 * @param string $category Category ID or slug, or empty for all.
	 * @return array<int,\WP_Post>
	 */
	public function select( int $count, string $category ): array {
		$args = array(
			'post_type'           => ProductRepository::TYPE,
			'post_status'         => 'publish',
			'has_password'        => false,
			'posts_per_page'      => max( 1, min( self::MAX_ITEMS, $count ) ),
			'orderby'             => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'ignore_sticky_posts' => true,
			'no_found_rows'       => true,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Explicitly apply the canonical public rule for staff previews as well as guests.
			'meta_query'          => array( 'rj_public' => ProductModule::service()->public_visibility_clause() ),
		);

		if ( '' !== $category ) {
			$term = $this->category( $category );

			if ( null === $term ) {
				return array();
			}

			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- An indexed taxonomy restriction is the approved grid filter.
			$args['tax_query'] = array(
				array(
					'taxonomy' => 'rj_category',
					'field'    => 'term_id',
					'terms'    => array( $term->term_id ),
				),
			);
		}

		$query = new \WP_Query( $args );
		update_post_thumbnail_cache( $query );

		return array_values( array_filter( $query->posts, static fn( mixed $post ): bool => $post instanceof \WP_Post ) );
	}

	/**
	 * Resolves a category in the product taxonomy only.
	 *
	 * @param string $value Shortcode argument.
	 * @return \WP_Term|null
	 */
	private function category( string $value ): ?\WP_Term {
		$id   = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$term = is_int( $id ) ? get_term( $id, 'rj_category' ) : get_term_by( 'slug', $value, 'rj_category' );

		return $term instanceof \WP_Term ? $term : null;
	}
}
