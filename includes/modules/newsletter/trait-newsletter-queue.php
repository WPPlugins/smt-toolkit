<?php
if ( ! defined( 'ABSPATH' ) ) exit;

trait SMTTOOL_Newsletter_Queue {
	public static function process_send_queue( string $queue_id ): void {
		require_once __DIR__ . '/class-newsletter-mailer.php';
		$result = self::run_queue( $queue_id, true );
		if ( is_wp_error( $result ) ) self::schedule_send_queue( $queue_id );
	}

	private static function run_queue( string $queue_id, bool $cron ) {
		// Module-wide lock also serializes independent campaigns sharing one quota.
		$lock = SMTTOOL_Concurrency::acquire( 'newsletter-worker', 900 );
		if ( ! $lock ) return new WP_Error( 'busy', __( 'This newsletter queue is already being processed. Please wait a moment.', 'smt-toolkit' ) );
		try {
			$queue = self::get_send_queue( $queue_id, $cron );
			if ( ! $queue ) return [ 'sent' => 0, 'failed' => 0, 'processed' => 0, 'done' => true ];
			$settings = SMTTOOL_Data_Provider::get_newsletter();
			$limit = max( 1, (int) ( $settings['rate_limit'] ?? 50 ) );
			$result = self::process_send_queue_batch( $queue, $limit, $queue['subject'], $queue['body'], $queue['settings'] );
			self::store_send_queue( $queue );
			if ( ! $result['done'] ) self::schedule_send_queue( $queue_id );
			// Keep completed progress until TTL: a lost AJAX response can safely be retried.
			return $result;
		} finally {
			SMTTOOL_Concurrency::release( $lock );
		}
	}

	private static function process_send_queue_batch( array &$queue, int $rate_limit, string $subject, string $body, array $settings ): array {
		$sent = 0; $failed = 0; $started = microtime( true );
		if ( ! empty( $queue['inflight'] ) ) {
			// SMTP acceptance may have occurred before the worker died; never blindly resend.
			$queue['unknown'] = (int) ( $queue['unknown'] ?? 0 ) + 1;
			$queue['inflight'] = 0;
			self::store_send_queue( $queue );
		}
		while ( ! $queue['done'] && $sent + $failed < 50 && microtime( true ) - $started < 30 ) {
			if ( ! SMTTOOL_Mailer::can_send( 'newsletter', $rate_limit ) ) break;
			$batch = self::next_send_batch( $queue, 1 );
			if ( ! $batch ) break;
			$user_id = $batch[0];
			$queue['inflight'] = $user_id;
			$queue['processed'] = (int) $queue['processed'] + 1;
			// Persist the claim BEFORE sending, and completion after each recipient.
			self::store_send_queue( $queue );
			$ok = SMTTOOL_Newsletter_Mailer::send_to_user( $user_id, $subject, $body, $settings );
			$ok ? $sent++ : $failed++;
			$queue[$ok ? 'sent' : 'failed']++;
			$queue['inflight'] = 0;
			self::store_send_queue( $queue );
		}
		return [ 'sent' => $sent, 'failed' => $failed, 'processed' => (int) $queue['processed'], 'done' => ! empty( $queue['done'] ), 'unknown' => (int) ( $queue['unknown'] ?? 0 ) ];
	}

	private static function create_send_queue( array $config, int $total, string $subject, string $body, array $settings ): array {
		$queue_id = wp_generate_uuid4();
		$queue    = [
			'id'         => $queue_id,
			'created_by' => get_current_user_id(),
			'config'     => $config,
			'subject'    => $subject,
			'body'       => $body,
			'settings'   => $settings,
			'page'       => 1,
			'processed'  => 0,
			'sent'       => 0,
			'failed'     => 0,
			'total'      => max( 0, $total ),
			'done'       => false,
			'sent_user_ids' => [],
			'cursor' => 0, 'pending_ids' => [], 'source_done' => false, 'inflight' => 0, 'unknown' => 0,
		];

		self::store_send_queue( $queue );

		return $queue;
	}

