<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_Discounts_Cron {

    /** Read-only CRM scope; uses the same rule engine as the storefront recalculation. */
    public static function crm_profile_product_ids(array $ids,array $profile,array $rules): array {
        $id = (int) $profile['id'];
        $lookup = self::build_lookup($ids, [$profile], [$id => $rules]);
        $sets = self::build_profile_sets([$profile], $lookup, [$id => $rules]);
        return array_values(array_filter($ids, static fn($product_id) => isset($sets[$id]['set'][$product_id])));
    }

	const CLEANUP_HOOK = 'smttool_discount_cleanup';
	const CLEANUP_PENDING = 'smttool_discount_cleanup_pending';
	const SHARED_PURGE = 'smttool_discount_shared_purge';
	const EXPIRY_HOOK = 'smttool_discounts_expiry';
	const DAILY_HOOK   = 'smttool_discounts_daily_recalc';
	const PROFILE_HOOK = 'smttool_discounts_profile_recalc';
	const ASYNC_HOOK   = 'smttool_discounts_async_recalc';
	const RECALC_OFFSET_OPTION  = 'smttool_discounts_recalc_cursor_v2';
	const RECALC_VERSION_OPTION = 'smttool_discounts_recalc_version';
	const RECALC_CHANGED_OPTION = 'smttool_discounts_recalc_changed';
	const RECALC_PARENTS_OPTION = 'smttool_discounts_recalc_parents';
	const PENDING_REFRESH = 'smttool_discount_batch_refresh';

	public static function init() {

		add_action(self::EXPIRY_HOOK, [__CLASS__, 'expire_profiles']);
		add_action(self::DAILY_HOOK, [__CLASS__, 'refresh_profile_schedule']);
		if (!wp_next_scheduled(self::EXPIRY_HOOK)) {
			wp_schedule_single_event(time() + 5, self::EXPIRY_HOOK);
		}
		add_action(self::DAILY_HOOK, [__CLASS__, 'recalculate_all_discounts']);
		add_action(self::PROFILE_HOOK, [__CLASS__, 'handle_profile_recalc'], 10, 1);
		add_action(self::ASYNC_HOOK,   [__CLASS__, 'recalculate_all_discounts']);

		if (!get_option('smttool_discount_daily_windows_ready')) {
			if (wp_next_scheduled(self::CLEANUP_HOOK) || get_option(self::CLEANUP_PENDING)) self::cancel_cleanup();
			self::schedule_async_recalc();
		}
		if (!wp_next_scheduled(self::DAILY_HOOK)) {
			wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', self::DAILY_HOOK);
		}
	}

	/* ---------------------------------------------------------
	 * PROFILE SCHEDULING
	 * --------------------------------------------------------- */

	/** The final second belongs to the profile, including the last overnight window. */
	public static function expired(array $row, ?DateTimeImmutable $now = null): bool {
		if (empty($row['date_end'])) return false;
		$from = ($row['time_start'] ?? '') ?: '00:00:00';
		$to = ($row['time_end'] ?? '') ?: '23:59:59';
		$last = new DateTimeImmutable($row['date_end'] . ' ' . $to, wp_timezone());
		if ($from > $to) $last = $last->modify('+1 day');
		return ($now ?? current_datetime())->getTimestamp() > $last->getTimestamp();
	}

	public static function invalidate_profiles(): void {
		SMTTOOL_Cache::forget('smttool_discounts_active_profiles');
		SMTTOOL_Discounts_Promo::flush_request_cache();
		do_action('smttool_discounts_promotions_changed');
	}

	/** A local midnight sweep covers undated starts, existing installs and missed events. */
	public static function expire_profiles(): void {
		global $wpdb;
		$now = current_datetime();
		if (!wp_next_scheduled(self::EXPIRY_HOOK)) {
			wp_schedule_single_event($now->modify('tomorrow midnight')->getTimestamp(), self::EXPIRY_HOOK);
		}
		$today = $now->format('Y-m-d');
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional update of expired promo profiles only.
		$changed = $wpdb->query($wpdb->prepare('UPDATE %i SET enabled = 0 WHERE enabled = 1 AND date_end < %s', SMTTOOL_Discounts_Module::get_promo_profiles_table(), $today));
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Overnight windows can cross the final date.
		$rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE enabled = 1 AND date_end <= %s', SMTTOOL_Discounts_Module::get_profiles_table(), $today), ARRAY_A);
		$disabled = false;
		foreach ((array) $rows as $row) {
			if (self::expired($row, $now) && self::disable_expired($row)) $disabled = true;
		}
		if ($disabled) self::schedule_async_recalc();
		if ($changed || $disabled) self::invalidate_profiles();
	}

	private static function disable_expired(array $row): bool {
		global $wpdb;
		// Match the original window so a concurrent extension cannot be overwritten.
		$where = array_intersect_key($row, array_flip(['id','enabled','date_end','time_start','time_end']));
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare and set the live profile.
		$changed = $wpdb->update(SMTTOOL_Discounts_Module::get_profiles_table(), ['enabled'=>0], $where);
		if ($changed) wp_clear_scheduled_hook(self::PROFILE_HOOK, [(int) $row['id']]);
		return (bool) $changed;
	}

	public static function refresh_profile_schedule(): void {
		global $wpdb;
		$table = SMTTOOL_Discounts_Module::get_profiles_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rebuild cron boundaries from the current enabled profiles in the module table.
		$profiles = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE enabled = 1', $table), ARRAY_A);
		foreach ((array) $profiles as $profile) self::schedule_events_for_profile($profile);
	}

	public static function schedule_events_for_profile(array $profile) {

		$id = (int) ($profile['id'] ?? 0);
		if (!$id) return;

		if (empty($profile['enabled']) || empty($profile['date_start']) || empty($profile['date_end'])) {
			wp_clear_scheduled_hook(self::PROFILE_HOOK, [$id]);
			return;
		}
		$now = current_datetime();
		[$start, $end] = self::profile_window($profile, $now);
		$boundary = $start > $now ? $start->getTimestamp() : $end->getTimestamp() + 1;
		$next = wp_next_scheduled(self::PROFILE_HOOK, [$id]);
		if ($next === $boundary) return;
		if ($next) wp_clear_scheduled_hook(self::PROFILE_HOOK, [$id]);
		if ($boundary > $now->getTimestamp()) {
			wp_schedule_single_event($boundary, self::PROFILE_HOOK, [$id]);
		}
	}

	/** Active window, or the nearest upcoming window, in store-local calendar time. */
	private static function profile_window(array $profile, DateTimeImmutable $now): array {
		$zone = wp_timezone();
		$from = ($profile['time_start'] ?? '') ?: '00:00:00';
		$to = ($profile['time_end'] ?? '') ?: '23:59:59';
		$first = $profile['date_start'];
		$last = $profile['date_end'];
		if ($from === '00:00:00' && $to === '23:59:59') {
			return [new DateTimeImmutable("$first $from", $zone), new DateTimeImmutable("$last $to", $zone)];
		}
		$day = $now->setTimezone($zone)->setTime(0, 0);
		$clock = $now->setTimezone($zone)->format('H:i:s');
		if ($to < $from && $clock <= $to) $day = $day->modify('-1 day');
		if ($to >= $from && $clock > $to) $day = $day->modify('+1 day');
		$date = max($first, min($last, $day->format('Y-m-d')));
		$start = new DateTimeImmutable("$date $from", $zone);
		$end = new DateTimeImmutable("$date $to", $zone);
		return [$start, $to < $from ? $end->modify('+1 day') : $end];
	}

	public static function handle_profile_recalc($profile_id) {
		$profile = SMTTOOL_Discounts_Module::get_profile($profile_id);
		if (!empty($profile['enabled']) && self::expired($profile)) {
			if (self::disable_expired($profile)) self::invalidate_profiles();
		} elseif ($profile) {
			self::schedule_events_for_profile($profile);
		}
		self::schedule_async_recalc();
	}

	public static function schedule_async_recalc(): void {
		$next = wp_next_scheduled( self::ASYNC_HOOK );
		if ( $next && $next <= ( time() + MINUTE_IN_SECONDS ) ) {
			return;
		}

		wp_schedule_single_event( time() + 5, self::ASYNC_HOOK );
	}

	/* ---------------------------------------------------------
	 * MAIN RECALC
	 * --------------------------------------------------------- */

	public static function recalculate_all_discounts() {

		if (function_exists('smttool_is_module_enabled') && !smttool_is_module_enabled('discounts')) {
			return;
		}
		$lock = SMTTOOL_Concurrency::acquire( 'discounts-recalc', 900 );
		if ( ! $lock ) {
			self::schedule_async_recalc();
			return;
		}

		try {
			if (!get_option('smttool_discount_daily_windows_ready')) {
				self::refresh_profile_schedule();
				add_option('smttool_discount_daily_windows_ready', 1, '', true);
			}
			// Finish an in-flight cycle from an older version which stored no changed IDs.
			if ( SMTTOOL_Data_Provider::get_option( self::RECALC_CHANGED_OPTION, false ) ) {
				self::finalize_recalc_state();
			}
			SMTTOOL_Cache::forget( 'smttool_discounts_active_profiles' );
			$profiles = SMTTOOL_Discounts_Module::get_active_profiles();
			if (!$profiles) {
				self::cleanup_all_discounts( false );
				self::clear_recalc_state();
				return;
			}
			
			$all_rules_by_profile = self::rules_for_profiles( array_column( $profiles, 'id' ) );

			$version = md5( wp_json_encode( [ 'profiles' => $profiles, 'rules' => $all_rules_by_profile ] ) );
			if ( SMTTOOL_Data_Provider::get_option( self::RECALC_VERSION_OPTION, '' ) !== $version ) {
				self::clear_recalc_state();
				SMTTOOL_Data_Provider::update_option( self::RECALC_VERSION_OPTION, $version, false );
			}

			$meta_profile = SMTTOOL_Discounts_Module::META_ACTIVE_PROFILE;
			$batch_size   = 200;
			$offset       = (int) SMTTOOL_Data_Provider::get_option( self::RECALC_OFFSET_OPTION, 0 );
			$product_ids  = self::get_product_ids_batch( $batch_size, $offset );

			if (!$product_ids) {
				self::apply_batch( [] );
				self::clear_recalc_state();
				return;
			}

			// 1) build lookup for the current batch only
			_prime_post_caches( $product_ids, false, true );
			$lookup = self::build_lookup($product_ids, $profiles, $all_rules_by_profile);

			// 2) build per-profile candidate sets (set-based engine)
			$profile_sets = self::build_profile_sets($profiles, $lookup, $all_rules_by_profile);

			// 3) pre-filter to profiles that are active RIGHT NOW - avoids creating
			//    DateTime objects for every product x profile inside the batch loop.
			$active_profiles = $profiles;

			$changes = self::process_discount_batch_new_engine($product_ids, $active_profiles, $profile_sets, $meta_profile);
			self::apply_batch( $changes, count( $product_ids ) >= $batch_size );
			SMTTOOL_Data_Provider::update_option( self::RECALC_OFFSET_OPTION, max( $product_ids ), false );

			if ( count( $product_ids ) >= $batch_size ) {
				self::schedule_async_recalc();
			} else {
				self::clear_recalc_state();
			}

		} finally {
			SMTTOOL_Concurrency::release( $lock );
		}
	}

	protected static function get_product_ids_batch( int $limit, int $offset ): array {
		global $wpdb;

		$limit  = max( 1, $limit );
		$offset = max( 0, $offset );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID
				 FROM {$wpdb->posts}
				 WHERE post_type IN ('product', 'product_variation')
				   AND post_status = 'publish' AND ID > %d
				 ORDER BY ID ASC
				 LIMIT %d",
				$offset,
				$limit
			)
		);

		return $ids ? array_values( array_map( 'intval', $ids ) ) : [];
	}

	private static function rules_for_profiles( array $ids ): array {
		if (!$ids) return [];
		global $wpdb;
		$table = SMTTOOL_Discounts_Module::get_rules_table();
		$grouped = array_fill_keys( $ids, [] );
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fresh rule sets for this batch. The IN list contains only %d placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE profile_id IN ({$in}) ORDER BY profile_id, id", array_merge( [ $table ], $ids ) ), ARRAY_A );
		if ( $wpdb->last_error ) {
			throw new RuntimeException( 'Cannot read discount rules.' );
		}
		foreach ( $rows as $row ) {
			$grouped[ $row['profile_id'] ][] = $row;
		}
		return $grouped;
	}

	protected static function finalize_recalc_state(): void {
		$parents_to_sync = SMTTOOL_Data_Provider::get_option( self::RECALC_PARENTS_OPTION, [] );
		$parents_to_sync = is_array( $parents_to_sync ) ? $parents_to_sync : [];
		$changes_made    = (bool) SMTTOOL_Data_Provider::get_option( self::RECALC_CHANGED_OPTION, false );

		if ($parents_to_sync) {
			foreach (array_keys($parents_to_sync) as $parent_id) {
				WC_Product_Variable::sync((int) $parent_id);
				wc_delete_product_transients((int) $parent_id);
			}
		}

		if ($changes_made && function_exists('wc_update_product_lookup_tables')) {
			wc_update_product_lookup_tables();
		}

		if ($changes_made) {
			if (class_exists('SG_CachePress_SuperCacher')) {
				SG_CachePress_SuperCacher::purge_cache();
			}
			if (function_exists('rocket_clean_domain')) {
				rocket_clean_domain();
			}
			if (function_exists('w3tc_flush_all')) {
				w3tc_flush_all();
			}
			if (class_exists('LiteSpeed_Cache_API')) {
				LiteSpeed_Cache_API::purge_all();
			}
		}

		self::clear_recalc_state();
	}

	protected static function clear_recalc_state(): void {
		SMTTOOL_Data_Provider::delete_option( self::RECALC_OFFSET_OPTION );
		SMTTOOL_Data_Provider::delete_option( self::RECALC_VERSION_OPTION );
		SMTTOOL_Data_Provider::delete_option( self::RECALC_CHANGED_OPTION );
		SMTTOOL_Data_Provider::delete_option( self::RECALC_PARENTS_OPTION );
	}

	/* ---------------------------------------------------------
	 * NEW ENGINE: LOOKUP
	 * --------------------------------------------------------- */

	protected static function build_lookup( array $all_ids, array $profiles, array $all_rules ): array {

		global $wpdb;
		
		$flat_rules = array_merge(...array_values($all_rules));

		$needed_tax  = SMTTOOL_Discounts_Rules::extract_attribute_taxonomies_from_rules( $flat_rules );
		$needed_cats = SMTTOOL_Discounts_Rules::extract_category_term_ids_from_rules( $flat_rules );

		// lookup skeleton
		$lookup = [
			'all'        => array_values( array_map( 'absint', $all_ids ) ),
			'base_map'   => [],
			'categories' => [],
			'attributes' => [],
		];
		
		// 1.1) bulk fetch parents - chunked + prepared for phpcs compliance
		$parent_map = [];
		foreach ( array_chunk( $lookup['all'], 800 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$wpdb->prepare( "SELECT ID, post_parent FROM {$wpdb->posts} WHERE ID IN ({$placeholders})", $chunk ),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$parent_map[ (int) $row['ID'] ] = (int) $row['post_parent'];
			}
		}

		// 1.2) build base_map
		foreach ($lookup['all'] as $pid) {
			$parent = $parent_map[$pid] ?? 0;
			$base = $parent > 0 ? $parent : $pid;
			$lookup['base_map'][$base][] = $pid;
		}

		if ( empty( $needed_tax ) && empty( $needed_cats ) ) {
			return $lookup;
		}

		// sets for O(1)
		$needed_cat_set = $needed_cats ? array_fill_keys( array_map( 'absint', $needed_cats ), true ) : [];

		// 2) BULK categories for all base_ids (no per-product wp_get_post_terms)
		if ( ! empty( $needed_cat_set ) ) {

			$ancestors_by_term = [];
			$base_ids    = array_keys( $lookup['base_map'] );
			$chunk_size  = 800;

			foreach ( array_chunk( $base_ids, $chunk_size ) as $chunk ) {

				$chunk = array_values( array_filter( array_map( 'absint', $chunk ) ) );
				if ( empty( $chunk ) ) {
					continue;
				}

				// Strict Plugin Check compliant: no IN($var) interpolation; use FIND_IN_SET with %s.
				$placeholders = implode(',', array_fill(0, count($chunk), '%d'));

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$rows = $wpdb->get_results(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
					$wpdb->prepare("SELECT tr.object_id AS product_id, tt.term_id FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = %s AND tr.object_id IN ({$placeholders})", array_merge( [ 'product_cat' ], $chunk )), ARRAY_A);

				if ( empty( $rows ) ) {
					continue;
				}

				// build map base_id => [term_ids]
				$cats_map = [];
				foreach ( $rows as $row ) {
					$pid = absint( $row['product_id'] ?? 0 );
					$tid = absint( $row['term_id'] ?? 0 );
					if ( ! $pid || ! $tid ) {
						continue;
					}
					$cats_map[ $pid ][] = $tid;
				}

				// index products into chosen rule categories
				foreach ( $cats_map as $base_id => $cats ) {

					$ids_for_base = $lookup['base_map'][ $base_id ] ?? [];
					if ( empty( $ids_for_base ) ) {
						continue;
					}

					$cats = array_values( array_unique( array_map( 'absint', (array) $cats ) ) );

					foreach ( $cats as $term_id ) {

						$term_id = absint( $term_id );
						if ( ! $term_id ) {
							continue;
						}

						if ( ! empty( $needed_cat_set[ $term_id ] ) ) {
							$lookup['categories'][ $term_id ] = $lookup['categories'][ $term_id ] ?? [];
							$lookup['categories'][ $term_id ] = array_merge(
								$lookup['categories'][ $term_id ],
								$ids_for_base
							);
						}

						// A selected parent category should include products assigned
						// to its child categories, even when Woo stores only the child
						// term relationship on the product.
						$ancestors = $ancestors_by_term[ $term_id ] ??= get_ancestors( $term_id, 'product_cat' );
						if ( ! empty( $ancestors ) ) {
							foreach ( $ancestors as $anc_id ) {
								if ( empty( $needed_cat_set[ $anc_id ] ) ) {
									continue;
								}
								$lookup['categories'][ $anc_id ] = $lookup['categories'][ $anc_id ] ?? [];
								$lookup['categories'][ $anc_id ] = array_merge(
									$lookup['categories'][ $anc_id ],
									$ids_for_base
								);
							}
						}
					}
				}
			}
		}

		// 3) BULK attributes (per taxonomy) for all base_ids
		if ( ! empty( $needed_tax ) ) {

			$base_ids    = array_keys( $lookup['base_map'] );
			$chunk_size  = 800;

			foreach ( $needed_tax as $tax ) {

				$tax = sanitize_key( (string) $tax );
				if ( $tax === '' ) {
					continue;
				}

				foreach ( array_chunk( $base_ids, $chunk_size ) as $chunk ) {

					$chunk = array_values( array_filter( array_map( 'absint', $chunk ) ) );
					if ( empty( $chunk ) ) {
						continue;
					}

					$placeholders = implode(',', array_fill(0, count($chunk), '%d'));

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$rows = $wpdb->get_results(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
						$wpdb->prepare("SELECT tr.object_id AS product_id, tt.term_id FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tt.taxonomy = %s AND tr.object_id IN ({$placeholders})", array_merge( [ $tax ], $chunk )), ARRAY_A);

					if ( empty( $rows ) ) {
						continue;
					}

					foreach ( $rows as $row ) {

						$base_id = absint( $row['product_id'] ?? 0 );
						$tid     = absint( $row['term_id'] ?? 0 );
						if ( ! $base_id || ! $tid ) {
							continue;
						}

						$ids_for_base = $lookup['base_map'][ $base_id ] ?? [];
						if ( empty( $ids_for_base ) ) {
							continue;
						}

						if ( ! isset( $lookup['attributes'][ $tax ] ) ) {
							$lookup['attributes'][ $tax ] = [];
						}
						$lookup['attributes'][ $tax ][ $tid ] = $lookup['attributes'][ $tax ][ $tid ] ?? [];
						$lookup['attributes'][ $tax ][ $tid ] = array_merge(
							$lookup['attributes'][ $tax ][ $tid ],
							$ids_for_base
						);
					}
				}
			}
		}

		// 4) unique everywhere
		foreach ( $lookup['categories'] as $k => $v ) {
			$lookup['categories'][ $k ] = array_values( array_unique( array_map( 'absint', (array) $v ) ) );
		}

		foreach ( $lookup['attributes'] as $tax => $map ) {
			foreach ( $map as $tid => $v ) {
				$lookup['attributes'][ $tax ][ $tid ] = array_values( array_unique( array_map( 'absint', (array) $v ) ) );
			}
		}

		return $lookup;
	}

	/* ---------------------------------------------------------
	 * NEW ENGINE: PROFILE SETS (AND/OR + operator)
	 * --------------------------------------------------------- */

	protected static function build_profile_sets(array $profiles, array $lookup, array $all_rules_by_profile): array {

		$profile_sets = [];

		foreach ($profiles as $profile) {

			$pid = (int)$profile['id'];
			$rules = $all_rules_by_profile[$pid] ?? [];

			// No rules => apply to all products
			if (empty($rules)) {
				$profile_sets[$pid] = [
					'set'   => array_fill_keys($lookup['all'], true),
					'rules' => [],
				];
				continue;
			}

			$set = null;

			foreach ($rules as $rule) {

				$ids = SMTTOOL_Discounts_Rules::get_ids_for_rule($rule, $lookup);

				if ($set === null) {
					$set = $ids;
				} else {
					$op = (string)($rule['logic_op'] ?? 'and');
					$set = ($op === 'or')
						? array_unique(array_merge($set, $ids))
						: array_values(array_intersect($set, $ids));
				}
			}

			$profile_sets[$pid] = [
				'set'   => array_fill_keys($set ?? [], true),
				'rules' => $rules,
			];
		}

		return $profile_sets;
	}

	/* ---------------------------------------------------------
	 * BATCH PROCESSING
	 * --------------------------------------------------------- */

	protected static function process_discount_batch_new_engine(
		array $product_ids,
		array $profiles,
		array $profile_sets,
		string $meta_profile
	): array {

		$changes = [];

		foreach ($product_ids as $pid) {

			$pid = (int)$pid;
			if ($pid <= 0) continue;

			$current_profile_id = (int)get_post_meta($pid, $meta_profile, true);

			$best_profile = null;

			// Profiles are pre-filtered to active-now by the caller.
			foreach ($profiles as $profile) {

				$prof_id = (int)$profile['id'];
				$ps = $profile_sets[$prof_id] ?? null;
				if (!$ps) continue;

				if (empty($ps['set'][$pid])) {
					continue;
				}

				$best_profile = $profile;
				break;
			}

			$new_profile_id = $best_profile ? (int)$best_profile['id'] : 0;

			// Skip only when no profile applied before and none applies now.
			// When the same profile is still active (both IDs equal and > 0) we
			// must NOT skip - the profile's dates or discount % may have changed,
			// and apply_or_remove_discount_for_product() will write the new values
			// (it already does per-field comparison, so unchanged meta is untouched).
			if ($current_profile_id === $new_profile_id && !$new_profile_id) {
				continue;
			}
			
			$change = self::product_changes( $pid, $best_profile );
			if ( $change ) $changes[ $pid ] = $change;
		}

		return $changes;
	}

	/* ---------------------------------------------------------
	 * APPLY / REMOVE
	 * --------------------------------------------------------- */

	private static function product_changes(int $product_id, ?array $profile): array {

		$post_type = get_post_type($product_id);
		if ($post_type !== 'product' && $post_type !== 'product_variation') {
			return [];
		}

		$meta_profile = SMTTOOL_Discounts_Module::META_ACTIVE_PROFILE;

		$regular = get_post_meta($product_id, '_regular_price', true);
		$has_regular = $regular !== '' && $regular !== null;
		if ($profile && !$has_regular) return [];
		
		$decimals  = wc_get_price_decimals();

		$regular = (float) wc_format_decimal($regular, $decimals);
		
		// Read current state once
		$cur_price     = get_post_meta($product_id, '_price', true);
		$cur_sale      = get_post_meta($product_id, '_sale_price', true);
		$cur_from      = get_post_meta($product_id, '_sale_price_dates_from', true);
		$cur_to        = get_post_meta($product_id, '_sale_price_dates_to', true);
		$cur_profile   = (int) get_post_meta($product_id, $meta_profile, true);

		$updates = [];
		$deletes = [];

		if ($profile) {

			$discount = (float) ($profile['discount_value'] ?? 0);
			if ($discount <= 0) {
				return [];
			}

			$type = (string) ($profile['discount_type'] ?? '');
			$new_price = ($type === 'fixed')
				? max(0, $regular - $discount)
				: max(0, $regular * (1 - $discount / 100));
				
			$new_price = (float) wc_format_decimal($new_price, $decimals);

			$cur_price = (float) wc_format_decimal($cur_price, $decimals);
			$cur_sale  = (float) wc_format_decimal($cur_sale,  $decimals);

			// Dates
			[$start, $end] = self::profile_window($profile, current_datetime());
			$date_from = $start->getTimestamp();
			$date_to = $end->getTimestamp();

			$new_profile_id = (int) ($profile['id'] ?? 0);

			// 1) _sale_price
			if ($cur_sale !== $new_price) {
				$updates['_sale_price'] = $new_price;
			}

			// 2) _price (should match sale during active discount)
			if ($cur_price !== $new_price) {
				$updates['_price'] = $new_price;
			}

			// 3) dates_from
			$cur_from_i = $cur_from !== '' ? (int)$cur_from : 0;
			$new_from_i = $date_from ? (int)$date_from : 0;
			if ($cur_from_i !== $new_from_i) {
				if ($new_from_i) {
					$updates['_sale_price_dates_from'] = $new_from_i;
				} else {
					$deletes[] = '_sale_price_dates_from';
				}
			}

			// 4) dates_to
			$cur_to_i = $cur_to !== '' ? (int)$cur_to : 0;
			$new_to_i = $date_to ? (int)$date_to : 0;
			if ($cur_to_i !== $new_to_i) {
				if ($new_to_i) {
					$updates['_sale_price_dates_to'] = $new_to_i;
				} else {
					$deletes[] = '_sale_price_dates_to';
				}
			}

			// 5) active profile marker
			if ($cur_profile !== $new_profile_id) {
				// Set ownership first so interrupted activation can also be undone.
				$updates = [ $meta_profile => $new_profile_id ] + $updates;
			}
			
		} else {

			if (!$cur_profile) {
				return [];
			}

			// Restore _price to regular if needed.
			// Cast to float for comparison - $cur_price is a raw meta string.
			if ( $has_regular && (float) wc_format_decimal( $cur_price, $decimals ) !== $regular ) {
				$updates['_price'] = $regular;
			}

			// Remove sale meta only if exists
			if ($cur_sale !== '' && $cur_sale !== null) {
				$deletes[] = '_sale_price';
			}
			if ($cur_from !== '' && $cur_from !== null) {
				$deletes[] = '_sale_price_dates_from';
			}
			if ($cur_to !== '' && $cur_to !== null) {
				$deletes[] = '_sale_price_dates_to';
			}

			$deletes[] = $meta_profile;
		}
		return $updates || $deletes ? [
			'updates' => $updates, 'deletes' => $deletes,
			'profiles' => array_filter( [ $cur_profile, (int) ( $profile['id'] ?? 0 ) ] ),
		] : [];
	}

	/** Keep the affected IDs until Woo's price index and the storefront agree with product meta. */
	private static function apply_batch( array $changes, bool $more = false ): void {
		$pending = SMTTOOL_Data_Provider::get_option( self::PENDING_REFRESH, [] );
		if ( $changes ) {
			foreach ( $changes as $id => $change ) {
				$pending[ $id ] = array_values( array_unique( array_merge( $pending[ $id ] ?? [], $change['profiles'] ) ) );
			}
			SMTTOOL_Data_Provider::update_option( self::PENDING_REFRESH, $pending, false );
		}
		if ( ! $pending ) {
			if ( ! $more ) self::purge_product_pages( [], [], false );
			return;
		}
		foreach ( $changes as $id => $change ) {
			foreach ( $change['updates'] as $key => $value ) {
				if ( false === update_post_meta( $id, $key, $value ) && (string) get_post_meta( $id, $key, true ) !== (string) $value ) {
					throw new RuntimeException( 'Could not update discount metadata for product ' . (int) $id );
				}
			}
			foreach ( $change['deletes'] as $key ) {
				if ( ! delete_post_meta( $id, $key ) && metadata_exists( 'post', $id, $key ) ) {
					throw new RuntimeException( 'Could not remove discount metadata for product ' . (int) $id );
				}
			}
		}
		// Meta writes evict the rows primed at the start of the pass.
		update_meta_cache( 'post', array_keys( $pending ) );
		$store = WC_Data_Store::load( 'product' );
		// Older WooCommerce CPT stores expose only the protected single-row updater.
		if ( ! method_exists( $store->get_current_class_name(), 'refresh_product_lookup_table' ) ) {
			$store = new class extends WC_Product_Data_Store_CPT {
				public function refresh_product_lookup_table( int $id ): void {
					$this->update_lookup_table( $id, 'wc_product_meta_lookup' );
				}
			};
		}
		$parents = [];
		$visible = [];
		foreach ( array_keys( $pending ) as $id ) {
			if ( ! get_post( $id ) ) continue;
			$store->refresh_product_lookup_table( $id );
			$parent = wp_get_post_parent_id( $id );
			if ( $parent ) $parents[ $parent ] = true;
			$visible[ $parent ?: $id ] = true;
		}
		foreach ( array_keys( $parents ) as $id ) {
			$product = wc_get_product( $id );
			if ( $product && $product->is_type( 'variable' ) ) $product->get_data_store()->sync_price( $product );
		}
		$ids = array_unique( array_merge( array_keys( $pending ), array_keys( $parents ) ) );
		$util = 'Automattic\WooCommerce\Internal\Utilities\ProductUtil';
		if ( method_exists( $util, 'delete_product_transients_for_products' ) ) {
			wc_get_container()->get( $util )->delete_product_transients_for_products( $ids );
		} else {
			foreach ( $ids as $id ) wc_delete_product_transients( $id );
		}
		// Commit CRM changes before retiring the durable price refresh checkpoint.
		do_action( 'smttool_discount_batch_refreshed', $ids );
		self::purge_product_pages( array_keys( $visible ), array_unique( array_merge( ...array_values( $pending ) ) ), $more );
		SMTTOOL_Data_Provider::delete_option( self::PENDING_REFRESH );
	}

	private static function purge_product_pages( array $ids, array $profiles, bool $more ): void {
		if ( ! function_exists( 'sg_cachepress_purge_cache' ) && ! function_exists( 'rocket_clean_files' )
			&& ! function_exists( 'w3tc_flush_url' ) && ! has_action( 'litespeed_purge_url' ) ) return;
		$shared = get_option( self::SHARED_PURGE, [] );
		if ( ! $ids && ! $shared ) return;
		$urls = array_map( 'get_permalink', $ids );
		$profiles = array_unique( array_merge( $shared['profiles'] ?? [], $profiles ) );
		$archives = $shared['archives'] ?? [];
		$taxonomies = array_filter( [ 'product_cat', 'product_tag', 'product_brand' ], 'taxonomy_exists' );
		$terms = $ids ? wp_get_object_terms( $ids, $taxonomies ) : [];
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term ) {
				$archives[ $term->taxonomy ][ $term->term_id ] = true;
				foreach ( get_ancestors( $term->term_id, $term->taxonomy ) as $ancestor ) $archives[ $term->taxonomy ][ $ancestor ] = true;
			}
		}
		// Purge product pages immediately. Shared archives are refreshed once after the last batch.
		if ( $more ) {
			update_option( self::SHARED_PURGE, compact( 'profiles', 'archives' ), false );
		} else {
			$shop = wc_get_page_permalink( 'shop' );
			$urls[] = home_url( '/' );
			$urls[] = $shop;
			foreach ( $profiles as $profile ) $urls[] = add_query_arg( 'smt_sale_profile', $profile, $shop );
			foreach ( $archives as $taxonomy => $term_ids ) {
				foreach ( array_keys( $term_ids ) as $term_id ) {
					$link = get_term_link( $term_id, $taxonomy );
					if ( ! is_wp_error( $link ) ) $urls[] = $link;
				}
			}
			$pages = get_posts( [ 'post_type' => 'page', 'numberposts' => -1, 'fields' => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- WP stores the template assignment in post meta. Purge only published pages using the promotion template.
				'meta_key' => '_wp_page_template', 'meta_value' => 'page-promotions.php' ] );
			foreach ( $pages as $page ) $urls[] = get_permalink( $page );
		}
		$urls = array_unique( array_filter( $urls ) );
		if ( function_exists( 'rocket_clean_files' ) ) rocket_clean_files( $urls );
		foreach ( $urls as $url ) {
			if ( function_exists( 'sg_cachepress_purge_cache' ) ) sg_cachepress_purge_cache( $url );
			if ( function_exists( 'w3tc_flush_url' ) ) w3tc_flush_url( $url );
			do_action( 'litespeed_purge_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache owns this public purge hook.
		}
		if ( ! $more && $shared ) delete_option( self::SHARED_PURGE );
	}

	/* ---------------------------------------------------------
	 * CLEANUP
	 * --------------------------------------------------------- */

	public static function begin_cleanup(): void {
		update_option(self::CLEANUP_PENDING, 1, false);
		if (!wp_next_scheduled(self::CLEANUP_HOOK)) wp_schedule_single_event(time() + 5, self::CLEANUP_HOOK);
	}

	private static function cancel_cleanup(): void {
		wp_clear_scheduled_hook(self::CLEANUP_HOOK);
		delete_option(self::CLEANUP_PENDING);
	}

	public static function finish_cleanup(bool $drain = true): void {
		$lock = SMTTOOL_Concurrency::acquire('discounts-recalc', 900);
		if (!$lock) {
			if ($drain) wp_die(esc_html__('Discounts are being recalculated. Please retry deactivation shortly.', 'smt-toolkit'));
			self::begin_cleanup();
			return;
		}
		try {
			// Arm a watchdog before work. A killed worker leaves the remaining profile markers intact.
			if (!$drain && !wp_next_scheduled(self::CLEANUP_HOOK)) wp_schedule_single_event(time() + 900, self::CLEANUP_HOOK);
			do {
				$more = self::cleanup_all_discounts();
			} while ($drain && $more);
			if (!$more) {
				self::cancel_cleanup();
				self::clear_all_events();
			} else {
				wp_clear_scheduled_hook(self::CLEANUP_HOOK);
				self::begin_cleanup();
			}
		} finally {
			SMTTOOL_Concurrency::release($lock);
		}
	}

	public static function cleanup_all_discounts( bool $remove_badges = true ): bool {
		global $wpdb;

		$meta_profile = SMTTOOL_Discounts_Module::META_ACTIVE_PROFILE;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup must see the remaining live metadata after each batch.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
				 WHERE m.meta_key = %s AND m.meta_value <> '0' AND m.meta_value <> ''
				   AND p.post_type IN ('product','product_variation') ORDER BY m.post_id LIMIT %d",
				$meta_profile, 201
			)
		);

		if ( $wpdb->last_error ) throw new RuntimeException( 'Unable to read discounted products.' );
		$more = count( $ids ) > 200;
		if ( $more ) array_pop( $ids );
		_prime_post_caches( $ids, false, true );
		$changes = [];
		foreach ( $ids as $pid ) {
			$change = self::product_changes( (int) $pid, null );
			if ( $change ) $changes[ $pid ] = $change;
		}
		if ( $ids && ! $changes ) throw new RuntimeException( 'Discount cleanup made no progress.' );
		self::apply_batch( $changes, $more );
		if ( $more ) {
			if ( ! $remove_badges ) self::schedule_async_recalc();
			return true;
		}

		if ( $remove_badges && class_exists('SMTTOOL_SVG_Registry_Store')) {
			$items = SMTTOOL_SVG_Registry_Store::get_items();
			foreach ($items as $item) {
				if (preg_match('/\.smt-badge\.id-\d+/', $item['selector'])) {
					SMTTOOL_SVG_Registry_Store::remove_selector($item['selector']);
				}
			}
			if (class_exists('SMTTOOL_SVG_Registry_Frontend')) {
				SMTTOOL_SVG_Registry_Frontend::recompile_now();
			}
		}
		return false;
	}

	public static function clear_all_events() {
		// wp_unschedule_hook() clears the hook regardless of event args.
		// PROFILE_HOOK events are scheduled WITH args ([$profile_id]), so
		// wp_clear_scheduled_hook() without args would leave them all behind.
		wp_unschedule_hook(self::EXPIRY_HOOK);
		wp_unschedule_hook(self::DAILY_HOOK);
		wp_unschedule_hook(self::PROFILE_HOOK);
		wp_unschedule_hook(self::ASYNC_HOOK);
		delete_option('smttool_discount_daily_windows_ready');
		self::clear_recalc_state();
	}
}
