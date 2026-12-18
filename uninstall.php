<?php
if (!defined('WP_UNINSTALL_PLUGIN')) exit;

global $wpdb;

// 1. Remove upload directories.
if (!function_exists('WP_Filesystem')) {
    require_once ABSPATH . 'wp-admin/includes/file.php';
}
WP_Filesystem();
global $wp_filesystem;

if ($wp_filesystem) {
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
    $upload = wp_upload_dir();
    $dirs = ['smt-gdi-logs', 'smttool-svg', 'smt-toolkit-translit', 'smt-gdi-tmp', 'smt-feeds'];
    foreach ($dirs as $dir) {
        $path = trailingslashit($upload['basedir']) . $dir . '/';
        if ($wp_filesystem->is_dir($path)) {
            $wp_filesystem->delete($path, true);
        }
    }
    // phpcs:enable
}

// 2. Remove custom WP roles created by the plugin before options cleanup.
// Remove only the plugin-owned role; never delete service users or their credentials.
remove_role( 'smttool_crm_service' );
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$smttool_custom_roles = get_option( 'smttool_rp_custom_roles', [] );
if ( is_array( $smttool_custom_roles ) ) {
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
    foreach ( array_keys( $smttool_custom_roles ) as $smttool_role_slug ) {
        remove_role( $smttool_role_slug );
    }
}

// 3. Remove plugin options and transients by known prefixes.
$smttool_option_patterns = [
	$wpdb->esc_like( 'smttool_' ) . '%',
	$wpdb->esc_like( '_smttool_' ) . '%',
	$wpdb->esc_like( '_transient_smttool_' ) . '%',
	$wpdb->esc_like( '_transient_timeout_smttool_' ) . '%',
	$wpdb->esc_like( '_site_transient_smttool_' ) . '%',
	$wpdb->esc_like( '_site_transient_timeout_smttool_' ) . '%',
];

$smttool_option_where = implode( ' OR ', array_fill( 0, count( $smttool_option_patterns ), 'option_name LIKE %s' ) );

// WHERE clause is composed of fixed `option_name LIKE %s` fragments joined
// with OR; the variable count equals count($smttool_option_patterns) and each
// placeholder is bound via $wpdb->prepare(). PHPCS can't infer this safely.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE {$smttool_option_where}",
		$smttool_option_patterns
	)
);
// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

// 4. Remove plugin cron hooks, including hooks scheduled with arguments.
// Use get_option('cron') instead of private _get_cron_array() to stay on the public WP API.
// The 'version' key stored alongside timestamp entries is not an array, so the is_array()
// guard below skips it automatically.
$smttool_crons = get_option( 'cron', [] );
if ( is_array( $smttool_crons ) ) {
	foreach ( $smttool_crons as $smttool_timestamp => $smttool_hooks ) {
		if ( ! is_array( $smttool_hooks ) ) continue; // skip 'version' key
		foreach ( $smttool_hooks as $smttool_hook => $smttool_events ) {
			if ( str_starts_with( (string) $smttool_hook, 'smttool_' ) ) {
				foreach ( $smttool_events as $smttool_event ) {
					$smttool_args = isset( $smttool_event['args'] ) && is_array( $smttool_event['args'] ) ? $smttool_event['args'] : [];
					wp_unschedule_event( (int) $smttool_timestamp, $smttool_hook, $smttool_args );
				}
			}
		}
	}
}

// 5. Drop all plugin custom tables.
$smttool_table_like = $wpdb->esc_like( $wpdb->prefix . 'smttool_' ) . '%';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$smttool_tables = $wpdb->get_col(
	$wpdb->prepare(
		'SHOW TABLES LIKE %s',
		$smttool_table_like
	)
);

if ( is_array( $smttool_tables ) ) {
	foreach ( $smttool_tables as $smttool_table ) {
		$smttool_table = (string) $smttool_table;
		if ( 0 !== strpos( $smttool_table, $wpdb->prefix . 'smttool_' ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $smttool_table ) ) {
			continue;
		}

		$smttool_table = str_replace( '`', '``', $smttool_table );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table name is validated against the plugin prefix and safe identifier characters above.
		$wpdb->query( "DROP TABLE IF EXISTS `{$smttool_table}`" );
	}
}

// 6. Remove plugin user/post meta by known prefixes.
$smttool_meta_patterns = [
	$wpdb->esc_like( 'smttool_' ) . '%',
	$wpdb->esc_like( '_smttool_' ) . '%',
];

$smttool_meta_where = implode( ' OR ', array_fill( 0, count( $smttool_meta_patterns ), 'meta_key LIKE %s' ) );

// WHERE clause is composed of fixed `meta_key LIKE %s` fragments — same
// shape as the options block above. All placeholders are prepared.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->usermeta} WHERE {$smttool_meta_where}",
		$smttool_meta_patterns
	)
);

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->postmeta} WHERE {$smttool_meta_where}",
		$smttool_meta_patterns
	)
);

// Comment meta too — the Rewards module stores per-comment review-bonus
// markers (smttool_rwd_review_*) in wp_commentmeta.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->commentmeta} WHERE {$smttool_meta_where}",
		$smttool_meta_patterns
	)
);
// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
