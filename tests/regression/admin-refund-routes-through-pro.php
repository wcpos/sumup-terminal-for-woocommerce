<?php
// phpcs:ignoreFile
// A refund issued from the WooCommerce order screen goes through Pro's shared order-pay refund,
// as the six sibling extensions do: the gateway declares `refunds`, and process_refund() hands
// Pro the loaded order, the amount and the reason untouched and returns Pro's answer.

namespace WCPOS\WooCommercePOS\SumUpTerminal\Services {
	class ProfileService { public function __construct( $key ) {} }
	class ReaderService {
		public function __construct( $key ) {}
		public function set_profile_service( $profile ) {}
	}
}

namespace {
	function expect( $condition, $message ) {
		if ( ! $condition ) {
			fwrite( STDERR, $message . "\n" );
			exit( 1 );
		}
	}

	function __( $text ) { return $text; }
	function is_admin() { return false; }
	function add_action() {}
	function get_option( $key, $default = false ) { return $default; }
	function wc_get_order( $order_id ) { return 42 === $order_id ? $GLOBALS['order'] : false; }

	// Pro's signature (woocommerce-pos-pro includes/wcpos-pro-functions.php): the order is typed.
	function wcpos_pro_order_pay_refund( \WC_Order $order, $amount, string $reason = '' ) {
		$GLOBALS['pro_calls'][] = array( $order, $amount, $reason );
		return $GLOBALS['pro_answer'];
	}

	class WC_Order {}
	class WP_Error {
		public $code;
		public function __construct( $code = '' ) { $this->code = $code; }
	}
	// WooCommerce's base: no refunds declared, and process_refund() refuses.
	class WC_Payment_Gateway {
		public $id;
		public $method_title;
		public $method_description;
		public $form_fields;
		public $title;
		public $description;
		public $supports = array( 'products' );
		public $settings = array();
		public function init_settings() {}
		public function get_option( $key ) { return $this->settings[ $key ] ?? ''; }
		public function supports( $feature ) { return in_array( $feature, $this->supports, true ); }
		public function process_refund( $order_id, $amount = null, $reason = '' ) { return false; }
	}

	require_once __DIR__ . '/../../includes/Abstracts/SumUpErrorHandler.php';
	require_once __DIR__ . '/../../includes/Settings.php';
	require_once __DIR__ . '/../../includes/Gateway.php';

	$gateway = new WCPOS\WooCommercePOS\SumUpTerminal\Gateway();
	expect( $gateway->supports( 'refunds' ), 'the gateway declares refunds, so WooCommerce offers "Refund via SumUp"' );
	expect( $gateway->supports( 'products' ), 'the gateway still declares products' );

	$GLOBALS['order']      = new WC_Order();
	$GLOBALS['pro_calls']  = array();
	$GLOBALS['pro_answer'] = true;
	expect( true === $gateway->process_refund( 42, '5.00', 'Damaged' ), 'a refund Pro made returns true' );
	expect( array( array( $GLOBALS['order'], '5.00', 'Damaged' ) ) === $GLOBALS['pro_calls'], 'Pro receives the loaded order, the amount and the reason untouched' );

	$GLOBALS['pro_calls']  = array();
	$GLOBALS['pro_answer'] = new WP_Error( 'wcpos_refund_failed' );
	expect( $GLOBALS['pro_answer'] === $gateway->process_refund( 42, '5.00', '' ), 'a refusal from Pro comes back as its WP_Error, which WooCommerce shows' );

	// Pro, not the gateway, judges the amount: a zero or unparsed amount reaches it as given.
	foreach ( array( '0', null, 'abc' ) as $amount ) {
		$GLOBALS['pro_calls']  = array();
		$GLOBALS['pro_answer'] = new WP_Error( 'wcpos_refund_not_allocatable' );
		expect( $GLOBALS['pro_answer'] === $gateway->process_refund( 42, $amount ), 'an amount of ' . var_export( $amount, true ) . ' is Pro\'s to refuse' );
		expect( array( array( $GLOBALS['order'], $amount, '' ) ) === $GLOBALS['pro_calls'], 'an amount of ' . var_export( $amount, true ) . ' reaches Pro as given' );
	}

	// WooCommerce calls process_refund() only from wc_refund_payment() with a loaded order. As in
	// Windcave and Mercado Pago, an id with no order fails at Pro's typed signature: nothing is refunded.
	$GLOBALS['pro_calls'] = array();
	$threw = false;
	try {
		$gateway->process_refund( 7, '5.00' );
	} catch ( \TypeError $e ) {
		$threw = true;
	}
	expect( $threw && array() === $GLOBALS['pro_calls'], 'a missing order never reaches Pro\'s refund' );

	echo "PASS: an admin refund routes through Pro's order-pay refund.\n";
}
