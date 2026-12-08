<?php
// phpcs:ignoreFile
// A gateway save mirrors the reader choices into WooCommerce POS through Pro's writer
// (wcpos_pro_save_reader_settings(), stubbed in stubs/pos-reader-settings.php), which merges them
// into Free's gateway settings; without Pro nothing is mirrored.
require_once __DIR__ . '/stubs/pos-reader-settings.php';
use WCPOS\WooCommercePOS\SumUpTerminal\Settings;
use WCPOS\WooCommercePOS\SumUpTerminal\Server\Pos_Reader_Settings;
$_GET['section'] = Settings::GATEWAY_ID;
$option = 'woocommerce_pos_settings_payment_gateways';
$GLOBALS['reader_saves'] = array();
$GLOBALS['posted'] = array( 'api_key' => 'test', 'default_reader' => 'one', 'allowed_readers' => array( 'one', 'two' ), 'lock_to_default' => 'yes' );
list( $gateway ) = settings_gateway();
expect( 'text' === $gateway->form_fields['default_reader']['type'], 'fields available without Pro' );
expect( $gateway->process_admin_options(), 'gateway saves without Pro' );
expect( 'one' === Settings::get_gateway_settings()['default_reader'] && ! isset( $GLOBALS['options'][ $option ] ), 'no Pro writes only gateway settings' );
expect( class_exists( Pos_Reader_Settings::class ), 'mirror class exists' );
$before = $GLOBALS['options'];
Pos_Reader_Settings::mirror( Settings::get_gateway_settings() );
Pos_Reader_Settings::migrate_once();
expect( $before === $GLOBALS['options'] && array() === $GLOBALS['reader_saves'], 'mirror and migration do not write without Pro' );
enable_pro();
list( $gateway ) = settings_gateway();
expect( $gateway->process_admin_options(), 'parent save result retained' );
expect( array( array( Settings::GATEWAY_ID, array( 'default_reader' => 'one', 'allowed_readers' => array( 'one', 'two' ), 'lock_to_default' => true ), true ) ) === $GLOBALS['reader_saves'], 'a save hands the reader choices to Pro\'s writer, replacing the stored ones' );
expect( ! isset( $GLOBALS['options'][ $option ] ), 'the extension no longer writes Free\'s gateway settings option itself' );
$GLOBALS['reader_saves'] = array();
$GLOBALS['posted']['default_reader'] = '';
$GLOBALS['posted']['allowed_readers'] = array( 'two' );
$gateway->process_admin_options();
expect( array( 'default_reader' => '', 'allowed_readers' => array( 'two' ), 'lock_to_default' => false ) === $GLOBALS['reader_saves'][0][1], 'a lock with no default reader is mirrored as no lock' );
$GLOBALS['reader_saves'] = array();
$GLOBALS['posted']['allowed_readers'] = array();
$gateway->process_admin_options();
expect( array() === $GLOBALS['reader_saves'][0][1]['allowed_readers'], 'an explicit empty selection is mirrored as empty' );
$GLOBALS['pro'] = false;
$GLOBALS['reader_saves'] = array();
$GLOBALS['posted']['default_reader'] = 'different';
$gateway->process_admin_options();
expect( array() === $GLOBALS['reader_saves'], 'unsupported Pro does not mirror save' );
echo "pos-reader-mirror ok\n";
