<?php
/**
 * Tests for keeping Gravity Forms entries during a freeze and sending them on after.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace {
	if ( ! class_exists( 'GFAPI' ) ) {
		/** Stand-in for the two Gravity Forms API calls the adapter makes. */
		class GFAPI {
			/** @var array */
			public static array $form = array();
			/** @var array */
			public static array $submitted = array();
			/** @var array */
			public static array $result = array( 'is_valid' => true );

			public static function get_form( $id ) {
				return 4 === (int) $id ? self::$form : false;
			}

			public static function submit_form( $id, $values ) {
				self::$submitted[] = array( (int) $id, $values );
				return self::$result;
			}
		}
	}
}

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit {

	use AryanX\Axle\ReadOnlyMode\Held;
	use AryanX\Axle\ReadOnlyMode\Integrations\GravityForms;
	use AryanX\Axle\ReadOnlyMode\Settings;
	use AryanX\Axle\ReadOnlyMode\State;
	use Brain\Monkey\Functions;

	final class Round8GravityFormsTest extends TestCase {

		protected function setUp(): void {
			parent::setUp();

			\GFAPI::$submitted = array();
			\GFAPI::$result    = array( 'is_valid' => true );
			\GFAPI::$form      = array(
				'title'     => 'Contact',
				'is_active' => '1',
				'fields'    => array( array( 'type' => 'name' ), array( 'type' => 'email' ) ),
			);

			Functions\when( 'wp_unslash' )->returnArg();
			Functions\when( 'wp_slash' )->returnArg();
			Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
			Functions\when( 'absint' )->alias( static fn( $n ) => abs( (int) $n ) );
			Functions\when( 'get_current_user_id' )->justReturn( 0 );
			Functions\when( 'sanitize_text_field' )->alias( 'trim' );
			Functions\when( 'sanitize_email' )->returnArg();
			Functions\when( 'is_email' )->alias( static fn( $email ) => false !== strpos( (string) $email, '@' ) ? $email : false );
			Functions\when( 'wp_next_scheduled' )->justReturn( false );
			Functions\when( 'wp_schedule_single_event' )->justReturn( true );

			$this->options[ State::OPTION ]    = array(
				'active' => true,
				'start'  => time() - 60,
				'end'    => time() + 600,
			);
			$this->options[ Settings::OPTION ] = array( 'forms' => true );

			$_POST  = array(
				'gform_submit' => '4',
				'is_submit_4'  => '1',
				'input_1_3'    => 'Sam',
				'input_2'      => 'sam@example.com',
			);
			$_FILES = array();
		}

		protected function tearDown(): void {
			$_POST = array();
			parent::tearDown();
		}

		private function adapter(): GravityForms {
			return new GravityForms( new Held( new State() ) );
		}

		public function test_only_the_inputs_are_kept_and_they_go_through_submit_form(): void {
			$this->assertNotNull( $this->adapter()->capture( null ) );

			$entry = ( new Held( new State() ) )->all()[0];
			$this->assertSame(
				array(
					'input_1_3' => 'Sam',
					'input_2'   => 'sam@example.com',
				),
				$entry['data']
			);
			$this->assertSame( 'sam@example.com', $entry['email'] );

			$this->assertTrue( $this->adapter()->replay( null, $entry ) );
			$this->assertSame( array( 4, $entry['data'] ), \GFAPI::$submitted[0] );
		}

		public function test_a_form_with_a_password_or_payment_field_is_not_kept(): void {
			foreach ( array( 'password', 'creditcard', 'fileupload', 'captcha', 'page' ) as $type ) {
				\GFAPI::$form['fields'] = array( array( 'type' => 'email' ), array( 'type' => $type ) );
				$this->assertNull( $this->adapter()->capture( null ), $type );
			}
			$this->assertSame( array(), ( new Held( new State() ) )->all() );
		}

		public function test_ajax_and_save_for_later_posts_are_refused_as_before(): void {
			$_POST['gform_ajax'] = 'form_id=4';
			$this->assertNull( $this->adapter()->capture( null ) );

			unset( $_POST['gform_ajax'] );
			$_POST['gform_save'] = '1';
			$this->assertNull( $this->adapter()->capture( null ) );
		}

		public function test_an_entry_the_form_rejects_is_dropped(): void {
			\GFAPI::$result = array( 'is_valid' => false );

			$this->assertFalse(
				$this->adapter()->replay(
					null,
					array(
						'type' => 'gravityforms',
						'form' => 4,
						'data' => array(),
					)
				)
			);
		}
	}
}
