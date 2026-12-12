<?php
/**
 * Registers the product gallery on native product pages.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Container;
use Rameshwari\Core\Module;
use Rameshwari\Core\Product\ProductModule;
use Rameshwari\Core\Product\ProductRepository;
use Rameshwari\Core\Services\Media\Gallery;
use Rameshwari\Core\Services\Media\MediaModule;

/** Provides one gallery renderer to WordPress and future theme adapters. */
final class ProductGalleryModule implements Module {

	/**
	 * Returns the module identifier.
	 *
	 * @return string
	 */
	public static function id(): string {
		return 'product_gallery';
	}

	/**
	 * Uses the product and media domains.
	 *
	 * @return array<int,string>
	 */
	public static function requires(): array {
		return array( ProductModule::id(), MediaModule::id() );
	}

	/**
	 * Registers the renderer and native content adapter.
	 *
	 * @param Container $container Shared plugin container.
	 * @return void
	 */
	public function register( Container $container ): void {
		$renderer = new ProductGalleryRenderer( new Gallery() );
		$container->set( ProductGalleryRenderer::class, static fn(): ProductGalleryRenderer => $renderer );
		add_filter(
			'the_content',
			static function ( string $content ) use ( $renderer ): string {
				$id = get_the_ID();

				if ( ! $id || is_feed() || ! is_singular( ProductRepository::TYPE ) || get_queried_object_id() !== $id ) {
					return $content;
				}

				return $renderer->render( $id, true ) . $content;
			}
		);
	}
}
