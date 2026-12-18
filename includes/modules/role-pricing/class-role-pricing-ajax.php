<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SMTTOOL_Role_Pricing_Ajax {

	public static function init(): void {
		add_action( 'wp_ajax_smttool_rp_save_role',          [ __CLASS__, 'save_role' ] );
		add_action( 'wp_ajax_smttool_rp_delete_role',        [ __CLASS__, 'delete_role' ] );
		add_action( 'wp_ajax_smttool_rp_get_roles',          [ __CLASS__, 'get_roles' ] );
		add_action( 'wp_ajax_smttool_rp_create_wp_role',     [ __CLASS__, 'create_wp_role' ] );
		add_action( 'wp_ajax_smttool_rp_remove_wp_role',     [ __CLASS__, 'remove_wp_role' ] );
	}

	/* ---------------------------------------------------------------
	 * SAVE ROLE
	 * ------------------------------------------------------------- */

	public static function save_role(): void {

		check_ajax_referer( 'smttool_rp_nonce', 'nonce' );

		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$editing_key = sanitize_key( $_POST['editing_key'] ?? '' );
		$wp_role     = sanitize_key( $_POST['wp_role'] ?? '' );
		$label       = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
		$price_type  = in_array( $_POST['price_type'] ?? '', [ 'percent', 'fixed' ], true )
			? sanitize_key( $_POST['price_type'] )
			: 'fixed';
		$percent     = min( 99, max( 0.01, (float) sanitize_text_field( wp_unslash( $_POST['percent_value'] ?? '0' ) ) ) );
		$priority    = in_array( $_POST['priority'] ?? '', [ 'role', 'lowest' ], true )
			? sanitize_key( $_POST['priority'] )
			: 'role';
		$enabled           = ! empty( $_POST['enabled'] );
		$disable_coupons   = ! empty( $_POST['disable_coupons'] );
		// phpcs:enable

		if ( ! $wp_role ) {
			wp_send_json_error( [ 'message' => __( 'WordPress role is required.', 'smt-toolkit' ) ] );
			return;
		}

		if ( ! get_role( $wp_role ) ) {
			wp_send_json_error( [ 'message' => __( 'Selected WordPress role does not exist.', 'smt-toolkit' ) ] );
			return;
		}

		if ( ! $label ) {
			$label = $wp_role;
		}

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();

		// Key: keep existing key when editing; use wp_role as key when creating new
		$save_key = $editing_key ?: $wp_role;

		$configs[ $save_key ] = [
			'label'             => $label,
			'wp_role'           => $wp_role,
			'price_type'        => $price_type,
			'percent_value'     => $percent,
			'priority'          => $priority,
			'enabled'           => $enabled,
			'disable_coupons'   => $disable_coupons,
		];

		SMTTOOL_Role_Pricing_Engine::save_roles_config( $configs );

		wp_send_json_success( [
			'key'     => $save_key,
			'configs' => $configs,
		] );
	}

	/* ---------------------------------------------------------------
	 * DELETE ROLE
	 * ------------------------------------------------------------- */

	public static function delete_role(): void {

		check_ajax_referer( 'smttool_rp_nonce', 'nonce' );

		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}

		$key = sanitize_key( $_POST['key'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $key ) {
			wp_send_json_error( [ 'message' => __( 'Invalid key.', 'smt-toolkit' ) ] );
			return;
		}

		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();
		unset( $configs[ $key ] );
		SMTTOOL_Role_Pricing_Engine::save_roles_config( $configs );

		// Clean up all postmeta for this role key
		SMTTOOL_Role_Pricing_Engine::delete_all_prices_for_role( $key );

		wp_send_json_success( [ 'configs' => $configs ] );
	}

	/* ---------------------------------------------------------------
	 * GET ALL ROLES (for JS refresh)
	 * ------------------------------------------------------------- */

	public static function get_roles(): void {

		check_ajax_referer( 'smttool_rp_nonce', 'nonce' );

		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}

		wp_send_json_success( [
			'configs' => SMTTOOL_Role_Pricing_Engine::get_roles_config(),
		] );
	}

	/* ---------------------------------------------------------------
	 * CREATE WP ROLE
	 * ------------------------------------------------------------- */

	public static function create_wp_role(): void {

		check_ajax_referer( 'smttool_rp_nonce', 'nonce' );

		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$name = sanitize_text_field( wp_unslash( $_POST['role_name'] ?? '' ) );
		$slug = sanitize_key( $_POST['role_slug'] ?? '' );
		// phpcs:enable

		if ( ! $name || ! $slug ) {
			wp_send_json_error( [ 'message' => __( 'Name and slug are required.', 'smt-toolkit' ) ] );
			return;
		}

		// Check slug is not already taken
		if ( get_role( $slug ) ) {
			wp_send_json_error( [ 'message' => __( 'A role with this slug already exists.', 'smt-toolkit' ) ] );
			return;
		}

		// Inherit capabilities from 'customer'
		$customer_role = get_role( 'customer' );
		$capabilities  = $customer_role ? $customer_role->capabilities : [ 'read' => true ];

		$result = add_role( $slug, $name, $capabilities );

		if ( ! $result ) {
			wp_send_json_error( [ 'message' => __( 'Could not create role. Slug may already be in use.', 'smt-toolkit' ) ] );
			return;
		}

		// Track in our option so we can list & remove it
		$custom_roles          = SMTTOOL_Data_Provider::get_rp_custom_roles();
		$custom_roles[ $slug ] = $name;
		SMTTOOL_Data_Provider::update_rp_custom_roles( $custom_roles );

		wp_send_json_success( [
			'slug'         => $slug,
			'name'         => $name,
			'custom_roles' => $custom_roles,
		] );
	}

	/* ---------------------------------------------------------------
	 * REMOVE WP ROLE
	 * ------------------------------------------------------------- */

	public static function remove_wp_role(): void {

		check_ajax_referer( 'smttool_rp_nonce', 'nonce' );

		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}

		$slug = sanitize_key( $_POST['slug'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( ! $slug ) {
			wp_send_json_error( [ 'message' => __( 'Invalid slug.', 'smt-toolkit' ) ] );
			return;
		}

		// Only allow removing roles we created
		$custom_roles = SMTTOOL_Data_Provider::get_rp_custom_roles();

		if ( ! isset( $custom_roles[ $slug ] ) ) {
			wp_send_json_error( [ 'message' => __( 'You can only remove roles created by this plugin.', 'smt-toolkit' ) ] );
			return;
		}

		remove_role( $slug );

		unset( $custom_roles[ $slug ] );
		SMTTOOL_Data_Provider::update_rp_custom_roles( $custom_roles );

		// Also remove from role-pricing configs if present + clean up postmeta
		$configs = SMTTOOL_Role_Pricing_Engine::get_roles_config();
		$removed_keys = [];

		foreach ( $configs as $config_key => $config ) {
			$config_role = sanitize_key( $config['wp_role'] ?? $config_key );

			if ( $config_key !== $slug && $config_role !== $slug ) {
				continue;
			}

			$removed_keys[] = $config_key;
			unset( $configs[ $config_key ] );
		}

		if ( ! empty( $removed_keys ) ) {
			SMTTOOL_Role_Pricing_Engine::save_roles_config( $configs );
		}

		// Always clean up postmeta regardless of whether config existed.
		$removed_keys[] = $slug;
		$removed_keys   = array_unique( array_filter( array_map( 'sanitize_key', $removed_keys ) ) );

		foreach ( $removed_keys as $role_key ) {
			SMTTOOL_Role_Pricing_Engine::delete_all_prices_for_role( $role_key );
		}

		wp_send_json_success( [
			'slug'         => $slug,
			'custom_roles' => $custom_roles,
			'configs'      => SMTTOOL_Role_Pricing_Engine::get_roles_config(),
		] );
	}

}
