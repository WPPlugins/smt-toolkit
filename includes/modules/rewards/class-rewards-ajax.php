<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * REST endpoints for the Rewards module (registered via SMTTOOL_Router).
 *
 * Admin routes   - permission: 'admin'         (manage_options capability)
 * Frontend routes - permission: 'authenticated' (logged-in user + WP REST nonce)
 *
 * All callbacks receive a WP_REST_Request, return an array on success
 * or a WP_Error on failure. The Router wraps responses automatically.
 */
class SMTTOOL_Rewards_Ajax {

	public static function init(): void {

		add_action( 'wp_ajax_smttool_rewards_apply_points', [ __CLASS__, 'ajax_apply_points' ] );

		// Admin
		SMTTOOL_Router::register( '/rewards/settings',      [ __CLASS__, 'save_settings'     ], 'admin' );
		SMTTOOL_Router::register( '/rewards/users',         [ __CLASS__, 'get_users'          ], 'admin' );
		SMTTOOL_Router::register( '/rewards/adjust',        [ __CLASS__, 'adjust_points'      ], 'admin' );
		SMTTOOL_Router::register( '/rewards/history-admin', [ __CLASS__, 'get_history'        ], 'admin' );

		// Authenticated user
		SMTTOOL_Router::register( '/rewards/apply-points',  [ __CLASS__, 'apply_points'       ], 'authenticated' );
		SMTTOOL_Router::register( '/rewards/history',       [ __CLASS__, 'load_more_history'  ], 'authenticated' );
		SMTTOOL_Router::register( '/rewards/enroll',        [ __CLASS__, 'update_enroll'      ], 'authenticated' );
		SMTTOOL_Router::register( '/rewards/birthday',      [ __CLASS__, 'save_birthday'      ], 'authenticated' );
		SMTTOOL_Router::register( '/rewards/clear-popups',  [ __CLASS__, 'clear_popups'       ], 'authenticated' );
		SMTTOOL_Router::register( '/rewards/reset-birthday',[ __CLASS__, 'reset_birthday_admin' ], 'admin' );
	}

	private static function get_redeem_payload( int $points ): array|\WP_Error {

		if ( ! function_exists( 'WC' ) ) {
			return new \WP_Error( 'no_wc', 'WooCommerce not available.' );
		}

		if ( ! WC()->cart && function_exists( 'wc_load_cart' ) ) {
			wc_load_cart();
		}

		if ( ! WC()->session ) {
			return new \WP_Error( 'no_session', __( 'Cart session not available.', 'smt-toolkit' ) );
		}

		$user_id = get_current_user_id();
		if ( ! SMTTOOL_Rewards_Points::is_eligible( $user_id ) ) {
			return new \WP_Error( 'not_enrolled', __( 'Not enrolled.', 'smt-toolkit' ) );
		}

		$balance = SMTTOOL_Rewards_Points::get_balance( $user_id );
		$actual  = min( max( 0, $points ), $balance );

		// Recalculate once without rewards redemption so User Level fee/session
		// is current before we cap points as a partial payment.
		WC()->session->set( SMTTOOL_Rewards_Frontend::SESSION_REDEEM, 0 );
		if ( WC()->cart ) {
			WC()->cart->calculate_totals();
		}

		$cap     = SMTTOOL_Rewards_Frontend::get_current_redeem_cap();
		$actual  = min( $actual, $cap );

		WC()->session->set( SMTTOOL_Rewards_Frontend::SESSION_REDEEM, $actual );

		if ( WC()->cart ) {
			WC()->cart->calculate_totals();
		}

		return [
			'applied' => $actual,
			'cap'     => $cap,
		];
	}

	public static function ajax_apply_points(): void {

		check_ajax_referer( 'smttool_rewards_nonce', 'nonce' );

		if ( ! is_user_logged_in() ) {
			wp_send_json_error( [ 'message' => __( 'You must be logged in.', 'smt-toolkit' ) ], 401 );
			return;
		}

		$rate_error = self::check_apply_rate_limit();
		if ( is_wp_error( $rate_error ) ) {
			$error_data = $rate_error->get_error_data();
			$status     = is_array( $error_data ) ? absint( $error_data['status'] ?? 429 ) : 429;
			wp_send_json_error( [ 'message' => $rate_error->get_error_message() ], $status );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$points = max( 0, (int) sanitize_text_field( wp_unslash( $_POST['points'] ?? 0 ) ) );
		$result = self::get_redeem_payload( $points );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( [ 'message' => $result->get_error_message() ], 400 );
			return;
		}

		wp_send_json_success( $result );
	}

