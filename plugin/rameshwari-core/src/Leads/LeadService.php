<?php
/**
 * Shared lead management operations.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Leads;

use Rameshwari\Core\Data\LeadManagementStore;
use Rameshwari\Core\Support\Sanitizer;

/**
 * Owns permissions and validation for the REST and future WordPress admin adapters.
 */
final class LeadService {

	/** The approved lead statuses. */
	public const STATUSES = array( 'new', 'contacted', 'converted', 'closed', 'spam' );

	/** Maximum rows per page. */
	public const PAGE_SIZE_MAX = 100;

	/** Keeps offsets bounded independently of page size. */
	public const PAGE_MAX = 10000;

	/**
	 * Sets the lead storage adapter.
	 *
	 * @param LeadManagementStore $store Lead storage.
	 */
	public function __construct( private LeadManagementStore $store ) {
	}

	/**
	 * Checks the existing capability for a lead operation.
	 *
	 * @param bool $write Whether the caller will edit.
	 * @return true|\WP_Error
	 */
	public function authorize( bool $write ): bool|\WP_Error {
		if ( current_user_can( $write ? 'rj_manage_leads' : 'rj_read_leads' ) ) {
			return true;
		}

		return new \WP_Error( 'rj_leads_forbidden', 'You do not have permission for this enquiry operation.', array( 'status' => is_user_logged_in() ? 403 : 401 ) );
	}

	/**
	 * Gets a bounded, optionally filtered page.
	 *
	 * @param int         $page   Page number.
	 * @param int         $size   Page size.
	 * @param string|null $status Optional status.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function listing( int $page, int $size, ?string $status ): array|\WP_Error {
		$allowed = $this->authorize( false );

		if ( $allowed instanceof \WP_Error ) {
			return $allowed;
		}

		if ( $page < 1 || $page > self::PAGE_MAX || $size < 1 || $size > self::PAGE_SIZE_MAX || ( null !== $status && ! in_array( $status, self::STATUSES, true ) ) ) {
			return $this->invalid( 'Invalid enquiry pagination or status filter.' );
		}

		$rows = $this->store->page( $page, $size, $status );

		if ( $rows instanceof \WP_Error ) {
			return $rows;
		}

		return array(
			'items'    => array_map( array( self::class, 'format' ), array_slice( $rows, 0, $size ) ),
			'page'     => $page,
			'per_page' => $size,
			'has_more' => $page < self::PAGE_MAX && count( $rows ) > $size,
		);
	}

	/**
	 * Edits only supplied status or notes.
	 *
	 * @param int          $id     Lead ID.
	 * @param array<mixed> $input  Submitted fields.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function update( int $id, array $input ): array|\WP_Error {
		$allowed = $this->authorize( true );

		if ( $allowed instanceof \WP_Error ) {
			return $allowed;
		}

		if ( $id < 1 || array() === $input || array_diff_key( $input, array_fill_keys( array( 'status', 'notes' ), true ) ) ) {
			return $this->invalid( 'Supply a valid enquiry ID and only status or notes.' );
		}

		$fields = array();
		if ( array_key_exists( 'status', $input ) ) {
			if ( ! is_string( $input['status'] ) || ! in_array( $input['status'], self::STATUSES, true ) ) {
				return $this->invalid( 'Invalid enquiry status.' );
			}
			$fields['status'] = $input['status'];
		}

		if ( array_key_exists( 'notes', $input ) ) {
			if ( ! is_string( $input['notes'] ) || strlen( $input['notes'] ) > 16000 ) {
				return $this->invalid( 'Notes must be text up to 16,000 bytes.' );
			}
			$fields['notes'] = Sanitizer::textarea( $input['notes'] );
		}

		$row = $this->store->update( $id, $fields, wp_get_current_user() );

		return $row instanceof \WP_Error ? $row : array_intersect_key( self::format( $row ), array_fill_keys( array( 'id', 'status', 'notes' ), true ) );
	}

	/**
	 * Allows only the public contract of the private lead management interface.
	 *
	 * @param array<string,mixed> $row Stored record.
	 * @return array<string,mixed>
	 */
	private static function format( array $row ): array {
		return array(
			'id'          => (int) $row['id'],
			'created_at'  => (string) $row['created_at'],
			'status'      => (string) $row['status'],
			'source'      => (string) $row['source'],
			'object_code' => (string) $row['object_code'],
			'phone'       => (string) $row['phone'],
			'notes'       => (string) $row['notes'],
		);
	}

	/**
	 * Returns a stable validation error.
	 *
	 * @param string $message Error detail.
	 * @return \WP_Error
	 */
	private function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'rj_lead_invalid', $message, array( 'status' => 400 ) );
	}
}
