<?php
/**
 * Private enquiry endpoints.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Leads;

/**
 * Adapts the shared lead service to the WordPress REST API.
 */
final class LeadRestController {

	/**
	 * Sets the shared application service.
	 *
	 * @param LeadService $service Lead service.
	 */
	public function __construct( private LeadService $service ) {
	}

	/**
	 * Registers only admin listing and update routes.
	 *
	 * @return void
	 */
	public function register(): void {
		register_rest_route(
			'rj/v1',
			'/leads',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'listing' ),
				'permission_callback' => fn() => $this->service->authorize( false ),
				'args'                => array(
					'page'     => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
						'maximum' => LeadService::PAGE_MAX,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 25,
						'minimum' => 1,
						'maximum' => LeadService::PAGE_SIZE_MAX,
					),
					'status'   => array(
						'type' => 'string',
						'enum' => LeadService::STATUSES,
					),
				),
			)
		);

		register_rest_route(
			'rj/v1',
			'/leads/(?P<id>[1-9][0-9]*)',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( $this, 'update' ),
				'permission_callback' => fn() => $this->service->authorize( true ),
				'args'                => array(
					'id' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => PHP_INT_MAX,
					),
				),
			)
		);
	}

	/**
	 * Returns a paginated result.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function listing( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$status = $request->get_param( 'status' );
		$result = $this->service->listing( (int) $request->get_param( 'page' ), (int) $request->get_param( 'per_page' ), is_string( $status ) ? $status : null );

		return $this->respond( $result );
	}

	/**
	 * Edits a lead with status or notes from the JSON body.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id    = filter_var( $request->get_url_params()['id'] ?? null, FILTER_VALIDATE_INT );
		$input = $request->get_json_params();

		return $this->respond( $this->service->update( is_int( $id ) ? $id : 0, is_array( $input ) ? $input : array() ) );
	}

	/**
	 * Prevents shared caches from retaining enquiry responses.
	 *
	 * @param array<string,mixed>|\WP_Error $result Application result.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function respond( array|\WP_Error $result ): \WP_REST_Response|\WP_Error {
		if ( $result instanceof \WP_Error ) {
			return $result;
		}

		$response = new \WP_REST_Response( $result );
		$response->header( 'Cache-Control', 'private, no-store' );

		return $response;
	}
}
