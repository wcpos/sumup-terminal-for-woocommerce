<?php
// phpcs:ignoreFile
$GLOBALS['without_device_contract'] = in_array( 'without-device', $argv, true );
require_once __DIR__ . '/stubs/pos-reader-settings.php';
use WCPOS\WooCommercePOS\SumUpTerminal\Server\Registration;
use WCPOS\WooCommercePOS\SumUpTerminal\Server\SumUp_Server_Provider;
use WCPOS\WooCommercePOS\SumUpTerminal\Server\SumUp_Device_Provider;
use WCPOS\WooCommercePOS\SumUpTerminal\Settings;
function wcpos_pro_requires( $version ) { return true; }
function wcpos_pro_register_server_provider( $gateway, $class ) { $GLOBALS['registered'][] = array( $gateway, $class ); }
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ][ $priority ][] = $callback; }
}
expect( method_exists( Settings::class, 'get_wcpos_connection' ), 'connection setting is missing' );
$registration = new ReflectionProperty( Registration::class, 'registered' );
if ( PHP_VERSION_ID < 80100 ) { $registration->setAccessible( true ); }
// Nothing saved means the cloud: Bluetooth hides the tile on a web or desktop till (first physical Solo run, 2026-10-05).
foreach ( array( array( array(), 'server' ), array( array( 'default_reader' => 'solo' ), 'server' ), array( array( 'default_reader' => '' ), 'server' ), array( array( 'wcpos_connection' => 'device', 'default_reader' => 'solo' ), 'device' ), array( array( 'wcpos_connection' => 'device' ), 'device' ), array( array( 'wcpos_connection' => 'server' ), 'server' ) ) as $case ) {
	$options['woocommerce_' . Settings::GATEWAY_ID . '_settings'] = $case[0];
	$before = $options;
	expect( $case[1] === Settings::get_wcpos_connection(), 'explicit choice wins; nothing saved is the cloud' );
	list( $gateway ) = settings_gateway();
	$field = $gateway->form_fields['wcpos_connection'];
	expect( 'select' === $field['type'] && 'POS connection' === $field['title'] && $case[1] === $field['default'], 'connection field uses same default as registration' );
	expect( array( 'device', 'server' ) === array_keys( $field['options'] ) && '' !== $field['description'], 'both connection modes offered' );
	$registered = array(); $device_registered = array();
	$registration->setValue( null, false );
	expect( Registration::register() && Registration::register(), 'registration succeeds repeatedly' );
	expect( array( array( Settings::GATEWAY_ID, SumUp_Server_Provider::class ) ) === $registered, 'server always registered exactly once' );
	$expected = $GLOBALS['without_device_contract'] ? array() : array( array( Settings::GATEWAY_ID, SumUp_Device_Provider::class ) );
	expect( $expected === $device_registered, 'device registered exactly once whenever the contract is available, whatever the connection' );
	expect( $before === $options, 'mode selection performs no migrations or option writes' );
}
echo "server-device-registration ok\n";
