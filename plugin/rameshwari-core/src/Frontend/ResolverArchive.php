<?php
/**
 * Connects native category resolver URLs to the public catalogue query.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Category\ResolverEngine;
use Rameshwari\Core\Product\ProductModule;
use Rameshwari\Core\Product\ProductRepository;
use Rameshwari\Core\Support\Logger;

/** Resolves the native main query while preserving the requested category identity. */
final class ResolverArchive {

	/**
	 * Connects the category domain, shared taxonomy clause and logger.
	 *
	 * @param ResolverEngine         $resolver Category resolver.
	 * @param CatalogueCategoryQuery $categories Shared taxonomy clause.
	 * @param Logger                 $logger Diagnostics channel.
	 */
	public function __construct(
		private ResolverEngine $resolver,
		private CatalogueCategoryQuery $categories,
		private Logger $logger
	) {
	}

	/**
	 * Applies the resolver to a public-facing native category archive.
	 *
	 * @param \WP_Query $query WordPress query.
	 * @return void
	 */
	public function apply( \WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() || ! $query->is_tax( 'rj_category' ) ) {
			return;
		}

		$term = $query->get_queried_object();

		if ( ! $term instanceof \WP_Term || 'rj_category' !== $term->taxonomy || ! $this->resolver->is_resolver_term( $term->term_id ) ) {
			return;
		}

		// WP_Query reparses these URL selectors after pre_get_posts. The queried object stays the original archive term.
		$query->set( 'rj_category', '' );
		$query->set( 'taxonomy', '' );
		$query->set( 'term', '' );
		$query->set( 'rj_resolver_archive', true );
		$query->set( 'post_type', ProductRepository::TYPE );
		$query->set( 'post_status', 'publish' );
		$query->set( 'has_password', false );

		if ( ! $query->get( 'orderby' ) ) {
			$query->set( 'orderby', ProductGridQuery::NEWEST_FIRST );
		}

		$meta = $query->get( 'meta_query' );
		$query->set(
			'meta_query',
			array(
				'relation'  => 'AND',
				'rj_prior'  => is_array( $meta ) ? $meta : array(),
				'rj_public' => ProductModule::service()->public_visibility_clause(),
			)
		);

		$clause = $this->categories->clause( $term );

		if ( is_wp_error( $clause ) ) {
			$this->logger->warning(
				'Catalogue resolver archive has an invalid mapping.',
				array(
					'term_id'  => $term->term_id,
					'problems' => $clause->get_error_data(),
				)
			);
			$query->set( 'post__in', array( 0 ) );
			return;
		}

		$filters = $query->get( 'tax_query' );
		$query->set(
			'tax_query',
			is_array( $filters ) && array() !== $filters ? array(
				'relation' => 'AND',
				$filters,
				$clause,
			) : array( $clause )
		);
	}

	/**
	 * Serves a 404 for invalid or empty resolver archives, including pagination.
	 *
	 * @param bool      $handled Whether another handler already set a response.
	 * @param \WP_Query $query The main WordPress query.
	 * @return bool
	 */
	public function handle_missing( bool $handled, \WP_Query $query ): bool {
		if ( $handled || true !== $query->get( 'rj_resolver_archive' ) || ! empty( $query->posts ) ) {
			return $handled;
		}

		$query->set_404();
		status_header( 404 );
		nocache_headers();
		return true;
	}
}
