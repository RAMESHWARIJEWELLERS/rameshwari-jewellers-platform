<?php
/**
 * Private lead management and Stage 10 capture compatibility.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Tests\Integration\Leads;

use Rameshwari\Core\Data\Schema;
use Rameshwari\Core\WhatsApp\LeadRepository;
use Rameshwari\Tests\Integration\DatabaseTestCase;

/** Exercises the real routes, existing tables and the existing capture writer. */
final class LeadManagementTest extends DatabaseTestCase {

	/** Creates the existing schema without fixtures from a live site. */
	public function set_up(): void {
		parent::set_up();
		$this->assertTrue( $this->install() );
	}

	/**
	 * Sends a request through the normal REST dispatcher.
	 *
	 * @param string              $method HTTP method.
	 * @param string              $suffix Route suffix.
	 * @param array<string,mixed> $input  Request parameters.
	 * @return \WP_REST_Response
	 */
	private function request( string $method, string $suffix = '', array $input = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( $method, '/rj/v1/leads' . $suffix );

		if ( 'PATCH' === $method ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $input ) );
		} else {
			$request->set_query_params( $input );
		}

		return rest_do_request( $request );
	}

	/**
	 * Creates a synthetic lead through Stage 10's current writer.
	 *
	 * @param int $object_id Product ID to distinguish fixtures.
	 * @return int
	 */
	private function lead( int $object_id = 17 ): int {
		$id = ( new LeadRepository() )->record(
			array(
				'source'      => 'product',
				'object_id'   => $object_id,
				'object_code' => 'RJ-TEST-' . $object_id,
				'customer_id' => 21,
				'phone'       => '919876543210',
				'message'     => 'Fixture enquiry',
				'page_url'    => 'https://example.test/case',
				'referrer'    => 'https://example.test/source',
				'ip_hash'     => str_repeat( 'b', 64 ),
			)
		);

		$this->assertGreaterThan( 0, $id );

		return $id;
	}

	/**
	 * Reads the exact persisted row.
	 *
	 * @param string $table Existing table.
	 * @param int    $id    Record ID.
	 * @return array<string,mixed>
	 */
	private function row( string $table, int $id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test inspection of committed state.
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( $table ), $id ), ARRAY_A );
	}

	/**
	 * Anonymous visitors, customers and catalogue managers cannot reach the data.
	 *
	 * @return void
	 */
	public function test_permissions_distinguish_reader_manager_and_unrelated_roles(): void {
		$id = $this->lead();

		foreach ( array( '', 'rj_customer', 'rj_catalogue_manager', 'administrator', 'rj_enquiry_agent' ) as $role ) {
			$user = '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) );
			wp_set_current_user( $user );
			$expected = '' === $role ? 401 : ( in_array( $role, array( 'administrator', 'rj_enquiry_agent' ), true ) ? 200 : 403 );
			$this->assertSame( $expected, $this->request( 'GET' )->get_status(), $role );
			$this->assertSame( $expected, $this->request( 'PATCH', '/' . $id, array( 'status' => 'contacted' ) )->get_status(), $role );
		}

		$id_reader = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		( new \WP_User( $id_reader ) )->add_cap( 'rj_read_leads' );
		wp_set_current_user( $id_reader );
		$this->assertSame( 200, $this->request( 'GET' )->get_status() );
		$this->assertSame( 403, $this->request( 'PATCH', '/' . $id, array( 'status' => 'new' ) )->get_status() );
	}

	/**
	 * Lists newest first, with a stable ID tie-break and bounded responses.
	 *
	 * @return void
	 */
	public function test_list_pagination_filter_and_private_projection(): void {
		$first = $this->lead();
		$last  = $this->lead( 18 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'rj_enquiry_agent' ) ) );
		$response = $this->request( 'GET', '', array( 'per_page' => 1 ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'private, no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( $last, $response->get_data()['items'][0]['id'] );
		$this->assertTrue( $response->get_data()['has_more'] );
		$this->assertArrayNotHasKey( 'ip_hash', $response->get_data()['items'][0] );
		$this->assertArrayNotHasKey( 'customer_id', $response->get_data()['items'][0] );

		$page = $this->request(
			'GET',
			'',
			array(
				'per_page' => 1,
				'page'     => 2,
			)
		)->get_data();
		$this->assertSame( $first, $page['items'][0]['id'] );
		$this->assertFalse( $page['has_more'] );
		$this->assertSame( array(), $this->request( 'GET', '', array( 'status' => 'contacted' ) )->get_data()['items'] );
		$this->assertSame( 400, $this->request( 'GET', '', array( 'per_page' => 101 ) )->get_status() );
	}

	/**
	 * Captured identity survives edits, invalid requests, retries and recapture.
	 *
	 * @return void
	 */
	public function test_updates_and_audit_keep_capture_fields_intact(): void {
		$id   = $this->lead();
		$user = self::factory()->user->create( array( 'role' => 'rj_enquiry_agent' ) );
		wp_set_current_user( $user );

		$before = $this->row( 'rj_leads', $id );
		$route  = '/' . $id;
		$fields = array(
			'status' => 'contacted',
			'notes'  => "नमस्ते\nCall back",
		);

		$this->assertSame( 400, $this->request( 'PATCH', $route, array( 'phone' => '' ) )->get_status() );
		$this->assertSame( 400, $this->request( 'PATCH', $route, array( 'status' => 'invalid' ) )->get_status() );
		$this->assertSame( 404, $this->request( 'PATCH', '/99999', $fields )->get_status() );
		$this->assertSame( $before, $this->row( 'rj_leads', $id ) );
		$this->assertSame( 200, $this->request( 'PATCH', $route, $fields )->get_status() );
		$this->assertSame( array_replace( $before, $fields ), $this->row( 'rj_leads', $id ) );

		$audit = $this->row( 'rj_activity_log', 1 );
		$this->assertSame( 'lead_updated', $audit['action'] );
		$this->assertSame( $user, (int) $audit['user_id'] );
		$this->assertSame( $id, (int) $audit['object_id'] );
		$this->assertStringContainsString( 'notes_changed', (string) $audit['changes'] );
		$this->assertStringNotContainsString( 'Call back', (string) $audit['changes'] );
		$this->assertSame( 200, $this->request( 'PATCH', $route, $fields )->get_status() );
		$this->assertSame( array(), $this->row( 'rj_activity_log', 2 ) );
		$this->assertSame( $id, $this->lead() );
		$this->assertSame( array_replace( $before, $fields ), $this->row( 'rj_leads', $id ) );
	}

	/**
	 * A real audit insert failure rolls the lead write back in the test database.
	 *
	 * @return void
	 */
	public function test_audit_failure_rolls_back_lead_status(): void {
		global $wpdb;

		$id = $this->lead();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$table = Schema::table( 'rj_activity_log' );
		$break = static fn( string $sql ): string => str_starts_with( $sql, "INSERT INTO `$table`" ) ? 'INSERT INTO rj_test_missing_audit_table (id) VALUES (1)' : $sql;
		$prior = $wpdb->suppress_errors();
		add_filter( 'query', $break );

		try {
			$response = $this->request( 'PATCH', '/' . $id, array( 'status' => 'contacted' ) );
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $prior );
		}

		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( 'rj_leads_unavailable', $response->get_data()['code'] );
		$this->assertSame( 'new', $this->row( 'rj_leads', $id )['status'] );
		$this->assertSame( array(), $this->row( 'rj_activity_log', 1 ) );
	}
}
