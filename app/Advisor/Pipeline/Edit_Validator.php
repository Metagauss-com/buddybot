<?php
/**
 * Semantic validation of `bbai_edit_v1` answers (SRS 06b 2.5, PIP-110..121, PIP-212, PIP-222).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registered as the `generate` semantic callable of Validator::check(). Context (`edit` key of the
 * validator context): {leaf_map (n => leaf + stub), item, evidence, links (Link_Target_Builder),
 * post_text, post_id, protected, allow_body, action, meta_current, allowed (numbers), sources,
 * body_ops (false: meta/link only), lang}. Validator::sanitise() strips tags from every string after
 * accept, so the validated `new_html` values travel as hex in `_html` and are restored by
 * normalise() (A-14-13).
 */
final class Edit_Validator {

	public const MAX_OPS       = 8;
	public const MAX_LINKS     = 3;
	public const SIZE_SHARE    = 0.6;
	public const SIMILAR       = 0.98;
	public const META_RANGES   = array(
		'seo_title'        => array( 30, 65 ),
		'meta_description' => array( 70, 160 ),
		'excerpt'          => array( 1, 300 ),
	);
	public const OUTCOME_WORDS = array( 'guarantee', 'will rank', 'will increase' );

	/**
	 * Semantic errors (Validator callable).
	 *
	 * @param array $json Schema-valid answer.
	 * @param array $vctx Validator context (`edit` => context).
	 * @return array{data:array,errors:array}
	 */
	public static function semantic( array $json, array $vctx ): array {
		$ctx    = (array) ( $vctx['edit'] ?? $vctx );
		$errors = self::errors( $json, $ctx );
		$hex    = array();
		foreach ( (array) ( $json['ops'] ?? array() ) as $i => $op ) {
			$hex[ $i ] = bin2hex( (string) ( $op['new_html'] ?? '' ) );
		}
		$json['_html'] = $hex;
		return array(
			'data'   => $json,
			'errors' => $errors,
		);
	}

