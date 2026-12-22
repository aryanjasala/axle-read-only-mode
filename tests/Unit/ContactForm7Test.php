<?php
/**
 * Tests for keeping Contact Form 7 entries during a freeze and sending them on after.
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

final class ContactForm7Test extends TestCase {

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

	protected function setUp(): void {
		parent::setUp();

		defined( 'WPCF7_VERSION' ) || define( 'WPCF7_VERSION', '5.9' );
		$this->submitted = array();
		$this->status    = 'mail_sent';

		$form = new class( function () {
			$this->submitted = array(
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
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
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

	public function test_an_entry_is_kept_and_the_form_is_told_it_went(): void {
		$held = $this->held();

		$answer = $this->adapter( $held )->capture( null, $this->request() );

		$this->assertSame( 'mail_sent', $answer['status'] );
		$this->assertSame( 7, $answer['contact_form_id'] );
		$this->assertSame( '#wpcf7-f7-p3-o1', $answer['into'] );
		$this->assertStringContainsString( 'saved', $answer['message'] );
		$entry = $held->all()[0];
		$this->assertSame( 'cf7', $entry['type'] );
		$this->assertSame( 7, $entry['form'] );
		$this->assertSame( 3, $entry['post'] );
		$this->assertSame( 'Sam', $entry['author'] );
		$this->assertSame( 'sam@example.com', $entry['email'] );
		$this->assertSame( "Hello, it's me", $entry['data']['your-message'] );
	}

	public function test_nothing_is_kept_until_the_setting_is_on(): void {
		$this->options[ Settings::OPTION ] = array();

		$this->assertNull( $this->adapter( $this->held() )->capture( null, $this->request() ) );
		$this->assertArrayNotHasKey( Held::OPTION, $this->options );
	}

	public function test_the_filter_can_turn_forms_on(): void {
		$this->options[ Settings::OPTION ] = array();
		Filters\expectApplied( 'axle_read_only_mode_hold_forms' )->andReturn( true );

		$this->assertIsArray( $this->adapter( $this->held() )->capture( null, $this->request() ) );
	}

	public function test_other_routes_forms_and_files_are_refused_as_before(): void {
		$adapter = $this->adapter( $this->held() );

		$this->assertNull( $adapter->capture( null, $this->request( null, '/wp/v2/posts' ) ) );
		$this->assertNull( $adapter->capture( null, $this->request( null, '/contact-form-7/v1/contact-forms/99/feedback' ) ) );
		$this->assertNull( $adapter->capture( null, $this->request( null, '/contact-form-7/v1/contact-forms/7/feedback', array( 'file' => array( 'name' => 'cv.pdf' ) ) ) ) );
		$this->assertArrayNotHasKey( Held::OPTION, $this->options );
	}

	public function test_an_empty_or_huge_entry_is_refused(): void {
		$adapter = $this->adapter( $this->held() );

		$this->assertNull( $adapter->capture( null, $this->request( array( '_wpcf7' => '7' ) ) ) );
		$this->assertNull( $adapter->capture( null, $this->request( array( 'your-message' => str_repeat( 'x', 30000 ) ) ) ) );
	}

	public function test_the_entry_is_sent_through_the_form_with_its_fields_and_address(): void {
		$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
		$held                   = $this->held();
		$this->adapter( $held )->capture( null, $this->request() );
		$this->options[ State::OPTION ]['active'] = false;
		$entry                                    = $held->all()[0];
		$entry['ip']                              = '203.0.113.7';

		$done = $this->adapter( $held )->replay( null, $entry );

		$this->assertTrue( $done );
		$this->assertSame( '203.0.113.7', $this->submitted['ip'] );
		$this->assertSame( 'Hello, it\\\'s me', $this->submitted['post']['your-message'], 'The form gets the slashed request it would from the route.' );
		$this->assertSame( '10.0.0.1', $_SERVER['REMOTE_ADDR'], 'The request is put back as it was.' );
		unset( $_SERVER['REMOTE_ADDR'] );
	}

	public function test_a_refused_entry_is_dropped_and_a_failed_mail_is_tried_again(): void {
		$held = $this->held();
		$this->adapter( $held )->capture( null, $this->request() );
		$entry = $held->all()[0];

		$this->status = 'spam';
		$this->assertFalse( $this->adapter( $held )->replay( null, $entry ) );

		$this->status = 'validation_failed';
		$this->assertFalse( $this->adapter( $held )->replay( null, $entry ) );

		$this->status = 'mail_failed';
		$this->assertInstanceOf( \WP_Error::class, $this->adapter( $held )->replay( null, $entry ) );
	}

	public function test_a_deleted_form_drops_the_entry_and_other_types_are_left_alone(): void {
		$adapter = $this->adapter( $this->held() );

		$this->assertFalse( $adapter->replay( null, array( 'type' => 'cf7', 'form' => 99, 'data' => array() ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertNull( $adapter->replay( null, array( 'type' => 'comment' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertTrue( $adapter->replay( true, array( 'type' => 'cf7' ) ), 'An earlier answer stands.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_the_privacy_tools_find_the_entry_by_any_email_in_it_and_export_the_fields(): void {
		$held = $this->held();
		$this->adapter( $held )->capture(
			null,
			$this->request(
				array(
					'your-name'    => 'Sam',
					'your-message' => 'Write to cc@example.com',
					'cc'           => 'cc@example.com',
				)
			)
		);

		$export = $held->export( 'cc@example.com' );
		$this->assertCount( 1, $export['data'] );
		$values = array_column( $export['data'][0]['data'], 'value', 'name' );
		$this->assertStringContainsString( 'cc: cc@example.com', $values['Form fields'] );

		$held->erase( 'cc@example.com' );
		$this->assertSame( 0, $held->count() );
	}
}
