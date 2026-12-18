<?php
/**
 * Repeated headings and intro openings to avoid (SRS 06b 6, PIP-172; WP-14).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Storage\Repository\DigestRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Up to 15 heading strings and 8 intro openings (first 8 words) used more than twice across the
 * last 20 proposed new posts and the site's published posts (digest headings).
 */
final class Forbidden_Patterns {

	public const HEADINGS = 15;
	public const INTROS   = 8;
	public const POSTS    = 200;

	/**
	 * Patterns for the site.
	 *
	 * @param DigestRepository $digests Digests.
	 * @param array[]          $recent  Recent new-post payloads {headings[], intro}.
	 * @return array{headings:string[],intros:string[]}
	 */
	public static function for_site( DigestRepository $digests, array $recent ): array {
		$heads  = array();
		$intros = array();
		$ids    = array_column( $digests->usable_after( 0, self::POSTS ), 'post_id' );
		foreach ( $digests->corpus_rows( $ids ) as $row ) {
			$d = is_array( $row['digest_json'] ?? null ) ? $row['digest_json'] : array();
			foreach ( array_unique( array_map( array( self::class, 'norm' ), (array) ( $d['facts']['heading_list'] ?? array() ) ) ) as $h ) {
				$heads[ $h ] = (int) ( $heads[ $h ] ?? 0 ) + 1;
			}
			$intro = self::opening( (string) ( $d['facts']['intro'] ?? '' ) );
			if ( '' !== $intro ) {
				$intros[ $intro ] = (int) ( $intros[ $intro ] ?? 0 ) + 1;
			}
		}
		foreach ( array_slice( $recent, 0, 20 ) as $p ) {
			foreach ( array_unique( array_map( array( self::class, 'norm' ), (array) ( $p['headings'] ?? array() ) ) ) as $h ) {
				$heads[ $h ] = (int) ( $heads[ $h ] ?? 0 ) + 1;
			}
			$intro = self::opening( (string) ( $p['intro'] ?? '' ) );
			if ( '' !== $intro ) {
				$intros[ $intro ] = (int) ( $intros[ $intro ] ?? 0 ) + 1;
			}
		}
		return array(
			'headings' => self::top( $heads, self::HEADINGS ),
			'intros'   => self::top( $intros, self::INTROS ),
		);
	}

	/**
	 * Keys counted more than twice, most frequent first.
	 *
	 * @param array<string,int> $counts Counts.
	 * @param int               $max    Max.
	 * @return string[]
	 */
	private static function top( array $counts, int $max ): array {
		unset( $counts[''] );
		$counts = array_filter(
			$counts,
			static function ( $n ) {
				return $n > 2;
			}
		);
		arsort( $counts );
		return array_slice( array_map( 'strval', array_keys( $counts ) ), 0, $max );
	}

	/**
	 * First eight words, normalised.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function opening( string $text ): string {
		$w = preg_split( '/\s+/u', self::norm( $text ), -1, PREG_SPLIT_NO_EMPTY );
		return implode( ' ', array_slice( (array) $w, 0, 8 ) );
	}

	/**
	 * Normalised text.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function norm( string $s ): string {
		return trim( (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', '', (string) preg_replace( '/\s+/u', ' ', mb_strtolower( wp_strip_all_tags( $s ) ) ) ) );
	}
}
