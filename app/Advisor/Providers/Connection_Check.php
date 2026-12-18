<?php
/**
 * One connection-test check (SRS 05 AIP-080..082).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Id, status (pass|warn|fail|skip), catalogue code and small data (ids, counts, latency). Never a
 * key, header, body or model text.
 */
final class Connection_Check {

	public const STATUSES = array( 'pass', 'warn', 'fail', 'skip' );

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
	 * Small data.
	 *
	 * @var array
	 */
	public array $data;

	/**
	 * Constructor.
	 *
	 * @param string $id     Id.
	 * @param string $status Status.
	 * @param string $code   Code.
	 * @param array  $data   Data.
	 */
	public function __construct( string $id, string $status, string $code = '', array $data = array() ) {
		$this->id     = $id;
		$this->status = in_array( $status, self::STATUSES, true ) ? $status : 'fail';
		$this->code   = $code;
		$this->data   = $data;
	}

	/**
	 * From the cached array form.
	 *
	 * @param array $a Array.
	 * @return self
	 */
	public static function from_array( array $a ): self {
		return new self( (string) ( $a['id'] ?? '' ), (string) ( $a['status'] ?? '' ), (string) ( $a['code'] ?? '' ), is_array( $a['data'] ?? null ) ? $a['data'] : array() );
	}

	/**
	 * Array form.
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
}
