<?php
/**
 * Product Index and native save recovery.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Tests\Integration;

use Rameshwari\Core\Data\Capabilities;
use Rameshwari\Core\Data\Schema;
use Rameshwari\Core\Product\ProductData;
use Rameshwari\Core\Product\ProductModule;
use Rameshwari\Core\Upgrader;
use WP_UnitTestCase;

/**
 * Exercises the registered product write paths with the real schema.
 */
final class ProductIndexTest extends WP_UnitTestCase {

	/**
	 * Creates the index as a temporary table in the WordPress test transaction.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Re-registers the plugin's normal init hooks.

		global $wpdb;

		$table = Schema::table( 'rj_product_index' );
		foreach ( Schema::statements() as $statement ) {
			if ( str_starts_with( $statement, 'CREATE TABLE ' . $table . ' (' ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- Existing schema DDL, rewritten by the test library to a temporary table.
				$wpdb->query( $statement );
				break;
			}
		}

		update_option( Upgrader::VERSION_OPTION, 1 );
		Capabilities::apply();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Drops only this test's temporary index.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Test fixture teardown.
		$wpdb->query( $wpdb->prepare( 'DROP TEMPORARY TABLE IF EXISTS %i', Schema::table( 'rj_product_index' ) ) );
		parent::tear_down();
	}

	/**
	 * Rest request with optional replay and stale-code headers.
	 *
	 * @param array<string, mixed> $fields   Input.
	 * @param int|null             $id       Existing product, or null to create.
	 * @param string|null          $key      Save key.
	 * @param string|null          $expected Expected product code.
	 * @return \WP_REST_Response
	 */
	private function save( array $fields, ?int $id = null, ?string $key = null, ?string $expected = null ): \WP_REST_Response {
		$request = new \WP_REST_Request( null === $id ? 'POST' : 'PUT', '/wp/v2/products' . ( null === $id ? '' : '/' . $id ) );

		foreach ( $fields as $name => $value ) {
			$request->set_param( $name, $value );
		}

		if ( null !== $key ) {
			$request->set_header( 'X-RJ-Save-Key', $key );
		}

		if ( null !== $expected ) {
			$request->set_header( 'X-RJ-Expected-Code', $expected );
		}

		return rest_do_request( $request );
	}

	/**
	 * Reads the one index row.
	 *
	 * @param int $id Product ID.
	 * @return array<string, mixed>
	 */
	private function row( int $id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test inspection.
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d', Schema::table( 'rj_product_index' ), $id ), ARRAY_A );
	}

	/**
	 * Checks service writes, direct field changes, trash, restore and deletion.
	 *
	 * @return void
	 */
	public function test_index_tracks_product_lifecycle(): void {
		$service = ProductModule::service();
		$id      = $service->save( ProductData::from_array( array() )->with( 'title', 'Index ring' ) );
		$this->assertIsInt( $id );
		$this->assertSame( array(), $this->row( $id ) );

		$this->assertSame( $id, $service->save( ProductData::from_array( array( 'code' => 'INDEX-RING' ) ), $id ) );
		$this->assertSame( 'INDEX-RING', $this->row( $id )['code'] ?? null );

		update_post_meta( $id, '_rj_visibility', 'hidden' );
		$this->assertSame( 'hidden', $this->row( $id )['visibility'] );
		$metal = self::factory()->term->create( array( 'taxonomy' => 'rj_metal' ) );
		wp_set_object_terms( $id, array( $metal ), 'rj_metal' );
		$this->assertSame( $metal, (int) $this->row( $id )['metal_id'] );

		$this->assertTrue( $service->trash( $id ) );
		$this->assertSame( 'INDEX-RING', $this->row( $id )['code'] ?? null );
		$this->assertInstanceOf( \WP_Post::class, wp_untrash_post( $id ) );
		$this->assertSame( 'INDEX-RING', $this->row( $id )['code'] ?? null );
		$this->assertInstanceOf( \WP_Post::class, wp_delete_post( $id, true ) );
		$this->assertSame( array(), $this->row( $id ) );

		$replacement = $service->save( ProductData::from_array( array( 'code' => 'INDEX-RING' ) )->with( 'title', 'Replacement' ) );
		$this->assertIsInt( $replacement );
		$this->assertNotSame( $id, $replacement );
		$this->assertSame( 'INDEX-RING', $this->row( $replacement )['code'] );
	}

	/**
	 * Checks create replay, duplicate rejection and payload mismatches.
	 *
	 * @return void
	 */
	public function test_native_create_replays_original_draft(): void {
		$key    = str_repeat( '1', 32 );
		$fields = array(
			'title'   => 'Replay ring',
			'slug'    => 'replay-ring',
			'content' => 'Original content',
			'meta'    => array( '_rj_code' => 'REPLAY-RING' ),
		);
		$first  = $this->save( $fields, null, $key );
		$this->assertSame( 201, $first->get_status() );
		$id = (int) $first->get_data()['id'];
		$this->assertSame( 'REPLAY-RING', $this->row( $id )['code'] ?? null );

		$replay = $this->save( $fields, null, $key );
		$this->assertSame( 200, $replay->get_status() );
		$this->assertSame( $id, $replay->get_data()['id'] );
		$this->assertTrue( $replay->get_data()['replayed'] );
		$this->assertStringContainsString( 'post=' . $id, $replay->get_data()['edit_url'] );
		$this->assertSame( 'replay-ring', get_post_field( 'post_name', $id ) );
		$this->assertSame( 'Original content', get_post_field( 'post_content', $id ) );

		$duplicate = $this->save( $fields, null, str_repeat( '2', 32 ) );
		$this->assertSame( 409, $duplicate->get_status() );
		$this->assertSame( 'rj_conflict', $duplicate->get_data()['code'] );
		$this->assertArrayNotHasKey( 'id', $duplicate->get_data()['data'] );

		$fields['title'] = 'Different title';
		$mismatch        = $this->save( $fields, null, $key );
		$this->assertSame( 409, $mismatch->get_status() );
		$this->assertSame( 'rj_save_key_mismatch', $mismatch->get_data()['code'] );
		$this->assertSame( 1, (int) wp_count_posts( 'rj_product' )->draft );
	}