	private static function check_apply_rate_limit(): ?\WP_Error {
		// Per-user rate limit (5 calls per minute). Applying points recalculates
		// cart totals, so both AJAX and REST endpoints need the same guard.
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return null;
		}

		// With an external object cache wp_cache_add/incr are atomic; the
		// transient path stays as a best-effort fallback for plain DB installs.
		$rl_key = 'smttool_rwd_apply_rl_' . $user_id;
		if ( wp_using_ext_object_cache() ) {
			$group = 'smttool_rwd_rl';
			wp_cache_add( $rl_key, 0, $group, MINUTE_IN_SECONDS );
			$incremented = wp_cache_incr( $rl_key, 1, $group );
			if ( false === $incremented ) {
				// Some external cache drop-ins do not implement atomic incr.
				// Keep the limit functional with a best-effort get/set fallback.
				$hits = (int) wp_cache_get( $rl_key, $group ) + 1;
				wp_cache_set( $rl_key, $hits, $group, MINUTE_IN_SECONDS );
			} else {
				$hits = (int) $incremented;
			}
		} else {
			$hits = (int) get_transient( $rl_key ) + 1;
			set_transient( $rl_key, $hits, MINUTE_IN_SECONDS );
		}

		if ( $hits > 5 ) {
			return new \WP_Error(
				'rate_limit',
				__( 'Too many requests. Please wait a moment.', 'smt-toolkit' ),
				[ 'status' => 429 ]
			);
		}

