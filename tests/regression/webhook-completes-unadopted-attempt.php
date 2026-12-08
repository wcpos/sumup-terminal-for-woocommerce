<?php
// phpcs:ignoreFile
// An attempt Pro did not adopt is completed by the legacy webhook once SumUp's own
// transaction lookup confirms it: the unsigned delivery alone never completes an order. The
// completion is Pro's host step (stubbed in stubs/complete-order.php); the lookup is its prepare.

function expect( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, $message . "\n" );
		exit( 1 );
	}
}

require_once __DIR__ . '/stubs/wcpos-pro-server.php';
require_once __DIR__ . '/../../includes/Settings.php';
require_once __DIR__ . '/../../includes/Logger.php';
require_once __DIR__ . '/../../includes/Legacy_Adoption.php';
require_once __DIR__ . '/../../includes/AjaxHandler.php';
require_once __DIR__ . '/stubs/order-lock.php';
require_once __DIR__ . '/stubs/complete-order.php';

if ( ! function_exists( 'wp_doing_ajax' ) ) { function wp_doing_ajax() { return false; } }
if ( ! function_exists( 'wc_get_logger' ) ) { function wc_get_logger() { return new class() { public function error( $m, $c = array() ) {} public function info( $m, $c = array() ) {} public function debug( $m, $c = array() ) {} }; } }
if ( ! function_exists( '__' ) ) { function __( $text, $domain = '' ) { return $text; } }
function wcpos_pro_payment_id_for_action( $provider, $ref ) { return $GLOBALS['adopted_map'][ $ref ] ?? null; }
function wc_get_order( $id ) { return $GLOBALS['fresh']; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); return true; }
function wp_cache_delete( $key, $group = '' ) { return true; }
$GLOBALS['options'] = array();
$GLOBALS['adopted_map'] = array();
$GLOBALS['host_calls'] = array();

class WC_Order {
	public $meta = array( '_sumup_reader_id' => 'rdr_a', '_sumup_checkout_status' => 'PENDING' );
	public $txn = 'ctx_1';
	public $paid = false; public $completed = array(); public $notes = array(); public $method = ''; public $title = ''; public $needs = true; public $saved = 0;
	public function get_payment_method() { return $this->method; }
	public function get_payment_method_title() { return $this->title; }
	public function set_payment_method( $method ) { $this->method = $method; }
	public function set_payment_method_title( $title ) { $this->title = $title; }
	public function get_id() { return 42; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function delete_meta_data( $key ) { unset( $this->meta[ $key ] ); }
	public function get_transaction_id() { return $this->txn; }
	public function is_paid() { return $this->paid; }
	public function needs_payment() { return $this->needs && ! $this->paid; }
	// Like WooCommerce: an empty id keeps the order's transaction id. Records the id the order ends with.
	public function payment_complete( $txn = '' ) { if ( '' !== $txn ) { $this->txn = $txn; } $this->completed[] = $this->txn; $this->paid = true; return true; }
	public function add_order_note( $note ) { $this->notes[] = $note; }
	public function save() { $this->saved++; }
}

$method = new ReflectionMethod( WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::class, 'process_webhook' );
if ( PHP_VERSION_ID < 80100 ) { $method->setAccessible( true ); }

$handler = new class() extends WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler {
	public $lookup;
	public function __construct() {}
	protected function lookup_transaction( string $client_id ) { return $this->lookup; }
};

// A successful delivery, confirmed by the lookup: the order is completed with the client id.
$handler->lookup = array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' );
$order = new WC_Order(); $GLOBALS['fresh'] = $order;
\WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$locked = array();
$method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) );
expect( array( 'ctx_1' ) === $order->completed, 'a confirmed success completes the order with the client transaction id' );
expect( array( 42 ) === \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$locked, 'the completion runs under the order lock' );
expect( array( array( 42, WCPOS\WooCommercePOS\SumUpTerminal\Settings::GATEWAY_ID, 'SumUp Terminal', '' ) ) === $GLOBALS['host_calls'], 'the completion is Pro\'s host step, claiming the SumUp gateway titled "SumUp Terminal" when no title is saved; the order keeps the client transaction id it already carries' );
expect( WCPOS\WooCommercePOS\SumUpTerminal\Settings::GATEWAY_ID === $order->method && 'SumUp Terminal' === $order->title, 'the completed order shows SumUp as its payment method' );
expect( 'Payment completed from the SumUp result for an attempt started on the previous order-pay panel.' === end( $order->notes ), 'the completion note is added after the order is completed' );
expect( ! isset( $GLOBALS['options']['sutwc_completion_queue'] ), 'a completed order is not queued' );

// The saved gateway title is the one claimed.
$GLOBALS['host_calls'] = array();
$GLOBALS['options']['woocommerce_sumup_terminal_for_woocommerce_settings'] = array( 'title' => 'Card (SumUp)' );
$order = new WC_Order(); $GLOBALS['fresh'] = $order;
$method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) );
expect( 'Card (SumUp)' === $GLOBALS['host_calls'][0][2] && 'Card (SumUp)' === $order->title, 'the saved gateway title is claimed' );
$GLOBALS['options'] = array();

// Another request holds the order lock: the host step answers busy, nothing is completed, and the
// order is handed to the sweep after the first backoff.
$order = new WC_Order(); $GLOBALS['fresh'] = $order;
\WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$refuse = array( 42 );
$method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) );
\WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$refuse = array();
expect( array() === $order->completed && $GLOBALS['options']['sutwc_completion_queue'][42]['next_at'] >= time() + 60, 'a busy order lock completes nothing and queues the order for the sweep' );
$GLOBALS['options'] = array();

