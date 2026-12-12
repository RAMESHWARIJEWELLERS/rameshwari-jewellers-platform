<?php
/**
 * Shared image gallery for the public product detail page.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Product\ProductModule;
use Rameshwari\Core\Services\Media\Gallery;

/** Preserves the media service's featured-first photo order. */
final class ProductGalleryRenderer {

	/**
	 * Uses the existing ordered media list.
	 *
	 * @param Gallery $gallery Product gallery service.
	 */
	public function __construct( private Gallery $gallery ) {
	}

	/**
	 * Renders product photos. The stock template already has a featured image.
	 *
	 * @param int  $id Product ID.
	 * @param bool $skip_single_cover Avoid repeating a lone featured image in native content.
	 * @return string
	 * @phpstan-impure
	 */
	public function render( int $id, bool $skip_single_cover = false ): string {
		if ( $id < 1 ) {
			return '';
		}

		$post = get_post( $id );

		if ( ! $post instanceof \WP_Post || '' !== $post->post_password || ! ProductModule::service()->is_public( $id ) ) {
			return '';
		}

		$photos = array();

		foreach ( array_slice( $this->gallery->ordered( $id ), 0, 13 ) as $attachment ) {
			if ( wp_attachment_is_image( $attachment ) && wp_get_attachment_image_url( $attachment, 'full' ) ) {
				$photos[] = $attachment;
			}
		}

		if ( array() === $photos || ( $skip_single_cover && array( (int) get_post_thumbnail_id( $id ) ) === $photos ) ) {
			return '';
		}

		wp_enqueue_style( 'rj-product-gallery', plugins_url( 'assets/product-gallery.css', RJ_FILE ), array(), RJ_VERSION );
		wp_enqueue_script( 'rj-product-gallery', plugins_url( 'assets/product-gallery.js', RJ_FILE ), array(), RJ_VERSION, true );

		$heading = __( 'Product photos', 'rameshwari' );
		$slides  = '';
		$thumbs  = '';

		foreach ( $photos as $index => $attachment ) {
			/* translators: 1: Photo number. 2: Total photos. */
			$label = sprintf( __( 'Photo %1$d of %2$d', 'rameshwari' ), $index + 1, count( $photos ) );
			$url   = (string) wp_get_attachment_image_url( $attachment, 'full' );
			$image = wp_get_attachment_image( $attachment, 'large', false, array( 'loading' => 0 === $index ? 'eager' : 'lazy' ) );
			$thumb = wp_get_attachment_image(
				$attachment,
				'thumbnail',
				false,
				array(
					'alt'     => '',
					'loading' => 'lazy',
				)
			);

			$slides .= '<a class="rj-gallery-slide" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '"' .
				( 0 === $index ? '' : ' hidden' ) . '>' . wp_kses_post( $image ) . '</a>';
			$thumbs .= '<li><a class="rj-gallery-thumb" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '"' .
				( 0 === $index ? ' aria-current="true"' : '' ) . '>' . wp_kses_post( $thumb ) . '</a></li>';
		}

		return '<section class="rj-product-gallery" aria-label="' . esc_attr( $heading ) . '">' .
			'<div class="rj-gallery-stage">' . $slides . '</div>' .
			( count( $photos ) > 1 ? '<ul class="rj-gallery-thumbs" role="list">' . $thumbs . '</ul>' : '' ) .
			'<dialog class="rj-gallery-dialog" aria-label="' . esc_attr( $heading ) . '">' .
			'<div class="rj-gallery-controls">' . self::button( 'close', __( 'Close', 'rameshwari' ) ) .
			self::button( 'previous', __( 'Previous photo', 'rameshwari' ), count( $photos ) < 2 ) .
			self::button( 'next', __( 'Next photo', 'rameshwari' ), count( $photos ) < 2 ) .
			self::button( 'zoom', __( 'Zoom', 'rameshwari' ) ) . '</div>' .
			'<div class="rj-gallery-zoom-stage"><img alt=""></div><p class="rj-gallery-position" aria-live="polite"></p>' .
			'</dialog></section>';
	}

	/**
	 * Renders one gallery control.
	 *
	 * @param string $action Control action.
	 * @param string $label  Visible label.
	 * @param bool   $hidden Whether the control is inapplicable.
	 * @return string
	 */
	private static function button( string $action, string $label, bool $hidden = false ): string {
		return '<button type="button" data-rj-gallery-action="' . esc_attr( $action ) . '"' .
			( $hidden ? ' hidden' : '' ) . '>' . esc_html( $label ) . '</button>';
	}
}
