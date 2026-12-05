<?php
/**
 * The one way an automated action puts money into a wallet: a single Ledger operation (idempotency key, user lock,
 * legacy migration marker) holding the credit batch and an audit row, so every action happens at most once per key.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class ActionCredits {

	/** @var Ledger */
	private $ledger;
	/** @var callable */
	private $featureFn;

	/** @param callable|null $featureFn function(string $feature): bool, default Features::enabled(). */
	public function __construct( Ledger $ledger, ?callable $featureFn = null ) {
		$this->ledger    = $ledger;
		$this->featureFn = $featureFn ? $featureFn : static function ( $f ) {
			return Features::enabled( $f );
		};
	}

	/**
	 * @param string $source   signup|review|visit|referral (also the batch source).
	 * @param string $key      Idempotency key (see Actions).
	 * @param array  $extra    JSON-safe context for the audit row (e.g. product id, referrer).
	 * @return array Ledger result (batch_id, ...); a replay returns the first result and writes nothing.
	 * @throws FeatureDisabled When the `actions` feature is off.
	 */
	public function grant( string $source, int $userId, string $key, string $currency, Money $amount, int $expiryDays, string $details, array $extra = array() ): array {
		if ( ! call_user_func( $this->featureFn, 'actions' ) ) {
			throw new FeatureDisabled( 'Feature disabled: actions' );
		}
		if ( ! in_array( $source, Actions::SOURCES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown action source: ' . $source );
		}
		$currency = Currency::normalize( $currency );
		$expires  = Expiry::expiresAt( $this->ledger->now(), max( 0, $expiryDays ) );
		return $this->ledger->atomicOp(
			$key,
			'action_' . $source,
			array( $userId ),
			function () use ( $source, $userId, $key, $currency, $amount, $expires, $details, $extra ) {
				$res = $this->ledger->creditWithin(
					$userId,
					$currency,
					$amount,
					$source,
					array(
						'expires_at' => $expires,
						'details'    => $details,
						'actor_id'   => 0,
					)
				);
				$this->ledger->auditWithin(
					0,
					'action_' . $source,
					$userId,
					array(
						'key'        => $key,
						'currency'   => $currency,
						'amount'     => $amount->toDecimalString(),
						'batch_id'   => $res['batch_id'],
						'expires_at' => $expires,
					) + $extra
				);
				return $res;
			}
		);
	}
}
