<?php
/**
 * Registers the public reel renderer.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Container;
use Rameshwari\Core\Data\Meta;
use Rameshwari\Core\Domain\Reel\ReelRepository;
use Rameshwari\Core\Domain\Reel\ReelSourceResolver;
use Rameshwari\Core\Module;
use Rameshwari\Core\Services\Media\UploadValidator;
use Rameshwari\Core\Support\Logger;

/** Exposes the same renderer to WordPress and future theme adapters. */
final class ReelGridModule implements Module {

	/** Returns the module identifier. */
	public static function id(): string {
		return 'reel_grid';
	}

	/**
	 * Registers after the taxonomy and metadata definitions.
	 *
	 * @return array<int,string>
	 */
	public static function requires(): array {
		return array( Meta::id() );
	}

	/**
	 * Registers the shortcode and the renderer.
	 *
	 * @param Container $container Shared container.
	 * @return void
	 */
	public function register( Container $container ): void {
		/**
		 * Shared diagnostic logger.
		 *
		 * @var Logger $logger
		 */
		$logger   = $container->get( Logger::class );
		$renderer = new ReelGridRenderer( new ReelRepository(), new ReelSourceResolver( new UploadValidator(), $logger, array(), false ) );
		$container->set( ReelGridRenderer::class, static fn(): ReelGridRenderer => $renderer );
		add_shortcode( 'rj_reels', array( $renderer, 'shortcode' ) );
	}
}
