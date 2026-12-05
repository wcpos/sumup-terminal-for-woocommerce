<?php
/**
 * SumUp Terminal gateway
 * Handles the gateway for SumUp Terminal.
 *
 * @package WCPOS\WooCommercePOS\SumUpTerminal
 */

namespace WCPOS\WooCommercePOS\SumUpTerminal;

use WC_Payment_Gateway;

use WCPOS\WooCommercePOS\SumUpTerminal\Services\ProfileService;
use WCPOS\WooCommercePOS\SumUpTerminal\Services\ReaderService;
use WCPOS\WooCommercePOS\SumUpTerminal\Services\SdkAvailability;

/**
 * Class SumUpTerminalGateway.
 */
class Gateway extends WC_Payment_Gateway {
	use Abstracts\SumUpErrorHandler; // Include the SumUp error handler trait.

	/** The WCPOS app's Android package and iOS bundle ID; SumUp accepts an affiliate key only from an app listed among its Application identifiers. */
	const WCPOS_APP_ID = 'com.wcpos.main';

	/**
	 * The SumUp API Key.
	 *
	 * @var string The SumUp API Key.
	 */
	protected $api_key;

	/**
	 * The profile service instance.
	 *
	 * @var ProfileService The profile service instance.
	 */
	private $profile_service;

	/**
	 * The reader service instance.
	 *
	 * @var ReaderService The reader service instance.
	 */
	private $reader_service;

	/**
	 * Constructor for the gateway.
	 */
	public function __construct() {
		$this->id                 = 'sumup_terminal_for_woocommerce';
		$this->method_title       = __( 'SumUp Terminal', 'sumup-terminal-for-woocommerce' );
		$this->method_description = __( 'Accept in-person payments using SumUp Terminal.', 'sumup-terminal-for-woocommerce' );
		$this->supports           = array( 'products', 'refunds' );

		// Load gateway settings.
		$this->init_settings();
		$this->api_key     = $this->get_option( 'api_key' );

		// Initialize services before form fields (needed for connection status check).
		$this->init_services();

		$this->init_form_fields();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );

