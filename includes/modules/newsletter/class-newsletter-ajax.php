<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/trait-newsletter-queue.php';

class SMTTOOL_Newsletter_Ajax {
    use SMTTOOL_Newsletter_Queue;

	private const QUEUE_PREFIX = 'smttool_nl_queue_';
	private const QUEUE_TTL    = 3 * DAY_IN_SECONDS;
	private const CRON_HOOK    = 'smttool_newsletter_send_queue';

	public static function init(): void {
		add_action( 'wp_ajax_smttool_newsletter_save_settings',    [ __CLASS__, 'save_settings' ] );
		add_action( 'wp_ajax_smttool_newsletter_search_users',     [ __CLASS__, 'search_users' ] );
		add_action( 'wp_ajax_smttool_newsletter_search_products',  [ __CLASS__, 'search_products' ] );
		add_action( 'wp_ajax_smttool_newsletter_search_categories',[ __CLASS__, 'search_categories' ] );
		add_action( 'wp_ajax_smttool_newsletter_send',             [ __CLASS__, 'send' ] );
		add_action( self::CRON_HOOK,                               [ __CLASS__, 'process_send_queue' ] );
	}

	private static function query_length( string $query ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $query ) : strlen( $query );
	}

	/* ------------------------------------------------------------------
	 * Save settings
	 * ------------------------------------------------------------------ */

	public static function save_settings(): void {

		self::check_permissions();

		$stored = SMTTOOL_Data_Provider::get_newsletter();

		$stored['logo_url']     = esc_url_raw( wp_unslash( $_POST['logo_url']     ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stored['from_name']    = sanitize_text_field( wp_unslash( $_POST['from_name']    ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stored['from_address'] = sanitize_email( wp_unslash( $_POST['from_address'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stored['footer']       = wp_kses_post( wp_unslash( $_POST['footer'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$rate_limit             = absint( $_POST['rate_limit'] ?? 50 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$stored['rate_limit']   = max( 1, min( 10000, $rate_limit ) );

		SMTTOOL_Data_Provider::update_newsletter( $stored );
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------
	 * User search (for individual recipients)
	 * ------------------------------------------------------------------ */

	public static function search_users(): void {

		self::check_permissions();

		$q = sanitize_text_field( wp_unslash( $_POST['q'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( self::query_length( $q ) < 2 ) {
			wp_send_json_success( [] );
			return;
		}

		$users = get_users( [
			'search'         => '*' . $q . '*',
			'search_columns' => [ 'user_login', 'user_email', 'display_name' ],
			'number'         => 20,
			'fields'         => [ 'ID', 'display_name', 'user_email' ],
		] );

		$results = array_map( static function ( $u ) {
			return [
				'id'    => $u->ID,
				'label' => $u->display_name . ' <' . $u->user_email . '>',
			];
		}, $users );

		wp_send_json_success( $results );
	}

	/* ------------------------------------------------------------------
	 * Product search + block HTML
	 * ------------------------------------------------------------------ */

	public static function search_products(): void {

		self::check_permissions();

		if ( ! function_exists( 'wc_get_product' ) ) {
			wp_send_json_error( [ 'message' => __( 'WooCommerce not active.', 'smt-toolkit' ) ] );
			return;
		}

		$q = sanitize_text_field( wp_unslash( $_POST['q'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( self::query_length( $q ) < 2 ) {
			wp_send_json_success( [] );
			return;
		}

		// WP_Query, not wc_get_products(): WC_Product_Query silently DROPS an
		// `s` argument (not a supported query var), which made this "search"
		// return the 10 newest products regardless of the typed query.
		$found = new \WP_Query( [
			'post_type'           => 'product',
			'post_status'         => 'publish',
			's'                   => $q,
			'posts_per_page'      => 10,
			'fields'              => 'ids',
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
		] );

		$results = [];
		foreach ( array_filter( array_map( 'wc_get_product', $found->posts ) ) as $product ) {
			$image_id   = $product->get_image_id();
			$image_url  = $image_id ? wp_get_attachment_image_url( $image_id, 'medium' ) : wc_placeholder_img_src( 'medium' );
			$price      = wp_strip_all_tags( $product->get_price_html() );
			$permalink  = get_permalink( $product->get_id() );
			$short_desc = wp_trim_words( wp_strip_all_tags( $product->get_short_description() ), 20 );

			$results[] = [
				'id'         => $product->get_id(),
				'title'      => $product->get_name(),
				'url'        => $permalink,
				'image'      => $image_url,
				'price'      => $price,
				'short_desc' => $short_desc,
				'block'      => self::build_product_block( $product, $permalink, $image_url, $price, $short_desc ),
			];
		}

		wp_send_json_success( $results );
	}

	/* ------------------------------------------------------------------
	 * Category search + block HTML
	 * ------------------------------------------------------------------ */

	public static function search_categories(): void {

		self::check_permissions();

		$q = sanitize_text_field( wp_unslash( $_POST['q'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( self::query_length( $q ) < 2 ) {
			wp_send_json_success( [] );
			return;
		}

		$terms = get_terms( [
			'taxonomy'   => 'product_cat',
			'search'     => $q,
			'number'     => 10,
			'hide_empty' => false,
		] );

		if ( is_wp_error( $terms ) ) {
			wp_send_json_error();
		}

		$results = [];
		foreach ( $terms as $term ) {
			$thumbnail_id = get_term_meta( $term->term_id, 'thumbnail_id', true );
			$image_url    = $thumbnail_id ? wp_get_attachment_image_url( (int) $thumbnail_id, 'medium' ) : '';
			$term_url     = get_term_link( $term );

			$results[] = [
				'id'    => $term->term_id,
				'title' => $term->name,
				'url'   => $term_url,
				'image' => $image_url,
				'count' => $term->count,
				'block' => self::build_category_block( $term, $term_url, $image_url ),
			];
		}

		wp_send_json_success( $results );
	}

	/* ------------------------------------------------------------------
	 * Send newsletter
	 * ------------------------------------------------------------------ */

	public static function send(): void {

		self::check_permissions();

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$subject = sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// Email bodies need <style>, <link>, <meta>, <head>, <html>, <body>
		// for cross-client compatibility (Outlook, Gmail dark mode). The
		// default `wp_kses_post` allowlist strips those, so we extend it with
		// an email-safe set. Only admins with SMTTOOL_CAPABILITY can hit this
		// endpoint (enforced upstream by check_permissions()).
		$body = self::sanitize_email_html( wp_unslash( $_POST['body'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing

		$raw_config = isset( $_POST['recipients'] ) ? wp_unslash( $_POST['recipients'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing
		$config     = json_decode( $raw_config, true );

		require_once __DIR__ . '/class-newsletter-mailer.php';

		$settings   = SMTTOOL_Data_Provider::get_newsletter();
		$rate_limit = max( 1, absint( $settings['rate_limit'] ?? 50 ) );
		$offset     = absint( $_POST['offset'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$queue_id   = sanitize_text_field( wp_unslash( $_POST['queue_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$queue      = [];

		if ( '' !== $queue_id ) {
			$queue = self::get_send_queue( $queue_id );
			if ( empty( $queue['config'] ) ) {
				wp_send_json_error( [ 'message' => __( 'The send queue expired. Please restart the newsletter.', 'smt-toolkit' ) ] );
				return;
			}

			// A resumed batch always sends the content stored in the queue at
			// creation time — never the POSTed values. Otherwise editing the
			// draft mid-send would split one newsletter into two versions.
			$subject  = (string) $queue['subject'];
			$body     = (string) $queue['body'];
			$settings = ! empty( $queue['settings'] ) && is_array( $queue['settings'] ) ? $queue['settings'] : $settings;
		} else {
			if ( ! $subject || ! $body ) {
				wp_send_json_error( [ 'message' => __( 'Subject and body are required.', 'smt-toolkit' ) ] );
				return;
			}

			if ( ! is_array( $config ) ) {
				wp_send_json_error( [ 'message' => __( 'Invalid recipients.', 'smt-toolkit' ) ] );
				return;
			}

			if ( 0 !== $offset ) {
				wp_send_json_error( [ 'message' => __( 'The send queue expired. Please restart the newsletter.', 'smt-toolkit' ) ] );
				return;
			}

			$total = SMTTOOL_Newsletter_Mailer::count_recipients_estimate( $config );

			if ( 0 === $total ) {
				wp_send_json_error( [ 'message' => __( 'No recipients found.', 'smt-toolkit' ) ] );
				return;
			}

			$queue = self::create_send_queue( $config, $total, $subject, $body, $settings );
		}

		$queue_id = $queue['id'];
		$total    = absint( $queue['total'] ?? 0 );

		$result = self::run_queue( $queue_id, false );
		if ( is_wp_error( $result ) ) { wp_send_json_error( [ 'message' => $result->get_error_message() ], 409 ); return; }
		$sent = $result['sent']; $failed = $result['failed']; $processed = $result['processed']; $done = $result['done'];
		$queued = max( 0, $total - $processed );

		wp_send_json_success( [
			'queue_id'   => $queue_id,
			'warning' => ! empty( $result['unknown'] ) ? __( 'Some deliveries have an unknown outcome after an interrupted worker. Check your mail log before resending.', 'smt-toolkit' ) : '',
			'sent'      => $sent,
			'failed'    => $failed,
			'queued'    => $queued,
			'processed' => $processed,
			'total'     => $total,
			'done'      => $done,
		] );
	}

    // process_send_queue() is provided by SMTTOOL_Newsletter_Queue.

    // run_queue() is provided by SMTTOOL_Newsletter_Queue.

    // process_send_queue_batch() is provided by SMTTOOL_Newsletter_Queue.

    // create_send_queue() is provided by SMTTOOL_Newsletter_Queue.

    // get_send_queue() is provided by SMTTOOL_Newsletter_Queue.

    // store_send_queue() is provided by SMTTOOL_Newsletter_Queue.

    // next_send_batch() is provided by SMTTOOL_Newsletter_Queue.

    // delete_send_queue() is provided by SMTTOOL_Newsletter_Queue.

    // schedule_send_queue() is provided by SMTTOOL_Newsletter_Queue.

	/* ------------------------------------------------------------------
	 * HTML block builders (email-safe table layout)
	 * ------------------------------------------------------------------ */

	private static function build_product_block(
		\WC_Product $product,
		string $permalink,
		string $image_url,
		string $price,
		string $short_desc
	): string {

		$url   = esc_url( $permalink );
		$title = esc_html( $product->get_name() );
		$image = esc_url( $image_url );

		// Use explicit width+height attributes - CSS-only sizing is ignored by Outlook.
		$image_html = $image
			? '<a href="' . $url . '"><img src="' . $image . '" width="120" height="120" border="0" alt="' . $title . '" style="display:block;border-radius:6px"></a>'
			: '';

		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #e5e5e5;border-radius:8px;margin:16px 0">
<tr>
<td width="136" style="padding:16px;vertical-align:top">' . $image_html . '</td>
<td style="padding:16px;vertical-align:top">
<p style="margin:0 0 6px 0;font-size:16px;font-weight:600;line-height:1.3"><a href="' . $url . '" style="color:#333333;text-decoration:none">' . $title . '</a></p>
<p style="margin:0 0 10px 0;color:#666666;font-size:13px;line-height:1.5">' . esc_html( $short_desc ) . '</p>
<p style="margin:0 0 12px 0;font-size:15px;font-weight:700;color:#5e5df0">' . esc_html( $price ) . '</p>
<a href="' . $url . '" style="background-color:#5e5df0;color:#ffffff;padding:8px 18px;border-radius:6px;text-decoration:none;font-size:13px;font-weight:600;display:inline-block">' . esc_html__( 'View product', 'smt-toolkit' ) . '</a>
</td>
</tr>
</table>';
	}

	private static function build_category_block( \WP_Term $term, string $term_url, string $image_url ): string {

		$url   = esc_url( $term_url );
		$name  = esc_html( $term->name );
		$count = (int) $term->count;
		$image = esc_url( $image_url );

		// Explicit width+height attributes, no object-fit (not supported in email clients).
		$image_html = $image
			? '<a href="' . $url . '"><img src="' . $image . '" width="120" height="120" border="0" alt="' . $name . '" style="display:block;border-radius:6px"></a>'
			: '';

		/* translators: %d: number of products in the category */
		$count_label = sprintf( esc_html__( '%d products', 'smt-toolkit' ), $count );

		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #e5e5e5;border-radius:8px;margin:16px 0">
<tr>
<td width="136" style="padding:16px;vertical-align:top">' . $image_html . '</td>
<td style="padding:16px;vertical-align:top">
<p style="margin:0 0 6px 0;font-size:16px;font-weight:600;line-height:1.3"><a href="' . $url . '" style="color:#333333;text-decoration:none">' . $name . '</a></p>
<p style="margin:0 0 12px 0;color:#666666;font-size:13px">' . $count_label . '</p>
<a href="' . $url . '" style="background-color:#5e5df0;color:#ffffff;padding:8px 18px;border-radius:6px;text-decoration:none;font-size:13px;font-weight:600;display:inline-block">' . esc_html__( 'Browse category', 'smt-toolkit' ) . '</a>
</td>
</tr>
</table>';
	}

	/* ------------------------------------------------------------------
	 * Auth helper
	 * ------------------------------------------------------------------ */

	private static function check_permissions(): void {
		check_ajax_referer( 'smttool_newsletter_nonce', 'nonce' );
		if ( ! current_user_can( SMTTOOL_CAPABILITY ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'smt-toolkit' ) ] );
			return;
		}
	}

	/**
	 * Sanitize HTML for email bodies — extends wp_kses_allowed_html('post')
	 * with the tags email clients actually need: <html>, <head>, <body>,
	 * <style>, <link rel="stylesheet">, <meta>, plus `style` attributes on
	 * any allowed element. Only admins can reach this code path.
	 */
	private static function sanitize_email_html( string $html ): string {
		$allowed = wp_kses_allowed_html( 'post' );

		// Allow `style` attribute on every already-allowed element.
		foreach ( $allowed as $tag => $attrs ) {
			if ( is_array( $attrs ) ) {
				$allowed[ $tag ]['style'] = true;
			}
		}

		// Add email-shell + table-layout tags.
		$allowed['html']   = [ 'lang' => true, 'xmlns' => true ];
		$allowed['head']   = [];
		$allowed['body']   = [ 'style' => true, 'bgcolor' => true ];
		$allowed['meta']   = [
			'name' => true, 'content' => true, 'http-equiv' => true, 'charset' => true,
		];
		$allowed['style']  = [ 'type' => true, 'media' => true ];
		$allowed['link']   = [
			'rel' => true, 'href' => true, 'type' => true, 'media' => true,
		];
		$allowed['title']  = [];
		$allowed['center'] = [ 'style' => true ];

		return wp_kses( $html, $allowed );
	}
}
