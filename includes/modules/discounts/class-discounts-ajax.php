<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Discounts_Ajax {

    public static function init() {

        add_action('wp_ajax_smttool_discounts_save_profile',   [__CLASS__, 'save_profile']);
        add_action('wp_ajax_smttool_discounts_get_profile',    [__CLASS__, 'get_profile']);
        add_action('wp_ajax_smttool_discounts_delete_profile', [__CLASS__, 'delete_profile']);
		add_action('wp_ajax_smttool_save_discount_globals',    [__CLASS__, 'save_globals']);
		add_action('wp_ajax_smttool_ac_categories',            [__CLASS__, 'ac_categories']);
		add_action('wp_ajax_smttool_ac_products',              [__CLASS__, 'ac_products']);
		add_action('wp_ajax_smttool_ac_attributes',            [__CLASS__, 'ac_attributes']);

        add_action('wp_ajax_smttool_toggle_profile', [__CLASS__, 'toggle_profile']);

        // Promo
        add_action('wp_ajax_smttool_save_promo_profile',   [__CLASS__, 'save_promo_profile']);
        add_action('wp_ajax_smttool_get_promo_profile',    [__CLASS__, 'get_promo_profile']);
        add_action('wp_ajax_smttool_delete_promo_profile', [__CLASS__, 'delete_promo_profile']);
        add_action('wp_ajax_smttool_save_promo_badge',     [__CLASS__, 'save_promo_badge']);

        // User Levels
        add_action('wp_ajax_smttool_save_user_levels', [__CLASS__, 'save_user_levels']);
    }

    public static function toggle_profile(): void {
        global $wpdb;
        check_ajax_referer('smttool_discounts_nonce', 'nonce');
        if (!current_user_can(SMTTOOL_CAPABILITY)) {
            wp_send_json_error(['message'=>__('Permission denied.', 'smt-toolkit')], 403);
        }
        $id = absint($_POST['id'] ?? 0);
        $kind = isset($_POST['kind']) ? sanitize_key(wp_unslash($_POST['kind'])) : '';
        if (!$id || !is_scalar($_POST['id'] ?? null) || !in_array($kind, ['discount','promo'], true) || !in_array($_POST['enabled'] ?? '', ['0','1'], true)) {
            wp_send_json_error(['message'=>__('Invalid parameters.', 'smt-toolkit')], 400);
        }
        $promo = 'promo' === $kind;
        $enabled = (int) $_POST['enabled'];
        $row = $promo ? SMTTOOL_Discounts_Promo::get_profile($id) : SMTTOOL_Discounts_Module::get_profile($id);
        if (!$row) wp_send_json_error(['message'=>__('Invalid ID', 'smt-toolkit')], 404);
        if ($enabled && SMTTOOL_Discounts_Cron::expired($row)) {
            wp_send_json_error(['message'=>__('Extend the expired profile before enabling it.', 'smt-toolkit')], 409);
        }
        if ((int) $row['enabled'] !== $enabled) {
            $table = $promo ? SMTTOOL_Discounts_Module::get_promo_profiles_table() : SMTTOOL_Discounts_Module::get_profiles_table();
            $where = array_intersect_key($row, array_flip(['id','enabled','date_end','time_start','time_end']));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only toggle the unchanged window, leaving rules intact.
            if (!$wpdb->update($table, ['enabled'=>$enabled], $where)) {
                wp_send_json_error(['message'=>__('Could not change profile status. Reload and try again.', 'smt-toolkit')], 409);
            }
            if (!$promo) {
                $row['enabled'] = $enabled;
                SMTTOOL_Discounts_Cron::schedule_events_for_profile($row);
                SMTTOOL_Discounts_Cron::schedule_async_recalc();
            }
            SMTTOOL_Discounts_Cron::invalidate_profiles();
        }
        wp_send_json_success(['enabled'=>$enabled]);
    }

    private static function check_dates(?string $start, ?string $end): void {
        foreach ([$start, $end] as $date) {
            if (null !== $date && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || !wp_checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4), $date))) {
                wp_send_json_error(['message'=>__('Invalid date range.', 'smt-toolkit')]);
            }
        }
        if ($start && $end && $start > $end) wp_send_json_error(['message'=>__('Invalid date range.', 'smt-toolkit')]);
    }

    /* =========================================================
       AUTOCOMPLETERS
    ========================================================= */

	public static function ac_categories() {
		check_ajax_referer('smttool_discounts_nonce', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		$term = isset($_GET['term']) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';

		$cats = get_terms([
			'taxonomy' => 'product_cat',
			'hide_empty' => false,
			'search' => $term,
			'number' => 10,
		]);
		if (is_wp_error($cats)) {
			wp_send_json([]);
		}

		$out = [];
		foreach ($cats as $c) {
			$out[] = [
				'id'    => (int)$c->term_id,
				'type'  => 'category',
				'label' => $c->name,
				'name'  => $c->name,
				'value' => $c->name,
			];
		}

		wp_send_json($out);
	}

	public static function ac_products() {

		check_ajax_referer( 'smttool_discounts_nonce', 'nonce' );
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		$term = isset( $_GET['term'] )
			? sanitize_text_field( wp_unslash( $_GET['term'] ) )
			: '';

		if ( $term === '' ) {
			wp_send_json( [] );
		}

		global $wpdb;

		$limit = 10;
		$like  = '%' . $wpdb->esc_like( $term ) . '%';
		$id    = is_numeric( $term ) ? absint( $term ) : 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT p.ID, p.post_type, p.post_parent
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_sku'
				WHERE p.post_type IN ('product','product_variation')
				  AND p.post_status = 'publish'
				  AND (p.post_title LIKE %s OR pm.meta_value LIKE %s OR p.ID = %d)
				ORDER BY p.post_title ASC
				LIMIT %d",
				$like, $like, $id, $limit
			)
		);

		if ( empty( $rows ) ) {
			wp_send_json( [] );
		}

		$out = [];
		foreach ( $rows as $row ) {
			$pid = absint( $row->ID );
			if ( ! $pid ) continue;

			$sku = get_post_meta( $pid, '_sku', true );

			if ( $row->post_type === 'product_variation' ) {
				$variation = wc_get_product( $pid );
				if ( ! $variation ) continue;
				$parent = wc_get_product( $row->post_parent );
				if ( ! $parent ) continue;
				$label = $parent->get_name() . ' - ' . wc_get_formatted_variation( $variation, true, false, true );
			} else {
				$product = wc_get_product( $pid );
				if ( ! $product ) continue;
				$label = $product->get_name();
			}

			$out[] = [
				'id'    => $pid,
				'type'  => 'product',
				'label' => $label . ( $sku ? " [{$sku}]" : '' ),
				'name'  => $label,
				'value' => $label,
			];
		}

		wp_send_json( $out );
	}

	public static function ac_attributes() {
		check_ajax_referer('smttool_discounts_nonce', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		$term = isset($_GET['term']) ? sanitize_text_field( wp_unslash( $_GET['term'] ) ) : '';

		$atts = SMTTOOL_Cache::remember_transient(
			'smttool_all_attributes',
			'wc_get_attribute_taxonomies',
			HOUR_IN_SECONDS
		);

		if ( ! is_array( $atts ) || empty( $atts ) ) {
			wp_send_json( [] );
			return;
		}

		$taxonomies = array_map(function($att) {
			return wc_attribute_taxonomy_name($att->attribute_name);
		}, $atts);

		$all_terms = get_terms([
			'taxonomy'   => $taxonomies,
			'hide_empty' => false,
			'search'     => $term,
			'number'     => 30,
		]);

		if ( is_wp_error( $all_terms ) || empty( $all_terms ) ) {
			wp_send_json( [] );
			return;
		}

		$out = [];
		foreach ($all_terms as $t) {
			$tax_label = wc_attribute_label($t->taxonomy);
			$out[] = [
				'id'    => "{$t->taxonomy}:{$t->term_id}",
				'type'  => 'attribute',
				'label' => "{$tax_label}: {$t->name}",
				'name'  => $t->name,
				'value' => $t->name,
			];
		}

		wp_send_json($out);
	}

    /* =========================================================
       DISCOUNT GLOBALS
    ========================================================= */

    public static function save_globals() {
        check_ajax_referer('smttool_discounts_nonce', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

        SMTTOOL_Data_Provider::update_option( 'smttool_discounts_disable_coupons', ! empty( $_POST['disable_coupons'] )  ? 1 : 0 );
        SMTTOOL_Data_Provider::update_option( 'smttool_discounts_show_savings',    ! empty( $_POST['show_savings'] )     ? 1 : 0 );
        SMTTOOL_Data_Provider::update_option( 'smttool_discounts_no_frontend_css', ! empty( $_POST['no_frontend_css'] ) ? 1 : 0 );

        wp_send_json_success();
    }

    /* =========================================================
       DISCOUNT PROFILES
    ========================================================= */

	public static function save_profile() {

		check_ajax_referer('smttool_discounts_nonce', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		global $wpdb;

		$profiles_table = SMTTOOL_Discounts_Module::get_profiles_table();
		$rules_table    = SMTTOOL_Discounts_Module::get_rules_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( $wpdb->prepare("SHOW TABLES LIKE %s", $profiles_table) );
		if ($exists !== $profiles_table) {
			wp_send_json_error(['message' => __('Discount tables are not installed.', 'smt-toolkit')]);
			return;
		}

		$post = wp_unslash($_POST);
		$id   = isset($post['id']) ? (int) $post['id'] : 0;

		$title      = sanitize_text_field($post['title']      ?? '');
		$date_start = sanitize_text_field($post['date_start'] ?? '');
		$date_end   = sanitize_text_field($post['date_end']   ?? '');
		$time_start = sanitize_text_field($post['time_start'] ?? '');
		$time_end   = sanitize_text_field($post['time_end']   ?? '');

		$discount_type  = ($post['discount_type'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
		$discount_value = isset($post['discount_value']) ? (float) $post['discount_value'] : 0.0;
		$discount_value = $discount_type === 'percent'
			? min( 100, max( 0, $discount_value ) )
			: max( 0, $discount_value );
		$priority       = isset($post['priority'])       ? (int)   $post['priority']       : 0;
		$enabled        = !empty($post['enabled'])       ? 1 : 0;

		$badge_text       = sanitize_text_field($post['badge_text']       ?? '');
		$badge_text_color = sanitize_hex_color($post['badge_text_color']  ?? '');
		$badge_bg_color   = sanitize_hex_color($post['badge_bg_color']    ?? '');

        if ($title === '' || $date_start === '' || $date_end === '') {
            wp_send_json_error(['message' => __('Title and dates are required.', 'smt-toolkit')]);
            return;
        }

		// Normalize to H:i:s without any timezone conversion - the stored value is
		// treated as local/site time throughout (schedule, profile_is_active_now, etc.).
		// Using strtotime()+gmdate() was wrong: it applied a UTC offset when the
		// server timezone is not UTC, corrupting the stored hour.
		$normalize_time = static function ( string $t, string $fallback ): string {
			if ( $t === '' ) {
				return $fallback;
			}
			$dt = \DateTime::createFromFormat( 'H:i:s', $t )
				?: \DateTime::createFromFormat( 'H:i', $t );
			return $dt ? $dt->format( 'H:i:s' ) : $fallback;
		};
		$time_start = $normalize_time( $time_start, '00:00:00' );
		$time_end   = $normalize_time( $time_end,   '23:59:59' );

        self::check_dates($date_start, $date_end);
        if (SMTTOOL_Discounts_Cron::expired(compact('date_end','time_start','time_end'))) $enabled = 0;
        $data = [
            'title'            => $title,
            'date_start'       => $date_start,
            'date_end'         => $date_end,
            'time_start'       => $time_start ?: null,
            'time_end'         => $time_end   ?: null,
            'discount_type'    => $discount_type,
            'discount_value'   => $discount_value,
            'badge_text'       => $badge_text,
            'badge_text_color' => $badge_text_color,
            'badge_bg_color'   => $badge_bg_color,
            'priority'         => $priority,
            'enabled'          => $enabled,
        ];
        $format = ['%s','%s','%s','%s','%s','%s','%f','%s','%s','%s','%d','%d'];
        $is_new = ($id <= 0);

		if ($is_new) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $saved = $wpdb->insert($profiles_table, $data, $format);
            $id = (int) $wpdb->insert_id;
        } else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $saved = $wpdb->update($profiles_table, $data, ['id' => $id], $format, ['%d']);
        }

		if ($saved === false || !$id) {
			wp_send_json_error(['message' => __('Could not save profile.', 'smt-toolkit')]);
			return;
		}

		$use_svg  = ! empty($post['use_svg_css']);
		$selector = '.smt-badge.id-' . (int) $id;
		self::load_svg_registry_store();

		if ($use_svg) {
			SMTTOOL_SVG_Registry_Store::ensure_selector($selector);
		} else {
			$removed = SMTTOOL_SVG_Registry_Store::remove_selector($selector);
			if ($removed && class_exists('SMTTOOL_SVG_Registry_Frontend')) {
				SMTTOOL_SVG_Registry_Frontend::recompile_now();
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete( $rules_table, [ 'profile_id' => $id ], [ '%d' ] );

		$rules = json_decode( $post['rules'] ?? '', true );
		if ( ! is_array( $rules ) ) $rules = [];

		foreach ( $rules as $rule ) {
			$allowed_types = ['all', 'category', 'attribute', 'product', 'price', 'in_stock'];
			$allowed_ops   = ['in', 'not_in', 'min', 'max'];
			$allowed_logic = ['and', 'or'];

			$condition_type = in_array($rule['condition_type'] ?? '', $allowed_types, true) ? $rule['condition_type'] : 'all';
			$operator       = in_array($rule['operator']       ?? '', $allowed_ops,   true) ? $rule['operator']       : 'in';
			$logic_op       = in_array($rule['logic_op']       ?? '', $allowed_logic, true) ? $rule['logic_op']       : 'and';
			$values_raw     = $rule['values'] ?? [];
			$parts          = [];

			if ( $condition_type === 'price' ) {
				if ( is_array( $values_raw ) && isset( $values_raw[0] ) ) $parts[] = (float) $values_raw[0];
			} elseif ( in_array( $condition_type, ['in_stock', 'all'], true ) ) {
				$parts = [];
			} elseif ( $condition_type === 'attribute' ) {
				if ( is_array( $values_raw ) ) {
					foreach ( $values_raw as $v ) {
						if ( is_array( $v ) && isset( $v['id'] ) && strpos( $v['id'], ':' ) !== false ) {
							$parts[] = sanitize_text_field( $v['id'] );
						} elseif ( is_string( $v ) && strpos( $v, ':' ) !== false ) {
							$parts[] = sanitize_text_field( $v );
						}
					}
				}
			} else {
				if ( is_array( $values_raw ) ) {
					foreach ( $values_raw as $v ) {
						if ( is_array( $v ) && isset( $v['id'] ) ) {
							$parts[] = absint( $v['id'] );
						} elseif ( is_scalar( $v ) ) {
							$parts[] = sanitize_text_field( (string) $v );
						}
					}
				}
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert( $rules_table, [
				'profile_id'     => $id,
				'condition_type' => $condition_type,
				'operator'       => $operator,
				'logic_op'       => $logic_op,
				'values_json'    => wp_json_encode( $parts ),
			], ['%d','%s','%s','%s','%s'] );
		}

        $profile_row = SMTTOOL_Discounts_Module::get_profile($id);
        if ($profile_row) {
            SMTTOOL_Discounts_Cron::schedule_events_for_profile($profile_row);
        }

		SMTTOOL_Discounts_Cron::schedule_async_recalc();
		SMTTOOL_Discounts_Cron::invalidate_profiles();

        wp_send_json_success([
            'message' => $is_new ? __('Profile created', 'smt-toolkit') : __('Profile updated', 'smt-toolkit'),
            'id'      => $id,
        ]);
    }

    public static function get_profile() {
		check_ajax_referer('smttool_discounts_nonce', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        if ($id <= 0) {
            wp_send_json_error(['message' => __('Invalid ID', 'smt-toolkit')]);
            return;
        }

        $profile = SMTTOOL_Discounts_Module::get_profile($id);
        if (!$profile) {
            wp_send_json_error(['message' => __('Profile not found', 'smt-toolkit')]);
            return;
        }

		$selector = '.smt-badge.id-' . (int) $id;
		self::load_svg_registry_store();
		$profile['use_svg_css'] = SMTTOOL_SVG_Registry_Store::selector_exists($selector);

        $rules = SMTTOOL_Discounts_Module::get_rules_for_profile($id);

        foreach ($rules as &$rule) {
            $vals = $rule['values_json'] ? json_decode($rule['values_json'], true) : [];
            if (!is_array($vals)) $vals = [];
            $rule['values'] = [];

			if ($rule['condition_type'] === 'price') {
				$rule['values'] = isset($vals[0]) ? [(float) $vals[0]] : [];
				continue;
			}
			if (in_array($rule['condition_type'], ['in_stock', 'all'], true)) {
				$rule['values'] = [];
				continue;
			}

			foreach ($vals as $val_item) {
				if ($rule['condition_type'] === 'category') {
					$t = get_term((int)$val_item, 'product_cat');
					if ($t && !is_wp_error($t)) {
						$rule['values'][] = ['id' => (int) $val_item, 'type' => 'category', 'label' => $t->name . " (#{$val_item})"];
					}
				} elseif ($rule['condition_type'] === 'product') {
					$p = wc_get_product((int)$val_item);
					if ($p) {
						$sku = $p->get_sku();
						$rule['values'][] = ['id' => (int) $val_item, 'type' => 'product', 'label' => $p->get_name() . ($sku ? " [{$sku}]" : '') . " (#{$val_item})"];
					}
				} elseif ($rule['condition_type'] === 'attribute') {
					if (strpos($val_item, ':') === false) continue;
					[$tax, $term_id] = explode(':', $val_item, 2);
					$term_id = (int) $term_id;
					$term = get_term($term_id, $tax);
					if ($term && !is_wp_error($term)) {
						$rule['values'][] = ['id' => "{$tax}:{$term_id}", 'type' => 'attribute', 'label' => wc_attribute_label($tax) . ': ' . $term->name];
					}
				}
			}
		}

        $profile['rules'] = $rules;
        wp_send_json_success($profile);
    }

    public static function delete_profile() {
		check_ajax_referer('smttool_discounts_nonce', 'nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

        global $wpdb;
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        if ($id <= 0) {
            wp_send_json_error(['message' => __('Invalid ID', 'smt-toolkit')]);
            return;
        }

		$selector = '.smt-badge.id-' . (int) $id;
		self::load_svg_registry_store();
		$removed = SMTTOOL_SVG_Registry_Store::remove_selector($selector);
		if ($removed && class_exists('SMTTOOL_SVG_Registry_Frontend')) {
			SMTTOOL_SVG_Registry_Frontend::recompile_now();
		}

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(SMTTOOL_Discounts_Module::get_profiles_table(), ['id'         => $id], ['%d']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(SMTTOOL_Discounts_Module::get_rules_table(),    ['profile_id' => $id], ['%d']);
        wp_clear_scheduled_hook('smttool_discounts_profile_recalc', [$id]);
		SMTTOOL_Discounts_Cron::schedule_async_recalc();
		SMTTOOL_Discounts_Cron::invalidate_profiles();
        wp_send_json_success(['message' => __('Profile deleted', 'smt-toolkit')]);
    }

    /* =========================================================
       PROMO BADGE
    ========================================================= */

    public static function save_promo_badge() {
        check_ajax_referer('smttool_discounts_nonce', 'nonce');
        if (!current_user_can(SMTTOOL_CAPABILITY)) {
            wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
            return;
        }

        $post  = wp_unslash($_POST);
        $use_svg = ! empty($post['use_svg']);

        // Preserve the previously-saved colours when the new input can't be
        // parsed, instead of snapping to the hard-coded default. normalize_hex_color()
        // also accepts #rgb / #rrggbbaa / no-hash / whitespace, which the strict
        // sanitize_hex_color() would otherwise silently reject (the reason the
        // background colour kept reverting to the default).
        $existing = class_exists('SMTTOOL_Discounts_Promo') ? SMTTOOL_Discounts_Promo::get_badge() : [];

        $badge = [
            'text'       => sanitize_text_field($post['text'] ?? ''),
            'text_color' => self::normalize_hex_color($post['text_color'] ?? '') ?: ($existing['text_color'] ?? '#ffffff'),
            'bg_color'   => self::normalize_hex_color($post['bg_color'] ?? '')   ?: ($existing['bg_color']   ?? '#e63946'),
            'use_svg'    => $use_svg,
        ];

        SMTTOOL_Data_Provider::update_option( 'smttool_promo_badge', wp_json_encode( $badge ) );

        // SVG registry integration
        self::load_svg_registry_store();
        if (class_exists('SMTTOOL_SVG_Registry_Store')) {
            $selector = '.smt-promo-badge.smt-svg-badge';
            if ($use_svg) {
                SMTTOOL_SVG_Registry_Store::ensure_selector($selector);
            } else {
                $removed = SMTTOOL_SVG_Registry_Store::remove_selector($selector);
                if ($removed && class_exists('SMTTOOL_SVG_Registry_Frontend')) {
                    SMTTOOL_SVG_Registry_Frontend::recompile_now();
                }
            }
        }

        wp_send_json_success();
    }

    /* =========================================================
       PROMO PROFILES
    ========================================================= */

    public static function save_promo_profile() {
        check_ajax_referer('smttool_discounts_nonce', 'nonce');
        if (!current_user_can(SMTTOOL_CAPABILITY)) {
            wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
            return;
        }

        global $wpdb;
        $pt   = SMTTOOL_Discounts_Module::get_promo_profiles_table();
        $ct   = SMTTOOL_Discounts_Module::get_promo_conditions_table();
        $rt   = SMTTOOL_Discounts_Module::get_promo_rewards_table();
        $post = wp_unslash($_POST);

        $id         = (int) ($post['id']       ?? 0);
        $title      = sanitize_text_field($post['title'] ?? '');
        $priority   = (int) ($post['priority'] ?? 0);
        $enabled    = !empty($post['enabled']) ? 1 : 0;
        $date_start = sanitize_text_field($post['date_start'] ?? '');
        $date_end   = sanitize_text_field($post['date_end']   ?? '');

        // Allow empty dates (means always active)
        $date_start = $date_start !== '' ? $date_start : null;
        $date_end   = $date_end   !== '' ? $date_end   : null;

        if ($title === '') {
            wp_send_json_error(['message' => __('Title is required.', 'smt-toolkit')]);
            return;
        }

        self::check_dates($date_start, $date_end);
        if (SMTTOOL_Discounts_Cron::expired(compact('date_end'))) $enabled = 0;

        // Profile-level threshold (v1.2.0): conditions are AND-combined into a
        // single intersection; this is the shared "qty OR sum" requirement.
        $value_type = in_array($post['condition_value_type'] ?? '', ['qty', 'sum'], true)
            ? $post['condition_value_type']
            : 'qty';
        $threshold  = (float) ($post['condition_threshold'] ?? 1);
        $threshold  = $value_type === 'qty' ? max(1, (int) round($threshold)) : max(0.01, $threshold);

        // Logic between rewards: 'and' = all rewards apply, 'or' = customer gets one.
        $reward_logic = (($post['reward_logic'] ?? 'and') === 'or') ? 'or' : 'and';

        $data   = [
            'title'                => $title,
            'date_start'           => $date_start,
            'date_end'             => $date_end,
            'condition_value_type' => $value_type,
            'condition_threshold'  => $threshold,
            'reward_logic'         => $reward_logic,
            'priority'             => $priority,
            'enabled'              => $enabled,
        ];
        $format = ['%s', '%s', '%s', '%s', '%f', '%s', '%d', '%d'];
        $is_new = $id <= 0;

        if ($is_new) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->insert($pt, $data, $format);
            $id = (int) $wpdb->insert_id;
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update($pt, $data, ['id' => $id], $format, ['%d']);
        }

        if (!$id) {
            wp_send_json_error(['message' => __('Could not save promo profile.', 'smt-toolkit')]);
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete($ct, ['profile_id' => $id], ['%d']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete($rt, ['profile_id' => $id], ['%d']);

        // --- Conditions ---
        $conditions_raw = json_decode($post['conditions'] ?? '[]', true);
        if (!is_array($conditions_raw)) $conditions_raw = [];

        $allowed_ctypes  = ['product', 'category', 'attribute'];
        $allowed_matches = ['any', 'all'];
        $sort = 0;

        foreach ($conditions_raw as $cond) {
            $ctype   = in_array($cond['condition_type'] ?? '', $allowed_ctypes,  true) ? $cond['condition_type'] : 'product';
            $match   = in_array($cond['match_type']     ?? '', $allowed_matches, true) ? $cond['match_type']     : 'any';
            $qty_min = max(1, (int) ($cond['quantity_min'] ?? 1));
            $values  = is_array($cond['values'] ?? null) ? $cond['values'] : [];

            $clean = [];
            foreach ($values as $v) {
                if (!is_array($v)) continue;
                $vid   = $ctype === 'attribute' ? sanitize_text_field($v['id'] ?? '') : absint($v['id'] ?? 0);
                $label = sanitize_text_field($v['label'] ?? '');
                $vtype = sanitize_text_field($v['type']  ?? $ctype);
                if ($vid) $clean[] = ['id' => $vid, 'label' => $label, 'type' => $vtype];
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->insert($ct, [
                'profile_id'     => $id,
                'condition_type' => $ctype,
                'match_type'     => $match,
                'quantity_min'   => $qty_min,
                'values_json'    => wp_json_encode($clean),
                'sort_order'     => $sort++,
            ], ['%d','%s','%s','%d','%s','%d']);
        }

        // --- Rewards ---
        $rewards_raw = json_decode($post['rewards'] ?? '[]', true);
        if (!is_array($rewards_raw)) $rewards_raw = [];

        $allowed_rtypes = ['product', 'category_discount', 'attribute_discount'];
        $sort = 0;

        foreach ($rewards_raw as $rew) {
            $rtype        = in_array($rew['reward_type'] ?? '', $allowed_rtypes, true) ? $rew['reward_type'] : 'product';
            $discount_pct = min(100, max(0, (float) ($rew['discount_percent'] ?? 100)));
            $values       = is_array($rew['values'] ?? null) ? $rew['values'] : [];

            $clean = [];
            foreach ($values as $v) {
                if (!is_array($v)) continue;
                $vid   = $rtype === 'attribute_discount' ? sanitize_text_field($v['id'] ?? '') : absint($v['id'] ?? 0);
                $label = sanitize_text_field($v['label'] ?? '');
                $vtype = sanitize_text_field($v['type']  ?? '');
                if ($vid) $clean[] = ['id' => $vid, 'label' => $label, 'type' => $vtype];
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->insert($rt, [
                'profile_id'       => $id,
                'reward_type'      => $rtype,
                'discount_percent' => $discount_pct,
                'values_json'      => wp_json_encode($clean),
                'sort_order'       => $sort++,
            ], ['%d','%s','%f','%s','%d']);
        }

        SMTTOOL_Discounts_Cron::invalidate_profiles();

        wp_send_json_success([
            'message' => $is_new ? __('Promo profile created', 'smt-toolkit') : __('Promo profile updated', 'smt-toolkit'),
            'id'      => $id,
        ]);
    }

    public static function get_promo_profile() {
        check_ajax_referer('smttool_discounts_nonce', 'nonce');
        if (!current_user_can(SMTTOOL_CAPABILITY)) {
            wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
            return;
        }

        $id = absint($_GET['id'] ?? 0);
        if (!$id) {
            wp_send_json_error(['message' => __('Invalid ID', 'smt-toolkit')]);
            return;
        }

        $profile = SMTTOOL_Discounts_Promo::get_profile($id);
        if (!$profile) {
            wp_send_json_error(['message' => __('Not found', 'smt-toolkit')]);
            return;
        }

        $conditions = SMTTOOL_Discounts_Promo::get_profile_conditions($id);
        $rewards    = SMTTOOL_Discounts_Promo::get_profile_rewards($id);

        foreach ($conditions as &$cond) {
            $vals  = json_decode($cond['values_json'] ?? '[]', true);
            $ctype = $cond['condition_type'] ?? 'product';
            $resolved = [];
            foreach ((array) $vals as $v) {
                $vid = $v['id'] ?? '';
                if ($ctype === 'product') {
                    $p = wc_get_product((int) $vid);
                    if ($p) $resolved[] = ['id' => (int) $vid, 'type' => 'product', 'label' => $p->get_name() . " (#{$vid})"];
                } elseif ($ctype === 'category') {
                    $t = get_term((int) $vid, 'product_cat');
                    if ($t && !is_wp_error($t)) $resolved[] = ['id' => (int) $vid, 'type' => 'category', 'label' => $t->name . " (#{$vid})"];
                } elseif ($ctype === 'attribute' && strpos((string) $vid, ':') !== false) {
                    [$tax, $term_id] = explode(':', (string) $vid, 2);
                    $t = get_term((int) $term_id, $tax);
                    if ($t && !is_wp_error($t)) $resolved[] = ['id' => $vid, 'type' => 'attribute', 'label' => wc_attribute_label($tax) . ': ' . $t->name];
                }
            }
            $cond['values'] = $resolved;
        }
        unset($cond);

        foreach ($rewards as &$rew) {
            $vals  = json_decode($rew['values_json'] ?? '[]', true);
            $rtype = $rew['reward_type'] ?? 'product';
            $resolved = [];
            foreach ((array) $vals as $v) {
                $vid = $v['id'] ?? '';
                if ($rtype === 'product') {
                    $p = wc_get_product((int) $vid);
                    if ($p) $resolved[] = ['id' => (int) $vid, 'type' => 'product', 'label' => $p->get_name() . " (#{$vid})"];
                } elseif ($rtype === 'category_discount') {
                    $t = get_term((int) $vid, 'product_cat');
                    if ($t && !is_wp_error($t)) $resolved[] = ['id' => (int) $vid, 'type' => 'category', 'label' => $t->name . " (#{$vid})"];
                } elseif ($rtype === 'attribute_discount' && strpos((string) $vid, ':') !== false) {
                    [$tax, $term_id] = explode(':', (string) $vid, 2);
                    $t = get_term((int) $term_id, $tax);
                    if ($t && !is_wp_error($t)) $resolved[] = ['id' => $vid, 'type' => 'attribute', 'label' => wc_attribute_label($tax) . ': ' . $t->name];
                }
            }
            $rew['values'] = $resolved;
        }
        unset($rew);

        $profile['conditions'] = $conditions;
        $profile['rewards']    = $rewards;

        wp_send_json_success($profile);
    }

    public static function delete_promo_profile() {
        check_ajax_referer('smttool_discounts_nonce', 'nonce');
        if (!current_user_can(SMTTOOL_CAPABILITY)) {
            wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
            return;
        }

        global $wpdb;
        $id = absint($_POST['id'] ?? 0);
        if (!$id) {
            wp_send_json_error(['message' => __('Invalid ID', 'smt-toolkit')]);
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete(SMTTOOL_Discounts_Module::get_promo_profiles_table(),   ['id'         => $id], ['%d']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete(SMTTOOL_Discounts_Module::get_promo_conditions_table(), ['profile_id' => $id], ['%d']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete(SMTTOOL_Discounts_Module::get_promo_rewards_table(),    ['profile_id' => $id], ['%d']);

        SMTTOOL_Discounts_Cron::invalidate_profiles();

        wp_send_json_success(['message' => __('Promo profile deleted', 'smt-toolkit')]);
    }

    /* =========================================================
       USER LEVELS
    ========================================================= */

    public static function save_user_levels() {
        check_ajax_referer('smttool_discounts_nonce', 'nonce');
        if (!current_user_can(SMTTOOL_CAPABILITY)) {
            wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
            return;
        }

        $post        = wp_unslash($_POST);
        $enabled     = !empty($post['enabled']);
        $period_days = max(0, (int) ($post['period_days'] ?? 365));
        $levels_raw  = json_decode($post['levels'] ?? '[]', true);
        if (!is_array($levels_raw)) $levels_raw = [];

        $levels  = [];
        $next_id = 1;
        foreach ($levels_raw as $lvl) {
            $levels[] = [
                'id'               => $next_id++,
                'name'             => sanitize_text_field($lvl['name']             ?? ''),
                'role'             => sanitize_text_field($lvl['role']             ?? ''),
                'threshold'        => max(0, (float) ($lvl['threshold']            ?? 0)),
                'discount_percent' => min(100, max(0, (float) ($lvl['discount_percent'] ?? 0))),
                'bonus_percent'    => min(100, max(0, (float) ($lvl['bonus_percent']    ?? 0))),
            ];
        }

        $config = ['enabled' => $enabled, 'period_days' => $period_days, 'levels' => $levels];

        if (!class_exists('SMTTOOL_Discounts_User_Levels')) {
            require_once __DIR__ . '/class-discounts-user-levels.php';
        }

        SMTTOOL_Discounts_User_Levels::save_config($config);
        wp_send_json_success(['message' => __('User levels saved', 'smt-toolkit')]);
    }

    /* =========================================================
       PRIVATE HELPERS
    ========================================================= */

	private static function load_svg_registry_store(): void {
		if (!class_exists('SMTTOOL_SVG_Registry_Store')) {
			require_once SMTTOOL_PATH . 'includes/modules/svg-registry/class-svg-registry-store.php';
		}
	}

	/**
	 * Normalize a user-entered colour to a #rrggbb (or #rgb) hex.
	 *
	 * Tolerant of the common real-world inputs the strict core
	 * sanitize_hex_color() rejects outright: surrounding whitespace, a missing
	 * leading '#', and 8-digit #rrggbbaa values (alpha is dropped) emitted by
	 * many OS / browser colour pickers. Returns '' when no valid colour can be
	 * derived, so the caller can fall back to the previously-saved value.
	 */
	private static function normalize_hex_color( $value ): string {
		$value = strtolower( trim( (string) $value ) );
		if ( '' === $value ) {
			return '';
		}
		$value = ltrim( $value, '#' );
		if ( ! preg_match( '/^([0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/', $value ) ) {
			return '';
		}
		if ( 8 === strlen( $value ) ) {
			$value = substr( $value, 0, 6 ); // drop alpha channel
		}
		return (string) ( sanitize_hex_color( '#' . $value ) ?: '' );
	}
}
