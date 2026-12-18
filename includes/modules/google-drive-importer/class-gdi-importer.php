<?php
if (!defined('ABSPATH')) exit;

require_once __DIR__ . '/trait-gdi-csv.php';

class SMTTOOL_GDI_Importer {
    use SMTTOOL_GDI_CSV;

	private static $drive_files_cache     = [];
	private static $drive_subfolder_cache = [];
	private static $log_write_failed      = false;

	/* ====================================================================
	   CSV TEMP CACHE - persists parsed rows between AJAX batches
	   (avoids re-downloading the CSV on every batch request)
	==================================================================== */

    // tmp_dir() is provided by SMTTOOL_GDI_CSV.

    // tmp_file() is provided by SMTTOOL_GDI_CSV.

    // csv_body_file() is provided by SMTTOOL_GDI_CSV.

    // csv_meta_file() is provided by SMTTOOL_GDI_CSV.

    // ensure_tmp_dir() is provided by SMTTOOL_GDI_CSV.

    // clear_csv_cache() is provided by SMTTOOL_GDI_CSV.

    // write_file() is provided by SMTTOOL_GDI_CSV.

    // report_io_failure() is provided by SMTTOOL_GDI_CSV.

    // remove_utf8_bom_from_file() is provided by SMTTOOL_GDI_CSV.

	// NOTE: the legacy full-import path (run/load_csv/read_csv) was removed —
	// it loaded the entire CSV (up to 50 MB) into memory and had no callers;
	// every entry point (admin AJAX, WP-cron) goes through the streaming
	// batch pipeline below.

    // prepare_csv_stream_cache() is provided by SMTTOOL_GDI_CSV.

    // get_csv_stream_meta() is provided by SMTTOOL_GDI_CSV.

    // count_csv_cache_rows() is provided by SMTTOOL_GDI_CSV.

    // read_csv_cache_rows() is provided by SMTTOOL_GDI_CSV.

    /* ====================================================================
       SHARED BATCH LOGIC (AJAX + CRON)
    ==================================================================== */
    private static function run_batch_common($profile_id, $limit = 50, $context = 'ajax') {

		$profiles = SMTTOOL_Data_Provider::get_gdi_profiles();
		if (empty($profiles[$profile_id])) {
			return ['status' => 'error', 'done' => 0, 'total' => 0, 'message' => 'Profile not found'];
		}

		$p = $profiles[$profile_id];

		$offset_key = ($context === 'cron')
			? 'smttool_gdi_cron_offset_' . $profile_id
			: 'smttool_gdi_offset_' . $profile_id;

		$hash_key = 'smttool_gdi_csv_hash_' . $profile_id;
		$hash_prefix = in_array('images', (array) ($p['fields'] ?? []), true) ? 'images-v2:' : '';

		$checkpoint = SMTTOOL_Data_Provider::get_option( $offset_key, 0 );
		$offset = (int) ( is_array( $checkpoint ) ? ( $checkpoint['offset'] ?? 0 ) : $checkpoint );
		if ($hash_prefix !== '' && ($checkpoint['format'] ?? '') !== $hash_prefix) $offset = 0;
		$counts = [ 'successful' => 0, 'skipped' => 0, 'failed' => 0 ];
		if ( $offset && is_array( $checkpoint ) ) {
			$counts = array_replace( $counts, array_intersect_key( (array) ( $checkpoint['counts'] ?? [] ), $counts ) );
		}

		// --- FIRST BATCH: download CSV, cache raw CSV to temp file ---
		if ($offset === 0) {

			$data  = self::prepare_csv_stream_cache( (string) $profile_id, $p );
			$hash  = $data['hash'];
			$total = (int) $data['total'];

			if ($total === 0) {
				self::log( "ERROR: {$context}: CSV empty for '{$p['name']}'" );
				self::clear_csv_cache($profile_id);
				return ['status' => 'error', 'done' => 0, 'total' => 0];
			}

			// Hash check (cron only) - skip if CSV is unchanged since last import
			if ($context === 'cron') {
				$last_hash = SMTTOOL_Data_Provider::get_option( $hash_key );
				if ($last_hash && $last_hash === $hash_prefix . $hash) {
					self::log( "CRON: CSV unchanged for '{$p['name']}', skipping" );
					self::clear_csv_cache($profile_id);
					return ['status' => 'skipped', 'done' => 0, 'total' => $total];
				}
			}

		} else {

			// --- SUBSEQUENT BATCHES: read from temp file, no HTTP call ---
			$cache = self::get_csv_stream_meta( (string) $profile_id );
			$hash  = $cache['hash'];
			$total = (int) $cache['total'];

			if ($total === 0) {
				// Cache gone (e.g., server restart between batches) -> reset
				self::log( "WARN: {$context}: CSV cache missing for '{$p['name']}', resetting" );
				SMTTOOL_Data_Provider::delete_option( $offset_key );
				return ['status' => 'error', 'done' => 0, 'total' => 0];
			}

			if ($offset >= $total) {
				$offset = 0;
			}
		}

		// --- PROCESS BATCH ---
		$processed = 0;
		$i         = $offset;
		$rows      = self::read_csv_cache_rows( (string) $profile_id, (string) ( $p['csv_delimiter'] ?? ',' ), $offset, $limit );

		foreach ( $rows as $row ) {
			try {
				++$counts[ self::process_row($row, $p) ];
			} catch ( Throwable $e ) {
				++$counts['failed'];
				self::log( 'ERROR: Import row failed: ' . $e->getMessage() );
			}
			$processed++;

			if ($processed % 10 === 0 && function_exists('gc_collect_cycles')) {
				gc_collect_cycles();
			}
		}
		$i = min( $offset + $limit, $total );
		$unread = max( 0, $i - $offset - count( $rows ) );
		if ( $unread ) {
			$counts['failed'] += $unread;
			self::log( "ERROR: {$unread} malformed or unreadable CSV rows in batch {$offset}–{$i}." );
		}

		// --- FINISHED ---
		if ($i >= $total) {
			self::clear_csv_cache($profile_id);
			SMTTOOL_Data_Provider::delete_option( $offset_key );
			if ( $counts['failed'] ) {
				SMTTOOL_Data_Provider::delete_option( $hash_key );
			} elseif ( ! empty( $hash ) ) {
				SMTTOOL_Data_Provider::update_option( $hash_key, $hash_prefix . $hash, false );
			}
			SMTTOOL_Data_Provider::update_option( 'smttool_gdi_last_run_' . $profile_id, time(), false );
			SMTTOOL_Data_Provider::update_option( 'smttool_gdi_last_status_' . $profile_id, $counts['failed'] ? 'finished_with_errors' : 'ok', false );

			self::log( sprintf( '%s: %s import finished: %d successful, %d skipped, %d failed.',
				$counts['failed'] ? 'WARN' : 'OK', $context, $counts['successful'], $counts['skipped'], $counts['failed'] ) );

			return ['status' => $counts['failed'] ? 'finished_with_errors' : 'finished', 'done' => $total, 'total' => $total] + $counts;
		}

		// --- CONTINUE ---
		SMTTOOL_Data_Provider::update_option( $offset_key, [ 'offset' => $i, 'counts' => $counts, 'format' => $hash_prefix ], false );
		SMTTOOL_Data_Provider::update_option( 'smttool_gdi_last_status_' . $profile_id, 'running', false );

		self::log("INFO: {$context}: processed {$i}/{$total} for '{$p['name']}'");

		return ['status' => 'continue', 'done' => $i, 'total' => $total] + $counts;
	}

