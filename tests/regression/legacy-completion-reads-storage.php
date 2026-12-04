<?php
// phpcs:ignoreFile
// A request that cached an order before another request completed it must not complete it
// again: the legacy completion and the adoption pass read the order from storage under the
// lock, past this request's caches. A recorded success it does complete is put on the SumUp
// gateway, so the order shows SumUp as its payment method.

// WooCommerce's HPOS order cache, its opt-in HPOS data cache and the container that serves
// them, modelled on stripe-terminal-for-woocommerce's woocommerce-cache-stubs.php: each
// eviction is recorded per order id in $GLOBALS['evicted'].
namespace Automattic\WooCommerce\Caches {
	class OrderCache {
		public function remove( $id ) { $GLOBALS['evicted'][ (int) $id ]['order_cache'] = true; return true; }
	}
}

namespace Automattic\WooCommerce\Utilities {
	class OrderUtil {
		public static function custom_orders_table_datastore_cache_enabled(): bool { return ! empty( $GLOBALS['data_caching'] ); }
	}
}

namespace Automattic\WooCommerce\Internal\DataStores\Orders {
	class OrdersTableDataStore {
		// Like WooCommerce: a no-op unless data caching is on, and the meta cache is cleared only
		// for ids whose row-cache delete succeeded ('row_delete_result' false: the row entry had
		// already expired, so its delete fails and the meta stays cached).
		public function clear_cached_data( array $order_ids ): array {
			if ( ! \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_datastore_cache_enabled() ) {
				return array_fill_keys( $order_ids, true );
			}
			$deleted = array();
			foreach ( $order_ids as $order_id ) {
				$GLOBALS['evicted'][ (int) $order_id ]['data_row'] = true;
				$deleted[ $order_id ] = $GLOBALS['row_delete_result'] ?? true;
			}
			( new OrdersTableDataStoreMeta() )->clear_cached_data( array_keys( array_filter( $deleted ) ) );
			return $deleted;
		}
	}
	class OrdersTableDataStoreMeta {
		public function clear_cached_data( array $object_ids ): array {
			if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_datastore_cache_enabled() ) {
				foreach ( $object_ids as $object_id ) { $GLOBALS['evicted'][ (int) $object_id ]['data_meta'] = true; }
			}
			return array_fill_keys( $object_ids, true );
		}
	}
}

namespace WCPOS\WooCommercePOS\SumUpTerminal\Server {
	class SumUp_Server_Provider {
		public static function mark_adopted_checkout( string $client_id, int $started ): void {}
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
require_once __DIR__ . '/../../includes/AjaxHandler.php';
require_once __DIR__ . '/stubs/order-lock.php';

use WCPOS\WooCommercePOS\SumUpTerminal\Legacy_Adoption;
use WCPOS\WooCommercePOS\SumUpTerminal\Settings;

if ( ! function_exists( 'wp_doing_ajax' ) ) { function wp_doing_ajax() { return false; } }
if ( ! function_exists( 'wc_get_logger' ) ) { function wc_get_logger() { return new class() { public function error( $m, $c = array() ) {} public function info( $m, $c = array() ) {} public function debug( $m, $c = array() ) {} }; } }
if ( ! function_exists( '__' ) ) { function __( $text, $domain = '' ) { return $text; } }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); return true; }
function wp_cache_delete( $key, $group = '' ) { return true; }
function wc_get_container() {
	return new class() {
		public function get( $id ) { return new $id(); }
	};
}
function wcpos_pro_payment_id_for_action( $provider, $ref ) { return null; }
function wcpos_pro_adopt_legacy_attempt( $order, $gateway_id, $ref, $amount, $currency ) { $GLOBALS['adopted'][] = $order->get_id(); return array( 'id' => 'row' ); }

