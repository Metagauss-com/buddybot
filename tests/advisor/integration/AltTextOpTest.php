<?php
namespace BuddyBot\Advisor\Tests\Integration;

require_once __DIR__ . '/ApplyTestCase.php';

use BuddyBot\Advisor\Images\AltTextOp;
use BuddyBot\Advisor\Seo\OpExecutors;
use BuddyBot\Advisor\Tests\Doubles\ApplyKit;

/**
 * Image alt ops (WP-16b).
 *
 * @covers-req SUG-052
 * @covers-req SUG-054
 * @covers-req AC-07-G
 */
class AltTextOpTest extends ApplyTestCase {

	public function set_up() {
		parent::set_up();
		add_filter( 'bbai_op_executors', array( OpExecutors::class, 'register' ) );
	}

	public function tear_down() {
		remove_filter( 'bbai_op_executors', array( OpExecutors::class, 'register' ) );
		parent::tear_down();
	}

	private function image( $mime = 'image/jpeg' ) {
		$att = self::factory()->post->create(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => $mime,
				'post_status'    => 'inherit',
				'guid'           => 'http://example.org/wp-content/uploads/w' . wp_rand() . '.jpg',
			)
		);
		update_post_meta( $att, '_wp_attached_file', 'w' . $att . ( 'image/jpeg' === $mime ? '.jpg' : '.pdf' ) );
		update_post_meta( $att, AltTextOp::KEY, 'Old alt' );
		return $att;
	}

	private function post_with( $att ) {
		$pid = ApplyKit::post( 'block' );
		$img = '<!-- wp:image {"id":' . $att . '} --><figure class="wp-block-image"><img src="x.jpg" alt="Old alt" class="wp-image-' . $att . '"/></figure><!-- /wp:image -->';
		wp_update_post(
			array(
				'ID'           => $pid,
				'post_content' => get_post( $pid )->post_content . "\n\n" . $img,
			)
		);
		return $pid;
	}

	private function alt_row( $pid, $att, $value = 'A red widget on a shelf' ) {
		return ApplyKit::insert( $pid, array( ApplyKit::op( 'update_image_alt', null, '', array( 'attachment_id' => $att, 'new_value' => $value ) ) ) );
	}

	public function test_alt_written_for_image_in_post_and_undo_restores() {
		$att = $this->image();
		$pid = $this->post_with( $att );
		$id  = $this->alt_row( $pid, $att );
		$res = $this->apply->apply( $id, array( 'op1' ), array(), $this->admin );
		$this->assertIsArray( $res );
		$this->assertSame( 'A red widget on a shelf', get_post_meta( $att, AltTextOp::KEY, true ) );
		$this->assertSame( array( $att => 'Old alt' ), $this->repo->find( $id )['undo_snapshot']['attachment_alts'] );
		$this->assertIsArray( $this->undo_service()->undo( $id, $this->admin ) );
		$this->assertSame( 'Old alt', get_post_meta( $att, AltTextOp::KEY, true ) );
	}

	public function test_refused_when_not_in_post_not_image_or_too_long() {
		$att   = $this->image();
		$other = ApplyKit::post( 'block' );
		$res   = $this->apply->apply( $this->alt_row( $other, $att ), array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'AI-APL-024', $res->get_error_data()['catalogue'] );
		$pdf = $this->image( 'application/pdf' );
		$pid = $this->post_with( $pdf );
		$res = $this->apply->apply( $this->alt_row( $pid, $pdf ), array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'AI-APL-024', $res->get_error_data()['catalogue'] );
		$pid2 = $this->post_with( $att );
		$res  = $this->apply->apply( $this->alt_row( $pid2, $att, str_repeat( 'a', 126 ) ), array( 'op1' ), array(), $this->admin );
		$this->assertSame( 'AI-APL-024', $res->get_error_data()['catalogue'] );
		$this->assertSame( 'Old alt', get_post_meta( $att, AltTextOp::KEY, true ) );
		$this->assertSame( 'Old alt', get_post_meta( $pdf, AltTextOp::KEY, true ) );
	}
}
