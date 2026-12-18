<?php
/**
 * Health check: file log folder protection.
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Health\Checks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BuddyBot\Advisor\Health\Check;
use BuddyBot\Advisor\Health\Result;
use BuddyBot\Advisor\Logging\FileSink;

/**
 * Skip while the file sink is off; fail AI-SYS-006 when its folder or a guard file is missing.
 */
final class StorageLogCheck implements Check {

	/**
	 * Uploads base dir override (tests).
	 *
	 * @var string|null
	 */
	private ?string $basedir;

	/**
	 * Constructor.
	 *
	 * @param string|null $basedir Uploads base dir.
	 */
	public function __construct( ?string $basedir = null ) {
		$this->basedir = $basedir;
	}

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function id(): string {
		return 'storage_log';
	}

	/**
	 * Runs.
	 *
	 * @return Result
	 */
	public function run(): Result {
		if ( ! FileSink::enabled() ) {
			return new Result( 'storage_log', 'skip' );
		}
		return FileSink::is_protected( FileSink::dir( $this->basedir ) ) ? new Result( 'storage_log', 'ok' ) : new Result( 'storage_log', 'fail', 'AI-SYS-006' );
	}
}
