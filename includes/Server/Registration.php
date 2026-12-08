<?php
/**
 * Registration for Pro server checkout.
 *
 * @package WCPOS\WooCommercePOS\SumUpTerminal
 */

namespace WCPOS\WooCommercePOS\SumUpTerminal\Server;

use WCPOS\WooCommercePOS\SumUpTerminal\Settings;

/** Register the server and device providers with Pro. */
final class Registration {
	// First Pro release the extension runs on: the shared payments base and the order-pay panel (2.0.0),
	// wcpos_pro_complete_order(), wcpos_pro_save_reader_settings() and Free's public Ledger::fresh() (2.0.9).
	public const REQUIRED_PRO_VERSION = '2.0.9';
	/** Whether this request registered the provider.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/** Check Pro before autoloading the adapter or its parent. */
	public static function pro_supported(): bool {
		return function_exists( 'wcpos_pro_register_server_provider' ) && function_exists( 'wcpos_pro_requires' ) && wcpos_pro_requires( self::REQUIRED_PRO_VERSION );
	}

	/** Register once after Pro public functions load. */
	public static function register(): bool {
		if ( ! self::pro_supported() ) {
			return false;
		}
		if ( ! self::$registered ) {
			wcpos_pro_register_server_provider( Settings::GATEWAY_ID, SumUp_Server_Provider::class );
			if ( function_exists( 'wcpos_pro_register_device_provider' ) ) {
				wcpos_pro_register_device_provider( Settings::GATEWAY_ID, SumUp_Device_Provider::class );
			}
			// Both adapters stay registered to refund their own earlier rows. After Pro's server-first
			// answer at priority 10, offer tills only the connection the store allows for payment.
			add_filter(
				'wcpos_payment_method_capture_modes',
				static function ( $mode_keys, $gateway ) {
					if ( ! $gateway instanceof \WC_Payment_Gateway || Settings::GATEWAY_ID !== $gateway->id ) {
						return $mode_keys;
					}
					$connection = Settings::get_wcpos_connection();
					$allowed    = array_values(
						array_filter(
							(array) $mode_keys,
							static function ( $mode_key ) use ( $connection ): bool {
								return is_string( $mode_key ) && explode( ':', $mode_key, 2 )[0] === $connection;
							}
						)
					);
					// An empty set makes Free fall back to webview; with no match, keep the modes as offered.
					return $allowed ? $allowed : $mode_keys;
				},
				20,
				2
			);
			self::$registered = true;
		}
		return true;
	}
}
