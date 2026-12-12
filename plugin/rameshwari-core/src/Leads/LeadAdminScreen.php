<?php
/**
 * WordPress enquiry list and inline status and note editing.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Leads;

/** Presents the shared service through standard WordPress admin forms. */
final class LeadAdminScreen {

	private const SLUG = 'rj-enquiries';

	private const PAGE_SIZE = 25;

	/**
	 * Sets the shared application service.
	 *
	 * @param LeadService $service Lead service.
	 */
	public function __construct( private LeadService $service ) {
	}

	/**
	 * Registers the Enquiries menu for authorized readers.
	 *
	 * @return void
	 */
	public function register(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- Existing capability registered by Data\Capabilities.
		add_menu_page( 'Enquiries', 'Enquiries', 'rj_read_leads', self::SLUG, array( $this, 'render' ), 'dashicons-format-chat' );
	}

	/**
	 * Renders the current page and handles edits from its nonce-protected form.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( true !== $this->service->authorize( false ) ) {
			wp_die( 'You do not have permission to view enquiries.', '', array( 'response' => 403 ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list pagination.
		$page = isset( $_GET['rj_lead_page'] ) && is_scalar( $_GET['rj_lead_page'] ) ? max( 1, min( LeadService::PAGE_MAX, absint( $_GET['rj_lead_page'] ) ) ) : 1;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status filter, checked against the status list below.
		$filter = isset( $_GET['rj_lead_status'] ) && is_string( $_GET['rj_lead_status'] ) ? sanitize_key( wp_unslash( $_GET['rj_lead_status'] ) ) : '';
		$status = in_array( $filter, LeadService::STATUSES, true ) ? $filter : null;

		$save = null;
		if ( 'post' === sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			$save = $this->save();
		}

		$result = $this->service->listing( $page, self::PAGE_SIZE, $status );
		$editor = true === $this->service->authorize( true );

		echo '<div class="wrap"><h1>Enquiries</h1>';
		if ( null !== $save ) {
			$this->notice( $save['result'] instanceof \WP_Error ? $save['result']->get_error_message() : 'Enquiry saved.', $save['result'] instanceof \WP_Error );
		}

		$this->filter( $status );

		if ( $result instanceof \WP_Error ) {
			$this->notice( $result->get_error_message(), true );
		} elseif ( empty( $result['items'] ) ) {
			echo '<p>' . esc_html( null === $status && 1 === $page ? 'No enquiries yet.' : 'No enquiries match this page or filter.' ) . '</p>';
		} else {
			$this->table( $result['items'], $editor, $save );
		}

		$this->pagination( $page, $status, is_array( $result ) && true === $result['has_more'] );
		echo '</div>';
	}

	/**
	 * Validates one form, preserving submitted fields for a failed save.
	 *
	 * @return array{id:int,fields:array<string,string>,result:array<string,mixed>|\WP_Error}
	 */
	private function save(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The positive ID scopes the nonce checked before any update.
		$id = isset( $_POST['rj_lead_id'] ) && is_scalar( $_POST['rj_lead_id'] ) ? absint( $_POST['rj_lead_id'] ) : 0;
		check_admin_referer( 'rj_edit_lead_' . $id, 'rj_lead_nonce' );

		$input = array();
		foreach ( array( 'status', 'notes' ) as $key ) {
			if ( array_key_exists( $key, $_POST ) ) {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The service validates and sanitizes; redisplayed values are escaped.
				$input[ $key ] = wp_unslash( $_POST[ $key ] );
			}
		}

		return array(
			'id'     => $id,
			'fields' => array_filter( $input, 'is_string' ),
			'result' => $this->service->update( $id, $input ),
		);
	}

	/**
	 * Renders the read-only status filter.
	 *
	 * @param string|null $status Active filter.
	 * @return void
	 */
	private function filter( ?string $status ): void {
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		echo '<label for="rj-lead-status-filter">Status</label> ';
		echo '<select id="rj-lead-status-filter" name="rj_lead_status"><option value="">All statuses</option>';
		$this->status_options( $status ?? '' );
		echo '</select> <button type="submit" class="button">Filter</button></form>';
	}

