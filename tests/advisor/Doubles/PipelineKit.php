<?php
namespace BuddyBot\Advisor\Tests\Doubles;

/**
 * Pipeline fixtures (dev only): synthetic post bodies, valid model outputs, post factory.
 * Synthetic text and https://example.test/ URLs only.
 */
class PipelineKit {

	/**
	 * Deterministic filler words.
	 *
	 * @param int    $n    Words.
	 * @param string $seed Word set.
	 * @return string
	 */
	public static function words( $n, $seed = 'widget' ) {
		$base = array( $seed, 'care', 'means', 'checking', 'the', 'parts', 'every', 'week', 'and', 'cleaning', 'them', 'gently', 'with', 'a', 'soft', 'cloth.' );
		$out  = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$out[] = $base[ $i % count( $base ) ];
		}
		return implode( ' ', $out );
	}

	public static function digest( array $over = array() ) {
		return array_merge(
			array(
				'topic'                 => 'Widget care',
				'primary_keyword'       => 'widget care',
				'secondary_keywords'    => array( 'clean widget', 'widget parts' ),
				'search_intent'         => 'informational',
				'content_type'          => 'how_to',
				'summary'               => 'The post explains how to keep a widget clean and working.',
				'entities'              => array(),
				'time_sensitive_claims' => array(),
				'tone_notes'            => 'Plain and direct.',
				'quality_flags'         => array( 'none' ),
				'sensitive_topic'       => 'none',
				'language'              => 'en',
				'injection_suspected'   => false,
			),
			$over
		);
	}

	public static function voice( array $over = array() ) {
		return array_merge(
			array(
				'summary'             => 'Short sentences, direct address with you.',
				'person'              => 'second',
				'formality'           => 'conversational',
				'humour'              => 'none',
				'audience'            => 'Widget owners.',
				'do_rules'            => array( 'Use short sentences.', 'Address the reader as you.', 'Give one step per sentence.' ),
				'dont_rules'          => array( 'No exclamation marks.', 'No jargon.', 'No long lists.' ),
				'preferred_terms'     => array(
					array(
						'term' => 'widget',
						'note' => 'Always lower case.',
					),
				),
				'avoid_phrases'       => array( 'In Today\'s World', 'in today\'s world' ),
				'structure_habits'    => array( 'Opens with the problem.' ),
				'opening_style'       => 'States the problem.',
				'closing_style'       => 'Ends with one tip.',
				'injection_suspected' => false,
			),
			$over
		);
	}

	public static function block_post() {
		return "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Why care matters</h2>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>" . self::words( 40 ) . "</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Check parts</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->";
	}

	public static function group_post() {
		return "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>Inside the group.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\"><!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Column heading</h3>\n<!-- /wp:heading --></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns --></div>\n<!-- /wp:group -->";
	}

	public static function hostile_blocks_post() {
		return "<!-- wp:paragraph -->\n<p>Safe intro text.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:shortcode -->\n[gallery ids=\"1,2\"]\n<!-- /wp:shortcode -->\n\n<!-- wp:shortcode -->\n[dpwap_private_spy]\n<!-- /wp:shortcode -->\n\n<!-- wp:embed {\"url\":\"https://www.youtube.com/watch?v=abc\",\"type\":\"video\",\"providerNameSlug\":\"youtube\"} -->\n<figure class=\"wp-block-embed\"><div class=\"wp-block-embed__wrapper\">\nhttps://www.youtube.com/watch?v=abc\n</div></figure>\n<!-- /wp:embed -->\n\n<!-- wp:latest-posts /-->\n\n<!-- wp:html -->\n<div>Raw html</div>\n<!-- /wp:html -->\n\n<!-- wp:block {\"ref\":12} /-->\n\n<!-- wp:acme/widget -->\n<div>Third party</div>\n<!-- /wp:acme/widget -->";
	}

	public static function table_post( $rows ) {
		$tr = str_repeat( '<tr><td>a</td><td>b</td></tr>', $rows );
		return "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tbody>" . $tr . "</tbody></table></figure>\n<!-- /wp:table -->";
	}

	public static function classic_post() {
		return "First classic paragraph with <a href=\"https://example.test/a/\">a link</a>.\n\n<h2>Classic heading</h2>\n\nSecond paragraph.<!--more-->\n\nThird paragraph [caption]x[/caption] here.";
	}

	public static function long_post() {
		$out = '';
		for ( $s = 1; $s <= 10; $s++ ) {
			$out .= "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Section number " . $s . "</h2>\n<!-- /wp:heading -->\n\n";
			$out .= "<!-- wp:paragraph -->\n<p>Start" . $s . ' ' . self::words( 399 ) . "</p>\n<!-- /wp:paragraph -->\n\n";
		}
		return $out;
	}

	/**
	 * Removes every post (real-table tests do not roll back after DDL).
	 */
	public static function wipe_posts() {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->posts}" );
		$wpdb->query( "DELETE FROM {$wpdb->postmeta}" );
		$wpdb->query( "DELETE FROM {$wpdb->term_relationships}" );
		wp_cache_flush();
	}

	/**
	 * Creates a published post.
	 *
	 * @param string $content Content.
	 * @param array  $args    Extra post args.
	 * @return int
	 */
	public static function post( $content, array $args = array() ) {
		return (int) wp_insert_post(
			array_merge(
				array(
					'post_title'   => 'Widget care guide',
					'post_content' => $content,
					'post_status'  => 'publish',
					'post_type'    => 'post',
				),
				$args
			)
		);
	}

	/**
	 * Voice sample post body: FIRSTPARA, 6 middle paragraphs (sentences of $len words), LASTPARA.
	 */
	public static function voice_body( $len = 12, $seed = 'widget' ) {
		$p   = function ( $text ) {
			return "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->\n\n";
		};
		$out = $p( 'FIRSTPARA opening words. ' . self::sentences( 60, $len, $seed ) );
		$out .= "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">A heading</h2>\n<!-- /wp:heading -->\n\n";
		for ( $i = 0; $i < 6; $i++ ) {
			$out .= $p( self::sentences( 70, $len, $seed ) );
		}
		$out .= "<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li><a href=\"https://example.test/x/\">LINKLIST</a></li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->\n\n";
		return $out . $p( 'LASTPARA closing words. ' . self::sentences( 60, $len, $seed ) );
	}

	/**
	 * About $n words in sentences of $len words.
	 */
	public static function sentences( $n, $len, $seed = 'widget' ) {
		$words = explode( ' ', str_replace( '.', '', self::words( $n, $seed ) ) );
		$out   = array();
		foreach ( array_chunk( $words, max( 1, $len ) ) as $chunk ) {
			$out[] = ucfirst( implode( ' ', $chunk ) ) . '.';
		}
		return implode( ' ', $out );
	}

	/**
	 * Aged published post with a fresh digest row (voice sample candidate).
	 */
	public static function voice_post( $len = 12, array $args = array(), $digests = null ) {
		$id = self::post(
			self::voice_body( $len ),
			array_merge(
				array(
					'post_date'     => '2026-06-01 10:00:00',
					'post_date_gmt' => '2026-06-01 10:00:00',
				),
				$args
			)
		);
		$p  = get_post( $id );
		( null === $digests ? new \BuddyBot\Advisor\Storage\Repository\DigestRepository() : $digests )->save(
			$id,
			array(
				'status'            => 'fresh',
				'content_hash'      => \BuddyBot\Advisor\Support\Hasher::content_hash( (string) $p->post_title, (string) $p->post_content ),
				'digest_version'    => '1.1',
				'digest_json'       => array( 'language' => 'en' ),
				'word_count'        => 560,
				'post_modified_gmt' => (string) $p->post_modified_gmt,
			)
		);
		return $id;
	}
}
