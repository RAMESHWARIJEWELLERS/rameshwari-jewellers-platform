<?php
/**
 * Shared frontend product enquiry button.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\WhatsApp\IntentIssuer;
use Rameshwari\Core\WhatsApp\LeadCapture;
use Rameshwari\Core\WhatsApp\LeadHandler;
use Rameshwari\Core\WhatsApp\PublicBridge;

/**
 * Renders a usable link with progressive enhancement for lead capture.
 * Cached markup holds no nonce or single-use intent.
 */
final class EnquiryRenderer {

	/** WordPress AJAX action issuing a fresh form for a public product. */
	public const FIELDS_ACTION = 'rj_product_enquiry_fields';

	/**
	 * Connects the existing URL and capture services.
	 *
	 * @param PublicBridge $bridge  Existing URL bridge.
	 * @param LeadHandler  $handler Existing capture handler.
	 */
	public function __construct( private PublicBridge $bridge, private LeadHandler $handler ) {
	}

	/**
	 * Renders the product enquiry shortcode.
	 *
	 * @param array<string,mixed>|string $attributes Shortcode attributes.
	 * @return string
	 */
	public function shortcode( array|string $attributes ): string {
		$attributes = shortcode_atts( array( 'id' => get_the_ID() ), is_array( $attributes ) ? $attributes : array(), 'rj_whatsapp' );
		$id         = self::product_id( $attributes['id'] );

		return null === $id ? '' : $this->render( $id );
	}

	/**
	 * Renders a single public product button for any frontend adapter.
	 *
	 * @param int $id Product ID.
	 * @return string
	 */
	public function render( int $id ): string {
		if ( null === self::product_id( $id ) ) {
			return '';
		}

		$url = $this->bridge->url(
			array(
				'type'      => 'product',
				'object_id' => $id,
			)
		);

		if ( '' === $url ) {
			return '';
		}

		// Preserve Stage 10's call-us fallback as a direct phone link.
		if ( str_starts_with( $url, 'tel:' ) ) {
			return '<a class="rj-product-enquiry" href="' . esc_url( $url ) . '">Call us</a>';
		}

		wp_enqueue_script( 'rj-product-enquiry', plugins_url( 'assets/product-enquiry.js', RJ_FILE ), array(), RJ_VERSION, true );

		$fields = add_query_arg(
			array(
				'action'  => self::FIELDS_ACTION,
				'product' => $id,
			),
			admin_url( 'admin-ajax.php', 'relative' )
		);
		$submit = add_query_arg( 'action', LeadHandler::ACTION, admin_url( 'admin-post.php', 'relative' ) );

		return '<a class="rj-product-enquiry" href="' . esc_url( $url ) . '" data-rj-enquiry-fields="' . esc_url( $fields ) .
			'" data-rj-enquiry-submit="' . esc_url( $submit ) . '" data-rj-enquiry-dwell="' . esc_attr( (string) LeadCapture::DWELL ) .
			'" data-rj-enquiry-ttl="' . esc_attr( (string) IntentIssuer::TTL ) . '">WhatsApp Enquiry</a>';
	}

	/**
	 * Provides uncached fields using Stage 10's existing intent issuer.
	 *
	 * @return void
	 */
	public function send_fields(): void {
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );

		if ( 'get' !== sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			header( 'Allow: GET' );
			wp_send_json_error( null, 405 );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended -- The strict parser validates the public ID. This read issues a nonce and writes no lead.
		$raw = isset( $_GET['product'] ) ? wp_unslash( $_GET['product'] ) : null;
		$id  = self::product_id( $raw );

		if ( null === $id ) {
			wp_send_json_error( array( 'code' => 'rj_enquiry_unavailable' ), 404 );
		}

		$fields = $this->handler->form_fields( 'product', $id );

		if ( null === $fields ) {
			wp_send_json_error( array( 'code' => 'rj_enquiry_unavailable' ), 404 );
		}

		wp_send_json_success( $fields );
	}

	/**
	 * Accepts positive IDs in the capture handler's supported range.
	 *
	 * @param mixed $value Supplied product ID.
	 * @return int|null
	 */
	private static function product_id( mixed $value ): ?int {
		if ( ( ! is_string( $value ) && ! is_int( $value ) ) || 1 !== preg_match( '/^[1-9][0-9]{0,11}$/D', (string) $value ) ) {
			return null;
		}

		$id = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );

		return is_int( $id ) ? $id : null;
	}
}
