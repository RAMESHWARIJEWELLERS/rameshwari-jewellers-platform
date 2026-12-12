<?php
/**
 * Registers the shared product grid and shortcode.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Category\CategoryRepository;
use Rameshwari\Core\Category\ResolverEngine;
use Rameshwari\Core\Container;
use Rameshwari\Core\Module;
use Rameshwari\Core\Support\Logger;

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

		/**
		 * Shared diagnostic logger.
		 *
		 * @var Logger $logger
		 */
		$logger     = $container->get( Logger::class );
		$engine     = new ResolverEngine( new CategoryRepository() );
		$categories = new CatalogueCategoryQuery( $engine );
		$archive    = new ResolverArchive( $engine, $categories, $logger );
		$card       = new ProductCardRenderer( $enquiry );
		$grid       = new ProductGridRenderer( new ProductGridQuery( $categories ), $card );
		$container->set( ProductCardRenderer::class, static fn(): ProductCardRenderer => $card );
		$container->set( ProductGridRenderer::class, static fn(): ProductGridRenderer => $grid );
		add_shortcode( 'rj_products', array( $grid, 'shortcode' ) );
		add_action( 'pre_get_posts', array( $archive, 'apply' ), 9 );
		add_filter( 'pre_handle_404', array( $archive, 'handle_missing' ), 10, 2 );
	}
}
