<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Discounts_Module {

    const PROFILES_TABLE         = 'smttool_discount_profiles';
    const RULES_TABLE            = 'smttool_discount_rules';
    const PROMO_PROFILES_TABLE   = 'smttool_promo_profiles';
    const PROMO_CONDITIONS_TABLE = 'smttool_promo_conditions';
    const PROMO_REWARDS_TABLE    = 'smttool_promo_rewards';
    const META_ACTIVE_PROFILE    = '_smttool_discount_active_profile';
	const DB_VERSION = '1.2.0';

    public static function db_version() {
        return self::DB_VERSION;
    }

    public static function db_option_key() {
        return 'smttool_discounts_db_version';
    }

    public function init() {
        require_once __DIR__ . '/class-discounts-rules.php';
        require_once __DIR__ . '/class-discounts-cron.php';
        require_once __DIR__ . '/class-discounts-user-levels.php';
        require_once __DIR__ . '/class-discounts-promo.php';
        SMTTOOL_Discounts_Cron::init();
        SMTTOOL_Discounts_Promo::init();
        SMTTOOL_Discounts_User_Levels::init();

        if ( is_admin() ) {
            require_once __DIR__ . '/class-discounts-ajax.php';
            SMTTOOL_Discounts_Ajax::init();
        }

        if ( ! is_admin() || wp_doing_ajax() ) {
            require_once __DIR__ . '/class-discounts-cart.php';
            require_once __DIR__ . '/class-discounts-badge.php';
            SMTTOOL_Discounts_Cart::init();
            SMTTOOL_Discounts_Badge::init();
        }

        self::register_cache_invalidation();
        add_action( 'smttool_module_disabled', [ $this, 'on_module_disabled' ] );
        add_action( 'smttool_deactivate',      [ $this, 'on_plugin_deactivate' ], 1 );
    }

    /**
     * install
     */
    public static function install() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $profiles_table = $wpdb->prefix . self::PROFILES_TABLE;
        $rules_table    = $wpdb->prefix . self::RULES_TABLE;
        $promo_profiles_table   = $wpdb->prefix . self::PROMO_PROFILES_TABLE;
        $promo_conditions_table = $wpdb->prefix . self::PROMO_CONDITIONS_TABLE;
        $promo_rewards_table    = $wpdb->prefix . self::PROMO_REWARDS_TABLE;

        $sql_profiles = "
        CREATE TABLE {$profiles_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            title VARCHAR(255) NOT NULL,
            date_start DATE NOT NULL,
            date_end DATE NOT NULL,
            time_start TIME NULL DEFAULT NULL,
            time_end TIME NULL DEFAULT NULL,
            discount_type ENUM('percent','fixed') NOT NULL DEFAULT 'percent',
            discount_value DECIMAL(10,2) NOT NULL DEFAULT 0,
            badge_text VARCHAR(255) NULL,
            badge_text_color VARCHAR(20) NULL,
            badge_bg_color VARCHAR(20) NULL,
            priority INT NOT NULL DEFAULT 0,
            enabled TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY (id),
            KEY enabled (enabled),
            KEY date_range (date_start, date_end),
            KEY priority (priority)
        ) {$charset_collate};
        ";

        $sql_rules = "
        CREATE TABLE {$rules_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            profile_id BIGINT UNSIGNED NOT NULL,
            condition_type ENUM('all','category','attribute','product','price','in_stock') NOT NULL DEFAULT 'all',
            operator ENUM('in','not_in','min','max') NOT NULL DEFAULT 'in',
            logic_op ENUM('and','or') NOT NULL DEFAULT 'and',
            values_json LONGTEXT NULL,
            PRIMARY KEY (id),
            KEY profile_id (profile_id)
        ) {$charset_collate};
        ";

        $sql_promo_profiles = "
        CREATE TABLE {$promo_profiles_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            title VARCHAR(255) NOT NULL,
            date_start DATE NULL DEFAULT NULL,
            date_end DATE NULL DEFAULT NULL,
            condition_value_type VARCHAR(10) NOT NULL DEFAULT 'qty',
            condition_threshold DECIMAL(10,2) NOT NULL DEFAULT 1,
            reward_logic VARCHAR(3) NOT NULL DEFAULT 'and',
            priority INT NOT NULL DEFAULT 0,
            enabled TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY (id),
            KEY enabled (enabled),
            KEY date_range (date_start, date_end)
        ) {$charset_collate};
        ";

        $sql_promo_conditions = "
        CREATE TABLE {$promo_conditions_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            profile_id BIGINT UNSIGNED NOT NULL,
            condition_type ENUM('product','category','attribute') NOT NULL DEFAULT 'product',
            match_type ENUM('any','all') NOT NULL DEFAULT 'any',
            quantity_min INT NOT NULL DEFAULT 1,
            values_json LONGTEXT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY profile_id (profile_id)
        ) {$charset_collate};
        ";

        $sql_promo_rewards = "
        CREATE TABLE {$promo_rewards_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            profile_id BIGINT UNSIGNED NOT NULL,
            reward_type ENUM('product','category_discount','attribute_discount') NOT NULL DEFAULT 'product',
            discount_percent DECIMAL(5,2) NOT NULL DEFAULT 100,
            values_json LONGTEXT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY profile_id (profile_id)
        ) {$charset_collate};
        ";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql_profiles);
        dbDelta($sql_rules);
        dbDelta($sql_promo_profiles);
        dbDelta($sql_promo_conditions);
        dbDelta($sql_promo_rewards);

        // Migration: convert any empty-string date values to NULL in promo_profiles.
        // MySQL strict mode rejects comparing DATE columns with '' so these must be NULL.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query( "UPDATE {$promo_profiles_table} SET date_start = NULL WHERE date_start = ''" );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query( "UPDATE {$promo_profiles_table} SET date_end   = NULL WHERE date_end   = ''" );

        // One-time migration to the profile-level threshold model (v1.2.0):
        // seed condition_threshold from the legacy per-condition quantity_min
        // (largest among a profile's conditions). Guarded by an option flag so a
        // later upgrade never overwrites admin-set thresholds.
        if ( ! get_option( 'smttool_promo_threshold_migrated' ) ) {
            // Table names are internal ($wpdb->prefix + plugin constants), not user
            // input, and cannot be passed through $wpdb->prepare() placeholders.
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            $wpdb->query(
                "UPDATE {$promo_profiles_table} p
                 SET p.condition_threshold = GREATEST( 1, COALESCE(
                     ( SELECT MAX( c.quantity_min ) FROM {$promo_conditions_table} c WHERE c.profile_id = p.id ),
                     1
                 ) )"
            );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
            update_option( 'smttool_promo_threshold_migrated', 1, false );
        }
    }

	/* --------- HELPERS --------- */

    public static function get_profiles_table() {
        global $wpdb;
        return $wpdb->prefix . self::PROFILES_TABLE;
    }

    public static function get_rules_table() {
        global $wpdb;
        return $wpdb->prefix . self::RULES_TABLE;
    }

    public static function get_promo_profiles_table() {
        global $wpdb;
        return $wpdb->prefix . self::PROMO_PROFILES_TABLE;
    }

    public static function get_promo_conditions_table() {
        global $wpdb;
        return $wpdb->prefix . self::PROMO_CONDITIONS_TABLE;
    }

    public static function get_promo_rewards_table() {
        global $wpdb;
        return $wpdb->prefix . self::PROMO_REWARDS_TABLE;
    }

    /**
     * get_all_product_ids
     */
    public static function get_all_product_ids(): array {

		return SMTTOOL_Cache::remember_cached(
			'smttool_discounts_all_product_ids',
			static function () {
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$ids = $wpdb->get_col( "
					SELECT ID
					FROM {$wpdb->posts}
					WHERE post_type IN ('product', 'product_variation')
					  AND post_status = 'publish'
				" );
				if ( ! $ids ) {
					return [];
				}
				return array_values( array_unique( array_map( 'intval', $ids ) ) );
			},
			HOUR_IN_SECONDS
		);
	}

    /**
     * active_profiles
     */
	public static function get_active_profiles() {
		return SMTTOOL_Cache::remember(
			'smttool_discounts_active_profiles',
			static function () {
				global $wpdb;

				// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter
				$table = SMTTOOL_Discounts_Module::get_profiles_table();

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$table_exists = ( $wpdb->get_var(
					$wpdb->prepare( 'SHOW TABLES LIKE %s', $table )
				) === $table );

				if ( ! $table_exists ) {
					return [];
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$profiles = $wpdb->get_results(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"SELECT * FROM {$table}
						WHERE enabled = 1
						ORDER BY priority DESC, id DESC",
					ARRAY_A
				);

				if ( ! $profiles ) {
					return [];
				}

				return array_values(
					array_filter(
						$profiles,
						static fn( array $profile ): bool => SMTTOOL_Discounts_Module::is_profile_active_now( $profile )
					)
				);
			}
		);
	}

	public static function is_profile_active_now( array $profile, ?DateTimeInterface $now = null ): bool {

		if ( empty( $profile['enabled'] ) ) {
			return false;
		}

		$date_start = (string) ( $profile['date_start'] ?? '' );
		$date_end   = (string) ( $profile['date_end'] ?? '' );
		if ( $date_start === '' || $date_end === '' ) {
			return false;
		}

		$now = $now ?: current_datetime();

		$current_date = $now->format( 'Y-m-d' );
		$current_time = $now->format( 'H:i:s' );

		$time_start = ! empty( $profile['time_start'] ) ? (string) $profile['time_start'] : '00:00:00';
		$time_end   = ! empty( $profile['time_end'] )   ? (string) $profile['time_end']   : '23:59:59';

		if ( $current_date < $date_start ) {
			return false;
		}

		if ( $time_start <= $time_end ) {
			if ( $current_date > $date_end ) {
				return false;
			}
			return $current_time >= $time_start && $current_time <= $time_end;
		}

		$start_plus_one = ( new DateTimeImmutable( $date_start, wp_timezone() ) )->modify( '+1 day' )->format( 'Y-m-d' );
		$end_plus_one   = ( new DateTimeImmutable( $date_end, wp_timezone() ) )->modify( '+1 day' )->format( 'Y-m-d' );

		if ( $current_time >= $time_start ) {
			return $current_date >= $date_start && $current_date <= $date_end;
		}

		if ( $current_time <= $time_end ) {
			return $current_date >= $start_plus_one && $current_date <= $end_plus_one;
		}

		return false;
	}

    public static function get_profile( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$table = self::get_profiles_table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE id = %d",
				absint( $id )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

    public static function get_rules_for_profile( $profile_id ) {
		global $wpdb;

		$table = self::get_rules_table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE profile_id = %d ORDER BY id ASC",
				absint( $profile_id )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	public function render_admin() {
        require_once __DIR__ . '/class-discounts-admin.php';
        SMTTOOL_Discounts_Admin::render_page();
    }

	protected static function register_cache_invalidation() {

        add_action( 'save_post_product', static function () {
            SMTTOOL_Cache::forget_cached( 'smttool_discounts_all_product_ids' );
        } );

        add_action( 'save_post_product_variation', static function () {
            SMTTOOL_Cache::forget_cached( 'smttool_discounts_all_product_ids' );
        } );
    }

	public function on_module_disabled($module_key) {

		if ($module_key !== 'discounts') {
			return;
		}

		SMTTOOL_Discounts_Cron::clear_all_events();
		SMTTOOL_Discounts_Cron::begin_cleanup();
	}

	public function on_plugin_deactivate() {
		// No plugin worker can run after deactivation. Drain the same bounded batches now.
		SMTTOOL_Discounts_Cron::finish_cleanup();
		SMTTOOL_Discounts_Cron::clear_all_events();
	}
}
