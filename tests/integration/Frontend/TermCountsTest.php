<?php
/**
 * Tests the scheduled category count projection through native WordPress writes.
 *
 * @package Rameshwari
 */

namespace Rameshwari\Tests\Integration\Frontend;

use Rameshwari\Core\Category\CategoryRepository;
use Rameshwari\Core\Cron\TermCounts;
use Rameshwari\Core\Cron\TermCountsModule;
use Rameshwari\Core\Product\ProductData;
use Rameshwari\Core\Product\ProductModule;
use WP_UnitTestCase;

/** Exercises the registered cron job and its Category Grid consumer. */
final class TermCountsTest extends WP_UnitTestCase {

	/**
	 * Restores production registries after other integration tests.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise production registries.
	}

	/**
	 * Counts public products exactly once, including in facet and union archives.
	 *
	 * @return void
	 */
	public function test_facet_union_and_editorial_counts_follow_product_writes(): void {
		$repo   = new CategoryRepository();
		$root   = $this->term( 'jewellery' );
		$left   = $this->term( 'left', $root );
		$right  = $this->term( 'right', $root );
		$quiet  = $this->term( 'unaffected', $root );
		$metals = $this->term( 'metals' );
		$facet  = $this->term( 'gold', $metals );
		$for    = $this->term( 'for' );
		$union  = $this->term( 'range', $for );
		$gold   = $this->term( 'gold', 0, 'rj_metal' );
		$silver = $this->term( 'silver', 0, 'rj_metal' );
		$purity = $this->term( 'test-purity', 0, 'rj_purity' );

		update_term_meta(
			$facet,
			'_rj_resolver',
			array(
				'tax'  => 'rj_metal',
				'slug' => 'gold',
			)
		);
		update_term_meta(
			$union,
			'_rj_resolver',
			array(
				'paths' => array( $repo->path_of( $left ), $repo->path_of( $right ) ),
				'terms' => array( $left, $right ),
			)
		);
		$main = $this->product( 'COUNT-NATH', $gold, $purity, array( $left, $right ) );
		$this->product( 'COUNT-HIDDEN', $gold, $purity, array( $left ), 'publish', 'hidden' );
		$this->product( 'COUNT-ARCHIVED', $gold, $purity, array( $right ), 'publish', 'archived' );
		$this->product( 'COUNT-DRAFT', $gold, $purity, array( $right ), 'draft' );
		$protected = $this->product( 'COUNT-PROTECTED', $gold, $purity, array( $left ) );
		wp_update_post(
			array(
				'ID'            => $protected,
				'post_password' => 'fixture',
			)
		);

		$terms = array( $root, $left, $right, $facet, $union, $metals, $for );
		$this->assertStringContainsString( 'No categories found.', do_shortcode( '[rj_categories parent="metals" hide_empty="1"]' ) );
		$this->refresh();
		$this->assertSame( array_fill( 0, 7, 1 ), $this->counts( $terms ) );
		$this->assertStringContainsString( '1 product', do_shortcode( '[rj_categories parent="metals" hide_empty="1" show_count="1"]' ) );

		// This intentionally stale fixture proves healthy unrelated branches are not recalculated.
		update_term_meta( $quiet, TermCounts::COUNT_META, 8 );
		wp_set_object_terms( $main, array( $right ), 'rj_category' );
		wp_set_object_terms( $main, array( $silver ), 'rj_metal' );
		$this->refresh();
		$this->assertSame( array( 1, 0, 1, 0, 1, 0, 1, 8 ), $this->counts( array_merge( $terms, array( $quiet ) ) ) );

		update_post_meta( $main, '_rj_visibility', 'hidden' );
		$this->refresh();
		$this->assertSame( array_fill( 0, 7, 0 ), $this->counts( $terms ) );
		$this->assertStringContainsString( 'No categories found.', do_shortcode( '[rj_categories parent="metals" hide_empty="1"]' ) );
	}

