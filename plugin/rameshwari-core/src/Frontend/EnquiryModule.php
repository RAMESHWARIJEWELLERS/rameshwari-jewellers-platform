<?php
/**
 * Registers the product enquiry shortcode and its form-field transport.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Container;
use Rameshwari\Core\Module;
use Rameshwari\Core\WhatsApp\LeadHandler;
use Rameshwari\Core\WhatsApp\PublicBridge;
use Rameshwari\Core\WhatsApp\WhatsAppModule;

/** Connects the frontend to the existing WhatsApp module. */
final class EnquiryModule implements Module {

	/**
	 * Returns the module ID.
	 *
	 * @return string
	 */
	public static function id(): string {
		return 'enquiry_frontend';
	}

	/**
	 * Declares the WhatsApp service dependency.
	 *
	 * @return array<int,string>
	 */
	public static function requires(): array {
		return array( WhatsAppModule::id() );
	}

	/**
	 * Registers frontend entry points.
	 *
	 * @param Container $container Shared plugin container.
	 * @return void
	 */
	public function register( Container $container ): void {
		$handler = $container->get( 'whatsapp.handler' );

		if ( ! $handler instanceof LeadHandler ) {
			return;
		}

		$renderer = new EnquiryRenderer( new PublicBridge(), $handler );
		$container->set( EnquiryRenderer::class, static fn(): EnquiryRenderer => $renderer );
		add_shortcode( 'rj_whatsapp', array( $renderer, 'shortcode' ) );
		add_action( 'wp_ajax_' . EnquiryRenderer::FIELDS_ACTION, array( $renderer, 'send_fields' ) );
		add_action( 'wp_ajax_nopriv_' . EnquiryRenderer::FIELDS_ACTION, array( $renderer, 'send_fields' ) );
	}
}
