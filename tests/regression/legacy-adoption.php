<?php
// phpcs:ignoreFile
// On upgrade, attempts the old panel left mid-flight (PENDING, with the reader and SumUp's
// client transaction id) are folded into Pro's ledger once, bounded to orders that existed
// when the pass began, under Free's order lock with a storage read; everything else is skipped.
// Recorded successes are completed through Pro's host step (stubs/complete-order.php).

namespace WCPOS\WooCommercePOS\SumUpTerminal {
	// The plugin's own namespace resolves time() here first: a clock the script controls.
	function time() { return $GLOBALS['now']; }
	class AjaxHandler {
		public static $completed = array();
		public static $answers   = array(); // order id => true | false | 'silent'
		public static $during    = null; // another request's work while this one asks SumUp
		public function __construct() {}
		public function verify_recorded_attempt( $order ) {
			self::$completed[] = $order->get_id();
			if ( self::$during ) { ( self::$during )(); }
			$answer = self::$answers[ $order->get_id() ] ?? true;
			if ( 'silent' === $answer ) { return new \WP_Error( 'sutwc_lookup_unavailable', 'no answer' ); }
			return true === $answer ? true : new \WP_Error( Legacy_Adoption::NOT_COMPLETED, 'no' );
		}
	}
}

namespace WCPOS\WooCommercePOS\SumUpTerminal\Server {
	class SumUp_Server_Provider {
		public static $marked = array();
		public static function mark_adopted_checkout( string $client_id, int $started ): void { self::$marked[] = array( $client_id, $started ); }
	}
}

namespace WCPOS\WooCommercePOS\Payments\Contract {
class Order_Lock {
	public static $locked = array();
	public static $refuse = array();
	public static function instance() { return new self(); }
	public function with_lock( $order_id, $callback ) {
		if ( in_array( $order_id, self::$refuse, true ) ) { return new \WP_Error( 'wcpos_payment_locked', 'busy' ); }
		self::$locked[] = $order_id;
		return $callback();
	}
}
// Free's storage read: $GLOBALS['storage'][ $id ] when a case says what storage holds (false: the
// order is gone), else what wc_get_order() serves. A missing order throws, as Free's does.
class Ledger {
	public static function instance() { return new self(); }
	public function fresh( int $id ) {
		$order = array_key_exists( $id, $GLOBALS['storage'] ) ? $GLOBALS['storage'][ $id ] : wc_get_order( $id );
		if ( ! $order ) { throw new Ledger_Persistence_Exception( 'WCPOS order could not be read.' ); }
		return $order;
	}
}
}

