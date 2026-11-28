<?php
// phpcs:ignoreFile
// Pro's Device_Handler::void() marks the row `voided` on 'final' ("only final confirms no
// capture"), so cancel() must ask SumUp first and never answer 'final' for a taken payment.
// Once cancel() answers 'requested', Pro's repeat void reads fetch() only; Status_Map turns a
// `cancelled` fetch into `voided` for a void-requested row, so fetch() concludes the void.
require_once __DIR__ . '/stubs/sumup-server.php';
use WCPOS\WooCommercePOS\SumUpTerminal\Server\SumUp_Device_Provider;
expect( class_exists( SumUp_Device_Provider::class ), 'device adapter is missing' );
expect( 120 === SumUp_Device_Provider::VOID_LISTING_GRACE_SECONDS, 'two-minute listing window (SumUp documents none)' );
$transactions = new ServerTransactions();
$provider = new SumUp_Device_Provider( $transactions, null, new ServerProfile() );
$matched = function ( $status ) { return server_transaction( $status ) + array( 'foreign_transaction_id' => 'payment:123' ); };
$key = 'wcpos_sumup_device_void_' . md5( 'payment:123' );
// Move the recorded void back in time, as if $seconds had passed since it.
$age = function ( $seconds ) use ( $key ) { $GLOBALS['transients'][ $key ] = time() - $seconds; };

// Paid: refused loudly, whether SumUp answers a singleton or a list.
foreach ( array( $matched( 'SUCCESSFUL' ), array( 'items' => array( array( 'foreign_transaction_id' => 'other', 'status' => 'FAILED' ), $matched( 'SUCCESSFUL' ) ) ) ) as $transactions->result ) {
	$transactions->ids = array();
	$result = $provider->cancel( 'payment:123' );
	expect( array( 'payment:123' ) === $transactions->ids, 'cancel asks SumUp for this payment before answering' );
	expect( is_wp_error( $result ), 'a payment SumUp reports as taken is never cancelled as final' );
	expect( 'sumup_void_paid' === $result->get_error_code() && 409 === $result->get_error_data()['status'], 'paid void is a 409 refusal' );
	expect( false !== stripos( $result->get_error_message(), 'refund' ), 'refusal tells the cashier to refund' );
	expect( ! isset( $GLOBALS['transients'][ $key ] ), 'a refused void records nothing' );
}

// Several transactions under one foreign ID: any paid one wins, then any unsettled one.
foreach ( array( array( 'FAILED', 'SUCCESSFUL' ), array( 'SUCCESSFUL', 'FAILED' ), array( 'CANCELLED', 'PENDING', 'SUCCESSFUL' ) ) as $order ) {
	$transactions->result = array( 'items' => array_map( $matched, $order ) );
	expect( 'completed' === $provider->fetch( 'payment:123' )['status'], implode( ',', $order ) . ': fetch reports the paid one' );
	$result = $provider->cancel( 'payment:123' );
	expect( is_wp_error( $result ) && 'sumup_void_paid' === $result->get_error_code(), implode( ',', $order ) . ': void refused' );
}
$transactions->result = array( 'items' => array( $matched( 'FAILED' ), $matched( 'PENDING' ) ) );
expect( 'in_progress' === $provider->fetch( 'payment:123' )['status'] && 'requested' === $provider->cancel( 'payment:123' ), 'FAILED then PENDING is unsettled, never final' );
// An unrecognised status is unsettled, not ended, whatever order SumUp lists it in.
foreach ( array( array( 'FAILED', 'UNKNOWN' ), array( 'UNKNOWN', 'CANCELLED' ) ) as $order ) {
	$transactions->result = array( 'items' => array_map( $matched, $order ) );
	expect( 'requested' === $provider->cancel( 'payment:123' ), implode( ',', $order ) . ': an unknown match is never final' );
}
$transients = array();

// Ended without money at SumUp: final.
foreach ( array( 'FAILED', 'CANCELLED' ) as $status ) {
	$transactions->result = $matched( $status );
	expect( 'final' === $provider->cancel( 'payment:123' ), "$status at SumUp is final" );
}

