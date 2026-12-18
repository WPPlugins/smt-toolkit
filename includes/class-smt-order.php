<?php
defined( 'ABSPATH' ) || exit;

/** Shared payment checks, also available if Rewards is disabled. */
final class SMTTOOL_Order_Payment {
    public static function funded_redemption( $order ): int {
        $state = $order->get_meta( '_smttool_rewards_partial_refund' );
        return (int) $order->get_meta( '_smttool_rewards_redeemed' )
            + ( is_array( $state ) && empty( $state['full'] ) ? (int) ( $state['restored'] ?? 0 ) : 0 );
    }

    public static function has_funded_points( $order ): bool {
        $required = 0;
        foreach ( $order->get_fees() as $fee ) {
            $required += (int) $fee->get_meta( '_smttool_points' );
        }
        return ! $required || ( (string) $order->get_meta( '_smttool_rewards_processed' ) !== '0'
            && self::funded_redemption( $order ) === $required );
    }

    /** Call under the payment-order lock. No bank mutation is triggered by CRM edits. */
    public static function has_unresolved_attempt( $order ): bool {
        $attempts = $order->get_meta( '_smttool_payment_attempts' ) ?: [];
        if ( ! is_array( $attempts ) ) return true;
        if ( ! $attempts && $order->get_meta( '_smttool_payment_reference' ) ) return true;
        foreach ( $attempts as $attempt ) {
            if ( ! is_array( $attempt ) || ! empty( $attempt['uncertain'] ) ) return true;
            if ( ! empty( $attempt['closed'] ) || in_array( $attempt['status'] ?? '', [ 'expired', 'reversed' ], true ) ) continue;
            if ( empty( $attempt['closing'] ) && in_array( $attempt['status'] ?? '', [ 'failure', 'error' ], true ) ) continue;
            // In particular, try_again is retryable and is not bank closure.
            return true;
        }
        return false;
    }
}

/** Internal transactional writes must not silently accept WooCommerce save exceptions. */
class SMTTOOL_Transactional_Order extends WC_Order {
    protected function handle_exception( $error, $message = 'Error' ) { throw $error; }
}
