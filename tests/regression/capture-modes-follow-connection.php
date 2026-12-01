<?php
// phpcs:ignoreFile
$GLOBALS['without_device_contract'] = in_array( 'without-device', $argv, true );
require_once __DIR__ . '/stubs/pos-reader-settings.php';

use WCPOS\WooCommercePOS\SumUpTerminal\Server\Registration;
use WCPOS\WooCommercePOS\SumUpTerminal\Settings;

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $cb, $priority = 10, $args = 1 ) {
		$GLOBALS['filters'][ $hook ][ $priority ][] = array( $cb, $args );
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		$priorities = $GLOBALS['filters'][ $hook ] ?? array();
		ksort( $priorities );
		foreach ( $priorities as $callbacks ) {
			foreach ( $callbacks as list( $callback, $accepted_args ) ) {
				$value = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted_args ) );
			}
		}
		return $value;
	}
}

enable_pro();
$hook = 'wcpos_payment_method_capture_modes';
$setting = 'woocommerce_' . Settings::GATEWAY_ID . '_settings';
$gateway = new WC_Payment_Gateway();
$gateway->id = Settings::GATEWAY_ID;
$options[ $setting ]['wcpos_connection'] = 'device';

// Mirrors woocommerce-pos-pro includes/Init.php: server first, then device if supported.
add_filter( $hook, static function () {
	return $GLOBALS['without_device_contract'] ? array( 'server' ) : array( 'server', 'device' );
}, 10 );
expect( Registration::register() && Registration::register(), 'registration succeeds repeatedly' );
$later_callbacks = array();
foreach ( $filters[ $hook ] as $priority => $callbacks ) {
	if ( $priority > 10 ) {
		$later_callbacks = array_merge( $later_callbacks, $callbacks );
	}
}
expect( 1 === count( $later_callbacks ), 'SumUp must register exactly one capture modes callback after Pro' );

if ( $GLOBALS['without_device_contract'] ) {
	expect( 'server' === Settings::get_wcpos_connection(), 'old Pro reads a saved device connection as server' );
	expect( empty( $GLOBALS['device_registered'] ), 'old Pro does not register a device provider' );
	expect( array( 'server' ) === apply_filters( $hook, array( 'server' ), $gateway ), 'old Pro keeps its server mode' );
} else {
	$modes = apply_filters( $hook, array( 'server' ), $gateway );
	expect( array( 'device' ) === $modes && 'device' === $modes[0], 'Bluetooth offers only device as the primary mode' );
	$options[ $setting ]['wcpos_connection'] = 'server';
	expect( array( 'server' ) === apply_filters( $hook, array( 'server' ), $gateway ), 'cloud offers only server' );
	unset( $options[ $setting ] );
	expect( array( 'server' ) === apply_filters( $hook, array( 'server' ), $gateway ), 'nothing saved offers only server' );

	$other_gateway = new WC_Payment_Gateway();
	$other_gateway->id = 'other';
	expect( array( 'server', 'device' ) === apply_filters( $hook, array( 'server' ), $other_gateway ), 'other gateway keeps both modes' );
	$sumup_callback = $later_callbacks[0][0];
	expect( array( 'server', 'device' ) === $sumup_callback( array( 'server', 'device' ), null ), 'non-gateway keeps its input' );

	$options[ $setting ]['wcpos_connection'] = 'device';
	expect( array( 'server' ) === $sumup_callback( array( 'server' ), $gateway ), 'Bluetooth keeps the offered server mode when device is absent' );
	$options[ $setting ]['wcpos_connection'] = 'bogus';
	expect( array( 'server', 'device' ) === $sumup_callback( array( 'server', 'device' ), $gateway ), 'unknown connection keeps both offered modes' );

	add_filter( $hook, static function () { return array( 'server:sumup', 'device:sumup' ); }, 10 );
	$options[ $setting ]['wcpos_connection'] = 'device';
	expect( array( 'device:sumup' ) === apply_filters( $hook, array( 'server' ), $gateway ), 'Bluetooth preserves its provider-scoped key' );

	passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' without-device', $code );
	expect( 0 === $code, 'without-device subprocess must pass' );
}
echo "capture-modes-follow-connection ok\n";