namespace {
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
require_once __DIR__ . '/stubs/complete-order.php';

use WCPOS\WooCommercePOS\SumUpTerminal\Legacy_Adoption;

if ( ! function_exists( 'wc_get_logger' ) ) { function wc_get_logger() { return new class() { public function error( $m, $c = array() ) {} public function info( $m, $c = array() ) {} public function debug( $m, $c = array() ) {} }; } }
// Like WordPress, a request keeps the first read of an option: another request's write to
// $GLOBALS['options'] is not seen until wp_cache_delete() drops the cached value.
function get_option( $key, $default = false ) {
	if ( ! array_key_exists( $key, $GLOBALS['wp_cache']['options'] ?? array() ) ) { $GLOBALS['wp_cache']['options'][ $key ] = $GLOBALS['options'][ $key ] ?? null; }
	return $GLOBALS['wp_cache']['options'][ $key ] ?? $default;
}
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][ $key ] = $value; $GLOBALS['wp_cache']['options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); $GLOBALS['wp_cache']['options'][ $key ] = null; return true; }
function wc_get_orders( $args ) { $GLOBALS['queries'][] = $args; return 'PENDING' === ( $args['meta_value'] ?? '' ) ? $GLOBALS['page'] : ( $GLOBALS['recorded'][ $args['meta_value'] ] ?? array() ); }
function wc_get_order( $id ) { return $GLOBALS['fresh'][ $id ] ?? ( $GLOBALS['by_id'][ $id ] ?? false ); }
function wcpos_pro_payment_id_for_action( $provider, $ref ) { return $GLOBALS['adopted_map'][ $ref ] ?? null; }
function wcpos_pro_adopt_legacy_attempt( $order, $gateway_id, $ref, $amount, $currency ) { $GLOBALS['adopted'][] = array( $order->get_id(), $gateway_id, $ref, $amount, $currency ); return array( 'id' => 'row' ); }

class WC_Order {
	public $id; public $reader; public $txn; public $status; public $paid; public $modified; public $started = 1700000000;
	public function __construct( $id, $reader, $txn, $status = 'PENDING', $paid = false, $modified = null ) { $this->id = $id; $this->reader = $reader; $this->txn = $txn; $this->status = $status; $this->paid = $paid; $this->modified = $modified; }
	public function get_id() { return $this->id; }
	public $meta = array();
	public function get_meta( $key ) { return '_sumup_reader_id' === $key ? $this->reader : ( '_sumup_checkout_status' === $key ? $this->status : ( '_sumup_attempt_started' === $key ? $this->started : ( $this->meta[ $key ] ?? '' ) ) ); }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function save() {}
	public function get_transaction_id() { return $this->txn; }
	public function is_paid() { return $this->paid; }
	public function needs_payment() { return ! $this->paid; }
	public function get_total() { return '12.50'; }
	public function get_currency() { return 'EUR'; }
	public function get_date_modified() { return $this->modified; }
	public $notes = array();
	public function add_order_note( $note ) { $this->notes[] = $note; }
	public $method = ''; public $title = '';
	public function get_payment_method() { return $this->method; }
	public function get_payment_method_title() { return $this->title; }
	public function set_payment_method( $method ) { $this->method = $method; }
	public function set_payment_method_title( $title ) { $this->title = $title; }
	public function payment_complete( $txn = '' ) { $this->paid = true; return true; }
}

function reset_state( array $page, int $newest, array $fresh = array() ) {
	$GLOBALS['options'] = array();
	$GLOBALS['wp_cache'] = array();
	$GLOBALS['page']    = $page;
	$GLOBALS['newest']  = $newest;
	$GLOBALS['by_id']   = array();
	foreach ( $page as $o ) { $GLOBALS['by_id'][ $o->get_id() ] = $o; }
	$GLOBALS['fresh']       = $fresh;
	$GLOBALS['storage']     = array();
	$GLOBALS['host_calls']  = array();
	$GLOBALS['adopted']     = array();
	$GLOBALS['adopted_map'] = array();
	$GLOBALS['queries']     = array();
	$GLOBALS['recorded']    = array();
	$GLOBALS['now']         = 1000000;
	\WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$completed = array();
	\WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$answers   = array();
	\WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$during    = null;
	\WCPOS\WooCommercePOS\SumUpTerminal\Server\SumUp_Server_Provider::$marked = array();
	\WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$locked = array();
	\WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$refuse = array();
}

// 1. The candidates are snapshotted once: PENDING, with reader and client transaction id, on an
//    order still waiting for payment. Only those are adopted, by reader:client id; an already-adopted
//    one is skipped inside the lock.
reset_state( array(
	new WC_Order( 1, 'rdr_a', 'ctx_live' ),
	new WC_Order( 2, 'rdr_a', 'ctx_paid', 'PAID', true ),
	new WC_Order( 3, 'rdr_a', '' ),                 // CREATING: no transaction id yet
	new WC_Order( 4, '', 'ctx_noreader' ),
	new WC_Order( 5, 'rdr_a', 'ctx_done', 'PENDING', true ), // paid meanwhile by cash
	new WC_Order( 6, 'rdr_b', 'ctx_adopted' ),
), 6 );
$GLOBALS['adopted_map'] = array( 'rdr_b:ctx_adopted' => 'row-6' );
Legacy_Adoption::upgrade();
expect( array( array( 1, \WCPOS\WooCommercePOS\SumUpTerminal\Settings::GATEWAY_ID, 'rdr_a:ctx_live', '12.50', 'EUR' ) ) === $GLOBALS['adopted'], 'only the attempt in flight is adopted, by reader:client id' );
expect( array( 1, 6 ) === \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$locked, 'the lock is taken before the adopted check is repeated' );
expect( array( array( 'ctx_live', 1700000000 ) ) === \WCPOS\WooCommercePOS\SumUpTerminal\Server\SumUp_Server_Provider::$marked, 'the provider learns when the adopted checkout began' );
expect( 'rdr_a:ctx_live' === $GLOBALS['by_id'][1]->meta['_sutwc_adopted_ref'], 'the adopted reference is kept on the order' );
$q = $GLOBALS['queries'][0];
expect( -1 === $q['limit'] && '_sumup_checkout_status' === $q['meta_key'] && 'PENDING' === $q['meta_value'] && 'ID' === $q['orderby'], 'the snapshot query selects every PENDING attempt in id order' );
expect( 3 === count( $GLOBALS['queries'] ), 'the snapshot is taken once: the PENDING attempts and the two recorded-success queries' );
foreach ( array_slice( $GLOBALS['queries'], 1 ) as $rq ) {
	expect( array( 'pending', 'failed', 'pos-open', 'pos-partial' ) === $rq['status'] && in_array( $rq['meta_value'], array( 'PAID', 'SUCCESSFUL' ), true ), 'the recorded-success queries read only orders still waiting for payment, POS open and partial ones included, never the paid history' );
}

expect( Legacy_Adoption::VERSION === $GLOBALS['options']['sutwc_adoption_version'], 'a short queue finishes the pass' );
expect( ! isset( $GLOBALS['options']['sutwc_adoption_queue'] ), 'the queue is cleared' );

// 1b. An attempt without a start time predates the provider's marker and is not adopted.
reset_state( array( new WC_Order( 20, 'rdr_a', 'ctx_ancient' ) ), 20 );
$GLOBALS['page'][0]->started = 0;
Legacy_Adoption::upgrade();
expect( array() === $GLOBALS['adopted'], 'an attempt with no start time is not adopted' );

// 1c. A success the old panel recorded but never completed is queued by the pass and completed on
//     the sweep, on SumUp's word, under the lock; an adopted order is not touched; a held lock keeps
//     it queued. Page views never ask SumUp.
reset_state( array(), 0 );
$paid_pending = new WC_Order( 30, '', 'ctx_recorded', 'PAID' );
$succ         = new WC_Order( 31, '', 'ctx_succ', '' );
$already      = new WC_Order( 32, 'rdr_a', 'ctx_adopted2', 'PAID' );
$GLOBALS['recorded'] = array( 'PAID' => array( $paid_pending, $already ), 'SUCCESSFUL' => array( $succ ) );
$GLOBALS['by_id']    = array( 30 => $paid_pending, 31 => $succ, 32 => $already );
$GLOBALS['adopted_map'] = array( 'rdr_a:ctx_adopted2' => 'row-32' );
Legacy_Adoption::upgrade();
expect( array() === \WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$completed, 'the pass itself asks SumUp about nothing' );
$queued = array_keys( $GLOBALS['options']['sutwc_completion_queue'] ); sort( $queued );
expect( array( 30, 31, 32 ) === $queued && Legacy_Adoption::VERSION === $GLOBALS['options']['sutwc_adoption_version'], 'recorded successes are queued and the adoption pass is over' );
Legacy_Adoption::complete_recorded_page();
$completed = \WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$completed; sort( $completed );
$locked    = array_values( array_diff( \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$locked, array( Legacy_Adoption::QUEUE_LOCK_ID ) ) ); sort( $locked );
expect( array( 30, 31 ) === $completed, 'the sweep completes the recorded successes, the adopted one is not touched' );
expect( array( 30, 31, 32 ) === $locked, 'each completion runs under the order lock' );
expect( ! isset( $GLOBALS['options']['sutwc_completion_queue'] ), 'the queue is cleared once empty' );
reset_state( array(), 0 );
$GLOBALS['recorded'] = array( 'PAID' => array( new WC_Order( 33, '', 'ctx_busy2', 'PAID' ) ) );
$GLOBALS['by_id']    = array( 33 => $GLOBALS['recorded']['PAID'][0] );
\WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$refuse = array( 33 );
Legacy_Adoption::upgrade();
Legacy_Adoption::complete_recorded_page();
expect( array() === \WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$completed && array( 'tries' => 0, 'next_at' => 1000000 ) === $GLOBALS['options']['sutwc_completion_queue'][33], 'a held lock keeps the recorded success queued, untouched' );

// 1d. SumUp silent: the order waits each backoff step before being asked again, then is given up
//     with an order note; a definite no drops it at once; entries not yet due are not asked.
reset_state( array(), 0 );
$silent = new WC_Order( 40, '', 'ctx_silent', 'PAID' ); $no = new WC_Order( 41, '', 'ctx_no', 'PAID' );
$GLOBALS['recorded'] = array( 'PAID' => array( $silent, $no ) );
$GLOBALS['by_id']    = array( 40 => $silent, 41 => $no );
\WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$answers = array( 40 => 'silent', 41 => false );
Legacy_Adoption::upgrade();
Legacy_Adoption::complete_recorded_page();
expect( array( 40 => array( 'tries' => 1, 'next_at' => 1000000 + Legacy_Adoption::LOOKUP_BACKOFF[0] ) ) === $GLOBALS['options']['sutwc_completion_queue'], 'no answer schedules the next ask after the first backoff; a definite no drops the order' );
$asked = count( \WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$completed );
Legacy_Adoption::complete_recorded_page();
expect( $asked === count( \WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$completed ), 'an entry not yet due is not asked again' );
foreach ( Legacy_Adoption::LOOKUP_BACKOFF as $i => $wait ) {
	$GLOBALS['now'] = $GLOBALS['options']['sutwc_completion_queue'][40]['next_at'] ?? $GLOBALS['now'];
	Legacy_Adoption::complete_recorded_page();
}
expect( ! isset( $GLOBALS['options']['sutwc_completion_queue'] ), 'after the last backoff the order is given up and the queue cleared' );
expect( count( Legacy_Adoption::LOOKUP_BACKOFF ) + 1 === count( array_keys( \WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$completed, 40, true ) ), 'SumUp was asked about the silent order once per step plus the first time' );
expect( 1 === count( $silent->notes ) && false !== strpos( $silent->notes[0], 'SumUp dashboard' ), 'giving up leaves staff a note on the order' );
expect( array() === $no->notes, 'a definite no leaves no note' );

// 1e. The webhook hands an order it could not ask about to the queue with the first backoff; a
//     sweep completes it even after the pass is over. Writes merge onto a fresh read.
reset_state( array(), 0 );
$GLOBALS['options']['sutwc_adoption_version'] = Legacy_Adoption::VERSION;
$late = new WC_Order( 50, '', 'ctx_late_ok', 'PAID' );
$GLOBALS['by_id'] = array( 50 => $late );
Legacy_Adoption::queue_recorded( 50, Legacy_Adoption::LOOKUP_BACKOFF[0] );
Legacy_Adoption::queue_recorded( 50 );
expect( array( 50 => array( 'tries' => 0, 'next_at' => 1000000 + Legacy_Adoption::LOOKUP_BACKOFF[0] ) ) === $GLOBALS['options']['sutwc_completion_queue'], 'queueing is idempotent and keeps the first delay' );
$GLOBALS['options']['sutwc_completion_queue'][51] = array( 'tries' => 0, 'next_at' => 1000000 ); // another request queued this meanwhile
$GLOBALS['wp_cache'] = array(); // and the sweep is a new request
$GLOBALS['by_id'][51] = new WC_Order( 51, '', 'ctx_other', 'PAID' );
Legacy_Adoption::complete_recorded_page();
expect( array( 51 ) === \WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$completed && array( 50 ) === array_keys( $GLOBALS['options']['sutwc_completion_queue'] ), 'a due entry is completed, one not yet due is kept' );
$GLOBALS['now'] = 1000000 + Legacy_Adoption::LOOKUP_BACKOFF[0];
Legacy_Adoption::complete_recorded_page();
expect( array( 51, 50 ) === \WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$completed && ! isset( $GLOBALS['options']['sutwc_completion_queue'] ), 'a queued order is completed once due, after the pass is over' );

// 1f. A page is taken from the entries due now: a full page of entries waiting out a long backoff
//     at the front of the queue does not hold back a due one behind them.
reset_state( array(), 0 );
$GLOBALS['options']['sutwc_adoption_version'] = Legacy_Adoption::VERSION;
for ( $i = 60; $i < 60 + Legacy_Adoption::PAGE_SIZE; $i++ ) {
	$GLOBALS['options']['sutwc_completion_queue'][ $i ] = array( 'tries' => 4, 'next_at' => 1000000 + 21600 );
}
$GLOBALS['options']['sutwc_completion_queue'][90] = array( 'tries' => 0, 'next_at' => 1000000 );
$GLOBALS['by_id'] = array( 90 => new WC_Order( 90, '', 'ctx_behind', 'PAID' ) );
Legacy_Adoption::complete_recorded_page();
expect( array( 90 ) === \WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$completed && ! isset( $GLOBALS['options']['sutwc_completion_queue'][90] ) && Legacy_Adoption::PAGE_SIZE === count( $GLOBALS['options']['sutwc_completion_queue'] ), 'a due entry behind a full page of waiting ones is completed; the waiting ones are kept' );

// 1g. The queue is rewritten under its own lock from a read past the request's cache: an entry
//     another request queued while the sweep asked SumUp survives, whether or not the sweep
//     empties its own snapshot. A refused lock writes nothing and loses nothing.
foreach ( array( array(), array( 72 ) ) as $waiting ) {
	reset_state( array(), 0 );
	$GLOBALS['options']['sutwc_adoption_version'] = Legacy_Adoption::VERSION;
	$GLOBALS['options']['sutwc_completion_queue'] = array( 70 => array( 'tries' => 0, 'next_at' => 1000000 ) );
	foreach ( $waiting as $id ) { $GLOBALS['options']['sutwc_completion_queue'][ $id ] = array( 'tries' => 0, 'next_at' => 2000000 ); }
	$GLOBALS['by_id'] = array( 70 => new WC_Order( 70, '', 'ctx_sweep', 'PAID' ) );
	\WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$during = static function () { $GLOBALS['options']['sutwc_completion_queue'][71] = array( 'tries' => 0, 'next_at' => 1000000 ); };
	Legacy_Adoption::complete_recorded_page();
	$kept = array_keys( $GLOBALS['options']['sutwc_completion_queue'] ?? array() ); sort( $kept );
	expect( array_merge( array( 71 ), $waiting ) === $kept, 'an entry queued while the sweep asked SumUp survives the sweep\'s rewrite' );
	expect( in_array( Legacy_Adoption::QUEUE_LOCK_ID, \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$locked, true ), 'the queue is rewritten under its lock' );
}
reset_state( array(), 0 );
$GLOBALS['options']['sutwc_adoption_version'] = Legacy_Adoption::VERSION;
$GLOBALS['options']['sutwc_completion_queue'] = array( 75 => array( 'tries' => 0, 'next_at' => 1000000 ) );
$GLOBALS['by_id'] = array( 75 => new WC_Order( 75, '', 'ctx_refused', 'PAID' ) );
\WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$refuse = array( Legacy_Adoption::QUEUE_LOCK_ID );
Legacy_Adoption::complete_recorded_page();
expect( false === Legacy_Adoption::queue_recorded( 76 ), 'a refused queue lock is reported' );
expect( array( 75 => array( 'tries' => 0, 'next_at' => 1000000 ) ) === $GLOBALS['options']['sutwc_completion_queue'], 'a refused queue lock leaves the queue as it was: nothing lost, nothing queued' );
// A refused queue lock during the pass writes neither the version nor the snapshot; the next
// request takes the pass again and queues the success.
reset_state( array( new WC_Order( 77, 'rdr_a', 'ctx_flight' ) ), 77 );
$GLOBALS['recorded'] = array( 'PAID' => array( new WC_Order( 78, '', 'ctx_rec', 'PAID' ) ) );
\WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$refuse = array( Legacy_Adoption::QUEUE_LOCK_ID );
Legacy_Adoption::upgrade();
expect( ! isset( $GLOBALS['options']['sutwc_adoption_version'] ) && ! isset( $GLOBALS['options']['sutwc_adoption_queue'] ) && ! isset( $GLOBALS['options']['sutwc_completion_queue'] ) && array() === $GLOBALS['adopted'], 'a refused queue lock during the pass writes neither the version nor the snapshot' );
\WCPOS\WooCommercePOS\Payments\Contract\Order_Lock::$refuse = array();
Legacy_Adoption::upgrade();
expect( array( 78 ) === array_keys( $GLOBALS['options']['sutwc_completion_queue'] ) && Legacy_Adoption::VERSION === $GLOBALS['options']['sutwc_adoption_version'] && 1 === count( $GLOBALS['adopted'] ), 'with the lock free the next request queues the success and finishes the pass' );

// 1h. The adoption pass reads the order from storage under the lock, past the copy its own snapshot
//     cached: an attempt another request paid after the snapshot is not adopted.
reset_state( array( new WC_Order( 80, 'rdr_a', 'ctx_snap' ), new WC_Order( 81, 'rdr_a', 'ctx_open' ) ), 81 );
$GLOBALS['storage'][80] = new WC_Order( 80, 'rdr_a', 'ctx_snap', 'PENDING', true );
Legacy_Adoption::upgrade();
expect( array( 81 ) === array_column( $GLOBALS['adopted'], 0 ), 'an attempt paid after the snapshot is not adopted from the snapshot\'s cached copy' );

// 1i. An order gone from storage when the pass reaches it is dropped from the snapshot; the pass
//     goes on and finishes.
reset_state( array( new WC_Order( 82, 'rdr_a', 'ctx_gone' ), new WC_Order( 83, 'rdr_a', 'ctx_here' ) ), 83 );
$GLOBALS['storage'][82] = false;
Legacy_Adoption::upgrade();
expect( array( 83 ) === array_column( $GLOBALS['adopted'], 0 ) && Legacy_Adoption::VERSION === $GLOBALS['options']['sutwc_adoption_version'], 'an order gone from storage is skipped and the pass finishes' );

// 1j. The sweep: a recorded success Pro's host step completes is claimed for the SumUp gateway and
//     noted; an order gone from storage is dropped without a note; the next entry is still worked.
reset_state( array(), 0 );
$GLOBALS['options']['sutwc_adoption_version'] = Legacy_Adoption::VERSION;
$GLOBALS['options']['sutwc_completion_queue'] = array( 84 => array( 'tries' => 0, 'next_at' => 1000000 ), 85 => array( 'tries' => 0, 'next_at' => 1000000 ) );
$done = new WC_Order( 85, '', 'ctx_done85', 'PAID' );
$GLOBALS['by_id'] = array( 85 => $done );
Legacy_Adoption::complete_recorded_page();
expect( array( 85 ) === \WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler::$completed && $done->paid && \WCPOS\WooCommercePOS\SumUpTerminal\Settings::GATEWAY_ID === $done->method, 'the sweep completes the recorded success through the host step, on the SumUp gateway' );
expect( 1 === count( $done->notes ) && false !== strpos( $done->notes[0], 'previous order-pay panel' ), 'the completed order gets the completion note' );
expect( ! isset( $GLOBALS['options']['sutwc_completion_queue'] ), 'the missing order and the completed one both leave the queue' );

// 5. Once the version is recorded, nothing runs.
reset_state( array( new WC_Order( 14, 'rdr_a', 'ctx_late' ) ), 14 );
$GLOBALS['options']['sutwc_adoption_version'] = Legacy_Adoption::VERSION;
Legacy_Adoption::upgrade();
expect( array() === $GLOBALS['adopted'], 'a finished pass does not run again' );

// The queue's lock id is one no order reaches: not negative (absint() would make it an order's lock)
// and not 0 (Free's parking lock).
expect( PHP_INT_MAX === Legacy_Adoption::QUEUE_LOCK_ID, 'the queue lock id is PHP_INT_MAX: positive, not 0, no order\'s' );

echo "PASS: legacy adoption takes only attempts in flight, once, under the lock.\n";
}
