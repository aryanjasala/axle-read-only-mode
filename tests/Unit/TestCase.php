<?php
/**
 * Base class for unit tests.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

/**
 * Sets up Brain Monkey around every test, with translation and escaping
 * functions returning their input.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * Options returned by get_option(), keyed by name.
	 *
	 * @var array<string, mixed>
	 */
	protected $options = array();

	/**
	 * Network (site) options returned by get_site_option(), keyed by name.
	 *
	 * @var array<string, mixed>
	 */
	protected $site_options = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'wp_kses' )->returnArg();

		$this->options      = array();
		$this->site_options = array();
		\WP_Query::$queue = array();
		\WP_Query::$made  = array();
		Functions\when( 'get_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->options[ $name ] );
				return true;
			}
		);
		Functions\when( 'get_site_option' )->alias(
			function ( $name, $default = false ) {
				return array_key_exists( $name, $this->site_options ) ? $this->site_options[ $name ] : $default;
			}
		);
		Functions\when( 'update_site_option' )->alias(
			function ( $name, $value ) {
				$this->site_options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_site_option' )->alias(
			function ( $name ) {
				unset( $this->site_options[ $name ] );
				return true;
			}
		);
		Functions\when( 'add_site_option' )->alias(
			function ( $name, $value = '' ) {
				if ( array_key_exists( $name, $this->site_options ) ) {
					return false;
				}
				$this->site_options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'add_option' )->alias(
			function ( $name, $value = '' ) {
				if ( array_key_exists( $name, $this->options ) ) {
					return false;
				}
				$this->options[ $name ] = $value;
				return true;
			}
		);

		// No persistent object cache, so counts go straight to the options, through the database.
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		$GLOBALS['wpdb'] = $this->database();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A stand-in for $wpdb that runs the one query Tally sends, `option_value + n`, on the test's options.
	 *
	 * @return object
	 */
	protected function database() {
		return new class(
			function ( string $name, int $count ): int {
				if ( ! array_key_exists( $name, $this->options ) ) {
					return 0;
				}
				$this->options[ $name ] = (string) ( (int) $this->options[ $name ] + $count );
				return 1;
			},
			function ( string $op, array $args ) {
				$name = (string) $args[0];
				if ( 'get' === $op ) {
					return array_key_exists( $name, $this->options ) ? (string) $this->options[ $name ] : null;
				}
				if ( 'insert' === $op ) {
					if ( array_key_exists( $name, $this->options ) ) {
						return 0;
					}
					$this->options[ $name ] = (string) $args[1];
					return 1;
				}
				if ( array_key_exists( $name, $this->options ) && ( ! isset( $args[1] ) || (string) $this->options[ $name ] === (string) $args[1] ) ) {
					unset( $this->options[ $name ] );
					return 1;
				}
				return 0;
			}
		) {
			/**
			 * Options table name.
			 *
			 * @var string
			 */
			public $options = 'wp_options';

			/**
			 * Post meta table name.
			 *
			 * @var string
			 */
			public $postmeta = 'wp_postmeta';

			/**
			 * Adds to an option.
			 *
			 * @var callable
			 */
			private $add;

			/**
			 * Inserts, reads and deletes a single option row.
			 *
			 * @var callable
			 */
			private $row;

			public function __construct( callable $add, callable $row ) {
				$this->add = $add;
				$this->row = $row;
			}

			public function prepare( $query, ...$args ) {
				return array( $query, $args );
			}

			public function get_results() {
				return array();
			}

			public function query( $prepared ) {
				if ( is_array( $prepared ) && false !== strpos( $prepared[0], 'option_value + %d' ) ) {
					return ( $this->add )( (string) $prepared[1][1], (int) $prepared[1][0] );
				}

				if ( is_array( $prepared ) && 0 === strpos( $prepared[0], 'INSERT IGNORE' ) ) {
					return ( $this->row )( 'insert', $prepared[1] );
				}

				if ( is_array( $prepared ) && 0 === strpos( $prepared[0], 'DELETE FROM' ) ) {
					return ( $this->row )( 'delete', $prepared[1] );
				}

				return 0;
			}

			public function get_var( $prepared ) {
				return ( $this->row )( 'get', $prepared[1] );
			}
		};
	}
}
