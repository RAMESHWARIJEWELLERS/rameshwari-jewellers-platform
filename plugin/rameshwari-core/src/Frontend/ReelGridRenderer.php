<?php
/**
 * Public reel grid, rail and player markup.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Domain\Reel\Reel;
use Rameshwari\Core\Domain\Reel\ReelRepository;
use Rameshwari\Core\Domain\Reel\ReelSource;
use Rameshwari\Core\Domain\Reel\ReelSourceResolver;

/** Renders only eligible reels, with no playback requests before interaction. */
final class ReelGridRenderer {

	public const MAX_ITEMS = 12;

	/**
	 * Uses the existing Stage 8 read and source-validation contracts.
	 *
	 * @param ReelRepository     $reels   Published reel data.
	 * @param ReelSourceResolver $sources Validated media sources.
	 */
	public function __construct( private ReelRepository $reels, private ReelSourceResolver $sources ) {
	}

	/**
	 * Adapts the WordPress shortcode to the shared renderer.
	 *
	 * @param array<string,mixed>|string $attributes Shortcode attributes.
	 * @return string
	 */
	public function shortcode( array|string $attributes ): string {
		return $this->render( is_array( $attributes ) ? $attributes : array() );
	}

	/**
	 * Renders a bounded grid or scrollable reel rail and one reusable viewer.
	 *
	 * @param array<string,mixed> $options Renderer options.
	 * @return string
	 */
	public function render( array $options = array() ): string {
		$count   = self::bounded( $options['count'] ?? 6, 6, self::MAX_ITEMS );
		$now     = current_datetime();
		$results = $this->query( $options, $count, $now );
		$slider  = 'slider' === ( $options['layout'] ?? '' );
		$caption = filter_var( $options['show_caption'] ?? true, FILTER_VALIDATE_BOOLEAN );
		$items   = '';

		foreach ( $results as $post ) {
			try {
				$reel = $this->reels->find( $post->ID );
			} catch ( \InvalidArgumentException $invalid ) {
				continue;
			}

			if ( null !== $reel && 'public' === $reel->visibility && Reel::STATE_PUBLISHED === $reel->state( $now ) ) {
				$items .= $this->card( $post, $reel, $caption );
			}
		}

		if ( '' === $items ) {
			return '<p class="rj-reels-empty">' . esc_html__( 'No reels found.', 'rameshwari' ) . '</p>';
		}

		wp_enqueue_style( 'rj-reel-grid', plugins_url( 'assets/reel-grid.css', RJ_FILE ), array(), RJ_VERSION );
		wp_enqueue_script( 'rj-reel-grid', plugins_url( 'assets/reel-grid.js', RJ_FILE ), array(), RJ_VERSION, true );
		$columns  = self::bounded( $options['columns'] ?? ( $slider ? 5 : 4 ), $slider ? 5 : 4, 5 );
		$autoplay = filter_var( $options['autoplay_muted'] ?? true, FILTER_VALIDATE_BOOLEAN );
		$class    = $slider ? 'rj-reels rj-reels--slider' : 'rj-reels rj-reels--grid';

		$rail = $slider ? '<div class="rj-reel-rail-controls" hidden>' . self::button( 'rail-prev', __( 'Previous reels', 'rameshwari' ) ) .
			self::button( 'rail-next', __( 'Next reels', 'rameshwari' ) ) . '</div>' : '';

		return '<section class="' . esc_attr( $class ) . '" aria-label="' . esc_attr__( 'Reels', 'rameshwari' ) .
			'" style="--rj-reel-columns:' . esc_attr( (string) $columns ) . '"' . ( $autoplay ? ' data-rj-reel-autoplay' : '' ) . '>' .
			'<ul class="rj-reel-track" role="list"' . ( $slider ? ' tabindex="0"' : '' ) . '>' . $items . '</ul>' . $rail .
			'<dialog class="rj-reel-dialog" aria-label="' . esc_attr__( 'Reel viewer', 'rameshwari' ) . '">' .
			'<div class="rj-reel-dialog-controls">' . self::button( 'close', __( 'Close', 'rameshwari' ) ) .
			self::button( 'prev', __( 'Previous reel', 'rameshwari' ) ) .
			'<span class="rj-reel-counter" aria-live="polite"></span>' .
			self::button( 'next', __( 'Next reel', 'rameshwari' ) ) . '</div>' .
			'<div class="rj-reel-player"></div><p class="rj-reel-current-caption"></p>' .
			'<a class="rj-reel-source-link">' . esc_html__( 'Open original video', 'rameshwari' ) . '</a></dialog></section>';
	}

