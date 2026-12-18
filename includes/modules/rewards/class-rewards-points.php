<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Core points engine - earn, deduct, balance, history.
 * All writes update the ledger table AND the cached balance user-meta.
 * 1 point = 1 unit of store currency.
 */
class SMTTOOL_Rewards_Points {

	/* -- meta keys ------------------------------------------------ */
	const META_ENROLLED   = '_smttool_rewards_enrolled';
	const META_BALANCE    = '_smttool_rewards_balance';
	const META_BIRTHDAY   = '_smttool_rewards_birthday';
	const META_LAST_ORDER = '_smttool_rewards_last_order_at';
	const META_BDAY_YEAR  = '_smttool_rewards_birthday_year';
	const META_LEVEL      = '_smttool_rewards_current_level';
	const META_POPUP      = '_smttool_rewards_pending_popup';

	/* -- order meta ------------------------------------------------ */
	const ORDER_EARNED    = '_smttool_rewards_earned';
	const ORDER_REDEEMED  = '_smttool_rewards_redeemed';
	const ORDER_PROCESSED = '_smttool_rewards_processed'; // '1' = earn applied, '0' = reversed
	const ORDER_REVERSE_SHORT = '_smttool_rewards_reverse_short'; // shortage when deduct() was capped on reverse

	/* ============================================================
	   SETTINGS
	============================================================ */

	public static function get_settings(): array {
		$settings = SMTTOOL_Data_Provider::get_rewards();

		return array_merge(
			[
				'point_name_singular' => 'point',
				'point_name_plural'   => 'points',
				'earning_mode'        => 'percentage',
				'earn_percentage'     => 5,
				'user_roles'          => [ 'customer' ],
				'expiry_days'         => 360,
				'max_pay_percentage'  => 30,
				'emails_per_hour'     => 10,
				'disable_frontend_styles' => 0,
				'auto_actions'        => [],
				'notification'        => [],
			],
			is_array( $settings ) ? $settings : []
		);
	}

	/* ============================================================
	   USER ELIGIBILITY
	============================================================ */

	public static function get_balance( int $user_id ): int {
		return max( 0, (int) get_user_meta( $user_id, self::META_BALANCE, true ) );
	}

	/**
	 * A user is enrolled unless they explicitly opted out (meta = '0').
	 * Empty/missing meta means the user hasn't opted out -> enrolled.
	 */
	public static function is_enrolled( int $user_id ): bool {
		$val = get_user_meta( $user_id, self::META_ENROLLED, true );
		// Only treat as not enrolled when explicitly set to '0' (opt-out).
		return $val !== '0';
	}

	/**
	 * Returns true if the user's role qualifies for the rewards programme,
	 * regardless of their enrollment (opt-in / opt-out) status.
	 *
	 * When earning_mode === 'user_level' the rewards programme is available
	 * only to users who currently have a matching Discount User Level.
	 */
	public static function is_role_eligible( int $user_id ): bool {

		if ( $user_id <= 0 ) return false;

		$settings = self::get_settings();

		if ( ( $settings['earning_mode'] ?? 'percentage' ) === 'user_level' ) {
			return null !== self::get_user_level( $user_id );
		}

		$allowed_roles = $settings['user_roles'] ?? [];
		if ( empty( $allowed_roles ) ) return true;

		$user = get_userdata( $user_id );
		if ( ! $user ) return false;

		return ! empty( array_intersect( (array) $user->roles, $allowed_roles ) );
	}

	public static function has_role_restriction(): bool {

		$settings = self::get_settings();

		return ( $settings['earning_mode'] ?? 'percentage' ) === 'user_level'
			|| ! empty( $settings['user_roles'] ?? [] );
	}

	public static function can_show_public_invitation(): bool {
		return ! self::has_role_restriction();
	}

	public static function is_eligible( int $user_id ): bool {

		if ( $user_id <= 0 || ! self::is_enrolled( $user_id ) ) {
			return false;
		}

		return self::is_role_eligible( $user_id );
	}

	/* ============================================================
	   EARN RATE
	============================================================ */

	/**
	 * Returns earn rate as a float percentage (e.g. 5.0 = 5%).
	 */
	public static function get_earn_rate( int $user_id ): float {

		$settings = self::get_settings();
		$mode     = $settings['earning_mode'] ?? 'percentage';

		if ( $mode === 'user_level' ) {
			$level = self::get_user_level( $user_id );
			if ( $level ) {
				return (float) ( $level['earn_percentage'] ?? $level['bonus_percent'] ?? 0 );
			}

			return 0.0;
		}

		return (float) ( $settings['earn_percentage'] ?? 0 );
	}

