<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__, 2 ) . '/class-smt-order.php';

require_once __DIR__ . '/trait-rewards-order-operations.php';

class SMTTOOL_Rewards_Frontend {
    use SMTTOOL_Rewards_Order_Operations;

	const SESSION_REDEEM   = 'smttool_rewards_redeem';
	const CRON_EXPIRY_HOOK = 'smttool_rewards_daily';
	const CRON_RESUME_HOOK = 'smttool_rewards_daily_resume';

	/* ============================================================
	   INIT
	============================================================ */

	public static function init(): void {
		add_action( 'woocommerce_before_pay_action', [ __CLASS__, 'assert_points_funded' ] );
		add_action( 'woocommerce_checkout_order_processed', [ __CLASS__, 'validate_checkout_points' ], 20 );
		add_action( 'smttool_rewards_retry', [ __CLASS__, 'retry_order_operation' ], 10, 2 );

		// The rewards UI lives on the My Account dashboard via this shortcode
		// (the theme places it there). There is intentionally NO separate
		// /rewards/ account tab or menu item.
		add_shortcode( 'smttool_rewards_account', [ __CLASS__, 'render_account_shortcode' ] );

		// Register assets early so the shortcode can enqueue by handle without
		// needing to re-specify src/deps. Conditional enqueue happens at priority 10.
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'register_assets' ], 5 );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );

		// Registration opt-in
		add_action( 'woocommerce_register_form',      [ __CLASS__, 'render_register_checkbox' ] );
		add_action( 'woocommerce_created_customer',   [ __CLASS__, 'handle_registration' ], 10, 3 );

		// Order events
		add_action( 'woocommerce_order_status_completed',  [ __CLASS__, 'on_order_complete' ], 10, 1 );
		add_action( 'woocommerce_order_status_cancelled',  [ __CLASS__, 'on_order_reverse' ],  10, 1 );
		add_action( 'woocommerce_order_status_refunded',   [ __CLASS__, 'on_order_reverse' ],  10, 1 );

		// Cart/Checkout redemption
		add_action( 'woocommerce_cart_calculate_fees',           [ __CLASS__, 'apply_redemption_fee' ], 20 );
		add_action( 'woocommerce_checkout_create_order_fee_item', [ __CLASS__, 'mark_points_fee' ], 10, 4 );
		add_action( 'woocommerce_checkout_order_processed',      [ __CLASS__, 'save_redeemed_on_order' ], 10, 3 );
		add_action( 'woocommerce_cart_totals_before_order_total', [ __CLASS__, 'render_redemption_field' ] );
		add_action( 'woocommerce_review_order_before_order_total',[ __CLASS__, 'render_redemption_field' ] );
		add_filter( 'woocommerce_cart_totals_fee_html',           [ __CLASS__, 'add_remove_button_to_points_fee' ], 10, 2 );
		add_action( 'woocommerce_before_cart',      [ __CLASS__, 'render_guest_notice' ] );
		add_action( 'woocommerce_before_checkout_form', [ __CLASS__, 'render_guest_notice' ] );

		// Auto-actions
		add_action( 'user_register',              [ __CLASS__, 'auto_action_registration' ] );
		// comment_post covers auto-approved reviews; transition_comment_status
		// covers reviews approved later from the moderation queue (comment_post
		// fires only at submission, with approved = 0 for moderated comments).
		add_action( 'comment_post',               [ __CLASS__, 'auto_action_review' ], 10, 2 );
		add_action( 'transition_comment_status',  [ __CLASS__, 'auto_action_review_transition' ], 10, 3 );
		add_action( self::CRON_EXPIRY_HOOK,       [ __CLASS__, 'run_daily_tasks' ] );
		add_action( self::CRON_RESUME_HOOK, [ __CLASS__, 'run_daily_tasks' ] );
		add_action( 'smttool_rewards_birthday_retry', [ __CLASS__, 'retry_birthday' ], 10, 2 );
		add_action( 'smttool_module_disabled', static function ( $module ) {
			if ( 'rewards' === $module ) wp_clear_scheduled_hook( self::CRON_EXPIRY_HOOK );
		} );
		add_action( 'smttool_deactivate', static function () {
			wp_clear_scheduled_hook( self::CRON_EXPIRY_HOOK );
		} );

		// Cron schedule
		if ( ! wp_next_scheduled( self::CRON_EXPIRY_HOOK ) ) {
			wp_schedule_event( strtotime( 'tomorrow midnight' ), 'daily', self::CRON_EXPIRY_HOOK );
		}

		// Display popup notifications
		add_action( 'wp_footer', [ __CLASS__, 'render_pending_popups' ] );

		// Developers can use:
		//   add_action( 'smttool_rewards_display_balance', 'my_function', 10, 2 );
		//   function my_function( int $user_id, int $balance ) { ... }
	}

	/* ============================================================
	   ASSETS
	============================================================ */

	/**
	 * Register the frontend CSS + JS bundle (priority 5 on wp_enqueue_scripts).
	 * Always runs on the frontend so handles are available for late enqueue
	 * from shortcodes / theme code without missing the <head> CSS pass.
	 */
	public static function register_assets(): void {

		if ( is_admin() ) return;

		$base = SMTTOOL_URL . 'includes/modules/rewards/assets/';

		// Allow site owners to opt out of the bundled CSS when the active theme
		// already styles the rewards UI end-to-end.
		$settings        = SMTTOOL_Rewards_Points::get_settings();
		$disable_styles  = ! empty( $settings['disable_frontend_styles'] );

		if ( ! $disable_styles ) {
			wp_register_style(
				'smttool-rewards-frontend',
				$base . 'css/rewards-frontend.css',
				[],
				SMTTOOL_VERSION
			);
		}

		wp_register_script(
			'smttool-rewards-frontend',
			$base . 'js/rewards-frontend.js',
			[],
			SMTTOOL_VERSION,
			true
		);

		$user_id = get_current_user_id();
		$balance = ( $user_id && SMTTOOL_Rewards_Points::is_role_eligible( $user_id ) )
			? SMTTOOL_Rewards_Points::get_balance( $user_id )
			: 0;

		wp_localize_script( 'smttool-rewards-frontend', 'SMTTOOL_REWARDS', [
			'ajax_url'    => admin_url( 'admin-ajax.php' ),
			'ajax_nonce'  => wp_create_nonce( 'smttool_rewards_nonce' ),
			'rest_url'    => rest_url( 'smt/v1/rewards/' ),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'balance'     => $balance,
			'point_name'  => SMTTOOL_Rewards_Points::point_name( $balance ),
			'max_pct'     => (int) ( $settings['max_pay_percentage'] ?? 30 ),
			'is_cart'     => function_exists( 'is_cart' ) && is_cart(),
			'is_checkout' => function_exists( 'is_checkout' ) && is_checkout(),
			'has_popups'  => self::has_pending_popups(),
			'i18n'        => [
				'apply'          => __( 'Apply', 'smt-toolkit' ),
				'remove'         => __( 'Remove', 'smt-toolkit' ),
				'applied'        => __( 'Points applied!', 'smt-toolkit' ),
				'removed'        => __( 'Points removed.', 'smt-toolkit' ),
				'error'          => __( 'Error. Please try again.', 'smt-toolkit' ),
				'max_error'      => __( 'Cannot exceed maximum allowed.', 'smt-toolkit' ),
				'saved'          => __( 'Saved!', 'smt-toolkit' ),
				'birthday_saved' => __( 'Birthday saved!', 'smt-toolkit' ),
				'loading'        => __( 'Loading...', 'smt-toolkit' ),
				'load_more'      => __( 'Load more', 'smt-toolkit' ),
			],
		] );
	}

	/**
	 * Conditionally enqueue assets on built-in pages (cart / checkout / account)
	 * or whenever the user has pending popups.  The shortcode also enqueues
	 * directly via wp_enqueue_*, bypassing this method.
	 */
	public static function enqueue_assets(): void {

		if ( is_admin() ) return;

		$needs_ui = ( function_exists( 'is_cart' ) && is_cart() )
			|| ( function_exists( 'is_checkout' ) && is_checkout() )
			|| ( function_exists( 'is_account_page' ) && is_account_page() );

		if ( ! $needs_ui && ! self::has_pending_popups() ) {
			return;
		}

		// CSS handle is only registered when the "disable frontend styles"
		// setting is off — wp_enqueue_style silently no-ops on missing handles.
		if ( wp_style_is( 'smttool-rewards-frontend', 'registered' ) ) {
			wp_enqueue_style( 'smttool-rewards-frontend' );
		}
		wp_enqueue_script( 'smttool-rewards-frontend' );
	}

	protected static function has_pending_popups(): bool {

		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}

		if ( ! SMTTOOL_Rewards_Points::is_role_eligible( $user_id ) ) {
			return false;
		}

		return ! empty( get_user_meta( $user_id, SMTTOOL_Rewards_Points::META_POPUP, true ) );
	}

	/* ============================================================
	   MY ACCOUNT CONTENT (rendered via the shortcode on the dashboard)
	============================================================ */

	public static function render_account_tab(): void {

		$user_id = get_current_user_id();

		// Guard: the shortcode wrapper already checks role eligibility, but the
		// method is public — keep the check for direct callers.
		if ( ! SMTTOOL_Rewards_Points::is_role_eligible( $user_id ) ) {
			echo '<p class="woocommerce-info">'
				. esc_html__( 'The rewards programme is not available for your account.', 'smt-toolkit' )
				. '</p>';
			return;
		}

		$settings     = SMTTOOL_Rewards_Points::get_settings();
		$enrolled_raw = get_user_meta( $user_id, SMTTOOL_Rewards_Points::META_ENROLLED, true );
		$opted_out    = ( $enrolled_raw === '0' ); // explicitly opted out
		$enrolled     = ! $opted_out;              // new users (empty meta) are enrolled by default
		$eligible     = SMTTOOL_Rewards_Points::is_eligible( $user_id );
		$balance      = SMTTOOL_Rewards_Points::get_balance( $user_id );
		$pname        = SMTTOOL_Rewards_Points::point_name( $balance );
		$birthday     = get_user_meta( $user_id, SMTTOOL_Rewards_Points::META_BIRTHDAY, true );
		$history      = SMTTOOL_Rewards_Points::get_history( $user_id, 20, 0 );
		$total        = SMTTOOL_Rewards_Points::get_history_count( $user_id );
		$auto_actions = self::get_active_auto_actions( $settings );

		$type_labels = self::type_labels();
		?>

		<div class="smt-rewards-account">

			<h3><?php echo esc_html( $settings['point_name_plural'] ?? __( 'Rewards', 'smt-toolkit' ) ); ?></h3>

			<?php if ( $opted_out ): ?>

			<!-- OPTED-OUT STATE: only show the opt-in prompt -->
			<div class="smt-rewards-enroll-box smt-rewards-opted-out-box">
				<p class="smt-rewards-opted-out-msg">
					<?php esc_html_e( 'You have opted out of the rewards programme.', 'smt-toolkit' ); ?>
				</p>
				<form method="post" id="smt-rewards-enroll-form">
					<?php wp_nonce_field( 'smttool_rewards_enroll', '_smttool_rewards_enroll_nonce' ); ?>
					<label class="smt-rewards-enroll-label">
						<input
							type="checkbox"
							name="smttool_rewards_enrolled"
							id="smt-rewards-enrolled"
							value="1"
						>
						<?php esc_html_e( 'Opt back in to the rewards programme', 'smt-toolkit' ); ?>
					</label>
					<button type="submit" class="button smt-rewards-enroll-save">
						<?php esc_html_e( 'Save', 'smt-toolkit' ); ?>
					</button>
					<span class="smt-rewards-enroll-msg" style="display:none;"></span>
				</form>
			</div>

			<?php else: ?>

			<!-- ENROLLED STATE: opt-out checkbox + full content -->
			<div class="smt-rewards-enroll-box">
				<form method="post" id="smt-rewards-enroll-form">
					<?php wp_nonce_field( 'smttool_rewards_enroll', '_smttool_rewards_enroll_nonce' ); ?>
					<label class="smt-rewards-enroll-label">
						<input
							type="checkbox"
							name="smttool_rewards_enrolled"
							id="smt-rewards-enrolled"
							value="1"
							checked
						>
						<?php esc_html_e( 'Participate in the rewards programme', 'smt-toolkit' ); ?>
					</label>
					<button type="submit" class="button smt-rewards-enroll-save">
						<?php esc_html_e( 'Save', 'smt-toolkit' ); ?>
					</button>
					<span class="smt-rewards-enroll-msg" style="display:none;"></span>
				</form>
			</div>

			<!-- BIRTHDAY -->
			<div class="smt-rewards-birthday-box">
				<label>
					<?php esc_html_e( 'Date of birth', 'smt-toolkit' ); ?>
					<?php if ( $birthday ): ?>
						<strong><?php echo esc_html( $birthday ); ?></strong>
						<small class="description"><?php esc_html_e( '(Contact support to change)', 'smt-toolkit' ); ?></small>
					<?php else: ?>
						<form method="post" id="smt-rewards-birthday-form" class="smt-rewards-birthday-form">
							<?php wp_nonce_field( 'smttool_rewards_birthday', '_smttool_rewards_birthday_nonce' ); ?>
							<input
								type="date"
								name="smttool_rewards_birthday"
								id="smt-rewards-birthday"
								max="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>"
								class="input-text"
							>
							<button type="submit" class="button">
								<?php esc_html_e( 'Save birthday', 'smt-toolkit' ); ?>
							</button>
						</form>
					<?php endif; ?>
				</label>
			</div>

			<!-- BALANCE -->
			<div class="smt-rewards-balance-box">
				<span class="smt-rewards-balance-number"><?php echo esc_html( number_format_i18n( $balance ) ); ?></span>
				<span class="smt-rewards-balance-label"><?php echo esc_html( $pname ); ?></span>
			</div>

			<?php if ( $auto_actions ): ?>
			<!-- ACTIVE AUTO ACTIONS -->
			<section class="smt-rewards-earn-more" aria-labelledby="smt-rewards-earn-more-title">
				<h4 id="smt-rewards-earn-more-title"><?php esc_html_e( 'Want more points?', 'smt-toolkit' ); ?></h4>
				<ul class="smt-rewards-earn-more-list">
					<?php foreach ( $auto_actions as $action ): ?>
						<li class="smt-rewards-earn-more-item smt-rewards-earn-more-<?php echo esc_attr( $action['key'] ); ?>">
							<span class="smt-rewards-earn-more-label"><?php echo esc_html( $action['label'] ); ?></span>
							<strong class="smt-rewards-earn-more-points">
								+<?php echo esc_html( number_format_i18n( $action['points'] ) ); ?>
								<?php echo esc_html( SMTTOOL_Rewards_Points::point_name( $action['points'] ) ); ?>
							</strong>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
			<?php endif; ?>

			<!-- HISTORY TABLE -->
			<?php if ( $history ): ?>
			<h4><?php esc_html_e( 'History', 'smt-toolkit' ); ?></h4>
			<table class="woocommerce-table smt-rewards-history-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Date', 'smt-toolkit' ); ?></th>
						<th><?php esc_html_e( 'Type', 'smt-toolkit' ); ?></th>
						<th><?php esc_html_e( 'Points', 'smt-toolkit' ); ?></th>
						<th><?php esc_html_e( 'Note', 'smt-toolkit' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $history as $row ): ?>
					<tr>
						<td><?php echo esc_html( wp_date( get_option( 'date_format' ), strtotime( $row['created_at'] ) ) ); ?></td>
						<td>
							<span class="smt-rewards-type smt-rewards-type-<?php echo esc_attr( $row['type'] ); ?>">
								<?php echo esc_html( $type_labels[ $row['type'] ] ?? $row['type'] ); ?>
							</span>
						</td>
						<td class="<?php echo $row['points'] > 0 ? 'smt-rewards-plus' : 'smt-rewards-minus'; ?>">
							<?php echo ( (int) $row['points'] > 0 ? '+' : '' ) . esc_html( number_format_i18n( (int) $row['points'] ) ); ?>
						</td>
						<td><?php echo esc_html( $row['note'] ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $total > 20 ): ?>
				<p>
					<button type="button" class="button smt-rewards-load-more" data-offset="20" data-user="<?php echo esc_attr( $user_id ); ?>">
						<?php esc_html_e( 'Load more', 'smt-toolkit' ); ?>
					</button>
				</p>
			<?php endif; ?>
			<?php else: ?>
				<p class="description"><?php esc_html_e( 'No transactions yet.', 'smt-toolkit' ); ?></p>
			<?php endif; ?>

			<?php endif; // opted_out else branch ?>

		</div>
		<?php
	}

	public static function render_account_shortcode(): string {
		$user_id = get_current_user_id();
		if ( ! $user_id || ! SMTTOOL_Rewards_Points::is_role_eligible( $user_id ) ) {
			return '';
		}

		// Assets are pre-registered at wp_enqueue_scripts priority 5, so these
		// enqueue calls just flag the handles for output - no late <head> race.
		// CSS handle may be absent when "disable frontend styles" is enabled.
		if ( wp_style_is( 'smttool-rewards-frontend', 'registered' ) ) {
			wp_enqueue_style( 'smttool-rewards-frontend' );
		}
		wp_enqueue_script( 'smttool-rewards-frontend' );

		ob_start();
		self::render_account_tab();
		return (string) ob_get_clean();
	}

	/**
	 * Return the automatic rewards that can currently award points.
	 *
	 * @param array $settings Rewards module settings.
	 * @return array<int, array{key:string,label:string,points:int}>
	 */
	private static function get_active_auto_actions( array $settings ): array {

		$labels = [
			'registration' => __( 'Registration Bonus', 'smt-toolkit' ),
			'review'       => __( 'Product Review Bonus', 'smt-toolkit' ),
			'birthday'     => __( 'Birthday Bonus', 'smt-toolkit' ),
			'level_up'     => __( 'Level Up Bonus', 'smt-toolkit' ),
		];

		$active = [];
		foreach ( $labels as $key => $label ) {
			$config = $settings['auto_actions'][ $key ] ?? [];
			$points = (int) ( $config['points'] ?? 0 );

			if ( empty( $config['enabled'] ) || $points <= 0 ) {
				continue;
			}

			// A level-up bonus cannot fire without the User Levels engine.
			if ( 'level_up' === $key && ! class_exists( 'SMTTOOL_Discounts_User_Levels' ) ) {
				continue;
			}

			$active[] = [
				'key'    => $key,
				'label'  => $label,
				'points' => $points,
			];
		}

		return $active;
	}

	/* ============================================================
	   REGISTRATION
	============================================================ */

	public static function render_register_checkbox(): void {
		if ( ! SMTTOOL_Rewards_Points::can_show_public_invitation() ) {
			return;
		}
		?>
		<p class="form-row smt-rewards-register-row">
			<label for="smttool_rewards_enrolled">
				<input type="hidden" name="smttool_rewards_enroll_present" value="1">
				<input
					type="checkbox"
					name="smttool_rewards_enrolled"
					id="smttool_rewards_register_enrolled"
					value="1"
					checked
				>
				<?php esc_html_e( 'Participate in the rewards programme', 'smt-toolkit' ); ?>
			</label>
		</p>
		<?php
	}

	public static function handle_registration( int $user_id, array $new_customer_data, bool $password_generated ): void {

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( empty( $_POST['smttool_rewards_enroll_present'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$enrolled = ! empty( $_POST['smttool_rewards_enrolled'] );
		update_user_meta( $user_id, SMTTOOL_Rewards_Points::META_ENROLLED, $enrolled ? '1' : '0' );
	}

	/* ============================================================
	   AUTO ACTIONS
	============================================================ */

	/** Award points on registration (fires after user_register). */
	public static function auto_action_registration( int $user_id ): void {

		$settings = SMTTOOL_Rewards_Points::get_settings();
		$cfg      = $settings['auto_actions']['registration'] ?? [];

		if ( empty( $cfg['enabled'] ) || ! isset( $cfg['points'] ) ) return;

		$points = (int) $cfg['points'];
		if ( $points <= 0 ) return;

		// Wait - user might not be enrolled yet (enrolled during registration).
		// Schedule on shutdown to allow meta to be saved first.
		add_action( 'shutdown', static function () use ( $user_id, $points, $cfg ) {
			if ( ! SMTTOOL_Rewards_Points::is_eligible( $user_id ) ) return;
			$added = SMTTOOL_Rewards_Points::add(
				$user_id, $points, 'registration',
				__( 'Welcome bonus for registration.', 'smt-toolkit' ), 0, 'registration'
			);
			if ( ! $added ) return;
			$notify = $cfg['notify'] ?? 'popup';
			if ( $notify !== 'none' ) {
				SMTTOOL_Rewards_Emails::notify( $user_id, $points, $notify, '', __( 'Registration Bonus', 'smt-toolkit' ) );
			}
		} );
	}

	/** Moderation-queue path: award the review bonus when a review is approved later. */
	public static function auto_action_review_transition( $new_status, $old_status, $comment ): void {

		if ( 'approved' !== $new_status || 'approved' === $old_status ) return;
		if ( ! $comment instanceof \WP_Comment ) return;

		// auto_action_review() re-validates everything and the per-comment
		// marker makes the bonus idempotent across both entry points.
		self::auto_action_review( (int) $comment->comment_ID, 1 );
	}

	/** Award points on approved product review. */
	public static function auto_action_review( int $comment_id, $comment_approved ): void {

		if ( $comment_approved != 1 ) return;

		$settings = SMTTOOL_Rewards_Points::get_settings();
		$cfg      = $settings['auto_actions']['review'] ?? [];

		if ( empty( $cfg['enabled'] ) ) return;

		$comment = get_comment( $comment_id );
		if ( ! $comment || ! $comment->user_id ) return;

		$post = get_post( (int) $comment->comment_post_ID );
		if ( ! $post || $post->post_type !== 'product' ) return;

		$user_id = (int) $comment->user_id;
		if ( ! SMTTOOL_Rewards_Points::is_eligible( $user_id ) ) return;

		$points = (int) ( $cfg['points'] ?? 0 );
		if ( $points <= 0 ) return;

		// Prevent duplicate review bonus for the same comment (the hook fires
		// from both comment_post and transition_comment_status). add_comment_meta
		// The durable ledger key is authoritative; comment meta is a display marker.
		$marker_key = 'smttool_rwd_review_' . $comment_id;
		if ( get_comment_meta( $comment_id, $marker_key, true ) ) return;

		$added = SMTTOOL_Rewards_Points::add(
			$user_id, $points, 'review',
			/* translators: 1: product/post title 2: comment ID */
			sprintf( __( 'Bonus for review on: %1$s (#%2$d)', 'smt-toolkit' ), get_the_title( $post->ID ), $comment_id ),
			$post->ID, 'review:' . $comment_id
		);

		if ( ! $added ) {
			update_comment_meta( $comment_id, $marker_key, 1 );
			return;
		}
		update_comment_meta( $comment_id, $marker_key, 1 );

		$notify = $cfg['notify'] ?? 'popup';
		if ( $notify !== 'none' ) {
			SMTTOOL_Rewards_Emails::notify( $user_id, $points, $notify, '', __( 'Product Review Bonus', 'smt-toolkit' ) );
		}
	}

	/* ============================================================
	   DAILY CRON - EXPIRY + BIRTHDAY
	============================================================ */

	public static function run_daily_tasks( string $date = '' ): void {
		$date = $date ?: gmdate( 'Y-m-d' );
		$key = 'smttool_rewards_daily_progress_' . $date;
		$args = [ $date ];
		$lock = SMTTOOL_Concurrency::acquire( 'rewards-daily', 900 );
		if ( ! $lock ) {
			if ( ! wp_next_scheduled( self::CRON_RESUME_HOOK, $args ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_RESUME_HOOK, $args );
			}
			return;
		}

		try {
			$state = get_option( $key, false );
			if ( false === $state ) {
				$state = [ 'phase' => 'expiry', 'after' => 0 ];
				add_option( $key, $state, '', false );
			}
			// Schedule before work so an interrupted PHP process also gets a continuation.
			if ( ! wp_next_scheduled( self::CRON_RESUME_HOOK, $args ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_RESUME_HOOK, $args );
			}
			$deadline = microtime( true ) + 25;
			$settings = SMTTOOL_Rewards_Points::get_settings();
			$birthday = $settings['auto_actions']['birthday'] ?? [];
			foreach ( [ 'expiry', 'birthday' ] as $phase ) {
				if ( $state['phase'] !== $phase ) continue;
				$days = (int) ( $settings['expiry_days'] ?? 360 );
				$enabled = 'expiry' === $phase ? $days > 0 : ! empty( $birthday['enabled'] ) && (int) $birthday['points'] > 0;
				if ( $enabled ) {
					do {
						$ids = self::daily_user_ids( $phase, $date, $days, (int) $state['after'] );
						foreach ( $ids as $id ) {
							try {
								if ( 'expiry' === $phase ) {
									SMTTOOL_Rewards_Points::maybe_expire( $id );
								} elseif ( SMTTOOL_Rewards_Points::is_eligible( $id ) ) {
									self::award_birthday( $id, (int) substr( $date, 0, 4 ), $birthday );
								}
							} catch ( \Throwable $error ) {
								// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Record a failed background credit or expiry for reconciliation, including when WooCommerce is unavailable.
								error_log( sprintf( '[SMTTOOL Rewards] %s failed for user=%d: %s', $phase, $id, $error->getMessage() ) );
								if ('birthday' === $phase && !self::queue_birthday_retry($id, $date)) {
									update_option($key, $state, false);
									return;
								}
							}
							$state['after'] = $id;
							if ( microtime( true ) >= $deadline ) {
								update_option( $key, $state, false );
								return;
							}
						}
						if ( count( $ids ) === 200 ) update_option( $key, $state, false );
					} while ( count( $ids ) === 200 );
				}
				$state = [ 'phase' => 'birthday', 'after' => 0 ];
				if ( 'expiry' === $phase ) update_option( $key, $state, false );
			}
			wp_clear_scheduled_hook( self::CRON_RESUME_HOOK, $args );
			delete_option( $key );
		} finally {
			SMTTOOL_Concurrency::release( $lock );
		}
	}

	private static function daily_user_ids( string $phase, string $date, int $days, int $after ): array {
		$args = [
			'fields' => 'ID', 'number' => 200, 'orderby' => 'ID', 'order' => 'ASC', 'count_total' => false,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Select eligible accounts by stored reward attributes in 200-ID cron batches, including older accounts without an enrollment flag.
			'meta_query' => [ [
				'relation' => 'OR',
				[ 'key' => SMTTOOL_Rewards_Points::META_ENROLLED, 'compare' => '!=', 'value' => '0' ],
				[ 'key' => SMTTOOL_Rewards_Points::META_ENROLLED, 'compare' => 'NOT EXISTS' ],
			] ],
		];
		if ( 'birthday' === $phase ) {
			$args['meta_query'][] = [ 'key' => SMTTOOL_Rewards_Points::META_BIRTHDAY, 'value' => '-' . substr( $date, 5 ), 'compare' => 'LIKE' ];
		} else {
			$args['role__in'] = SMTTOOL_Rewards_Points::get_settings()['user_roles'] ?? [];
			$args['meta_query'][] = [
				'key' => SMTTOOL_Rewards_Points::META_LAST_ORDER, 'type' => 'NUMERIC',
				'compare' => 'BETWEEN', 'value' => [ 1, time() - $days * DAY_IN_SECONDS ],
			];
		}
		$query = new WP_User_Query();
		$cursor = static function ( $current ) use ( $query, $after ) {
			if ( $current !== $query ) return;
			global $wpdb;
			$current->query_where .= $wpdb->prepare( " AND {$wpdb->users}.ID > %d", $after );
		};
		add_action( 'pre_user_query', $cursor );
		try {
			$query->prepare_query( $args );
			$query->query();
		} finally {
			remove_action( 'pre_user_query', $cursor );
		}
		$ids = array_map( 'intval', $query->get_results() );
		if ( $ids ) update_meta_cache( 'user', $ids );
		return $ids;
	}

	private static function queue_birthday_retry(int $id, string $date): bool {
		$args = [$id, $date];
		$hook = 'smttool_rewards_birthday_retry';
		return wp_next_scheduled($hook, $args) || wp_schedule_single_event(time() + 5 * MINUTE_IN_SECONDS, $hook, $args);
	}

	public static function retry_birthday(int $id, string $date): void {
		$settings = SMTTOOL_Rewards_Points::get_settings()['auto_actions']['birthday'] ?? [];
		if (empty($settings['enabled']) || (int) $settings['points'] <= 0 || !SMTTOOL_Rewards_Points::is_eligible($id)) return;
		if (substr((string) get_user_meta($id, SMTTOOL_Rewards_Points::META_BIRTHDAY, true), -5) !== substr($date, -5)) return;
		try {
			self::award_birthday($id, (int) substr($date, 0, 4), $settings);
		} catch (Throwable $error) {
			self::queue_birthday_retry($id, $date);
		}
	}

	private static function award_birthday( int $id, int $year, array $settings ): void {
		$lock = SMTTOOL_Concurrency::acquire( 'rewards-birthday-' . $id );
		if (!$lock) throw new RuntimeException('Birthday award is being processed.');
		try {
			if ( (int) get_user_meta( $id, SMTTOOL_Rewards_Points::META_BDAY_YEAR, true ) >= $year ) return;
			$added = SMTTOOL_Rewards_Points::add(
				$id, (int) $settings['points'], 'birthday',
				__( 'Happy Birthday bonus!', 'smt-toolkit' ), 0, 'birthday:' . $year
			);
			update_user_meta( $id, SMTTOOL_Rewards_Points::META_BDAY_YEAR, $year );
			$notify = $settings['notify'] ?? 'popup';
			if ( $added && 'none' !== $notify ) SMTTOOL_Rewards_Emails::notify( $id, (int) $settings['points'], $notify, '', __( 'Birthday Bonus', 'smt-toolkit' ) );
		} finally {
			SMTTOOL_Concurrency::release( $lock );
		}
	}

	/* ============================================================
	   ORDER COMPLETION - EARN POINTS
	============================================================ */

    // on_order_complete() is provided by SMTTOOL_Rewards_Order_Operations.

    // order_operation() is provided by SMTTOOL_Rewards_Order_Operations.

    // mark_points_fee() is provided by SMTTOOL_Rewards_Order_Operations.

    // on_order_complete_locked() is provided by SMTTOOL_Rewards_Order_Operations.

	/** Check for level-up and award bonus. */
    // check_level_up() is provided by SMTTOOL_Rewards_Order_Operations.

	/* ============================================================
	   ORDER REVERSAL - CANCEL / REFUND
	============================================================ */

    // on_order_reverse() is provided by SMTTOOL_Rewards_Order_Operations.

    // on_order_reverse_locked() is provided by SMTTOOL_Rewards_Order_Operations.

	/* ============================================================
	   CART / CHECKOUT - REDEMPTION
	============================================================ */

    // apply_redemption_fee() is provided by SMTTOOL_Rewards_Order_Operations.

    // add_remove_button_to_points_fee() is provided by SMTTOOL_Rewards_Order_Operations.

    // get_current_redeem_cap() is provided by SMTTOOL_Rewards_Order_Operations.
	/** Save redeemed points to order meta when order is placed. */
    // save_redeemed_on_order() is provided by SMTTOOL_Rewards_Order_Operations.

	/** Show redemption input field on cart/checkout. */
	public static function render_redemption_field(): void {

		if ( ! is_user_logged_in() ) return;

		$user_id  = get_current_user_id();
		$settings = SMTTOOL_Rewards_Points::get_settings();

		// Role doesn't qualify at all - show nothing.
		if ( ! SMTTOOL_Rewards_Points::is_role_eligible( $user_id ) ) return;

		// Role qualifies but user explicitly opted out - show opt-out notice only.
		if ( ! SMTTOOL_Rewards_Points::is_enrolled( $user_id ) ) {
			$pname = $settings['point_name_plural'] ?? __( 'points', 'smt-toolkit' );
			?>
			<tr class="smt-rewards-row smt-rewards-row-notice">
				<td colspan="2">
					<div class="smt-rewards-opted-out-notice woocommerce-info">
						<?php echo wp_kses_post( sprintf(
							/* translators: 1: My Account dashboard URL (rewards block lives there), 2: point name */
							__( 'You have opted out of the rewards programme. <a href="%1$s">Opt back in</a> to earn and redeem %2$s.', 'smt-toolkit' ),
							esc_url( wc_get_page_permalink( 'myaccount' ) ),
							esc_html( $pname )
						) ); ?>
					</div>
				</td>
			</tr>
			<?php
			return;
		}

		// Fully eligible - show redemption field.
		$balance = SMTTOOL_Rewards_Points::get_balance( $user_id );
		$pname   = SMTTOOL_Rewards_Points::point_name( $balance );
		$max_pct = (int) ( $settings['max_pay_percentage'] ?? 30 );
		$applied = (int) ( WC()->session ? WC()->session->get( self::SESSION_REDEEM, 0 ) : 0 );
		$effective_applied = min( $applied, $balance, self::get_current_redeem_cap() );

		if ( $effective_applied > 0 ) {
			self::render_applied_redemption_row( $effective_applied );
			return;
		}
		?>
		<tr class="smt-rewards-row">
			<th>
				<?php echo esc_html( sprintf(
					/* translators: %s: point name */
					__( 'Pay with %s', 'smt-toolkit' ),
					$pname
				) ); ?>
			</th>
			<td>
				<div class="smt-rewards-redeem-wrap">
					<span class="smt-rewards-balance-hint">
						<?php echo esc_html( sprintf(
							/* translators: 1: balance, 2: point name, 3: max % */
							__( 'Available: %1$d %2$s (max %3$d%% of total)', 'smt-toolkit' ),
							$balance, $pname, $max_pct
						) ); ?>
					</span>
					<div class="smt-rewards-redeem-field">
						<input
							type="number"
							id="smt-rewards-redeem-input"
							min="0"
							max="<?php echo esc_attr( $balance ); ?>"
							step="1"
							value=""
							class="input-text"
						>
						<button type="button" id="smt-rewards-apply-btn" class="button">
							<?php esc_html_e( 'Apply', 'smt-toolkit' ); ?>
						</button>
					</div>
					<span class="smt-rewards-redeem-msg"></span>
				</div>
			</td>
		</tr>
		<?php
	}

	private static function render_applied_redemption_row( int $points ): void {

		$points = max( 0, $points );
		if ( $points <= 0 ) {
			return;
		}

		?>
		<tr class="smt-rewards-row smt-rewards-row-applied">
			<th>
				<?php echo esc_html( sprintf(
					'%s (%d %s)',
					__( 'Points payment', 'smt-toolkit' ),
					$points,
					SMTTOOL_Rewards_Points::point_name( $points )
				) ); ?>
			</th>
			<td>
				<span class="smt-rewards-applied-amount">
					<?php echo wp_kses_post( wc_price( -$points ) ); ?>
				</span>
				<button type="button" class="button smt-rewards-remove-points">
					<?php esc_html_e( 'Remove', 'smt-toolkit' ); ?>
				</button>
			</td>
		</tr>
		<?php
	}

	/** Show notice to guests about rewards. */
	public static function render_guest_notice(): void {

		if ( is_user_logged_in() ) {
			// Enrolled users see the redemption field instead
			return;
		}

		if ( ! SMTTOOL_Rewards_Points::can_show_public_invitation() ) {
			return;
		}

		$settings = SMTTOOL_Rewards_Points::get_settings();
		$pname    = $settings['point_name_plural'] ?? __( 'rewards', 'smt-toolkit' );
		?>
		<div class="smt-rewards-guest-notice woocommerce-info">
			<?php echo wp_kses_post( sprintf(
				/* translators: 1: link to login, 2: link to register, 3: point name */
				__(
					'Earn %3$s on your order! <a href="%1$s">Log in</a> or <a href="%2$s">register</a> and join the rewards programme.',
					'smt-toolkit'
				),
				esc_url( wc_get_page_permalink( 'myaccount' ) ),
				esc_url( add_query_arg( 'redirect_to', wc_get_cart_url(), wc_get_page_permalink( 'myaccount' ) ) ),
				esc_html( $pname )
			) ); ?>
		</div>
		<?php
	}

	/* ============================================================
	   POPUP NOTIFICATIONS
	============================================================ */

	public static function render_pending_popups(): void {

		if ( ! is_user_logged_in() ) return;

		$user_id = get_current_user_id();
		if ( ! SMTTOOL_Rewards_Points::is_role_eligible( $user_id ) ) return;

		$raw     = get_user_meta( $user_id, SMTTOOL_Rewards_Points::META_POPUP, true );
		if ( ! $raw ) return;

		$pending = json_decode( $raw, true );
		if ( ! is_array( $pending ) || empty( $pending ) ) return;
		$pending = self::normalize_pending_popup_messages( $pending );

		?>
		<div id="smt-rewards-popups" style="display:none;" data-messages="<?php echo esc_attr( wp_json_encode( $pending, JSON_UNESCAPED_UNICODE ) ); ?>"></div>
		<?php
	}

	protected static function normalize_pending_popup_messages( array $pending ): array {
		return array_map(
			static function ( $message ) {
				if ( is_string( $message ) ) {
					return self::restore_unescaped_unicode_sequences( $message );
				}

				if ( ! is_array( $message ) ) {
					return $message;
				}

				foreach ( [ 'subject', 'body' ] as $key ) {
					if ( isset( $message[ $key ] ) && is_string( $message[ $key ] ) ) {
						$message[ $key ] = self::restore_unescaped_unicode_sequences( $message[ $key ] );
					}
				}

				return $message;
			},
			$pending
		);
	}

	protected static function restore_unescaped_unicode_sequences( string $value ): string {
		if ( ! preg_match( '/u[0-9a-fA-F]{4}/', $value ) ) {
			return $value;
		}

		return (string) preg_replace_callback(
			'/u([0-9a-fA-F]{4})/',
			static fn( array $match ): string => html_entity_decode( '&#x' . $match[1] . ';', ENT_NOQUOTES, 'UTF-8' ),
			$value
		);
	}

	/* ============================================================
	   HELPERS
	============================================================ */

	protected static function type_labels(): array {
		return SMTTOOL_Rewards_Points::type_labels();
	}
}
