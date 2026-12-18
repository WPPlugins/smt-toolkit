<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Translit_Ajax {

	const TRANSIENT_RUNNING = 'smttool_translit_running';  // TTL lock - auto-expires if process dies
	const OPT_LAST_FILE     = 'smttool_translit_last_file'; // Persistent rollback metadata
	private const JOURNAL_PREFIX = "<?php exit; ?>\n";

	public static function init(): void {
		add_action( 'wp_ajax_smttool_translit_save_settings', [ __CLASS__, 'save_settings' ] );
		add_action( 'wp_ajax_smttool_translit_preview',       [ __CLASS__, 'preview' ] );
		add_action( 'wp_ajax_smttool_translit_convert',       [ __CLASS__, 'convert_existing' ] );
		add_action( 'wp_ajax_smttool_translit_rollback',      [ __CLASS__, 'rollback_from_csv' ] );
		add_action( 'admin_post_smttool_translit_download',   [ __CLASS__, 'download_journal' ] );
	}

	public static function journal_url(): string {
		return add_query_arg( '_wpnonce', wp_create_nonce( 'smttool_translit_download' ), admin_url( 'admin-post.php?action=smttool_translit_download' ) );
	}

	private static function journal_path( array $last ): string {
		$upload = wp_upload_dir();
		$dir = realpath( trailingslashit( $upload['basedir'] ) . 'smt-toolkit-translit' );
		$path = empty( $last['file_path'] ) ? false : realpath( $last['file_path'] );
		return $dir && $path && dirname( $path ) === $dir && is_file( $path ) ? $path : '';
	}

	public static function download_journal(): void {
		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) wp_die( esc_html__( 'Permission denied.', 'smt-toolkit' ), '', [ 'response' => 403 ] );
		check_admin_referer( 'smttool_translit_download' );
		$path = self::journal_path( (array) SMTTOOL_Data_Provider::get_option( self::OPT_LAST_FILE, [] ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream an authenticated download without buffering the whole journal.
		$stream = $path ? fopen( $path, 'rb' ) : false;
		if ( ! $stream ) wp_die( esc_html__( 'Rollback file not found.', 'smt-toolkit' ), '', [ 'response' => 404 ] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( fread( $stream, strlen( self::JOURNAL_PREFIX ) ) !== self::JOURNAL_PREFIX ) rewind( $stream );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="transliteration-rollback.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput -- Authorized CSV attachment, not HTML.
		fpassthru( $stream );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $stream );
		exit;
	}

	/* ------------------------------------------------------------------
	 * SAVE SETTINGS
	 * ------------------------------------------------------------------ */

	public static function save_settings(): void {

		check_ajax_referer( 'smttool_translit_nonce', 'nonce' );
		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}

		$json  = isset( $_POST['rules'] ) ? sanitize_textarea_field( wp_unslash( $_POST['rules'] ) ) : '';
		$array = json_decode( $json, true );

		if ( ! is_array( $array ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Invalid JSON.', 'smt-toolkit' ) ] );
			return;
		}

		$clean = [];
		foreach ( $array as $char => $replace ) {
			$char    = sanitize_text_field( (string) $char );
			$replace = sanitize_text_field( (string) $replace );
			if ( $char !== '' ) {
				$clean[ $char ] = $replace;
			}
		}

		SMTTOOL_Data_Provider::update_translit_custom_table( $clean );
		SMTTOOL_Data_Provider::update_translit_keep_underscore( ! empty( $_POST['keep_underscore'] ) );
		SMTTOOL_Translit_Engine::flush_cache();

		wp_send_json_success( [ 'message' => esc_html__( 'Settings saved.', 'smt-toolkit' ) ] );
	}

	/* ------------------------------------------------------------------
	 * PREVIEW
	 * ------------------------------------------------------------------ */

	public static function preview(): void {

		check_ajax_referer( 'smttool_translit_nonce', 'nonce' );
		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}

		$text = isset( $_POST['text'] ) ? sanitize_text_field( wp_unslash( $_POST['text'] ) ) : '';
		wp_send_json_success( [ 'slug' => SMTTOOL_Translit_Engine::sanitize( $text ) ] );
	}

	/* ------------------------------------------------------------------
	 * BULK CONVERSION
	 * ------------------------------------------------------------------ */

	public static function convert_existing(): void {

		check_ajax_referer( 'smttool_translit_nonce', 'nonce' );
		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}

		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( 300 );

		if ( SMTTOOL_Cache::get_transient( self::TRANSIENT_RUNNING ) ) {
			wp_send_json_error( [ 'message' => __( 'Process already running.', 'smt-toolkit' ) ] );
			return;
		}

		SMTTOOL_Cache::set_transient( self::TRANSIENT_RUNNING, 1, 10 * MINUTE_IN_SECONDS );

		// Guarantee the lock is released even on wp_send_json_*()/wp_die() exits:
		// PHP `finally` does NOT run after die(), so the finally block below would
		// leave the lock stuck until its TTL on any in-try error path.
		register_shutdown_function( static function () {
			SMTTOOL_Cache::delete_transient( self::TRANSIENT_RUNNING );
		} );

		$csv_file   = '';
		$csv_handle = null;
		$upload     = wp_upload_dir();

		try {

			global $wpdb, $wp_filesystem;

			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			WP_Filesystem();

			if ( ! $wp_filesystem ) {
				wp_send_json_error( [ 'message' => __( 'Could not initialise WP_Filesystem.', 'smt-toolkit' ) ] );
				return;
			}

			// Prepare private upload directory.
			$dir = trailingslashit( $upload['basedir'] ) . 'smt-toolkit-translit/';
			wp_mkdir_p( $dir );

			// Block direct file access on Apache, including old CSV journals.
			$htaccess_content = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
			$wp_filesystem->put_contents( $dir . '.htaccess', $htaccess_content, FS_CHMOD_FILE );

			$index = $dir . 'index.php';
			if ( ! $wp_filesystem->exists( $index ) ) {
				$wp_filesystem->put_contents( $index, "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
			}

			// Also guard against direct PHP requests on servers ignoring .htaccess.
			$csv_file = $dir . 'translit-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 20, false, false ) . '.php';

			// Open the rollback journal BEFORE any change and append every row
			// before its corresponding change (see csv_write_row: write+flush).
			// The old approach buffered all rows and wrote the file at the very
			// end — a timeout/fatal mid-conversion (large media libraries easily
			// exceed the 300s budget on thumbnail regeneration) left hundreds of
			// renamed slugs/files with NO rollback journal at all.
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Incremental append; WP_Filesystem has no append mode.
			$csv_handle = @fopen( $csv_file, 'wb' );
			if ( ! $csv_handle ) {
				wp_send_json_error( [ 'message' => __( 'Could not create rollback CSV file.', 'smt-toolkit' ) ] );
				return;
			}
			$preamble = self::JOURNAL_PREFIX . "\xEF\xBB\xBF";
			if ( fwrite( $csv_handle, $preamble ) !== strlen( $preamble ) ) {
				throw new RuntimeException( __( 'Could not write rollback CSV file.', 'smt-toolkit' ) );
			}
			// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			self::csv_write_row( $csv_handle, [ 'type', 'id', 'old_slug', 'new_slug', 'old_file', 'new_file', 'old_guid', 'new_guid' ] );

			// Persist the rollback metadata UP FRONT for the same reason — after
			// a mid-run fatal the admin still sees and can use the partial journal.
			SMTTOOL_Data_Provider::update_option( self::OPT_LAST_FILE, [
				'time'      => time(),
				'file_path' => $csv_file,
			] );

			$updated_posts = 0;
			$updated_terms = 0;
			$updated_media = 0;

			/* ---- POSTS ---- */

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$posts = $wpdb->get_results(
				"SELECT ID, post_name, post_type, post_status
				 FROM {$wpdb->posts}
				 WHERE (post_status IN ('publish','future','private') OR (post_type = 'attachment' AND post_status = 'inherit'))
				   AND post_type NOT IN ('revision','nav_menu_item')"
			);

			foreach ( $posts as $post ) {

				$post_id   = (int) $post->ID;
				$post_type = (string) $post->post_type;
				$post_status = (string) $post->post_status;

				$old_slug = urldecode( (string) $post->post_name );
				if ( $old_slug === '' ) continue;

				$new_slug = SMTTOOL_Translit_Engine::sanitize( $old_slug );

				/* ---- ATTACHMENTS ---- */
				if ( $post_type === 'attachment' ) {

					$attached_file = get_attached_file( $post_id );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$old_guid = (string) $wpdb->get_var(
						$wpdb->prepare( "SELECT guid FROM {$wpdb->posts} WHERE ID = %d", $post_id )
					);

					$new_file = '';
					$new_guid = '';

					if ( $attached_file && file_exists( $attached_file ) ) {

						$pi       = pathinfo( $attached_file );
						$old_name = urldecode( $pi['filename'] ?? '' );
						$ext      = $pi['extension'] ?? '';
						$new_name = SMTTOOL_Translit_Engine::sanitize( $old_name );

						if ( $new_name && $new_name !== $old_name ) {

							$new_file = $pi['dirname'] . '/' . $new_name . ( $ext ? '.' . $ext : '' );

							if ( ! $wp_filesystem->exists( $new_file ) ) {

								// Record the rollback before moving the file. If
								// the move fails the row is harmless; if PHP dies
								// immediately after it succeeds, recovery remains
								// possible.
								self::csv_write_row( $csv_handle, [
									'media_copy', $post_id,
									$old_slug, '',
									$attached_file, $new_file,
									$old_guid, '',
								] );

								// Preserve old originals and thumbnail URLs used by existing content.
								if ( $wp_filesystem->copy( $attached_file, $new_file, false ) ) {

									update_attached_file( $post_id, $new_file );

									wp_update_attachment_metadata(
										$post_id,
										wp_generate_attachment_metadata( $post_id, $new_file )
									);

									$new_guid = str_replace(
										wp_normalize_path( $upload['basedir'] ),
										trailingslashit( $upload['baseurl'] ),
										wp_normalize_path( $new_file )
									);

									if ( $new_guid ) {
										// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
										$wpdb->update( $wpdb->posts, [ 'guid' => $new_guid ], [ 'ID' => $post_id ] );
									}

									$updated_media++;

								} else {
									$new_file = $new_guid = '';
								}
							} else {
								$new_file = $new_guid = '';
							}
						}
					}

					if ( $new_slug && $new_slug !== $old_slug ) {
						$new_slug = wp_unique_post_slug(
							$new_slug, $post_id, $post_status,
							$post_type, wp_get_post_parent_id( $post_id )
						);
						self::csv_write_row( $csv_handle, [
							'media', $post_id,
							$old_slug, $new_slug,
							'', '',
							$old_guid, '',
						] );
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						$wpdb->update( $wpdb->posts, [ 'post_name' => $new_slug ], [ 'ID' => $post_id ] );
						// Core records the previous slug so wp_old_slug_redirect()
						// 301s old URLs; the direct UPDATE bypasses that — without
						// this meta every pre-conversion link would 404.
						add_post_meta( $post_id, '_wp_old_slug', $old_slug );
						clean_post_cache( $post_id );
						$updated_posts++;
					}

					continue;
				}

				/* ---- REGULAR POSTS ---- */
				if ( $new_slug === '' || $new_slug === $old_slug ) continue;

				$new_slug = wp_unique_post_slug(
					$new_slug, $post_id, $post_status,
					$post_type, wp_get_post_parent_id( $post_id )
				);
				self::csv_write_row( $csv_handle, [ 'post', $post_id, $old_slug, $new_slug, '', '', '', '' ] );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->update( $wpdb->posts, [ 'post_name' => $new_slug ], [ 'ID' => $post_id ] );
				// See the attachment branch above: keep wp_old_slug_redirect()
				// working so old URLs 301 instead of 404 after the conversion.
				add_post_meta( $post_id, '_wp_old_slug', $old_slug );
				clean_post_cache( $post_id );
				$updated_posts++;
			}

			/* ---- TERMS ---- */

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$terms = $wpdb->get_results(
				"SELECT t.term_id, t.slug, MIN(tt.taxonomy) AS taxonomy
				 FROM {$wpdb->terms} t
				 LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				 GROUP BY t.term_id, t.slug"
			);

			foreach ( $terms as $term ) {

				$old = urldecode( (string) $term->slug );
				if ( $old === '' ) continue;

				$new = SMTTOOL_Translit_Engine::sanitize( $old );
				if ( $new === '' || $new === $old ) continue;

				$taxonomy = (string) ( $term->taxonomy ?? '' );

				if ( $taxonomy ) {
					$new = wp_unique_term_slug( $new, (object) [
						'term_id'  => (int) $term->term_id,
						'taxonomy' => $taxonomy,
					] );
				}

				self::csv_write_row( $csv_handle, [ 'term', (int) $term->term_id, $old, $new, '', '', '', '' ] );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update( $wpdb->terms, [ 'slug' => $new ], [ 'term_id' => (int) $term->term_id ] );
				clean_term_cache( (int) $term->term_id );
				$updated_terms++;
			}

			// Every row was already appended+flushed before its change was applied;
			// the rollback metadata option was stored before the first change.

		} catch ( Throwable $e ) {

			$msg = ( defined( 'WP_DEBUG' ) && WP_DEBUG )
				? $e->getMessage()
				: __( 'Conversion failed. Please try again.', 'smt-toolkit' );
			wp_send_json_error( [ 'message' => $msg ] );

		} finally {
			if ( is_resource( $csv_handle ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the incremental rollback journal.
				fclose( $csv_handle );
			}
			SMTTOOL_Cache::delete_transient( self::TRANSIENT_RUNNING );
		}

		flush_rewrite_rules( false );

		wp_send_json_success( [
			'message' => sprintf(
				/* translators: 1: posts, 2: terms, 3: media files */
				esc_html__( 'Updated - posts: %1$d, terms: %2$d, media: %3$d', 'smt-toolkit' ),
				$updated_posts,
				$updated_terms,
				$updated_media
			),
			'file_url'     => self::journal_url(),
			'has_rollback' => true,
		] );
	}

	private static function csv_read_row( string $line ): array {
		// csv_write_row doubles quotes. Backslashes in file names are literal.
		return str_getcsv( $line, ',', '"', '' );
	}

	/**
	 * Append one quoted CSV row to the open rollback journal and flush it to
	 * disk immediately — the journal must survive a fatal mid-conversion.
	 *
	 * @param resource $handle Open file handle.
	 * @param array    $row    Row values.
	 */
	private static function csv_write_row( $handle, array $row ): void {
		if ( ! is_resource( $handle ) ) {
			throw new RuntimeException( esc_html__( 'Rollback CSV file is not writable.', 'smt-toolkit' ) );
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Incremental append+flush; WP_Filesystem cannot do this.
		$line = implode( ',', array_map(
			static fn( $v ) => '"' . str_replace( '"', '""', (string) $v ) . '"',
			$row
		) ) . "\n";
		$length = strlen( $line );
		$written = fwrite( $handle, $line );
		if ( $written !== $length || ! fflush( $handle ) ) {
			throw new RuntimeException( esc_html__( 'Could not write rollback CSV file.', 'smt-toolkit' ) );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	}

	/* ------------------------------------------------------------------
	 * ROLLBACK FROM CSV
	 * ------------------------------------------------------------------ */

	public static function rollback_from_csv(): void {

		check_ajax_referer( 'smttool_translit_nonce', 'nonce' );
		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}

		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		@set_time_limit( 300 );

		if ( SMTTOOL_Cache::get_transient( self::TRANSIENT_RUNNING ) ) {
			wp_send_json_error( [ 'message' => esc_html__( 'Process already running.', 'smt-toolkit' ) ] );
			return;
		}

		SMTTOOL_Cache::set_transient( self::TRANSIENT_RUNNING, 1, 10 * MINUTE_IN_SECONDS );

		// Guarantee the lock is released even on wp_send_json_*()/wp_die() exits:
		// PHP `finally` does NOT run after die(), so the finally block below would
		// leave the lock stuck until its TTL on any in-try error path.
		register_shutdown_function( static function () {
			SMTTOOL_Cache::delete_transient( self::TRANSIENT_RUNNING );
		} );

		try {

			$last      = SMTTOOL_Data_Provider::get_option( self::OPT_LAST_FILE, [] );
			$file_path = $last['file_path'] ?? '';

			if ( $file_path === '' ) {
				wp_send_json_error( [ 'message' => esc_html__( 'Rollback file not found.', 'smt-toolkit' ) ] );
				return;
			}

			// Path traversal guard - file must be inside the expected upload subdirectory.
			$file_real = self::journal_path( (array) $last );

			if ( ! $file_real ) {
				wp_send_json_error( [ 'message' => esc_html__( 'Invalid file path.', 'smt-toolkit' ) ] );
				return;
			}

			global $wp_filesystem;

			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			WP_Filesystem();

			if ( ! $wp_filesystem ) {
				wp_send_json_error( [ 'message' => __( 'Could not initialise WP_Filesystem.', 'smt-toolkit' ) ] );
				return;
			}

			if ( ! $wp_filesystem->exists( $file_real ) ) {
				wp_send_json_error( [ 'message' => esc_html__( 'CSV file not found.', 'smt-toolkit' ) ] );
				return;
			}

			$content = $wp_filesystem->get_contents( $file_real );
			if ( $content === false ) {
				wp_send_json_error( [ 'message' => esc_html__( 'Cannot read CSV file.', 'smt-toolkit' ) ] );
				return;
			}

			global $wpdb;

			if ( str_starts_with( $content, self::JOURNAL_PREFIX ) ) $content = substr( $content, strlen( self::JOURNAL_PREFIX ) );
			$content = ltrim( $content, "\xEF\xBB\xBF" );
			$lines   = preg_split( "/\r\n|\n|\r/", trim( $content ) );
			array_shift( $lines ); // remove header row

			$rolled_posts = 0;
			$rolled_terms = 0;
			$rolled_media = 0;

			foreach ( $lines as $line ) {

				if ( trim( $line ) === '' ) continue;

				$row  = self::csv_read_row( $line );
				$type = $row[0] ?? '';
				$id   = absint( $row[1] ?? 0 );

				if ( ! $id ) continue;

				if ( $type === 'post' ) {

					$old_slug = (string) ( $row[2] ?? '' );
					if ( $old_slug !== '' ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$wpdb->update( $wpdb->posts, [ 'post_name' => $old_slug ], [ 'ID' => $id ] );
						// Mirror of the conversion: drop the _wp_old_slug entry we
						// added (the slug is the original again, so the redirect
						// record would be self-referential).
						delete_post_meta( $id, '_wp_old_slug', $old_slug );
						clean_post_cache( $id );
						$rolled_posts++;
					}
					continue;
				}

				if ( $type === 'term' ) {

					$old_slug = (string) ( $row[2] ?? '' );
					if ( $old_slug !== '' ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$wpdb->update( $wpdb->terms, [ 'slug' => $old_slug ], [ 'term_id' => $id ] );
						clean_term_cache( $id );
						$rolled_terms++;
					}
					continue;
				}

				if ( in_array( $type, [ 'media', 'media_copy' ], true ) ) {

					$old_slug = (string) ( $row[2] ?? '' );
					$old_file = (string) ( $row[4] ?? '' );
					$new_file = (string) ( $row[5] ?? '' );
					$old_guid = (string) ( $row[6] ?? '' );

					if ( $old_slug !== '' ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$wpdb->update( $wpdb->posts, [ 'post_name' => $old_slug ], [ 'ID' => $id ] );
						delete_post_meta( $id, '_wp_old_slug', $old_slug );
					}

					if ( $type === 'media_copy' && $old_file && $new_file && $wp_filesystem->exists( $old_file )
						&& wp_normalize_path( (string) get_attached_file( $id ) ) === wp_normalize_path( $new_file ) ) {
						if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
							require_once ABSPATH . 'wp-admin/includes/image.php';
						}
						update_attached_file( $id, $old_file );
						wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $old_file ) );
						$rolled_media++;
					} elseif ( $type === 'media' && $old_file && $new_file && $wp_filesystem->exists( $new_file ) && ! $wp_filesystem->exists( $old_file ) ) {
						if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
							require_once ABSPATH . 'wp-admin/includes/image.php';
						}

						$current_meta = wp_get_attachment_metadata( $id );
						$new_pi       = pathinfo( $new_file );

						if ( ! empty( $current_meta['sizes'] ) ) {
							foreach ( $current_meta['sizes'] as $size_data ) {
								$thumb = $new_pi['dirname'] . '/' . $size_data['file'];
								if ( $wp_filesystem->exists( $thumb ) ) {
									$wp_filesystem->delete( $thumb );
								}
							}
						}

						if ( $wp_filesystem->move( $new_file, $old_file, false ) ) {
							update_attached_file( $id, $old_file );
							wp_update_attachment_metadata(
								$id,
								wp_generate_attachment_metadata( $id, $old_file )
							);
							$rolled_media++;
						}
					}

					if ( $old_guid !== '' ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$wpdb->update( $wpdb->posts, [ 'guid' => $old_guid ], [ 'ID' => $id ] );
					}

					clean_post_cache( $id );
					continue;
				}
			}

			// Delete CSV and clear stored state.
			$wp_filesystem->delete( $file_real );
			SMTTOOL_Data_Provider::delete_option( self::OPT_LAST_FILE );

		} catch ( Throwable $e ) {

			$msg = ( defined( 'WP_DEBUG' ) && WP_DEBUG )
				? $e->getMessage()
				: __( 'Rollback failed. Please try again.', 'smt-toolkit' );
			wp_send_json_error( [ 'message' => $msg ] );

		} finally {
			SMTTOOL_Cache::delete_transient( self::TRANSIENT_RUNNING );
		}

		flush_rewrite_rules( false );

		wp_send_json_success( [
			'message' => sprintf(
				/* translators: 1: posts, 2: terms, 3: media files */
				esc_html__( 'Rollback done - posts: %1$d, terms: %2$d, media: %3$d', 'smt-toolkit' ),
				$rolled_posts,
				$rolled_terms,
				$rolled_media
			),
		] );
	}
}
