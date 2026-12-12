<?php
/**
 * Product module.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Product;

use Rameshwari\Core\Data\ProductIndex;

use Rameshwari\Core\Category\AssignmentGuard;
use Rameshwari\Core\Category\CategoryRepository;
use Rameshwari\Core\Category\CategoryRules;
use Rameshwari\Core\Category\ResolverEngine;
use Rameshwari\Core\Container;
use Rameshwari\Core\Data\Meta;
use Rameshwari\Core\Data\PostTypes;
use Rameshwari\Core\Data\Taxonomies;
use Rameshwari\Core\Module;
use Rameshwari\Core\Support\Lock;

/**
 * Registers the product write guard. Registers no post type, taxonomy, meta
 * key, option, route or table: Stage 4 owns those.
 */
final class ProductModule implements Module {

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public static function id(): string {
		return 'product';
	}

	/**
	 * Needs the registries and the category rules.
	 *
	 * @return array<int,string>
	 */
	public static function requires(): array {
		return array( PostTypes::id(), Taxonomies::id(), Meta::id(), CategoryRules::id() );
	}

	/**
	 * Hooks the guard.
	 *
	 * @param Container $container Shared container.
	 * @return void
	 */
	public function register( Container $container ): void {
		ProductGuard::register();
		ProductIndex::register();
		ProductRestSave::register();
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_assets' ) );
	}

	/**
	 * Loads the Product Code and Gallery panels on the product block editor only.
	 *
	 * @return void
	 */
	public static function editor_assets(): void {
		$screen = get_current_screen();

		if ( null === $screen || ProductRepository::TYPE !== $screen->post_type ) {
			return;
		}

		wp_enqueue_script(
			'rj-product-editor',
			plugins_url( 'assets/product-editor.js', RJ_FILE ),
			array( 'wp-api-fetch', 'wp-components', 'wp-data', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-notices', 'wp-plugins' ),
			RJ_VERSION,
			true
		);
		wp_enqueue_script(
			'rj-product-gallery-editor',
			plugins_url( 'assets/product-gallery-editor.js', RJ_FILE ),
			array( 'wp-block-editor', 'wp-components', 'wp-core-data', 'wp-data', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-html-entities', 'wp-i18n', 'wp-plugins' ),
			RJ_VERSION,
			true
		);
	}

	/**
	 * A service wired to the Stage 5 category contracts.
	 *
	 * @return ProductService
	 */
	public static function service(): ProductService {
		$categories = new CategoryRepository();

		return new ProductService( new ProductRepository(), new AssignmentGuard( $categories, new ResolverEngine( $categories ) ), new Lock() );
	}
}
