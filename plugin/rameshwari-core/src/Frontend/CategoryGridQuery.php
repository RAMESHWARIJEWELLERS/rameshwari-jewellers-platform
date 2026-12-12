<?php
/**
 * Category selection for public frontend adapters.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Core\Frontend;

use Rameshwari\Core\Category\CategoryPath;
use Rameshwari\Core\Category\CategoryRepository;
use Rameshwari\Core\Category\MenuTree;
use Rameshwari\Core\Category\TreeNode;

/** Selects a bounded set of cards from the existing Stage 5 visible tree. */
final class CategoryGridQuery {

	public const MAX_ITEMS = 12;

	public const MAX_DEPTH = 6;

	/**
	 * Uses the canonical category repository.
	 *
	 * @param CategoryRepository $repository Category and metadata reader.
	 */
	public function __construct( private CategoryRepository $repository ) {
	}

	/**
	 * Selects categories in editorial order from a visible branch.
	 *
	 * @param string $parent_selector Parent term ID or full path. Empty starts at the roots.
	 * @param int    $depth      Number of levels to display.
	 * @param int    $count      Maximum cards to display.
	 * @param bool   $featured   Require the stored featured flag.
	 * @param bool   $hide_empty Require a positive stored product count.
	 * @return list<TreeNode>
	 */
	public function select( string $parent_selector, int $depth, int $count, bool $featured, bool $hide_empty ): array {
		$tree  = MenuTree::build( $this->repository, true );
		$nodes = $tree->roots();

		if ( '' !== $parent_selector ) {
			$parent_id = $this->parent_id( $parent_selector );

			if ( null === $parent_id ) {
				return array();
			}

			$nodes = array();

			foreach ( $tree->flatten() as $node ) {
				if ( $parent_id === $node->term_id() ) {
					$nodes = $node->children();
					break;
				}
			}
		}

		$cards = array();
		$this->collect(
			$nodes,
			max( 1, min( self::MAX_DEPTH, $depth ) ),
			max( 1, min( self::MAX_ITEMS, $count ) ),
			$featured,
			$hide_empty,
			$cards
		);

		return $cards;
	}

	/**
	 * Reads the scheduled count, with null meaning it has not been produced yet.
	 *
	 * @param int $id Category term ID.
	 * @return int|null
	 */
	public function stored_count( int $id ): ?int {
		return metadata_exists( 'term', $id, '_rj_count_deep' )
			? (int) $this->repository->get_meta( $id, '_rj_count_deep' )
			: null;
	}

	/**
	 * Resolves a parent ID or an unambiguous editorial path.
	 *
	 * @param string $parent_selector Parent selector.
	 * @return int|null
	 */
	private function parent_id( string $parent_selector ): ?int {
		$id = filter_var( $parent_selector, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );

		if ( is_int( $id ) ) {
			return $id;
		}

		try {
			return $this->repository->find( CategoryPath::from_string( $parent_selector ) );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * Walks selected levels in display order and stops at the card limit.
	 *
	 * @param array<int,TreeNode> $nodes Current level.
	 * @param int                 $depth Remaining levels.
	 * @param int                 $limit Card limit.
	 * @param bool                $featured Require a featured category.
	 * @param bool                $hide_empty Require a positive stored count.
	 * @param array<int,TreeNode> $cards Selected cards.
	 * @phpstan-param list<TreeNode> $cards
	 * @return void
	 */
	private function collect( array $nodes, int $depth, int $limit, bool $featured, bool $hide_empty, array &$cards ): void {
		foreach ( $nodes as $node ) {
			if ( count( $cards ) >= $limit ) {
				return;
			}

			$id = $node->term_id();

			if ( ( ! $featured || (bool) $this->repository->get_meta( $id, '_rj_featured' ) )
				&& ( ! $hide_empty || ( $this->stored_count( $id ) ?? 0 ) > 0 ) ) {
				$cards[] = $node;
			}

			if ( $depth > 1 ) {
				$this->collect( $node->children(), $depth - 1, $limit, $featured, $hide_empty, $cards );
			}
		}
	}
}