	/**
	 * Error list.
	 *
	 * @param array $json Answer.
	 * @param array $ctx  Context.
	 * @return array
	 */
	public static function errors( array $json, array $ctx ): array {
		$e       = array();
		$ops     = array_values( (array) ( $json['ops'] ?? array() ) );
		$map     = (array) ( $ctx['leaf_map'] ?? array() );
		$action  = (string) ( $ctx['action'] ?? 'edit' );
		$links   = $ctx['links'] ?? null;
		$body_ok = ! isset( $ctx['body_ops'] ) || ! empty( $ctx['body_ops'] );
		$prot    = '' !== (string) ( $ctx['protected'] ?? '' ) && 'none' !== (string) ( $ctx['protected'] ?? 'none' ) && empty( $ctx['allow_body'] );
		$prev    = -2;
		$seen    = array();
		$meta    = array();
		$inputs  = array();
		$lcount  = 0;
		$lseen   = array();
		$added   = 0;
		$change  = false;
		$all_new = '';
		$own     = (int) ( $ctx['post_id'] ?? 0 );
		if ( count( $ops ) > self::MAX_OPS ) {
			$e[] = Validator::error( '$.ops', 'max_items', (string) count( $ops ) );
		}
		foreach ( $ops as $i => $op ) {
			$p    = '$.ops[' . $i . ']';
			$kind = (string) $op['op'];
			$bi   = (int) $op['block_index'];
			$html = (string) $op['new_html'];
			if ( $bi < $prev ) {
				$e[] = Validator::error( $p . '.block_index', 'order', (string) $bi );
			}
			$prev = $bi;
			if ( 'update_meta' === $kind ) {
				$field = (string) $op['meta_field'];
				if ( 'none' === $field || '' === trim( (string) $op['new_value'] ) || -1 !== $bi || '' !== (string) $op['block_hash'] || '' !== $html ) {
					$e[] = Validator::error( $p, 'op_fields', $kind );
				} elseif ( isset( $meta[ $field ] ) ) {
					$e[] = Validator::error( $p . '.meta_field', 'duplicate', $field );
				} else {
					$meta[ $field ] = true;
					$e              = array_merge( $e, self::meta_errors( $p, $field, (string) $op['new_value'], (array) ( $ctx['meta_current'] ?? array() ) ) );
					$change         = true;
				}
				$all_new .= ' ' . (string) $op['new_value'];
				continue;
			}
			if ( 'meta_only' === $action ) {
				$e[] = Validator::error( $p . '.op', 'meta_only', $kind );
				continue;
			}
			if ( 'none' !== (string) $op['meta_field'] || '' !== (string) $op['new_value'] ) {
				$e[] = Validator::error( $p, 'op_fields', $kind );
			}
			if ( ( 'delete_block' === $kind ) !== ( '' === $html ) ) {
				$e[] = Validator::error( $p . '.new_html', 'op_fields', $kind );
			}
			if ( isset( $seen[ $bi ] ) ) {
				$e[] = Validator::error( $p . '.block_index', 'duplicate', (string) $bi );
			}
			$seen[ $bi ] = true;
			$leaf        = -1 === $bi && 'insert_after' === $kind ? array() : ( $map[ $bi ] ?? null );
			if ( null === $leaf || ( -1 !== $bi && ! hash_equals( (string) $leaf['hash'], (string) $op['block_hash'] ) ) || ( -1 === $bi && '' !== (string) $op['block_hash'] ) ) {
				$e[] = Validator::error( $p . '.block_hash', 'target_hash_unknown', (string) $op['block_hash'] );
				continue;
			}
			if ( 'insert_after' !== $kind && ( empty( $leaf['editable'] ) || ( ! empty( $leaf['stub'] ) && 2 > (int) ( $leaf['level'] ?? 0 ) ) ) ) {
				$e[] = Validator::error( $p . '.block_index', 'not_editable', (string) $bi );
				continue;
			}
			if ( '' === $html ) {
				$change = true;
				if ( ! $body_ok || $prot ) {
					$e[] = Validator::error( $p . '.op', 'protected', $kind );
				}
				continue;
			}
			$conv = Html_To_Blocks::convert( $html );
			if ( $conv instanceof \WP_Error ) {
				$e[] = Validator::error( $p . '.new_html', 'disallowed_markup', implode( ',', (array) ( $conv->get_error_data()['stripped'] ?? array() ) ) );
				continue;
			}
			$plain    = Block_Index::plain( (string) $conv['clean'] );
			$added   += mb_strlen( $plain );
			$all_new .= ' ' . $html;
			$old      = 'replace_block' === $kind ? (string) ( $leaf['text'] ?? '' ) : '';
			if ( 'insert_after' === $kind || self::similarity( $old, $plain ) < self::SIMILAR ) {
				$change = true;
			}
			if ( ! $body_ok || $prot ) {
				$link_only = 'replace_block' === $kind && self::norm( $old ) === self::norm( $plain ) && false !== strpos( $html, 'data-link=' );
				if ( ! $link_only ) {
					$e[] = Validator::error( $p . '.op', 'protected', $kind );
				}
			}
			preg_match_all( '/\[\[INPUT:([A-Za-z0-9_-]+)\]\]/', $html, $tm );
			foreach ( $tm[1] as $t ) {
				$inputs[ $t ] = true;
			}
			if ( preg_match( '/<h[2-4][^>]*>(?:(?!<\/h[2-4]>).)*data-link=/is', $html ) ) {
				$e[] = Validator::error( $p . '.new_html', 'link_in_heading', '' );
			}
			preg_match_all( '/<a data-link="(L\d{1,2})">(.*?)<\/a>/s', (string) $conv['clean'], $lm, PREG_SET_ORDER );
			foreach ( $lm as $l ) {
				++$lcount;
				$words = count( preg_split( '/\s+/', trim( wp_strip_all_tags( $l[2] ) ) ) );
				$known = $links instanceof Link_Target_Builder ? $links->post_id( $l[1] ) : 0;
				if ( $known <= 0 ) {
					$e[] = Validator::error( $p . '.new_html', 'unknown_link', $l[1] );
				} elseif ( $known === $own ) {
					$e[] = Validator::error( $p . '.new_html', 'self_link', $l[1] );
				} elseif ( null === $links->resolve( $l[1] ) ) {
					$e[] = Validator::error( $p . '.new_html', 'link_target_unavailable', $l[1] );
				}
				if ( isset( $lseen[ $l[1] ] ) ) {
					$e[] = Validator::error( $p . '.new_html', 'duplicate_link', $l[1] );
				}
				$lseen[ $l[1] ] = true;
				if ( $words < 2 || $words > 6 ) {
					$e[] = Validator::error( $p . '.new_html', 'anchor_words', (string) $words );
				}
			}
		}
		if ( $lcount > self::MAX_LINKS ) {
			$e[] = Validator::error( '$.ops', 'too_many_links', (string) $lcount );
		}
		$declared = array();
		foreach ( (array) ( $json['needs_user_input'] ?? array() ) as $n ) {
			$declared[ (string) $n['id'] ] = true;
		}
		if ( self::sorted( array_keys( $declared ) ) !== self::sorted( array_keys( $inputs ) ) ) {
			$e[] = Validator::error( '$.needs_user_input', 'input_tokens', implode( ',', array_keys( $inputs ) ) );
		}
		foreach ( (array) ( $json['claims_to_verify'] ?? array() ) as $k => $c ) {
			if ( ! isset( $ops[ (int) $c['op_index'] ] ) ) {
				$e[] = Validator::error( '$.claims_to_verify[' . $k . '].op_index', 'unknown_op', (string) $c['op_index'] );
			}
		}
		$orig = mb_strlen( (string) ( $ctx['post_text'] ?? '' ) );
		if ( $orig > 0 && $added > self::SIZE_SHARE * $orig ) {
			$e[] = Validator::error( '$.ops', 'too_large', (string) $added );
		}
		if ( ! $change && array() !== $ops ) {
			$e[] = Validator::error( '$.ops', 'no_material_change', '' );
		}
		$unknown = Number_Guard::unknown( $all_new, (array) ( $ctx['sources'] ?? array() ), (string) ( $ctx['lang'] ?? 'en' ) );
		$numeric = array_filter(
			$unknown,
			static function ( $u ) {
				return 'name' !== $u['kind'];
			}
		);
		if ( count( $numeric ) > Number_Guard::REPAIR_ABOVE ) {
			$e[] = Validator::error( '$.ops', 'invented_numbers', (string) count( $numeric ) );
		}
		return array_merge( $e, self::reasoning_errors( (array) ( $json['reasoning'] ?? array() ), $ctx, 'what_changes' ) );
	}

