<?php
/**
 * Registers private lead management independently of public capture.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Leads;

use Rameshwari\Core\Container;
use Rameshwari\Core\Data\LeadManagementStore;
use Rameshwari\Core\Module;

/** Connects REST and WordPress admin to the shared service. */
final class LeadModule implements Module {

	/**
	 * Returns the private lead management module identifier.
	 *
	 * @return string
	 */
	public static function id(): string {
		return 'lead_management';
	}

	/**
	 * No other module owns these admin operations.
	 *
	 * @return array<int,string>
	 */
	public static function requires(): array {
		return array();
	}

	/**
	 * Registers the service and routes.
	 *
	 * @param Container $container Plugin container.
	 * @return void
	 */
	public function register( Container $container ): void {
		$service = new LeadService( new LeadManagementStore() );
		$container->set( LeadService::class, static fn(): LeadService => $service );
		add_action( 'rest_api_init', array( new LeadRestController( $service ), 'register' ) );
		add_action( 'admin_menu', array( new LeadAdminScreen( $service ), 'register' ) );
	}
}
