<?php
namespace BuddyBot\Advisor\Tests\Doubles;

use BuddyBot\Advisor\Pipeline\Block_Index;
use BuddyBot\Advisor\Pipeline\Discard_Matcher;
use BuddyBot\Advisor\Pipeline\Generation_Inputs;
use BuddyBot\Advisor\Pipeline\Stages\Finalize_Stage;
use BuddyBot\Advisor\Pipeline\Voice_Profile;
use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Storage\Repository\RunRepository;
use BuddyBot\Advisor\Storage\Repository\SuggestionRepository;

/**
 * Apply fixtures (dev only, WP-15a; reused by 15b). Suggestion rows are captured from the real
 * WP-14 Finalize_Stage::row() and stored with the plain SuggestionRepository::insert() it uses.
 */
class ApplyKit {

	public static $seq = 0;

	/**
	 * Post bodies of tests/advisor/fixtures/apply/posts.php.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function body( $key ) {
		$all = require dirname( __DIR__ ) . '/fixtures/apply/posts.php';
		return $all[ $key ];
	}

	/**
	 * Creates a published fixture post.
	 *
	 * @param string $key  Body key.
	 * @param array  $args Post args.
	 * @return int
	 */
	public static function post( $key, array $args = array() ) {
		$id = PipelineKit::post( self::body( $key ), $args );
		if ( 'builder' === $key ) {
			update_post_meta( $id, '_elementor_edit_mode', 'builder' );
		}
		Block_Index::reset();
		return $id;
	}

	/**
	 * Leaf of a post by path.
	 *
	 * @param int    $post_id Post.
	 * @param string $path    Path.
	 * @return array|null
	 */
	public static function leaf( $post_id, $path ) {
		foreach ( Block_Index::build( get_post( $post_id ) ) as $leaf ) {
			if ( $path === $leaf['path'] ) {
				return $leaf;
			}
		}
		return null;
	}

	/**
	 * A normalised op (Edit_Validator::normalise shape).
	 *
	 * @param string     $kind Op.
	 * @param array|null $leaf Target leaf (null = top of post / meta).
	 * @param string     $html New HTML.
	 * @param array      $over Overrides.
	 * @return array
	 */
	public static function op( $kind, $leaf = null, $html = '', array $over = array() ) {
		return $over + array(
			'op'            => $kind,
			'block_index'   => null === $leaf ? -1 : 0,
			'path'          => null === $leaf ? '' : $leaf['path'],
			'hash'          => null === $leaf ? '' : $leaf['hash'],
			'block_name'    => null === $leaf ? '' : $leaf['name'],
			'new_html'      => $html,
			'markup'        => '',
			'meta_field'    => 'none',
			'new_value'     => '',
			'op_reason'     => 'Clearer wording for readers.',
			'evidence_refs' => array( 'E1' ),
		);
	}

	/**
	 * Model reasoning as WP-14 receives it.
	 *
	 * @return array
	 */
	public static function model_reasoning() {
		return array(
			'why_this_post'    => 'The post ranks on page two for widget care [E1].',
			'what_changes'     => 'The intro answers the question first.',
			'expected_benefit' => 'Readers may find the answer sooner.',
			'evidence_refs'    => array( 'E1' ),
			'risks'            => '',
		);
	}

	/**
	 * Finalize_Stage with real repositories.
	 *
	 * @return Finalize_Stage
	 */
	public static function finalize() {
		$digests = new DigestRepository();
		return new Finalize_Stage( new JobRepository(), new SuggestionRepository(), new Discard_Matcher( new DiscardRepository() ), new Generation_Inputs( new RunRepository(), $digests, new Voice_Profile( $digests ) ) );
	}

	/**
	 * Captured WP-14 row (array) for an edit of a post.
	 *
	 * @param int   $post_id Post.
	 * @param array $ops     Normalised ops.
	 * @param array $opt     needs (needs_user_input list), action, query, title, run_id.
	 * @return array|string Row or Finalize_Stage drop reason.
	 */
	public static function wp14_row( $post_id, array $ops, array $opt = array() ) {
		++self::$seq;
		$item  = array(
			'candidate_id'   => 'c' . self::$seq . '-' . $post_id,
			'action'         => $opt['action'] ?? 'edit',
			'target_post_id' => $post_id,
			'primary_query'  => $opt['query'] ?? 'widget care ' . self::$seq,
			'working_title'  => $opt['title'] ?? 'Widget care refresh ' . self::$seq,
			'change_kind'    => 'rewrite_intro',
			'expected_impact' => 'medium',
		);
		$c     = array(
			'item'     => $item,
			'evidence' => array(
				array(
					'key'  => 'E1',
					'text' => 'Position 11.4 for "widget care" with 2,300 impressions.',
				),
			),
			'stats'    => array(),
		);
		$draft = array(
			'output_json' => array(
				'mode'   => 'full',
				'result' => array(
					'ops'              => $ops,
					'reasoning'        => $opt['reasoning'] ?? self::model_reasoning(),
					'needs_user_input' => $opt['needs'] ?? array(),
					'claims_to_verify' => array(),
					'change_summary'   => 'Intro rewrite.',
				),
			),
			'provider'    => 'fake',
			'model'       => 'fake-model',
		);
		$verify = array(
			'output_json' => array(
				'checks'  => array(),
				'verdict' => array( 'verdict' => 'pass' ),
				'route'   => array(
					'reason' => '',
					'flags'  => array(),
				),
			),
		);
		return self::finalize()->row( (int) ( $opt['run_id'] ?? 1 ), $c, 'edit', $draft, $verify, 1 );
	}

	/**
	 * Inserts a captured row as WP-14 does and returns its id.
	 *
	 * @param int   $post_id Post.
	 * @param array $ops     Ops.
	 * @param array $opt     Options (see wp14_row) plus `over` column overrides.
	 * @return int
	 */
	public static function insert( $post_id, array $ops, array $opt = array() ) {
		$row = self::wp14_row( $post_id, $ops, $opt );
		if ( ! is_array( $row ) ) {
			throw new \RuntimeException( 'Finalize_Stage dropped the row: ' . $row );
		}
		return ( new SuggestionRepository() )->insert( ( $opt['over'] ?? array() ) + $row );
	}

	/**
	 * A plain row of another type (manual task, new post) as WP-14 would store it.
	 *
	 * @param string $type Type.
	 * @param array  $over Overrides.
	 * @return int
	 */
	public static function plain( $type, array $over = array() ) {
		++self::$seq;
		$note = array(
			'why_this_post'    => 'Search data shows interest in widget storage.',
			'what_changes'     => 'A new guide on storing widgets.',
			'expected_benefit' => 'May answer a common question.',
			'evidence'         => array(
				array(
					'key'  => 'E1',
					'text' => 'Query "widget storage" with 900 impressions.',
				),
			),
			'risks'            => '',
		);
		return ( new SuggestionRepository() )->insert(
			$over + array(
				'run_id'        => 1,
				'plan_item_key' => 'p' . self::$seq,
				'post_id'       => 0,
				'type'          => $type,
				'status'        => 'proposed',
				'title'         => 'Widget storage guide ' . self::$seq,
				'reasoning'     => (string) wp_json_encode( $note ),
				'evidence'      => $note['evidence'],
				'payload'       => 'new_post' === $type ? array( 'post' => array( 'title' => 'Widget storage guide' ) ) : array( 'task' => 'Replace the hero image by hand.' ),
				'fp_exact'      => sha1( 'plain' . self::$seq ),
				'fp_topic'      => sha1( 'topic' . self::$seq ),
				'simhash'       => '0123456789abcdef',
			)
		);
	}
}
