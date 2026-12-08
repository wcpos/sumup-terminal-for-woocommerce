<?php
/**
 * Mirror gateway reader choices into WooCommerce POS settings.
 *
 * @package WCPOS\WooCommercePOS\SumUpTerminal
 */

namespace WCPOS\WooCommercePOS\SumUpTerminal\Server;

use WCPOS\WooCommercePOS\SumUpTerminal\Settings;

/** Gateway settings are the source; POS settings are the mirror. */
final class Pos_Reader_Settings {
	/** Version recorded after the one-time seed. */
	public const MIGRATED_OPTION = 'sutwc_pos_reader_settings_migrated';

	/** Seed missing POS choices once, after Pro has loaded. */
	public static function migrate_once(): void {
		if ( ! Registration::pro_supported() || get_option( self::MIGRATED_OPTION ) ) {
			return;
		}
		self::mirror( Settings::get_gateway_settings(), false );
		update_option( self::MIGRATED_OPTION, SUTWC_VERSION, false );
	}

	/**
	 * Mirror saved choices through Pro's writer, which merges them into Free's gateway settings
	 * (sanitized, so empty and non-string reader ids are dropped) without touching unrelated ones.
	 *
	 * @param array $settings  Saved gateway options.
	 * @param bool  $overwrite Replace existing POS reader choices on explicit save.
	 */
	public static function mirror( array $settings, bool $overwrite = true ): void {
		if ( ! Registration::pro_supported() ) {
			return;
		}
		$default = (string) ( $settings['default_reader'] ?? '' );
		wcpos_pro_save_reader_settings(
			Settings::GATEWAY_ID,
			array(
				'default_reader'  => $default,
				'allowed_readers' => (array) ( $settings['allowed_readers'] ?? array() ),
				'lock_to_default' => '' !== $default && 'yes' === ( $settings['lock_to_default'] ?? 'no' ),
			),
			$overwrite
		);
	}
}