// Listed but not settled: never final, the poll concludes.
foreach ( array( 'PENDING', 'UNKNOWN' ) as $status ) {
	$transactions->result = $matched( $status );
	expect( 'requested' === $provider->cancel( 'payment:123' ), "$status at SumUp is requested, not final" );
}
$transients = array();

// Untapped void: nothing listed. Requested and recorded; pending inside the window;
// cancelled (Pro: voided) once the window has passed since the void.
foreach ( array( array( 'items' => array() ), array( 'items' => array( array( 'foreign_transaction_id' => 'other', 'status' => 'SUCCESSFUL' ) ) ) ) as $transactions->result ) {
	$transients = array();
	expect( 'requested' === $provider->cancel( 'payment:123' ), 'no listed transaction is requested, not final' );
	expect( isset( $transients[ $key ] ) && abs( time() - $transients[ $key ] ) <= 2 && DAY_IN_SECONDS === $GLOBALS['ttls'][ $key ], 'the void time is recorded for a day' );
	expect( 'pending' === $provider->fetch( 'payment:123' )['status'], 'just after the void: still pending' );
	$age( 119 );
	expect( 'pending' === $provider->fetch( 'payment:123' )['status'], 'inside the window: still pending' );
	$age( 121 );
	$done = $provider->fetch( 'payment:123' );
	expect( 'cancelled' === $done['status'] && null === $done['failure_reason'], 'after the window: cancelled, so Pro sets the void-requested row voided' );
}

// A repeat cancel keeps the first void time.
$age( 60 );
$first = $transients[ $key ];
expect( 'requested' === $provider->cancel( 'payment:123' ) && $first === $transients[ $key ], 'a repeat cancel does not restart the window' );

// A missing or evicted void record never concludes anything.
unset( $transients[ $key ] );
expect( 'pending' === $provider->fetch( 'payment:123' )['status'], 'no void record: pending, never cancelled' );
$transients[ $key ] = '';
expect( 'pending' === $provider->fetch( 'payment:123' )['status'], 'an empty void record is not a record' );

// The void cannot be recorded: an error, never final or requested.
$transients = array();
$GLOBALS['transient_write_fails'] = true;
$result = $provider->cancel( 'payment:123' );
expect( is_wp_error( $result ) && 'sumup_void_unrecorded' === $result->get_error_code() && 503 === $result->get_error_data()['status'], 'unrecorded void fails loudly' );
$GLOBALS['transient_write_fails'] = false;

// Intent 0:00, tap 3:00, void 3:05 with the tap not yet listed: the window runs from the void,
// so the intent's age never makes it final, and the tap listed later is captured.
$transients = array();
$transactions->result = array( 'items' => array() );
$intent = $provider->create_intent( array( 'id' => 'payment:123' ), array() );
expect( 'payment:123' === $intent['ref'], 'intent created at 0:00' );
expect( 'requested' === $provider->cancel( 'payment:123' ), 'void at 3:05 before the 3:00 tap is listed: requested' );
$transactions->result = $matched( 'SUCCESSFUL' );
expect( 'completed' === $provider->fetch( 'payment:123' )['status'], 'tap listed inside the window: completed' );

// A listed paid transaction always wins over the void record, however long after the window.
$age( DAY_IN_SECONDS - 1 );
expect( 'completed' === $provider->fetch( 'payment:123' )['status'], 'paid listed long after the window: still completed' );
$transactions->result = $matched( 'PENDING' );
expect( 'in_progress' === $provider->fetch( 'payment:123' )['status'], 'a listed unsettled transaction is never concluded by the void record' );

// SumUp did not answer: an error, never final.
foreach ( array( new WP_Error( 'timeout', 'Timed out' ), new RuntimeException( 'Unavailable' ) ) as $transactions->result ) {
	$result = $provider->cancel( 'payment:123' );
	expect( is_wp_error( $result ) && 'sumup_void_paid' !== $result->get_error_code(), 'lookup failure is an error, not final' );
}
echo "server-device-cancel ok\n";