// One request's caches. $GLOBALS['storage'] is what the database holds; wc_get_order() serves
// this request's cached copy until every cache layer has dropped that id, then reads storage.
function clean_post_cache( $id ) { $GLOBALS['evicted'][ (int) $id ]['post'] = true; }
function wc_get_order( $id ) {
	$id = (int) $id;
	if ( isset( $GLOBALS['cache'][ $id ] ) ) {
		$layers = empty( $GLOBALS['data_caching'] ) ? array( 'post', 'order_cache' ) : array( 'post', 'order_cache', 'data_row', 'data_meta' );
		if ( array() !== array_diff( $layers, array_keys( $GLOBALS['evicted'][ $id ] ?? array() ) ) ) {
			return $GLOBALS['cache'][ $id ];
		}
	}
	if ( ! isset( $GLOBALS['storage'][ $id ] ) ) {
		return false;
	}
	$GLOBALS['evicted'][ $id ] = array();
	$copy = clone $GLOBALS['storage'][ $id ];
	// The posts store keeps an order's meta in its own object cache, which clean_post_cache()
	// leaves alone: a re-read serves the meta this request first loaded until read_meta_data( true ).
	if ( isset( $GLOBALS['meta_cache'][ $id ] ) ) {
		$copy->meta = $GLOBALS['meta_cache'][ $id ];
	} else {
		$GLOBALS['meta_cache'][ $id ] = $copy->meta;
	}
	return $GLOBALS['cache'][ $id ] = $copy;
}
// The adoption snapshot loads (and so caches) the PENDING attempts; then another request
// may complete one before this request reads it again.
function wc_get_orders( $args ) {
	if ( 'PENDING' !== ( $args['meta_value'] ?? '' ) ) {
		return array();
	}
	$orders = array( wc_get_order( 42 ) );
	if ( $GLOBALS['after_snapshot'] ) { ( $GLOBALS['after_snapshot'] )(); }
	return $orders;
}

