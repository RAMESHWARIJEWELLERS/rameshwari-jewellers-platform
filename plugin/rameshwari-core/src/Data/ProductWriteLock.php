<?php
/**
 * Shared database locks for product saves.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Data;

use Rameshwari\Core\Product\ProductCode;

/**
 * Serializes a product and its code claims for the lifetime of the database
 * session. A slow save retains its locks until the write and index sync end.
 */
final class ProductWriteLock {

	/**
	 * Runs a save under the product lock and the sorted code locks.
	 *
	 * @template T
	 * @param int|null      $id       Existing product, or null for a create.
	 * @param string|null   $raw_code New code, or null when untouched.
	 * @param callable(): T $callback Save operation.
	 * @return T|\WP_Error
	 */
	public static function run( ?int $id, ?string $raw_code, callable $callback ): mixed {
		$claim = static function () use ( $id, $raw_code, $callback ) {
			if ( null === $raw_code ) {
				return $callback();
			}

			$current = null === $id ? '' : (string) get_post_meta( $id, '_rj_code', true );
			$codes   = array_unique( array_filter( array( ProductCode::normalise( $current ), ProductCode::normalise( $raw_code ) ), static fn( string $value ): bool => '' !== $value ) );
			sort( $codes, SORT_STRING );

			foreach ( array_reverse( $codes ) as $code ) {
				$next     = $callback;
				$callback = static fn() => self::hold( 'code:' . $code, $next );
			}

			return $callback();
		};

		return null === $id ? $claim() : self::hold( 'post:' . $id, $claim );
	}

	/**
	 * Runs or replays a create under a key scoped to the authenticated user.
	 *
	 * @template T
	 * @param string        $key      Validated client key.
	 * @param callable(): T $callback Create or replay operation.
	 * @return T|\WP_Error
	 */
	public static function create( string $key, callable $callback ): mixed {
		return self::hold( 'create:' . get_current_user_id() . ':' . $key, $callback, 'rj_save_in_progress' );
	}

	/**
	 * Runs a callback under one named lock.
	 *
	 * @template T
	 * @param string        $scope      Lock scope.
	 * @param callable(): T $callback  Save operation.
	 * @param string        $error_code Contention error.
	 * @return T|\WP_Error
	 */
	private static function hold( string $scope, callable $callback, string $error_code = 'rj_conflict' ): mixed {
		global $wpdb;

		$name = $wpdb->prefix . ':' . $scope;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory locks belong to the database connection.
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(SHA2(CONCAT(DATABASE(), %s), 256), 0)', $name ) );

		if ( null === $result ) {
			return new \WP_Error( 'rj_lock_unavailable', 'Product save locking is unavailable. Try again.', array( 'status' => 503 ) );
		}

		if ( '1' !== (string) $result ) {
			return new \WP_Error( $error_code, 'A product save is already in progress. Try again.', array( 'status' => 409 ) );
		}

		try {
			return $callback();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release this session's advisory lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(SHA2(CONCAT(DATABASE(), %s), 256))', $name ) );
		}
	}
}