	/**
	 * The recovery ID comes from the saved post even when a filter hides it.
	 *
	 * @return void
	 */
	public function test_create_recovers_when_requested_response_omits_id(): void {
		$key     = str_repeat( '9', 32 );
		$fields  = array(
			'title' => 'Field selection ring',
			'meta'  => array( '_rj_code' => 'FIELDS-RING' ),
		);
		$hide_id = static function ( \WP_REST_Response $response ): \WP_REST_Response {
			$data = $response->get_data();
			unset( $data['id'] );
			$response->set_data( $data );

			return $response;
		};
		add_filter( 'rest_prepare_rj_product', $hide_id );

		try {
			$first = $this->save( $fields, null, $key );
		} finally {
			remove_filter( 'rest_prepare_rj_product', $hide_id );
		}

		$this->assertSame( 201, $first->get_status() );
		$this->assertArrayNotHasKey( 'id', $first->get_data() );

		$replay = $this->save( $fields, null, $key );
		$this->assertSame( 200, $replay->get_status() );
		$this->assertTrue( $replay->get_data()['replayed'] );
		$id = (int) $replay->get_data()['id'];
		$this->assertSame( 'FIELDS-RING', $this->row( $id )['code'] ?? null );
		$this->assertSame( 'Field selection ring', get_post_field( 'post_title', $id ) );
	}

	/**
	 * Checks stale code refusal, authorized recovery and title-only saves.
	 *
	 * @return void
	 */
	public function test_editor_update_replays_and_only_rejects_stale_code_writes(): void {
		$first = $this->save(
			array(
				'title' => 'Editor ring',
				'meta'  => array( '_rj_code' => 'EDITOR-OLD' ),
			)
		);
		$this->assertSame( 201, $first->get_status() );
		$id     = (int) $first->get_data()['id'];
		$fields = array( 'meta' => array( '_rj_code' => 'EDITOR-NEW' ) );
		$key    = str_repeat( '3', 32 );

		$update = $this->save( $fields, $id, $key, 'EDITOR-OLD' );
		$this->assertSame( 200, $update->get_status(), (string) wp_json_encode( $update->get_data() ) );
		$this->assertSame( 'EDITOR-NEW', $this->row( $id )['code'] ?? null );

		$retry = $this->save( $fields, $id, $key, 'EDITOR-OLD' );
		$this->assertSame( 200, $retry->get_status() );
		$this->assertSame( $id, $retry->get_data()['id'] );
		$this->assertTrue( $retry->get_data()['replayed'] );

		$stale = $this->save( array( 'meta' => array( '_rj_code' => 'EDITOR-OTHER' ) ), $id, str_repeat( '4', 32 ), 'EDITOR-OLD' );
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( 'rj_stale_code', $stale->get_data()['code'] );
		$this->assertSame( 'EDITOR-NEW', $stale->get_data()['data']['stored_code'] );

		$title = $this->save( array( 'title' => 'Title only' ), $id, null, 'EDITOR-OLD' );
		$this->assertSame( 200, $title->get_status() );
		$this->assertSame( 'Title only', get_post_field( 'post_title', $id ) );
		$this->assertSame( 'EDITOR-NEW', $this->row( $id )['code'] ?? null );
	}

	/**
	 * A create interrupted before metadata cannot make a second draft.
	 *
	 * @return void
	 */
	public function test_interrupted_create_returns_existing_draft_for_review(): void {
		$key     = str_repeat( '5', 32 );
		$fields  = array(
			'title' => 'Interrupted ring',
			'meta'  => array( '_rj_code' => 'INTERRUPTED-RING' ),
		);
		$created = 0;
		$stop    = static function ( int $post_id ) use ( &$created ): void {
			$created = $post_id;
			throw new \RuntimeException( 'Stop before REST metadata.' );
		};
		add_action( 'save_post_rj_product', $stop, 2 );

		try {
			$this->save( $fields, null, $key );
			$this->fail( 'The create was expected to be interrupted.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'Stop before REST metadata.', $error->getMessage() );
		} finally {
			remove_action( 'save_post_rj_product', $stop, 2 );
		}

		$retry = $this->save( $fields, null, $key );
		$this->assertSame( 409, $retry->get_status() );
		$this->assertSame( 'rj_save_unconfirmed', $retry->get_data()['code'] );
		$this->assertGreaterThan( 0, $created );
		$this->assertSame( $created, $retry->get_data()['data']['id'] );
		$this->assertStringContainsString( 'post=' . $created, $retry->get_data()['data']['edit_url'] );
		$this->assertSame( array(), $this->row( $created ) );
		$this->assertSame( 1, (int) wp_count_posts( 'rj_product' )->draft );
	}
}
