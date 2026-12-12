<?php
/**
 * Registers the shared product grid and shortcode.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Container;
use Rameshwari\Core\Module;

/** Connects the public product card and grid to the frontend registry. */
final class ProductGridModule implements Module {

	/**
	 * Returns the module identifier.
	 *
	 * @return string
	 */
	public static function id(): string {
		return 'product_grid';
	}

	/**
	 * Uses the existing product enquiry renderer.
	 *
	 * @return array<int,string>
	 */
	public static function requires(): array {
		return array( EnquiryModule::id() );
	}

	/**
	 * Registers the shared rendering entry points.
	 *
	 * @param Container $container Shared plugin container.
	 * @return void
	 */
	public function register( Container $container ): void {
		if ( ! $container->has( EnquiryRenderer::class ) ) {
			return;
		}

		$enquiry = $container->get( EnquiryRenderer::class );

		if ( ! $enquiry instanceof EnquiryRenderer ) {
			return;
		}

		$card = new ProductCardRenderer( $enquiry );
		$grid = new ProductGridRenderer( new ProductGridQuery(), $card );
		$container->set( ProductCardRenderer::class, static fn(): ProductCardRenderer => $card );
		$container->set( ProductGridRenderer::class, static fn(): ProductGridRenderer => $grid );
		add_shortcode( 'rj_products', array( $grid, 'shortcode' ) );
	}
}