	public static function get_user_level( int $user_id ): ?array {

		if ( $user_id <= 0 || ! class_exists( 'SMTTOOL_Discounts_User_Levels' ) ) {
			return null;
		}

		$level = SMTTOOL_Discounts_User_Levels::get_user_level( $user_id );

		return is_array( $level ) && ! empty( $level )
			? $level
			: null;
	}

	/* ============================================================
	   WRITE OPERATIONS
	============================================================ */

	/**
	 * Credit points to user.
	 */
	public static function add( int $user_id, int $points, string $type, string $note = '', int $order_id = 0, string $operation = '' ): bool {
		if ( $user_id <= 0 || $points <= 0 ) return false;
		return self::mutate( $user_id, $points, $type, $note, $order_id, $operation ) > 0;
	}

	public static function deduct( int $user_id, int $points, string $type, string $note = '', int $order_id = 0, string $operation = '', bool $exact = false ): int {
		if ( $user_id <= 0 || $points <= 0 ) return 0;
		return abs( self::mutate( $user_id, -$points, $type, $note, $order_id, $operation, $exact ) );
	}

	/** Serialize first-use as well as subsequent balances, and commit ledger + balance together. */
	private static function mutate( int $user_id, int $delta, string $type, string $note, int $order_id, string $operation, bool $exact = false ): int {
		global $wpdb;
		$lock = SMTTOOL_Concurrency::acquire( 'rewards-user-' . $user_id );
		if ( ! $lock ) throw new RuntimeException( esc_html__( 'Points payment is being processed. Please retry.', 'smt-toolkit' ) );
		try {
			return SMTTOOL_Concurrency::transaction( static function () use ( $wpdb, $user_id, $delta, $type, $note, $order_id, $operation, $exact ) {
				$table = $wpdb->prefix . 'smttool_rewards_ledger';
				$key = $operation === '' ? null : hash( 'sha256', $user_id . ':' . $operation );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $key ) {
					$existing = $wpdb->get_var( $wpdb->prepare( "SELECT points FROM %i WHERE operation_key = %s", $table, $key ) );
					if ( $existing !== null ) return $delta > 0 ? 0 : (int) $existing;
				}
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT umeta_id, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $user_id, self::META_BALANCE ) );
				if ( $wpdb->last_error || count( $rows ) > 1 ) throw new RuntimeException( 'Rewards balance needs review.' );
				$balance = $rows ? max( 0, (int) $rows[0]->meta_value ) : 0;
				if ( $exact && $delta < 0 && $balance < -$delta ) throw new RuntimeException( esc_html__( 'Not enough points. Please refresh checkout.', 'smt-toolkit' ) );
				$actual = $delta < 0 ? -min( -$delta, $balance ) : $delta;
				if ( ! $actual ) return 0;
				// phpcs:disable WordPress.DB.SlowDBQuery -- These are values for INSERT/UPDATE by unique umeta_id, not expensive meta queries.
				$ok = $rows
					? $wpdb->update( $wpdb->usermeta, [ 'meta_value' => $balance + $actual ], [ 'umeta_id' => $rows[0]->umeta_id ], [ '%d' ], [ '%d' ] )
					: $wpdb->insert( $wpdb->usermeta, [ 'user_id' => $user_id, 'meta_key' => self::META_BALANCE, 'meta_value' => $balance + $actual ], [ '%d', '%s', '%d' ] );
				if ( false === $ok || false === $wpdb->insert( $table, [
					'user_id' => $user_id, 'order_id' => $order_id ?: null, 'points' => $actual,
					'type' => $type, 'note' => $note, 'operation_key' => $key, 'created_at' => current_time( 'mysql' ),
				], [ '%d', '%d', '%d', '%s', '%s', '%s', '%s' ] ) ) throw new RuntimeException( 'Could not save rewards operation.' );
				// phpcs:enable
				return $actual;
			} );
		} finally {
			wp_cache_delete( $user_id, 'user_meta' );
			SMTTOOL_Concurrency::after_transaction( static function () use ( $user_id ) { wp_cache_delete( $user_id, 'user_meta' ); } );
			SMTTOOL_Concurrency::release( $lock );
		}
	}

	public static function get_balances( array $user_ids ): array {

		$user_ids = array_values( array_filter( array_map( 'absint', $user_ids ) ) );
		if ( empty( $user_ids ) ) {
			return [];
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		$params       = array_merge( $user_ids, [ self::META_BALANCE ] );

		// $placeholders is a list of '%d' tokens generated from sanitized integer
		// user IDs — sniff cannot detect that statically, so suppress here.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_value
				 FROM {$wpdb->usermeta}
				 WHERE user_id IN ({$placeholders}) AND meta_key = %s",
				...$params
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$balances = array_fill_keys( $user_ids, 0 );
		foreach ( $rows as $row ) {
			$balances[ (int) $row['user_id'] ] = max( 0, (int) $row['meta_value'] );
		}

		return $balances;
	}

	/* ============================================================
	   READ OPERATIONS
	============================================================ */

	public static function get_history( int $user_id, int $limit = 20, int $offset = 0 ): array {

		global $wpdb;
		$table = $wpdb->prefix . 'smttool_rewards_ledger';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_id = %d ORDER BY created_at DESC LIMIT %d OFFSET %d",
				$user_id, $limit, $offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	public static function get_history_count( int $user_id ): int {

		global $wpdb;
		$table = $wpdb->prefix . 'smttool_rewards_ledger';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d", $user_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Get paginated list of rewards programme participants.
	 *
	 * Participants = users whose role qualifies AND who have not explicitly opted out.
	 * Users with no enrolled meta are treated as enrolled (opt-out model).
	 */
	public static function get_users_page( int $per_page = 20, int $offset = 0, string $search = '' ): array {

		$args = [
			'number'  => $per_page,
			'offset'  => $offset,
			'orderby' => 'registered',
			'order'   => 'DESC',
			// Exclude only users who explicitly opted out (meta = '0').
			// Users with missing meta are enrolled by default - NOT EXISTS handles them.
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query' => [
				'relation' => 'OR',
				[ 'key' => self::META_ENROLLED, 'compare' => '!=',        'value' => '0' ],
				[ 'key' => self::META_ENROLLED, 'compare' => 'NOT EXISTS' ],
			],
		];

		// Restrict to configured allowed roles when set.
		$allowed_roles = ( self::get_settings() )['user_roles'] ?? [];
		if ( ! empty( $allowed_roles ) ) {
			$args['role__in'] = $allowed_roles;
		}

		if ( $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = [ 'user_login', 'user_email', 'display_name' ];
		}

		return ( new WP_User_Query( $args ) )->get_results();
	}

	public static function get_users_count( string $search = '' ): int {

		$args = [
			'number'      => 1,
			'count_total' => true,
			'fields'      => 'ID',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'  => [
				'relation' => 'OR',
				[ 'key' => self::META_ENROLLED, 'compare' => '!=',        'value' => '0' ],
				[ 'key' => self::META_ENROLLED, 'compare' => 'NOT EXISTS' ],
			],
		];

		$allowed_roles = ( self::get_settings() )['user_roles'] ?? [];
		if ( ! empty( $allowed_roles ) ) {
			$args['role__in'] = $allowed_roles;
		}

		if ( $search ) {
			$args['search']         = '*' . $search . '*';
			$args['search_columns'] = [ 'user_login', 'user_email', 'display_name' ];
		}

		$q = new WP_User_Query( $args );
		return (int) $q->get_total();
	}

	/* ============================================================
	   POINT NAME HELPER
	============================================================ */

	public static function point_name( int $count ): string {

		$s = self::get_settings();

		return $count === 1
			? ( $s['point_name_singular'] ?? __( 'point', 'smt-toolkit' ) )
			: ( $s['point_name_plural']   ?? __( 'points', 'smt-toolkit' ) );
	}

	/**
	 * Human-readable labels for ledger entry types.
	 * Canonical source — referenced by both frontend and AJAX classes.
	 */
	public static function type_labels(): array {
		return [
			'earn'         => __( 'Earned',        'smt-toolkit' ),
			'redeem'       => __( 'Redeemed',       'smt-toolkit' ),
			'expire'       => __( 'Expired',        'smt-toolkit' ),
			'admin'        => __( 'Manual (admin)', 'smt-toolkit' ),
			'refund'       => __( 'Refund',         'smt-toolkit' ),
			'registration' => __( 'Registration',   'smt-toolkit' ),
			'review'       => __( 'Review bonus',   'smt-toolkit' ),
			'birthday'     => __( 'Birthday bonus', 'smt-toolkit' ),
			'level_up'     => __( 'Level up',       'smt-toolkit' ),
		];
	}

	/* ============================================================
	   EXPIRY
	============================================================ */

	public static function maybe_expire( int $user_id ): void {

		$settings    = self::get_settings();
		$expiry_days = (int) ( $settings['expiry_days'] ?? 360 );

		if ( $expiry_days <= 0 ) return;

		$last_order = (int) get_user_meta( $user_id, self::META_LAST_ORDER, true );
		if ( ! $last_order ) return;

		$elapsed = ( time() - $last_order ) / DAY_IN_SECONDS;

		if ( $elapsed >= $expiry_days ) {
			$balance = self::get_balance( $user_id );
			if ( $balance > 0 ) {
				self::deduct(
					$user_id,
					$balance,
					'expire',
					__( 'Points expired due to inactivity.', 'smt-toolkit' )
				);
			}
		}
	}
}
