<?php
/**
 * Background projection of the public category counts.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Cron;

use Rameshwari\Core\Category\CategoryRepository;
use Rameshwari\Core\Frontend\CatalogueCategoryQuery;
use Rameshwari\Core\Product\ProductModule;
use Rameshwari\Core\Product\ProductRepository;
use Rameshwari\Core\Support\Lock;
use Rameshwari\Core\Support\Logger;

/** Updates only pending counts, using the same category restriction as the archive. */
final class TermCounts {

	public const COUNT_META = '_rj_count_deep';

	public const DIRTY_META = '_rj_count_dirty';

	public const BATCH_SIZE = 24;

	private const LOCK = 'term-counts';

	/**
	 * Connects the catalogue query and cron infrastructure.
	 *
	 * @param CatalogueCategoryQuery $categories Shared category selection.
	 * @param Lock                   $lock Batch lock.
	 * @param Logger                 $logger Diagnostics.
	 */
	public function __construct(
		private CatalogueCategoryQuery $categories,
		private Lock $lock,
		private Logger $logger
	) {
	}

	/**
	 * Processes one batch and reports whether another batch can make progress.
	 *
	 * @return bool
	 */
	public function run(): bool {
		$owner = $this->lock->acquire( self::LOCK, 300 );

		if ( null === $owner ) {
			return false;
		}

		try {
			$pending  = $this->pending();
			$progress = false;

			foreach ( $pending as $term ) {
				$token = (string) get_term_meta( $term->term_id, self::DIRTY_META, true );
				$count = $this->count( $term );

				if ( null === $count || ! $this->store( $term->term_id, $count ) ) {
					continue;
				}

				if ( '' !== $token ) {
					// A write during this batch replaces the token and keeps the term pending.
					delete_term_meta( $term->term_id, self::DIRTY_META, $token );
				}

				$progress = true;
			}

			return $progress && array() !== $this->pending();
		} finally {
			$this->lock->release( self::LOCK, $owner );
		}
	}

	/**
	 * Gets the next batch of new or invalidated terms.
	 *
	 * @return array<int,\WP_Term>
	 */
	private function pending(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => CategoryRepository::TAXONOMY,
				'hide_empty' => false,
				'number'     => self::BATCH_SIZE,
				'orderby'    => 'term_id',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded background queue, never used by frontend requests.
				'meta_query' => array(
					'relation' => 'OR',
					array(
						'key'     => self::COUNT_META,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => self::DIRTY_META,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		if ( is_wp_error( $terms ) ) {
			$this->logger->warning( 'Could not read pending category counts.', array( 'reason' => $terms->get_error_message() ) );
			return array();
		}

		return is_array( $terms ) ? array_values( array_filter( $terms, static fn( mixed $term ): bool => $term instanceof \WP_Term ) ) : array();
	}

	/**
	 * Counts matching products, or defers a navigation root whose children are pending.
	 *
	 * @param \WP_Term $term Category.
	 * @return int|null
	 */
	private function count( \WP_Term $term ): ?int {
		if ( 0 === $term->parent && in_array( $term->slug, array( 'metals', 'wedding', 'for' ), true ) ) {
			return $this->root_count( $term->term_id );
		}

		$clause = $this->categories->clause( $term );

		if ( is_wp_error( $clause ) ) {
			$this->logger->warning(
				'Category count has an invalid resolver mapping.',
				array(
					'term_id'  => $term->term_id,
					'problems' => $clause->get_error_data(),
				)
			);
			return 0;
		}

		global $wpdb;
		$query = new \WP_Query(
			array(
				'post_type'              => ProductRepository::TYPE,
				'post_status'            => 'publish',
				'has_password'           => false,
				'fields'                 => 'ids',
				'posts_per_page'         => 1,
				'orderby'                => 'none',
				'cache_results'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Canonical public product visibility, in cron only.
				'meta_query'             => array( 'rj_public' => ProductModule::service()->public_visibility_clause() ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Same indexed category restriction as the archive.
				'tax_query'              => array( $clause ),
			)
		);

		if ( '' !== $wpdb->last_error ) {
			$this->logger->warning( 'Category count query failed.', array( 'term_id' => $term->term_id ) );
			return null;
		}

		return (int) $query->found_posts;
	}

	/**
	 * Sums the approved navigation root's child counts.
	 *
	 * @param int $id Category root ID.
	 * @return int|null
	 */
	private function root_count( int $id ): ?int {
		$children = get_terms(
			array(
				'taxonomy'   => CategoryRepository::TAXONOMY,
				'parent'     => $id,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);

		if ( ! is_array( $children ) ) {
			return null;
		}

		$total = 0;

		foreach ( $children as $child ) {
			$child = (int) $child;
			if ( metadata_exists( 'term', $child, self::DIRTY_META ) || ! metadata_exists( 'term', $child, self::COUNT_META ) ) {
				return null;
			}
			$total += (int) get_term_meta( $child, self::COUNT_META, true );
		}

		return $total;
	}

	/**
	 * Persists a derived count and retains its pending state on failure.
	 *
	 * @param int $id    Category ID.
	 * @param int $count Computed count.
	 * @return bool
	 */
	private function store( int $id, int $count ): bool {
		if ( metadata_exists( 'term', $id, self::COUNT_META ) && (int) get_term_meta( $id, self::COUNT_META, true ) === $count ) {
			return true;
		}

		$saved = update_term_meta( $id, self::COUNT_META, $count );

		if ( false === $saved || is_wp_error( $saved ) ) {
			$this->logger->warning( 'Could not save category count.', array( 'term_id' => $id ) );
			return false;
		}

		return true;
	}
}
