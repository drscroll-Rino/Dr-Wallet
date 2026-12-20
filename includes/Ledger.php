<?php
/**
 * The ledger: every write to wallet balances goes through here.
 *
 * Each public write is atomic (one DB transaction) and idempotent (key stored in
 * dr_wallet_operations inside the same transaction). User rows are locked in
 * ascending user_id order. All persistence is delegated to a BatchStore.
 *
 * Dependencies can be injected through $deps for tests:
 *   now(): string UTC datetime, features(string): bool, can(int,string): bool,
 *   option(string,mixed): mixed, legacy_currency(): string, text(string kind, array args): string (translated history text).
 *
 * @package DrWallet
 */

namespace DrWallet;

class Ledger {

	/** Allowed batch sources. */
	const SOURCES = array( 'legacy_migration', 'topup', 'admin', 'refund', 'cashback', 'transfer_in', 'gift_card', 'coupon', 'withdrawal_refund', 'signup', 'review', 'visit', 'referral', 'platform_cashback' );

	/** Credit added by an outside platform through the connector functions (one per reference). */
	const PLATFORM_SOURCE = 'platform_cashback';

	/** Cashback sources: platform cashback is always purchase-only; order cashback too while `cashback_purchase_only` is on. */
	const PURCHASE_ONLY_SOURCES = array( 'cashback', 'platform_cashback' );

	/** @var BatchStore */
	private $store;
	/** @var callable */
	private $nowFn;
	/** @var callable */
	private $featuresFn;
	/** @var callable */
	private $canFn;
	/** @var callable */
	private $optionFn;
	/** @var callable */
	private $legacyFn;
	/** @var callable(string,array):string Translated history text, '' = keep the English default. */
	private $textFn;
	/** @var callable(int):bool A wallet frozen for review (WalletFreeze): its customer cannot spend from it. */
	private $frozenFn;
	/** @var bool */
	private $inTx = false;
	/** @var int[] Users locked (and legacy-migrated) by the open transaction. */
	private $txUsers = array();

	public function __construct( BatchStore $store, array $deps = array() ) {
		$this->store      = $store;
		$this->nowFn      = isset( $deps['now'] ) ? $deps['now'] : static function () {
			return gmdate( 'Y-m-d H:i:s' );
		};
		$this->featuresFn = isset( $deps['features'] ) ? $deps['features'] : static function ( $f ) {
			return Features::enabled( $f );
		};
		$this->canFn      = isset( $deps['can'] ) ? $deps['can'] : static function ( $uid, $cap ) {
			return user_can( $uid, $cap );
		};
		$this->optionFn   = isset( $deps['option'] ) ? $deps['option'] : static function ( $name, $default = null ) {
			return get_option( $name, $default );
		};
		$this->legacyFn   = isset( $deps['legacy_currency'] ) ? $deps['legacy_currency'] : static function () {
			return Settings::legacy_currency();
		};
		$this->textFn     = isset( $deps['text'] ) ? $deps['text'] : static function ( string $kind, array $args ): string {
			return '';
		};
		$this->frozenFn   = isset( $deps['frozen'] ) ? $deps['frozen'] : static function ( int $userId ): bool {
			return function_exists( 'get_user_meta' ) && WalletFreeze::isFrozen( $userId );
		};
	}

	/* ------------------------------------------------------------------ */
	/* Reads                                                              */
	/* ------------------------------------------------------------------ */

	public function now(): string {
		return (string) call_user_func( $this->nowFn );
	}

	public function legacyCurrency(): string {
		return (string) call_user_func( $this->legacyFn );
	}

	/** Spendable balance: active, non-expired batches in one currency. */
	public function balance( int $userId, string $currency, ?string $now = null ): Money {
		$currency = Currency::normalize( $currency );
		$sum      = Money::zero();
		foreach ( $this->store->activeBatches( $userId, $currency, null === $now ? $this->now() : $now ) as $b ) {
			$sum = $sum->add( Money::fromDecimalString( (string) $b['remaining'] ) );
		}
		return $sum;
	}

	/** Balance that content unlocks may spend: only batches WITHOUT a scope (scoped credit is for specific products). */
	public function unscopedBalance( int $userId, string $currency, ?string $now = null ): Money {
		$currency = Currency::normalize( $currency );
		$sum      = Money::zero();
		foreach ( $this->store->activeBatches( $userId, $currency, null === $now ? $this->now() : $now ) as $b ) {
			if ( null === $b['scope'] ) {
				$sum = $sum->add( Money::fromDecimalString( (string) $b['remaining'] ) );
			}
		}
		return $sum;
	}

