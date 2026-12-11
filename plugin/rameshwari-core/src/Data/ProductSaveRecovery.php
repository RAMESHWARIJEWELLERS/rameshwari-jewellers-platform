<?php
/**
 * Recovers a native product save whose client missed the response.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Data;

use Rameshwari\Core\Product\ProductRepository;

/**
 * Keeps a record of an opt-in save per user and key. The first insert includes
 * a private marker so an interrupted create can be located before replay.
 */
final class ProductSaveRecovery {

	/**
	 * Runs or replays one opted-in save.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param int|null         $id      Existing product when editing.
	 * @param callable         $save    Native write.
	 * @return mixed
	 */
	public static function run( \WP_REST_Request $request, ?int $id, callable $save ): mixed {
		$key = $request->get_header( 'X-RJ-Save-Key' );

		if ( null === $key || 'DELETE' === $request->get_method() ) {
			return $save();
		}

		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/D', $key ) ) {
			return new \WP_Error( 'rj_invalid_save_key', 'Supply a valid Product Save key.', array( 'status' => 400 ) );
		}

		$option  = 'rj_product_save_' . hash( 'sha256', get_current_user_id() . ':' . $key );
		$input   = array( $request->get_method(), $request->get_route(), $request->get_params(), $request->get_header( 'X-RJ-Expected-Code' ) );
		$encoded = wp_json_encode( $input );

		if ( ! is_string( $encoded ) ) {
			return new \WP_Error( 'rj_invalid', 'The product save could not be identified.', array( 'status' => 400 ) );
		}

		$digest = hash( 'sha256', $encoded );

		return ProductWriteLock::create(
			$key,
			static function () use ( $option, $digest, $id, $request, $save ) {
				$record = get_option( $option, false );

				if ( is_array( $record ) ) {
					return self::replay( $option, $record, $digest );
				}

				if ( ! add_option(
					$option,
					array(
						'digest' => $digest,
						'id'     => $id,
					),
					'',
					false
				) ) {
					return self::unconfirmed( $id );
				}

				return self::apply( $request, $option, $digest, $id, $save );
			}
		);
	}

	/**
	 * Tags a new post within its first insert and confirms a successful save.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @param string           $option  Option name.
	 * @param string           $digest  Request fingerprint.
	 * @param int|null         $id      Existing product when editing.
	 * @param callable         $save    Native write.
	 * @return mixed
	 */
	private static function apply( \WP_REST_Request $request, string $option, string $digest, ?int $id, callable $save ): mixed {
		$tag = static function ( mixed $prepared, \WP_REST_Request $source ) use ( $option, $request ): mixed {
			if ( $source !== $request || ! $prepared instanceof \stdClass ) {
				return $prepared;
			}

			if ( ! empty( $prepared->post_content_filtered ) ) {
				return new \WP_Error( 'rj_save_unavailable', 'Product Save recovery cannot tag this request.', array( 'status' => 503 ) );
			}

			$prepared->post_content_filtered = $option;

			return $prepared;
		};

		if ( null === $id ) {
			add_filter( 'rest_pre_insert_rj_product', $tag, PHP_INT_MAX, 2 );
		}

		$updated = false;
		$observe = static function ( int $post_id ) use ( $id, &$updated ): void {
			$updated = $updated || $post_id === $id;
		};

		if ( null !== $id ) {
			add_action( 'post_updated', $observe );
		}

		$confirmed = false;
		$confirm   = static function ( \WP_REST_Response $response, int $saved_id ) use ( $option, $digest, &$confirmed ) {
			$confirmed = $saved_id > 0 && update_option(
				$option,
				array(
					'digest' => $digest,
					'id'     => $saved_id,
					'saved'  => true,
				),
				false
			);

			return $confirmed ? $response : self::unconfirmed( $saved_id );
		};

		try {
			$result = $save( $confirm );
		} finally {
			if ( null === $id ) {
				remove_filter( 'rest_pre_insert_rj_product', $tag, PHP_INT_MAX );
			} else {
				remove_action( 'post_updated', $observe );
			}
		}

		if ( $confirmed || $result instanceof \WP_REST_Response ) {
			return $result;
		}

		$created = null === $id ? self::tagged_product( $option ) : null;

		if ( $updated || null !== $created ) {
			return self::unconfirmed( is_int( $created ) ? $created : $id );
		}

		delete_option( $option );

		return $result;
	}

	/**
	 * Returns a confirmed save or reports that the first request was interrupted.
	 *
	 * @param string               $option Option name.
	 * @param array<string, mixed> $record Stored save.
	 * @param string               $digest Request fingerprint.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function replay( string $option, array $record, string $digest ): \WP_REST_Response|\WP_Error {
		if ( ( $record['digest'] ?? null ) !== $digest ) {
			return new \WP_Error( 'rj_save_key_mismatch', 'This save key belongs to a different product save.', array( 'status' => 409 ) );
		}

		$id = isset( $record['id'] ) ? (int) $record['id'] : self::tagged_product( $option );

		if ( ! is_int( $id ) || empty( $record['saved'] ) ) {
			return self::unconfirmed( is_int( $id ) ? $id : null );
		}

		$link = self::edit_link( $id );

		if ( null === $link ) {
			return new \WP_Error( 'rj_save_unavailable', 'The saved product is unavailable.', array( 'status' => 409 ) );
		}

		return ProductWriteLock::run(
			$id,
			null,
			static function () use ( $id, $link ) {
				$result = ProductIndex::sync( $id );

				return $result instanceof \WP_Error ? $result : new \WP_REST_Response(
					array(
						'id'       => $id,
						'replayed' => true,
						'edit_url' => $link,
					),
					200
				);
			}
		);
	}

	/**
	 * Locates a product by its private insertion marker.
	 *
	 * @param string $option Option name also used as the marker.
	 * @return int|null|\WP_Error
	 */
	private static function tagged_product( string $option ): int|null|\WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recovery must see the committed post row even before metadata was written.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND post_content_filtered = %s LIMIT 1', $wpdb->posts, ProductRepository::TYPE, $option ) );

		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'rj_save_unavailable' );
		}

		return null === $id ? null : (int) $id;
	}

	/**
	 * Returns only recovery information the current user may access.
	 *
	 * @param int|null $id Possible product ID.
	 * @return \WP_Error
	 */
	private static function unconfirmed( ?int $id ): \WP_Error {
		$link = null === $id ? null : self::edit_link( $id );
		$data = null === $link ? array() : array(
			'id'       => $id,
			'edit_url' => $link,
		);

		return new \WP_Error( 'rj_save_unconfirmed', 'The previous save could not be confirmed. Review the saved product before trying again.', array( 'status' => 409 ) + $data );
	}

	/**
	 * Returns a link only for a real product the caller can edit.
	 *
	 * @param int $id Product ID.
	 * @return string|null
	 */
	private static function edit_link( int $id ): ?string {
		if ( $id < 1 || ProductRepository::TYPE !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			return null;
		}

		$link = get_edit_post_link( $id, 'raw' );

		return is_string( $link ) && '' !== $link ? $link : null;
	}
}
