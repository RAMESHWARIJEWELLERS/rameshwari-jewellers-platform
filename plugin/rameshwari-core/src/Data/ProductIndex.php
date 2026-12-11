<?php
/**
 * Maintains the existing Product Index projection.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Data;

use Rameshwari\Core\Product\ProductRepository;
use Rameshwari\Core\Upgrader;

/**
 * Projects stored product data. Post meta and taxonomy assignments remain
 * authoritative.
 */
final class ProductIndex {

	/** Product statuses that reserve codes. */
	private const STATUSES = array( 'draft', 'pending', 'publish', 'future', 'private', 'trash' );

	/** Canonical fields projected into the index. */
	private const META_KEYS = array( '_rj_code', '_rj_name_en', '_rj_name_hi', '_rj_weight', '_rj_primary_term', '_rj_visibility' );

	/**
	 * Registers projection updates for native and programmatic WordPress writes.
	 *
	 * @return void
	 */
	public static function register(): void {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'after_meta' ), 20, 3 );
		}

		add_action( 'wp_after_insert_post', array( self::class, 'after_post' ), 20, 2 );
		add_action( 'deleted_post', array( self::class, 'after_delete' ), 20, 2 );
		add_action( 'set_object_terms', array( self::class, 'after_terms' ), 30, 4 );
		add_action( 'deleted_term_relationships', array( self::class, 'after_terms_removed' ), 30, 3 );
	}

	/**
	 * Projects a changed field.
	 *
	 * @param int|array<int> $meta_ids Metadata ID or IDs.
	 * @param int            $post_id  Product ID.
	 * @param string         $key      Metadata key.
	 * @return void
	 */
	public static function after_meta( int|array $meta_ids, int $post_id, string $key ): void {
		if ( in_array( $key, self::META_KEYS, true ) && ProductRepository::TYPE === get_post_type( $post_id ) ) {
			self::refresh( $post_id );
		}
	}

	/**
	 * Projects the completed post write.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post record.
	 * @return void
	 */
	public static function after_post( int $post_id, \WP_Post $post ): void {
		if ( ProductRepository::TYPE === $post->post_type ) {
			self::refresh( $post_id );
		}
	}

	/**
	 * Removes a permanently deleted product without reading stale post caches.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Deleted post.
	 * @return void
	 */
	public static function after_delete( int $post_id, \WP_Post $post ): void {
		if ( ProductRepository::TYPE !== $post->post_type || Upgrader::stored_version() < 1 ) {
			return;
		}

		self::report( $post_id, self::remove( $post_id ) );
	}

	/**
	 * Projects final taxonomy assignments.
	 *
	 * @param int          $post_id Post ID.
	 * @param array<mixed> $terms   Terms passed by the caller.
	 * @param array<int>   $tt_ids  Term-taxonomy IDs.
	 * @param string       $taxonomy Taxonomy name.
	 * @return void
	 */
	public static function after_terms( int $post_id, array $terms, array $tt_ids, string $taxonomy ): void {
		self::after_terms_removed( $post_id, $tt_ids, $taxonomy );
	}

	/**
	 * Projects a taxonomy removal.
	 *
	 * @param int          $post_id  Post ID.
	 * @param array<mixed> $tt_ids   Term-taxonomy IDs.
	 * @param string       $taxonomy Taxonomy name.
	 * @return void
	 */
	public static function after_terms_removed( int $post_id, array $tt_ids, string $taxonomy ): void {
		if ( in_array( $taxonomy, array( 'rj_category', 'rj_metal', 'rj_purity' ), true ) && ProductRepository::TYPE === get_post_type( $post_id ) ) {
			self::refresh( $post_id );
		}
	}

	/**
	 * Keeps the projection synchronized or emits an observable write failure.
	 *
	 * @param int $post_id Product ID.
	 * @return void
	 */
	private static function refresh( int $post_id ): void {
		self::report( $post_id, self::sync( $post_id ) );
	}

	/**
	 * Exposes failures from WordPress hooks that cannot return a save error.
	 *
	 * @param int            $post_id Product ID.
	 * @param bool|\WP_Error $error   Projection result.
	 * @return void
	 */
	private static function report( int $post_id, bool|\WP_Error $error ): void {
		if ( $error instanceof \WP_Error ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- rj is the approved project prefix.
			do_action( 'rj_product_index_write_error', $post_id, $error );
		}
	}

	/**
	 * Rebuilds one product row from stored state.
	 *
	 * @param int $post_id Product ID.
	 * @return true|\WP_Error
	 */
	public static function sync( int $post_id ): bool|\WP_Error {
		global $wpdb;

		if ( Upgrader::stored_version() < 1 ) {
			return true;
		}

		$table = Schema::table( 'rj_product_index' );
		$state = ( new ProductRepository() )->find( $post_id );

		if ( null === $state || ! in_array( $state['status'], self::STATUSES, true ) || '' === (string) $state['code'] ) {
			return self::remove( $post_id );
		}

		$weight = get_post_meta( $post_id, '_rj_weight', true );
		$metal  = (array) $state['metal'];
		$purity = (array) $state['purity'];
		$row    = array(
			'code'            => (string) $state['code'],
			'name_hi'         => '' === $state['name_hi'] ? null : (string) $state['name_hi'],
			'name_en'         => '' === $state['name_en'] ? null : (string) $state['name_en'],
			'weight'          => metadata_exists( 'post', $post_id, '_rj_weight' ) && is_numeric( $weight ) ? (string) $weight : null,
			'metal_id'        => isset( $metal[0] ) ? (int) $metal[0] : null,
			'purity_id'       => isset( $purity[0] ) ? (int) $purity[0] : null,
			'primary_term_id' => $state['primary'] > 0 ? (int) $state['primary'] : null,
			'visibility'      => (string) $state['visibility'],
			'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
		);
		$format = array( '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' );

		// Update by ID so a code conflict cannot replace another product's row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Projection write keyed by post ID.
		$result = $wpdb->update( $table, $row, array( 'post_id' => $post_id ), $format, array( '%d' ) );

		if ( 0 === $result ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A no-op update and a missing row both affect zero rows.
			$present = $wpdb->get_var( $wpdb->prepare( 'SELECT post_id FROM %i WHERE post_id = %d', $table, $post_id ) );

			if ( null === $present ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Insert only this product's missing projection.
				$result = $wpdb->insert( $table, $row + array( 'post_id' => $post_id ), array_merge( $format, array( '%d' ) ) );
			}
		}

		return self::result( $result );
	}

	/**
	 * Removes a projection by product ID.
	 *
	 * @param int $post_id Product ID.
	 * @return true|\WP_Error
	 */
	private static function remove( int $post_id ): bool|\WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove only the projection keyed by product ID.
		$result = $wpdb->delete( Schema::table( 'rj_product_index' ), array( 'post_id' => $post_id ), array( '%d' ) );

		return self::result( $result );
	}

	/**
	 * Converts a database failure to a stable response without disclosing SQL.
	 *
	 * @param int|false $result Database write result.
	 * @return true|\WP_Error
	 */
	private static function result( int|false $result ): bool|\WP_Error {
		return false === $result
			? new \WP_Error( 'rj_product_index_failed', 'The Product Index could not be synchronized.', array( 'status' => 503 ) )
			: true;
	}
}
