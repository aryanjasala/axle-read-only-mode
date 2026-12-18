<?php
/**
 * Tests for telling blocked people when a freeze ends.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\State;
use AryanX\Axle\ReadOnlyMode\Waiting;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class WaitingTest extends TestCase {

	/**
	 * Mail handed to wp_mail().
	 *
	 * @var array[]
	 */
	private array $mail = array();

	protected function setUp(): void {
		parent::setUp();

		$this->mail = array();
		Functions\when( 'is_email' )->alias(
			static function ( $email ) {
				return false !== strpos( (string) $email, '@' ) ? $email : false;
			}
		);
		Functions\when( 'get_userdata' )->alias(
			static function ( $id ) {
				return $id > 0 && $id < 1000 ? (object) array(
					'ID'           => $id,
					'user_email'   => 'user' . $id . '@example.com',
					'display_name' => 'User ' . $id,
					'user_login'   => 'user' . $id,
				) : false;
			}
		);
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'admin_url' )->justReturn( 'https://example.com/wp-admin/' );
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $body ) {
				$this->mail[] = array( $to, $subject, $body );
				return true;
			}
		);
		$this->options['blogname'] = 'Shop';
	}

	private function waiting( bool $frozen = false ): Waiting {
		$this->options[ State::OPTION ] = array(
			'active' => $frozen,
			'start'  => time() - 60,
			'end'    => time() + 600,
		);

		return new Waiting( new State() );
	}

	public function test_a_user_is_added_once(): void {
		$waiting = $this->waiting( true );

		$this->assertTrue( $waiting->add( 7 ) );
		$this->assertTrue( $waiting->add( 7 ) );
		$this->assertSame( array( 7 ), $waiting->all() );
		$this->assertTrue( $waiting->has( 7 ) );
	}

	public function test_a_user_without_an_email_cannot_wait(): void {
		$this->assertFalse( $this->waiting( true )->add( 5000 ) );
	}

	public function test_the_filter_can_turn_the_offer_off(): void {
		Filters\expectApplied( 'axle_read_only_mode_waiting_offered' )->once()->andReturn( false );

		$this->assertFalse( Waiting::offered( 7 ) );
	}

	public function test_the_list_has_a_limit(): void {
		Filters\expectApplied( 'axle_read_only_mode_waiting_limit' )->andReturn( 2 );
		$waiting = $this->waiting( true );

		$this->assertTrue( $waiting->add( 1 ) );
		$this->assertTrue( $waiting->add( 2 ) );
		$this->assertFalse( $waiting->add( 3 ) );
	}

	public function test_everyone_waiting_is_emailed_once_when_the_freeze_ends(): void {
		$waiting = $this->waiting( true );
		$waiting->add( 1 );
		$waiting->add( 2 );

		$this->options[ State::OPTION ]['active'] = false;
		Actions\expectDone( 'axle_read_only_mode_waiting_notified' )->once();
		$waiting->on_ended( array(), 'user' );

		$this->assertCount( 2, $this->mail );
		$this->assertSame( 'user1@example.com', $this->mail[0][0] );
		$this->assertSame( 'Shop is open for changes again', $this->mail[0][1] );
		$this->assertSame( array(), $waiting->all() );

		$waiting->on_ended( array(), 'user' );
		$this->assertCount( 2, $this->mail );
	}

	public function test_a_replaced_freeze_or_one_still_in_force_keeps_the_wait(): void {
		$waiting = $this->waiting( true );
		$waiting->add( 1 );

		$waiting->on_ended( array(), 'replaced' );
		$waiting->on_ended( array(), 'user' );

		$this->assertSame( array(), $this->mail );
		$this->assertSame( array( 1 ), $waiting->all() );
	}

	public function test_the_eraser_removes_the_user_and_the_exporter_lists_them(): void {
		Functions\when( 'get_user_by' )->alias(
			static function ( $field, $email ) {
				return 'user1@example.com' === $email ? (object) array( 'ID' => 1 ) : false;
			}
		);
		$waiting = $this->waiting( true );
		$waiting->add( 1 );

		$this->assertCount( 1, $waiting->export( 'user1@example.com' )['data'] );
		$this->assertCount( 0, $waiting->export( 'other@example.com' )['data'] );
		$this->assertTrue( $waiting->erase( 'user1@example.com' )['items_removed'] );
		$this->assertSame( array(), $waiting->all() );
	}

	public function test_a_deleted_user_stops_waiting(): void {
		$waiting = $this->waiting( true );
		$waiting->add( 1 );
		$waiting->on_user_deleted( 1 );

		$this->assertSame( 0, $waiting->count() );
	}
}
