<?php
/**
 * Admin lead persistence.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Data;

/**
 * Uses the existing lead and activity tables. Capture keeps its existing writer.
 */
final class LeadManagementStore {

	/** Fields exposed to authorized lead readers. */
	private const FIELDS = 'id, created_at, status, source, object_code, phone, notes';

	/**
	 * Retrieves one bounded page, plus a row to detect a following page.
	 *
	 * @param int         $page   Page number.
	 * @param int         $size   Page size.
	 * @param string|null $status Optional status.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public function page( int $page, int $size, ?string $status ): array|\WP_Error {
		global $wpdb;

		$table  = Schema::table( 'rj_leads' );
		$offset = ( $page - 1 ) * $size;
		$fields = self::FIELDS;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Fixed projection constant, prepared identifiers and values.
		$query = null === $status
			? $wpdb->prepare( "SELECT $fields FROM %i ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $table, $size + 1, $offset )
			: $wpdb->prepare( "SELECT $fields FROM %i WHERE status = %s ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $table, $status, $size + 1, $offset );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared query above; display the current enquiry queue.
		$rows = $wpdb->get_results( $query, ARRAY_A );

		return '' === $wpdb->last_error ? (array) $rows : self::unavailable();
	}

	/**
	 * Saves supplied editable fields and their audit entry together.
	 *
	 * @param int                  $id     Lead ID.
	 * @param array<string,string> $fields Editable fields.
	 * @param \WP_User             $actor  Authorized actor.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function update( int $id, array $fields, \WP_User $actor ): array|\WP_Error {
		global $wpdb;

		$leads    = Schema::table( 'rj_leads' );
		$activity = Schema::table( 'rj_activity_log' );

		if ( ! $this->transactional( $leads, $activity ) || ! $this->transaction( 'START TRANSACTION' ) ) {
			return self::unavailable();
		}

		$committed = false;

		try {
			$columns = self::FIELDS;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed projection constant; lock just the requested row.
			$before = $wpdb->get_row( $wpdb->prepare( "SELECT $columns FROM %i WHERE id = %d FOR UPDATE", $leads, $id ), ARRAY_A );

			if ( '' !== $wpdb->last_error ) {
				return self::unavailable();
			}

			if ( ! is_array( $before ) ) {
				return new \WP_Error( 'rj_lead_not_found', 'Enquiry not found.', array( 'status' => 404 ) );
			}

			$changed = array_filter( $fields, static fn( string $value, string $key ): bool => $value !== (string) $before[ $key ], ARRAY_FILTER_USE_BOTH );

			if ( array() !== $changed ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update only the fields validated by the service.
				$updated = $wpdb->update( $leads, $changed, array( 'id' => $id ), array_fill( 0, count( $changed ), '%s' ), array( '%d' ) );

				if ( 1 !== $updated || ! $this->audit( $activity, $id, $before, $changed, $actor ) ) {
					return self::unavailable();
				}
			}

			$committed = $this->transaction( 'COMMIT' );

			return $committed ? array_replace( $before, $changed ) : self::unavailable();
		} finally {
			if ( ! $committed ) {
				$this->transaction( 'ROLLBACK' );
			}
		}
	}

	/**
	 * Writes the audit entry without storing contact details or note contents.
	 *
	 * @param string               $table   Activity table.
	 * @param int                  $id      Lead ID.
	 * @param array<string,mixed>  $before  Previous record.
	 * @param array<string,string> $changed Changed fields.
	 * @param \WP_User             $actor   Editor.
	 * @return bool
	 */
	private function audit( string $table, int $id, array $before, array $changed, \WP_User $actor ): bool {
		global $wpdb;

		$diff = array();
		if ( isset( $changed['status'] ) ) {
			$diff['status'] = array(
				'from' => (string) $before['status'],
				'to'   => $changed['status'],
			);
		}

		if ( isset( $changed['notes'] ) ) {
			$diff['notes_changed'] = true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Append only, within the same transaction as the lead update.
		return 1 === $wpdb->insert(
			$table,
			array(
				'created_at'  => current_time( 'mysql', true ),
				'user_id'     => $actor->ID,
				'user_login'  => $actor->user_login,
				'object_type' => 'lead',
				'object_id'   => $id,
				'action'      => 'lead_updated',
				'summary'     => 'Enquiry updated',
				'changes'     => wp_json_encode( $diff ),
			),
			array( '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Checks both existing tables support transactional writes.
	 *
	 * @param string $leads    Lead table.
	 * @param string $activity Activity table.
	 * @return bool
	 */
	private function transactional( string $leads, string $activity ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Refuse writes if either existing table cannot roll back.
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s) AND ENGINE = 'InnoDB'", $leads, $activity ) );

		return 2 === (int) $count && '' === $wpdb->last_error;
	}

	/**
	 * Executes a fixed transaction boundary.
	 *
	 * @param 'START TRANSACTION'|'COMMIT'|'ROLLBACK' $statement Transaction command.
	 * @return bool
	 */
	private function transaction( string $statement ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed transaction statements.
		return false !== $wpdb->query( $statement );
	}

	/**
	 * Reports a storage failure without exposing database details.
	 *
	 * @return \WP_Error
	 */
	private static function unavailable(): \WP_Error {
		return new \WP_Error( 'rj_leads_unavailable', 'Enquiries are temporarily unavailable.', array( 'status' => 503 ) );
	}
}
