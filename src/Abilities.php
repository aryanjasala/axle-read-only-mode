<?php
/**
 * Abilities: what a freeze covers, for AI agents and other Abilities API clients.
 *
 * @package AryanX\Axle\ReadOnlyMode
 */

namespace AryanX\Axle\ReadOnlyMode;

use AryanX\Axle\ReadOnlyMode\Admin\ToolsPage;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Axle Read-Only Mode's read-only abilities, and keeps other abilities from writing during a freeze.
 *
 * Abilities are the WordPress 6.9+ way to describe what a site can do, with
 * input and output schemas and a permission check, so AI agents (through the
 * MCP adapter) and the REST API can discover and run them. On older WordPress
 * nothing here runs.
 *
 * Every ability registered here only reads: the freeze status, the planned
 * freezes and the allow-list. None returns people's names or what they did.
 * Freezing, unfreezing, extending and planning, the check before a freeze and
 * the list of blocked changes are in wp-admin and WP-CLI.
 *
 * During a freeze, every ability that is not read-only is refused, from any
 * plugin, wherever it is called from, WP-CLI included, because agents call
 * abilities over WP-CLI too. WordPress 7.1 and later check through the
 * `wp_pre_execute_ability` filter; 6.9 and 7.0 through a wrapper around each
 * ability's callback.
 */
final class Abilities implements Service {

	public const CATEGORY = 'axle-read-only-mode';

	/**
	 * The freeze state.
	 *
	 * @var State
	 */
	private State $state;

	/**
	 * What the freeze stopped.
	 *
	 * @var BlockedLog
	 */
	private BlockedLog $log;

	/**
	 * Planned freezes.
	 *
	 * @var Planner|null
	 */
	private ?Planner $planner;

	/**
	 * Sets up the abilities.
	 *
	 * @param State        $state   The freeze state.
	 * @param BlockedLog   $log     What the freeze stopped.
	 * @param Planner|null $planner Planned freezes.
	 */
	public function __construct( State $state, BlockedLog $log, ?Planner $planner = null ) {
		$this->planner = $planner;
		$this->state   = $state;
		$this->log     = $log;
	}