	/**
	 * Reads only public, current, unprotected reels from the requested terms.
	 *
	 * @param array<string,mixed> $options Category, collection and tag options.
	 * @param int                 $count   Maximum reels.
	 * @param \DateTimeImmutable  $now     Site-local time.
	 * @return array<int,\WP_Post>
	 */
	private function query( array $options, int $count, \DateTimeImmutable $now ): array {
		$args  = array(
			'post_type'              => ReelRepository::TYPE,
			'post_status'            => 'publish',
			'has_password'           => false,
			'posts_per_page'         => $count,
			'orderby'                => ProductGridQuery::NEWEST_FIRST,
			'ignore_sticky_posts'    => true,
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bound the public visibility and expiry checks before applying the result limit.
			'meta_query'             => array(
				'relation' => 'AND',
				self::meta_clause( '_rj_visibility', 'public' ),
				self::meta_clause( '_rj_expires_at', '', $now->format( 'Y-m-d H:i:s' ) ),
			),
		);
		$terms = array();

		foreach ( array(
			'category'   => 'rj_category',
			'collection' => 'rj_collection_tax',
			'tag'        => 'rj_tag',
		) as $key => $taxonomy ) {
			$value = $options[ $key ] ?? '';
			if ( '' === $value ) {
				continue;
			}

			if ( ! is_string( $value ) && ! is_int( $value ) ) {
				return array();
			}

			$selector = trim( (string) $value );
			$term     = ctype_digit( $selector ) ? get_term( (int) $selector, $taxonomy ) : get_term_by( 'slug', $selector, $taxonomy );

			if ( ! $term instanceof \WP_Term ) {
				return array();
			}

			$terms[] = array(
				'taxonomy' => $taxonomy,
				'field'    => 'term_id',
				'terms'    => array( $term->term_id ),
			);
		}

		if ( array() !== $terms ) {
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Indexed taxonomy filters in a bounded frontend query.
			$args['tax_query'] = $terms;
		}

		$query = new \WP_Query( $args );
		update_post_thumbnail_cache( $query );
		$posts       = array_values( array_filter( $query->posts, static fn( mixed $post ): bool => $post instanceof \WP_Post ) );
		$attachments = array();

		foreach ( $posts as $post ) {
			foreach ( array( '_rj_poster_id', '_rj_attachment_id' ) as $key ) {
				$id = (int) get_post_meta( $post->ID, $key, true );
				if ( $id > 0 ) {
					$attachments[] = $id;
				}
			}
		}

		if ( array() !== $attachments ) {
			_prime_post_caches( array_values( array_unique( $attachments ) ), false, true );
		}

		return $posts;
	}

	/**
	 * Matches a missing value, the provided default or an optional future expiry.
	 *
	 * @param string      $key     Meta key.
	 * @param string      $fallback Default value.
	 * @param string|null $future  Local date to compare against.
	 * @return array<int|string,mixed>
	 */
	private static function meta_clause( string $key, string $fallback, ?string $future = null ): array {
		$clause = array(
			'relation' => 'OR',
			array(
				'key'     => $key,
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'   => $key,
				'value' => $fallback,
			),
		);

		if ( null !== $future ) {
			$clause[] = array(
				'key'     => $key,
				'value'   => $future,
				'type'    => 'DATETIME',
				'compare' => '>',
			);
		}

		return $clause;
	}

