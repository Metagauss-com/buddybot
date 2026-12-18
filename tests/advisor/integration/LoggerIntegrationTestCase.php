<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Bootstrap;
use BuddyBot\Advisor\Logging\DbSink;
use BuddyBot\Advisor\Logging\DebugWindow;
use BuddyBot\Advisor\Logging\Failures;
use BuddyBot\Advisor\Logging\Logger;
use BuddyBot\Advisor\Storage\Migrator;
use BuddyBot\Advisor\Storage\Repository\LogRepository;
use BuddyBot\Advisor\Support\Redactor;

/**
 * Real tables plus a fresh container logger per test.
 */
abstract class LoggerIntegrationTestCase extends RealTablesTestCase {

	/** @var LogRepository */
	protected $log;

	/** @var Logger */
	protected $logger;

	public function set_up() {
		parent::set_up();
		Failures::reset_for_tests();
		Redactor::reset_secrets();
		$this->assertTrue( Migrator::ensure() );
		$this->log    = new LogRepository();
		$this->logger = new Logger( new Redactor(), array( new DbSink( $this->log ) ), new DebugWindow() );
		$logger       = $this->logger;
		Bootstrap::container()->set(
			'logger',
			function () use ( $logger ) {
				return $logger;
			}
		);
	}

	public function tear_down() {
		remove_action( 'shutdown', array( $this->logger, 'flush' ), 99 );
		Bootstrap::container()->set(
			'logger',
			function ( $c ) {
				return new Logger( $c->get( 'redactor' ), array( new DbSink( $c->get( 'repo.log' ) ) ), new DebugWindow() );
			}
		);
		Redactor::reset_secrets();
		parent::tear_down();
	}

	protected function rows() {
		$this->logger->flush();
		return $this->log->query( array(), 200, 0 );
	}
}