// The order no longer needs payment but is not paid (refunded, cancelled): the lookup is not asked,
// nothing is completed or claimed, nothing is queued.
$order = new WC_Order(); $order->needs = false; $order->method = 'cod'; $order->title = 'Cash'; $GLOBALS['fresh'] = $order;
$method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) );
expect( array() === $order->completed && 'cod' === $order->method && ! isset( $GLOBALS['options']['sutwc_completion_queue'] ), 'an order that no longer needs payment is neither completed, claimed nor queued' );

// The order is gone from storage by the time the host step reads it: nothing is completed or queued,
// and the delivery is still answered (no exception reaches the endpoint).
$order = new WC_Order(); $GLOBALS['fresh'] = false; $thrown = false;
try { $method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) ); } catch ( Exception $e ) { $thrown = true; }
expect( ! $thrown && array() === $order->completed && ! isset( $GLOBALS['options']['sutwc_completion_queue'] ), 'an order missing from storage is left alone' );

// The fresh copy read under the lock decides: paid meanwhile, or adopted meanwhile, nothing is completed.
$order = new WC_Order(); $paid = new WC_Order(); $paid->paid = true; $GLOBALS['fresh'] = $paid;
$method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) );
expect( array() === $order->completed && array() === $paid->completed, 'an order paid between the check and the lock is not completed again' );
$order = new WC_Order(); $adopted = new WC_Order(); $adopted->meta['_sutwc_adopted_ref'] = 'rdr_a:ctx_1'; $GLOBALS['fresh'] = $adopted; $GLOBALS['adopted_map'] = array( 'rdr_a:ctx_1' => 'row-1' );
// The stale copy passes the early adopted check (no adopted ref on it); the fresh copy is adopted.
$order->meta['_sumup_reader_id'] = ''; $order->txn = '';
$method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) );
expect( array() === $adopted->completed, 'an order adopted between the check and the lock is left to Pro' );
$GLOBALS['adopted_map'] = array();

// A successful delivery SumUp's record contradicts (FAILED or CANCELLED on the matching id): nothing
// is completed, and SumUp's final answer is not asked about again.
foreach ( array( 'FAILED', 'CANCELLED' ) as $status ) {
	$GLOBALS['options'] = array();
	$handler->lookup = array( 'client_transaction_id' => 'ctx_1', 'status' => $status );
	$order = new WC_Order(); $GLOBALS['fresh'] = $order;
	$method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) );
	expect( array() === $order->completed, 'the unsigned delivery alone never completes an order' );
	expect( ! isset( $GLOBALS['options']['sutwc_completion_queue'] ), 'a definite answer from SumUp is final: nothing is queued' );
}

// SumUp's answer is not final (PENDING just after the delivery, a status this plugin does not know,
// a record for another attempt, no record), or SumUp could not be asked (transport error, no
// merchant code): nothing is completed, and the order is handed to the sweep to be asked about again.
foreach ( array( array( 'client_transaction_id' => 'ctx_1', 'status' => 'PENDING' ), array( 'client_transaction_id' => 'ctx_1', 'status' => 'REVIEW' ), array( 'client_transaction_id' => 'ctx_other', 'status' => 'SUCCESSFUL' ), array( 'status' => 'SUCCESSFUL' ), null, false, new WP_Error( 'sumup_api_error', 'down' ) ) as $lookup ) {
	$GLOBALS['options'] = array();
	$handler->lookup = $lookup;
	$order = new WC_Order(); $GLOBALS['fresh'] = $order;
	$method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) );
	expect( array() === $order->completed && 0 === $GLOBALS['options']['sutwc_completion_queue'][42]['tries'] && $GLOBALS['options']['sutwc_completion_queue'][42]['next_at'] >= time() + 60, 'no answer completes nothing and queues the order for the sweep, after the first backoff' );
}
$GLOBALS['options'] = array();
// SumUp could not be asked and the queue lock is held: neither completed nor queued, so the
// delivery throws and the endpoint answers 500 for SumUp to deliver again.
$handler->lookup = null; $order = new WC_Order(); $GLOBALS['fresh'] = $order; $thrown = false;
\WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$refuse = array( WCPOS\WooCommercePOS\SumUpTerminal\Legacy_Adoption::QUEUE_LOCK_ID );
try { $method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) ); } catch ( Exception $e ) { $thrown = true; }
\WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$refuse = array();
expect( $thrown && array() === $order->completed && ! isset( $GLOBALS['options']['sutwc_completion_queue'] ), 'a queue lock refused after a silent lookup throws, so SumUp delivers again' );

// A failed delivery: nothing is completed, whatever the lookup says.
$handler->lookup = array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' );
$order = new WC_Order(); $GLOBALS['fresh'] = $order;
$method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'FAILED' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) );
expect( array() === $order->completed, 'a failed delivery completes nothing' );

// An order already paid is not completed again.
$handler->lookup = array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' );
$order = new WC_Order(); $order->paid = true; $GLOBALS['fresh'] = $order;
$method->invoke( $handler, $order, array( 'event_type' => 'solo.transaction.updated', 'payload' => array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ), 'timestamp' => '2026-10-08T22:00:00+00:00' ) );
expect( array() === $order->completed, 'a paid order is not completed twice' );

echo "PASS: the legacy webhook completes an unadopted attempt only on SumUp's word.\n";
