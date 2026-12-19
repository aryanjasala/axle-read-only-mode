<?php
/**
 * Tests for the read-only abilities and the freeze check inside abilities on WordPress 6.9 and 7.0.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode\Tests\Unit;

use AryanX\Axle\ReadOnlyMode\Abilities;
use AryanX\Axle\ReadOnlyMode\BlockedLog;
use AryanX\Axle\ReadOnlyMode\Freezer;
use AryanX\Axle\ReadOnlyMode\History;
use AryanX\Axle\ReadOnlyMode\Planner;
use AryanX\Axle\ReadOnlyMode\State;
use Brain\Monkey\Functions;

final class AbilitiesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'wp_date' )->justReturn( '14:30' );
		Functions\when( 'is_wp_error' )->alias(
			static function ( $thing ) {
				return $thing instanceof \WP_Error;
			}
		);
		$this->options['time_format'] = 'H:i';
	}

	private function freeze(): void {
		$this->options[ State::OPTION ] = array(
			'active' => true,
			'start'  => time() - 60,
			'end'    => time() + 600,
		);
	}

	/**
	 * Registers an ability through the wrapper, the way WordPress 6.9 would.
	 *
	 * @param string $name     Ability name.
	 * @param bool   $readonly Whether the ability only reads.
	 * @return callable The execute callback WordPress would keep.
	 */
	private function register( string $name, bool $readonly ): callable {
		Functions\when( 'wp_get_ability' )->justReturn(
			new class( $readonly ) {
				/** @var bool */
				private $readonly;

				public function __construct( bool $readonly ) {
					$this->readonly = $readonly;
				}

				public function get_meta(): array {
					return array( 'annotations' => array( 'readonly' => $this->readonly ) );
				}
			}
		);

		$log     = new BlockedLog( new History() );
		$args    = ( new Abilities( new State(), $log ) )->gate_on_register(
			array(
				'execute_callback' => static function ( $input = null ) {
					return null === $input ? 'ran' : 'ran with ' . $input['id'];
				},
			),
			$name
		);

		return $args['execute_callback'];
	}

	public function test_an_ability_that_writes_is_refused_and_logged_during_a_freeze(): void {
		$this->freeze();
		$result = $this->register( 'e2e/write', false )( array( 'id' => 7 ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'axle_read_only_mode', $result->get_error_code() );
		$this->assertSame( 'ability e2e/write', $this->options[ BlockedLog::OPTION ][0]['where'] );
	}

	public function test_read_only_abilities_still_run_during_a_freeze(): void {
		$this->freeze();

		$this->assertSame( 'ran', $this->register( 'e2e/read', true )() );
		$this->assertSame( 'ran with 7', $this->register( 'e2e/read', true )( array( 'id' => 7 ) ) );
		$this->assertSame( 'ran', $this->register( 'axle-read-only-mode/get-status', true )() );
	}

	public function test_an_ability_that_writes_in_our_own_category_gets_no_pass_during_a_freeze(): void {
		$this->freeze();

		$this->assertInstanceOf( \WP_Error::class, $this->register( 'axle-read-only-mode/unfreeze', false )() );
	}

	public function test_abilities_that_write_run_when_the_site_is_not_frozen(): void {
		$this->assertSame( 'ran with 7', $this->register( 'e2e/write', false )( array( 'id' => 7 ) ) );
	}

	/**
	 * Abilities with a planner, the way the plugin builds them.
	 *
	 * @return Abilities
	 */
	private function plan_abilities(): Abilities {
		$history = new History();
		$state   = new State();
		$log     = new BlockedLog( $history );
		$freezer = new Freezer( $state, $log, $history );

		return new Abilities( $state, $log, Planner::for_site( $freezer, $state ) );
	}

	public function test_only_read_only_abilities_are_registered(): void {
		$registered = array();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_register_ability' )->alias(
			static function ( string $name, array $args ) use ( &$registered ): void {
				$registered[ $name ] = $args;
			}
		);

		$this->plan_abilities()->register_abilities();
		$names = array_keys( $registered );
		sort( $names );

		$this->assertSame(
			array(
				'axle-read-only-mode/get-allow-list',
				'axle-read-only-mode/get-status',
				'axle-read-only-mode/list-plans',
			),
			$names
		);

		foreach ( $registered as $name => $args ) {
			$this->assertTrue( $args['meta']['annotations']['readonly'], $name . ' only reads.' );
			$this->assertIsCallable( $args['permission_callback'], $name . ' checks a capability.' );
		}
	}

	public function test_list_plans_returns_the_planned_freezes(): void {
		$abilities = $this->plan_abilities();
		$this->options['axle_read_only_mode_plans'] = array(
			array(
				'id'      => 'plan0001',
				'start'   => time() + 2 * HOUR_IN_SECONDS,
				'minutes' => 30,
				'area'    => 'content',
				'days'    => array( 1, 4 ),
			),
		);

		$plans = $abilities->list_plans();

		$this->assertCount( 1, $plans );
		$this->assertSame( 'plan0001', $plans[0]['id'] );
		$this->assertSame( 'content', $plans[0]['scope'] );
		$this->assertSame( array( 1, 4 ), $plans[0]['days'] );
	}
}
