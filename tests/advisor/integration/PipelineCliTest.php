<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/PlanTestCase.php';

use BuddyBot\Advisor\Cli\Pipeline_Commands;

/**
 * WP-13b CLI bodies: read-only, no provider call, no stored candidates.
 *
 * @covers-req PIP-204
 */
class PipelineCliTest extends PlanTestCase {

	public function test_fingerprint_and_plan_and_candidates_bodies() {
		$fp = Pipeline_Commands::fingerprint_data(
			42,
			array(
				'type'  => 'edit',
				'query' => 'Widget Care',
			)
		);
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{40}$/', $fp['fp_exact'] );
		$this->assertSame( $fp, Pipeline_Commands::fingerprint_data( 42, array( 'type' => 'edit', 'query' => 'widget care' ) ) );

		$this->assertSame( 'not_found', Pipeline_Commands::plan_data( 987654 )['error'] );

		$this->seed_posts( 2 );
		$out = Pipeline_Commands::candidates_data( 0 );
		$this->assertIsArray( $out['candidates'] );
		$this->assertArrayHasKey( 'data_quality', $out['stats'] );
		$this->assertSame( array(), ( new \BuddyBot\Advisor\Storage\Repository\SuggestionRepository() )->open_post_ids() );
	}
}
