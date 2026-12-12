<?php
/**
 * Shared category grid, slider and shortcode.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Category\CategoryRepository;
use Rameshwari\Core\Category\TreeNode;

/** Renders the same category cards for WordPress and subsequent frontend adapters. */
final class CategoryGridRenderer {

	/**
	 * Uses the public tree and existing category metadata.
	 *
	 * @param CategoryGridQuery  $query Category selection.
	 * @param CategoryRepository $repository Category metadata reader.
	 */
	public function __construct( private CategoryGridQuery $query, private CategoryRepository $repository ) {
	}

	/**
	 * Adapts [rj_categories] to the shared renderer.
	 *
	 * @param array<string,mixed>|string $attributes Shortcode attributes.
	 * @return string
	 */
	public function shortcode( array|string $attributes ): string {
		return $this->render( is_array( $attributes ) ? $attributes : array() );
	}

	/**
	 * Renders a grid or a horizontal slider using the same source and cards.
	 *
	 * @param array<string,mixed> $options Frontend category grid options.
	 * @return string
	 */
	public function render( array $options = array() ): string {
		$parent = $options['parent'] ?? '';
		$nodes  = $this->query->select(
			is_string( $parent ) || is_int( $parent ) ? trim( (string) $parent ) : '',
			self::integer( $options['depth'] ?? null, 1 ),
			self::integer( $options['count'] ?? null, 6 ),
			filter_var( $options['featured_only'] ?? false, FILTER_VALIDATE_BOOLEAN ),
			filter_var( $options['hide_empty'] ?? false, FILTER_VALIDATE_BOOLEAN )
		);

		if ( array() === $nodes ) {
			return '<p class="rj-category-grid-empty">' . esc_html__( 'No categories found.', 'rameshwari' ) . '</p>';
		}

		$layout     = 'slider' === ( $options['layout'] ?? '' ) ? 'slider' : 'grid';
		$columns    = max( 1, min( 6, self::integer( $options['columns'] ?? null, 4 ) ) );
		$image      = $options['image_style'] ?? 'natural';
		$image      = is_string( $image ) && in_array( $image, array( 'none', 'natural', 'square', 'landscape' ), true ) ? $image : 'natural';
		$show_count = filter_var( $options['show_count'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$show_hindi = filter_var( $options['show_hindi'] ?? false, FILTER_VALIDATE_BOOLEAN );
		$images     = 'none' === $image ? array() : $this->images( $nodes );
		$items      = '';

		foreach ( $nodes as $node ) {
			$items .= $this->card( $node, $images[ $node->term_id() ] ?? 0, $show_count, $show_hindi );
		}

		if ( '' === $items ) {
			return '<p class="rj-category-grid-empty">' . esc_html__( 'No categories found.', 'rameshwari' ) . '</p>';
		}

		wp_enqueue_style( 'rj-category-grid', plugins_url( 'assets/category-grid.css', RJ_FILE ), array(), RJ_VERSION );

		return '<ul class="rj-category-grid rj-category-grid--' . esc_attr( $layout ) . ' rj-category-grid--image-' . esc_attr( $image ) .
			'" style="--rj-category-columns:' . esc_attr( (string) $columns ) . '" role="list">' . $items . '</ul>';
	}

	/**
	 * Primes attachment posts and size metadata for the selected cards in a batch.
	 *
	 * @param array<int,TreeNode> $nodes Selected categories.
	 * @return array<int,int>
	 */
	private function images( array $nodes ): array {
		$images = array();

		foreach ( $nodes as $node ) {
			$id    = $node->term_id();
			$image = (int) $this->repository->get_meta( $id, '_rj_image_id' );

			if ( 0 < $image ) {
				$images[ $id ] = $image;
			}
		}

		if ( array() !== $images ) {
			$attachments = get_posts(
				array(
					'post_type'              => 'attachment',
					'post_status'            => 'inherit',
					'post__in'               => array_values( array_unique( $images ) ),
					'posts_per_page'         => count( $images ),
					'update_post_term_cache' => false,
				)
			);
			$images      = array_intersect( $images, wp_list_pluck( $attachments, 'ID' ) );
		}

		return $images;
	}

	/**
	 * Renders one linked category card using the native taxonomy URL.
	 *
	 * @param TreeNode $node       Category.
	 * @param int      $image      Attachment ID.
	 * @param bool     $show_count Show the stored product count.
	 * @param bool     $show_hindi Show the Hindi name alongside the primary label.
	 * @return string
	 */
	private function card( TreeNode $node, int $image, bool $show_count, bool $show_hindi ): string {
		$id  = $node->term_id();
		$url = get_term_link( $id, CategoryRepository::TAXONOMY );

		if ( is_wp_error( $url ) ) {
			return '';
		}

		$term  = get_term( $id, CategoryRepository::TAXONOMY );
		$name  = '' !== $node->name_en() ? $node->name_en() : ( $term instanceof \WP_Term ? $term->name : $node->slug() );
		$hindi = $node->name_hi();
		$count = $show_count ? $this->query->stored_count( $id ) : null;
		$photo = 0 < $image ? wp_get_attachment_image( $image, 'medium', false, array( 'alt' => '' ) ) : '';
		$label = $show_hindi && '' !== $hindi && $hindi !== $name
			? '<span class="rj-category-card-hindi" lang="hi">' . esc_html( $hindi ) . '</span>'
			: '';
		$total = null === $count ? '' : '<span class="rj-category-card-count">' . esc_html(
			sprintf(
				/* translators: %s: Number of products in the category. */
				_n( '%s product', '%s products', $count, 'rameshwari' ),
				number_format_i18n( $count )
			)
		) . '</span>';

		return '<li class="rj-category-card"><a href="' . esc_url( $url ) . '">' .
			wp_kses_post( $photo ) . '<span class="rj-category-card-title">' . esc_html( $name ) . '</span>' .
			$label . $total . '</a></li>';
	}

	/**
	 * Normalizes an integer control from an editor or shortcode.
	 *
	 * @param mixed $value    Provided control value.
	 * @param int   $fallback Fallback for invalid input.
	 * @return int
	 */
	private static function integer( mixed $value, int $fallback ): int {
		$number = filter_var( $value, FILTER_VALIDATE_INT );

		return is_int( $number ) ? $number : $fallback;
	}
}