	/**
	 * Hooks into the Abilities API when WordPress has it.
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
		add_filter( 'wp_pre_execute_ability', array( $this, 'gate' ), 10, 3 );
		add_filter( 'wp_register_ability_args', array( $this, 'gate_on_register' ), 10, 2 );
	}

	/**
	 * Registers the Axle Read-Only Mode category.
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Axle Read-Only Mode', 'axle-read-only-mode' ),
				'description' => __( 'Whether the site is read-only for a migration or deploy, which freezes are planned, and what keeps working during one.', 'axle-read-only-mode' ),
			)
		);
	}

	/**
	 * Registers the abilities. Each one only reads.
	 */
	public function register_abilities(): void {
		$can_manage = static function (): bool {
			return current_user_can( ToolsPage::capability() );
		};

		$this->ability(
			'get-status',
			__( 'Get freeze status', 'axle-read-only-mode' ),
			__( 'Whether the site is frozen right now, until when and why. Check this before changing content during a migration or deploy.', 'axle-read-only-mode' ),
			array(),
			$this->status_schema(),
			array( $this, 'get_status' ),
			static function (): bool {
				return current_user_can( 'edit_posts' );
			},
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);

		if ( $this->planner ) {
			$this->ability(
				'list-plans',
				__( 'List planned freezes', 'axle-read-only-mode' ),
				__( 'The freezes planned for later: when each starts, how long it lasts, what it covers, and whether it repeats every week.', 'axle-read-only-mode' ),
				array(),
				array(
					'type'  => 'array',
					'items' => $this->plan_schema(),
				),
				array( $this, 'list_plans' ),
				$can_manage,
				array(
					'readonly'   => true,
					'idempotent' => true,
				)
			);
		}

		$this->ability(
			'get-allow-list',
			__( 'List what keeps working during a freeze', 'axle-read-only-mode' ),
			__( 'The allow-list in the settings: REST route prefixes, front-end paths and query arguments, ajax actions and users that keep working while the site is frozen. Read-only: changing the list is left to people, because it loosens the freeze.', 'axle-read-only-mode' ),
			array(),
			array(
				'type'       => 'object',
				'properties' => array(
					'rest'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'paths' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'ajax'  => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'users' => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'description' => 'User IDs.',
					),
				),
			),
			array( $this, 'get_allow_list' ),
			$can_manage,
			array(
				'readonly'   => true,
				'idempotent' => true,
			)
		);
	}

	/**
	 * Ability: the freeze status.
	 *
	 * @return array
	 */
	public function get_status(): array {
		$state = $this->state->all();
		$end   = (int) $state['end'];

		return array(
			'frozen'             => $this->state->is_frozen(),
			'scheduled'          => $this->state->is_scheduled(),
			'source'             => $this->state->source(),
			'start'              => $state['start'] ? gmdate( 'c', (int) $state['start'] ) : '',
			'end'                => $end ? gmdate( 'c', $end ) : '',
			'seconds_left'       => $this->state->remaining(),
			'reason'             => (string) $state['reason'],
			'visitors_paused'    => (bool) $state['visitors'],
			'cron_paused'        => (bool) $state['cron'],
			'scope'              => $this->state->scope(),
			'forced_by_constant' => $this->state->forced_by_constant(),
			'blocked'            => $this->log->count( $this->state->log_since() ),
			'until_green'        => $this->state->waits_for_green(),
			'green_status'       => $this->state->green_status(),
			'green_deadline'     => $this->state->waits_for_green() ? gmdate( 'c', (int) $state['green_deadline'] ) : '',
			'green_run'          => $this->state->waits_for_green() ? (int) ( $state['green_run']['id'] ?? 0 ) : 0,
			'green_verdict'      => $this->state->waits_for_green() ? (string) ( $state['green_run']['verdict'] ?? '' ) : '',
		);
	}

	/**
	 * The output schema of one planned freeze.
	 *
	 * @return array
	 */
	private function plan_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'      => array( 'type' => 'string' ),
				'start'   => array(
					'type'        => 'string',
					'description' => 'ISO 8601, UTC. The next time it starts.',
				),
				'minutes' => array( 'type' => 'integer' ),
				'scope'   => array( 'type' => 'string' ),
				'reason'  => array( 'type' => 'string' ),
				'days'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer' ),
				),
				'lead'    => array( 'type' => 'integer' ),
				'email'   => array( 'type' => 'boolean' ),
			),
		);
	}

	/**
	 * One plan, as the abilities return it.
	 *
	 * @param array $plan Plan.
	 * @return array
	 */
	private function plan_output( array $plan ): array {
		return array(
			'id'      => (string) $plan['id'],
			'start'   => gmdate( 'c', (int) $plan['start'] ),
			'minutes' => (int) $plan['minutes'],
			'scope'   => (string) $plan['area'],
			'reason'  => (string) $plan['reason'],
			'days'    => array_map( 'intval', (array) $plan['days'] ),
			'lead'    => Planner::lead_minutes( $plan ),
			'email'   => (bool) $plan['email'],
		);
	}

	/**
	 * Ability: the planned freezes.
	 *
	 * @return array
	 */
	public function list_plans(): array {
		return $this->planner ? array_values( array_map( array( $this, 'plan_output' ), $this->planner->all() ) ) : array();
	}

	/**
	 * Ability: the allow-list in force on this site.
	 *
	 * @return array
	 */
	public function get_allow_list(): array {
		$list = $this->state->allow_list();

		return array(
			'rest'  => array_map( 'strval', $list->entries( 'rest' ) ),
			'paths' => array_map( 'strval', $list->entries( 'paths' ) ),
			'ajax'  => $list->ajax_actions(),
			'users' => array_map( 'intval', $list->entries( 'users' ) ),
		);
	}

	/**
	 * Refuses abilities that write while the site is frozen.
	 *
	 * @param mixed  $pre          Default sentinel; anything else short-circuits.
	 * @param string $ability_name Ability being run.
	 * @param mixed  $input        Its input.
	 * @return mixed
	 */
	public function gate( $pre, $ability_name, $input ) {
		$name = (string) $ability_name;

		if ( ! $this->state->is_frozen() || $this->state->can_bypass() ) {
			return $pre;
		}

		/**
		 * Filters the abilities that only run other abilities, such as the MCP
		 * adapter's execute tool. They are let through, because the ability they
		 * run comes through this check itself.
		 *
		 * @param string[] $abilities Ability names. Default mcp-adapter/execute-ability.
		 */
		if ( in_array( $name, (array) apply_filters( 'axle_read_only_mode_dispatch_abilities', array( 'mcp-adapter/execute-ability' ) ), true ) ) {
			return $pre;
		}

		// A freeze that does not cover this ability's area leaves it alone, and does not log it.
		$area = Scopes::ability_area( $name );
		if ( ! $this->state->freezes( $area ) ) {
			return $pre;
		}

		$ability     = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		$annotations = $ability ? (array) ( $ability->get_meta()['annotations'] ?? array() ) : array();
		if ( ! empty( $annotations['readonly'] ) ) {
			return $pre;
		}

		/**
		 * Filters whether an ability that writes may run during a freeze.
		 *
		 * @param bool   $allow        Default false.
		 * @param string $ability_name Ability being run.
		 * @param mixed  $input        Its input.
		 */
		if ( apply_filters( 'axle_read_only_mode_allow_ability', false, $name, $input ) ) {
			return $pre;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Our own hook, documented in Guards/Blocker.php.
		do_action( 'axle_read_only_mode_blocked', 'ability ' . $name, 'ability', get_current_user_id(), $area );
		$this->log->add( 'ability ' . $name, 'ability', $this->state->log_since(), $area );

		return new \WP_Error( 'axle_read_only_mode', $this->state->message(), array( 'status' => 423 ) );
	}

	/**
	 * Runs the freeze check inside each ability on WordPress 6.9 and 7.0.
	 *
	 * Those versions have no `wp_pre_execute_ability` filter, so the ability's
	 * own callback asks gate() first. On 7.1 and later the filter does it and
	 * this leaves abilities alone. `WP_Filter_Sentinel` arrived with the filter.
	 *
	 * @param mixed  $args Ability arguments.
	 * @param string $name Ability name.
	 * @return mixed
	 */
	public function gate_on_register( $args, $name ) {
		if ( class_exists( 'WP_Filter_Sentinel' ) || ! is_array( $args ) || ! isset( $args['execute_callback'] ) || ! is_callable( $args['execute_callback'] ) ) {
			return $args;
		}

		$execute                  = $args['execute_callback'];
		$args['execute_callback'] = function ( $input = null ) use ( $execute, $name ) {
			$refused = $this->gate( null, $name, $input );
			if ( is_wp_error( $refused ) ) {
				return $refused;
			}

			// Core passes no argument when there is no input, so neither does this.
			return null === $input ? $execute() : $execute( $input );
		};

		return $args;
	}

	/**
	 * Registers one ability in the Axle Read-Only Mode category.
	 *
	 * @param string   $name        Name without the namespace.
	 * @param string   $label       Label.
	 * @param string   $description What it does, for people and agents.
	 * @param array    $input       Input schema, or empty for none.
	 * @param array    $output      Output schema.
	 * @param callable $execute     Execute callback.
	 * @param callable $permission  Permission callback.
	 * @param array    $annotations readonly, destructive, idempotent.
	 */
	private function ability( string $name, string $label, string $description, array $input, array $output, callable $execute, callable $permission, array $annotations ): void {
		$args = array(
			'label'               => $label,
			'description'         => $description,
			'category'            => self::CATEGORY,
			'output_schema'       => $output,
			'execute_callback'    => $execute,
			'permission_callback' => $permission,
			'meta'                => array(
				'annotations'  => $annotations,
				'show_in_rest' => true,
				// Clients such as the MCP adapter only list abilities marked public:
				// `public` from WordPress 7.1, `mcp.public` for the adapter on 6.9 and 7.0.
				'public'       => true,
				'mcp'          => array( 'public' => true ),
			),
		);
		if ( $input ) {
			$args['input_schema'] = $input;
		}

		wp_register_ability( self::CATEGORY . '/' . $name, $args );
	}

	/**
	 * Output schema of the freeze status.
	 *
	 * @return array
	 */
	private function status_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'frozen'             => array( 'type' => 'boolean' ),
				'scheduled'          => array( 'type' => 'boolean' ),
				'start'              => array(
					'type'        => 'string',
					'description' => 'ISO 8601, UTC.',
				),
				'end'                => array(
					'type'        => 'string',
					'description' => 'ISO 8601, UTC. Empty when the freeze has no end time.',
				),
				'seconds_left'       => array( 'type' => 'integer' ),
				'reason'             => array( 'type' => 'string' ),
				'visitors_paused'    => array( 'type' => 'boolean' ),
				'cron_paused'        => array( 'type' => 'boolean' ),
				'scope'              => array(
					'type'        => 'string',
					'description' => 'What the freeze covers: all, content or code.',
				),
				'forced_by_constant' => array( 'type' => 'boolean' ),
				'source'             => array(
					'type'        => 'string',
					'description' => 'What holds the site frozen: site, network (a multisite network freeze) or constant (wp-config.php). Empty when it is not frozen.',
				),
				'blocked'            => array( 'type' => 'integer' ),
				'until_green'        => array(
					'type'        => 'boolean',
					'description' => 'Whether the freeze ends when the smoke test passes.',
				),
				'green_status'       => array(
					'type'        => 'string',
					'description' => 'For a freeze that waits for the smoke test: waiting (no result yet) or failed (the last run was not green). Empty otherwise.',
				),
				'green_deadline'     => array(
					'type'        => 'string',
					'description' => 'ISO 8601, UTC. The hard limit: the freeze ends here even without a green run.',
				),
				'green_run'          => array(
					'type'        => 'integer',
					'description' => 'ID of the last smoke test run that finished and was not green. 0 when there is none.',
				),
				'green_verdict'      => array( 'type' => 'string' ),
			),
		);
	}
}
