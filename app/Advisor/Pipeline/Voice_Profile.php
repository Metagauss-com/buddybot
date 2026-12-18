<?php
/**
 * Voice profile storage (SRS 06 PIP-052..055).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Support\Clock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option `dpwap_ai_voice_<lang>` (autoload no): {model, detected, stats, anchors, locked_fields,
 * edited_by, language, version, sample_post_ids, content_hashes, detected_gmt, source, redetect}.
 * A refresh never overwrites locked fields; reset_to_detected() restores the last detected model.
 */
final class Voice_Profile {

	public const REFRESH_SHARE = 0.25;
	public const REFRESH_DAYS  = 90;
	public const RENDER_CHARS  = 3600;

	/**
	 * Digests.
	 *
	 * @var DigestRepository
	 */
	private DigestRepository $digests;

	/**
	 * Constructor.
	 *
	 * @param DigestRepository $digests Digests.
	 */
	public function __construct( DigestRepository $digests ) {
		$this->digests = $digests;
	}

	/**
	 * Stored profile, or null.
	 *
	 * @param string $lang Language.
	 * @return array|null
	 */
	public function get( string $lang ): ?array {
		$v = get_option( Language::option_key( $lang ), null );
		return is_array( $v ) ? $v : null;
	}

	/**
	 * Saves a detected profile (keeps locked fields, bumps version, fires the action).
	 *
	 * @param string $lang   Language.
	 * @param array  $model  Validated model data ([] for php_only).
	 * @param array  $sample Voice_Sampler::pick() result.
	 * @param string $source model|php_only.
	 * @return array
	 */
	public function save_detected( string $lang, array $model, array $sample, string $source ): array {
		$old    = $this->get( $lang );
		$locked = is_array( $old['locked_fields'] ?? null ) ? $old['locked_fields'] : array();
		$merged = $model;
		foreach ( $locked as $f ) {
			if ( isset( $old['model'][ $f ] ) ) {
				$merged[ $f ] = $old['model'][ $f ];
			}
		}
		$rec = array(
			'model'           => $merged,
			'detected'        => $model,
			'stats'           => (array) ( $sample['stats'] ?? array() ),
			'anchors'         => array_slice( (array) ( $sample['anchors'] ?? array() ), 0, Voice_Sampler::ANCHORS ),
			'locked_fields'   => $locked,
			'edited_by'       => (int) ( $old['edited_by'] ?? 0 ),
			'language'        => Language::key( $lang ),
			'version'         => (int) ( $old['version'] ?? 0 ) + 1,
			'sample_post_ids' => array_map( 'intval', (array) ( $sample['post_ids'] ?? array() ) ),
			'content_hashes'  => (array) ( $sample['content_hashes'] ?? array() ),
			'detected_gmt'    => Clock::now_gmt(),
			'source'          => 'model' === $source ? 'model' : 'php_only',
			'redetect'        => false,
		);
		$this->store( $lang, $rec );
		do_action( 'dpwap_ai_voice_profile_updated', Language::key( $lang ), $rec['version'] );
		return $rec;
	}

