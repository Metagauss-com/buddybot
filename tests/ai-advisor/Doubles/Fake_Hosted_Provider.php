<?php
namespace BuddyBot\Advisor\Tests\Doubles;

require_once __DIR__ . '/FakeProvider.php';

use BuddyBot\Advisor\Providers\Catalogue;

/**
 * Hosted-service test double (AIP-154): the scripted FakeProvider flow under id `hosted`, over a
 * test catalogue whose only row is `{ provider: hosted, unit: credit_micros }` so the ledger writes
 * unit credit_micros (AIP-152). Passes the same ProviderContractTest rows as real adapters.
 */
final class Fake_Hosted_Provider extends FakeProvider {

	/**
	 * @param array $queued  Queued responses.
	 * @param array $options As FakeProvider; id is forced to hosted.
	 */
	public function __construct( array $queued = array(), array $options = array() ) {
		$options['id']        = 'hosted';
		$options['catalogue'] = $options['catalogue'] ?? new Catalogue( __DIR__ . '/hosted-catalogue.json' );
		parent::__construct( $queued, $options );
	}
}