    public static function run_ajax_batch($profile_id, $limit = 50) {
        return self::run_batch_common($profile_id, $limit, 'ajax');
    }

    public static function run_cron_batch($profile_id, $limit = 50) {
        return self::run_batch_common($profile_id, $limit, 'cron');
    }
   
	/* ====================================================================
       CSV RESOLUTION
    ==================================================================== */
    private static function get_csv_url($p) {

        if (
            empty($p['folder_url']) ||
            empty($p['csv_file']) ||
            empty($p['google_api'])
        ) {
			self::log("WARN: Empty folder URL, Google API or CSV file");
            return false;
        }

        if (!preg_match('~/folders/([^/?]+)~', $p['folder_url'], $m)) {
			self::log("WARN: Unable to extract folder ID from URL '{$p['folder_url']}'");
            return false;
        }

        $folder_id = $m[1];

		// Strict whitelist — Google Drive folder IDs are [A-Za-z0-9_-]{10,}.
		// Anything else would be query injection into the Drive API `q` param.
		$folder_id = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $folder_id );
		if ( strlen( $folder_id ) < 10 ) {
			self::log( "WARN: Invalid Drive folder ID after sanitization: '{$folder_id}'" );
			return false;
		}

		$files = self::list_drive_files(
			[
				'q'      => "'{$folder_id}' in parents",
				'fields' => 'nextPageToken,files(id,name)',
				'key'    => $p['google_api'],
			],
			true
		);

        if (empty($files)) {
            self::log("WARN: Google Drive folder (ID {$folder_id}) contains no files");
            return false;
        }

        foreach ($files as $f) {
            if (strcasecmp($f['name'], $p['csv_file']) === 0) {
                return "https://drive.google.com/uc?export=download&id={$f['id']}";
            }
        }

