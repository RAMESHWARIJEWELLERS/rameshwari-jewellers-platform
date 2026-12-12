<?php
/**
 * Shared indexed category restrictions for the public catalogue.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Category\ResolverDefinition;
use Rameshwari\Core\Category\ResolverEngine;

/** Translates the category domain result into a WordPress taxonomy clause. */
final class CatalogueCategoryQuery {

	/**
	 * Uses the established Stage 5 resolver.
	 *
	 * @param ResolverEngine $resolver Category resolver.
	 */
	public function __construct( private ResolverEngine $resolver ) {
	}

	/**
	 * Selects a normal editorial subtree, a facet or an exact union of leaves.
	 *
	 * @param \WP_Term $term Product category.
	 * @return array{taxonomy:string,field:string,terms:array<int,int>,include_children:bool}|\WP_Error
	 */
	public function clause( \WP_Term $term ): array|\WP_Error {
		if ( ! $this->resolver->is_resolver_term( $term->term_id ) ) {
			return array(
				'taxonomy'         => 'rj_category',
				'field'            => 'term_id',
				'terms'            => array( $term->term_id ),
				'include_children' => true,
			);
		}

		$resolved = $this->resolver->resolve( $term->term_id );

		if ( ! $resolved->ok() ) {
			return new \WP_Error( 'rj_resolver_invalid', 'Category mapping could not be resolved.', $resolved->problems() );
		}

		$is_facet = ResolverDefinition::FACET === $resolved->kind();
		$facet    = $resolved->facet_term();
		$terms    = $is_facet && null !== $facet ? array( $facet ) : $resolved->categories();

		return array(
			'taxonomy'         => $is_facet ? $resolved->facet_taxonomy() : 'rj_category',
			'field'            => 'term_id',
			'terms'            => $terms,
			'include_children' => false,
		);
	}
}