	/**
	 * Native status changes update the counts without erasing data on write failure.
	 *
	 * @return void
	 */
	public function test_trash_and_restore_refresh_and_failed_count_write_retries(): void {
		$root    = $this->term( 'count-root' );
		$leaf    = $this->term( 'count-leaf', $root );
		$metal   = $this->term( 'gold', 0, 'rj_metal' );
		$purity  = $this->term( 'purity', 0, 'rj_purity' );
		$product = $this->product( 'COUNT-TRASH', $metal, $purity, array( $leaf ) );
		$this->refresh();
		$this->assertSame( array( 1, 1 ), $this->counts( array( $root, $leaf ) ) );

		wp_trash_post( $product );
		$fail_write = static function ( mixed $check, int $term_id, string $key ) use ( $leaf ): mixed {
			return $leaf === $term_id && TermCounts::COUNT_META === $key ? false : $check;
		};
		add_filter( 'update_term_metadata', $fail_write, 10, 3 );
		try {
			do_action( TermCountsModule::HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Execute the registered rj cron hook.
			$this->assertSame( array( 0, 1 ), $this->counts( array( $root, $leaf ) ) );
			$this->assertTrue( metadata_exists( 'term', $leaf, TermCounts::DIRTY_META ) );
		} finally {
			remove_filter( 'update_term_metadata', $fail_write, 10 );
		}

		$this->refresh();
		$this->assertSame( array( 0, 0 ), $this->counts( array( $root, $leaf ) ) );
		wp_untrash_post( $product );
		wp_publish_post( $product );
		$this->refresh();
		$this->assertSame( array( 1, 1 ), $this->counts( array( $root, $leaf ) ) );

		wp_delete_post( $product, true );
		$this->refresh();
		$this->assertSame( array( 0, 0 ), $this->counts( array( $root, $leaf ) ) );
	}

	/**
	 * A large initial projection is resumed through the native cron hook.
	 *
	 * @return void
	 */
	public function test_initial_projection_is_batched_and_the_worker_resumes(): void {
		$sample = array();
		for ( $i = 0; $i < TermCounts::BATCH_SIZE + 2; ++$i ) {
			$sample[] = $this->term( 'queue-' . $i );
		}

		TermCountsModule::ensure_scheduled();
		$this->assertSame( 'hourly', wp_get_schedule( TermCountsModule::HOOK ) );
		do_action( TermCountsModule::HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Execute the registered rj cron hook.
		$this->assertLessThan( count( $sample ), count( $this->counts( $sample ) ) );
		$this->assertIsInt( wp_next_scheduled( TermCountsModule::CONTINUE_HOOK ) );

		$this->refresh();
		$this->assertSame( array_fill( 0, count( $sample ), 0 ), $this->counts( $sample ) );
		TermCountsModule::unschedule();
		$this->assertFalse( wp_next_scheduled( TermCountsModule::HOOK ) );
		$this->assertFalse( wp_next_scheduled( TermCountsModule::CONTINUE_HOOK ) );
	}

	/**
	 * Repeated cron invocations also settle deferred navigation roots.
	 *
	 * @return void
	 */
	private function refresh(): void {
		for ( $i = 0; $i < 3; ++$i ) {
			do_action( TermCountsModule::CONTINUE_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Execute the registered rj continuation hook.
		}
	}

	/**
	 * Returns stored counts from the specified terms, excluding pending fields.
	 *
	 * @param array<int,int> $ids Terms to inspect.
	 * @return array<int,int>
	 */
	private function counts( array $ids ): array {
		$counts = array();
		foreach ( $ids as $id ) {
			if ( metadata_exists( 'term', $id, TermCounts::COUNT_META ) ) {
				$counts[] = (int) get_term_meta( $id, TermCounts::COUNT_META, true );
			}
		}
		return $counts;
	}

	/**
	 * Creates an editorial or facet term.
	 *
	 * @param string $slug      Slug.
	 * @param int    $parent_id Parent term.
	 * @param string $taxonomy  Taxonomy.
	 * @return int
	 */
	private function term( string $slug, int $parent_id = 0, string $taxonomy = 'rj_category' ): int {
		return self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'slug'     => $slug,
				'parent'   => $parent_id,
			)
		);
	}

	/**
	 * Saves a valid product through the production service.
	 *
	 * @param string         $code       Product code.
	 * @param int            $metal      Metal term.
	 * @param int            $purity     Purity term.
	 * @param array<int,int> $categories Editorial categories.
	 * @param string         $status     Product status.
	 * @param string         $visibility Catalogue visibility.
	 * @return int
	 */
	private function product( string $code, int $metal, int $purity, array $categories, string $status = 'publish', string $visibility = 'public' ): int {
		$id = ProductModule::service()->save(
			ProductData::from_array(
				array(
					'code'       => $code,
					'name_en'    => $code,
					'name_hi'    => 'नथ',
					'metal'      => array( $metal ),
					'purity'     => array( $purity ),
					'categories' => $categories,
					'status'     => $status,
					'visibility' => $visibility,
				)
			)
		);
		$this->assertIsInt( $id );
		return $id;
	}
}
