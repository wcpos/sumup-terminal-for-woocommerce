<?php
// phpcs:ignoreFile
// Pro's Device_Handler::void() marks the row `voided` on 'final' ("only final confirms no
// capture"), so cancel() must ask SumUp first and never answer 'final' for a taken payment.
require_once __DIR__ . '/stubs/sumup-server.php';
use WCPOS\WooCommercePOS\SumUpTerminal\Server\SumUp_Device_Provider;
expect( class_exists( SumUp_Device_Provider::class ), 'device adapter is missing' );
$transactions = new ServerTransactions();
$provider = new SumUp_Device_Provider( $transactions, null, new ServerProfile() );
$matched = function ( $status ) { return server_transaction( $status ) + array( 'foreign_transaction_id' => 'payment:123' ); };

// Paid: refused loudly, whether SumUp answers a singleton or a list.
foreach ( array( $matched( 'SUCCESSFUL' ), array( 'items' => array( array( 'foreign_transaction_id' => 'other', 'status' => 'FAILED' ), $matched( 'SUCCESSFUL' ) ) ) ) as $transactions->result ) {
	$transactions->ids = array();
	$result = $provider->cancel( 'payment:123' );
	expect( array( 'payment:123' ) === $transactions->ids, 'cancel asks SumUp for this payment before answering' );
	expect( is_wp_error( $result ), 'a payment SumUp reports as taken is never cancelled as final' );
	expect( 'sumup_void_paid' === $result->get_error_code() && 409 === $result->get_error_data()['status'], 'paid void is a 409 refusal' );
	expect( false !== stripos( $result->get_error_message(), 'refund' ), 'refusal tells the cashier to refund' );
}

// Ended without money at SumUp: final.
foreach ( array( 'FAILED', 'CANCELLED' ) as $status ) {
	$transactions->result = $matched( $status );
	expect( 'final' === $provider->cancel( 'payment:123' ), "$status at SumUp is final" );
}

// Nothing listed for this payment: no server-side checkout exists to deactivate, final.
foreach ( array( array( 'items' => array() ), array( 'items' => array( array( 'foreign_transaction_id' => 'other', 'status' => 'SUCCESSFUL' ) ) ) ) as $transactions->result ) {
	expect( 'final' === $provider->cancel( 'payment:123' ), 'no listed transaction is final' );
}

// Listed but not settled: never final, the poll concludes.
foreach ( array( 'PENDING', 'UNKNOWN' ) as $status ) {
	$transactions->result = $matched( $status );
	expect( 'requested' === $provider->cancel( 'payment:123' ), "$status at SumUp is requested, not final" );
}

// SumUp did not answer: an error, never final.
foreach ( array( new WP_Error( 'timeout', 'Timed out' ), new RuntimeException( 'Unavailable' ) ) as $transactions->result ) {
	$result = $provider->cancel( 'payment:123' );
	expect( is_wp_error( $result ) && 'sumup_void_paid' !== $result->get_error_code(), 'lookup failure is an error, not final' );
}
echo "server-device-cancel ok\n";