	private static function get_send_queue( string $queue_id, bool $cron_context = false ): array {
		$queue_id = sanitize_text_field( $queue_id );
		if ( '' === $queue_id ) {
			return [];
		}

		$data = SMTTOOL_Cache::get_transient( self::QUEUE_PREFIX . $queue_id );
		if ( ! is_array( $data ) ) {
			return [];
		}

		// Default-deny: if created_by is missing or zero (legacy queues), only
		// allow admins to resume — otherwise a regular shop_manager could pick
		// up someone else's queue.
		$created_by = absint( $data['created_by'] ?? 0 );
		if ( ! $cron_context && (int) $created_by !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
			return [];
		}

		if ( empty( $data['config'] ) || ! is_array( $data['config'] ) ) {
			return [];
		}

		return [
			'id'         => $queue_id,
			'cursor' => absint( $data['cursor'] ?? 0 ),
			'pending_ids' => array_map( 'absint', (array) ( $data['pending_ids'] ?? [] ) ),
			'source_done' => ! empty( $data['source_done'] ),
			'inflight' => absint( $data['inflight'] ?? 0 ), 'unknown' => absint( $data['unknown'] ?? 0 ),
			'created_by' => $created_by,
			'config'    => $data['config'],
			'subject'   => (string) ( $data['subject'] ?? '' ),
			'body'      => (string) ( $data['body'] ?? '' ),
			'settings'  => is_array( $data['settings'] ?? null ) ? $data['settings'] : [],
			'page'      => max( 1, absint( $data['page'] ?? 1 ) ),
			'processed' => absint( $data['processed'] ?? 0 ),
			'sent'      => absint( $data['sent'] ?? 0 ),
			'failed'    => absint( $data['failed'] ?? 0 ),
			'total'     => absint( $data['total'] ?? 0 ),
			'done'      => ! empty( $data['done'] ),
			'sent_user_ids' => isset( $data['sent_user_ids'] ) && is_array( $data['sent_user_ids'] )
				? array_values( array_filter( array_map( 'absint', $data['sent_user_ids'] ) ) )
				: [],
		];
	}

	private static function store_send_queue( array $queue ): void {
		$queue_id = sanitize_text_field( $queue['id'] ?? '' );
		if ( '' === $queue_id ) {
			return;
		}

		$payload =
			[
				'cursor' => absint( $queue['cursor'] ?? 0 ),
				'pending_ids' => array_map( 'absint', (array) ( $queue['pending_ids'] ?? [] ) ),
				'source_done' => ! empty( $queue['source_done'] ),
				'inflight' => absint( $queue['inflight'] ?? 0 ), 'unknown' => absint( $queue['unknown'] ?? 0 ),
				'created_by' => absint( $queue['created_by'] ?? get_current_user_id() ),
				'config' => is_array( $queue['config'] ?? null ) ? $queue['config'] : [],
				'subject' => (string) ( $queue['subject'] ?? '' ),
				'body' => (string) ( $queue['body'] ?? '' ),
				'settings' => is_array( $queue['settings'] ?? null ) ? $queue['settings'] : [],
				'page' => max( 1, absint( $queue['page'] ?? 1 ) ),
				'processed' => absint( $queue['processed'] ?? 0 ),
				'sent' => absint( $queue['sent'] ?? 0 ),
				'failed' => absint( $queue['failed'] ?? 0 ),
				'total' => absint( $queue['total'] ?? 0 ),
				'done' => ! empty( $queue['done'] ),
				'sent_user_ids' => array_values( array_filter( array_map( 'absint', (array) ( $queue['sent_user_ids'] ?? [] ) ) ) ),
			];
		$stored = SMTTOOL_Cache::set_transient(
			self::QUEUE_PREFIX . $queue_id,
			$payload,
			self::QUEUE_TTL
		);
		// WordPress also returns false for an unchanged value; verify that case.
		if ( ! $stored && SMTTOOL_Cache::get_transient( self::QUEUE_PREFIX . $queue_id ) !== $payload ) {
			throw new RuntimeException( 'Could not checkpoint newsletter queue.' );
		}
	}

	private static function next_send_batch( array &$queue, int $limit ): array {
		$legacy_sent = array_flip( $queue['sent_user_ids'] ?? [] );
		while ( empty( $queue['pending_ids'] ) && empty( $queue['source_done'] ) ) {
			$ids = SMTTOOL_Newsletter_Mailer::get_recipients_after( $queue['config'], (int) ( $queue['cursor'] ?? 0 ), 100 );
			$queue['source_done'] = count( $ids ) < 100;
			if ( $ids ) $queue['cursor'] = max( $ids );
			$queue['pending_ids'] = array_values( array_filter( $ids, static fn( $id ) => ! isset( $legacy_sent[$id] ) ) );
		}
		if ( empty( $queue['pending_ids'] ) ) { $queue['done'] = true; return []; }
		return array_splice( $queue['pending_ids'], 0, $limit );
	}

	private static function delete_send_queue( string $queue_id ): void {
		if ( '' === $queue_id ) {
			return;
		}

		SMTTOOL_Cache::delete_transient( self::QUEUE_PREFIX . $queue_id );
	}

	private static function schedule_send_queue( string $queue_id ): void {
		$queue_id = sanitize_text_field( $queue_id );
		if ( '' === $queue_id || wp_next_scheduled( self::CRON_HOOK, [ $queue_id ] ) ) {
			return;
		}

		$settings = SMTTOOL_Data_Provider::get_newsletter();
		$limit = max( 1, (int) ( $settings['rate_limit'] ?? 50 ) );
		$next = SMTTOOL_Mailer::can_send( 'newsletter', $limit ) ? time() + MINUTE_IN_SECONDS : ( (int) floor( time() / HOUR_IN_SECONDS ) + 1 ) * HOUR_IN_SECONDS + 5;
		wp_schedule_single_event( $next, self::CRON_HOOK, [ $queue_id ] );
	}
}
