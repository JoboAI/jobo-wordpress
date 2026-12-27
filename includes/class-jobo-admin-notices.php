<?php
/**
 * Admin notices for sync failures, and the outcome of an action an admin just
 * ran from the settings screen.
 *
 * Sync runs unattended under WP-Cron, so a failure has to surface somewhere the
 * site owner will actually see it. Billing and auth failures get their own
 * wording and a direct link, because "sync failed" is not actionable and
 * "you're out of credits, top up here" is.
 *
 * @package Jobo_Jobs
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

class Jobo_Admin_Notices {

	/** Per-user transient: the outcome of the action that user just ran. */
	const RESULT_TRANSIENT = 'jobo_jobs_result_';

	/** The outcomes the settings screen has a message for. */
	const RESULTS = array( 'synced', 'resynced', 'failed', 'busy', 'connected', 'disconnected', 'disconnected_here', 'signin_failed' );

	/** @var Jobo_State */
	private $state;

	/**
	 * Remember the outcome of an action for the admin who ran it, until the
	 * settings screen they are redirected to shows it. It is stored on this
	 * site and not passed in the address, so the settings screen reads nothing
	 * from the request.
	 *
	 * @param int               $user_id The admin who ran the action.
	 * @param string            $result  One of self::RESULTS.
	 * @param array<string,int> $counts  Jobs created, updated and expired, for a sync.
	 */
	public static function remember_result( int $user_id, string $result, array $counts = array() ): void {
		set_transient(
			self::RESULT_TRANSIENT . $user_id,
			array(
				'result'  => $result,
				'created' => (int) ( $counts['created'] ?? 0 ),
				'updated' => (int) ( $counts['updated'] ?? 0 ),
				'expired' => (int) ( $counts['expired'] ?? 0 ),
			),
			MINUTE_IN_SECONDS
		);
	}

	/**
	 * This user's remembered outcome, shown once: reading it forgets it.
	 *
	 * @return array{result:string,created:int,updated:int,expired:int} `result` is '' when there is none.
	 */
	public static function take_result( int $user_id ): array {
		$none   = array(
			'result'  => '',
			'created' => 0,
			'updated' => 0,
			'expired' => 0,
		);
		$stored = get_transient( self::RESULT_TRANSIENT . $user_id );

		if ( false === $stored ) {
			return $none;
		}

		delete_transient( self::RESULT_TRANSIENT . $user_id );

		if ( ! is_array( $stored ) || ! isset( $stored['result'] ) || ! in_array( $stored['result'], self::RESULTS, true ) ) {
			return $none;
		}

		return array(
			'result'  => (string) $stored['result'],
			'created' => max( 0, (int) ( $stored['created'] ?? 0 ) ),
			'updated' => max( 0, (int) ( $stored['updated'] ?? 0 ) ),
			'expired' => max( 0, (int) ( $stored['expired'] ?? 0 ) ),
		);
	}

	public function __construct( Jobo_State $state ) {
		$this->state = $state;
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$status  = (string) $this->state->get( 'last_sync_status', '' );
		$message = (string) $this->state->get( 'last_error', '' );

		if ( 'error' !== $status || '' === $message ) {
			return;
		}

		// The settings screen shows the failure itself.
		$screen = get_current_screen();
		if ( $screen && 'settings_page_' . Jobo_Plugin::PAGE_SLUG === $screen->id ) {
			return;
		}

		$settings_url = Jobo_Plugin::settings_url();

		printf(
			'<div class="notice notice-error"><p><strong>%s</strong> %s</p><p>%s</p></div>',
			esc_html__( 'Jobo Jobs:', 'jobo-job-board' ),
			esc_html( $message ),
			wp_kses_post(
				sprintf(
					/* translators: 1: settings page URL, 2: Jobo dashboard URL. */
					__( '<a href="%1$s">Review your Jobo settings</a> or <a href="%2$s" target="_blank" rel="noopener">check your balance and API key</a>.', 'jobo-job-board' ),
					esc_url( $settings_url ),
					'https://enterprise.jobo.world/api-keys?src=wordpress'
				)
			)
		);
	}
}
