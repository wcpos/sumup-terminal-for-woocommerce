<?php
/**
 * Native SDK handoff and authoritative REST observations for Pro device checkout.
 *
 * @package WCPOS\WooCommercePOS\SumUpTerminal
 */

namespace WCPOS\WooCommercePOS\SumUpTerminal\Server;

use WCPOS\WooCommercePOS\SumUpTerminal\Settings;
use WCPOS\WooCommercePOS\SumUpTerminal\Services\ProfileService;
use WCPOS\WooCommercePOS\SumUpTerminal\Services\TransactionService;
use WCPOS\WooCommercePOS\SumUpTerminal\Services\RefundClient as Refund_Client;

/** The app drives the reader; only SumUp REST observations report money outcomes. */
class SumUp_Device_Provider extends \WCPOS\WooCommercePOSPro\Payments\Device\Abstract_Device_Provider_Adapter {
	/**
	 * How long after the store's void an empty foreign-ID lookup is trusted as "no money taken".
	 * The app drives the reader, so a tap made just before the void can still be on its way to
	 * SumUp's transaction lookup; SumUp documents no delay for that (checked 2026-11-28), so two
	 * minutes, as for the server adapter's unanswered checkout. A listed transaction always wins.
	 */
	public const VOID_LISTING_GRACE_SECONDS = 120;

	/** Transaction transport.
	 *
	 * @var TransactionService
	 */
	private $transactions;
	/** Refund transport.
	 *
	 * @var Refund_Client
	 */
	private $refunds;
	/** Merchant profile.
	 *
	 * @var ProfileService
	 */
	private $profile;
	/** Construction failure.
	 *
	 * @var \WP_Error|null
	 */
	private $initialization_error;

	/**
	 * Resolve the existing REST services without starting a reader action.
	 *
	 * @param TransactionService|null $transactions Transaction transport.
	 * @param Refund_Client|null      $refunds Refund transport.
	 * @param ProfileService|null     $profile Merchant profile.
	 */
	public function __construct( ?TransactionService $transactions = null, ?Refund_Client $refunds = null, ?ProfileService $profile = null ) {
		$this->initialization_error = $this->call(
			function () use ( $transactions, $refunds, $profile ) {
				$key = Settings::api_key();
				$this->profile = $profile ?? new ProfileService( $key );
				$this->transactions = $transactions ?? new TransactionService( $key );
				$this->refunds = $refunds ?? new Refund_Client( $key );
				$this->transactions->set_profile_service( $this->profile );
			}
		);
	}

