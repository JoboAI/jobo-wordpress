<?php
/**
 * Plugin bootstrap: hooks, cron scheduling and the settings screen.
 *
 * @package Jobo_Jobs
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

class Jobo_Plugin {

	const ACTION_SYNC_NOW = 'jobo_jobs_sync_now';
	const ACTION_RESYNC   = 'jobo_jobs_full_resync';

	/** The settings screen's page slug, under Settings. */
	const PAGE_SLUG = 'jobo-job-board';

	/** @var Jobo_State */
	private $state;

	/** @var Jobo_Settings */
	private $settings;

	/** @var Jobo_Sync */
	private $sync;

	/** @var string Hook suffix of the settings page, for scoped enqueueing. */
	private $page_hook = '';

	public function __construct() {
		$this->state    = new Jobo_State();
		$this->settings = new Jobo_Settings();
		$this->sync     = new Jobo_Sync( $this->state );
	}

	public function boot(): void {
		add_action( 'init', array( 'Jobo_CPT_Target', 'register_post_type' ) );
		Jobo_CPT_Target::register_front_end();
		add_action( 'admin_init', array( $this->settings, 'register' ) );
		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
		add_action( 'admin_notices', array( new Jobo_Admin_Notices( $this->state ), 'render' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

		Jobo_Ajax::register();
		Jobo_OAuth::register();

		add_action( Jobo_Sync::CRON_HOOK, array( $this, 'run_scheduled_sync' ) );
		add_action( 'admin_post_' . self::ACTION_SYNC_NOW, array( $this, 'handle_sync_now' ) );
		add_action( 'admin_post_' . self::ACTION_RESYNC, array( $this, 'handle_full_resync' ) );

		// Keep the cron schedule aligned with the configured interval. The
		// event stays scheduled while scheduled sync is off; each run then
		// returns at once (see Jobo_Sync::run()).
		add_action( 'update_option_' . Jobo_Settings::OPTION_NAME, array( $this, 'reschedule' ) );
	}

	public static function on_activate(): void {
		Jobo_CPT_Target::register_post_type();
		flush_rewrite_rules();

		if ( ! wp_next_scheduled( Jobo_Sync::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, (string) Jobo_Settings::value( 'sync_interval', 'hourly' ), Jobo_Sync::CRON_HOOK );
		}
	}

	public static function on_deactivate(): void {
		wp_clear_scheduled_hook( Jobo_Sync::CRON_HOOK );
		flush_rewrite_rules();
	}

	public function reschedule(): void {
		wp_clear_scheduled_hook( Jobo_Sync::CRON_HOOK );
		wp_schedule_event( time() + MINUTE_IN_SECONDS, (string) Jobo_Settings::value( 'sync_interval', 'hourly' ), Jobo_Sync::CRON_HOOK );
	}

	public function run_scheduled_sync(): void {
		$this->sync->run();
	}

	public function add_settings_page(): void {
		$hook = add_options_page(
			__( 'Jobo Jobs', 'jobo-job-board' ),
			__( 'Jobo Jobs', 'jobo-job-board' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_settings_page' )
		);

		$this->page_hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Styles and behaviour for the settings screen only — every other admin
	 * page is left untouched.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		if ( '' === $this->page_hook || $hook_suffix !== $this->page_hook ) {
			return;
		}

		wp_enqueue_style( 'jobo-jobs-tokens', plugins_url( 'assets/tokens.css', JOBO_JOBS_FILE ), array(), JOBO_JOBS_VERSION );
		wp_enqueue_style( 'jobo-jobs-combobox', plugins_url( 'assets/combobox.css', JOBO_JOBS_FILE ), array( 'jobo-jobs-tokens' ), JOBO_JOBS_VERSION );
		wp_enqueue_style( 'jobo-jobs-admin', plugins_url( 'assets/admin.css', JOBO_JOBS_FILE ), array( 'jobo-jobs-tokens', 'jobo-jobs-combobox' ), JOBO_JOBS_VERSION );

		wp_enqueue_script( 'jobo-jobs-combobox', plugins_url( 'assets/combobox.js', JOBO_JOBS_FILE ), array(), JOBO_JOBS_VERSION, true );
		wp_enqueue_script( 'jobo-jobs-admin', plugins_url( 'assets/admin.js', JOBO_JOBS_FILE ), array( 'jobo-jobs-combobox' ), JOBO_JOBS_VERSION, true );

		$settings = Jobo_Settings::get();

		$location_lines = array_values(
			array_filter(
				array_map( 'trim', preg_split( '/\r\n|\r|\n/', (string) $settings['locations'] ) ?: array() ),
				'strlen'
			)
		);

		$config = array(
			'nonce'          => wp_create_nonce( Jobo_Ajax::NONCE_ACTION ),
			'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
			// The client's pattern without its delimiters, ready for `new RegExp`.
			'keyPattern'     => trim( Jobo_Client::KEY_PATTERN, '/' ),
			'enums'          => array(
				'work_models'       => Jobo_Settings::WORK_MODELS,
				'employment_types'  => Jobo_Settings::EMPLOYMENT_TYPES,
				'experience_levels' => Jobo_Settings::EXPERIENCE_LEVELS,
			),
			'savedLocations' => $location_lines,
			'savedSources'   => array_values( (array) $settings['sources'] ),
			// Without a key no field has suggestions, which is not "no matches".
			'connected'      => '' !== (string) $settings['api_key'],
			'languages'      => array_map(
				static function ( $code, $name ) {
					return array(
						'code' => $code,
						'name' => $name,
					);
				},
				array_keys( Jobo_Settings::LANGUAGES ),
				array_values( Jobo_Settings::LANGUAGES )
			),
			'i18n'           => array(
				'locationsPlaceholder' => __( 'Search for a city, region or country', 'jobo-job-board' ),
				'locationsAriaLabel'   => __( 'Locations', 'jobo-job-board' ),
				'sourcesPlaceholder'   => __( 'Type to filter sources, for example greenhouse', 'jobo-job-board' ),
				'sourcesAriaLabel'     => __( 'Sources', 'jobo-job-board' ),
				'noMatches'            => __( 'No matches', 'jobo-job-board' ),
				'connectFirst'         => __( 'Connect this site to Jobo to see suggestions', 'jobo-job-board' ),
				'syncing'              => __( 'Syncing…', 'jobo-job-board' ),
				'connected'            => __( 'Connected', 'jobo-job-board' ),
				/* translators: 1: wallet balance in dollars, 2: credit count. */
				'connectedCredits'     => __( 'Connected. Wallet balance: $%1$s (%2$s credits)', 'jobo-job-board' ),
				'connectionFailed'     => __( 'The connection test failed.', 'jobo-job-board' ),
				/* translators: %d: HTTP status code. */
				'requestFailed'        => __( 'The request failed (HTTP %d).', 'jobo-job-board' ),
			),
		);

		wp_add_inline_script( 'jobo-jobs-admin', 'var joboAdmin = ' . (string) wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * "Sync now": an explicit request, so it runs whether or not scheduled
	 * sync is on. Like every action this plugin handles, it checks its nonce
	 * and the manage_options capability before doing anything.
	 */
	public function handle_sync_now(): void {
		check_admin_referer( self::ACTION_SYNC_NOW );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'jobo-job-board' ) );
		}

		$summary = $this->sync->run( true );

		$this->redirect_back(
			self::result_for( $summary, 'synced' ),
			array(
				'created' => (int) $summary['created'],
				'updated' => (int) $summary['updated'],
				'expired' => (int) $summary['expired'],
			)
		);
	}

	/**
	 * "Resync everything". The scan is reset inside the run, under its lock,
	 * so it cannot pull the cursor from under a run already in progress.
	 */
	public function handle_full_resync(): void {
		check_admin_referer( self::ACTION_RESYNC );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'jobo-job-board' ) );
		}

		$summary = $this->sync->run( true, true );

		$this->redirect_back(
			self::result_for( $summary, 'resynced' ),
			array(
				'created' => (int) $summary['created'],
				'updated' => (int) $summary['updated'],
			)
		);
	}

	/**
	 * The result notice a manual run redirects to.
	 *
	 * @param array<string,mixed> $summary Jobo_Sync::run() summary.
	 * @param string              $success Result for a run that completed.
	 */
	private static function result_for( array $summary, string $success ): string {
		if ( 'ok' === $summary['status'] ) {
			return $success;
		}
		if ( 'skipped' === $summary['status'] && 'locked' === $summary['reason'] ) {
			return 'busy';
		}
		return 'failed';
	}

	/**
	 * Back to the settings screen, which shows the outcome once.
	 *
	 * @param array<string,int> $counts Jobs created, updated and expired.
	 */
	private function redirect_back( string $result, array $counts = array() ): void {
		Jobo_Admin_Notices::remember_result( get_current_user_id(), $result, $counts );

		wp_safe_redirect( self::settings_url() );
		exit;
	}

	/**
	 * The address of the settings screen.
	 */
	public static function settings_url(): string {
		return admin_url( 'options-general.php?page=' . self::PAGE_SLUG );
	}

	public function render_settings_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = Jobo_Settings::get();
		$state    = $this->state->all();
		$target   = $this->sync->resolve_target();
		$has_key  = '' !== $settings['api_key'];
		$sync_on  = ! empty( $settings['sync_enabled'] );

		// Whether sign-in is offered, whether the saved key came from one, and
		// the message of a sign-in that just failed.
		$connection   = Jobo_OAuth::status();
		$signin_error = Jobo_OAuth::take_notice( get_current_user_id() );

		// The outcome of the action this admin just ran, if any. It is kept on
		// this site for that user, not passed in the address.
		$outcome = Jobo_Admin_Notices::take_result( get_current_user_id() );

		require JOBO_JOBS_DIR . 'views/settings-page.php';
	}
}
