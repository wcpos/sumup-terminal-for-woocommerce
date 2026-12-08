<?php
// phpcs:ignoreFile
// Once, after Pro has loaded, the gateway's reader choices seed WooCommerce POS through Pro's
// writer in seed mode (missing keys only); the flag stops a second seed.
require_once __DIR__ . '/stubs/pos-reader-settings.php';
use WCPOS\WooCommercePOS\SumUpTerminal\Settings;
use WCPOS\WooCommercePOS\SumUpTerminal\Server\Pos_Reader_Settings;
define( 'ABSPATH', __DIR__ );
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function plugin_dir_url( $file ) { return 'https://shop.example/plugins/sumup/'; }
function register_activation_hook( $file, $callback ) {}
require_once __DIR__ . '/../../sumup-terminal-for-woocommerce.php';
$callback = array( Pos_Reader_Settings::class, 'migrate_once' );
expect( in_array( $callback, $GLOBALS['hooks']['plugins_loaded'][31], true ), 'migration hooked after the gate' );
enable_pro();
$GLOBALS['reader_saves'] = array();
$GLOBALS['options']['woocommerce_' . Settings::GATEWAY_ID . '_settings'] = array( 'default_reader' => 'one', 'allowed_readers' => array( 'one' ), 'lock_to_default' => 'yes' );
call_user_func( $callback );
expect( array( array( Settings::GATEWAY_ID, array( 'default_reader' => 'one', 'allowed_readers' => array( 'one' ), 'lock_to_default' => true ), false ) ) === $GLOBALS['reader_saves'], 'migration hands the choices to Pro\'s writer in seed mode' );
expect( SUTWC_VERSION === get_option( Pos_Reader_Settings::MIGRATED_OPTION ), 'migration flag stores plugin version' );
$GLOBALS['options']['woocommerce_' . Settings::GATEWAY_ID . '_settings']['default_reader'] = 'changed';
Pos_Reader_Settings::migrate_once();
expect( 1 === count( $GLOBALS['reader_saves'] ), 'second migration does not write' );
echo "pos-reader-migration ok\n";
