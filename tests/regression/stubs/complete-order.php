<?php
// phpcs:ignoreFile
// Test double for Pro's wcpos_pro_complete_order() (Pro 2.0.9, Order_Completion::complete()), in its
// order: the order lock (an id in Order_Lock::$refuse answers 'busy'), the storage read (wc_get_order()
// here; a missing order throws, as Free's Ledger::fresh() does), the paid check, prepare (a WP_Error
// saves the order and stops), the claim, payment_complete(). Each call is recorded in
// $GLOBALS['host_calls'].

namespace WCPOS\WooCommercePOS\Payments\Contract {
	if ( ! class_exists( Ledger_Persistence_Exception::class ) ) {
		class Ledger_Persistence_Exception extends \RuntimeException {}
	}
}

namespace {
	function wcpos_pro_complete_order( int $order_id, string $gateway_id, string $title, string $transaction_id, ?callable $prepare = null ) {
		$GLOBALS['host_calls'][] = array( $order_id, $gateway_id, $title, $transaction_id );
		$lock = \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::class;
		if ( in_array( $order_id, $lock::$refuse, true ) ) {
			return 'busy';
		}
		$lock::$locked[] = $order_id;
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			throw new \WCPOS\WooCommercePOS\Payments\Contract\Ledger_Persistence_Exception( 'WCPOS order could not be read.' );
		}
		if ( $order->is_paid() ) {
			return 'already_paid';
		}
		if ( null !== $prepare ) {
			$prepared = $prepare( $order );
			if ( is_wp_error( $prepared ) ) {
				$order->save();
				return $prepared;
			}
		}
		if ( $gateway_id !== $order->get_payment_method() || '' === $order->get_payment_method_title() ) {
			$order->set_payment_method( $gateway_id );
			$order->set_payment_method_title( $title );
		}
		$order->payment_complete( $transaction_id );
		return 'completed';
	}
}
