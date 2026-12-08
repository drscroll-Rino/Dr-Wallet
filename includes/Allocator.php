<?php
/**
 * Pure allocation of wallet batches to an order. No WordPress, no database.
 *
 * Spending order: batches WITH an expiry first (soonest first), then open
 * batches; ties by older id. Deterministic; never over-allocates a batch.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Allocator {

	/** @var Converter */
	private $converter;

	public function __construct( Converter $converter ) {
		$this->converter = $converter;
	}

	/**
	 * Sort batches into spending order (total order, so the result is deterministic).
	 *
	 * @param array[] $batches Rows with id, expires_at.
	 * @return array[]
	 */
	public static function sort( array $batches ): array {
		usort(
			$batches,
			static function ( $a, $b ) {
				$ea = isset( $a['expires_at'] ) ? $a['expires_at'] : null;
				$eb = isset( $b['expires_at'] ) ? $b['expires_at'] : null;
				if ( null === $ea && null !== $eb ) {
					return 1;
				}
				if ( null !== $ea && null === $eb ) {
					return -1;
				}
				if ( null !== $ea && $ea !== $eb ) {
					return strcmp( (string) $ea, (string) $eb );
				}
				return ( (int) $a['id'] ) <=> ( (int) $b['id'] );
			}
		);
		return $batches;
	}

	/**
	 * @param array[]     $batches       Rows: id, currency, remaining, expires_at, scope[, status].
	 * @param string      $orderCurrency Currency of the order.
	 * @param Money       $maxToCover    Amount (order currency) the wallet may cover at most.
	 * @param Eligibility $eligibility   Eligible-amount calculator.
	 * @param string|null $now           UTC 'Y-m-d H:i:s'; batches expiring at/before it are skipped.
	 */
	public function allocate( array $batches, string $orderCurrency, Money $maxToCover, Eligibility $eligibility, ?string $now = null ): Allocation {
		$orderCurrency = Currency::normalize( $orderCurrency );
		$covered       = Money::zero();
		$lines         = array();

		foreach ( self::sort( $batches ) as $b ) {
			$need = $maxToCover->sub( $covered );
			if ( ! $need->isPositive() ) {
				break;
			}
			if ( isset( $b['status'] ) && 'active' !== $b['status'] ) {
				continue;
			}
			if ( null !== $now && ! empty( $b['expires_at'] ) && strcmp( (string) $b['expires_at'], $now ) <= 0 ) {
				continue;
			}
			$remaining = Money::from( $b['remaining'] );
			if ( ! $remaining->isPositive() ) {
				continue;
			}
			$currency = strtoupper( trim( (string) $b['currency'] ) );
			if ( ! Currency::isSupported( $currency ) ) {
				continue; // A currency no longer in the wallet list is never spent (and never crashes checkout).
			}
			if ( ! $this->converter->canConvert( $orderCurrency, $currency ) ) {
				continue; // No rate: a cross-currency batch is simply not usable.
			}
			$scope = Scope::decode( isset( $b['scope'] ) ? $b['scope'] : null );
			$cap   = Money::min( $need, $eligibility->eligible( $scope ) );
			if ( ! $cap->isPositive() ) {
				continue;
			}

			// Batch debit first; order-currency coverage is derived from it.
			$needInBatch = $this->converter->convert( $cap, $orderCurrency, $currency );
			$debit       = Money::min( $remaining, $needInBatch );
			if ( $currency === $orderCurrency ) {
				// Whole cents only, so the cart fee (2 decimals) equals exactly what is debited.
				$debit       = $debit->floor2();
				$orderAmount = $debit;
			} else {
				// Coverage is truncated (never rounded up): it can never be worth more than the debit.
				$debit       = $debit->floor2();
				$orderAmount = $this->converter->convert( $debit, $currency, $orderCurrency, true );
				// Rounding can leave the coverage a few cents short of the need although the batch could pay it: take one
				// more cent from the batch (when it has it) and cover exactly the need. The customer never gets more
				// than the cent's worth, and the shop never gets less than the order amount.
				$oneCent = Money::fromDecimalString( '0.01' );
				if ( $orderAmount->compare( $cap ) < 0 && $debit->add( $oneCent )->compare( $remaining ) <= 0 ) {
					$more = $this->converter->convert( $debit->add( $oneCent ), $currency, $orderCurrency, true );
					if ( $more->compare( $orderAmount ) > 0 ) {
						$debit       = $debit->add( $oneCent );
						$orderAmount = Money::min( $more, $cap );
					}
				}
			}
			if ( ! $debit->isPositive() ) {
				continue;
			}
			$orderAmount = Money::min( $orderAmount, $cap )->floor2(); // never above the need; whole cents.
			if ( ! $orderAmount->isPositive() ) {
				continue;
			}

			$eligibility->consume( $scope, $orderAmount );
			$covered = $covered->add( $orderAmount );
			$lines[] = array(
				'batch_id'     => (int) $b['id'],
				'currency'     => $currency,
				'batch_amount' => $debit,
				'order_amount' => $orderAmount,
				'rate'         => $currency === $orderCurrency ? '1' : $this->converter->pairRate( $orderCurrency, $currency ),
			);
		}

		// Top-level rate kept for older readers: the historic USD/EGP rate, else the first cross line's rate.
		$rate = $this->converter->rateString();
		foreach ( $lines as $l ) {
			if ( '' === $rate && '1' !== $l['rate'] ) {
				$rate = $l['rate'];
			}
		}
		return new Allocation( $orderCurrency, $lines, $rate );
	}
}
