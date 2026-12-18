<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SMTTOOL_GDI_Cron {

	const HOOK = 'smttool_gdi_cron_event';
	const BATCH_HOOK = 'smttool_gdi_cron_batch_event';
	const SCHEDULE = 'smttool_gdi_every_five_minutes';

	/* ============================================================
	   INIT
	============================================================ */
	public static function init() {

		// Custom intervals
		add_filter( 'cron_schedules', [ __CLASS__, 'add_intervals' ] );

		// Main cron hook
		add_action( self::HOOK, [ __CLASS__, 'run_scheduled_imports' ] );
		add_action( self::BATCH_HOOK, [ __CLASS__, 'run_scheduled_imports' ] );

		self::ensure_schedule();
	}

	/* ============================================================
	   CUSTOM CRON INTERVALS
	============================================================ */
	public static function add_intervals( $schedules ) {

		$schedules[ self::SCHEDULE ] = [
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 Minutes', 'smt-toolkit' ),
		];

		$schedules['weekly'] = [
			'interval' => WEEK_IN_SECONDS,
			'display'  => __( 'Once Weekly', 'smt-toolkit' ),
		];

		$schedules['monthly'] = [
			'interval' => MONTH_IN_SECONDS,
			'display'  => __( 'Once Monthly', 'smt-toolkit' ),
		];

		return $schedules;
	}

	/* ============================================================
	   MAIN CRON RUNNER
	============================================================ */
	public static function run_scheduled_imports() {

		// Module disabled
		if (function_exists('smttool_is_module_enabled') && !smttool_is_module_enabled('gdi')) {
			return;
		}

		require_once SMTTOOL_PATH . 'includes/modules/google-drive-importer/class-gdi-importer.php';

		if ( ! class_exists( 'SMTTOOL_GDI_Importer' ) ) {
			return;
		}

		$profiles = SMTTOOL_Data_Provider::get_gdi_profiles();
		if ( empty( $profiles ) ) {
			self::ensure_schedule();
			return;
		}

		SMTTOOL_GDI_Importer::log( 'CRON: checking import profiles' );

		foreach ( $profiles as $id => $p ) {

			$id = sanitize_key($id);
			$interval = (string) ( $p['interval'] ?? 'manual' );

			if ( empty( $id ) || $interval === 'manual' || $interval === '0' ) {
				continue;
			}

			// Check if should run now
			if ( ! self::should_run( $id, $interval ) ) {
				continue;
			}

			// Per-profile lock: prevents the WP-cron tick from racing an
			// AJAX/manual run or another cron trigger while they share the same
			// CSV cache and offsets. add_option() makes acquisition atomic.
			$lock_key = SMTTOOL_Concurrency::acquire( 'gdi-profile-' . $id, 1800 );
			if ( ! $lock_key ) continue;

			SMTTOOL_GDI_Importer::log(
				sprintf(
					'CRON: starting batch for profile "%s"',
					(string) ( $p['name'] ?? '#' . $id )
				)
			);

			try {
				$result = SMTTOOL_GDI_Importer::run_cron_batch( $id, 100 );
			} finally {
				SMTTOOL_Concurrency::release( $lock_key );
			}

			if ( in_array( $result['status'] ?? '', [ 'finished', 'finished_with_errors' ], true ) ) {

				SMTTOOL_GDI_Importer::log(
					sprintf(
						'CRON: profile "%s" finished',
						(string) ( $p['name'] ?? '#' . $id )
					)
				);

				SMTTOOL_Data_Provider::update_option( 'smttool_gdi_last_run_' . $id, time(), false );
				SMTTOOL_Data_Provider::update_option( 'smttool_gdi_last_status_' . $id, $result['status'] === 'finished' ? 'ok' : 'finished_with_errors', false );

			} elseif ( isset( $result['status'] ) && $result['status'] === 'continue' ) {

				SMTTOOL_GDI_Importer::log(
					sprintf(
						'CRON: profile "%s" will continue (%d / %d)',
						(string) ( $p['name'] ?? '#' . $id ),
						(int) ( $result['done'] ?? 0 ),
						(int) ( $result['total'] ?? 0 )
					)
				);

				SMTTOOL_Data_Provider::update_option( 'smttool_gdi_last_status_' . $id, 'running', false );
				if ( ! wp_next_scheduled( self::BATCH_HOOK ) ) {
					wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::BATCH_HOOK );
				}

			} elseif ( isset( $result['status'] ) && $result['status'] === 'skipped' ) {

				SMTTOOL_GDI_Importer::log(
					sprintf(
						'CRON: profile "%s" skipped (CSV unchanged)',
						(string) ( $p['name'] ?? '#' . $id )
					)
				);

				SMTTOOL_Data_Provider::update_option( 'smttool_gdi_last_run_' . $id, time(), false );
				SMTTOOL_Data_Provider::update_option( 'smttool_gdi_last_status_' . $id, 'skipped', false );

			} else {

				SMTTOOL_GDI_Importer::log(
					sprintf(
						'CRON: error in profile "%s"',
						(string) ( $p['name'] ?? '#' . $id )
					)
				);

				SMTTOOL_Data_Provider::update_option( 'smttool_gdi_last_status_' . $id, 'error', false );
			}
		}

		SMTTOOL_GDI_Importer::log( 'CRON finished' );
		self::ensure_schedule();
	}

	public static function ensure_schedule(): void {

		if ( self::has_auto_profiles() ) {
			$event = wp_get_scheduled_event( self::HOOK );
			if ( $event && ( $event->schedule ?? '' ) !== self::SCHEDULE ) {
				wp_clear_scheduled_hook( self::HOOK );
				$event = false;
			}
			if ( ! $event ) {
				wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
			}
			return;
		}

		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::BATCH_HOOK );
	}

	/* ============================================================
	   SHOULD PROFILE RUN NOW?
	============================================================ */
	protected static function should_run( string $profile_id, string $interval ): bool {

		$last = (int) SMTTOOL_Data_Provider::get_option( 'smttool_gdi_last_run_' . $profile_id, 0 );
		$now  = time();

		if ( $last <= 0 || $last > $now) {
			return true;
		}

		switch ( $interval ) {
			case 'daily':
				$gap = DAY_IN_SECONDS;
				break;

			case 'weekly':
				$gap = WEEK_IN_SECONDS;
				break;

			case 'monthly':
				$gap = MONTH_IN_SECONDS;
				break;

			default:
				return false; // manual / unknown
		}

		return ( $now - $last ) >= $gap;
	}

	/* ============================================================
	   TRIGGER FIRST RUN (CALL FROM save_profile)
	============================================================ */
	public static function trigger_first_run() {

		self::ensure_schedule();

		// Schedule one-time event in 1 minute
		wp_schedule_single_event(
			time() + 60,
			self::HOOK
		);
	}

	private static function has_auto_profiles(): bool {
		$profiles = SMTTOOL_Data_Provider::get_gdi_profiles();
		if ( empty( $profiles ) || ! is_array( $profiles ) ) {
			return false;
		}

		foreach ( $profiles as $profile ) {
			$interval = (string) ( $profile['interval'] ?? '0' );
			if ( $interval !== '0' && $interval !== 'manual' && $interval !== '' ) {
				return true;
			}
		}

		return false;
	}

	/* ============================================================
	   DEACTIVATION
	============================================================ */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::BATCH_HOOK );
	}
}