	/** @return array<string,Money> */
	public function balances( int $userId ): array {
		$out = array();
		foreach ( Currency::all() as $c ) {
			$out[ $c ] = $this->balance( $userId, $c );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Writes                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Create a new batch.
	 *
	 * @param int                 $userId   Target user.
	 * @param string              $currency USD|EGP.
	 * @param Money|string|int    $amount   Positive amount.
	 * @param string              $source   One of self::SOURCES.
	 * @param array               $opts     idempotency_key (required), expires_at, scope, reason,
	 *                                      notify_customer, actor_id (or api_actor for source admin), details, order_id,
	 *                                      skip_transaction, result_extra (array merged into the stored/returned result).
	 * @return array batch_id, transaction_id, user_id, currency, amount, source.
	 */
	public function credit( int $userId, string $currency, $amount, string $source, array $opts = array() ): array {
		$currency = Currency::normalize( $currency );
		$amount   = $this->positive( $amount );
		$this->assertUser( $userId );
		if ( ! in_array( $source, self::SOURCES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown batch source: ' . $source );
		}
		$actor = isset( $opts['actor_id'] ) ? (int) $opts['actor_id'] : 0;
		if ( 'admin' === $source ) {
			$this->authorizeActor( $actor, $opts );
		}
		$key   = $this->requireKey( $opts );
		$now   = $this->now();
		$p     = $this->creditParams( $userId, $currency, $amount, $source, $opts, $now );
		$extra = self::resultExtra( $opts );
		return $this->atomic(
			$key,
			'credit',
			array( $userId ),
			$now,
			function () use ( $p, $extra ) {
				return $this->doCredit( $p ) + $extra;
			}
		);
	}

	/**
	 * Administrative debit (consumes batches in spending order).
	 * With `scope_filter` ({products:[],categories:[]}) only batches whose own scope is set and fully
	 * contained in the filter are debited (see Scope::containedIn); without it every batch is eligible.
	 *
	 * @param array $opts idempotency_key (required), actor_id (required, capability checked) OR api_actor (see authorizeActor),
	 *                    reason, details, scope_filter, result_extra.
	 * @return array transaction_id, user_id, currency, amount, batches[].
	 * @throws InsufficientBalance When the balance is too low (nothing is written).
	 */
	public function debit( int $userId, string $currency, $amount, array $opts = array() ): array {
		$currency = Currency::normalize( $currency );
		$amount   = $this->positive( $amount );
		$this->assertUser( $userId );
		$actor = isset( $opts['actor_id'] ) ? (int) $opts['actor_id'] : 0;
		$this->authorizeActor( $actor, $opts );
		$key = $this->requireKey( $opts );
		$now = $this->now();
		$p   = array(
			'user_id'  => $userId,
			'currency' => $currency,
			'amount'   => $amount,
			'kind'     => 'admin_debit',
			'mode'     => 'wallet_admin_debit',
			'actor'    => $actor,
			'details'  => isset( $opts['details'] ) ? (string) $opts['details'] : 'Wallet debit by administrator',
			'reason'   => isset( $opts['reason'] ) ? (string) $opts['reason'] : null,
			'order_id' => null,
			'unscoped' => false,
			'scope_filter' => self::scopeFilter( $opts ),
			'actor_label' => self::apiActor( $opts ),
			'now'      => $now,
			'audit'    => 'admin_debit',
		);
		$extra = self::resultExtra( $opts );
		return $this->atomic(
			$key,
			'debit',
			array( $userId ),
			$now,
			function () use ( $p, $extra ) {
				return $this->doDebit( $p ) + $extra;
			}
		);
	}

	/**
	 * Spend exactly the batches chosen by the Allocator for an order.
	 *
	 * @param object           $order      Needs get_id(), get_user_id().
	 * @param Allocation|array $allocation Allocation or its toArray() form.
	 */
	public function spendForOrder( $order, $allocation, array $opts = array() ): array {
		$this->requireFeature( 'wallet_payment' );
		$this->refuseFrozen( (int) $order->get_user_id() );
		$alloc   = $allocation instanceof Allocation ? $allocation : Allocation::fromArray( (array) $allocation );
		$orderId = (int) $order->get_id();
		$userId  = (int) $order->get_user_id();
		$this->assertUser( $userId );
		if ( $alloc->isEmpty() || ! $alloc->total()->isPositive() ) {
			throw new InvalidOperation( 'Nothing to spend.' );
		}
		$key  = isset( $opts['idempotency_key'] ) ? (string) $opts['idempotency_key'] : 'order:' . $orderId . ':spend';
		$now  = $this->now();
		return $this->atomic(
			$key,
			'spend',
			array( $userId ),
			$now,
			function () use ( $alloc, $userId, $orderId, $now ) {
				// Validate every line against the locked, current batch state before writing anything.
				$plan = array();
				$used = array();
				foreach ( $alloc->lines() as $line ) {
					$batch = $this->store->getBatch( $line['batch_id'] );
					if ( null === $batch || (int) $batch['user_id'] !== $userId || 'active' !== $batch['status'] ) {
						throw new InsufficientBalance( 'Allocated batch is no longer available: ' . $line['batch_id'] );
					}
					if ( null !== $batch['expires_at'] && strcmp( (string) $batch['expires_at'], $now ) <= 0 ) {
						throw new InsufficientBalance( 'Allocated batch has expired: ' . $line['batch_id'] );
					}
					if ( ! $line['batch_amount']->isPositive() || $line['order_amount']->isNegative() ) {
						throw new InvalidOperation( 'Invalid allocation line for batch ' . $line['batch_id'] );
					}
					$id        = (int) $batch['id'];
					$already   = isset( $used[ $id ] ) ? $used[ $id ] : Money::zero();
					$remaining = Money::fromDecimalString( (string) $batch['remaining'] )->sub( $already );
					if ( $remaining->compare( $line['batch_amount'] ) < 0 || $line['currency'] !== $batch['currency'] ) {
						throw new InsufficientBalance( 'Allocated batch cannot cover its share: ' . $id );
					}
					$used[ $id ] = $already->add( $line['batch_amount'] );
					$plan[]      = array( $batch, $line );
				}

				// One legacy ledger row per batch currency (one currency always has one rate in an allocation).
				$groups = array();
				foreach ( $plan as $pl ) {
					$cur = $pl[1]['currency'];
					if ( ! isset( $groups[ $cur ] ) ) {
						$groups[ $cur ] = array( Money::zero(), Money::zero(), $alloc->lineRate( $pl[1] ) );
					}
					$groups[ $cur ][0] = $groups[ $cur ][0]->add( $pl[1]['batch_amount'] );
					$groups[ $cur ][1] = $groups[ $cur ][1]->add( $pl[1]['order_amount'] );
				}
				$txIds = array();
				foreach ( $groups as $cur => $g ) {
					$cross       = $cur !== $alloc->orderCurrency();
					$txIds[$cur] = $this->store->insertTransaction(
						array(
							'user_id'           => $userId,
							'category'          => 'debit',
							'amount'            => $g[0]->toDecimalString(),
							'currency'          => $cur,
							'mode'              => 'wallet_payment',
							'details'           => 'Wallet payment for order #' . $orderId,
							'created_by'        => $userId,
							'original_amount'   => $g[1]->toDecimalString(),
							'original_currency' => $alloc->orderCurrency(),
							'original_rate'     => $cross && '' !== $g[2] ? $g[2] : '1',
						)
					);
				}
				$left = array();
				foreach ( $plan as $pl ) {
					list( $batch, $line ) = $pl;
					$id        = (int) $batch['id'];
					$current   = isset( $left[ $id ] ) ? $left[ $id ] : Money::fromDecimalString( (string) $batch['remaining'] );
					$new       = $current->sub( $line['batch_amount'] );
					$left[$id] = $new;
					$this->store->updateBatch( $id, $new->toDecimalString(), $new->isZero() ? 'exhausted' : 'active' );
					$this->store->insertUsage(
						array(
							'batch_id'       => $id,
							'user_id'        => $userId,
							'amount'         => $line['batch_amount']->toDecimalString(),
							'order_id'       => $orderId,
							'transaction_id' => $txIds[ $line['currency'] ],
							'kind'           => 'spend',
							'created_at'     => $now,
						)
					);
				}
				$this->syncMirror( $userId, $now );
				return array(
					'order_id'        => $orderId,
					'user_id'         => $userId,
					'total'           => $alloc->total()->toDecimalString(),
					'order_currency'  => $alloc->orderCurrency(),
					'transaction_ids' => array_values( $txIds ),
				);
			}
		);
	}

	/**
	 * Refund an amount of an order back into the wallet as a new `refund` batch.
	 * Key: order:{id}:refund:{amount}:{CUR}. (Currency is part of the key so two
	 * equal amounts in different currencies cannot collide.)
	 *
	 * @param object           $order Needs get_id(), get_user_id().
	 * @param Money|string|int $amount Positive amount.
	 */
	public function refundToWallet( $order, $amount, string $currency, array $opts = array() ): array {
		$this->requireFeature( 'refunds' );
		$currency = Currency::normalize( $currency );
		$amount   = $this->positive( $amount );
		$orderId  = (int) $order->get_id();
		$userId   = (int) $order->get_user_id();
		$this->assertUser( $userId );
		$days = isset( $opts['expiry_days'] ) ? (int) $opts['expiry_days'] : (int) $this->option( 'dr_wallet_refund_expiry_days', 0 );
		$now  = $this->now();
		$key  = sprintf( 'order:%d:refund:%s:%s', $orderId, $amount->toPlainString(), $currency );
		if ( ! empty( $opts['attempt'] ) ) {
			$key .= ':a' . (int) $opts['attempt']; // A later pay -> return cycle of the same order (see Checkout).
		}
		$p    = $this->creditParams(
			$userId,
			$currency,
			$amount,
			'refund',
			array(
				'expires_at' => Expiry::expiresAt( $now, max( 0, $days ) ),
				'details'    => isset( $opts['details'] ) ? (string) $opts['details'] : 'Refund to wallet for order #' . $orderId,
				'order_id'   => $orderId,
				'reason'     => isset( $opts['reason'] ) ? (string) $opts['reason'] : null,
			),
			$now
		);
		return $this->atomic(
			$key,
			'refund',
			array( $userId ),
			$now,
			function () use ( $p ) {
				return $this->doCredit( $p );
			}
		);
	}

	/**
	 * Cashback for a completed order. Key: cashback:order:{id}.
	 *
	 * @param object           $order      Needs get_id(), get_user_id().
	 * @param Money|string|int $amount     Positive cashback.
	 * @param int|null         $expiryDays Null = option dr_wallet_cashback_expiry_days; 0 = open.
	 */
	public function cashback( $order, $amount, string $currency, ?int $expiryDays = null, array $opts = array() ): array {
		$this->requireFeature( 'cashback' );
		$currency = Currency::normalize( $currency );
		$amount   = $this->positive( $amount );
		$orderId  = (int) $order->get_id();
		$userId   = (int) $order->get_user_id();
		$this->assertUser( $userId );
		$days = null === $expiryDays ? (int) $this->option( 'dr_wallet_cashback_expiry_days', 0 ) : $expiryDays;
		$now  = $this->now();
		$p    = $this->creditParams(
			$userId,
			$currency,
			$amount,
			'cashback',
			array(
				'expires_at' => Expiry::expiresAt( $now, max( 0, $days ) ),
				'details'    => isset( $opts['details'] ) ? (string) $opts['details'] : 'Cashback for order #' . $orderId,
				'order_id'   => $orderId,
			),
			$now
		);
		return $this->atomic(
			'cashback:order:' . $orderId,
			'cashback',
			array( $userId ),
			$now,
			function () use ( $p ) {
				return $this->doCredit( $p );
			}
		);
	}

	/**
	 * One more cashback of a completed order, with its own end date (a cashback rule or a discount code). Once per order and
	 * part: key cashback:order:{id}:{part}. Needs no switch here: the caller decided the order earns it.
	 *
	 * @param string      $part      'code' or 'rule:{id}'.
	 * @param string|null $expiresAt UTC 'Y-m-d H:i:s', null = open.
	 */
	public function orderCashback( $order, string $part, $amount, string $currency, ?string $expiresAt, string $details ): array {
		$currency = Currency::normalize( $currency );
		$amount   = $this->positive( $amount );
		$orderId  = (int) $order->get_id();
		$userId   = (int) $order->get_user_id();
		$this->assertUser( $userId );
		if ( ! preg_match( '/^[a-z0-9:_-]{1,40}$/D', $part ) ) {
			throw new \InvalidArgumentException( 'Invalid cashback part.' );
		}
		$now = $this->now();
		$p   = $this->creditParams(
			$userId,
			$currency,
			$amount,
			'cashback',
			array(
				'expires_at' => $expiresAt,
				'details'    => $details,
				'order_id'   => $orderId,
			),
			$now
		);
		return $this->atomic(
			'cashback:order:' . $orderId . ':' . $part,
			'cashback',
			array( $userId ),
			$now,
			function () use ( $p ) {
				return $this->doCredit( $p );
			}
		);
	}

	/**
	 * Move money between two users. Only unscoped batches can be transferred;
	 * the receiver gets an open `transfer_in` batch.
	 *
	 * @param array $opts idempotency_key (required), details.
	 */
	public function transfer( int $fromUser, int $toUser, string $currency, $amount, array $opts = array() ): array {
		$this->requireFeature( 'transfers' );
		$this->refuseFrozen( $fromUser );
		$currency = Currency::normalize( $currency );
		$amount   = $this->positive( $amount );
		$this->assertUser( $fromUser );
		$this->assertUser( $toUser );
		if ( $fromUser === $toUser ) {
			throw new InvalidOperation( 'Cannot transfer to the same user.' );
		}
		$key     = $this->requireKey( $opts );
		$now     = $this->now();
		$details = isset( $opts['details'] ) ? (string) $opts['details'] : 'Wallet transfer';
		return $this->atomic(
			$key,
			'transfer',
			array( $fromUser, $toUser ),
			$now,
			function () use ( $fromUser, $toUser, $currency, $amount, $details, $now ) {
				$out = $this->doDebit(
					array(
						'user_id'  => $fromUser,
						'currency' => $currency,
						'amount'   => $amount,
						'kind'     => 'transfer_out',
						'mode'     => 'wallet_transfer',
						'actor'    => $fromUser,
						'details'  => $details . ' (to user #' . $toUser . ')',
						'reason'   => null,
						'order_id' => null,
						'unscoped' => true,
						'exclude_sources' => $this->purchaseOnlySources(),
						'now'      => $now,
						'audit'    => 'transfer_out',
					)
				);
				$in  = $this->doCredit(
					$this->creditParams(
						$toUser,
						$currency,
						$amount,
						'transfer_in',
						array(
							'details'  => $details . ' (from user #' . $fromUser . ')',
							'actor_id' => $fromUser,
						),
						$now
					)
				);
				return array(
					'from_user'          => $fromUser,
					'to_user'            => $toUser,
					'currency'           => $currency,
					'amount'             => $amount->toDecimalString(),
					'debit_transaction'  => $out['transaction_id'],
					'credit_transaction' => $in['transaction_id'],
					'batch_id'           => $in['batch_id'],
				);
			}
		);
	}

	/**
	 * Expire every active batch whose expires_at <= $now. Idempotent per batch
	 * (key expiry:batch:{id}). One failing batch does not stop the others. $source limits it to one batch source.
	 *
	 * @return array{expired:array[],errors:array<int,string>}
	 */
	public function expireDueBatches( ?string $now = null, ?string $source = null ): array {
		$now    = null === $now ? $this->now() : $now;
		$result = array(
			'expired' => array(),
			'errors'  => array(),
		);
		foreach ( $this->store->dueBatches( $now, 500, $source ) as $due ) {
			$id     = (int) $due['id'];
			$userId = (int) $due['user_id'];
			try {
				$r = $this->atomic(
					'expiry:batch:' . $id,
					'expiry',
					array( $userId ),
					$now,
					function () use ( $id, $userId, $now ) {
						$b = $this->store->getBatch( $id );
						if ( null === $b || 'active' !== $b['status'] || null === $b['expires_at'] || strcmp( (string) $b['expires_at'], $now ) > 0 ) {
							return array(
								'batch_id' => $id,
								'skipped'  => true,
							);
						}
						return $this->expireBatchInTx( $b, $now );
					}
				);
				if ( empty( $r['skipped'] ) ) {
					$result['expired'][] = $r;
				}
			} catch ( \Throwable $e ) {
				$result['errors'][ $id ] = $e->getMessage();
			}
		}
		return $result;
	}

	/**
	 * Request a withdrawal: debits (holds) the amount immediately. Only unscoped batches.
	 *
	 * @param array $opts idempotency_key (required), note.
	 * @return array withdrawal_id, transaction_id, ...
	 */
	public function requestWithdrawal( int $userId, string $currency, $amount, array $opts = array() ): array {
		$this->requireFeature( 'withdrawals' );
		$this->refuseFrozen( $userId );
		$currency = Currency::normalize( $currency );
		$amount   = $this->positive( $amount );
		$this->assertUser( $userId );
		$min = Money::fromNumeric( (string) $this->option( 'dr_wallet_withdraw_min', '0' ) );
		if ( $min->isPositive() && $amount->compare( $min ) < 0 ) {
			throw new InvalidOperation( 'Amount is below the minimum withdrawal.' );
		}
		$key  = $this->requireKey( $opts );
		$now  = $this->now();
		$note = isset( $opts['note'] ) ? (string) $opts['note'] : '';
		return $this->atomic(
			$key,
			'withdrawal_request',
			array( $userId ),
			$now,
			function () use ( $userId, $currency, $amount, $note, $now ) {
				$debit = $this->doDebit(
					array(
						'user_id'  => $userId,
						'currency' => $currency,
						'amount'   => $amount,
						'kind'     => 'withdrawal_hold',
						'mode'     => 'wallet_withdrawal',
						'actor'    => $userId,
						'details'  => 'Withdrawal request (held)',
						'reason'   => null,
						'order_id' => null,
						'unscoped' => true,
						'exclude_sources' => $this->purchaseOnlySources(),
						'now'      => $now,
						'audit'    => null,
					)
				);
				$wid   = $this->store->insertWithdrawal(
					array(
						'user_id'      => $userId,
						'currency'     => $currency,
						'amount'       => $amount->toDecimalString(),
						'status'       => 'pending',
						'note'         => $note,
						'admin_note'   => null,
						'created_at'   => $now,
						'processed_at' => null,
						'processed_by' => null,
						// Where the hold came from, so a rejection gives each part back to its own batch (expiry kept).
						'hold_batches' => json_encode( $debit['batches'] ),
					)
				);
				$this->audit( $userId, 'withdrawal_requested', $userId, array(
					'withdrawal_id' => $wid,
					'currency'      => $currency,
					'amount'        => $amount->toDecimalString(),
				), $now );
				return array(
					'withdrawal_id'  => $wid,
					'user_id'        => $userId,
					'currency'       => $currency,
					'amount'         => $amount->toDecimalString(),
					'transaction_id' => $debit['transaction_id'],
				);
			}
		);
	}

	/**
	 * Approve or reject a pending withdrawal. Requires manage_woocommerce.
	 * Idempotent: key withdrawal:{id}:decision; a repeat with the other decision throws.
	 *
	 * @param string $decision 'approve' or 'reject'.
	 */
	public function decideWithdrawal( int $withdrawalId, string $decision, int $adminId, string $note = '', ?string $apiActor = null ): array {
		if ( ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
			throw new \InvalidArgumentException( 'Decision must be approve or reject.' );
		}
		$this->authorizeActor( $adminId, null === $apiActor ? array() : array( 'api_actor' => $apiActor ) );
		$label = null === $apiActor ? null : self::apiActor( array( 'api_actor' => $apiActor ) );
		$w = $this->store->getWithdrawal( $withdrawalId, false );
		if ( null === $w ) {
			throw new InvalidOperation( 'Unknown withdrawal.' );
		}
		$userId = (int) $w['user_id'];
		$now    = $this->now();
		$result = $this->atomic(
			'withdrawal:' . $withdrawalId . ':decision',
			'withdrawal_decision',
			array( $userId ),
			$now,
			function () use ( $withdrawalId, $decision, $adminId, $note, $userId, $now, $label ) {
				$row = $this->store->getWithdrawal( $withdrawalId, true );
				if ( null === $row || 'pending' !== $row['status'] ) {
					throw new InvalidOperation( 'Withdrawal is not pending.' );
				}
				$txId   = null;
				$status = 'approved';
				$back = 'reject' === $decision ? $this->holdBatches( $row, $userId ) : null;
				if ( null !== $back ) {
					// Each part goes back to the batch it was held from: its source, reference and expiry are kept.
					$status = 'rejected';
					$txId   = $this->giveBack( $userId, (string) $row['currency'], $back, 'withdrawal_refund', 'Withdrawal rejected - amount returned', $adminId, $now, array( 'kind' => 'withdrawal_return', 'reason' => $note ) + ( null === $label ? array() : array( 'actor' => $label ) ) );
				} elseif ( 'reject' === $decision ) {
					// A withdrawal made before the hold was recorded: returned as an ordinary credit (the old behaviour).
					$status = 'rejected';
					$credit = $this->doCredit(
						$this->creditParams(
							$userId,
							$row['currency'],
							Money::fromDecimalString( (string) $row['amount'] ),
							'withdrawal_refund',
							array(
								'details'  => 'Withdrawal rejected - amount returned',
								'actor_id' => $adminId,
								'reason'   => $note,
								'api_actor' => $label,
							),
							$now
						)
					);
					$txId   = $credit['transaction_id'];
				}
				$this->store->updateWithdrawal(
					$withdrawalId,
					array(
						'status'       => $status,
						'admin_note'   => $note,
						'processed_at' => $now,
						'processed_by' => $adminId,
					)
				);
				$this->audit( $adminId, 'withdrawal_' . $status, $userId, array(
					'withdrawal_id' => $withdrawalId,
					'currency'      => $row['currency'],
					'amount'        => $row['amount'],
					'note'          => $note,
				) + ( null === $label ? array() : array( 'actor' => $label ) ), $now );
				return array(
					'withdrawal_id'  => $withdrawalId,
					'decision'       => $decision,
					'status'         => $status,
					'transaction_id' => $txId,
				);
			}
		);
		if ( $result['decision'] !== $decision ) {
			throw new InvalidOperation( 'Withdrawal was already decided differently.' );
		}
		return $result;
	}

	/**
	 * Normalised debit scope filter: null only when no filter was given. A given filter that decodes to
	 * nothing (e.g. '' or junk) matches no batch; it must never widen to "every batch".
	 */
	private static function scopeFilter( array $opts ): ?array {
		if ( ! isset( $opts['scope_filter'] ) ) {
			return null;
		}
		$f = Scope::decode( $opts['scope_filter'] );
		return null === $f ? array( 'products' => array(), 'categories' => array() ) : $f;
	}

	/**
	 * Run caller work (code redemption, discount usage, admin code actions) inside the SAME
	 * transaction protocol as every ledger write: user rows locked, idempotency key reserved,
	 * legacy balance migrated first, result stored. The result must be JSON-safe and must never
	 * contain secrets (it is persisted in dr_wallet_operations).
	 *
	 * @param int[]    $userIds Users to lock (at least one).
	 * @param callable $work    Returns the result array. Inside it use creditWithin()/auditWithin().
	 */
	public function atomicOp( string $key, string $operation, array $userIds, callable $work ): array {
		$key = $this->requireKey( array( 'idempotency_key' => $key ) );
		if ( empty( $userIds ) ) {
			throw new \InvalidArgumentException( 'atomicOp needs at least one user id.' );
		}
		return $this->atomic( $key, $operation, $userIds, $this->now(), $work );
	}

	/**
	 * Credit inside an open atomicOp() transaction (no own transaction or idempotency key).
	 *
	 * @param array $opts Same keys as credit() except idempotency_key.
	 */
	public function creditWithin( int $userId, string $currency, $amount, string $source, array $opts = array() ): array {
		if ( ! $this->inTx ) {
			throw new \LogicException( 'creditWithin() needs an open ledger transaction.' );
		}
		if ( ! in_array( $source, self::SOURCES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown batch source: ' . $source );
		}
		$this->assertUser( $userId );
		if ( ! in_array( $userId, $this->txUsers, true ) ) {
			// Only users locked and migrated by this atomicOp(); anyone else would skip the lock and the legacy migration.
			throw new \LogicException( 'creditWithin() user is not locked by the open transaction.' );
		}
		$p = $this->creditParams( $userId, Currency::normalize( $currency ), $this->positive( $amount ), $source, $opts, $this->now() );
		return $this->doCredit( $p );
	}

	/**
	 * Customer-initiated debit inside an open atomicOp() transaction (content unlock). Unlike debit() it needs no
	 * administrator: the caller has already authenticated the customer. Only unscoped batches are spent
	 * (spending order: expiring first). Throws InsufficientBalance before any write.
	 *
	 * @param array $opts details, order_id (unused), audit (audit action name, default none).
	 */
	public function debitWithin( int $userId, string $currency, $amount, array $opts = array() ): array {
		if ( ! $this->inTx ) {
			throw new \LogicException( 'debitWithin() needs an open ledger transaction.' );
		}
		$this->assertUser( $userId );
		if ( ! in_array( $userId, $this->txUsers, true ) ) {
			throw new \LogicException( 'debitWithin() user is not locked by the open transaction.' );
		}
		$this->refuseFrozen( $userId );
		return $this->doDebit(
			array(
				'user_id'  => $userId,
				'currency' => Currency::normalize( $currency ),
				'amount'   => $this->positive( $amount ),
				'kind'     => 'content_unlock',
				'mode'     => 'wallet_content_unlock',
				'actor'    => $userId,
				'details'  => isset( $opts['details'] ) ? (string) $opts['details'] : 'Content unlock',
				'reason'   => null,
				'order_id' => null,
				'unscoped' => true,
				'now'      => $this->now(),
				'audit'    => isset( $opts['audit'] ) ? (string) $opts['audit'] : '',
			)
		);
	}

	/** Audit row inside an open atomicOp() transaction. */
	public function auditWithin( int $actor, string $action, ?int $userId, array $payload ): void {
		if ( ! $this->inTx ) {
			throw new \LogicException( 'auditWithin() needs an open ledger transaction.' );
		}
		$this->audit( $actor, $action, $userId, $payload, $this->now() );
	}

	/** True while a ledger transaction is open (used by Migration::ensureUser). */
	public function inTransaction(): bool {
		return $this->inTx;
	}

	/**
	 * Make sure the user's legacy balance is migrated (idempotent).
	 * Inside a ledger transaction it joins it; otherwise it runs its own atomic operation
	 * under key `migration:user:{id}`. Prefer Migration::ensureUser().
	 *
	 * @return bool True when this call wrote the migration marker (and a batch if a balance was found).
	 */
	public function migrateLegacyUser( int $userId ): bool {
		$this->assertUser( $userId );
		$now = $this->now();
		if ( $this->inTx ) {
			return $this->migrateLegacyInTx( $userId, $now );
		}
		$wrote = false;
		$this->atomic(
			Migration::key( $userId ),
			'credit',
			array( $userId ),
			$now,
			function () use ( $userId, $now, &$wrote ) {
				$wrote = true;
				return $this->legacyMigrationWork( $userId, $now );
			}
		);
		return $wrote;
	}

	/**
	 * Inside an open transaction: reserve `migration:user:{id}` and write the legacy batch.
	 * Always leaves a marker (even with nothing to migrate) so a later Migration::run() cannot
	 * migrate the mirror value that this plugin itself wrote.
	 */
	private function migrateLegacyInTx( int $userId, string $now ): bool {
		if ( method_exists( $this->store, 'legacyPaused' ) && $this->store->legacyPaused() ) {
			if ( method_exists( $this->store, 'noteLegacyUntouched' ) ) {
				$this->store->noteLegacyUntouched( $userId ); // The batch written now must not block the later migration.
			}
			return false; // No marker either: the balance is moved once its currency is known.
		}
		$key = Migration::key( $userId );
		if ( null !== $this->store->findOperation( $key ) ) {
			return false;
		}
		if ( ! $this->store->reserveOperation( $key, 'credit', $userId, $now ) ) {
			return false;
		}
		$result = $this->legacyMigrationWork( $userId, $now );
		$this->store->completeOperation( $key, array( '_operation' => 'credit' ) + $result );
		if ( method_exists( $this->store, 'clearLegacyUntouched' ) ) {
			$this->store->clearLegacyUntouched( $userId ); // Moved (or nothing to move): the flag has done its job.
		}
		return true;
	}

	/** @return array JSON-safe result stored under the migration key. */
	private function legacyMigrationWork( int $userId, string $now ): array {
		$balance = Migration::legacyBalance( $this->store, $userId );
		if ( null === $balance ) {
			return array(
				'user_id'  => $userId,
				'migrated' => false,
			);
		}
		$cur = $this->legacyCurrency();
		$r   = $this->doCredit(
			$this->creditParams(
				$userId,
				$cur,
				$balance,
				'legacy_migration',
				array(
					'details'          => 'Migrated from the legacy wallet',
					'skip_transaction' => true,
					'actor_id'         => 0,
				),
				$now
			)
		);
		return $r + array( 'migrated' => true );
	}

	/* ------------------------------------------------------------------ */
	/* Internals (always called inside atomic())                          */
	/* ------------------------------------------------------------------ */

	/* ------------------------------------------------------------------ */
	/* Platform credits (cashback sent by an outside platform)            */
	/* ------------------------------------------------------------------ */

	/** Idempotency key of the credit for a reference. */
	public static function platformCreditKey( string $ref ): string {
		return 'platform_credit:' . strtolower( $ref ); // References are not case-sensitive, whatever the DB collation.
	}

	/** Idempotency key of the cancellation for a reference. */
	public static function platformCancelKey( string $ref ): string {
		return 'platform_cancel:' . strtolower( $ref );
	}

	/**
	 * Credit a `platform_cashback` batch once per reference. A repeat with the same reference returns the first result
	 * with `duplicate` = true and nothing new is written; a repeat that names another user, currency or amount is
	 * refused (InvalidOperation "ref_conflict") instead of silently answering for a different credit.
	 *
	 * @param string      $ref       Caller reference (validated by the caller: 1-100 safe characters).
	 * @param string      $expiresAt UTC "Y-m-d H:i:s", in the future.
	 * @param array       $opts      details (history text), source_label (caller's source name), mute_expiry_notice (bool).
	 * @return array batch_id, transaction_id, user_id, currency, amount, expires_at, ref, source_label, duplicate.
	 */
	public function platformCredit( int $userId, string $currency, $amount, string $ref, string $expiresAt, array $opts = array() ): array {
		$this->requireFeature( 'platform_cashback' );
		$currency = Currency::normalize( $currency );
		$amount   = $this->positive( $amount );
		$this->assertUser( $userId );
		$ref = $this->requireRef( $ref );
		$now = $this->now();
		$p   = $this->creditParams(
			$userId,
			$currency,
			$amount,
			self::PLATFORM_SOURCE,
			array(
				'expires_at'         => $expiresAt,
				'reason'             => $ref,
				'details'            => isset( $opts['details'] ) && '' !== (string) $opts['details'] ? (string) $opts['details'] : 'Cashback (ref ' . $ref . ')',
				'mute_expiry_notice' => ! empty( $opts['mute_expiry_notice'] ),
			),
			$now
		);
		$label = isset( $opts['source_label'] ) ? (string) $opts['source_label'] : '';
		$fresh = false;
		$out   = $this->atomic(
			self::platformCreditKey( $ref ),
			'platform_credit',
			array( $userId ),
			$now,
			function () use ( $p, $ref, $label, &$fresh ) {
				$fresh = true;
				$r     = $this->doCredit( $p );
				$this->audit( 0, 'platform_credit', $p['user_id'], array(
					'batch_id'   => $r['batch_id'],
					'ref'        => $ref,
					'source'     => $label,
					'currency'   => $p['currency'],
					'amount'     => $r['amount'],
					'expires_at' => $p['expires_at'],
				), $p['now'] );
				return $r + array(
					'expires_at'   => $p['expires_at'],
					'ref'          => $ref,
					'source_label' => $label,
				);
			}
		);
		if ( ! $fresh ) {
			$same = (int) $out['user_id'] === $userId && (string) $out['currency'] === $currency
				&& Money::fromDecimalString( (string) $out['amount'] )->compare( $amount ) === 0;
			if ( ! $same ) {
				throw new InvalidOperation( 'ref_conflict' );
			}
		}
		$out['duplicate'] = ! $fresh;
		return $out;
	}

	/**
	 * Cancel the credit of a reference: only what is still unspent is removed (one debit transaction, batch status
	 * `cancelled`). Spent money stays spent; an expired part is reported, not removed twice. Idempotent per reference.
	 *
	 * @param array $opts details (history text).
	 * @return array ref, user_id, currency, amount, removed, spent, expired, transaction_id|null, duplicate.
	 * @throws InvalidOperation "not_found" when the reference was never credited.
	 */
	public function platformCancel( string $ref, array $opts = array() ): array {
		$this->requireFeature( 'platform_cashback' );
		$ref    = $this->requireRef( $ref );
		$credit = $this->store->findOperation( self::platformCreditKey( $ref ) );
		if ( null === $credit || empty( $credit['batch_id'] ) ) {
			throw new InvalidOperation( 'not_found' );
		}
		$batchId = (int) $credit['batch_id'];
		$userId  = (int) $credit['user_id'];
		$details = isset( $opts['details'] ) && '' !== (string) $opts['details'] ? (string) $opts['details'] : 'Cashback cancelled (ref ' . $ref . ')';
		$now     = $this->now();
		$fresh   = false;
		$out     = $this->atomic(
			self::platformCancelKey( $ref ),
			'platform_cancel',
			array( $userId ),
			$now,
			function () use ( $batchId, $userId, $ref, $details, $now, &$fresh ) {
				$fresh = true;
				$b     = $this->store->getBatch( $batchId );
				if ( null === $b ) {
					throw new InvalidOperation( 'not_found' );
				}
				$amount = Money::fromDecimalString( (string) $b['amount'] );
				// Its date passed before the hourly job ran: it expired (history says so), it is not "removed".
				if ( 'active' === $b['status'] && null !== $b['expires_at'] && strcmp( (string) $b['expires_at'], $now ) <= 0 ) {
					$this->expireBatchInTx( $b, $now );
					$b = $this->store->getBatch( $batchId );
				}
				$removed = 'active' === $b['status'] ? Money::fromDecimalString( (string) $b['remaining'] ) : Money::zero();
				$txId    = null;
				if ( $removed->isPositive() ) {
					$txId = $this->store->insertTransaction(
						array(
							'user_id'           => $userId,
							'category'          => 'debit',
							'amount'            => $removed->toDecimalString(),
							'currency'          => $b['currency'],
							'mode'              => 'wallet_cashback_cancel',
							'details'           => $details,
							'created_by'        => 0,
							'original_amount'   => $removed->toDecimalString(),
							'original_currency' => $b['currency'],
							'original_rate'     => '1',
						)
					);
					$this->store->insertUsage(
						array(
							'batch_id'       => $batchId,
							'user_id'        => $userId,
							'amount'         => $removed->toDecimalString(),
							'order_id'       => null,
							'transaction_id' => $txId,
							'kind'           => 'cancel',
							'created_at'     => $now,
						)
					);
				}
				// Also a fully spent credit: an order cancelled later gives its share back, and it must not come back to life.
				if ( in_array( (string) $b['status'], array( 'active', 'exhausted' ), true ) ) {
					$this->store->updateBatch( $batchId, Money::zero()->toDecimalString(), 'cancelled' );
				}
				// amount = still there + spent (net of what cancelled orders gave back) + expired.
				$used    = $this->store->usageTotals( $batchId );
				$expired = isset( $used['expiry'] ) ? Money::fromDecimalString( (string) $used['expiry'] ) : Money::zero();
				$spent   = $amount->sub( $removed )->sub( $expired );
				if ( $spent->isNegative() ) {
					$spent = Money::zero();
				}
				$this->audit( 0, 'platform_cancel', $userId, array(
					'batch_id' => $batchId,
					'ref'      => $ref,
					'currency' => $b['currency'],
					'removed'  => $removed->toDecimalString(),
					'spent'    => $spent->toDecimalString(),
					'expired'  => $expired->toDecimalString(),
				), $now );
				$this->syncMirror( $userId, $now );
				return array(
					'ref'            => $ref,
					'batch_id'       => $batchId,
					'user_id'        => $userId,
					'currency'       => (string) $b['currency'],
					'amount'         => $amount->toDecimalString(),
					'removed'        => $removed->toDecimalString(),
					'spent'          => $spent->toDecimalString(),
					'expired'        => $expired->toDecimalString(),
					'transaction_id' => $txId,
				);
			}
		);
		$out['duplicate'] = ! $fresh;
		return $out;
	}

	/**
	 * Stored result of the credit of a reference (null when none, or still being written). Read-only.
	 */
	public function platformCreditFor( string $ref ): ?array {
		$ref = $this->requireRef( $ref );
		$r   = $this->store->findOperation( self::platformCreditKey( $ref ) );
		if ( null === $r || empty( $r['batch_id'] ) ) {
			return null;
		}
		unset( $r['_operation'] );
		return $r;
	}

	/**
	 * Batch sources that a cancelled order gives back to the same batch (same source, reference and expiry) instead of
	 * as an ordinary open `refund` batch: platform cashback always, and all cashback while `cashback_purchase_only` is
	 * on. With both switches off and no platform credit ever made, nothing changes (the old behaviour).
	 *
	 * @return string[]
	 */
	public function restoredSources(): array {
		// Platform cashback stays purchase-only even after its switch is turned off (the switch only stops new credits);
		// a site that never had it has no such batch, so the old behaviour is unchanged.
		$out = array( self::PLATFORM_SOURCE );
		if ( call_user_func( $this->featuresFn, 'cashback_purchase_only' ) ) {
			$out = array_merge( $out, self::PURCHASE_ONLY_SOURCES );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Give back to the batch it came from what a cancelled order took from it: a refund line in the history, and the
	 * batch keeps its source, reference and expiry. Already past its expiry: it is given back and expires at once (two
	 * history lines). A cancelled platform credit: given back and removed again (the platform cancelled it).
	 * Idempotent per order, batch and payment attempt.
	 *
	 * @param object           $order  Needs get_id(), get_user_id().
	 * @param Money|string|int $amount What the order took from this batch.
	 * @param array            $opts   attempt (int), details.
	 */
	public function restoreToBatch( $order, int $batchId, $amount, array $opts = array() ): array {
		$this->requireFeature( 'refunds' );
		$amount  = $this->positive( $amount );
		$orderId = (int) $order->get_id();
		$userId  = (int) $order->get_user_id();
		$this->assertUser( $userId );
		$key = sprintf( 'order:%d:restore:%d', $orderId, $batchId );
		if ( ! empty( $opts['attempt'] ) ) {
			$key .= ':a' . (int) $opts['attempt'];
		}
		$details = isset( $opts['details'] ) ? (string) $opts['details'] : 'Refund to wallet for order #' . $orderId;
		$now     = $this->now();
		return $this->atomic(
			$key,
			'refund_restore',
			array( $userId ),
			$now,
			function () use ( $batchId, $userId, $orderId, $amount, $details, $now ) {
				$b = $this->store->getBatch( $batchId );
				if ( null === $b || (int) $b['user_id'] !== $userId ) {
					throw new InvalidOperation( 'The batch does not belong to the order customer.' );
				}
				$credit = $this->store->insertTransaction(
					array(
						'user_id'           => $userId,
						'category'          => 'credit',
						'amount'            => $amount->toDecimalString(),
						'currency'          => $b['currency'],
						'mode'              => 'wallet_refund',
						'details'           => $details,
						'created_by'        => 0,
						'original_amount'   => $amount->toDecimalString(),
						'original_currency' => $b['currency'],
						'original_rate'     => '1',
					)
				);
				$this->store->insertUsage(
					array(
						'batch_id'       => $batchId,
						'user_id'        => $userId,
						'amount'         => $amount->toDecimalString(),
						'order_id'       => $orderId,
						'transaction_id' => $credit,
						'kind'           => 'restore',
						'created_at'     => $now,
					)
				);
				$remaining = Money::fromDecimalString( (string) $b['remaining'] )->add( $amount );
				$state     = 'restored';
				if ( 'cancelled' === $b['status'] ) {
					$state = 'cancelled';
					$tx    = $this->store->insertTransaction(
						array(
							'user_id'           => $userId,
							'category'          => 'debit',
							'amount'            => $amount->toDecimalString(),
							'currency'          => $b['currency'],
							'mode'              => 'wallet_cashback_cancel',
							'details'           => $this->cancelDetails( $b ),
							'created_by'        => 0,
							'original_amount'   => $amount->toDecimalString(),
							'original_currency' => $b['currency'],
							'original_rate'     => '1',
						)
					);
					$this->store->insertUsage(
						array(
							'batch_id'       => $batchId,
							'user_id'        => $userId,
							'amount'         => $amount->toDecimalString(),
							'order_id'       => null,
							'transaction_id' => $tx,
							'kind'           => 'cancel',
							'created_at'     => $now,
						)
					);
					$this->syncMirror( $userId, $now );
				} elseif ( null !== $b['expires_at'] && strcmp( (string) $b['expires_at'], $now ) <= 0 ) {
					$state = 'expired';
					$this->store->updateBatch( $batchId, $remaining->toDecimalString(), (string) $b['status'] );
					$this->expireBatchInTx( array( 'remaining' => $remaining->toDecimalString() ) + $b, $now );
				} else {
					$this->store->updateBatch( $batchId, $remaining->toDecimalString(), 'active' );
					$this->syncMirror( $userId, $now );
				}
				$this->audit( 0, 'refund_restore', $userId, array(
					'batch_id' => $batchId,
					'order_id' => $orderId,
					'currency' => $b['currency'],
					'amount'   => $amount->toDecimalString(),
					'state'    => $state,
				), $now );
				return array(
					'batch_id'       => $batchId,
					'transaction_id' => $credit,
					'user_id'        => $userId,
					'currency'       => (string) $b['currency'],
					'amount'         => $amount->toDecimalString(),
					'state'          => $state,
				);
			}
		);
	}

	/**
	 * The batches a withdrawal hold was taken from, or null (an older withdrawal, or a batch that no longer fits):
	 * then the rejection returns an ordinary credit, as before.
	 *
	 * @return array<int,Money>|null batch id => amount.
	 */
	private function holdBatches( array $row, int $userId ): ?array {
		$parts = isset( $row['hold_batches'] ) ? json_decode( (string) $row['hold_batches'], true ) : null;
		if ( ! is_array( $parts ) || array() === $parts ) {
			return null;
		}
		$out   = array();
		$total = Money::zero();
		foreach ( $parts as $p ) {
			$id = isset( $p['batch_id'] ) ? (int) $p['batch_id'] : 0;
			$b  = $id > 0 ? $this->store->getBatch( $id ) : null;
			if ( null === $b || (int) $b['user_id'] !== $userId || (string) $b['currency'] !== (string) $row['currency'] || 'cancelled' === $b['status'] ) {
				return null;
			}
			$amt        = Money::fromDecimalString( (string) $p['amount'] );
			$out[ $id ] = isset( $out[ $id ] ) ? $out[ $id ]->add( $amt ) : $amt;
			$total      = $total->add( $amt );
		}
		return 0 === $total->compare( Money::fromDecimalString( (string) $row['amount'] ) ) ? $out : null;
	}

	/**
	 * Give amounts back to the batches they came from, inside the open transaction: one credit line in the history, a
	 * usage row per batch, and each batch keeps its source, reference and expiry. A batch already past its expiry is
	 * given back and expires at once (two history lines), as a restored order share does.
	 *
	 * @param array<int,Money> $parts batch id => amount.
	 * @param array            $extra kind (usage kind), reason, actor (audit).
	 */
	private function giveBack( int $userId, string $currency, array $parts, string $mode, string $details, int $actor, string $now, array $extra ): int {
		$total = Money::zero();
		foreach ( $parts as $amt ) {
			$total = $total->add( $amt );
		}
		$tx = $this->store->insertTransaction(
			array(
				'user_id'           => $userId,
				'category'          => 'credit',
				'amount'            => $total->toDecimalString(),
				'currency'          => $currency,
				'mode'              => $mode,
				'details'           => $details,
				'created_by'        => $actor,
				'original_amount'   => $total->toDecimalString(),
				'original_currency' => $currency,
				'original_rate'     => '1',
			)
		);
		$audit = array();
		foreach ( $parts as $batchId => $amt ) {
			$b = $this->store->getBatch( (int) $batchId );
			$this->store->insertUsage(
				array(
					'batch_id'       => (int) $batchId,
					'user_id'        => $userId,
					'amount'         => $amt->toDecimalString(),
					'order_id'       => null,
					'transaction_id' => $tx,
					'kind'           => isset( $extra['kind'] ) ? (string) $extra['kind'] : 'restore',
					'created_at'     => $now,
				)
			);
			$remaining = Money::fromDecimalString( (string) $b['remaining'] )->add( $amt );
			if ( null !== $b['expires_at'] && strcmp( (string) $b['expires_at'], $now ) <= 0 ) {
				$this->store->updateBatch( (int) $batchId, $remaining->toDecimalString(), (string) $b['status'] );
				$this->expireBatchInTx( array( 'remaining' => $remaining->toDecimalString() ) + $b, $now );
			} else {
				$this->store->updateBatch( (int) $batchId, $remaining->toDecimalString(), 'active' );
			}
			$audit[] = array(
				'batch_id' => (int) $batchId,
				'amount'   => $amt->toDecimalString(),
			);
		}
		$this->audit( $actor, 'returned_to_batches', $userId, array(
			'currency' => $currency,
			'amount'   => $total->toDecimalString(),
			'batches'  => $audit,
		) + array_intersect_key( $extra, array( 'reason' => 1, 'actor' => 1 ) ), $now );
		$this->syncMirror( $userId, $now );
		return $tx;
	}

	/** History text of a cancelled platform credit. */
	private function cancelDetails( array $b ): string {
		$ref = (string) $b['reason'];
		$t   = (string) call_user_func( $this->textFn, 'cancel', array( 'ref' => $ref ) );
		return '' !== $t ? $t : 'Cashback cancelled (ref ' . $ref . ')';
	}

	/**
	 * Open platform credits of a user (active, unexpired, something left), soonest expiry first: the order they are spent in.
	 *
	 * @return array<int,array{batch_id:int,ref:string,currency:string,amount:string,remaining:string,expires_at:?string,created_at:string}>
	 */
	public function platformCredits( int $userId, ?string $now = null ): array {
		$out = array();
		$now = null === $now ? $this->now() : $now;
		foreach ( Allocator::sort( $this->store->activeBatches( $userId, null, $now ) ) as $b ) {
			if ( self::PLATFORM_SOURCE !== $b['source'] ) {
				continue;
			}
			$out[] = array(
				'batch_id'   => (int) $b['id'],
				'ref'        => (string) $b['reason'],
				'currency'   => (string) $b['currency'],
				'amount'     => Money::fromDecimalString( (string) $b['amount'] )->toDecimalString(),
				'remaining'  => Money::fromDecimalString( (string) $b['remaining'] )->toDecimalString(),
				'expires_at' => null === $b['expires_at'] ? null : (string) $b['expires_at'],
				'created_at' => (string) $b['created_at'],
			);
		}
		return $out;
	}

	/**
	 * Expire one batch inside the open transaction: a `wallet_expired` debit line for what is left, an expiry usage row,
	 * status `expired`. The caller has checked that it is due.
	 */
	private function expireBatchInTx( array $b, string $now ): array {
		$id        = (int) $b['id'];
		$userId    = (int) $b['user_id'];
		$remaining = Money::fromDecimalString( (string) $b['remaining'] );
		$txId      = null;
		if ( $remaining->isPositive() ) {
			$txId = $this->store->insertTransaction(
				array(
					'user_id'           => $userId,
					'category'          => 'debit',
					'amount'            => $remaining->toDecimalString(),
					'currency'          => $b['currency'],
					'mode'              => 'wallet_expired',
					'details'           => $this->expiryDetails( $b ),
					'created_by'        => 0,
					'original_amount'   => $remaining->toDecimalString(),
					'original_currency' => $b['currency'],
					'original_rate'     => '1',
				)
			);
			$this->store->insertUsage(
				array(
					'batch_id'       => $id,
					'user_id'        => $userId,
					'amount'         => $remaining->toDecimalString(),
					'order_id'       => null,
					'transaction_id' => $txId,
					'kind'           => 'expiry',
					'created_at'     => $now,
				)
			);
		}
		$this->store->updateBatch( $id, Money::zero()->toDecimalString(), 'expired' );
		$this->audit( 0, 'batch_expired', $userId, array(
			'batch_id'       => $id,
			'currency'       => $b['currency'],
			'expired_amount' => $remaining->toDecimalString(),
			'expires_at'     => $b['expires_at'],
		), $now );
		$this->syncMirror( $userId, $now );
		return array(
			'batch_id'       => $id,
			'user_id'        => $userId,
			'currency'       => $b['currency'],
			'expired_amount' => $remaining->toDecimalString(),
			'transaction_id' => $txId,
		);
	}

	/** History text of an expiry: platform cashback names its reference. */
	private function expiryDetails( array $b ): string {
		if ( self::PLATFORM_SOURCE === $b['source'] && null !== $b['reason'] && '' !== (string) $b['reason'] ) {
			$t = (string) call_user_func( $this->textFn, 'platform_expired', array( 'ref' => (string) $b['reason'] ) );
			return '' !== $t ? $t : 'Cashback expired (ref ' . $b['reason'] . ')';
		}
		return 'Wallet balance expired (batch #' . (int) $b['id'] . ')';
	}

	/** One batch row, or null. */
	public function batch( int $id ): ?array {
		return $this->store->getBatch( $id );
	}

	/** Spendable cashback (the plugin's order cashback and platform cashback) in one currency. */
	public function cashbackBalance( int $userId, string $currency, ?string $now = null ): Money {
		$currency = Currency::normalize( $currency );
		$sum      = Money::zero();
		foreach ( $this->store->activeBatches( $userId, $currency, null === $now ? $this->now() : $now ) as $b ) {
			if ( in_array( (string) $b['source'], self::PURCHASE_ONLY_SOURCES, true ) ) {
				$sum = $sum->add( Money::fromDecimalString( (string) $b['remaining'] ) );
			}
		}
		return $sum;
	}

	/**
	 * Sources a withdrawal or a transfer may not take from. Platform cashback never leaves as money and never moves to
	 * another customer (an exception is a manual adjustment by the shop); the plugin's own order cashback follows it
	 * only while `cashback_purchase_only` is on. Empty with both switches off (the old behaviour).
	 *
	 * @return string[]
	 */
	public function purchaseOnlySources(): array {
		return $this->restoredSources();
	}

	/** Balance a withdrawal or a transfer may take: unscoped batches, minus purchase-only cashback. */
	public function withdrawableBalance( int $userId, string $currency, ?string $now = null ): Money {
		$currency = Currency::normalize( $currency );
		$skip     = $this->purchaseOnlySources();
		$sum      = Money::zero();
		foreach ( $this->store->activeBatches( $userId, $currency, null === $now ? $this->now() : $now ) as $b ) {
			if ( null === $b['scope'] && ! in_array( (string) $b['source'], $skip, true ) ) {
				$sum = $sum->add( Money::fromDecimalString( (string) $b['remaining'] ) );
			}
		}
		return $sum;
	}

	/** A reference: 1-100 characters, letters, digits and . _ : # / - (no spaces), starting with a letter or a digit. */
	public static function validRef( string $ref ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:#\/-]{0,99}$/D', $ref );
	}

	private function requireRef( string $ref ): string {
		$ref = trim( $ref );
		if ( ! self::validRef( $ref ) ) {
			throw new \InvalidArgumentException( 'invalid_ref' );
		}
		return $ref;
	}

	/**
	 * Run $work inside one transaction with the locking + idempotency protocol.
	 *
	 * @param int[]    $userIds Users to lock (sorted ascending here).
	 * @param callable $work    Returns the JSON-safe result array.
	 */
	private function atomic( string $key, string $operation, array $userIds, string $now, callable $work ): array {
		if ( $this->inTx ) {
			throw new \LogicException( 'Nested ledger transactions are not supported.' );
		}
		$userIds = array_values( array_unique( array_map( 'intval', $userIds ) ) );
		sort( $userIds );

		$this->store->begin();
		$this->inTx    = true;
		$this->txUsers = $userIds;
		try {
			foreach ( $userIds as $uid ) {
				$this->store->lockUser( $uid );
			}
			$existing = $this->store->findOperation( $key );
			if ( null === $existing && ! $this->store->reserveOperation( $key, $operation, $userIds[0], $now ) ) {
				$existing = $this->store->findOperation( $key ); // Lost a race on the UNIQUE key.
				if ( null === $existing ) {
					throw new InvalidOperation( 'Operation is already in progress: ' . $key );
				}
			}
			if ( null !== $existing ) {
				// A committed operation always carries its result; an empty payload means it never completed.
				if ( array() === $existing ) {
					throw new InvalidOperation( 'Operation is already in progress: ' . $key );
				}
				// The same key reused for a different operation must not return a foreign "success"
				// (e.g. a caller key equal to order:{id}:spend would mark the order paid without a debit).
				if ( isset( $existing['_operation'] ) && $existing['_operation'] !== $operation ) {
					throw new InvalidOperation( 'Idempotency key already used by another operation: ' . $key );
				}
				unset( $existing['_operation'] );
				$this->store->rollback(); // Nothing was written; release locks.
				$this->inTx    = false;
				$this->txUsers = array();
				return $existing;
			}
			// The legacy wallet balance must become a batch BEFORE the first write for the user,
			// otherwise the mirror overwrite would lose it (and a later migration would double count).
			foreach ( $userIds as $uid ) {
				$this->migrateLegacyInTx( $uid, $now );
			}
			$result = $work();
			$this->store->completeOperation( $key, array( '_operation' => $operation ) + $result );
			// Out of the transaction BEFORE commit: commit() fires the connector events, and a listener may start a new
			// ledger operation.
			$this->inTx    = false;
			$this->txUsers = array();
			$this->store->commit();
			return $result;
		} catch ( \Throwable $e ) {
			$this->inTx    = false;
			$this->txUsers = array();
			$this->store->rollback();
			throw $e;
		}
	}

	/** Build the parameter array consumed by doCredit(). */
	private function creditParams( int $userId, string $currency, Money $amount, string $source, array $opts, string $now ): array {
		$expires = isset( $opts['expires_at'] ) ? $opts['expires_at'] : null;
		if ( null !== $expires ) {
			if ( ! is_string( $expires ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $expires ) ) {
				throw new \InvalidArgumentException( 'expires_at must be a UTC "Y-m-d H:i:s" string or null.' );
			}
			if ( strcmp( $expires, $now ) <= 0 ) {
				throw new \InvalidArgumentException( 'expires_at must be in the future.' );
			}
		}
		$scope = isset( $opts['scope'] ) ? Scope::decode( $opts['scope'] ) : null;
		return array(
			'user_id'          => $userId,
			'currency'         => $currency,
			'amount'           => $amount,
			'source'           => $source,
			'expires_at'       => $expires,
			'scope'            => $scope,
			'actor'            => isset( $opts['actor_id'] ) ? (int) $opts['actor_id'] : 0,
			'actor_label'      => self::apiActor( $opts ),
			'reason'           => isset( $opts['reason'] ) ? (string) $opts['reason'] : null,
			'notify'           => ! empty( $opts['notify_customer'] ) ? 1 : 0,
			'details'          => isset( $opts['details'] ) ? (string) $opts['details'] : 'Wallet credit (' . $source . ')',
			'order_id'         => isset( $opts['order_id'] ) ? (int) $opts['order_id'] : null,
			'skip_transaction' => ! empty( $opts['skip_transaction'] ),
			'mute_expiry'      => ! empty( $opts['mute_expiry_notice'] ),
			'now'              => $now,
		);
	}

	private function doCredit( array $p ): array {
		/** @var Money $amount */
		$amount  = $p['amount'];
		$batchId = $this->store->insertBatch(
			array(
				'user_id'            => $p['user_id'],
				'currency'           => $p['currency'],
				'amount'             => $amount->toDecimalString(),
				'remaining'          => $amount->toDecimalString(),
				'expires_at'         => $p['expires_at'],
				'scope'              => $p['scope'],
				'source'             => $p['source'],
				'status'             => 'active',
				// A muted credit is marked as already notified, so the plugin's own expiry email never goes out for it.
				'expiry_notified_at' => ! empty( $p['mute_expiry'] ) && null !== $p['expires_at'] ? $p['now'] : null,
				'created_at'         => $p['now'],
				'created_by'         => $p['actor'],
				'reason'             => $p['reason'],
				'notify_customer'    => $p['notify'],
			)
		);
		$txId = null;
		if ( ! $p['skip_transaction'] ) {
			$txId = $this->store->insertTransaction(
				array(
					'user_id'           => $p['user_id'],
					'category'          => 'credit',
					'amount'            => $amount->toDecimalString(),
					'currency'          => $p['currency'],
					'mode'              => self::creditMode( $p['source'] ),
					'source'            => $p['source'], // Not a column: only for the connector event (dropped by LegacyTx::shape).
					'details'           => $p['details'],
					'created_by'        => $p['actor'],
					'original_amount'   => $amount->toDecimalString(),
					'original_currency' => $p['currency'],
					'original_rate'     => '1',
				)
			);
		}
		if ( in_array( $p['source'], array( 'admin', 'legacy_migration', 'transfer_in', 'withdrawal_refund' ), true ) ) {
			$this->audit( $p['actor'], 'credit_' . $p['source'], $p['user_id'], array(
				'batch_id'   => $batchId,
				'currency'   => $p['currency'],
				'amount'     => $amount->toDecimalString(),
				'expires_at' => $p['expires_at'],
				'scope'      => $p['scope'],
				'reason'     => $p['reason'],
			) + self::actorPayload( $p ), $p['now'] );
		}
		$this->syncMirror( $p['user_id'], $p['now'] );
		return array(
			'batch_id'       => $batchId,
			'transaction_id' => $txId,
			'user_id'        => $p['user_id'],
			'currency'       => $p['currency'],
			'amount'         => $amount->toDecimalString(),
			'source'         => $p['source'],
		);
	}

	/**
	 * Consume `amount` from the user's batches in spending order.
	 * Plans first and throws InsufficientBalance before any write.
	 */
	private function doDebit( array $p ): array {
		/** @var Money $amount */
		$amount  = $p['amount'];
		$batches = $this->store->activeBatches( $p['user_id'], $p['currency'], $p['now'] );
		if ( $p['unscoped'] ) {
			$batches = array_values(
				array_filter(
					$batches,
					static function ( $b ) {
						return null === $b['scope'];
					}
				)
			);
		}
		if ( ! empty( $p['exclude_sources'] ) ) {
			$skip    = (array) $p['exclude_sources'];
			$batches = array_values(
				array_filter(
					$batches,
					static function ( $b ) use ( $skip ) {
						return ! in_array( (string) $b['source'], $skip, true );
					}
				)
			);
		}
		if ( isset( $p['scope_filter'] ) && is_array( $p['scope_filter'] ) ) {
			$filter  = $p['scope_filter'];
			$batches = array_values(
				array_filter(
					$batches,
					static function ( $b ) use ( $filter ) {
						return Scope::containedIn( $b['scope'], $filter );
					}
				)
			);
		}
		$left = $amount;
		$plan = array();
		foreach ( Allocator::sort( $batches ) as $b ) {
			if ( ! $left->isPositive() ) {
				break;
			}
			$remaining = Money::fromDecimalString( (string) $b['remaining'] );
			$take      = Money::min( $remaining, $left );
			if ( ! $take->isPositive() ) {
				continue;
			}
			$plan[] = array( $b, $take, $remaining->sub( $take ) );
			$left   = $left->sub( $take );
		}
		if ( $left->isPositive() ) {
			throw new InsufficientBalance( 'Insufficient wallet balance.' );
		}
		$txId    = $this->store->insertTransaction(
			array(
				'user_id'           => $p['user_id'],
				'category'          => 'debit',
				'amount'            => $amount->toDecimalString(),
				'currency'          => $p['currency'],
				'mode'              => $p['mode'],
				'details'           => $p['details'],
				'created_by'        => $p['actor'],
				'original_amount'   => $amount->toDecimalString(),
				'original_currency' => $p['currency'],
				'original_rate'     => '1',
			)
		);
		$batchesOut = array();
		foreach ( $plan as $step ) {
			list( $b, $take, $new ) = $step;
			$this->store->updateBatch( (int) $b['id'], $new->toDecimalString(), $new->isZero() ? 'exhausted' : 'active' );
			$this->store->insertUsage(
				array(
					'batch_id'       => (int) $b['id'],
					'user_id'        => $p['user_id'],
					'amount'         => $take->toDecimalString(),
					'order_id'       => $p['order_id'],
					'transaction_id' => $txId,
					'kind'           => $p['kind'],
					'created_at'     => $p['now'],
				)
			);
			$batchesOut[] = array(
				'batch_id' => (int) $b['id'],
				'amount'   => $take->toDecimalString(),
			);
		}
		if ( $p['audit'] ) {
			$this->audit( $p['actor'], $p['audit'], $p['user_id'], array(
				'currency' => $p['currency'],
				'amount'   => $amount->toDecimalString(),
				'reason'   => $p['reason'],
				'batches'  => $batchesOut,
			) + self::actorPayload( $p ), $p['now'] );
		}
		$this->syncMirror( $p['user_id'], $p['now'] );
		return array(
			'transaction_id' => $txId,
			'user_id'        => $p['user_id'],
			'currency'       => $p['currency'],
			'amount'         => $amount->toDecimalString(),
			'batches'        => $batchesOut,
		);
	}

	/** Mirror the user's balance in the legacy currency to `_current_woo_wallet_balance`. */
	private function syncMirror( int $userId, string $now ): void {
		$total = $this->balance( $userId, $this->legacyCurrency(), $now );
		$this->store->setMirror( $userId, $total->toPlainString() );
	}

	private function audit( int $actor, string $action, ?int $userId, array $payload, string $now ): void {
		$this->store->insertAudit(
			array(
				'actor_id'   => $actor,
				'action'     => $action,
				'user_id'    => $userId,
				'payload'    => $payload,
				'created_at' => $now,
			)
		);
	}

	/** Map a batch source to the legacy `mode` column. */
	public static function creditMode( string $source ): string {
		$map = array(
			'legacy_migration'  => 'wallet_migration',
			'admin'             => 'wallet_admin_credit',
			'refund'            => 'wallet_refund',
			'cashback'          => 'wallet_cashback',
			'transfer_in'       => 'wallet_transfer',
			'withdrawal_refund' => 'wallet_withdrawal',
			'platform_cashback' => 'wallet_cashback',
		);
		return isset( $map[ $source ] ) ? $map[ $source ] : 'wallet_' . $source;
	}

	/** @throws WalletFrozen When the customer's wallet waits for an admin's review. */
	private function refuseFrozen( int $userId ): void {
		if ( $userId > 0 && call_user_func( $this->frozenFn, $userId ) ) {
			throw new WalletFrozen( 'The wallet is frozen for review.' );
		}
	}

	private function requireFeature( string $feature ): void {
		if ( ! call_user_func( $this->featuresFn, $feature ) ) {
			throw new FeatureDisabled( 'Feature disabled: ' . $feature );
		}
	}

	/**
	 * Gate for admin-driven writes. Either a WordPress admin (`actor_id` with manage_woocommerce) or an
	 * authenticated REST API client: `api_actor` = "api:{32 hex key id}". The REST layer has ALREADY verified the
	 * HMAC signature and the `admin:write` scope before passing it; the actor id stays 0 (never a fake WP user)
	 * and the label is written to the audit payload.
	 *
	 * @param array $opts Operation options.
	 */
	private function authorizeActor( int $actor, array $opts ): void {
		if ( null !== self::apiActor( $opts ) ) {
			return;
		}
		if ( isset( $opts['api_actor'] ) ) {
			// A label was supplied but is not exactly "api:{32 hex}": refuse, never fall back silently.
			throw new NotAuthorized( 'Invalid API actor.' );
		}
		$this->requireCap( $actor );
	}

	/** Valid API actor label from the options, else null. */
	private static function apiActor( array $opts ): ?string {
		if ( isset( $opts['api_actor'] ) && is_string( $opts['api_actor'] ) && preg_match( '/^api:[0-9a-f]{32}$/D', $opts['api_actor'] ) ) {
			return $opts['api_actor'];
		}
		return null;
	}

	/** @param array $p Params with optional actor_label. @return array{actor?:string} */
	private static function actorPayload( array $p ): array {
		return empty( $p['actor_label'] ) ? array() : array( 'actor' => $p['actor_label'] );
	}

	/** @return array Extra keys stored with (and returned by) the operation result, e.g. a request fingerprint. */
	private static function resultExtra( array $opts ): array {
		return isset( $opts['result_extra'] ) && is_array( $opts['result_extra'] ) ? $opts['result_extra'] : array();
	}

	/** Capability gate for admin-driven writes (nonce is checked by the admin screen / REST layer). */
	private function requireCap( int $actor, string $cap = 'manage_woocommerce' ): void {
		if ( $actor <= 0 || ! call_user_func( $this->canFn, $actor, $cap ) ) {
			throw new NotAuthorized( 'Missing capability: ' . $cap );
		}
	}

	private function requireKey( array $opts ): string {
		$key = isset( $opts['idempotency_key'] ) ? trim( (string) $opts['idempotency_key'] ) : '';
		if ( '' === $key || strlen( $key ) > 191 ) {
			throw new \InvalidArgumentException( 'idempotency_key is required (1-191 chars).' );
		}
		return $key;
	}

	private function assertUser( int $userId ): void {
		if ( $userId <= 0 ) {
			throw new \InvalidArgumentException( 'A valid user id is required.' );
		}
	}

	/** @param Money|string|int $amount Raw amount. */
	private function positive( $amount ): Money {
		$m = Money::from( $amount );
		if ( ! $m->isPositive() ) {
			throw new InvalidOperation( 'Amount must be greater than zero.' );
		}
		// DECIMAL(16,8) holds at most 8 integer digits; MySQL in WordPress' non-strict mode would silently clamp larger values.
		if ( $m->compare( Money::fromUnits( 100000000 * Money::UNIT ) ) >= 0 ) {
			throw new InvalidOperation( 'Amount is too large.' );
		}
		return $m;
	}

	/** @param mixed $default Default. @return mixed */
	private function option( string $name, $default ) {
		return call_user_func( $this->optionFn, $name, $default );
	}
}
