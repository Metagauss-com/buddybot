<?php
/**
 * Stage item lists, input hashes and idempotent reuse (SRS 06 PIP-002, PIP-005).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Storage\Repository\JobRepository;
use BuddyBot\Advisor\Support\Hasher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hash: input_hash = sha256( stage | schema_version | prompt_version | canonical_json( inputs ) ); the
 * canonical JSON sorts object keys recursively (lists keep their order). Item pages come from the
 * stage page callables (Digest_Stage, Voice_Stage) and reach the runner through each handler's
 * next_items(), the WP-12 StageAdvancer seam (D-093).
 */
final class Job_Factory {

	/**
	 * Jobs.
	 *
	 * @var JobRepository
	 */
	private JobRepository $jobs;

	/**
	 * Page callables: stage => fn( array $run, int $offset, int $limit ): array{items, next}.
	 *
	 * @var array<string,callable>
	 */
	private array $pages = array();

	/**
	 * Constructor.
	 *
	 * @param JobRepository $jobs Jobs.
	 */
	public function __construct( JobRepository $jobs ) {
		$this->jobs = $jobs;
	}

	/**
	 * Registers the item page callable of a stage.
	 *
	 * @param string   $stage Stage.
	 * @param callable $page  Page callable.
	 * @return void
	 */
	public function register( string $stage, callable $page ): void {
		$this->pages[ $stage ] = $page;
	}

	/**
	 * Rows for enqueue_many() of a stage, one page.
	 *
	 * @param array  $run    Run row.
	 * @param string $stage  Stage.
	 * @param int    $offset Offset (digest: last post id seen).
	 * @param int    $limit  Page size.
	 * @return array{items:array[],next:int} next = 0 when no page follows.
	 */
	public function items( array $run, string $stage, int $offset, int $limit ): array {
		$only = isset( $run['scope_json']['stages'] ) && is_array( $run['scope_json']['stages'] ) ? $run['scope_json']['stages'] : null;
		if ( ! isset( $this->pages[ $stage ] ) || ! in_array( $stage, Orchestrator::stage_order( (string) ( $run['mode'] ?? '' ), is_array( $run['settings_json'] ?? null ) ? $run['settings_json'] : array() ), true ) || ( null !== $only && ! in_array( $stage, $only, true ) ) ) {
			return array(
				'items' => array(),
				'next'  => 0,
			);
		}
		$page = (array) call_user_func( $this->pages[ $stage ], $run, $offset, $limit );
		return array(
			'items' => isset( $page['items'] ) && is_array( $page['items'] ) ? $page['items'] : array(),
			'next'  => (int) ( $page['next'] ?? 0 ),
		);
	}

	/**
	 * A succeeded job of any run with the same input hash (zero-cost reuse).
	 *
	 * @param string $stage      Stage.
	 * @param string $input_hash Hash.
	 * @return array|null
	 */
	public function reuse( string $stage, string $input_hash ): ?array {
		return $this->jobs->find_succeeded_by_hash( $stage, $input_hash );
	}

	/**
	 * Input hash.
	 *
	 * @param string $stage  Job stage.
	 * @param array  $inputs Inputs.
	 * @return string
	 */
	public static function input_hash( string $stage, array $inputs ): string {
		$row = Stage_Registry::get( $stage );
		return Hasher::sha256( $stage . '|' . (int) ( $row['schema_version'] ?? 0 ) . '|' . (int) ( $row['prompt_version'] ?? 0 ) . '|' . self::canonical_json( $inputs ) );
	}

	/**
	 * Canonical JSON: object keys sorted recursively, unescaped unicode and slashes.
	 *
	 * @param array $a Value.
	 * @return string
	 */
	public static function canonical_json( array $a ): string {
		return (string) wp_json_encode( self::sort( $a ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Recursive key sort (lists keep order).
	 *
	 * @param mixed $v Value.
	 * @return mixed
	 */
	private static function sort( $v ) {
		if ( ! is_array( $v ) ) {
			return $v;
		}
		$list = array() === $v || array_keys( $v ) === range( 0, count( $v ) - 1 );
		foreach ( $v as $k => $item ) {
			$v[ $k ] = self::sort( $item );
		}
		if ( ! $list ) {
			ksort( $v, SORT_STRING );
		}
		return $v;
	}
}
