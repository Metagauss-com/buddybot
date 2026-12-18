<?php
/**
 * Health check result.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Health;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Status ok|warn|fail|skip with an optional catalogue code and non-secret data.
 */
final class Result {

	public const STATUSES = array( 'ok', 'warn', 'fail', 'skip' );

	/**
	 * Check id.
	 *
	 * @var string
	 */
	public string $id;

	/**
	 * Status.
	 *
	 * @var string
	 */
	public string $status;

	/**
	 * Catalogue code or ''.
	 *
	 * @var string
	 */
	public string $code;

	/**
	 * Extra data (never secrets).
	 *
	 * @var array
	 */
	public array $data;

	/**
	 * Constructor.
	 *
	 * @param string $id     Check id.
	 * @param string $status ok|warn|fail|skip (anything else becomes fail).
	 * @param string $code   Catalogue code or ''.
	 * @param array  $data   Data.
	 */
	public function __construct( string $id, string $status, string $code = '', array $data = array() ) {
		$this->id     = $id;
		$this->status = in_array( $status, self::STATUSES, true ) ? $status : 'fail';
		$this->code   = $code;
		$this->data   = $data;
	}

	/**
	 * Plain array (cache, bundle).
	 *
	 * @return array
	 */
	public function to_array(): array {
		return array(
			'id'     => $this->id,
			'status' => $this->status,
			'code'   => $this->code,
			'data'   => $this->data,
		);
	}

	/**
	 * From to_array() output.
	 *
	 * @param array $a Array.
	 * @return self
	 */
	public static function from_array( array $a ): self {
		return new self( (string) ( $a['id'] ?? '' ), (string) ( $a['status'] ?? 'fail' ), (string) ( $a['code'] ?? '' ), is_array( $a['data'] ?? null ) ? $a['data'] : array() );
	}
}
