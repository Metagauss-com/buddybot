<?php
/**
 * Evidence records and the number whitelist (SRS 06 6.1, PIP-066, PIP-072; A-13b-5).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Signals\Signal;
use BuddyBot\Advisor\Support\PiiFilter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds `{key, type, text, numbers[]}` from snapshot numbers only (never post body text).
 */
final class Evidence {

	public const PRECHECK_TYPE = 'existing_post';

	/**
	 * Rendered numbers of the record being built.
	 *
	 * @var array
	 */
	private static array $nums = array();

	/**
	 * Evidence record for a signal.
	 *
	 * @param Signal $s Signal.
	 * @param int    $n 1-based key number within the candidate.
	 * @return array{key: string, type: string, text: string, numbers: array}
	 */
	public static function from_signal( Signal $s, int $n ): array {
		self::$nums = array();
		$text       = self::text_for( $s );
		return array(
			'key'     => 'E' . max( 1, $n ),
			'type'    => $s->type,
			'text'    => $text,
			'numbers' => self::$nums,
		);
	}

	/**
	 * PIP-065 evidence line (no numbers).
	 *
	 * @param int $n Key number.
	 * @return array
	 */
	public static function precheck( int $n ): array {
		return array(
			'key'     => 'E' . max( 1, $n ),
			'type'    => self::PRECHECK_TYPE,
			'text'    => __( 'An existing post already covers this intent.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ),
			'numbers' => array(),
		);
	}

	/**
	 * Admin-facing text for a signal (translatable templates, i18n numbers).
	 *
	 * @param Signal $s Signal.
	 * @return string
	 */
	public static function text_for( Signal $s ): string {
		$m = $s->metrics;
		$q = self::query( $s->query );
		switch ( $s->type ) {
			case 'striking_distance':
				/* translators: 1: search query, 2: average position, 3: impressions, 4: click-through rate in percent. */
				return sprintf( __( 'Query "%1$s": position %2$s, %3$s impressions, %4$s%% CTR in the last 90 days.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $q, self::num( $m['position'] ?? 0, 1 ), self::num( $m['impressions'] ?? 0, 0 ), self::num( 100 * (float) ( $m['ctr'] ?? 0 ), 1 ) );
			case 'ctr_gap':
				/* translators: 1: search query, 2: click-through rate in percent, 3: expected click-through rate in percent, 4: average position, 5: impressions. */
				return sprintf( __( 'Query "%1$s": %2$s%% CTR where about %3$s%% is typical at position %4$s, %5$s impressions in the last 90 days.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $q, self::num( 100 * (float) ( $m['ctr'] ?? 0 ), 1 ), self::num( 100 * (float) ( $m['expected_ctr'] ?? 0 ), 1 ), self::num( $m['position'] ?? 0, 1 ), self::num( $m['impressions'] ?? 0, 0 ) );
			case 'zero_click':
				/* translators: 1: search query, 2: impressions, 3: average position. */
				return sprintf( __( 'Query "%1$s": %2$s impressions and no clicks at position %3$s in the last 90 days.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $q, self::num( $m['impressions'] ?? 0, 0 ), self::num( $m['position'] ?? 0, 1 ) );
			case 'new_query_cluster':
				/* translators: 1: number of related queries, 2: example search query, 3: impressions. */
				return sprintf( __( '%1$s related queries such as "%2$s" got %3$s impressions in the last 90 days, and no post matches them.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), self::num( $m['queries'] ?? 1, 0 ), $q, self::num( $m['impressions'] ?? 0, 0 ) );
			case 'search_gap':
				/* translators: 1: search term, 2: number of searches. */
				return sprintf( __( 'Visitors searched this site for "%1$s" %2$s times in the last 28 days without a good match.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $q, self::num( $m['searches'] ?? ( $m['impressions'] ?? 0 ), 0 ) );
			case 'orphan_thin':
				/* translators: 1: word count, 2: number of internal links pointing to the post. */
				return sprintf( __( 'This post has %1$s words and %2$s internal links pointing to it.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), self::num( $m['words'] ?? 0, 0 ), self::num( $m['inbound_links'] ?? 0, 0 ) );
			case 'content_decay':
				/* translators: 1: clicks in the last 28 days, 2: clicks in the 28 days before. */
				return sprintf( __( 'Clicks fell to %1$s in the last 28 days, from %2$s in the 28 days before.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), self::num( $m['clicks_w0'] ?? 0, 0 ), self::num( $m['clicks_w1'] ?? 0, 0 ) );
			case 'yoy':
				/* translators: 1: clicks in the last 28 days, 2: clicks in the same 28 days a year ago. */
				return sprintf( __( 'Clicks are %1$s in the last 28 days, down from %2$s in the same period a year ago.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), self::num( $m['clicks_w0'] ?? 0, 0 ), self::num( $m['clicks_wy'] ?? 0, 0 ) );
			case 'cannibalisation':
				/* translators: 1: search query, 2: number of posts, 3: impressions. */
				return sprintf( __( 'Query "%1$s": %2$s posts share it and it got %3$s impressions in the last 90 days.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $q, self::num( $m['posts'] ?? 2, 0 ), self::num( $m['impressions'] ?? 0, 0 ) );
			default:
				/* translators: 1: signal id, 2: impressions. */
				return sprintf( __( 'Signal %1$s: %2$s impressions in the last 90 days.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), $s->type, self::num( $m['impressions'] ?? 0, 0 ) );
		}
	}

	/**
	 * Structured numbers of a candidate for the review screens (WP-QA-d7b): impressions, position and
	 * CTR over the last 90 days as stored on the candidate; clicks = impressions x CTR, rounded.
	 * A value the candidate does not hold stays null; null when it holds none of them.
	 *
	 * @param array $candidate Candidate array (`metrics`).
	 * @return array{impressions:?int,clicks:?int,position:?float,ctr:?float}|null
	 */
	public static function metrics_of( array $candidate ): ?array {
		$m   = is_array( $candidate['metrics'] ?? null ) ? $candidate['metrics'] : array();
		$imp = isset( $m['impr_w90'] ) && is_numeric( $m['impr_w90'] ) ? (int) $m['impr_w90'] : null;
		$pos = isset( $m['position'] ) && is_numeric( $m['position'] ) ? round( (float) $m['position'], 1 ) : null;
		$ctr = isset( $m['ctr'] ) && is_numeric( $m['ctr'] ) ? round( (float) $m['ctr'], 6 ) : null;
		if ( null === $imp && null === $pos && null === $ctr ) {
			return null;
		}
		return array(
			'impressions' => $imp,
			'clicks'      => null !== $imp && null !== $ctr ? (int) round( $imp * $ctr ) : null,
			'position'    => $pos,
			'ctr'         => $ctr,
		);
	}

	/**
	 * Adds the optional structured extras to the FIRST stored evidence record: `metrics` (see
	 * metrics_of) and `primary_query`. Records keep key and text, so ReasoningSchema, the model
	 * inputs (Generation_Inputs::evidence_text) and old readers see no difference; old rows have none.
	 *
	 * @param array[] $records   Evidence records ({key, text}).
	 * @param array   $candidate Candidate array.
	 * @param array   $item      Plan item (primary_query).
	 * @return array[]
	 */
	public static function with_extras( array $records, array $candidate, array $item ): array {
		$records = array_values( $records );
		if ( array() === $records || ! is_array( $records[0] ) ) {
			return $records;
		}
		$q = trim( (string) ( $item['primary_query'] ?? ( $candidate['primary_query'] ?? '' ) ) );
		if ( '' !== $q ) {
			$records[0]['primary_query'] = mb_substr( $q, 0, 190 );
		}
		$metrics = self::metrics_of( $candidate );
		if ( null !== $metrics ) {
			$records[0]['metrics'] = $metrics;
		}
		return $records;
	}

	/**
	 * Reads the extras written by with_extras() from stored evidence; tolerates any older shape.
	 *
	 * @param mixed $evidence Stored evidence (list of records) or anything else.
	 * @return array{primary_query:?string,metrics:?array,trend:?array}
	 */
	public static function extras_of( $evidence ): array {
		$out = array(
			'primary_query' => null,
			'metrics'       => null,
			'trend'         => null,
		);
		if ( ! is_array( $evidence ) ) {
			return $out;
		}
		foreach ( $evidence as $rec ) {
			if ( ! is_array( $rec ) ) {
				continue;
			}
			if ( null === $out['primary_query'] && is_string( $rec['primary_query'] ?? null ) && '' !== $rec['primary_query'] ) {
				$out['primary_query'] = $rec['primary_query'];
			}
			if ( null === $out['metrics'] && is_array( $rec['metrics'] ?? null ) ) {
				$out['metrics'] = array(
					'impressions' => isset( $rec['metrics']['impressions'] ) && is_numeric( $rec['metrics']['impressions'] ) ? (int) $rec['metrics']['impressions'] : null,
					'clicks'      => isset( $rec['metrics']['clicks'] ) && is_numeric( $rec['metrics']['clicks'] ) ? (int) $rec['metrics']['clicks'] : null,
					'position'    => isset( $rec['metrics']['position'] ) && is_numeric( $rec['metrics']['position'] ) ? (float) $rec['metrics']['position'] : null,
					'ctr'         => isset( $rec['metrics']['ctr'] ) && is_numeric( $rec['metrics']['ctr'] ) ? (float) $rec['metrics']['ctr'] : null,
				);
			}
		}
		return $out;
	}

	/**
	 * Number whitelist for a candidate (PIP-066).
	 *
	 * @param Candidate $c        Candidate (unused beyond the evidence passed in the digest arg).
	 * @param array     $digest   Digest row of the target post (word_count) and `evidence` list.
	 * @return float[]
	 */
	public static function allowed_numbers( Candidate $c, array $digest ): array {
		unset( $c );
		$out = range( 0, 10 );
		foreach ( (array) ( $digest['evidence'] ?? array() ) as $e ) {
			foreach ( (array) ( $e['numbers'] ?? array() ) as $n ) {
				$out[] = (float) ( is_array( $n ) ? ( $n['value'] ?? 0 ) : $n );
			}
		}
		if ( isset( $digest['word_count'] ) ) {
			$out[] = (float) $digest['word_count'];
		}
		$out = array_map( 'floatval', $out );
		return array_values( array_unique( $out, SORT_REGULAR ) );
	}

	/**
	 * Numbers in free text that are not whitelisted (PIP-072). Evidence refs like [E2] are ignored.
	 *
	 * @param string     $text    Model text.
	 * @param float[]    $allowed Whitelist.
	 * @param array|null $seps    [thousands, decimal]; defaults to the site locale.
	 * @return string[] Offending tokens as written.
	 */
	public static function unknown_numbers( string $text, array $allowed, ?array $seps = null ): array {
		$text = (string) preg_replace( '/\[E\d+\]/', ' ', $text );
		$seps = null === $seps ? self::separators() : $seps;
		$bad  = array();
		if ( ! preg_match_all( '/\d+(?:[.,\x{00A0}\x{202F}\' ]\d+)*/u', $text, $m ) ) {
			return array();
		}
		foreach ( $m[0] as $tok ) {
			$v = self::parse_number( $tok, $seps );
			if ( null === $v ) {
				continue;
			}
			$ok = false;
			foreach ( $allowed as $a ) {
				if ( abs( (float) $a - $v ) < 0.0001 ) {
					$ok = true;
					break;
				}
			}
			if ( ! $ok ) {
				$bad[] = $tok;
			}
		}
		return array_values( array_unique( $bad ) );
	}

	/**
	 * Parses a number token with locale separators.
	 *
	 * @param string $tok  Token.
	 * @param array  $seps [thousands, decimal].
	 * @return float|null
	 */
	public static function parse_number( string $tok, array $seps ): ?float {
		$th  = (string) ( $seps[0] ?? ',' );
		$dec = (string) ( $seps[1] ?? '.' );
		$tok = str_replace( array( "\xC2\xA0", "\xE2\x80\xAF", ' ' ), $th, $tok );
		$tok = '' === $th ? $tok : str_replace( $th, '', $tok );
		$tok = str_replace( $dec, '.', $tok );
		return is_numeric( $tok ) ? (float) $tok : null;
	}

	/**
	 * Site locale separators [thousands, decimal].
	 *
	 * @return string[]
	 */
	public static function separators(): array {
		global $wp_locale;
		if ( isset( $wp_locale->number_format['thousands_sep'], $wp_locale->number_format['decimal_point'] ) ) {
			return array( (string) $wp_locale->number_format['thousands_sep'], (string) $wp_locale->number_format['decimal_point'] );
		}
		return array( ',', '.' );
	}

	/**
	 * Renders a number and records it.
	 *
	 * @param mixed $v        Value.
	 * @param int   $decimals Decimals.
	 * @return string
	 */
	private static function num( $v, int $decimals ): string {
		$f            = round( (float) $v, $decimals );
		$s            = function_exists( 'number_format_i18n' ) ? number_format_i18n( $f, $decimals ) : number_format( $f, $decimals );
		self::$nums[] = array(
			'text'  => $s,
			'value' => $f,
		);
		return $s;
	}

	/**
	 * Query text safe to show (PiiFilter re-check).
	 *
	 * @param string $q Query.
	 * @return string
	 */
	private static function query( string $q ): string {
		if ( '' === $q ) {
			return __( '(no single query)', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
		}
		return '' === PiiFilter::reason( $q ) ? $q : __( '(hidden query)', 'buddybot-ai-custom-ai-assistant-and-chat-agent' );
	}
}
