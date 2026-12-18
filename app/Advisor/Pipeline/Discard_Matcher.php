<?php
/**
 * Discard memory matching (SRS 03 DAT-066, DAT-067 places 1 and 2, DAT-069; WP-13b).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Signals\Signal;
use BuddyBot\Advisor\Storage\Repository\DiscardRepository;
use BuddyBot\Advisor\Support\Tokenizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exact / topic key matches, then token Jaccard and SimHash similarity, always inside one language.
 * Expired and restored discards never match (the repository reads active rows only).
 */
final class Discard_Matcher {

	public const SIMILARITY = 0.6;
	public const DISTANCE   = 3;

	/**
	 * Repository.
	 *
	 * @var DiscardRepository
	 */
	private DiscardRepository $repo;

	/**
	 * Active rows per type (memory, one run).
	 *
	 * @var array
	 */
	private array $memo = array();

	/**
	 * Constructor.
	 *
	 * @param DiscardRepository $repo Repository.
	 */
	public function __construct( DiscardRepository $repo ) {
		$this->repo = $repo;
	}

	/**
	 * The discard row blocking a fingerprint, or null.
	 *
	 * @param array  $fp      Fingerprinter::for_item() output.
	 * @param int    $post_id Target post (0 = new post).
	 * @param string $type    Suggestion type.
	 * @param string $lang    Language.
	 * @return array|null
	 */
	public function blocks( array $fp, int $post_id, string $type, string $lang ): ?array {
		$lang = Fingerprinter::lang( $lang );
		foreach ( $this->repo->find_matches( $post_id, $type, (string) ( $fp['fp_exact'] ?? '' ), (string) ( $fp['fp_topic'] ?? '' ) ) as $row ) {
			if ( self::same_lang( $row, $lang ) ) {
				return $row;
			}
		}
		$mine = Fingerprinter::unpack_tokens( (string) ( $fp['tokens'] ?? '' ) )['tokens'];
		$sim  = (float) apply_filters( 'bbai_discard_similarity_threshold', self::SIMILARITY );
		$dist = (int) apply_filters( 'bbai_discard_simhash_distance', self::DISTANCE );
		foreach ( $this->active( $type ) as $row ) {
			if ( ! self::same_lang( $row, $lang ) ) {
				continue;
			}
			$theirs = Fingerprinter::unpack_tokens( (string) ( $row['tokens'] ?? '' ) )['tokens'];
			if ( (int) $row['post_id'] === $post_id && $type === (string) $row['type'] && array() !== $mine && Tokenizer::jaccard( $mine, $theirs ) >= $sim ) {
				return $row;
			}
			if ( in_array( (string) $row['scope'], array( 'permanent', 'idea' ), true ) && '' !== (string) ( $fp['simhash'] ?? '' ) && str_repeat( '0', 16 ) !== (string) $fp['simhash'] && Fingerprinter::hamming( (string) $fp['simhash'], (string) $row['simhash'] ) <= $dist ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Callable for Signals\Engine::run() (place 1): provisional fingerprint by type, target and query.
	 *
	 * @param string $lang Language.
	 * @return callable
	 */
	public function for_signal( string $lang = '' ): callable {
		return function ( Signal $s ) use ( $lang ): bool {
			$item = self::item_for_signal( $s );
			$fp   = Fingerprinter::for_item( $item, $lang );
			return null !== $this->blocks( $fp, (int) $item['target_post_id'], $fp['type'], $lang );
		};
	}

	/**
	 * Provisional plan item for a signal.
	 *
	 * @param Signal $s Signal.
	 * @return array
	 */
	public static function item_for_signal( Signal $s ): array {
		$map  = array(
			'meta'     => 'meta_only',
			'edit'     => 'edit',
			'new_post' => 'new_post',
			'merge'    => 'merge',
		);
		$kind = Candidate::kind_for( $s->type );
		return array(
			'action'         => $map[ $kind ],
			'target_post_id' => 'new_post' === $kind ? 0 : $s->post_id,
			'primary_query'  => $s->query,
			'working_title'  => '',
			'change_kind'    => 'other',
		);
	}

	/**
	 * Active rows of a type plus permanent/idea rows (cached per run).
	 *
	 * @param string $type Type.
	 * @return array[]
	 */
	private function active( string $type ): array {
		if ( ! isset( $this->memo[ $type ] ) ) {
			$this->memo[ $type ] = $this->repo->active_for_type( $type );
		}
		return $this->memo[ $type ];
	}

	/**
	 * Language rule (DAT-069); rows without a language prefix match any language.
	 *
	 * @param array  $row  Discard row.
	 * @param string $lang Language.
	 * @return bool
	 */
	private static function same_lang( array $row, string $lang ): bool {
		$l = Fingerprinter::unpack_tokens( (string) ( $row['tokens'] ?? '' ) )['lang'];
		return '' === $l || Fingerprinter::lang( $l ) === $lang;
	}
}
