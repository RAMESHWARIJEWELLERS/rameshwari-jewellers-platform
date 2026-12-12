<?php
/**
 * Public reel shortcode integration coverage.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Tests\Integration\Frontend;

use Rameshwari\Core\Frontend\ReelGridRenderer;
use Rameshwari\Core\Plugin;
use WP_UnitTestCase;

/** Exercises visibility, bounds and the no-JavaScript link fallback. */
final class ReelGridTest extends WP_UnitTestCase {

	/** Registers the production taxonomies for each fixture. */
	public function set_up(): void {
		parent::set_up();
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Run production post type registration.
	}

	/** Only eligible reels enter the shared grid and slider. */
	public function test_public_selection_and_provider_links(): void {
		$gold    = self::factory()->term->create( array( 'taxonomy' => 'rj_category' ) );
		$ring    = $this->reel( 'Public Shorts' );
		$expired = $this->reel( 'Expired Shorts' );
		$hidden  = $this->reel( 'Hidden Shorts' );
		$draft   = $this->reel( 'Draft Shorts', 'draft' );
		$locked  = $this->reel( 'Protected Shorts', 'publish', 'fixture' );
		$this->reel( 'Other category' );
		update_post_meta( $expired, '_rj_expires_at', '2000-01-01 00:00:00' );
		update_post_meta( $hidden, '_rj_visibility', 'hidden' );

		foreach ( array( $ring, $expired, $hidden, $draft, $locked ) as $id ) {
			wp_set_object_terms( $id, array( $gold ), 'rj_category' );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$renderer = Plugin::instance()?->container()->get( ReelGridRenderer::class );
		$this->assertInstanceOf( ReelGridRenderer::class, $renderer );
		$html = do_shortcode( '[rj_reels layout="slider" category="' . $gold . '" show_caption="0" autoplay_muted="0"]' );
		$this->assertSame(
			$renderer->render(
				array(
					'layout'         => 'slider',
					'category'       => $gold,
					'show_caption'   => false,
					'autoplay_muted' => false,
				)
			),
			$html
		);
		$this->assertSame( 1, substr_count( $html, 'class="rj-reel-watch"' ) );
		$this->assertStringContainsString( 'Public Shorts', $html );
		$this->assertStringContainsString( 'href="https://www.youtube.com/shorts/abcDEF12345"', $html );
		$this->assertStringContainsString( 'data-rj-media="https://www.youtube-nocookie.com/embed/abcDEF12345"', $html );
		$this->assertStringNotContainsString( '<iframe ', $html );
		$this->assertStringNotContainsString( 'data-rj-reel-autoplay', $html );
		$this->assertStringNotContainsString( 'Fixture caption', $html );
		$this->assertStringNotContainsString( 'Other category', $html );
		$this->assertStringContainsString( 'No reels found.', do_shortcode( '[rj_reels category="unknown"]' ) );
	}

	/** Invalid sources degrade to a useful empty tile and output remains bounded. */
	public function test_invalid_provider_and_card_limit(): void {
		for ( $i = 0; $i <= ReelGridRenderer::MAX_ITEMS; ++$i ) {
			$this->reel( 'Reel ' . $i );
		}

		$insecure = $this->reel( 'Unavailable reel' );
		update_post_meta( $insecure, '_rj_source_url', 'https://example.invalid/shorts/abcDEF12345' );
		$html = do_shortcode( '[rj_reels count="999"]' );
		$this->assertSame( ReelGridRenderer::MAX_ITEMS, substr_count( $html, 'class="rj-reel-card"' ) );
		$this->assertStringContainsString( 'Video unavailable', $html );
		$this->assertStringNotContainsString( 'example.invalid', $html );
	}

	/**
	 * Inserts a reel with a valid provider source.
	 *
	 * @param string $title    Fixture name.
	 * @param string $status   Publication state.
	 * @param string $password Optional post password.
	 * @return int
	 */
	private function reel( string $title, string $status = 'publish', string $password = '' ): int {
		$id = self::factory()->post->create(
			array(
				'post_title'    => $title,
				'post_type'     => 'rj_reel',
				'post_status'   => $status,
				'post_password' => $password,
			)
		);
		update_post_meta( $id, '_rj_source_type', 'youtube' );
		update_post_meta( $id, '_rj_source_url', 'https://www.youtube.com/shorts/abcDEF12345' );
		update_post_meta( $id, '_rj_caption', 'Fixture caption' );

		return $id;
	}
}