	/**
	 * Builds a poster card and a native link fallback.
	 *
	 * @param \WP_Post $post    Reel post.
	 * @param Reel     $reel    Reel state.
	 * @param bool     $caption Include the caption.
	 * @return string
	 */
	private function card( \WP_Post $post, Reel $reel, bool $caption ): string {
		$source     = $this->sources->resolve( $reel->source_type, $reel->is_upload() ? $reel->attachment_id : $reel->source_url );
		$media      = self::media( $source );
		$title      = get_the_title( $post );
		$label      = '' !== $reel->caption ? $reel->caption : $title;
		$poster     = $reel->poster_id > 0 ? $reel->poster_id : (int) get_post_thumbnail_id( $post );
		$image      = $poster > 0 ? wp_get_attachment_image(
			$poster,
			'rj_reel_poster',
			false,
			array(
				'alt'     => '',
				'loading' => 'lazy',
			)
		) : '';
		$poster_url = $poster > 0 ? wp_get_attachment_image_url( $poster, 'rj_reel_poster' ) : false;
		$url        = $media['link'];

		if ( '' === $url ) {
			return '<li class="rj-reel-card"><div class="rj-reel-poster">' . wp_kses_post( $image ) .
				'<span class="rj-reel-play">' . esc_html__( 'Video unavailable', 'rameshwari' ) .
				'</span></div><span class="rj-reel-caption">' . esc_html( $title ) . '</span></li>';
		}

		return '<li class="rj-reel-card"><a class="rj-reel-watch" href="' . esc_url( $url ) . '" data-rj-kind="' .
			esc_attr( $media['kind'] ) . '" data-rj-media="' . esc_url( $media['play'] ) . '" data-rj-poster="' .
			esc_url( is_string( $poster_url ) ? $poster_url : '' ) . '" data-rj-caption="' . esc_attr( $caption ? $label : '' ) .
			'" aria-label="' . esc_attr( $title ) . '"><span class="rj-reel-poster">' . wp_kses_post( $image ) .
			'<span class="rj-reel-play">' . esc_html__( 'Play reel', 'rameshwari' ) . '</span></span>' .
			( $caption ? '<span class="rj-reel-caption">' . esc_html( $label ) . '</span>' : '' ) . '</a></li>';
	}

	/**
	 * Produces player URLs from the validated provider identity only.
	 *
	 * @param ReelSource $source Validated source result.
	 * @return array{kind:string,play:string,link:string}
	 */
	private static function media( ReelSource $source ): array {
		if ( ! $source->is_resolved() ) {
			return array(
				'kind' => '',
				'play' => '',
				'link' => '',
			);
		}

		if ( 'upload' === $source->source_type ) {
			$url = (string) wp_get_attachment_url( $source->attachment_id );
			return array(
				'kind' => 'video',
				'play' => $url,
				'link' => $url,
			);
		}

		$player = match ( $source->source_type ) {
			'youtube'   => 'https://www.youtube-nocookie.com/embed/' . rawurlencode( $source->provider_id ),
			'instagram' => 'https://www.instagram.com/reel/' . rawurlencode( $source->provider_id ) . '/embed/',
			default     => '',
		};

		return array(
			'kind' => '' === $player ? 'link' : 'embed',
			'play' => $player,
			'link' => $source->canonical_url,
		);
	}

	/**
	 * Builds a labelled viewer or rail control.
	 *
	 * @param string $action Control key.
	 * @param string $label  Visible text.
	 * @return string
	 */
	private static function button( string $action, string $label ): string {
		return '<button type="button" data-rj-reel-action="' . esc_attr( $action ) . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Reads a positive bounded integer.
	 *
	 * @param mixed $value    Provided value.
	 * @param int   $fallback Default.
	 * @param int   $maximum  Largest permitted value.
	 * @return int
	 */
	private static function bounded( mixed $value, int $fallback, int $maximum ): int {
		$number = filter_var( $value, FILTER_VALIDATE_INT );
		return is_int( $number ) ? max( 1, min( $maximum, $number ) ) : $fallback;
	}
}