class WC_Order {
	public $meta = array( '_sumup_reader_id' => 'rdr_a', '_sumup_checkout_status' => 'PAID', '_sumup_attempt_started' => 1700000000 );
	public $txn = 'ctx_1'; public $paid = false; public $method = ''; public $title = ''; public $stamped = 0;
	public function get_id() { return 42; }
	public function get_meta( $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
	public function read_meta_data( $force = false ) { if ( $force ) { $GLOBALS['meta_cache'][42] = $this->meta = $GLOBALS['storage'][42]->meta; } }
	public function get_transaction_id() { return $this->txn; }
	public function get_total() { return '12.50'; }
	public function get_currency() { return 'EUR'; }
	public function is_paid() { return $this->paid; }
	public function needs_payment() { return ! $this->paid; }
	public function get_payment_method() { return $this->method; }
	public function get_payment_method_title() { return $this->title; }
	public function set_payment_method( $method ) { $this->method = $method; $this->stamped++; }
	public function set_payment_method_title( $title ) { $this->title = $title; }
	// Every completion is counted, whichever copy of the order it runs on, with the method the order had.
	public function payment_complete( $txn = '' ) { $GLOBALS['completions'][] = array( $txn, $this->method, $this->title ); $this->paid = true; return true; }
	public function add_order_note( $note ) {}
	public function save() { $GLOBALS['storage'][42] = clone $this; }
}

$handler = new class() extends WCPOS\WooCommercePOS\SumUpTerminal\AjaxHandler {
	public function __construct() {}
	protected function lookup_transaction( string $client_id ) { return array( 'client_transaction_id' => 'ctx_1', 'status' => 'SUCCESSFUL' ); }
};

function reset_request( bool $data_caching, bool $row_delete_result = true ) {
	$GLOBALS['options']           = array();
	$GLOBALS['storage']           = array( 42 => new WC_Order() );
	$GLOBALS['cache']             = array();
	$GLOBALS['evicted']           = array();
	$GLOBALS['meta_cache']        = array();
	$GLOBALS['completions']       = array();
	$GLOBALS['adopted']           = array();
	$GLOBALS['after_snapshot']    = null;
	$GLOBALS['data_caching']      = $data_caching;
	$GLOBALS['row_delete_result'] = $row_delete_result;
}

$another_request_completes = static function () {
	$GLOBALS['storage'][42]->paid = true;
};

foreach ( array( 'posts or HPOS' => array( false, true ), 'HPOS data caching' => array( true, true ), 'HPOS data caching, row entry expired' => array( true, false ) ) as $label => $caching ) {
	// 1. The sweep in the request that cached the order: a webhook completed it meanwhile.
	reset_request( $caching[0], $caching[1] );
	wc_get_order( 42 );
	$another_request_completes();
	$result = Legacy_Adoption::complete_recorded( 42, $handler );
	expect( array() === $GLOBALS['completions'] && false === $result, $label . ': a recorded success completed by another request is not completed again from this request\'s cached copy' );

	// 2. The adoption pass in the request that took the snapshot: the order was paid meanwhile.
	reset_request( $caching[0], $caching[1] );
	$GLOBALS['storage'][42]->meta['_sumup_checkout_status'] = 'PENDING';
	$GLOBALS['after_snapshot'] = $another_request_completes;
	Legacy_Adoption::upgrade();
	expect( array() === $GLOBALS['adopted'], $label . ': an attempt paid after the snapshot is not adopted from the cached copy' );
}

// 2b. Posts store: after the snapshot another request records the attempt as failed (meta only;
//     the order still needs payment). The read under the lock sees the new meta, so it is not adopted.
reset_request( false );
$GLOBALS['storage'][42]->meta['_sumup_checkout_status'] = 'PENDING';
$GLOBALS['after_snapshot'] = static function () { $GLOBALS['storage'][42]->meta['_sumup_checkout_status'] = 'FAILED'; };
Legacy_Adoption::upgrade();
expect( array() === $GLOBALS['adopted'], 'posts store: the read under the lock re-reads the meta another request wrote after the snapshot' );

// 3. Storage still unpaid: the reads under the lock find it, so the pass adopts the attempt and
//    the sweep completes a recorded success, once.
reset_request( false );
$GLOBALS['storage'][42]->meta['_sumup_checkout_status'] = 'PENDING';
Legacy_Adoption::upgrade();
expect( array( 42 ) === $GLOBALS['adopted'], 'an attempt still waiting for payment is adopted' );

// 4. A completed recorded success is put on the SumUp gateway before payment_complete(), with
//    the default title when none is saved.
reset_request( false );
$GLOBALS['storage'][42]->method = 'cod'; $GLOBALS['storage'][42]->title = 'Cash on delivery';
expect( true === Legacy_Adoption::complete_recorded( 42, $handler ), 'a recorded success SumUp confirms is completed' );
expect( array( array( 'ctx_1', Settings::GATEWAY_ID, 'SumUp Terminal' ) ) === $GLOBALS['completions'], 'the order is completed once, on the SumUp gateway, titled "SumUp Terminal" when no title is saved' );

// 5. The saved gateway title is used.
reset_request( false );
$GLOBALS['options']['woocommerce_sumup_terminal_for_woocommerce_settings'] = array( 'title' => 'Card (SumUp)' );
Legacy_Adoption::complete_recorded( 42, $handler );
expect( array( array( 'ctx_1', Settings::GATEWAY_ID, 'Card (SumUp)' ) ) === $GLOBALS['completions'], 'the order takes the saved gateway title' );

// 6. An order already on the gateway with a title keeps it.
reset_request( false );
$GLOBALS['options']['woocommerce_sumup_terminal_for_woocommerce_settings'] = array( 'title' => 'Card (SumUp)' );
$GLOBALS['storage'][42]->method = Settings::GATEWAY_ID; $GLOBALS['storage'][42]->title = 'SumUp card';
Legacy_Adoption::complete_recorded( 42, $handler );
expect( array( array( 'ctx_1', Settings::GATEWAY_ID, 'SumUp card' ) ) === $GLOBALS['completions'] && 0 === $GLOBALS['cache'][42]->stamped, 'an order already on the SumUp gateway with a title is not stamped again' );

echo "PASS: a legacy completion reads the order from storage and claims the SumUp gateway.\n";
}