	/**
	 * PIP-118 / PIP-163 reasoning rules (shared with outline).
	 *
	 * @param array  $r    Reasoning object.
	 * @param array  $ctx  Context (evidence, allowed).
	 * @param string $what Name of the "what" field.
	 * @return array
	 */
	public static function reasoning_errors( array $r, array $ctx, string $what ): array {
		$e    = array();
		$keys = array_map( 'strval', array_column( (array) ( $ctx['evidence'] ?? array() ), 'key' ) );
		$why  = (string) ( $r['why_this_post'] ?? '' );
		if ( ! preg_match_all( '/\[(E\d+)\]/', $why, $m ) || array() === array_intersect( $m[1], $keys ) ) {
			$e[] = Validator::error( '$.reasoning.why_this_post', 'no_evidence_ref', '' );
		}
		$refs = array_map( 'strval', (array) ( $r['evidence_refs'] ?? array() ) );
		if ( array() === $refs ) {
			$e[] = Validator::error( '$.reasoning.evidence_refs', 'min_items', '0' );
		}
		foreach ( $refs as $k ) {
			if ( ! in_array( $k, $keys, true ) ) {
				$e[] = Validator::error( '$.reasoning.evidence_refs', 'unknown_key', $k );
			}
		}
		$all = $why . ' ' . (string) ( $r[ $what ] ?? '' ) . ' ' . (string) ( $r['expected_benefit'] ?? '' ) . ' ' . (string) ( $r['risks'] ?? '' );
		$bad = Evidence::unknown_numbers( $all, (array) ( $ctx['allowed'] ?? array() ) );
		if ( array() !== $bad ) {
			$e[] = Validator::error( '$.reasoning', 'number_not_in_evidence', $bad[0] );
		}
		foreach ( self::OUTCOME_WORDS as $w ) {
			if ( false !== stripos( $all, $w ) ) {
				$e[] = Validator::error( '$.reasoning', 'outcome_claim', $w );
			}
		}
		return $e;
	}

	/**
	 * PIP-117 meta ranges.
	 *
	 * @param string $p       Path.
	 * @param string $field   Field.
	 * @param string $value   Value.
	 * @param array  $current Current values.
	 * @return array
	 */
	public static function meta_errors( string $p, string $field, string $value, array $current ): array {
		$range = self::META_RANGES[ $field ] ?? null;
		$len   = mb_strlen( trim( $value ) );
		if ( null === $range || $len < $range[0] || $len > $range[1] ) {
			return array( Validator::error( $p . '.new_value', 'meta_range', (string) $len ) );
		}
		if ( isset( $current[ $field ] ) && self::norm( (string) $current[ $field ] ) === self::norm( $value ) ) {
			return array( Validator::error( $p . '.new_value', 'meta_unchanged', $field ) );
		}
		return array();
	}

