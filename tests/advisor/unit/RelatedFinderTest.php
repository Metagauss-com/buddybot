<?php
namespace BuddyBot\Advisor\Tests\Unit;

use BuddyBot\Advisor\Pipeline\Candidate;
use BuddyBot\Advisor\Pipeline\Related_Finder;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * @covers-req PIP-063
 * @covers-req PIP-064
 * @covers-req TST-018
 */
class RelatedFinderTest extends TestCase {

	public static function corpus() {
		$raw = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/pipeline/related/corpus.json' ), true );
		return $raw;
	}

	private function finder( $docs = null ) {
		$f = new Related_Finder();
		$f->set_docs( 'en', null === $docs ? self::corpus()['docs'] : $docs );
		return $f;
	}

	private function cand( $q, $post = 0, $kind = 'new_post' ) {
		return Candidate::make( array( 'candidate_id' => 'c1-1', 'kind' => $kind, 'post_id' => $post, 'primary_query' => $q ) );
	}

	public function test_fixed_corpus_exact_order() {
		$fx = self::corpus();
		foreach ( $fx['expected'] as $case ) {
			$got = array_column( $this->finder()->top( $this->cand( $case['query'], $case['post_id'], $case['kind'] ), 8 ), 'post_id' );
			$this->assertSame( $case['neighbours'], $got, $case['query'] );
		}
	}

	public function test_own_post_excluded_and_stable() {
		$a = $this->finder()->top( $this->cand( 'widget sizes', 1, 'edit' ) );
		$this->assertNotContains( 1, array_column( $a, 'post_id' ) );
		$this->assertSame( $a, $this->finder()->top( $this->cand( 'widget sizes', 1, 'edit' ) ) );
		foreach ( $a as $row ) {
			$this->assertGreaterThan( 0, $row['bm25'] );
			$this->assertLessThanOrEqual( 1.0, $row['bm25_normalised'] );
			$this->assertNotEmpty( $row['shared_terms'] );
			$this->assertArrayHasKey( 'search_intent', $row );
		}
	}

	public function test_field_weights_change_order() {
		$docs = array(
			array( 'post_id' => 1, 'title' => 'garden hose', 'summary' => 'kettle' ),
			array( 'post_id' => 2, 'title' => 'kettle', 'summary' => 'garden hose' ),
			array( 'post_id' => 3, 'title' => 'other', 'summary' => 'other' ),
		);
		$this->assertSame( 1, $this->finder( $docs )->top( $this->cand( 'garden hose' ) )[0]['post_id'] );
		$GLOBALS['bbai_test_filter_returns']['bbai_related_field_weights'] = function () {
			return array( 'title' => 0.1, 'summary' => 5 );
		};
		try {
			$this->assertSame( 2, $this->finder( $docs )->top( $this->cand( 'garden hose' ) )[0]['post_id'] );
		} finally {
			unset( $GLOBALS['bbai_test_filter_returns']['bbai_related_field_weights'] );
		}
	}

	public function test_params_clamped() {
		$p = Related_Finder::params();
		$this->assertSame( 1.2, $p['k1'] );
		$this->assertSame( 0.75, $p['b'] );
		$this->assertSame( 0.5, Related_Finder::normalise( 1.0, 2.0 ) );
		$this->assertSame( 0.0, Related_Finder::normalise( 1.0, 0.0 ) );
	}

	public function test_large_corpus_prefilter_path() {
		$docs = array();
		for ( $i = 1; $i <= 2100; $i++ ) {
			$docs[] = array( 'post_id' => $i, 'title' => 'post ' . $i, 'keywords' => 0 === $i % 7 ? 'solar panel' : 'garden tool' );
		}
		$f   = $this->finder( $docs );
		$m0  = memory_get_usage();
		$top = $f->top( $this->cand( 'solar panel' ), 8 );
		$this->assertCount( 8, $top );
		foreach ( $top as $row ) {
			$this->assertSame( 0, $row['post_id'] % 7 );
		}
		$this->assertLessThan( 64 * 1024 * 1024, memory_get_usage() - $m0 + 1 );
	}
}
