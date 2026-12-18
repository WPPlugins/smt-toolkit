<?php
if ( ! defined( 'ABSPATH' ) ) exit;

trait SMTTOOL_GDI_CSV {
	private static function tmp_dir(): string {
		return trailingslashit( wp_upload_dir()['basedir'] ) . 'smt-gdi-tmp/';
	}

	private static function tmp_file( string $profile_id ): string {
		return self::tmp_dir() . 'csv_' . sanitize_key( $profile_id ) . '.json';
	}

	private static function csv_body_file( string $profile_id ): string {
		return self::tmp_dir() . 'csv_' . sanitize_key( $profile_id ) . '.csv';
	}

	private static function csv_meta_file( string $profile_id ): string {
		return self::tmp_dir() . 'csv_' . sanitize_key( $profile_id ) . '.meta.json';
	}

	private static function ensure_tmp_dir(): void {
		$dir = self::tmp_dir();
		if ( ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				self::report_io_failure( 'Failed to create temp directory: ' . $dir );
				return;
			}
			self::write_file( $dir . '.htaccess', "Deny from all\n" );
			self::write_file( $dir . 'index.php', "<?php\n// Silence is golden.\n" );
		}
	}

	public static function clear_csv_cache( string $profile_id ): void {
		delete_option( 'smttool_gdi_cursor_' . sanitize_key( $profile_id ) );
		foreach ( [ self::tmp_file( $profile_id ), self::csv_body_file( $profile_id ), self::csv_meta_file( $profile_id ) ] as $file ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	private static function write_file( string $path, string $contents, int $flags = 0 ): bool {
		$result = @file_put_contents( $path, $contents, $flags );
		if ( false === $result ) {
			self::report_io_failure( 'Failed to write file: ' . $path );
			return false;
		}

		return true;
	}

	private static function report_io_failure( string $message ): void {
		if ( ! self::$log_write_failed ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Last-resort fallback when the plugin log file cannot be written.
			error_log( 'SMT Toolkit GDI: ' . $message );
		}
	}

	private static function remove_utf8_bom_from_file( string $file ): void {
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming edit avoids loading large CSV files into memory.
		$handle = @fopen( $file, 'c+b' );
		if ( ! $handle ) {
			self::report_io_failure( 'Failed to open CSV cache file: ' . $file );
			return;
		}

		$bom = fread( $handle, 3 );
		if ( $bom === "\xEF\xBB\xBF" ) {
			$rest = stream_get_contents( $handle );
			ftruncate( $handle, 0 );
			rewind( $handle );
			fwrite( $handle, $rest );
		}

		fclose( $handle );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	}

	private static function prepare_csv_stream_cache( string $profile_id, array $p ): array {
		$csv_url = self::get_csv_url( $p );
		if ( ! $csv_url ) {
			return [ 'total' => 0, 'hash' => null ];
		}

		self::ensure_tmp_dir();

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$tmp = download_url( $csv_url, 20 );
		if ( is_wp_error( $tmp ) ) {
			self::log( 'ERROR: CSV download error: ' . $tmp->get_error_message() );
			return [ 'total' => 0, 'hash' => null ];
		}

		$cache_file = self::csv_body_file( $profile_id );
		if ( file_exists( $cache_file ) ) {
			wp_delete_file( $cache_file );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Moving the temp file returned by download_url(); fallback copies and deletes if rename fails.
		if ( ! @rename( $tmp, $cache_file ) ) {
			if ( ! @copy( $tmp, $cache_file ) ) {
				self::report_io_failure( 'Failed to move CSV cache file: ' . $cache_file );
				wp_delete_file( $tmp );
				return [ 'total' => 0, 'hash' => null ];
			}
			wp_delete_file( $tmp );
		}

		if ( defined( 'FS_CHMOD_FILE' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Local cache file permission normalization after download_url().
			@chmod( $cache_file, FS_CHMOD_FILE );
		}

		self::remove_utf8_bom_from_file( $cache_file );

		$hash = hash_file( 'md5', $cache_file ) ?: null;
		if ( null === $hash || filesize( $cache_file ) === 0 ) {
			self::clear_csv_cache( $profile_id );
			return [ 'total' => 0, 'hash' => $hash ];
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Appending one newline to stream cache without loading the CSV into memory.
		$append = @fopen( $cache_file, 'ab' );
		if ( $append ) {
			fwrite( $append, "\n" );
			fclose( $append );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$total = self::count_csv_cache_rows( $profile_id, $p['csv_delimiter'] ?? ',' );
		if ( ! self::write_file( self::csv_meta_file( $profile_id ), wp_json_encode( [ 'hash' => $hash, 'total' => $total ] ), LOCK_EX ) ) {
			self::clear_csv_cache( $profile_id );
			return [ 'total' => 0, 'hash' => $hash ];
		}

		return [ 'total' => $total, 'hash' => $hash ];
	}

	private static function get_csv_stream_meta( string $profile_id ): array {
		$file = self::csv_meta_file( $profile_id );
		if ( ! file_exists( $file ) ) {
			return [ 'total' => 0, 'hash' => null ];
		}

		$data = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $data ) ) {
			return [ 'total' => 0, 'hash' => null ];
		}

		return [
			'total' => absint( $data['total'] ?? 0 ),
			'hash'  => isset( $data['hash'] ) ? (string) $data['hash'] : null,
		];
	}

	/** Keep CRLF byte offsets stable on Windows and read quoted newlines as part of a record. */
	private static function open_csv_cache( string $profile_id ) {
		$file = self::csv_body_file( $profile_id );
		if ( ! is_file( $file ) ) return false;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming and seeking by byte offset require a local handle.
		$csv = fopen( $file, 'rb' );
		if ( ! $csv ) throw new RuntimeException( 'Cannot open the CSV cache.' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Inspect just the BOM on the seekable stream before parsing a quoted header.
		if ( "\xEF\xBB\xBF" !== fread( $csv, 3 ) ) rewind( $csv );
		return $csv;
	}

	private static function next_csv_record( $csv, string $delimiter ): ?array {
		// Retain the historical backslash escape used by imports and existing cursor positions.
		while ( false !== ( $row = fgetcsv( $csv, 0, $delimiter, '"', chr( 92 ) ) ) ) {
			if ( [ null ] !== $row ) return $row;
		}
		if ( ! feof( $csv ) ) throw new RuntimeException( 'Cannot read the CSV cache.' );
		return null;
	}

	private static function count_csv_cache_rows( string $profile_id, string $delimiter ): int {
		$csv = self::open_csv_cache( $profile_id );
		if ( ! $csv ) return 0;
		try {
			$total = 0;
			self::next_csv_record( $csv, $delimiter ); // Header.
			while ( null !== self::next_csv_record( $csv, $delimiter ) ) ++$total;
			return $total;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the local CSV stream.
			fclose( $csv );
		}
	}

	private static function read_csv_cache_rows( string $profile_id, string $delimiter, int $offset, int $limit ): array {
		$csv = self::open_csv_cache( $profile_id );
		if ( ! $csv ) return [];
		try {
			$key = 'smttool_gdi_cursor_' . sanitize_key( $profile_id );
			$hash = self::get_csv_stream_meta( $profile_id )['hash'];
			$cursor = get_option( $key, [] );
			$header = [];
			$rows = [];
			$index = 0;
			if ( $offset > 0 && ( $cursor['offset'] ?? -1 ) === $offset && ( $cursor['hash'] ?? null ) === $hash
				&& ( $cursor['delimiter'] ?? '' ) === $delimiter && ! empty( $cursor['header'] )
				&& isset( $cursor['position'] ) && 0 === fseek( $csv, (int) $cursor['position'] ) ) {
				$header = $cursor['header'];
				$index = $offset;
			}
			if ( ! $header ) {
				$row = self::next_csv_record( $csv, $delimiter );
				if ( null === $row ) return [];
				$header = array_map( static fn( $h ) => strtolower( trim( trim( (string) preg_replace( '/^\\xEF\\xBB\\xBF/', '', (string) $h ) ), "\\\"'" ) ), $row );
			}
			while ( $index < $offset + $limit && null !== ( $row = self::next_csv_record( $csv, $delimiter ) ) ) {
				$current = $index++;
				if ( $current < $offset || count( $row ) !== count( $header ) ) continue;
				$rows[] = array_combine( $header, $row );
			}
			$position = ftell( $csv );
			if ( false !== $position ) {
				update_option( $key, [ 'offset' => $index, 'position' => $position, 'header' => $header, 'hash' => $hash, 'delimiter' => $delimiter ], false );
			}
			return $rows;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the local CSV stream.
			fclose( $csv );
		}
	}
}