        self::log("WARN: CSV file '{$p['csv_file']}' not found in Google Drive folder (ID {$folder_id})");
		return false;
    }

    /* ====================================================================
       PROCESS ROW -> CREATE/UPDATE PRODUCT
    ==================================================================== */
    private static function process_row($r, $p): string {

        static $product_id_cache = [];
		static $product_obj_cache = [];

		// Bound caches to prevent OOM in long-running cron over very large
		// catalogues. When either cache exceeds 200 entries, keep newest 100.
		if ( count( $product_obj_cache ) > 200 ) {
			$product_obj_cache = array_slice( $product_obj_cache, -100, null, true );
		}
		if ( count( $product_id_cache ) > 200 ) {
			$product_id_cache = array_slice( $product_id_cache, -100, null, true );
		}

		$priority = $p['priority'] ?? 'sku';
        $id       = intval($r['id'] ?? 0);
        $sku      = sanitize_text_field($r['sku'] ?? '');

        $product_id = null;
        $product    = null;

        // ID priority
        if ($priority === 'id' && $id > 0) {
            if (isset($product_id_cache['id:' . $id])) {
				$product_id = $product_id_cache['id:' . $id];
			} elseif ( get_post_type( $id ) === 'product' ) {
				$product_id_cache['id:' . $id] = $id;
				$product_id = $id;
			}
        }

        // Fallback to SKU
        if (!$product_id && $sku) {
            if (isset($product_id_cache['sku:' . $sku])) {
				$product_id = $product_id_cache['sku:' . $sku];
			} else {
				$pid = wc_get_product_id_by_sku($sku);
				$product_id_cache['sku:' . $sku] = $pid ?: 0;
				$product_id = $pid ?: null;
			}
        }

        $is_new = false;

        /* CREATE NEW PRODUCT */
        if (!$product_id) {

            $behavior = $p['new_behavior'] ?? 'publish';

            if ($behavior === 'skip') {
                self::log("WARN: New product skipped: " . ($sku ?: ($r['name'] ?? 'Unnamed')));
                return 'skipped';
            }

            $post_status = ($behavior === 'draft') ? 'draft' : 'publish';

            $product_id = wp_insert_post([
                'post_type'   => 'product',
                'post_title'  => sanitize_text_field($r['name'] ?? 'Unnamed'),
                'post_status' => $post_status,
            ]);

            if (is_wp_error($product_id) || !$product_id) {
                self::log("ERROR: Failed to create new product: " . ($r['name'] ?? 'Unnamed'));
                return 'failed';
            }

            if ($sku) {
                update_post_meta($product_id, '_sku', $sku);
            }

            $is_new = true;
        }

        /* LOAD PRODUCT OBJECT */
        if ($product_id) {
			if (isset($product_obj_cache[$product_id])) {
				$product = $product_obj_cache[$product_id];
			} else {
				$product = wc_get_product($product_id);
				if ($product) {
					$product_obj_cache[$product_id] = $product;
				}
			}
		}
        if (!$product) {
            self::log("WARN: Cannot load product ID {$product_id}");
            return 'failed';
        }

        /* APPLY FIELD UPDATES
         *
         * Rules:
         *  - If a field is in $p['fields'] and the CSV column exists (isset), apply it.
         *  - If the CSV value is empty for an optional field -> clear/delete the data.
         *  - Required fields (name) are skipped when empty (with a log warning).
         *  - WC tracks property changes internally; we only call $product->save() when
         *    something actually changed (get_changes() is non-empty), or the product is new.
         */
        $extra_changes = false; // track changes outside WC's change system (terms, meta, images)

        // ---- TYPE CHANGE MUST RUN BEFORE the field loop ----
        // Re-instantiating $product mid-loop discards every set_*() call made
        // by earlier iterations (loop order = $p['fields'] order). Promote
        // 'type' to a pre-loop step so the rest of the loop operates on the
        // final product object.
        if ( is_array( $p['fields'] ?? null ) && in_array( 'type', $p['fields'], true ) && isset( $r['type'] ) ) {
            $allowed_types = [ 'simple', 'variable', 'grouped', 'external' ];
            $type          = sanitize_text_field( $r['type'] ?: 'simple' );
            if ( ! in_array( $type, $allowed_types, true ) ) {
                self::log( "WARN: Unknown product type '{$type}', defaulting to 'simple'" );
                $type = 'simple';
            }
            $class_map = [
                'simple'   => 'WC_Product_Simple',
                'variable' => 'WC_Product_Variable',
                'grouped'  => 'WC_Product_Grouped',
                'external' => 'WC_Product_External',
            ];
            $class   = $class_map[ $type ];
            // Only re-instantiate when the class actually differs.
            if ( ! ( $product instanceof $class ) ) {
                $product = new $class( $product_id );
                $product_obj_cache[ $product_id ] = $product;
            }
        }

        foreach ($p['fields'] as $field) {

            switch ($field) {

                case 'type':
                    // Already handled above. No-op here.
                    break;

                case 'sku':
					// SKU can be cleared (empty string removes the SKU)
                    if ( isset( $r['sku'] ) ) {
                        $product->set_sku( sanitize_text_field( $r['sku'] ) );
                    }
                    break;

                case 'barcode':
                    if ( isset( $r['barcode'] ) ) {
                        $product->set_global_unique_id( sanitize_text_field( $r['barcode'] ) );
                    }
                    break;

                case 'name':
					// Name is required - skip if empty (log a warning)
                    if ( isset( $r['name'] ) ) {
						if ( ! empty( $r['name'] ) ) {
							$product->set_name( sanitize_text_field( $r['name'] ) );
						} else {
							self::log( "WARN: Skipped empty name for product ID {$product_id}" );
						}
					}
                    break;

                case 'short_desc':
					// Optional - empty value clears the short description
                    if ( isset( $r['short_description'] ) ) {
                        $product->set_short_description( wp_kses_post( $r['short_description'] ) );
                    }
                    break;

                case 'desc':
                    if ( isset( $r['description'] ) ) {
                        $product->set_description( wp_kses_post( $r['description'] ) );
                    }
                    break;

                case 'sale_start':
                    if ( isset( $r['sale_start'] ) ) {
						if ( ! empty( $r['sale_start'] ) && strtotime( $r['sale_start'] ) ) {
							$product->set_date_on_sale_from( new WC_DateTime( $r['sale_start'] ) );
						} else {
							$product->set_date_on_sale_from( null ); // clear
						}
					}
                    break;

                case 'sale_end':
                    if ( isset( $r['sale_end'] ) ) {
						if ( ! empty( $r['sale_end'] ) && strtotime( $r['sale_end'] ) ) {
							$product->set_date_on_sale_to( new WC_DateTime( $r['sale_end'] ) );
						} else {
							$product->set_date_on_sale_to( null ); // clear
						}
					}
                    break;

                case 'in_stock':
					// in_stock column present -> apply regardless (empty = outofstock).
					// Treated as OUT of stock: empty, "0", whitespace-only, or any
					// value that starts with "out" (e.g. "outofstock", "out of stock").
					// Everything else (1, "yes", "true", "instock", etc.) = instock.
                    if ( isset( $r['in_stock'] ) ) {
						$raw_stock  = trim( (string) $r['in_stock'] );
						$is_instock = $raw_stock !== ''
							&& $raw_stock !== '0'
							&& ! str_starts_with( strtolower( $raw_stock ), 'out' );
						$product->set_stock_status( $is_instock ? 'instock' : 'outofstock' );
					}
                    break;

                case 'regular_price':
                    // Read the actual `regular_price` column. The legacy `price`
                    // fallback stays for older CSVs that pre-date the column
                    // split, but `regular_price` wins when present.
                    if ( isset( $r['regular_price'] ) && '' !== $r['regular_price'] ) {
                        $product->set_regular_price( $r['regular_price'] );
                    } elseif ( isset( $r['price'] ) ) {
                        $product->set_regular_price( $r['price'] );
                    }
                    break;

                case 'sale_price':
					// Empty value removes the sale price
                    if ( isset( $r['sale_price'] ) ) {
                        $product->set_sale_price( $r['sale_price'] );
                    }
                    break;

                case 'categories':
					// assign_terms returns true when a change was made
                    if ( isset( $r['categories'] ) ) {
						$extra_changes = self::assign_terms( $product_id, $r['categories'], 'product_cat' ) || $extra_changes;
					}
                    break;

                case 'tags':
                    if ( isset( $r['tags'] ) ) {
						$extra_changes = self::assign_terms( $product_id, $r['tags'], 'product_tag' ) || $extra_changes;
					}
                    break;

                case 'images':
                    $extra_changes = self::handle_images($product_id, $r, $p) || $extra_changes;
                    break;

                case 'meta':
                    $extra_changes = self::update_meta_fields($product_id, $p['meta_fields'] ?? '', $r) || $extra_changes;
                    break;
            }
        }

        // Only persist to DB if something actually changed
        $wc_changes = ! empty( $product->get_changes() );

        if ( $is_new || $wc_changes || $extra_changes ) {
            $product->save();
            self::log( ( $is_new ? "OK: Created" : "OK: Updated" ) . " product ID {$product_id}" );
        } else {
            self::log( "SKIP: Unchanged product ID {$product_id}" );
        }
        return 'successful';
    }

    /* ====================================================================
       TERM ASSIGNMENT
    ==================================================================== */
    /**
     * Assign taxonomy terms to a product.
     * Returns true if terms were changed, false if already identical.
     * An empty $str value removes all terms (allows clearing via import).
     */
    private static function assign_terms( $product_id, $str, $taxonomy ): bool {

		// current terms (IDs)
		$current = wp_get_object_terms( $product_id, $taxonomy, [ 'fields' => 'ids' ] );
		if ( is_wp_error( $current ) ) return false;

		// Desired terms - empty string means "remove all"
		$desired_ids = [];
		$desired = array_filter( array_map( 'trim', explode( ',', (string) $str ) ) );

		// Per-request memo: term_exists() hits the DB twice per call; large
		// CSV imports otherwise issue N×M lookups for the same N terms.
		static $term_cache = [];

		foreach ( $desired as $term_name ) {
			$cache_key = $taxonomy . '|' . $term_name;
			if ( ! array_key_exists( $cache_key, $term_cache ) ) {
				$term = term_exists( $term_name, $taxonomy );
				$term_cache[ $cache_key ] = ( $term && ! is_wp_error( $term ) )
					? (int) $term['term_id']
					: 0;
				// Unknown terms are skipped by design (no auto-create), but
				// silently dropping them makes the import LOOK successful while
				// categories are missing. Log once per unique term per request.
				if ( ! $term_cache[ $cache_key ] ) {
					self::log( "WARN: {$taxonomy} term '{$term_name}' not found — skipped (terms are not auto-created)." );
				}
			}
			if ( $term_cache[ $cache_key ] ) {
				$desired_ids[] = $term_cache[ $cache_key ];
			}
		}

		sort( $current );
		sort( $desired_ids );

		if ( $current === $desired_ids ) {
			return false; // no change
		}

		wp_set_object_terms( $product_id, $desired_ids, $taxonomy );
		return true;
	}

    /* ====================================================================
       META FIELDS
    ==================================================================== */
    private static function update_meta_fields($product_id, $meta_fields, $row): bool {
        $changed = false;
        if (!$meta_fields) return false;

        $keys = array_map('trim', explode(',', $meta_fields));

        foreach ($keys as $key) {
            if ( $key === '' || ! isset( $row[ $key ] ) ) continue;

            $value = sanitize_text_field( $row[ $key ] );

            if ( $value === '' ) {
                // Empty value in CSV -> delete the meta key entirely
                $changed = delete_post_meta( $product_id, $key ) || $changed;
            } else {
                $changed = update_post_meta( $product_id, $key, $value ) || $changed;
            }
        }
        return $changed;
    }

    /* ====================================================================
       IMAGE IMPORT
    ==================================================================== */
	private static function get_drive_files($folder_id, $api_key) {

		// Strict whitelist to prevent Drive API query injection.
		$folder_id = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $folder_id );
		if ( strlen( $folder_id ) < 10 ) return [];

		$cache_key = md5($folder_id . '|' . $api_key);

		if (array_key_exists($cache_key, self::$drive_files_cache)) {
			return self::$drive_files_cache[$cache_key];
		}

		$data = self::list_drive_files([
			'q'      => "'{$folder_id}' in parents",
			'fields' => 'nextPageToken,files(id,name)',
			'key'    => $api_key,
		], true);

		if ($data === null) return self::$drive_files_cache[$cache_key] = null;

		$files = [];
		foreach ($data as $f) {
			$files[$f['name']] = $f['id'];
		}

		// cache in-memory
		self::$drive_files_cache[$cache_key] = $files;

		return $files;
	}

	private static function list_drive_files(array $query_args, bool $paginate = true): ?array {

		// Respect the backoff transient set on 4xx/5xx — without this, the
		// next cron tick fires immediately and burns rate-limit budget.
		if ( false !== get_transient( 'smttool_gdi_drive_backoff' ) ) {
			self::log( 'INFO: skipping Drive API call — backoff transient active.' );
			return null;
		}

		$files      = [];
		$page_token = '';
		$attempts   = 0;
		$max_files  = 10000; // hard cap to protect memory in worst case
		$started    = microtime( true );
		$budget     = 60.0;  // hard wall-clock cap (seconds)

		do {
			$args = $query_args;
			if ( $page_token !== '' ) {
				$args['pageToken'] = $page_token;
			}

			$api = add_query_arg( $args, 'https://www.googleapis.com/drive/v3/files' );
			$res = wp_remote_get( $api, ['timeout' => 20] );

			if ( is_wp_error( $res ) ) {
				self::log("ERROR: Google Drive error: " . $res->get_error_message());
				return null;
			}

			// Quota / auth errors should back off — without this, the next
			// cron tick retries immediately and burns rate-limit budget.
			$code = (int) wp_remote_retrieve_response_code( $res );
			if ( $code === 403 || $code === 429 ) {
				self::log( "WARN: Drive API rate-limited ({$code}) — setting 15-min backoff." );
				set_transient( 'smttool_gdi_drive_backoff', 1, 15 * MINUTE_IN_SECONDS );
				return null;
			}
			if ( $code >= 500 ) {
				self::log( "WARN: Drive API server error ({$code}) — short backoff." );
				set_transient( 'smttool_gdi_drive_backoff', 1, 5 * MINUTE_IN_SECONDS );
				return null;
			}

			$data = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( $code !== 200 || ! is_array( $data['files'] ?? null ) ) {
				return null;
			}

			$files = array_merge( $files, $data['files'] );
			$page_token = $paginate ? (string) ( $data['nextPageToken'] ?? '' ) : '';
			$attempts++;

			if ( count( $files ) >= $max_files ) {
				self::log( "WARN: list_drive_files reached {$max_files} files cap — truncating." );
				break;
			}
			if ( ( microtime( true ) - $started ) > $budget ) {
				self::log( "WARN: list_drive_files exceeded {$budget}s budget — truncating." );
				break;
			}
		} while ( $paginate && $page_token !== '' && $attempts < 100 );

		return $page_token === '' ? $files : null;
	}
	
	private static function get_drive_subfolder_id($parent_folder_id, $folder_name, $api_key) {

		// Strict whitelist to prevent Drive API query injection.
		$parent_folder_id = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $parent_folder_id );
		if ( strlen( $parent_folder_id ) < 10 ) return null;
		$folder_name = sanitize_text_field( (string) $folder_name );

		$cache_key = md5($parent_folder_id . '|' . $folder_name . '|' . $api_key);

		if (!array_key_exists($cache_key, self::$drive_subfolder_cache)) {
			$name = str_replace(["\\", "'"], ["\\\\", "\\'"], $folder_name);
			$folders = self::list_drive_files([
				'q' => "'{$parent_folder_id}' in parents and trashed = false and mimeType = 'application/vnd.google-apps.folder' and name = '{$name}'",
				'fields' => 'nextPageToken,files(id,name,mimeType)',
				'key' => $api_key,
			]);
			self::$drive_subfolder_cache[$cache_key] = $folders === null
				? false
				: ($folders[0]['id'] ?? null);
		}
		$result = self::$drive_subfolder_cache[$cache_key];
		if ($result === false) throw new RuntimeException('Could not read Drive image folder.');
		return $result;
	}
	
    private static function handle_images($product_id, $row, $p): bool {

        static $parent_state = []; // [ parent_id => [has, id, renewed] ]

		$image_field = $row['images'] ?? $row['image'] ?? $row['photo'] ?? '';
        if (!$image_field) return false;
		$alt_raw         = $row['image_alt'] ?? $row['alt_text'] ?? '';
		$caption_raw     = $row['image_caption'] ?? '';
		$description_raw = $row['image_description'] ?? '';
		$alt_texts       = self::parse_image_metadata_values(
			$alt_raw,
			! isset( $row['image_alt'] ) && isset( $row['alt_text'] )
		);
		$captions        = self::parse_image_metadata_values( $caption_raw );
		$descriptions    = self::parse_image_metadata_values( $description_raw );

		// Short-circuit when the image list and its metadata are byte-identical
		// to the previous run. Without this, EVERY cron tick where
		// the CSV hash has shifted re-downloads + re-sideloads every image
		// for every product, churning the media library and losing custom
		// alt text users may have edited.
		$legacy_hash = md5( wp_json_encode( [ $image_field, $alt_raw, $caption_raw, $description_raw ] ) );
		$row_image_hash = 'v2:' . $legacy_hash;
		$stored_hash    = (string) get_post_meta( $product_id, '_smttool_gdi_image_hash', true );
		if ($stored_hash === $row_image_hash) {
			return false;
		}
		$parent_id = wp_get_post_parent_id($product_id);
		$is_variation = get_post_type($product_id) === 'product_variation';
		$image_list = array_values(array_filter(array_map('trim', explode(',', $image_field)), 'strlen'));
		if ($is_variation) $image_list = array_slice($image_list, 0, 1);
		if ($stored_hash === $legacy_hash && $image_list) {
			// Older imports could save a hash even when only part of a gallery arrived.
			$existing = [(int) get_post_thumbnail_id($product_id)];
			if (!$is_variation) {
				$gallery = get_post_meta($product_id, '_product_image_gallery', true);
				if ($gallery !== '') $existing = array_merge($existing, explode(',', $gallery));
			}
			if (count($existing) === count($image_list) && count(array_filter($existing, 'wp_attachment_is_image')) === count($existing)) {
				update_post_meta($product_id, '_smttool_gdi_image_hash', $row_image_hash);
				return false;
			}
		}

        $folder_url = $p['folder_url'] ?? '';
        $api_key    = $p['google_api'] ?? '';

        if (!preg_match('~/folders/([^/?]+)~', $folder_url, $m)) {
            throw new RuntimeException('Could not extract Drive image folder ID.');
        }

        $parent_folder_id = $m[1];
		$target_folder    = trim($p['image_folder'] ?? 'images');

		/* resolve subfolder ONCE */
		$images_folder_id = self::get_drive_subfolder_id(
			$parent_folder_id,
			$target_folder,
			$api_key
		);

		if (!$images_folder_id) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The batch writes the folder name to a plain-text log. The admin log viewer inserts it as text.
			throw new RuntimeException("Drive image folder '" . sanitize_text_field($target_folder) . "' was not found.");
		}

		/* fetch files ONCE */
		$files = self::get_drive_files($images_folder_id, $api_key);

		if ($files === null) throw new RuntimeException('Could not list Drive images.');
		if (!$image_list || array_diff($image_list, array_keys($files))) {
			throw new RuntimeException('Drive images missing for product ' . (int) $product_id . '.');
		}

        if ( $is_variation && ! isset( $parent_state[ $parent_id ] ) ) {

			$pid = (int) get_post_thumbnail_id( $parent_id );

			$parent_state[ $parent_id ] = [
				'has'     => (bool) $pid,
				'id'      => $pid,
				'renewed' => false,
			];
		}

		$old_thumb = (int) get_post_thumbnail_id($product_id);
		$old_gallery = [];
		if (!$is_variation) {
			$gallery_old = get_post_meta($product_id, '_product_image_gallery', true);
			if ($gallery_old) {
				$old_gallery = array_filter(array_map('intval', explode(',', $gallery_old)));
			}
		}

		/* ---------------- IMPORT NEW IMAGES ---------------- */

		// Stage all replacements before modifying the existing image references.
		$new_ids = [];
		try {
			foreach ($image_list as $index => $filename) {
				$metadata = [
					'alt' => $alt_texts[$index] ?? '',
					'caption' => $captions[$index] ?? '',
					'description' => $descriptions[$index] ?? '',
				];
				$id = self::import_drive_image($files[$filename], $filename, $product_id, $metadata);
				if (!$id) throw new RuntimeException("Could not import image for product {$product_id}.");
				$new_ids[] = (int) $id;
			}

			$main = $new_ids[0];
			if (!wp_get_attachment_image($main, 'thumbnail')) {
				throw new RuntimeException("Invalid thumbnail for product {$product_id}.");
			}
			set_post_thumbnail($product_id, $main);
			if ((int) get_post_thumbnail_id($product_id) !== $main) {
				throw new RuntimeException("Could not save thumbnail for product {$product_id}.");
			}
			if (!$is_variation) {
				$gallery = implode(',', array_slice($new_ids, 1));
				if ($gallery === '') delete_post_meta($product_id, '_product_image_gallery');
				else update_post_meta($product_id, '_product_image_gallery', $gallery);
				if ((string) get_post_meta($product_id, '_product_image_gallery', true) !== $gallery) {
					throw new RuntimeException("Could not save gallery for product {$product_id}.");
				}
			} else {
				$state = &$parent_state[$parent_id];
				if (!$state['renewed'] && (!$state['has'] || $state['id'] === $old_thumb)) {
					set_post_thumbnail($parent_id, $main);
					if ((int) get_post_thumbnail_id($parent_id) !== $main) {
						throw new RuntimeException("Could not save inherited thumbnail for product {$parent_id}.");
					}
					$state['renewed'] = true;
				}
			}
		} catch (Throwable $error) {
			// Restore the previous thumbnail when a later write failed.
			if ($new_ids && (int) get_post_thumbnail_id($product_id) === $new_ids[0]) {
				if ($old_thumb) update_post_meta($product_id, '_thumbnail_id', $old_thumb);
				else delete_post_meta($product_id, '_thumbnail_id');
			}
			foreach ($new_ids as $id) self::safe_delete_attachment($id);
			throw $error;
		}
		foreach (array_unique(array_merge([$old_thumb], $old_gallery)) as $id) {
			self::safe_delete_attachment((int) $id);
		}
		update_post_meta( $product_id, '_smttool_gdi_image_hash', $row_image_hash );
        return !empty($new_ids);
    }

	/**
	 * Parse per-image metadata from one CSV field.
	 *
	 * New image_* columns use "|" because natural captions/descriptions often
	 * contain commas. Legacy alt_text keeps its original comma-separated
	 * behaviour for backward compatibility.
	 *
	 * @return string[]
	 */
	private static function parse_image_metadata_values( $raw, bool $legacy_comma = false ): array {
		$raw = (string) $raw;
		if ( '' === $raw ) {
			return [];
		}

		$separator = $legacy_comma ? ',' : '|';
		return array_map( 'trim', explode( $separator, $raw ) );
	}

    /**
     * Delete an attachment only if no OTHER post references it as featured image
     * or in its product gallery. Prevents breaking links when an image is shared
     * across products.
     */
    private static function safe_delete_attachment(int $attachment_id): void {
        if ($attachment_id <= 0) return;
        global $wpdb;
        // Include variations, unpublished posts and the product currently being updated.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check current cross-post references immediately before deleting the attachment.
        $reference = $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$wpdb->postmeta}
             WHERE (meta_key = '_thumbnail_id' AND meta_value = %s)
                OR (meta_key = '_product_image_gallery' AND
                    (meta_value = %s OR meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s))
             LIMIT 1", (string) $attachment_id, (string) $attachment_id,
            $attachment_id . ',%', '%,' . $attachment_id, '%,' . $attachment_id . ',%'
        ));
        if ($reference === null && !$wpdb->last_error) wp_delete_attachment($attachment_id, true);
    }

    private static function import_drive_image($file_id, $filename, $product_id, array $metadata = []) {

        // Strict file_id whitelist before constructing the URL.
        $file_id_clean = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $file_id );
        if ( strlen( $file_id_clean ) < 10 ) {
            self::log( "WARN: Invalid Drive file ID '{$file_id}'" );
            return false;
        }
        $url = "https://drive.google.com/uc?export=download&id={$file_id_clean}";
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $tmp = download_url( $url, 30 );

        if (is_wp_error($tmp)) {
            self::log("WARN: download_url error for {$filename}: " . $tmp->get_error_message());
            return false;
        }

        // --- SAFETY: enforce size + MIME + extension allowlist ---
        $size = is_file( $tmp ) ? (int) filesize( $tmp ) : 0;
        $max  = 20 * 1024 * 1024; // 20 MB hard cap per image
        if ( $size <= 0 || $size > $max ) {
            self::log( "WARN: file {$filename} size {$size} exceeds cap or is empty — skipping." );
            wp_delete_file( $tmp );
            return false;
        }

        // Extension allowlist mapped to expected MIME.
        $ext_allowed = [
            'jpg'  => [ 'image/jpeg' ],
            'jpeg' => [ 'image/jpeg' ],
            'png'  => [ 'image/png' ],
            'gif'  => [ 'image/gif' ],
            'webp' => [ 'image/webp' ],
            'avif' => [ 'image/avif' ],
        ];
        $ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
        if ( ! isset( $ext_allowed[ $ext ] ) ) {
            self::log( "WARN: file {$filename} extension '{$ext}' not in image allowlist." );
            wp_delete_file( $tmp );
            return false;
        }

        // Detect actual MIME via finfo / wp_check_filetype.
        $detected_mime = '';
        if ( function_exists( 'finfo_open' ) ) {
            $finfo = @finfo_open( FILEINFO_MIME_TYPE );
            if ( $finfo ) {
                $detected_mime = (string) finfo_file( $finfo, $tmp );
            }
        }
        if ( '' !== $detected_mime && ! in_array( $detected_mime, $ext_allowed[ $ext ], true ) ) {
            self::log( "WARN: file {$filename} MIME mismatch (detected={$detected_mime}, ext={$ext}) — skipping." );
            wp_delete_file( $tmp );
            return false;
        }

        $file = [
            'name'     => sanitize_file_name($filename),
            'tmp_name' => $tmp,
        ];

        try {
            $id = media_handle_sideload($file, $product_id);
        } catch (Throwable $e) {
            self::log("WARN: Exception importing {$filename}: " . $e->getMessage());
            wp_delete_file($tmp);
            return false;
        }

        if (is_wp_error($id)) {
            self::log("WARN: media_handle_sideload failed for {$filename}");
			wp_delete_file($tmp);
            return false;
        }
		
		/* ======================================================
		   ATTACHMENT SEO METADATA
		====================================================== */

		// fallback: filename without extension
		$fallback    = pathinfo( $filename, PATHINFO_FILENAME );
		$alt_text    = trim( (string) ( $metadata['alt'] ?? '' ) ) ?: $fallback;
		$caption     = trim( (string) ( $metadata['caption'] ?? '' ) );
		$description = trim( (string) ( $metadata['description'] ?? '' ) ) ?: $alt_text;

		// Alt text
		update_post_meta(
			$id,
			'_wp_attachment_image_alt',
			sanitize_text_field($alt_text)
		);

		// Keep the attachment title generated by media_handle_sideload() from
		// the filename. Caption and description are independently importable.
		wp_update_post([
			'ID'           => $id,
			'post_excerpt' => sanitize_text_field( $caption ),
			'post_content' => wp_kses_post( $description ),
		]);

        return $id;
    }

    /**
	 * Write a message to the GDI import log.
	 *
	 * Used by cron, ajax handlers and admin UI.
	 *
	 * @param string $msg Log message.
	 */
	public static function log( string $msg ): void {

		$upload = wp_upload_dir();
		$dir    = trailingslashit( $upload['basedir'] ) . 'smt-gdi-logs/';
		$file   = $dir . 'import.log';

		if ( ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				self::$log_write_failed = true;
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Last-resort fallback when the plugin log directory cannot be created.
				error_log( 'SMT Toolkit GDI: Failed to create log directory: ' . $dir );
				return;
			}
			self::$log_write_failed = false;
			self::write_file( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
			self::write_file( $dir . '.htaccess', "Deny from all\n" );
		}

		$time = current_time( 'Y-m-d H:i:s' );
		$line = sprintf( "[%s] %s\n", $time, $msg );

		self::$log_write_failed = true;
		if ( ! self::write_file( $file, $line, FILE_APPEND | LOCK_EX ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Last-resort fallback when the plugin log file cannot be appended.
			error_log( 'SMT Toolkit GDI: Failed to append log file: ' . $file );
			return;
		}
		self::$log_write_failed = false;

		// Auto-truncate if too big (> 500 KB)
		// clearstatcache needed: PHP caches filesize, file was just appended to
		clearstatcache( true, $file );
		if ( file_exists( $file ) && filesize( $file ) > 500000 ) {
			self::write_file(
				$file,
				sprintf( "[%s] INFO: Log cleaned (exceeded 500KB)\n", $time ),
				LOCK_EX
			);
		}
	}
}
