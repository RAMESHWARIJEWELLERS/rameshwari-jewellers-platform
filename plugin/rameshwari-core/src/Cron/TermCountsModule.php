<?php
/**
 * Schedules and invalidates the public category count projection.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Cron;

use Rameshwari\Core\Category\CategoryRepository;
use Rameshwari\Core\Category\ResolverEngine;
use Rameshwari\Core\Container;
use Rameshwari\Core\Data\Meta;
use Rameshwari\Core\Frontend\CatalogueCategoryQuery;
use Rameshwari\Core\Module;
use Rameshwari\Core\Product\ProductModule;
use Rameshwari\Core\Product\ProductRepository;
use Rameshwari\Core\Support\Lock;
use Rameshwari\Core\Support\Logger;

/** Keeps invalidation on writes and count computation in background jobs. */
final class TermCountsModule implements Module {

	public const HOOK = 'rj_cron_term_counts';

	public const CONTINUE_HOOK = 'rj_cron_term_counts_batch';

	/**
	 * Returns the module ID.
	 *
	 * @return string
	 */
	public static function id(): string {
		return 'term_counts';
	}

	/**
	 * Uses the established product visibility policy and category registry.
	 *
	 * @return array<int,string>
	 */
	public static function requires(): array {
		return array( ProductModule::id() );
	}

