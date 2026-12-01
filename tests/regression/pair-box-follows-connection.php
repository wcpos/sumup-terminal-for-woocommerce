<?php
// phpcs:ignoreFile
require_once __DIR__ . '/stubs/pos-reader-settings.php';

use WCPOS\WooCommercePOS\SumUpTerminal\Settings;

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
}

$setting = 'woocommerce_' . Settings::GATEWAY_ID . '_settings';
$options[ $setting ]['wcpos_connection'] = 'server';
list( $gateway ) = settings_gateway( array() );
$status_html = new ReflectionMethod( $gateway, 'get_reader_status_html' );
if ( PHP_VERSION_ID < 80100 ) { $status_html->setAccessible( true ); }
expect( false !== strpos( $status_html->invoke( $gateway ), 'sumup-pair-reader-form' ), 'cloud shows the pairing form when no readers are configured' );
$options[ $setting ]['wcpos_connection'] = 'device';
expect( false === strpos( $status_html->invoke( $gateway ), 'sumup-pair-reader-form' ), 'Bluetooth does not show the cloud pairing form' );
echo "pair-box-follows-connection ok\n";