		// Save settings hook.
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		// Enqueue admin scripts; the order-pay page is Pro's panel and brings its own.
		if ( is_admin() ) {
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
		}
	}

	/**
	 * Get the profile service.
	 *
	 * @return ProfileService
	 */
	public function get_profile_service() {
		return $this->profile_service;
	}

	/**
	 * Get the reader service.
	 *
	 * @return ReaderService
	 */
	public function get_reader_service() {
		return $this->reader_service;
	}

	/**
	 * Initialize gateway form fields.
	 */
	public function init_form_fields(): void {
		$this->form_fields = array(
			'title' => array(
				'title'       => __( 'Title', 'sumup-terminal-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'The title displayed to customers during checkout.', 'sumup-terminal-for-woocommerce' ),
				'default'     => __( 'SumUp Terminal', 'sumup-terminal-for-woocommerce' ),
			),
			'description' => array(
				'title'       => __( 'Description', 'sumup-terminal-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'The description displayed to customers during checkout.', 'sumup-terminal-for-woocommerce' ),
				'default'     => __( 'Pay in person using SumUp Terminal.', 'sumup-terminal-for-woocommerce' ),
			),
			'api_key' => array(
				'title'             => __( 'SumUp API Key', 'sumup-terminal-for-woocommerce' ),
				'type'              => 'password',
				'description'       => __( 'Your SumUp API Key from the Developer Portal.', 'sumup-terminal-for-woocommerce' ),
				'default'           => '',
				'custom_attributes' => array(
					'id' => 'api_key',
				),
			),
			'affiliate_app_id' => array(
				'title' => __( 'Affiliate App ID', 'sumup-terminal-for-woocommerce' ),
				'type' => 'text',
				'description' => sprintf(
					/* translators: %s: the WCPOS app identifier. */
					__( 'For Solo over the cloud, enter one of the Application identifiers listed on your key in <a href="https://developer.sumup.com/tools/authorization/affiliate-keys/">SumUp Affiliate Keys</a>. For a Bluetooth reader, that key must also list %s, the WCPOS app.', 'sumup-terminal-for-woocommerce' ),
					'<code>' . self::WCPOS_APP_ID . '</code>'
				),
				'default' => '',
			),
			'affiliate_key' => array(
				'title' => __( 'Affiliate Key', 'sumup-terminal-for-woocommerce' ),
				'type' => 'password',
				'description' => sprintf(
					/* translators: %s: the WCPOS app identifier. */
					__( 'Required for Bluetooth readers (the POS app starts SumUp\'s SDK with it); optional for Solo over the cloud. Enter a key from <a href="https://developer.sumup.com/tools/authorization/affiliate-keys/">SumUp Affiliate Keys</a>. For Bluetooth readers, the key\'s Application identifiers must include %s, or signing in to SumUp in the app fails.', 'sumup-terminal-for-woocommerce' ),
					'<code>' . self::WCPOS_APP_ID . '</code>'
				),
				'default' => '',
			),
			'wcpos_connection' => array(
				'title' => __( 'POS connection', 'sumup-terminal-for-woocommerce' ),
				'type' => 'select',
				// The Bluetooth option needs Pro's device contract; an older Pro only offers the cloud path.
				'options' => array_filter(
					array(
						'device' => Settings::device_mode_available() ? __( 'Bluetooth reader (the POS app drives the reader: Solo Lite, Solo, Air)', 'sumup-terminal-for-woocommerce' ) : null,
						'server' => __( 'Solo over the cloud (the store drives the reader)', 'sumup-terminal-for-woocommerce' ),
					)
				),
				'default' => Settings::get_wcpos_connection(),
				'description' => __( 'Choose whether the POS app connects by Bluetooth or the store connects to a Solo over the cloud.', 'sumup-terminal-for-woocommerce' ),
			),
			'offline_payments' => array(
				'title' => __( 'Offline card payments', 'sumup-terminal-for-woocommerce' ),
				'type' => 'checkbox',
				'label' => __( 'Let a Bluetooth Solo or Solo Lite take card payments while the POS is offline.', 'sumup-terminal-for-woocommerce' ),
				'description' => sprintf(
					/* translators: %s: documentation URL. */
					__( 'Offline payments are approved by the reader and can be declined when they upload; your business carries that risk. SumUp must enable them on your account first. <a href="%s">Learn more</a>', 'sumup-terminal-for-woocommerce' ),
					'https://docs.wcpos.com/payment/gateways/sumup-terminal#offline-payments'
				),
				'default' => 'no',
			),
			'tip_on_reader' => array(
				'title' => __( 'Tips', 'sumup-terminal-for-woocommerce' ),
				'type' => 'checkbox',
				'label' => __( 'Ask for a tip on the reader', 'sumup-terminal-for-woocommerce' ),
				'description' => __( 'For Bluetooth readers only; a tip the customer adds is recorded on the order as a Tip line.', 'sumup-terminal-for-woocommerce' ),
				'default' => 'yes',
			),
			'default_reader' => $this->default_terminal_field(),
			'allowed_readers' => $this->enabled_terminals_field(),
			'lock_to_default' => array(
				'title'       => __( 'Lock terminal selection', 'sumup-terminal-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Cashiers cannot change the terminal at checkout.', 'sumup-terminal-for-woocommerce' ),
				'description' => __( 'Requires a default terminal.', 'sumup-terminal-for-woocommerce' ),
				'desc_tip'    => true,
				'default'     => 'no',
			),
			'show_payment_logs' => array(
				'title'       => __( 'Checkout debug logs', 'sumup-terminal-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Show detailed SumUp payment logs at checkout.', 'sumup-terminal-for-woocommerce' ),
				'description' => __( 'Off by default. Enable when gathering logs for support. Payment activity is always recorded in WooCommerce → Status → Logs.', 'sumup-terminal-for-woocommerce' ),
				'desc_tip'    => true,
				'default'     => 'no',
			),
		);
		if ( null === $this->form_fields['allowed_readers'] ) {
			unset( $this->form_fields['allowed_readers'] );
		}
	}

	/**
	 * Build the default terminal field, falling back to a saved text ID.
	 *
	 * @return array Field definition.
	 */
	private function default_terminal_field(): array {
		$options = $this->fetch_terminal_options();
		$field = array(
			'title'       => __( 'Default terminal', 'sumup-terminal-for-woocommerce' ),
			'type'        => null === $options ? 'text' : 'select',
			'description' => __( 'Terminal used by default at POS checkout.', 'sumup-terminal-for-woocommerce' ),
			'desc_tip'    => true,
			'default'     => '',
		);
		if ( null !== $options ) {
			$field['options'] = array( '' => __( '— Select a terminal —', 'sumup-terminal-for-woocommerce' ) ) + $options;
		}
		return $field;
	}

	/**
	 * Omit the multiselect on discovery failure so saves preserve its value.
	 *
	 * @return array|null Field definition or unavailable discovery.
	 */
	private function enabled_terminals_field(): ?array {
		$options = $this->fetch_terminal_options();
		if ( null === $options ) {
			return null;
		}
		return array(
			'title'       => __( 'Enabled terminals', 'sumup-terminal-for-woocommerce' ),
			'type'        => 'multiselect',
			'class'       => 'wc-enhanced-select',
			'options'     => $options,
			'default'     => array(),
			'description' => __( 'Limit POS terminal choices, or leave empty to allow all terminals.', 'sumup-terminal-for-woocommerce' ),
			'desc_tip'    => true,
		);
	}

	/**
	 * Request-local discovery result, including failure.
	 *
	 * @var array|null|false
	 */
	private $terminal_options_cache = false;

	/**
	 * Fetch the provider's reader choices only on this gateway's settings page.
	 *
	 * @return array|null Reader ID to label map, or unavailable discovery.
	 */
	private function fetch_terminal_options(): ?array {
		if ( false !== $this->terminal_options_cache ) {
			return $this->terminal_options_cache;
		}
		$this->terminal_options_cache = null;
		$section = isset( $_GET['section'] ) ? sanitize_text_field( wp_unslash( $_GET['section'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! is_admin() || wp_doing_ajax() || Settings::GATEWAY_ID !== $section || '' === Settings::api_key() || ! Server\Registration::pro_supported() ) {
			return null;
		}
		$cache_key = 'sutwc_terminal_choices_' . md5( Settings::api_key() );
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			$this->terminal_options_cache = $cached;
			return $cached;
		}
		$readers = ( new Server\SumUp_Server_Provider( $this->profile_service, $this->reader_service ) )->list_readers();
		if ( is_wp_error( $readers ) ) {
			return null;
		}
		$options = array();
		foreach ( $readers as $reader ) {
			$options[ $reader['id'] ] = sprintf( '%s (%s)', $reader['label'], $reader['id'] );
		}
		set_transient( $cache_key, $options, 5 * MINUTE_IN_SECONDS );
		$this->terminal_options_cache = $options;
		return $options;
	}

	/**
	 * SumUp Terminal is a POS gateway: it is offered on POS requests and on the order-pay page
	 * a POS user opens, never on the shop checkout. The saved `enabled` option is not consulted,
	 * so a site that once enabled web checkout does not keep it.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( empty( $this->api_key ) ) {
			return false;
		}
		if ( \function_exists( 'woocommerce_pos_request' ) && woocommerce_pos_request() ) {
			return true;
		}
		return \function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() && current_user_can( 'access_woocommerce_pos' );
	}

	/**
	 * Register the gateway with WooCommerce.
	 *
	 * @param array $methods Existing payment methods.
	 *
	 * @return array Updated payment methods.
	 */
	public static function register_gateway( $methods ) {
		$methods[] = __CLASS__;

		return $methods;
	}

	/**
	 * Output the settings in the admin area.
	 */
	public function admin_options(): void {
		parent::admin_options();

		echo wp_kses_post( $this->get_sdk_status_html() );
		$pos_checkout = __( 'Requires WooCommerce POS Pro 2.0.0 or newer.', 'sumup-terminal-for-woocommerce' );
		if ( Server\Registration::pro_supported() ) {
			/* translators: %s: result webhook URL pattern, with a payment row placeholder. */
			$pos_checkout = sprintf( __( 'Enabled — result webhook: %s', 'sumup-terminal-for-woocommerce' ), Server\SumUp_Server_Provider::webhook_url( '<row id>' ) );
		}
		echo '<table class="form-table"><tr><th>' . esc_html__( 'WooCommerce POS checkout', 'sumup-terminal-for-woocommerce' ) . '</th><td>' . esc_html( $pos_checkout ) . '</td></tr></table>';

		// Add Connection Status section outside of form fields.
		?>
		<table class="form-table">
			<tr valign="top">
				<th scope="row" class="titledesc">
					<label><?php esc_html_e( 'Connection Status', 'sumup-terminal-for-woocommerce' ); ?></label>
				</th>
				<td class="forminp">
					<?php echo $this->get_connection_status_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Status helpers escape dynamic content. ?>
				</td>
			</tr>
		</table>

		<!-- Add SumUp API Key Setup information section. -->
		<table class="form-table">
			<tr valign="top">
				<th scope="row" class="titledesc">
					<label><?php esc_html_e( 'SumUp API Setup', 'sumup-terminal-for-woocommerce' ); ?></label>
				</th>
				<td class="forminp">
					<p><?php esc_html_e( 'To connect your SumUp account, follow these simple steps:', 'sumup-terminal-for-woocommerce' ); ?></p>
					
					<h4><?php esc_html_e( 'Step 1: Get Your API Key', 'sumup-terminal-for-woocommerce' ); ?></h4>
					<ol style="margin-left: 20px;">
						<li><?php esc_html_e( 'Go to the SumUp Developer Portal', 'sumup-terminal-for-woocommerce' ); ?></li>
						<li><?php esc_html_e( 'Navigate to Account → API Keys', 'sumup-terminal-for-woocommerce' ); ?></li>
						<li><?php esc_html_e( 'Generate a new API key', 'sumup-terminal-for-woocommerce' ); ?></li>
						<li><?php esc_html_e( 'Copy and paste your API key into the field above', 'sumup-terminal-for-woocommerce' ); ?></li>
					</ol>
					
					<p>
						<a href="https://developer.sumup.com" target="_blank" class="button">
							<?php esc_html_e( 'SumUp Developer Portal', 'sumup-terminal-for-woocommerce' ); ?>
						</a>
					</p>
					
					<div style="background: #fff3cd; border: 1px solid #ffeaa7; padding: 10px; border-radius: 4px; margin-top: 10px;">
						<p><strong><?php esc_html_e( 'Testing vs Live:', 'sumup-terminal-for-woocommerce' ); ?></strong> 
							<?php esc_html_e( 'SumUp uses separate accounts for testing and live payments. Create a test account in the "Test Profiles" section for testing, then switch to your live account API key for production.', 'sumup-terminal-for-woocommerce' ); ?>
						</p>
					</div>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Output the descriptions for the gateway settings.
	 *
	 * @param array $data Data for the description.
	 *
	 * @return string
	 */
	public function get_description_html( $data ) {
		// Check if custom_attributes are set.
		if ( isset( $data['custom_attributes'] ) && isset( $data['custom_attributes']['id'] ) ) {
			switch ( $data['custom_attributes']['id'] ) {
				case 'api_key':
					return '<p class="description">' . $this->check_api_key_status() . '</p>';
			}
		}

		return parent::get_description_html( $data );
	}

	/**
	 * Process the payment.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return array Payment result or void on failure.
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( $order->is_paid() ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		// Pro's panel drives the leg and reads the ledger; it answers the form submit.
		return wcpos_pro_order_pay_process( $order );
	}

	/**
	 * Delegate refund identity and allocation to Pro.
	 *
	 * @param int         $order_id Order ID.
	 * @param string|null $amount Decimal refund amount.
	 * @param string      $reason Refund reason.
	 * @return true|\WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		return wcpos_pro_order_pay_refund( wc_get_order( $order_id ), $amount, $reason );
	}

	/**
	 * The POS order-pay page is Pro's shared panel; the gateway renders only its description.
	 */
	public function payment_fields(): void {
		global $wp;

		echo '<p>' . esc_html( $this->get_option( 'description' ) ) . '</p>';

		$order = wc_get_order( isset( $wp->query_vars['order-pay'] ) ? absint( $wp->query_vars['order-pay'] ) : 0 );
		if ( $order instanceof \WC_Order ) {
			wcpos_pro_order_pay_panel( $this, $order );
		}
	}

	/**
	 * Process admin options (override to reinitialize services when API key changes).
	 *
	 * @return bool
	 */
	public function process_admin_options() {
		$old_api_key = $this->api_key;
		$result      = parent::process_admin_options();
		Server\Pos_Reader_Settings::mirror( Settings::get_gateway_settings() );

		// Reload the API key and reinitialize services.
		$this->api_key = $this->get_option( 'api_key' );

		// Clear cache if API key changed.
		if ( $old_api_key !== $this->api_key && $this->profile_service ) {
			$this->profile_service->clear_cache();
		}

		$this->init_services();

		return $result;
	}

	/**
	 * Enqueue admin scripts for the gateway settings page.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_admin_scripts( $hook ): void {
		// Only load on WooCommerce settings pages.
		if ( 'woocommerce_page_wc-settings' !== $hook ) {
			return;
		}

		// Only load on payment gateways tab and our specific gateway.
		if ( ! isset( $_GET['tab'] ) || 'checkout' !== $_GET['tab'] ) {
			return;
		}

		if ( ! isset( $_GET['section'] ) || $_GET['section'] !== $this->id ) {
			return;
		}

		// Enqueue the admin script.
		wp_enqueue_script(
			'sumup-terminal-admin',
			SUTWC_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery' ),
			SUTWC_VERSION,
			true
		);

		// Localize script with data needed by JavaScript.
		wp_localize_script(
			'sumup-terminal-admin',
			'sumupAdminData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'sumup_admin_actions' ),
				'strings' => array(
					'confirmUnpair'   => __( 'Are you sure you want to unpair this reader?', 'sumup-terminal-for-woocommerce' ),
					'confirmWebhook'  => __( 'This will register a webhook with SumUp for payment notifications. Continue?', 'sumup-terminal-for-woocommerce' ),
					'unpairSuccess'   => __( 'Reader unpaired successfully!', 'sumup-terminal-for-woocommerce' ),
					'unpairFailed'    => __( 'Failed to unpair reader:', 'sumup-terminal-for-woocommerce' ),
					'webhookSuccess'  => __( 'Webhook configured successfully!', 'sumup-terminal-for-woocommerce' ),
					'webhookFailed'   => __( 'Failed to configure webhook:', 'sumup-terminal-for-woocommerce' ),
					'unknownError'    => __( 'Unknown error', 'sumup-terminal-for-woocommerce' ),
					'networkError'    => __( 'Network error occurred', 'sumup-terminal-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Initialize the SumUp services.
	 */
	private function init_services(): void {
		$this->profile_service = new ProfileService( $this->api_key );
		$this->reader_service  = new ReaderService( $this->api_key );

		// Set the profile service on the reader service for lazy merchant ID loading.
		$this->reader_service->set_profile_service( $this->profile_service );

		// Note: We no longer fetch merchant_code here to avoid unnecessary API calls.
		// The merchant_code will be fetched lazily when needed and cached.
	}

	/**
	 * Get the connection status HTML for display.
	 *
	 * @return string HTML for connection status.
	 */
	private function get_connection_status_html() {
		if ( empty( $this->api_key ) ) {
			return $this->render_status_card( 'error', __( 'API Key Required', 'sumup-terminal-for-woocommerce' ), __( 'Enter your SumUp API Key above to connect to SumUp.', 'sumup-terminal-for-woocommerce' ) );
		}

		// Get the profile once and use it for all checks (this will use caching).
		$profile = $this->profile_service->get_profile();

		if ( ! $profile ) {
			return $this->render_status_card( 'error', __( 'Connection Failed', 'sumup-terminal-for-woocommerce' ), __( 'Unable to connect to SumUp. Please check your API key.', 'sumup-terminal-for-woocommerce' ) );
		}

		// API key is valid, get detailed status.
		$html = '';

		// 1. API Connection Status.
		$html .= $this->render_status_card( 'success', __( 'Connected to SumUp', 'sumup-terminal-for-woocommerce' ), __( 'API key is valid and ready to process payments.', 'sumup-terminal-for-woocommerce' ) );

		// 2. Merchant Information (pass the profile to avoid another API call).
		try {
			$html .= $this->get_merchant_status_html( $profile );
		} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Preserve optional legacy diagnostics.
			// Silently continue if merchant info fails.
		}

		// 3. Reader Status.
		try {
			$html .= $this->get_reader_status_html();
		} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Preserve optional legacy diagnostics.
			// Silently continue if reader status fails.
		}

		return $html;
	}

	/**
	 * Get the SDK status HTML for display.
	 *
	 * @return string HTML for SDK status.
	 */
	private function get_sdk_status_html() {
		$type = SdkAvailability::is_sdk_available() ? 'success' : 'info';

		$html  = '<table class="form-table">';
		$html .= '<tr valign="top">';
		$html .= '<th scope="row" class="titledesc">';
		$html .= '<label>' . esc_html__( 'SumUp SDK Status', 'sumup-terminal-for-woocommerce' ) . '</label>';
		$html .= '</th>';
		$html .= '<td class="forminp">';
		$html .= $this->render_status_card( $type, __( 'Terminal API Client', 'sumup-terminal-for-woocommerce' ), SdkAvailability::get_status_message() );
		$html .= '</td>';
		$html .= '</tr>';
		$html .= '</table>';

		return $html;
	}

	/**
	 * Render a status card.
	 *
	 * @param string $type    Card type: 'success', 'error', 'warning', 'info'.
	 * @param string $title   Card title.
	 * @param string $message Card message.
	 * @param string $actions Optional actions HTML.
	 *
	 * @return string HTML for status card.
	 */
	private function render_status_card( $type, $title, $message, $actions = '' ) {
		$colors = array(
			'success' => array(
				'bg' => '#edfaef',
				'border' => '#00a32a',
				'icon' => '✓',
				'color' => '#00a32a',
			),
			'error'   => array(
				'bg' => '#fcf0f1',
				'border' => '#d63638',
				'icon' => '✗',
				'color' => '#d63638',
			),
			'warning' => array(
				'bg' => '#fff3cd',
				'border' => '#ffeaa7',
				'icon' => '⚠',
				'color' => '#856404',
			),
			'info'    => array(
				'bg' => '#e7f3ff',
				'border' => '#0073aa',
				'icon' => 'ℹ',
				'color' => '#0073aa',
			),
		);

		$style = $colors[ $type ] ?? $colors['info'];

		$html = '<div style="background: ' . $style['bg'] . '; border: 1px solid ' . $style['border'] . '; padding: 10px; border-radius: 4px; margin-top: 10px;">';
		$html .= '<p><strong><span style="color: ' . $style['color'] . ';">' . $style['icon'] . '</span> ' . esc_html( $title ) . '</strong></p>';
		$html .= '<p>' . esc_html( $message ) . '</p>';

		if ( $actions ) {
			$html .= $actions;
		}

		$html .= '</div>';

		return $html;
	}

	/**
	 * Get merchant status HTML.
	 *
	 * @param null|array $profile Optional profile data to use instead of fetching.
	 *
	 * @return string HTML for merchant status.
	 */
	private function get_merchant_status_html( $profile = null ) {
		// Use provided profile or fetch if not provided.
		if ( null === $profile ) {
			$profile = $this->profile_service->get_profile();
		}

		if ( ! $profile ) {
			return $this->render_status_card( 'error', __( 'Merchant Profile Error', 'sumup-terminal-for-woocommerce' ), __( 'Unable to retrieve merchant profile information.', 'sumup-terminal-for-woocommerce' ) );
		}

		// Get business name from multiple possible locations.
		$business_name = '';
		if ( isset( $profile['merchant_profile']['doing_business_as']['business_name'] ) ) {
			$business_name = $profile['merchant_profile']['doing_business_as']['business_name'];
		} elseif ( isset( $profile['merchant_profile']['company_name'] ) ) {
			$business_name = $profile['merchant_profile']['company_name'];
		} else {
			// Fallback to personal name.
			$first_name    = $profile['personal_profile']['first_name'] ?? '';
			$last_name     = $profile['personal_profile']['last_name'] ?? '';
			$business_name = trim( $first_name . ' ' . $last_name );
			$business_name = $business_name ? $business_name : __( 'Unknown', 'sumup-terminal-for-woocommerce' );
		}

		// Get merchant code and country from the correct locations.
		$merchant_code = $profile['merchant_profile']['merchant_code'] ?? __( 'N/A', 'sumup-terminal-for-woocommerce' );
		$country       = $profile['merchant_profile']['country'] ?? $profile['personal_profile']['address']['country'] ?? __( 'N/A', 'sumup-terminal-for-woocommerce' );

		$merchant_info = '<strong>' . __( 'Merchant:', 'sumup-terminal-for-woocommerce' ) . '</strong> ' . esc_html( $business_name );
		$merchant_info .= '<br><strong>' . __( 'Merchant Code:', 'sumup-terminal-for-woocommerce' ) . '</strong> ' . esc_html( $merchant_code );
		$merchant_info .= '<br><strong>' . __( 'Country:', 'sumup-terminal-for-woocommerce' ) . '</strong> ' . esc_html( $country );

		return $this->render_status_card( 'info', __( 'Merchant Information', 'sumup-terminal-for-woocommerce' ), '', $merchant_info );
	}

	/**
	 * Get reader status HTML.
	 *
	 * @return string HTML for reader status.
	 */
	private function get_reader_status_html() {
		try {
			$readers = $this->reader_service->get_all();

			if ( ! $readers || empty( $readers ) ) {
				// Cloud API pairing is for the cloud connection only; Bluetooth readers connect from the POS app.
				if ( 'server' !== Settings::get_wcpos_connection() ) {
					return '';
				}
				$actions = '<div id="sumup-pair-reader-form" style="margin-top: 10px;">';
				$actions .= '<h4>' . __( 'Pair a New Reader', 'sumup-terminal-for-woocommerce' ) . '</h4>';
				$actions .= '<p>' . __( 'To pair your Solo reader:', 'sumup-terminal-for-woocommerce' ) . '</p>';
				$actions .= '<ol>';
				$actions .= '<li>' . __( 'Turn on the reader (do not log in)', 'sumup-terminal-for-woocommerce' ) . '</li>';
				$actions .= '<li>' . __( 'Open menu → Connections → Cloud API (last in the list) → Connect. If Cloud API is not shown, log out of your SumUp account on the reader, then check the menu again.', 'sumup-terminal-for-woocommerce' ) . '</li>';
				$actions .= '<li>' . __( 'Enter the pairing code below:', 'sumup-terminal-for-woocommerce' ) . '</li>';
				$actions .= '</ol>';
				$actions .= '<p>';
				$actions .= '<input type="text" id="sumup-pairing-code" placeholder="' . __( 'Enter pairing code', 'sumup-terminal-for-woocommerce' ) . '" style="text-transform: uppercase; width: 200px; margin-right: 10px;" />';
				$actions .= '<button type="button" class="button-primary sumup-btn" data-action="pair-reader">' . __( 'Pair Reader', 'sumup-terminal-for-woocommerce' ) . '</button>';
				$actions .= '</p>';
				$actions .= '<div id="sumup-pair-result"></div>';
				$actions .= '</div>';

				return $this->render_status_card( 'warning', __( 'No Readers Configured', 'sumup-terminal-for-woocommerce' ), __( 'You need to pair a Solo reader to accept in-person payments.', 'sumup-terminal-for-woocommerce' ), $actions );
			}

			// Display reader information.
			$actions = '<div style="margin-top: 10px;">';

			foreach ( $readers as $reader ) {
				// Skip readers without an ID.
				if ( empty( $reader['id'] ) ) {
					continue;
				}

				$reader_name       = $reader['name'] ?? __( 'Unnamed Reader', 'sumup-terminal-for-woocommerce' );
				$reader_model      = $reader['device']['model'] ?? $reader['model'] ?? __( 'Unknown', 'sumup-terminal-for-woocommerce' );
				$reader_status     = $reader['status'] ?? __( 'Unknown', 'sumup-terminal-for-woocommerce' );
				$reader_identifier = $reader['device']['identifier'] ?? $reader['identifier'] ?? __( 'N/A', 'sumup-terminal-for-woocommerce' );
				$created_at        = isset( $reader['created_at'] ) ? date( 'Y-m-d H:i', strtotime( $reader['created_at'] ) ) : __( 'N/A', 'sumup-terminal-for-woocommerce' ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date -- Preserve the legacy diagnostics timezone.

				$actions .= '<div style="background: #f9f9f9; border: 1px solid #ddd; padding: 15px; border-radius: 4px; margin-bottom: 15px;">';
				$actions .= '<div style="display: flex; justify-content: space-between; align-items: flex-start;">';

				// Reader info section.
				$actions .= '<div>';
				$actions .= '<h4 style="margin: 0 0 8px 0; font-size: 14px;">' . esc_html( $reader_name ) . '</h4>';
				$actions .= '<p style="margin: 0 0 5px 0; font-size: 12px; color: #666;">';
				$actions .= '<strong>' . __( 'Status:', 'sumup-terminal-for-woocommerce' ) . '</strong> ';
				$actions .= '<span style="color: ' . ( 'paired' === $reader_status ? '#00a32a' : '#d63638' ) . ';">' . esc_html( ucfirst( $reader_status ) ) . '</span>';
				$actions .= '</p>';
				$actions .= '<p style="margin: 0 0 5px 0; font-size: 12px; color: #666;"><strong>' . __( 'Model:', 'sumup-terminal-for-woocommerce' ) . '</strong> ' . esc_html( ucfirst( $reader_model ) ) . '</p>';
				$actions .= '<p style="margin: 0 0 5px 0; font-size: 12px; color: #666;"><strong>' . __( 'Serial:', 'sumup-terminal-for-woocommerce' ) . '</strong> ' . esc_html( $reader_identifier ) . '</p>';
				$actions .= '<p style="margin: 0 0 5px 0; font-size: 12px; color: #666;"><strong>' . __( 'Paired:', 'sumup-terminal-for-woocommerce' ) . '</strong> ' . esc_html( $created_at ) . '</p>';
				$actions .= '<p style="margin: 0; font-size: 11px; color: #999;"><strong>' . __( 'ID:', 'sumup-terminal-for-woocommerce' ) . '</strong> ' . esc_html( $reader['id'] ) . '</p>';
				$actions .= '</div>';

				// Actions section.
				$actions .= '<div>';
				$actions .= '<button type="button" class="button-secondary sumup-btn" data-action="unpair-reader" data-reader-id="' . esc_attr( $reader['id'] ) . '">' . __( 'Unpair Reader', 'sumup-terminal-for-woocommerce' ) . '</button>';
				$actions .= '</div>';

				$actions .= '</div>';
				$actions .= '</div>';
			}

			// Always show the pairing form to allow pairing additional readers.
			$actions .= '<div id="sumup-pair-reader-form-additional" style="margin-top: 15px; padding-top: 15px; border-top: 1px solid #ddd;">';
			$actions .= '<h4>' . __( 'Pair Additional Reader', 'sumup-terminal-for-woocommerce' ) . '</h4>';
			$actions .= '<p>' . __( 'To pair another Solo reader:', 'sumup-terminal-for-woocommerce' ) . '</p>';
			$actions .= '<ol>';
			$actions .= '<li>' . __( 'Turn on the reader (do not log in)', 'sumup-terminal-for-woocommerce' ) . '</li>';
			$actions .= '<li>' . __( 'Open menu → Connections → Cloud API (last in the list) → Connect. If Cloud API is not shown, log out of your SumUp account on the reader, then check the menu again.', 'sumup-terminal-for-woocommerce' ) . '</li>';
			$actions .= '<li>' . __( 'Enter the pairing code below:', 'sumup-terminal-for-woocommerce' ) . '</li>';
			$actions .= '</ol>';
			$actions .= '<p>';
			$actions .= '<input type="text" id="sumup-pairing-code" placeholder="' . __( 'Enter pairing code', 'sumup-terminal-for-woocommerce' ) . '" style="text-transform: uppercase; width: 200px; margin-right: 10px;" />';
			$actions .= '<button type="button" class="button-primary sumup-btn" data-action="pair-reader">' . __( 'Pair Reader', 'sumup-terminal-for-woocommerce' ) . '</button>';
			$actions .= '</p>';
			$actions .= '<div id="sumup-pair-result"></div>';
			$actions .= '</div>';

			$actions .= '</div>';

			/* translators: %d: number of connected readers. */
			return $this->render_status_card( 'success', __( 'Readers Configured', 'sumup-terminal-for-woocommerce' ), \sprintf( _n( '%d reader is configured and ready.', '%d readers are configured and ready.', \count( $readers ), 'sumup-terminal-for-woocommerce' ), \count( $readers ) ), $actions );
		} catch ( \Exception $e ) {
			// Still show pairing form even if there's an error.
			$actions = '<div id="sumup-pair-reader-form" style="margin-top: 10px;">';
			$actions .= '<h4>' . __( 'Pair a Reader', 'sumup-terminal-for-woocommerce' ) . '</h4>';
			$actions .= '<p>' . __( 'To pair your Solo reader:', 'sumup-terminal-for-woocommerce' ) . '</p>';
			$actions .= '<ol>';
			$actions .= '<li>' . __( 'Turn on the reader (do not log in)', 'sumup-terminal-for-woocommerce' ) . '</li>';
			$actions .= '<li>' . __( 'Open menu → Connections → Cloud API (last in the list) → Connect. If Cloud API is not shown, log out of your SumUp account on the reader, then check the menu again.', 'sumup-terminal-for-woocommerce' ) . '</li>';
			$actions .= '<li>' . __( 'Enter the pairing code below:', 'sumup-terminal-for-woocommerce' ) . '</li>';
			$actions .= '</ol>';
			$actions .= '<p>';
			$actions .= '<input type="text" id="sumup-pairing-code" placeholder="' . __( 'Enter pairing code', 'sumup-terminal-for-woocommerce' ) . '" style="text-transform: uppercase; width: 200px; margin-right: 10px;" />';
			$actions .= '<button type="button" class="button-primary sumup-btn" data-action="pair-reader">' . __( 'Pair Reader', 'sumup-terminal-for-woocommerce' ) . '</button>';
			$actions .= '</p>';
			$actions .= '<div id="sumup-pair-result"></div>';
			$actions .= '</div>';

			return $this->render_status_card( 'error', __( 'Reader Status Error', 'sumup-terminal-for-woocommerce' ), __( 'Unable to check reader status. You can still try pairing a reader.', 'sumup-terminal-for-woocommerce' ), $actions );
		}
	}

	/**
	 * Test if the API key is valid.
	 *
	 * @return bool True if valid, false otherwise.
	 */
	private function test_api_key() {
		if ( ! $this->profile_service ) {
			return false;
		}

		return $this->profile_service->test_api_key();
	}

	/**
	 * Check API key status.
	 *
	 * @return string Status message.
	 */
	private function check_api_key_status() {
		if ( empty( $this->api_key ) ) {
			return __( 'Enter your SumUp API Key from the Developer Portal.', 'sumup-terminal-for-woocommerce' );
		}

		$is_valid = $this->test_api_key();

		if ( $is_valid ) {
			return '<span style="color: #00a32a;">✓ ' . __( 'API key is valid and connected.', 'sumup-terminal-for-woocommerce' ) . '</span>';
		}

		return '<span style="color: #d63638;">✗ ' . __( 'API key is invalid. Please check your key.', 'sumup-terminal-for-woocommerce' ) . '</span>';
	}
}
