<?php
if (!defined('ABSPATH')) exit;

class SMTTOOL_GDI_Ajax {

    public static function init() {

        // Import process
        add_action('wp_ajax_smttool_gdi_start_import',  [__CLASS__, 'start_import']);
        add_action('wp_ajax_smttool_gdi_import_batch',  [__CLASS__, 'import_batch']);

        // Profiles CRUD
        add_action('wp_ajax_smttool_gdi_get_profile',        [__CLASS__, 'get_profile']);
        add_action('wp_ajax_smttool_gdi_save_profile',       [__CLASS__, 'save_profile']);
        add_action('wp_ajax_smttool_gdi_delete_profile',     [__CLASS__, 'delete_profile']);
        add_action('wp_ajax_smttool_gdi_get_profiles_table', [__CLASS__, 'get_profiles_table']);

        // Log
        add_action('wp_ajax_smttool_gdi_get_log', [__CLASS__, 'get_log']);
    }

    /* ===============================================================
       START IMPORT
    =============================================================== */
    public static function start_import() {

        check_ajax_referer('smttool_gdi_run', '_ajax_nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		$profile_id = isset($_POST['profile_id'])
			? sanitize_text_field(wp_unslash($_POST['profile_id']))
			: '';
		$profiles   = SMTTOOL_Data_Provider::get_gdi_profiles();

		if (empty($profiles[$profile_id])) {
			wp_send_json_error(['message' => __('Profile not found.', 'smt-toolkit')]);
			return;
		}

		if ( ! self::acquire_import_lock( $profile_id ) ) {
			wp_send_json_error(['message' => __('Import is already running for this profile.', 'smt-toolkit')], 409);
			return;
		}

		try {
			SMTTOOL_Data_Provider::delete_option('smttool_gdi_offset_' . $profile_id);
			// Also drop a mid-import cron offset: the manual run replaces the
			// shared CSV cache, so a stale cron offset would point into a file
			// that no longer matches (it self-heals, but with an error log).
			SMTTOOL_Data_Provider::delete_option('smttool_gdi_cron_offset_' . $profile_id);
			SMTTOOL_Data_Provider::update_option('smttool_gdi_last_status_' . $profile_id, 'running', false);

			// Clear any leftover CSV temp file so the first batch downloads fresh data
			require_once SMTTOOL_PATH . 'includes/modules/google-drive-importer/class-gdi-importer.php';
			SMTTOOL_GDI_Importer::clear_csv_cache($profile_id);
		} finally {
			self::release_import_lock( $profile_id );
		}

		wp_send_json_success([
			'profile_id' => $profile_id,
		]);
    }

    /* ===============================================================
       IMPORT BATCH
    =============================================================== */
    public static function import_batch() {
		
		check_ajax_referer('smttool_gdi_run', '_ajax_nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

        $profile_id = isset($_POST['profile_id'])
			? sanitize_text_field(wp_unslash($_POST['profile_id']))
			: '';

		if ( '' === $profile_id ) {
			wp_send_json_error(['message' => __('Profile not found.', 'smt-toolkit')]);
			return;
		}

        require_once SMTTOOL_PATH . 'includes/modules/google-drive-importer/class-gdi-importer.php';

        $limit = isset($_POST['limit'])
			? intval(wp_unslash($_POST['limit']))
			: 50;
        if ($limit < 10 || $limit > 300) {
            $limit = 50;
        }

		if ( ! self::acquire_import_lock( $profile_id ) ) {
			wp_send_json_error(['message' => __('Import is already running for this profile.', 'smt-toolkit')], 409);
			return;
		}

		try {
			$result = SMTTOOL_GDI_Importer::run_ajax_batch($profile_id, $limit);
		} finally {
			self::release_import_lock( $profile_id );
		}

		if ($result['status'] === 'skipped') {
			wp_send_json_success([
				'status'  => 'skipped',
				'message' => __('CSV unchanged. Import skipped.', 'smt-toolkit'),
				'total'   => $result['total'],
			]);
		}

		wp_send_json_success($result);
    }

	private static array $import_locks = [];
	private static function acquire_import_lock( string $profile_id ): bool {
		$lock = SMTTOOL_Concurrency::acquire( 'gdi-profile-' . sanitize_key( $profile_id ), 1800 );
		if ( ! $lock ) return false;
		self::$import_locks[$profile_id] = $lock;
		return true;
	}
	private static function release_import_lock( string $profile_id ): void {
		SMTTOOL_Concurrency::release( self::$import_locks[$profile_id] ?? null );
		unset( self::$import_locks[$profile_id] );
	}

    /* ===============================================================
       GET PROFILE
    =============================================================== */
    public static function get_profile() {

        check_ajax_referer('smttool_gdi_run', '_ajax_nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		$id = isset($_POST['id'])
			? sanitize_text_field(wp_unslash($_POST['id']))
			: '';
        $profiles = SMTTOOL_Data_Provider::get_gdi_profiles();

        if (empty($profiles[$id])) {
            wp_send_json_error(['message' => __('Profile not found.', 'smt-toolkit')]);
            return;
        }

        // Mask the Google API key — return a placeholder reflecting whether a
        // key is stored, never the raw value. The save handler treats empty
        // input as "keep current".
        $profile = $profiles[$id];
        $stored_key = (string) ( $profile['google_api'] ?? '' );
        $profile['google_api'] = '' !== $stored_key
            ? '••••' . substr( $stored_key, -4 )
            : '';

        wp_send_json_success($profile);
    }

    /* ===============================================================
       SAVE PROFILE
    =============================================================== */
    public static function save_profile() {

        check_ajax_referer('smttool_gdi_save', '_ajax_nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

        $profiles = SMTTOOL_Data_Provider::get_gdi_profiles();

        $id        = sanitize_key( wp_unslash( $_POST['id'] ?? '' ) );
        $is_update = ( ! empty( $id ) && isset( $profiles[ $id ] ) );
        $new_id    = $is_update ? $id : uniqid( 'smttool_gdi_' );

		// --- Validated enums ---
		$interval_raw = sanitize_text_field( wp_unslash( $_POST['interval'] ?? '0' ) );
		$interval     = in_array( $interval_raw, [ '0', 'daily', 'weekly', 'monthly' ], true )
			? $interval_raw : '0';

		$priority_raw = sanitize_key( $_POST['priority'] ?? 'sku' );
		$priority     = in_array( $priority_raw, [ 'sku', 'id' ], true ) ? $priority_raw : 'sku';

		$new_behavior_raw = sanitize_text_field( wp_unslash( $_POST['new_behavior'] ?? 'publish' ) );
		$new_behavior     = in_array( $new_behavior_raw, [ 'publish', 'draft', 'skip' ], true )
			? $new_behavior_raw : 'publish';

		$name       = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		$google_api = sanitize_text_field( wp_unslash( $_POST['google_api'] ?? '' ) );
		$folder_url = esc_url_raw( wp_unslash( $_POST['folder_url'] ?? '' ) );
		$csv_file   = sanitize_text_field( wp_unslash( $_POST['csv_file'] ?? '' ) );

		// Keep existing key on edit when the field is empty or still shows the
		// masked placeholder ("••••XXXX"). Prevents wiping the key on resave.
		if ( $is_update ) {
			$existing_key = (string) ( $profiles[ $id ]['google_api'] ?? '' );
			if ( '' === $google_api || str_starts_with( $google_api, '••••' ) ) {
				$google_api = $existing_key;
			}
		}

		if ( '' === $name || '' === $google_api || '' === $folder_url || '' === $csv_file ) {
			wp_send_json_error(['message' => __('Please fill in all required fields.', 'smt-toolkit')]);
			return;
		}

		// --- Fields allowlist ---
		$allowed_fields = [
			'type', 'sku', 'barcode', 'name', 'short_desc', 'desc',
			'sale_start', 'sale_end', 'in_stock', 'regular_price', 'sale_price',
			'categories', 'tags', 'images', 'meta',
		];

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$fields_raw = isset( $_POST['fields'] ) ? wp_unslash( $_POST['fields'] ) : [];
		$fields     = [];

		if ( is_array( $fields_raw ) ) {
			// Hard cap on array length — admin form has ~15 entries, anything
			// larger is malformed or a crafted payload.
			$fields_raw = array_slice( $fields_raw, 0, 50 );
			foreach ( $fields_raw as $v ) {
				$v = sanitize_text_field( $v );
				if ( in_array( $v, $allowed_fields, true ) ) {
					$fields[] = $v;
				}
			}
		}

		$profiles[ $new_id ] = [
			'name'         => $name,
			'google_api'   => $google_api,
			'folder_url'   => $folder_url,
			'csv_file'     => $csv_file,
			'csv_delimiter'=> substr( sanitize_text_field( wp_unslash( $_POST['csv_delimiter'] ?? ',' ) ), 0, 1 ) ?: ',',
			'image_folder' => sanitize_text_field( wp_unslash( $_POST['image_folder'] ?? '' ) ),
			'interval'     => $interval,
			'priority'     => $priority,
			'fields'       => $fields,
			'meta_fields'  => implode( ',', array_filter( array_map(
				'trim',
				explode( ',', sanitize_text_field( wp_unslash( $_POST['meta_fields'] ?? '' ) ) )
			) ) ),
			'new_behavior' => $new_behavior,
		];

        SMTTOOL_Data_Provider::update_gdi_profiles( $profiles );
        SMTTOOL_Data_Provider::update_option( 'smttool_gdi_last_status_' . $new_id, 'ok', false );
		if ( $new_id && $interval !== '0' ) {
			SMTTOOL_GDI_Cron::trigger_first_run();
		} else {
			SMTTOOL_GDI_Cron::ensure_schedule();
		}

        wp_send_json_success([
            'message' => $is_update
                ? __('Profile updated.', 'smt-toolkit')
                : __('New profile created.', 'smt-toolkit'),
            'id'      => $new_id,
        ]);
    }

    /* ===============================================================
       DELETE PROFILE
    =============================================================== */
    public static function delete_profile() {

        check_ajax_referer('smttool_gdi_run', '_ajax_nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

        $id = isset($_POST['id'])
			? sanitize_text_field(wp_unslash($_POST['id']))
			: '';
        if (!$id) {
            wp_send_json_error(['message' => __('Missing ID.', 'smt-toolkit')]);
            return;
        }

        $profiles = SMTTOOL_Data_Provider::get_gdi_profiles();

        if (!isset($profiles[$id])) {
            wp_send_json_error(['message' => __('Profile not found.', 'smt-toolkit')]);
            return;
        }

        unset($profiles[$id]);
        SMTTOOL_Data_Provider::update_gdi_profiles( $profiles );

        SMTTOOL_Data_Provider::delete_option( 'smttool_gdi_last_run_' . $id );
        SMTTOOL_Data_Provider::delete_option( 'smttool_gdi_last_status_' . $id );
        SMTTOOL_Data_Provider::delete_option( 'smttool_gdi_offset_' . $id );
        SMTTOOL_Data_Provider::delete_option( 'smttool_gdi_cron_offset_' . $id );
        SMTTOOL_Data_Provider::delete_option( 'smttool_gdi_csv_hash_' . $id );

        // Remove temp CSV file if an import was in progress
        require_once SMTTOOL_PATH . 'includes/modules/google-drive-importer/class-gdi-importer.php';
        SMTTOOL_GDI_Importer::clear_csv_cache($id);
		SMTTOOL_GDI_Cron::ensure_schedule();

        wp_send_json_success([
            'message' => __('Profile deleted.', 'smt-toolkit')
        ]);
    }

    /* ===============================================================
       GET LOG
    =============================================================== */
    public static function get_log() {

		check_ajax_referer( 'smttool_gdi_run', '_ajax_nonce' );
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		WP_Filesystem();

		global $wp_filesystem;

		if ( ! $wp_filesystem ) {
			wp_send_json_success( [
				'content' => esc_html__( '- Log is empty -', 'smt-toolkit' ),
			] );
		}

		$upload = wp_upload_dir();
		$file   = trailingslashit( $upload['basedir'] ) . 'smt-gdi-logs/import.log';

		if ( ! $wp_filesystem->exists( $file ) ) {
			wp_send_json_success( [
				'content' => esc_html__( '- Log is empty -', 'smt-toolkit' ),
			] );
		}

		$contents = $wp_filesystem->get_contents( $file );
		if ( $contents === false || $contents === '' ) {
			wp_send_json_success( [
				'content' => esc_html__( '- Log is empty -', 'smt-toolkit' ),
			] );
		}

		$lines = explode( "\n", $contents );

		// Return last 200 lines
		$tail = array_slice( $lines, -200 );

		wp_send_json_success( [
			'content' => implode( "\n", $tail ),
		] );
	}

    /* ===============================================================
       PROFILES TABLE
    =============================================================== */
    public static function get_profiles_table() {
		
		check_ajax_referer('smttool_gdi_run', '_ajax_nonce');
		if (!current_user_can(SMTTOOL_CAPABILITY)) {
			wp_send_json_error(['message' => __('Permission denied.', 'smt-toolkit')]);
			return;
		}

        $profiles = SMTTOOL_Data_Provider::get_gdi_profiles();

        ob_start();

        if ($profiles) {
            foreach ($profiles as $key => $p) {

                $last_run    = SMTTOOL_Data_Provider::get_option( 'smttool_gdi_last_run_' . $key, 0 );
                $last_status = SMTTOOL_Data_Provider::get_option( 'smttool_gdi_last_status_' . $key, 'none' );
                $last_run_text = $last_run ? date_i18n('d.m.Y H:i', $last_run) : '-';
				$interval_labels = [
					'manual' => __( 'Manual', 'smt-toolkit' ),
					'daily'  => __( 'Daily', 'smt-toolkit' ),
					'weekly' => __( 'Weekly', 'smt-toolkit' ),
					'monthly'=> __( 'Monthly', 'smt-toolkit' ),
				];
				$interval_key = $p['interval'] === 0 || $p['interval'] === '0'
					? 'manual'
					: (string) $p['interval'];

				$run_interval = $interval_labels[ $interval_key ]
					?? $interval_labels['manual'];
				

                switch ($last_status) {
                    case 'ok':      $status = '<span class="gdi-status ok">✅</span>'; break;
                    case 'running': $status = '<span class="gdi-status run"></span>'; break;
                    case 'finished_with_errors':
                    case 'error':   $status = '<span class="gdi-status err">⚠️</span>'; break;
					case 'skipped': $status = '<span class="gdi-status skip">⏭️</span>'; break;
                    default:        $status = '<span class="gdi-status none">-</span>';
                }

                echo '<tr>
                        <td><strong>' . esc_html($p['name']) . '</strong></td>
                        <td><a href="' . esc_url( $p['folder_url'] ) . '" target="_blank" rel="noopener noreferrer">
							' . esc_html__( 'Google Drive', 'smt-toolkit' ) . '
						</a></td>
                        <td>' . esc_html($p['csv_file']) . '</td>
						<td style="text-align:center">' . esc_html($p['csv_delimiter']) . '</td>
                        <td>' . esc_html($run_interval) . '</td>
                        <td>' . esc_html( strtoupper( $p['priority'] ) ) . '</td>
                        <td class="gdi-last-run">' . esc_html($last_run_text) . '</td>
                        <td style="text-align:center">' . wp_kses_post( $status ) . '</td>
                        <td style="text-align:center">
                            <button class="button button-primary gdi-run-btn" data-id="' . esc_attr($key) . '">' . esc_html__('Run', 'smt-toolkit') . '</button>
                            <button class="button gdi-edit-btn" data-id="' . esc_attr($key) . '">' . esc_html__('Edit', 'smt-toolkit') . '</button>
                            <button class="button button-secondary gdi-delete-btn" data-id="' . esc_attr($key) . '">' . esc_html__('Delete', 'smt-toolkit') . '</button>
                        </td>
                    </tr>';
            }
        } else {
            echo '<tr><td colspan="9" style="text-align:center;">' .
                esc_html__( 'No profiles yet.', 'smt-toolkit' ) .
                '</td></tr>';
        }
		
		$output = ob_get_clean();

		wp_send_json_success( array('html' => $output) );

    }
}
