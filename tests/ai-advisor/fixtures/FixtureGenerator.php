<?php
namespace BuddyBot\Advisor\Tests\Fixtures;

/**
 * Deterministic synthetic site fixtures (TST-090, TST-091). Uses only mt_srand/mt_rand.
 */
final class FixtureGenerator {

	private const WORDS = array( 'lorem', 'ipsum', 'dolor', 'amet', 'consectetur', 'adipiscing', 'elit', 'sed', 'tempor', 'magna', 'aliqua', 'veniam', 'nostrud', 'ullamco', 'laboris', 'commodo', 'cillum', 'fugiat', 'nulla', 'pariatur' );

	private const CATEGORIES = array( 'news', 'guides', 'reviews', 'updates', 'notes' );

	public static function site( int $seed, int $posts ): array {
		mt_srand( $seed );
		$out = array(
			'seed'  => $seed,
			'posts' => array(),
		);
		for ( $i = 1; $i <= $posts; $i++ ) {
			$title  = self::words( mt_rand( 3, 7 ) );
			$body   = array();
			$n_para = mt_rand( 2, 5 );
			for ( $p = 0; $p < $n_para; $p++ ) {
				$body[] = ucfirst( self::words( mt_rand( 20, 50 ) ) ) . '.';
			}
			$cats = array();
			$n_c  = mt_rand( 1, 2 );
			for ( $c = 0; $c < $n_c; $c++ ) {
				$cats[ self::CATEGORIES[ mt_rand( 0, count( self::CATEGORIES ) - 1 ) ] ] = true;
			}
			$out['posts'][] = array(
				'id'         => $i,
				'title'      => ucfirst( $title ),
				'slug'       => str_replace( ' ', '-', $title ),
				'url'        => 'https://example.test/' . str_replace( ' ', '-', $title ) . '/',
				'body'       => implode( "\n\n", $body ),
				'date'       => sprintf( '2026-%02d-%02d', mt_rand( 1, 12 ), mt_rand( 1, 28 ) ),
				'categories' => array_keys( $cats ),
			);
		}
		return $out;
	}

	private static function words( int $count ): string {
		$w = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$w[] = self::WORDS[ mt_rand( 0, count( self::WORDS ) - 1 ) ];
		}
		return implode( ' ', $w );
	}
}