	/**
	 * Normalised ops and payload pieces after accept (auto claims, per-op hashes, resolved links).
	 *
	 * @param array $json Accepted (sanitised) answer with `_html`.
	 * @param array $ctx  Context.
	 * @return array {ops, needs_user_input, claims_to_verify, image_suggestions, link_map, change_summary, reasoning, injection_suspected}
	 */
	public static function normalise( array $json, array $ctx ): array {
		$map    = (array) ( $ctx['leaf_map'] ?? array() );
		$links  = $ctx['links'] ?? null;
		$hex    = (array) ( $json['_html'] ?? array() );
		$ops    = array();
		$used   = array();
		$all    = '';
		$claims = array_values( (array) ( $json['claims_to_verify'] ?? array() ) );
		foreach ( array_values( (array) ( $json['ops'] ?? array() ) ) as $i => $op ) {
			$html = isset( $hex[ $i ] ) && '' !== $hex[ $i ] ? (string) hex2bin( (string) $hex[ $i ] ) : '';
			$bi   = (int) $op['block_index'];
			$leaf = $map[ $bi ] ?? array();
			$row  = array(
				'op'            => (string) $op['op'],
				'block_index'   => $bi,
				'path'          => 'update_meta' === $op['op'] || -1 === $bi ? '' : (string) ( $leaf['path'] ?? '' ),
				'hash'          => 'update_meta' === $op['op'] || -1 === $bi ? '' : (string) ( $leaf['hash'] ?? '' ),
				'block_name'    => (string) ( $leaf['name'] ?? '' ),
				'new_html'      => '',
				'markup'        => '',
				'meta_field'    => (string) $op['meta_field'],
				'new_value'     => (string) $op['new_value'],
				'op_reason'     => (string) $op['op_reason'],
				'evidence_refs' => array_values( (array) $op['evidence_refs'] ),
			);
			if ( '' !== $html ) {
				$conv = Html_To_Blocks::convert( $html );
				if ( is_array( $conv ) ) {
					$row['new_html'] = (string) $conv['clean'];
					$markup          = (string) $conv['markup'];
					if ( $links instanceof Link_Target_Builder ) {
						$res    = $links->resolve_html( $markup );
						$markup = $res['html'];
						if ( preg_match_all( '/data-link="(L\d{1,2})"/', $markup, $lm ) ) {
							foreach ( $lm[1] as $lid ) {
								$used[ $lid ] = $links->post_id( $lid );
							}
						}
					}
					$row['markup'] = $markup;
					$all          .= ' ' . $row['new_html'];
				}
			}
			$all  .= ' ' . $row['new_value'];
			$ops[] = $row;
		}
		$known = strtolower( implode( ' ', array_column( $claims, 'text' ) ) );
		foreach ( Number_Guard::unknown( $all, (array) ( $ctx['sources'] ?? array() ), (string) ( $ctx['lang'] ?? 'en' ) ) as $u ) {
			if ( false === strpos( $known, strtolower( $u['text'] ) ) && count( $claims ) < 16 ) {
				$claims[] = array(
					'op_index' => self::op_of( $ops, $u['text'] ),
					'text'     => $u['text'],
					'kind'     => 'date' === $u['kind'] ? 'date' : ( 'name' === $u['kind'] ? 'name' : ( 'quote' === $u['kind'] ? 'quote' : 'statistic' ) ),
					'auto'     => true,
				);
			}
		}
		return array(
			'ops'                 => $ops,
			'needs_user_input'    => array_values( (array) ( $json['needs_user_input'] ?? array() ) ),
			'claims_to_verify'    => $claims,
			'image_suggestions'   => array_values( (array) ( $json['image_suggestions'] ?? array() ) ),
			'link_map'            => $used,
			'change_summary'      => (string) ( $json['change_summary'] ?? '' ),
			'reasoning'           => (array) ( $json['reasoning'] ?? array() ),
			'injection_suspected' => ! empty( $json['injection_suspected'] ),
		);
	}

	/**
	 * Op index whose text contains a claim (0 if none).
	 *
	 * @param array  $ops  Ops.
	 * @param string $text Claim.
	 * @return int
	 */
	private static function op_of( array $ops, string $text ): int {
		foreach ( $ops as $i => $op ) {
			if ( false !== stripos( wp_strip_all_tags( $op['new_html'] . ' ' . $op['new_value'] ), $text ) ) {
				return (int) $i;
			}
		}
		return 0;
	}

	/**
	 * Similarity 0..1 of two plain texts (normalised).
	 *
	 * @param string $a Text.
	 * @param string $b Text.
	 * @return float
	 */
	public static function similarity( string $a, string $b ): float {
		$a = self::norm( $a );
		$b = self::norm( $b );
		if ( '' === $a && '' === $b ) {
			return 1.0;
		}
		similar_text( $a, $b, $pct );
		return (float) $pct / 100;
	}

	/**
	 * Normalised text.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function norm( string $s ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', mb_strtolower( wp_strip_all_tags( $s ) ) ) );
	}

	/**
	 * Sorted copy.
	 *
	 * @param array $a Values.
	 * @return array
	 */
	private static function sorted( array $a ): array {
		$a = array_map( 'strval', $a );
		sort( $a, SORT_STRING );
		return $a;
	}
}