	/**
	 * Renders a page of enquiries with an edit form per row for managers.
	 *
	 * @param array<int,array<string,mixed>>                                                      $items  Authorized lead rows.
	 * @param bool                                                                                $editor Editing allowed.
	 * @param array{id:int,fields:array<string,string>,result:array<string,mixed>|\WP_Error}|null $save   Submitted form.
	 * @return void
	 */
	private function table( array $items, bool $editor, ?array $save ): void {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( 'Received (UTC)', 'Source', 'Product Code', 'Phone', 'Status and notes' ) as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $items as $item ) {
			echo '<tr>';
			foreach ( array( 'created_at', 'source', 'object_code', 'phone' ) as $key ) {
				echo '<td>' . esc_html( (string) $item[ $key ] ) . '</td>';
			}
			echo '<td>';
			$id     = (int) $item['id'];
			$status = (string) $item['status'];
			$notes  = (string) $item['notes'];

			if ( $editor ) {
				$submitted = null !== $save && $save['id'] === $id && $save['result'] instanceof \WP_Error ? $save['fields'] : array();
				$this->form( $id, $submitted['status'] ?? $status, $submitted['notes'] ?? $notes );
			} else {
				echo '<p>' . esc_html( ucfirst( $status ) ) . '</p><p>' . esc_html( $notes ) . '</p>';
			}
			echo '</td></tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Renders the editable status and note fields for a single enquiry.
	 *
	 * @param int    $id     Lead ID.
	 * @param string $status Selected status.
	 * @param string $notes  Current or submitted notes.
	 * @return void
	 */
	private function form( int $id, string $status, string $notes ): void {
		$status_field = 'rj-lead-status-' . $id;
		$notes_field  = 'rj-lead-notes-' . $id;

		$this->open_form( $id );
		echo '<label for="' . esc_attr( $status_field ) . '">Status</label> ';
		echo '<select id="' . esc_attr( $status_field ) . '" name="status">';
		$this->status_options( $status );
		echo '</select> <button type="submit" class="button">Save status</button></form>';
		$this->open_form( $id );
		echo '<p><label for="' . esc_attr( $notes_field ) . '">Notes</label><br>';
		echo '<textarea id="' . esc_attr( $notes_field ) . '" name="notes" rows="2">' . esc_textarea( $notes ) . '</textarea></p>';
		echo '<button type="submit" class="button">Save notes</button></form>';
	}

	/**
	 * Opens a form scoped to one enquiry.
	 *
	 * @param int $id Lead ID.
	 * @return void
	 */
	private function open_form( int $id ): void {
		echo '<form method="post"><input type="hidden" name="rj_lead_id" value="' . esc_attr( (string) $id ) . '">';
		echo '<input type="hidden" name="rj_lead_nonce" value="' . esc_attr( wp_create_nonce( 'rj_edit_lead_' . $id ) ) . '">';
	}

	/**
	 * Renders the shared status choices.
	 *
	 * @param string $selected Selected value.
	 * @return void
	 */
	private function status_options( string $selected ): void {
		if ( '' !== $selected && ! in_array( $selected, LeadService::STATUSES, true ) ) {
			echo '<option value="' . esc_attr( $selected ) . '" selected>' . esc_html( $selected ) . '</option>';
		}

		foreach ( LeadService::STATUSES as $status ) {
			echo '<option value="' . esc_attr( $status ) . '"' . selected( $selected, $status, false ) . '>' . esc_html( ucfirst( $status ) ) . '</option>';
		}
	}

	/**
	 * Renders links to neighbouring pages.
	 *
	 * @param int         $page     Current page.
	 * @param string|null $status   Active filter.
	 * @param bool        $has_more Another page exists.
	 * @return void
	 */
	private function pagination( int $page, ?string $status, bool $has_more ): void {
		$args = array( 'page' => self::SLUG );
		if ( null !== $status ) {
			$args['rj_lead_status'] = $status;
		}

		echo '<p>';
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( $args + array( 'rj_lead_page' => $page - 1 ), admin_url( 'admin.php' ) ) ) . '">Previous</a> ';
		}
		if ( $has_more ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( $args + array( 'rj_lead_page' => $page + 1 ), admin_url( 'admin.php' ) ) ) . '">Next</a>';
		}
		echo '</p>';
	}

	/**
	 * Shows the save or list outcome.
	 *
	 * @param string $message Authorized notice.
	 * @param bool   $failure Failure outcome.
	 * @return void
	 */
	private function notice( string $message, bool $failure ): void {
		echo '<div class="notice ' . ( $failure ? 'notice-error' : 'notice-success' ) . '"><p>' . esc_html( $message ) . '</p></div>';
	}
}