	/**
	 * Owner edit of model fields (validated with the schema limits; used by 13b's PUT route).
	 *
	 * @param string   $lang    Language.
	 * @param array    $fields  Field values.
	 * @param string[] $locked  Locked field names.
	 * @param int      $user_id Editor.
	 * @return array|\WP_Error
	 */
	public function update_fields( string $lang, array $fields, array $locked, int $user_id ) {
		$schema             = Stage_Registry::schema( Stage_Registry::PROFILE );
		$props              = array_keys( (array) ( $schema['properties'] ?? array() ) );
		$schema['required'] = array_values( array_intersect( array_keys( $fields ), $props ) );
		$v                  = Schema_Validator::validate( $schema, $fields );
		if ( ! $v['ok'] ) {
			return new \WP_Error( Validator::FAILED_CODE, __( 'The voice profile fields are not valid.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'errors' => array_slice( $v['errors'], 0, 10 ) ) );
		}
		$rec                  = $this->get( $lang ) ?? array(
			'model'    => array(),
			'detected' => array(),
			'version'  => 0,
			'source'   => 'php_only',
			'language' => Language::key( $lang ),
		);
		$rec['model']         = array_merge( (array) ( $rec['model'] ?? array() ), (array) Validator::sanitise( $v['data'] ) );
		$rec['locked_fields'] = array_values( array_unique( array_intersect( array_map( 'strval', $locked ), $props ) ) );
		$rec['edited_by']     = $user_id;
		$this->store( $lang, $rec );
		return $rec;
	}

	/**
	 * Restores the last detected model and clears the locks.
	 *
	 * @param string $lang Language.
	 * @return array|null
	 */
	public function reset_to_detected( string $lang ): ?array {
		$rec = $this->get( $lang );
		if ( null === $rec ) {
			return null;
		}
		$rec['model']         = (array) ( $rec['detected'] ?? array() );
		$rec['locked_fields'] = array();
		$this->store( $lang, $rec );
		return $rec;
	}

	/**
	 * Asks for a new detection on the next analysis run.
	 *
	 * @param string $lang Language.
	 * @return void
	 */
	public function request_redetect( string $lang ): void {
		$rec = $this->get( $lang );
		if ( null === $rec ) {
			return; // No profile yet: the next analysis run builds one anyway.
		}
		$rec['redetect'] = true;
		$this->store( $lang, $rec );
	}

	/**
	 * PIP-053: no profile, re-detect asked, or > 25 % of the sample changed AND older than 90 days.
	 *
	 * @param string $lang Language.
	 * @return bool
	 */
	public function needs_refresh( string $lang ): bool {
		$rec = $this->get( $lang );
		if ( null === $rec || ! empty( $rec['redetect'] ) ) {
			return true;
		}
		$old = strtotime( (string) ( $rec['detected_gmt'] ?? '' ) . ' UTC' );
		if ( false === $old || Clock::now() - $old <= self::REFRESH_DAYS * DAY_IN_SECONDS ) {
			return false;
		}
		$hashes = (array) ( $rec['content_hashes'] ?? array() );
		if ( array() === $hashes ) {
			return true;
		}
		$changed = 0;
		foreach ( $hashes as $pid => $hash ) {
			$row      = $this->digests->find( (int) $pid );
			$changed += null === $row || (string) $row['content_hash'] !== (string) $hash ? 1 : 0;
		}
		return $changed / count( $hashes ) > self::REFRESH_SHARE;
	}

	/**
	 * PHP-only profile from the sample (stats and anchors; no model call).
	 *
	 * @param string $lang   Language.
	 * @param array  $sample Sample.
	 * @return array
	 */
	public function php_only( string $lang, array $sample ): array {
		return $this->save_detected( $lang, array(), $sample, 'php_only' );
	}

	/**
	 * Compact VOICE_PROFILE text (600-900 tokens target, chars/4).
	 *
	 * @param string $lang Language.
	 * @return string
	 */
	public function render( string $lang ): string {
		$rec = $this->get( $lang );
		if ( null === $rec ) {
			return '';
		}
		$m     = (array) ( $rec['model'] ?? array() );
		$lines = array( 'VOICE_PROFILE (' . (string) ( $rec['language'] ?? 'default' ) . ')' );
		if ( 'model' === ( $rec['source'] ?? '' ) || array() !== $m ) {
			foreach ( array( 'summary', 'person', 'formality', 'humour', 'audience', 'opening_style', 'closing_style' ) as $k ) {
				if ( '' !== (string) ( $m[ $k ] ?? '' ) ) {
					$lines[] = $k . ': ' . (string) $m[ $k ];
				}
			}
			foreach ( array( 'do_rules', 'dont_rules', 'avoid_phrases', 'structure_habits' ) as $k ) {
				if ( ! empty( $m[ $k ] ) ) {
					$lines[] = $k . ":\n- " . implode( "\n- ", array_map( 'strval', (array) $m[ $k ] ) );
				}
			}
			if ( ! empty( $m['preferred_terms'] ) ) {
				$terms = array();
				foreach ( (array) $m['preferred_terms'] as $t ) {
					$terms[] = (string) ( $t['term'] ?? '' ) . ( '' !== (string) ( $t['note'] ?? '' ) ? ' (' . $t['note'] . ')' : '' );
				}
				$lines[] = "preferred_terms:\n- " . implode( "\n- ", $terms );
			}
		}
		$stats = array();
		foreach ( (array) ( $rec['stats'] ?? array() ) as $k => $v ) {
			if ( is_numeric( $v ) ) {
				$stats[] = $k . '=' . $v;
			}
		}
		if ( array() !== $stats ) {
			$lines[] = 'stats: ' . implode( ', ', $stats );
		}
		foreach ( (array) ( $rec['anchors'] ?? array() ) as $i => $a ) {
			$lines[] = 'anchor ' . ( $i + 1 ) . ': ' . (string) $a;
		}
		return mb_substr( implode( "\n", $lines ), 0, self::RENDER_CHARS );
	}

	/**
	 * Writes the option (autoload no).
	 *
	 * @param string $lang Language.
	 * @param array  $rec  Record.
	 * @return void
	 */
	private function store( string $lang, array $rec ): void {
		$name = Language::option_key( $lang );
		if ( null === get_option( $name, null ) ) {
			add_option( $name, $rec, '', false );
			return;
		}
		update_option( $name, $rec, false );
	}
}
