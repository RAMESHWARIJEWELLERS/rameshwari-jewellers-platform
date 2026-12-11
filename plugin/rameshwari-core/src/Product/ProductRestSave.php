<?php
/**
 * Product writes through WordPress's existing REST endpoints.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Product;

use Rameshwari\Core\Data\ProductIndex;
use Rameshwari\Core\Data\ProductSaveRecovery;
use Rameshwari\Core\Data\ProductWriteLock;

/**
 * Holds the same locks as ProductService across the authorized native write.
 */
final class ProductRestSave {

	/**
	 * Registers the wrapper after WordPress has checked route permissions.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'rest_dispatch_request', array( self::class, 'dispatch' ), 10, 4 );
	}

	/**
	 * Runs the native product callback and checks the finished index.
	 *
	 * @param mixed            $response Prior response.
	 * @param \WP_REST_Request $request  Authorized request.
	 * @param string           $route    Matched route.
	 * @param array<mixed>     $handler  WordPress route handler.
	 * @return mixed
	 */
	public static function dispatch( mixed $response, \WP_REST_Request $request, string $route, array $handler ): mixed {
		$callback = $handler['callback'] ?? null;

		if ( null !== $response || ! is_array( $callback ) || ! ( $callback[0] ?? null ) instanceof \WP_REST_Posts_Controller
			|| ! in_array( $callback[1] ?? null, array( 'create_item', 'update_item', 'delete_item' ), true )
			|| 1 !== preg_match( '#^/wp/v2/products(?:/([0-9]+))?$#D', $request->get_route(), $match ) || ! is_callable( $callback ) ) {
			return $response;
		}

		$id   = isset( $match[1] ) ? (int) $match[1] : null;
		$meta = $request->get_param( 'meta' );
		$code = is_array( $meta ) && array_key_exists( '_rj_code', $meta ) ? (string) $meta['_rj_code'] : null;

		if ( null !== $id && $id !== (int) $request->get_param( 'id' ) ) {
			return new \WP_Error( 'rj_invalid_product_id', 'The product ID does not match the request URL.', array( 'status' => 400 ) );
		}

		if ( 'delete_item' === $callback[1] ) {
			$code = '';
		}

		return ProductSaveRecovery::run(
			$request,
			$id,
			static fn( ?callable $confirm = null ) => ProductWriteLock::run(
				$id,
				$code,
				static function () use ( $callback, $request, $id, $code, $confirm ) {
					$stale = self::stale_code( $request, $id, $code );

					if ( $stale instanceof \WP_Error ) {
						return $stale;
					}

					return self::write( $callback, $request, $id, $confirm );
				}
			)
		);
	}

	/**
	 * Tests the editor's expected code only on writes that include the field.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param int|null         $id      Product ID.
	 * @param string|null      $code    Requested code.
	 * @return \WP_Error|null
	 */
	private static function stale_code( \WP_REST_Request $request, ?int $id, ?string $code ): ?\WP_Error {
		$expected = $request->get_header( 'X-RJ-Expected-Code' );

		if ( null === $id || null === $code || null === $expected || 'DELETE' === $request->get_method() ) {
			return null;
		}

		$current = (string) get_post_meta( $id, '_rj_code', true );

		if ( ProductCode::normalise( $expected ) === $current ) {
			return null;
		}

		return new \WP_Error(
			'rj_stale_code',
			'This product was changed in another tab or request. Reload it before saving.',
			array(
				'status'      => 409,
				'stored_code' => $current,
			)
		);
	}

	/**
	 * Uses the stored post ID even when a response filter omits it.
	 *
	 * @param callable         $callback Native product callback.
	 * @param \WP_REST_Request $request  Request.
	 * @param int|null         $id       Product ID on edits.
	 * @param callable|null    $confirm  Records a successful keyed save.
	 * @return mixed
	 */
	private static function write( callable $callback, \WP_REST_Request $request, ?int $id, ?callable $confirm ): mixed {
		$capture = static function ( \WP_Post $post, \WP_REST_Request $source ) use ( $request, &$id ): void {
			if ( $source === $request ) {
				$id = $post->ID;
			}
		};

		if ( null === $id ) {
			add_action( 'rest_after_insert_rj_product', $capture, 20, 2 );
		}

		try {
			$result = $callback( $request );
		} finally {
			remove_action( 'rest_after_insert_rj_product', $capture, 20 );
		}

		if ( ! $result instanceof \WP_REST_Response || null === $id ) {
			return $result;
		}

		if ( null !== $confirm ) {
			$result = $confirm( $result, $id );
		}

		if ( $id > 0 ) {
			$index = ProductIndex::sync( $id );

			if ( $index instanceof \WP_Error ) {
				return $index;
			}
		}

		return $result;
	}
}