	/**
	 * Registers cron and the WordPress mutation hooks.
	 *
	 * @param Container $container Shared plugin services.
	 * @return void
	 */
	public function register( Container $container ): void {
		/**
		 * Diagnostic channel.
		 *
		 * @var Logger $logger
		 */
		$logger   = $container->get( Logger::class );
		$category = new CatalogueCategoryQuery( new ResolverEngine( new CategoryRepository() ) );
		$worker   = new TermCounts( $category, new Lock(), $logger );
		$run      = static function () use ( $worker, $logger ): void {
			if ( $worker->run() && false === wp_next_scheduled( self::CONTINUE_HOOK ) ) {
				$scheduled = wp_schedule_single_event( time() + 30, self::CONTINUE_HOOK, array(), true );
				if ( is_wp_error( $scheduled ) ) {
					$logger->warning( 'Could not schedule the next category count batch.', array( 'reason' => $scheduled->get_error_message() ) );
				}
			}
		};
		add_action( self::HOOK, $run );
		add_action( self::CONTINUE_HOOK, $run );
		add_action( 'admin_init', array( self::class, 'ensure_scheduled' ) );
		add_action( 'wp_after_insert_post', array( self::class, 'after_product' ), 30, 4 );
		add_action( 'deleted_term_relationships', array( self::class, 'after_relationship_change' ), 40, 3 );
		add_action( 'set_object_terms', array( self::class, 'after_terms_set' ), 40, 6 );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'after_visibility' ), 30, 3 );
		}
		foreach ( array( 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'after_resolver' ), 30, 3 );
		}
		add_action( 'edited_term', array( self::class, 'after_taxonomy_edit' ), 20, 3 );
		add_action( 'delete_term', array( self::class, 'after_taxonomy_edit' ), 20, 3 );
		add_action( 'created_term', array( self::class, 'after_facet_created' ), 20, 3 );
	}

	/**
	 * Schedules the first hourly run for an installed site.
	 *
	 * @return void
	 */
	public static function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			$result = wp_schedule_event( time() + 60, 'hourly', self::HOOK, array(), true );
			if ( is_wp_error( $result ) ) {
				( new Logger() )->warning( 'Could not schedule category counts.', array( 'reason' => $result->get_error_message() ) );
			} elseif ( true === $result ) {
				// Refresh counts that predate this installation or a period of deactivation.
				foreach ( ( new CategoryRepository() )->all_ids() as $id ) {
					if ( metadata_exists( 'term', $id, TermCounts::COUNT_META ) ) {
						self::mark( $id );
					}
				}
			}
		}
	}

	/**
	 * Stops this module's two hooks while preserving all category data.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::CONTINUE_HOOK );
	}

	/**
	 * Invalidates product membership on a publish, unpublish or password change.
	 *
	 * @param int           $id     Product ID.
	 * @param \WP_Post      $post   Saved post.
	 * @param bool          $update Whether this updates an existing post.
	 * @param \WP_Post|null $before Previous post when available.
	 * @return void
	 */
	public static function after_product( int $id, \WP_Post $post, bool $update, ?\WP_Post $before ): void {
		if ( ProductRepository::TYPE !== $post->post_type ) {
			return;
		}

		$was_publish = $update && 'publish' === $before?->post_status && '' === $before->post_password;
		$is_publish  = 'publish' === $post->post_status && '' === $post->post_password;

		if ( $was_publish !== $is_publish ) {
			self::mark_product( $id );
		}
	}

	/**
	 * Handles changes of published-product visibility.
	 *
	 * @param int|array<int> $meta_ids Changed meta IDs.
	 * @param int            $id      Product ID.
	 * @param string         $key     Post meta key.
	 * @return void
	 */
	public static function after_visibility( int|array $meta_ids, int $id, string $key ): void {
		if ( '_rj_visibility' === $key && self::published_product( $id ) ) {
			self::mark_product( $id );
		}
	}

	/**
	 * Invalidates categories added to a product. Removals are handled separately.
	 *
	 * @param int          $id       Product ID.
	 * @param array<mixed> $terms    Input terms.
	 * @param array<int>   $new_ids  Added or retained taxonomy IDs.
	 * @param string       $taxonomy Taxonomy.
	 * @param bool         $append   Whether old terms were retained.
	 * @param array<int>   $old_ids  Previous taxonomy IDs.
	 * @return void
	 */
	public static function after_terms_set( int $id, array $terms, array $new_ids, string $taxonomy, bool $append, array $old_ids ): void {
		self::after_relationship_change( $id, $append ? $new_ids : array_values( array_diff( $new_ids, $old_ids ) ), $taxonomy );
	}

	/**
	 * Invalidates the old or new editorial branches and dependent resolvers.
	 *
	 * @param int        $id       Product ID.
	 * @param array<int> $tt_ids   Changed taxonomy IDs.
	 * @param string     $taxonomy Taxonomy.
	 * @return void
	 */
	public static function after_relationship_change( int $id, array $tt_ids, string $taxonomy ): void {
		if ( array() === $tt_ids || ! self::published_product( $id ) ) {
			return;
		}

		if ( CategoryRepository::TAXONOMY === $taxonomy ) {
			foreach ( $tt_ids as $tt_id ) {
				$term = get_term_by( 'term_taxonomy_id', $tt_id, $taxonomy );
				if ( $term instanceof \WP_Term ) {
					self::mark_branch( $term->term_id );
				}
			}
			self::mark_resolvers();
		} elseif ( in_array( $taxonomy, Meta::FLAT_TERM_TAXONOMIES, true ) ) {
			self::mark_resolvers();
		}
	}

	/**
	 * Invalidates a modified resolver and its parent counts.
	 *
	 * @param int|array<int> $meta_ids Changed meta IDs.
	 * @param int            $term_id  Term ID.
	 * @param string         $key      Meta key.
	 * @return void
	 */
	public static function after_resolver( int|array $meta_ids, int $term_id, string $key ): void {
		if ( '_rj_resolver' === $key && get_term( $term_id, CategoryRepository::TAXONOMY ) instanceof \WP_Term ) {
			self::mark_branch( $term_id );
		}
	}

	/**
	 * A moved, renamed or deleted category can invalidate paths and old parents.
	 *
	 * @param int    $term_id  Edited term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function after_taxonomy_edit( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( CategoryRepository::TAXONOMY === $taxonomy ) {
			$roots = array();
			foreach ( ( new CategoryRepository() )->all_terms() as $term ) {
				if ( 0 === $term->parent ) {
					$roots[] = $term->term_id;
				} else {
					self::mark( $term->term_id );
				}
			}
			foreach ( $roots as $root ) {
				self::mark( $root );
			}
		} else {
			self::after_facet_created( $term_id, $tt_id, $taxonomy );
		}
	}

	/**
	 * A newly available or edited facet can change resolver results.
	 *
	 * @param int    $term_id  Facet term.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public static function after_facet_created( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( in_array( $taxonomy, Meta::FLAT_TERM_TAXONOMIES, true ) ) {
			self::mark_resolvers();
		}
	}

	/**
	 * Checks whether relationships currently affect public catalogue queries.
	 *
	 * @param int $id Product ID.
	 * @return bool
	 */
	private static function published_product( int $id ): bool {
		$post = get_post( $id );
		return $post instanceof \WP_Post && ProductRepository::TYPE === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password;
	}

	/**
	 * Invalidates the product's assigned editorial branches and resolver trees.
	 *
	 * @param int $id Product ID.
	 * @return void
	 */
	private static function mark_product( int $id ): void {
		foreach ( ( new ProductRepository() )->assigned_categories( $id ) as $category ) {
			self::mark_branch( $category );
		}
		self::mark_resolvers();
	}

	/**
	 * Queues the configured resolver set. Cron checks the actual mapping and counts.
	 *
	 * @return void
	 */
	private static function mark_resolvers(): void {
		$terms = get_terms(
			array(
				'taxonomy'   => CategoryRepository::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- The locked resolver set is metadata backed; this only queues IDs.
				'meta_key'   => '_rj_resolver',
			)
		);

		foreach ( is_array( $terms ) ? $terms : array() as $id ) {
			self::mark_branch( (int) $id );
		}
	}

	/**
	 * Queues a category, then its ancestors, so roots notice pending children.
	 *
	 * @param int $id Category ID.
	 * @return void
	 */
	private static function mark_branch( int $id ): void {
		self::mark( $id );
		foreach ( get_ancestors( $id, CategoryRepository::TAXONOMY, 'taxonomy' ) as $ancestor ) {
			self::mark( (int) $ancestor );
		}
	}

	/**
	 * Replaces the dirty token without touching the last available count.
	 *
	 * @param int $id Category ID.
	 * @return void
	 */
	private static function mark( int $id ): void {
		$result = update_term_meta( $id, TermCounts::DIRTY_META, wp_generate_uuid4() );
		if ( false === $result || is_wp_error( $result ) ) {
			( new Logger() )->warning( 'Could not queue a category count.', array( 'term_id' => $id ) );
		}
	}
}