		return null;
	}

	/* ============================================================
	   SETTINGS - admin
	============================================================ */

	public static function save_settings( WP_REST_Request $request ): array|\WP_Error {

		$raw = $request->get_json_params();
		if ( ! is_array( $raw ) ) {
			return new \WP_Error( 'invalid_payload', 'invalid_payload', [ 'status' => 400 ] );
		}

		$clean = self::sanitize_settings( $raw );
		SMTTOOL_Data_Provider::update_rewards( $clean );

		return [ 'message' => 'saved' ];
	}

	private static function sanitize_settings( array $in ): array {

		$allowed_roles = array_keys( wp_roles()->get_names() );

		$raw_roles = isset( $in['user_roles'] ) && is_array( $in['user_roles'] ) ? $in['user_roles'] : [];
		$roles     = array_values( array_intersect( array_map( 'sanitize_key', $raw_roles ), $allowed_roles ) );

		$earning_mode = in_array( $in['earning_mode'] ?? '', [ 'percentage', 'user_level' ], true )
			? $in['earning_mode']
			: 'percentage';

		$action_keys  = [ 'registration', 'review', 'birthday', 'level_up' ];
		$notify_opts  = [ 'none', 'popup', 'email', 'both' ];
		$auto_actions = [];

		foreach ( $action_keys as $ak ) {
			$ac = $in['auto_actions'][ $ak ] ?? [];
			$nt = in_array( $ac['notify'] ?? '', $notify_opts, true ) ? $ac['notify'] : 'popup';
			$auto_actions[ $ak ] = [
				'enabled' => ! empty( $ac['enabled'] ) ? 1 : 0,
				'points'  => max( 0, (int) ( $ac['points'] ?? 0 ) ),
				'notify'  => $nt,
			];
		}

		$notif_raw    = $in['notification'] ?? [];
		$notification = [
			'popup_enabled' => ! empty( $notif_raw['popup_enabled'] ) ? 1 : 0,
			'email_enabled' => ! empty( $notif_raw['email_enabled'] ) ? 1 : 0,
			'subject'       => sanitize_text_field( wp_unslash( $notif_raw['subject'] ?? '' ) ),
			'body'          => wp_kses_post( wp_unslash( $notif_raw['body'] ?? '' ) ),
		];

		return [
			'point_name_singular' => sanitize_text_field( wp_unslash( $in['point_name_singular'] ?? 'point' ) ),
			'point_name_plural'   => sanitize_text_field( wp_unslash( $in['point_name_plural']   ?? 'points' ) ),
			'earning_mode'        => $earning_mode,
			'earn_percentage'     => max( 0, (float) ( $in['earn_percentage'] ?? 0 ) ),
			'user_roles'          => $roles,
			'expiry_days'         => max( 0, (int) ( $in['expiry_days'] ?? 360 ) ),
			'max_pay_percentage'  => min( 100, max( 0, (int) ( $in['max_pay_percentage'] ?? 30 ) ) ),
			'emails_per_hour'     => max( 1, (int) ( $in['emails_per_hour'] ?? 10 ) ),
			'disable_frontend_styles' => ! empty( $in['disable_frontend_styles'] ) ? 1 : 0,
			'auto_actions'        => $auto_actions,
			'notification'        => $notification,
		];
	}

	/* ============================================================
	   USER BALANCE - admin
	============================================================ */

	public static function get_users( WP_REST_Request $request ): array {

		$params   = $request->get_json_params() ?? [];
		$per_page = 20;
		$page     = max( 1, (int) ( $params['page'] ?? 1 ) );
		$search   = sanitize_text_field( wp_unslash( $params['search'] ?? '' ) );
		$offset   = ( $page - 1 ) * $per_page;

		$users    = SMTTOOL_Rewards_Points::get_users_page( $per_page, $offset, $search );
		$total    = SMTTOOL_Rewards_Points::get_users_count( $search );
		$user_ids = array_map( static fn( $u ) => (int) $u->ID, $users );
		$balances = SMTTOOL_Rewards_Points::get_balances( $user_ids );

		$rows = [];
		foreach ( $users as $u ) {
			$rows[] = [
				'id'      => $u->ID,
				'name'    => $u->display_name,
				'email'   => $u->user_email,
				'role'    => implode( ', ', $u->roles ),
				'balance' => $balances[ $u->ID ] ?? 0,
				'has_birthday' => (bool) get_user_meta( $u->ID, SMTTOOL_Rewards_Points::META_BIRTHDAY, true ),
			];
		}

		return [
			'users'       => $rows,
			'total'       => $total,
			'per_page'    => $per_page,
			'page'        => $page,
			'total_pages' => (int) ceil( $total / $per_page ),
		];
	}

	public static function adjust_points( WP_REST_Request $request ): array|\WP_Error {

		$params  = $request->get_json_params() ?? [];
		$user_id = absint( $params['user_id'] ?? 0 );
		$amount  = (int) ( $params['amount'] ?? 0 );
		$type    = sanitize_key( $params['action_type'] ?? '' ) === 'add' ? 'add' : 'remove';
		$note    = sanitize_text_field( wp_unslash( $params['note'] ?? '' ) );

		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			return new \WP_Error( 'not_found', __( 'User not found.', 'smt-toolkit' ) );
		}
		if ( $amount <= 0 ) {
			return new \WP_Error( 'invalid_amount', __( 'Amount must be positive.', 'smt-toolkit' ) );
		}

		if ( $type === 'add' ) {
			SMTTOOL_Rewards_Points::add( $user_id, $amount, 'admin', $note ?: __( 'Admin adjustment.', 'smt-toolkit' ) );
		} else {
			SMTTOOL_Rewards_Points::deduct( $user_id, $amount, 'admin', $note ?: __( 'Admin adjustment.', 'smt-toolkit' ) );
		}

		return [ 'balance' => SMTTOOL_Rewards_Points::get_balance( $user_id ) ];
	}

	public static function get_history( WP_REST_Request $request ): array|\WP_Error {

		$params  = $request->get_json_params() ?? [];
		$user_id = absint( $params['user_id'] ?? 0 );
		$page    = max( 1, (int) ( $params['page'] ?? 1 ) );
		$limit   = 20;
		$offset  = ( $page - 1 ) * $limit;

		if ( ! $user_id ) {
			return new \WP_Error( 'invalid_user', 'User ID required.' );
		}

		$user  = get_userdata( $user_id );
		$rows  = SMTTOOL_Rewards_Points::get_history( $user_id, $limit, $offset );
		$total = SMTTOOL_Rewards_Points::get_history_count( $user_id );

		return [
			'user'        => $user ? $user->display_name : '',
			'rows'        => $rows,
			'total'       => $total,
			'page'        => $page,
			'total_pages' => (int) ceil( $total / $limit ),
		];
	}

	/* ============================================================
	   FRONTEND - POINTS REDEMPTION (authenticated)
	============================================================ */

	public static function apply_points( WP_REST_Request $request ): array|\WP_Error {
		$rate_error = self::check_apply_rate_limit();
		if ( is_wp_error( $rate_error ) ) {
			return $rate_error;
		}

		$params  = $request->get_json_params() ?? [];
		$points  = max( 0, (int) ( $params['points'] ?? 0 ) );
		return self::get_redeem_payload( $points );
	}

	/* ============================================================
	   FRONTEND - HISTORY load-more (authenticated)
	============================================================ */

	public static function load_more_history( WP_REST_Request $request ): array {

		$user_id = get_current_user_id();
		$params  = $request->get_json_params() ?? [];
		$offset  = max( 0, (int) ( $params['offset'] ?? 0 ) );
		$rows    = SMTTOOL_Rewards_Points::get_history( $user_id, 20, $offset );

		$type_labels = SMTTOOL_Rewards_Points::type_labels();

		ob_start();
		foreach ( $rows as $row ):
			$pts = (int) $row['points'];
			?>
			<tr>
				<td><?php echo esc_html( wp_date( get_option( 'date_format' ), strtotime( $row['created_at'] ) ) ); ?></td>
				<td>
					<span class="smt-rewards-type smt-rewards-type-<?php echo esc_attr( $row['type'] ); ?>">
						<?php echo esc_html( $type_labels[ $row['type'] ] ?? $row['type'] ); ?>
					</span>
				</td>
				<td class="<?php echo $pts > 0 ? 'smt-rewards-plus' : 'smt-rewards-minus'; ?>">
					<?php echo ( $pts > 0 ? '+' : '' ) . esc_html( number_format_i18n( $pts ) ); ?>
				</td>
				<td><?php echo esc_html( $row['note'] ); ?></td>
			</tr>
			<?php
		endforeach;

		return [
			'html'     => ob_get_clean(),
			'has_more' => count( $rows ) >= 20,
		];
	}

	/* ============================================================
	   FRONTEND - ENROLL / BIRTHDAY (authenticated)
	============================================================ */

	public static function update_enroll( WP_REST_Request $request ): array {

		$user_id  = get_current_user_id();
		$params   = $request->get_json_params() ?? [];
		$enrolled = ! empty( $params['enrolled'] ) ? '1' : '0';

		update_user_meta( $user_id, SMTTOOL_Rewards_Points::META_ENROLLED, $enrolled );

		return [ 'enrolled' => (bool) $enrolled ];
	}

	public static function save_birthday( WP_REST_Request $request ): array|\WP_Error {

		$user_id = get_current_user_id();

		if ( get_user_meta( $user_id, SMTTOOL_Rewards_Points::META_BIRTHDAY, true ) ) {
			return new \WP_Error( 'already_set', __( 'Birthday already set. Contact support to change.', 'smt-toolkit' ) );
		}

		$params = $request->get_json_params() ?? [];
		$raw    = sanitize_text_field( wp_unslash( $params['birthday'] ?? '' ) );

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
			return new \WP_Error( 'invalid_date', __( 'Invalid date format.', 'smt-toolkit' ) );
		}
		if ( strtotime( $raw ) > time() ) {
			return new \WP_Error( 'future_date', __( 'Birthday cannot be in the future.', 'smt-toolkit' ) );
		}

		[ $year, $month, $day ] = array_map( 'intval', explode( '-', $raw ) );
		if ( ! checkdate( $month, $day, $year ) ) {
			return new \WP_Error( 'invalid_date', __( 'Invalid date.', 'smt-toolkit' ) );
		}

		update_user_meta( $user_id, SMTTOOL_Rewards_Points::META_BIRTHDAY, $raw );

		return [ 'birthday' => $raw ];
	}

	public static function clear_popups( WP_REST_Request $request ): array {

		$user_id = get_current_user_id();
		delete_user_meta( $user_id, SMTTOOL_Rewards_Points::META_POPUP );

		return [ 'cleared' => true ];
	}

	public static function reset_birthday_admin( WP_REST_Request $request ): array|\WP_Error {

		$params  = $request->get_json_params() ?? [];
		$user_id = absint( $params['user_id'] ?? 0 );

		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			return new \WP_Error( 'not_found', __( 'User not found.', 'smt-toolkit' ) );
		}

		delete_user_meta( $user_id, SMTTOOL_Rewards_Points::META_BIRTHDAY );
		delete_user_meta( $user_id, SMTTOOL_Rewards_Points::META_BDAY_YEAR );

		return [ 'reset' => true ];
	}
}
