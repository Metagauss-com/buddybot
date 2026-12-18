<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

/**
 * Rollback after a failed write (SUG-052 step 15).
 *
 * @covers-req SUG-052
 * @covers-req TST-030
 */
class ApplyRollbackTest extends ApplyTestCase {

	public function test_failed_update_restores_and_returns_to_proposed() {
		list( $pid, $id ) = $this->simple();
		$before           = get_post( $pid );
		$failed           = array();
		add_action(
			'bbai_apply_failed',
			static function ( $s, $code ) use ( &$failed ) {
				$failed[] = $code;
			},
			10,
			2
		);
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->assertWPError( $res );
		$this->assertSame( $before->post_content, get_post( $pid )->post_content );
		$this->assertSame( $before->post_excerpt, get_post( $pid )->post_excerpt );
		$row = $this->repo->find( $id );
		$this->assertSame( 'proposed', $row['status'] );
		$this->assertSame( 'apply_failed', $row['last_error'] );
		$this->assertSame( array( 'apply_failed' ), $failed );
		$this->assertNull( $this->lock->holder( 'apply_' . $pid ) );
	}

	public function test_exception_after_write_rolls_back() {
		list( $pid, $id ) = $this->simple();
		$before           = get_post( $pid )->post_content;
		$once             = static function ( $post_id ) use ( $pid ) {
			static $n = 0;
			if ( $post_id === $pid && 0 === $n++ ) {
				throw new \RuntimeException( 'boom' );
			}
		};
		add_action( 'save_post', $once );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		remove_action( 'save_post', $once );
		$this->assertWPError( $res );
		$this->assertSame( $before, get_post( $pid )->post_content );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
		$this->assertNull( $this->lock->holder( 'apply_' . $pid ) );
	}

	public function test_rollback_failure_logs_manual_check() {
		list( $pid, $id ) = $this->simple();
		$mangle           = static function ( $data ) {
			$data['post_content'] .= "\n<!-- x -->";
			return $data;
		};
		$throw            = static function ( $post_id ) use ( $pid ) {
			static $n = 0;
			if ( $post_id === $pid && 0 === $n++ ) {
				throw new \RuntimeException( 'boom' );
			}
		};
		add_filter( 'wp_insert_post_data', $mangle );
		add_action( 'save_post', $throw );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		remove_filter( 'wp_insert_post_data', $mangle );
		remove_action( 'save_post', $throw );
		$this->assertWPError( $res );
		$this->assertSame( 'AI-APL-012', $res->get_error_data()['catalogue'] );
		$this->assertContains( 'AI-APL-012', $this->errors( 'error' ) );
		$this->assertArrayHasKey( 'revision_id', $res->get_error_data() );
		$this->assertSame( 'proposed', $this->repo->find( $id )['status'] );
	}
}
