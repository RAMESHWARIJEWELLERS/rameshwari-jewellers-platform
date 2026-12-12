<?php
/**
 * Registers the category renderer and shortcode.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Category\CategoryRepository;
use Rameshwari\Core\Category\CategoryRules;
use Rameshwari\Core\Container;
use Rameshwari\Core\Module;

/** Provides the category grid to WordPress and future frontend adapters. */
final class CategoryGridModule implements Module {

	/**
	 * Returns the module identifier.
	 *
	 * @return string
	 */
	public static function id(): string {
		return 'category_grid';
	}

	/**
	 * Depends on the Stage 5 category domain.
	 *
	 * @return array<int,string>
	 */
	public static function requires(): array {
		return array( CategoryRules::id() );
	}

	/**
	 * Registers the shared frontend entry points.
	 *
	 * @param Container $container Shared plugin container.
	 * @return void
	 */
	public function register( Container $container ): void {
		$repository = new CategoryRepository();
		$grid       = new CategoryGridRenderer( new CategoryGridQuery( $repository ), $repository );
		$container->set( CategoryGridRenderer::class, static fn(): CategoryGridRenderer => $grid );
		add_shortcode( 'rj_categories', array( $grid, 'shortcode' ) );
	}
}
