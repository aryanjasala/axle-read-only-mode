<?php
/**
 * Tests that a held entry is sent as a visitor, whoever replays it.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Held;
use AryanX\Axle\ReadOnlyMode\Integrations\ContactForm7;
use AryanX\Axle\ReadOnlyMode\Settings;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

final class Round8FormReplayUserTest extends TestCase {

	/**
	 * What the fake form was given when it was submitted: $_POST and the address.
	 *
	 * @var array
	 */
	private array $submitted = array();

	/**
	 * The status the fake form answers with.
	 *
	 * @var string
	 */
	private string $status = 'mail_sent';

	/** @var int Signed-in user. */
	private int $current = 0;

	protected function setUp(): void {
		parent::setUp();

		defined( 'WPCF7_VERSION' ) || define( 'WPCF7_VERSION', '5.9' );
		$this->submitted = array();
		$this->status    = 'mail_sent';

		$form = new class( function () {
			$this->submitted = array(
				'user' => $this->current,
				'post' => $_POST,
				'ip'   => $_SERVER['REMOTE_ADDR'] ?? null,
			);
			return array( 'status' => $this->status );
		} ) {
			private $run;

			public function __construct( $run ) {
				$this->run = $run;
			}

			public function submit() {
				return call_user_func( $this->run );
			}
		};
		Functions\when( 'wpcf7_contact_form' )->alias( static fn( $id ) => 7 === (int) $id ? $form : null );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_slash' )->alias( static fn( $v ) => is_array( $v ) ? array_map( static fn( $x ) => is_array( $x ) ? $x : addslashes( $x ), $v ) : addslashes( $v ) );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'absint' )->alias( static fn( $n ) => abs( (int) $n ) );
		Functions\when( 'get_current_user_id' )->alias(
			function () {
				return $this->current;
			}
		);
		Functions\when( 'wp_set_current_user' )->alias(
			function ( $id ) {
				$this->current = (int) $id;
			}
		);
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'is_email' )->alias( static fn( $email ) => false !== strpos( (string) $email, '@' ) ? $email : false );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_single_event' )->justReturn( true );
		Functions\when( 'comments_open' )->justReturn( true );
		Functions\when( 'get_date_from_gmt' )->returnArg();

		$this->options[ State::OPTION ]    = array(
			'active' => true,
			'start'  => time() - 60,
			'end'    => time() + 600,
		);
		$this->options[ Settings::OPTION ] = array( 'forms' => true );
	}

	private function held(): Held {
		return new Held( new State() );
	}

	private function request( array $body = null, string $route = '/contact-form-7/v1/contact-forms/7/feedback', array $files = array() ) {
		$body = $body ?? array(
			'_wpcf7'                => '7',
			'_wpcf7_unit_tag'       => 'wpcf7-f7-p3-o1',
			'_wpcf7_container_post' => '3',
			'your-name'             => 'Sam',
			'your-email'            => 'sam@example.com',
			'your-message'          => "Hello, it's me",
		);

		$request = \Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_method' )->andReturn( 'POST' );
		$request->shouldReceive( 'get_route' )->andReturn( $route );
		$request->shouldReceive( 'get_body_params' )->andReturn( $body );
		$request->shouldReceive( 'get_file_params' )->andReturn( $files );

		return $request;
	}

	private function adapter( Held $held ): ContactForm7 {
		return new ContactForm7( $held );
	}

	public function test_an_admin_posting_held_entries_is_not_the_sender(): void {
		$held = $this->held();
		$this->adapter( $held )->capture( null, $this->request() );
		$this->options[ State::OPTION ]['active'] = false;
		$this->current                            = 1;

		$this->assertTrue( $this->adapter( $held )->replay( null, $held->all()[0] ) );
		$this->assertSame( 0, $this->submitted['user'] );
		$this->assertSame( 1, $this->current, 'The admin is signed in again afterwards.' );
	}
}