	/** {@inheritDoc} */
	public function provider(): string {
		return 'sumup';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WC_Payment_Gateway $gateway Gateway instance.
	 */
	public function describe( \WC_Payment_Gateway $gateway ): array {
		$affiliate = Settings::affiliate();
		$offline = Settings::offline_payments() ? 'queue' : 'none';
		$tips = Settings::tip_on_reader() ? 'on_reader' : 'none';
		return array(
			'hardware' => array(
				'discovery' => 'sdk',
				'transports' => array(
					array(
						'transport' => 'bluetooth',
						'offline' => $offline,
						'tips' => $tips,
					),
				),
			),
			'capabilities' => array(
				'tips' => $tips,
				'offline' => $offline,
				'refunds' => array(
					'via' => 'provider',
					'partial' => true,
				),
			),
			'provider_data' => array(
				'merchant_code' => $this->merchant_code(),
				'affiliate_app_id' => '' !== $affiliate['app_id'] ? $affiliate['app_id'] : null,
			),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WC_Payment_Gateway $gateway Gateway instance.
	 * @param array               $context Bootstrap context.
	 */
	public function bootstrap( \WC_Payment_Gateway $gateway, array $context ) {
		$key = Settings::affiliate()['key'];
		if ( '' === $key ) {
			return new \WP_Error( 'sumup_affiliate_missing', __( 'A store administrator must enter a SumUp Affiliate Key in the gateway settings to use a Bluetooth reader.', 'sumup-terminal-for-woocommerce' ), array( 'status' => 409 ) );
		}
		return array(
			'handoff' => array(
				'affiliate_key' => $key,
				'merchant_code' => $this->merchant_code(),
			),
			'expires_at' => null,
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $row Ledger row.
	 * @param array $context Checkout context.
	 */
	public function create_intent( array $row, array $context ) {
		return array(
			'ref' => $row['id'],
			'handoff' => array( 'foreign_transaction_id' => $row['id'] ),
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $ref POS payment ID supplied to the SDK.
	 */
	public function fetch( string $ref ) {
		return $this->call(
			function () use ( $ref ) {
				$response = $this->transactions->find_by_foreign_transaction_id( $ref );
				if ( is_wp_error( $response ) ) {
					return $response;
				}
				$transaction = array();
				$ranks = array(
					'SUCCESSFUL' => 2,
					'FAILED'     => 0,
					'CANCELLED'  => 0,
				);
				$best_rank = -1;
				foreach ( $response['items'] ?? array( $response ) as $item ) {
					// Only a singleton may omit the echoed ID; never select an uncorrelated list item.
					if ( is_array( $item ) && ( $item['foreign_transaction_id'] ?? ( isset( $response['items'] ) ? null : $ref ) ) === $ref ) {
						// Prefer a paid match, then an unsettled one; never take the first blindly.
						$rank = $ranks[ $item['status'] ?? '' ] ?? 1;
						if ( $rank > $best_rank ) {
							$transaction = $item;
							$best_rank = $rank;
						}
					}
				}
				$result = SumUp_Server_Provider::normalize( $transaction );
				$result['payment_id'] = $transaction['foreign_transaction_id'] ?? $ref;
				$result['provider_refs'] = array( 'foreign_transaction_id' => $result['payment_id'] );
				if ( $transaction ) {
					$result['provider_refs']['transaction_id'] = $transaction['id'] ?? null;
					$result['provider_refs']['transaction_code'] = $transaction['transaction_code'] ?? null;
				}
				$result['failure_reason'] = null;
				if ( ! $transaction ) {
					// A missing void record never concludes an unlisted payment.
					$recorded = get_transient( self::void_key( $ref ) );
					if ( is_numeric( $recorded ) && time() - (int) $recorded >= self::VOID_LISTING_GRACE_SECONDS ) {
						$result['status'] = 'cancelled';
					}
				}
				return $result;
			}
		);
	}

	/**
	 * Pro voids the row on 'final', so ask SumUp before answering.
	 * Refuse to void a payment SumUp reports as taken; refund it instead.
	 * A transaction that ended without payment is 'final'. If nothing is listed, the void is
	 * recorded and 'requested'; fetch() concludes it once the window has passed since the void.
	 * A listed, unsettled transaction is 'requested'; polling determines the outcome.
	 *
	 * @param string $ref POS payment ID.
	 * @return string|\WP_Error
	 */
	public function cancel( string $ref ) {
		$fetched = $this->fetch( $ref );
		if ( is_wp_error( $fetched ) ) {
			return $fetched;
		}
		if ( 'completed' === $fetched['status'] ) {
			return new \WP_Error( 'sumup_void_paid', __( 'SumUp reports this payment as taken, so it cannot be voided. Refund it instead.', 'sumup-terminal-for-woocommerce' ), array( 'status' => 409 ) );
		}
		if ( 'cancelled' === $fetched['status'] ) {
			return 'final';
		}
		if ( ! array_key_exists( 'transaction_id', $fetched['provider_refs'] ) ) {
			if ( ! is_numeric( get_transient( self::void_key( $ref ) ) ) && ! set_transient( self::void_key( $ref ), time(), DAY_IN_SECONDS ) ) {
				return new \WP_Error( 'sumup_void_unrecorded', __( 'The void could not be recorded. Try again.', 'sumup-terminal-for-woocommerce' ), array( 'status' => 503 ) );
			}
		}
		return 'requested';
	}

	/**
	 * Transient key holding the time the store voided this device payment.
	 *
	 * @param string $ref POS payment ID.
	 * @return string
	 */
	private static function void_key( string $ref ): string {
		return 'wcpos_sumup_device_void_' . md5( $ref );
	}

	/**
	 * Refund the REST UUID persisted by fetch, never the SDK transaction code.
	 *
	 * @param array  $row Ledger row.
	 * @param int    $refund_id WooCommerce refund ID (Pro owns replay protection).
	 * @param string $amount Decimal major units.
	 * @return array|\WP_Error Refund outcome.
	 */
	public function refund( array $row, int $refund_id, string $amount ) {
		return $this->call(
			function () use ( $row, $amount ) {
				$id = $row['provider_refs']['transaction_id'] ?? '';
				if ( '' === $id ) {
					return new \WP_Error( 'transaction_not_found', 'No SumUp transaction UUID found for refund.', array( 'status' => 409 ) );
				}
				// Always send the requested amount: SDK tips can make the transaction total larger.
				// SumUp's refund has no idempotency key: only a 4xx proves it refused; any other answer
				// may follow a refund SumUp made, so Free keeps the reservation (the server path's rule).
				try {
					$result = $this->refunds->refund( $id, (float) $amount );
				} catch ( \Throwable $e ) {
					$result = null;
				}
				if ( true === $result ) {
					return array(
						'status' => 'succeeded',
						'provider_ref' => $id,
					);
				}
				if ( Refund_Client::refused( $result ) ) {
					return $result;
				}
				return new \WP_Error(
					'sumup_refund_unanswered',
					Refund_Client::UNANSWERED_MESSAGE,
					array(
						'indeterminate' => true,
						'status' => 502,
					)
				);
			}
		);
	}

	/** Optional profile metadata must be null when unavailable. */
	private function merchant_code(): ?string {
		$result = $this->call(
			function () {
				return $this->profile->get_merchant_code();
			}
		);
		return is_wp_error( $result ) || ! $result ? null : $result;
	}

	/**
	 * Keep service failures as errors, never as observations or successful refunds.
	 *
	 * @param callable $operation Provider operation.
	 * @return mixed Operation result or error.
	 */
	private function call( callable $operation ) {
		if ( $this->initialization_error ) {
			return $this->initialization_error;
		}
		try {
			$result = $operation();
			return false === $result ? new \WP_Error( 'sumup_api_error', 'SumUp API request failed.', array( 'status' => 502 ) ) : $result;
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'sumup_api_error', $e->getMessage(), array( 'status' => 502 ) );
		}
	}
}
