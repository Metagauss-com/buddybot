<?php
/**
 * One repair request per job (SRS 06 PIP-021).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Providers\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Same tier, system and inputs; a final trusted VALIDATION_ERRORS block (max 10 errors: path,
 * rule, value cut to 80 characters) and the repair instruction. The original output is not resent.
 */
final class Repair {

	public const MAX_ERRORS = 10;

	/**
	 * Repair request built from the original request.
	 *
	 * @param Request     $original Original request (not changed).
	 * @param array       $errors   Errors {path, rule, value}.
	 * @param string|null $text     Repair instruction (null = Prompt_Store `repair`).
	 * @return Request
	 */
	public static function request( Request $original, array $errors, ?string $text = null ): Request {
		$r    = clone $original;
		$rows = array();
		foreach ( array_slice( array_values( $errors ), 0, self::MAX_ERRORS ) as $e ) {
			$rows[] = array(
				'path'  => (string) ( $e['path'] ?? '' ),
				'rule'  => (string) ( $e['rule'] ?? '' ),
				'value' => mb_substr( (string) ( $e['value'] ?? '' ), 0, 80 ),
			);
		}
		$text             = null === $text ? ( new Prompt_Store() )->user_instruction( Prompt_Store::REPAIR ) : $text;
		$r->user_blocks[] = array(
			'label'     => 'VALIDATION_ERRORS',
			'text'      => (string) wp_json_encode( $rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			'untrusted' => false,
		);
		$r->user_blocks[] = array(
			'label'     => 'INSTRUCTION',
			'text'      => $text,
			'untrusted' => false,
		);
		$r->purpose_kind  = 'repair';
		$r->attempt       = $original->attempt + 1;
		return $r;
	}
}
