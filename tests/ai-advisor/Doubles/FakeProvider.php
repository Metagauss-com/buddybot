<?php
namespace DPWAP\AIAdvisor\Tests\Doubles;

/**
 * Scripted provider double: returns queued responses in order and records requests.
 *
 * It implements no interface yet. The provider interface is defined in WP-06, which will
 * add `implements` and adapt the method names.
 */
final class FakeProvider {

	/** @var array */
	private $queue;

	/** @var array */
	private $calls = array();

	public function __construct( array $queued = array() ) {
		$this->queue = array_values( $queued );
	}

	public function queue( array $response ): void {
		$this->queue[] = $response;
	}

	public function complete( array $request ): array {
		$this->calls[] = $request;
		if ( empty( $this->queue ) ) {
			throw new \UnderflowException( 'FakeProvider has no queued response.' );
		}
		return array_shift( $this->queue );
	}

	public function calls(): array {
		return $this->calls;
	}
}
