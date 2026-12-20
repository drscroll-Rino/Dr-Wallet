<?php
/**
 * Business rules for codes: create, look up, redeem (wallet credit), consume (discount / gift card), release, admin edits.
 *
 * Every state change runs inside Ledger::atomicOp(): user rows locked, idempotency key reserved, legacy balance migrated,
 * then the code row is locked (`FOR UPDATE`) and re-validated before anything is written. No plaintext code is ever
 * passed into a stored result, audit payload or usage row.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

use DrWallet\Converter;
use DrWallet\Currency;
use DrWallet\Expiry;
use DrWallet\InvalidOperation;
use DrWallet\Ledger;
use DrWallet\Money;
use DrWallet\NotAuthorized;
use DrWallet\RateNotConfigured;

class CodeService {

	const MAX_BATCH = 500;

	/** @var Ledger */
	private $ledger;
	/** @var CodeStore */
	private $codes;
	/** @var callable fn(): string */
	private $secretFn;
	/** @var callable fn(int): string */
	private $randomFn;
	/** @var callable fn(int $userId, string $cap): bool */
	private $canFn;
	/** @var callable fn(): string Site time zone (name or offset) for the periods of a code. */
	private $tzFn;
	/** @var callable fn(): int First day of the week, 0 = Sunday. */
	private $weekFn;

	/**
	 * @param array $deps secret (callable), random (callable), can (callable).
	 */
	public function __construct( Ledger $ledger, CodeStore $codes, array $deps = array() ) {
		$this->ledger   = $ledger;
		$this->codes    = $codes;
		$this->secretFn = isset( $deps['secret'] ) ? $deps['secret'] : array( Secret::class, 'get' );
		$this->randomFn = isset( $deps['random'] ) ? $deps['random'] : 'random_bytes';
		$this->canFn    = isset( $deps['can'] ) ? $deps['can'] : static function ( $uid, $cap ) {
			return function_exists( 'user_can' ) && user_can( (int) $uid, $cap );
		};
		$this->tzFn     = isset( $deps['tz'] ) ? $deps['tz'] : static function (): string {
			return function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : 'UTC';
		};
		$this->weekFn   = isset( $deps['week_start'] ) ? $deps['week_start'] : static function (): int {
			return function_exists( 'get_option' ) ? (int) get_option( 'start_of_week', 1 ) : 1;
		};
	}

	public function hash( string $code ): string {
		return CodeHasher::hash( $code, (string) call_user_func( $this->secretFn ) );
	}

	/** Row for a code, found by hash and re-compared in constant time; null when unknown. */
	public function find( string $raw ): ?array {
		if ( '' === CodeHasher::normalize( $raw ) || strlen( $raw ) > 128 ) {
			return null;
		}
		$hash = $this->hash( $raw );
		$row  = $this->codes->findByHash( $hash );
		if ( null === $row || ! CodeHasher::equals( (string) $row['code_hash'], $hash ) ) {
			return null;
		}
		return $row;
	}

	/** Row when the code exists AND is usable by the user now (reasons are not exposed), else null. */
	public function lookupUsable( string $raw, int $userId ): ?array {
		$row = $this->find( $raw );
		if ( null === $row || null !== CodeValidity::reason( $row, $userId, $this->ledger->now() ) || null !== $this->periodReason( $row ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * The code and why it cannot be used now (null reason = usable). Row null = no such code.
	 *
	 * @return array{row:?array,reason:?string}
	 */
	public function lookupReason( string $raw, int $userId ): array {
		$row = $this->find( $raw );
		if ( null === $row ) {
			return array( 'row' => null, 'reason' => 'unknown' );
		}
		$reason = CodeValidity::reason( $row, $userId, $this->ledger->now() );
		return array( 'row' => $row, 'reason' => null === $reason ? $this->periodReason( $row ) : $reason );
	}

	/**
	 * 'period_limit' when the code's uses of this day / week / month are all taken, else null.
	 *
	 * @param int $held Uses of this period to leave out (a use the same unpaid order already holds).
	 */
	public function periodReason( array $row, int $held = 0 ): ?string {
		if ( ! self::feature( 'code_period_limit' ) ) {
			return null; // Switch off: codes made while it was on have no period limit.
		}
		$limit = CodePeriod::of( isset( $row['rules'] ) && is_array( $row['rules'] ) ? $row['rules'] : array() );
		if ( null === $limit ) {
			return null;
		}
		$w = CodePeriod::window( $limit['period'], $this->ledger->now(), (string) call_user_func( $this->tzFn ), (int) call_user_func( $this->weekFn ) );
		return $this->codes->countUsesSince( (int) $row['id'], $w['start'] ) - $held >= $limit['uses'] ? 'period_limit' : null;
	}

	/** When the code works again after a full period (UTC), or null when it has no period limit. */
	/** A feature switch; outside WordPress (unit tests) every switch counts as on. */
	private static function feature( string $key ): bool {
		return ! function_exists( 'get_option' ) || \DrWallet\Features::enabled( $key );
	}

	public function periodEnd( array $row ): ?string {
		$limit = CodePeriod::of( isset( $row['rules'] ) && is_array( $row['rules'] ) ? $row['rules'] : array() );
		if ( null === $limit ) {
			return null;
		}
		return CodePeriod::window( $limit['period'], $this->ledger->now(), (string) call_user_func( $this->tzFn ), (int) call_user_func( $this->weekFn ) )['end'];
	}

	public function getCode( int $id ): ?array {
		return $this->codes->getCode( $id, false );
	}

	/* ------------------------------------------------------------------ */
	/* Admin: create / edit                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Pure validation of the creation form.
	 *
	 * @param array  $in  Raw (unslashed, text-sanitised) input.
	 * @param string $now UTC now.
	 * @return array{spec:array,errors:string[]} spec has rules normalised; value is a decimal string.
	 */
	public static function validateSpec( array $in, string $now ): array {
		$e    = array();
		$type = isset( $in['type'] ) ? (string) $in['type'] : '';
		if ( ! in_array( $type, CodeRules::TYPES, true ) ) {
			$e[]  = 'Choose a code type.';
			$type = 'wallet_credit';
		}
		$rules    = CodeRules::normalize( isset( $in['rules'] ) ? $in['rules'] : array() );
		$currency = isset( $in['currency'] ) ? strtoupper( trim( (string) $in['currency'] ) ) : '';
		$kind     = isset( $in['discount_kind'] ) ? (string) $in['discount_kind'] : '';
		$value    = Money::zero();
		$rawValue = isset( $in['value'] ) ? trim( (string) $in['value'] ) : '';

		if ( 'cart_discount' !== $type ) { // Only a discount code (used on an order) can give cashback.
			foreach ( array( 'cashback_kind' => '', 'cashback_value' => '0', 'cashback_max' => '0', 'cashback_days' => 0, 'cashback_until' => '' ) as $k => $d ) {
				$rules[ $k ] = $d;
			}
		}
		if ( 'fixed' === $rules['cashback_kind'] && ! Currency::isSupported( $currency ) ) {
			$e[] = 'A fixed cashback needs a currency.';
		}
		// A discount code that gives cashback may give no discount at all (value empty or 0).
		$cashbackOnly = 'cart_discount' === $type && CodeRules::hasCashback( $rules ) && in_array( $rawValue, array( '', '0', '0.0', '0.00' ), true );
		if ( '' !== $rules['cashback_until'] && strcmp( $rules['cashback_until'], substr( $now, 0, 10 ) ) < 0 ) {
			$e[] = 'The last day cannot be in the past.';
		}
		if ( 'gift_card_game' !== $type && ! $cashbackOnly ) {
			try {
				$value = Money::fromDecimalString( $rawValue );
			} catch ( \InvalidArgumentException $x ) {
				$value = Money::zero();
			}
			if ( ! $value->isPositive() ) {
				$e[] = 'Enter a value greater than 0 (up to 8 decimals).';
			} elseif ( $value->compare( Money::fromUnits( 100000000 * Money::UNIT ) ) >= 0 ) {
				$e[] = 'The value is too large.';
			}
		}
		if ( 'wallet_credit' === $type ) {
			$kind = '';
			if ( ! Currency::isSupported( $currency ) ) {
				$e[] = 'Choose one of the wallet currencies.';
			}
		} elseif ( 'cart_discount' === $type ) {
			if ( $cashbackOnly && ! in_array( $kind, CodeRules::KINDS, true ) ) {
				$kind = 'percent'; // No discount: the kind does not matter (0 %), and percent needs no currency.
			}
			if ( ! in_array( $kind, CodeRules::KINDS, true ) ) {
				$e[] = 'Choose percent or fixed.';
			} elseif ( 'percent' === $kind ) {
				if ( $value->compare( Money::fromUnits( 100 * Money::UNIT ) ) > 0 ) {
					$e[] = 'A percentage cannot exceed 100.';
				}
				if ( '' !== $currency && ! Currency::isSupported( $currency ) ) {
					$e[] = 'Choose one of the wallet currencies.';
				}
			} elseif ( ! Currency::isSupported( $currency ) ) {
				$e[] = 'Choose one of the wallet currencies.';
			}
		} else {
			$kind     = '';
			$currency = '';
			$value    = Money::zero();
		}
		$maxUses = isset( $in['max_uses'] ) ? trim( (string) $in['max_uses'] ) : '1';
		if ( ! ctype_digit( $maxUses ) || (int) $maxUses > 4000000000 ) {
			$e[]     = 'Max uses must be a whole number, 0 or more (0 = unlimited).';
			$maxUses = '1';
		}
		$from  = self::dateOrNull( $in, 'valid_from', $e );
		$until = self::dateOrNull( $in, 'valid_until', $e );
		if ( null !== $until && strcmp( $until, $now ) <= 0 ) {
			$e[] = 'The expiry must be in the future.';
		}
		if ( null !== $from && null !== $until && strcmp( $until, $from ) <= 0 ) {
			$e[] = 'The expiry must be after the start date.';
		}
		$locked = isset( $in['locked_user_id'] ) && '' !== trim( (string) $in['locked_user_id'] ) ? (int) $in['locked_user_id'] : null;
		if ( null !== $locked && $locked <= 0 ) {
			$e[]    = 'Choose an existing customer.';
			$locked = null;
		}
		$e = array_merge( $e, CodeRules::validate( $type, $rules ) );

		$e = array_values( array_unique( $e ) );
		return array(
			'errors' => $e,
			'spec'   => array(
				'type'           => $type,
				'currency'       => '' === $currency ? null : $currency,
				'value'          => $value->toDecimalString( 8 ),
				'discount_kind'  => '' === $kind ? null : $kind,
				'max_uses'       => (int) $maxUses,
				'valid_from'     => $from,
				'valid_until'    => $until,
				'locked_user_id' => $locked,
				'rules'          => $rules,
				'notes'          => isset( $in['notes'] ) ? substr( (string) $in['notes'], 0, 1000 ) : '',
				'name'           => self::cleanName( $in ),
			),
		);
	}

	/** @param string[] $e Errors (by reference). */
	private static function dateOrNull( array $in, string $k, array &$e ): ?string {
		$v = isset( $in[ $k ] ) ? trim( (string) $in[ $k ] ) : '';
		if ( '' === $v ) {
			return null;
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v ) || false === strtotime( $v . ' UTC' ) ) {
			$e[] = 'Enter valid dates.';
			return null;
		}
		return $v;
	}

	/**
	 * Create $n codes from one validated spec. Plaintext codes are returned ONLY to the caller (in memory):
	 * they are not stored, not logged, not put in the audit row or the operation result.
	 *
	 * @param array $spec      Output of validateSpec()['spec'] (must have no errors).
	 * @param int[] $lockUsers One code per customer (codes for chosen customers, "a code each"): code i is locked to
	 *                         $lockUsers[i] and $n must equal their number. Empty = every code gets the spec's lock.
	 * @return array{ids:int[],codes:string[]}
	 * @throws NotAuthorized|InvalidOperation
	 */
	public function create( int $actor, array $spec, int $n, bool $system = false, array $lockUsers = array() ): array {
		if ( ! $system ) { // $system = the shop issues the code for an order (buy as a gift); the buyer id is then the lock user.
			$this->requireCap( $actor );
		}
		if ( $system ) { // A code issued for a customer's purchase is used once: never a per-period limit.
			$spec['rules']['period']      = '';
			$spec['rules']['period_uses'] = 0;
		}
		if ( $n < 1 || $n > self::MAX_BATCH ) {
			throw new InvalidOperation( 'Batch size must be between 1 and ' . self::MAX_BATCH . '.' );
		}
		$lockUsers = array_values( array_map( 'intval', $lockUsers ) );
		if ( ! empty( $lockUsers ) && ( count( $lockUsers ) !== $n || min( $lockUsers ) <= 0 ) ) {
			throw new InvalidOperation( 'One customer per code is needed.' );
		}
		$plain = array();
		$ids   = array();
		$now   = $this->ledger->now();
		$res   = $this->ledger->atomicOp(
			$this->adminKey( 'create', 0 ),
			'code_admin',
			array( $actor ),
			function () use ( $actor, $spec, $n, $now, $lockUsers, &$plain, &$ids ) {
				for ( $i = 0; $i < $n; $i++ ) {
					$code = CodeHasher::generate( $this->randomFn );
					$id   = $this->codes->insertCode(
						array(
							'code_hash'      => $this->hash( $code ),
							'type'           => $spec['type'],
							'currency'       => $spec['currency'],
							'value'          => $spec['value'],
							'discount_kind'  => $spec['discount_kind'],
							'max_uses'       => (int) $spec['max_uses'],
							'used_count'     => 0,
							'valid_from'     => $spec['valid_from'],
							'valid_until'    => $spec['valid_until'],
							'locked_user_id' => empty( $lockUsers ) ? $spec['locked_user_id'] : $lockUsers[ $i ],
							'status'         => 'active',
							'created_at'     => $now,
							'created_by'     => $actor,
							'rules'          => $spec['rules'],
							'notes'          => $spec['notes'],
							'name'           => $spec['name'],
						)
					);
					$plain[] = $code;
					$ids[]   = $id;
				}
				$this->ledger->auditWithin(
					$actor,
					'code_created',
					null,
					array(
						'count'    => $n,
						'type'     => $spec['type'],
						'first_id' => $ids[0],
						'last_id'  => $ids[ count( $ids ) - 1 ],
						'value'    => $spec['value'],
						'currency' => $spec['currency'],
					)
				);
				return array( 'count' => $n );
			}
		);
		unset( $res );
		return array( 'ids' => $ids, 'codes' => $plain );
	}

	/** Disable or enable. Enabling a code whose uses are exhausted yields `used_up`, never `active`. */
	public function setStatus( int $actor, int $id, bool $enable ): string {
		$this->requireCap( $actor );
		$out = $this->ledger->atomicOp(
			$this->adminKey( $enable ? 'enable' : 'disable', $id ),
			'code_admin',
			array( $actor ),
			function () use ( $actor, $id, $enable ) {
				$row = $this->codes->getCode( $id, true );
				if ( null === $row ) {
					throw new InvalidOperation( 'Unknown code.' );
				}
				$new = $enable ? CodeValidity::statusAfter( array_merge( $row, array( 'status' => 'active' ) ), (int) $row['used_count'] ) : 'disabled';
				$this->codes->updateCode( $id, array( 'status' => $new ) );
				$this->ledger->auditWithin( $actor, $enable ? 'code_enabled' : 'code_disabled', null, array( 'code_id' => $id, 'from' => $row['status'], 'to' => $new ) );
				return array( 'status' => $new );
			}
		);
		return (string) $out['status'];
	}

	/**
	 * Edit the only mutable fields: valid_until, max_uses (never below used_count). Value/type/currency are fixed.
	 *
	 * @param string|null $validUntil UTC 'Y-m-d H:i:s' or null for no expiry.
	 */
	public function edit( int $actor, int $id, ?string $validUntil, int $maxUses ): void {
		$this->requireCap( $actor );
		$this->ledger->atomicOp(
			$this->adminKey( 'edit', $id ),
			'code_admin',
			array( $actor ),
			function () use ( $actor, $id, $validUntil, $maxUses ) {
				$row = $this->codes->getCode( $id, true );
				if ( null === $row ) {
					throw new InvalidOperation( 'Unknown code.' );
				}
				if ( null !== $validUntil && ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $validUntil ) ) ) {
					throw new InvalidOperation( 'Invalid expiry.' );
				}
				if ( $maxUses < 0 || ( $maxUses > 0 && $maxUses < (int) $row['used_count'] ) ) {
					throw new InvalidOperation( 'Max uses cannot be below the number of uses already made.' );
				}
				$fields = array( 'valid_until' => $validUntil, 'max_uses' => $maxUses );
				if ( 'disabled' !== $row['status'] ) {
					$fields['status'] = CodeValidity::statusAfter( array_merge( $row, array( 'max_uses' => $maxUses ) ), (int) $row['used_count'] );
				}
				$this->codes->updateCode( $id, $fields );
				$this->ledger->auditWithin(
					$actor,
					'code_edited',
					null,
					array(
						'code_id'     => $id,
						'valid_until' => array( $row['valid_until'], $validUntil ),
						'max_uses'    => array( (int) $row['max_uses'], $maxUses ),
					)
				);
				return array( 'ok' => true );
			}
		);
	}

	/** Admin label of a code: plain text, at most 100 characters, never shown to customers. */
	public static function cleanName( array $in ): ?string {
		$name = isset( $in['name'] ) && is_scalar( $in['name'] ) ? trim( (string) ( preg_replace( '/\s+/u', ' ', (string) $in['name'] ) ?? '' ) ) : '';
		return '' === $name ? null : mb_substr( $name, 0, 100 );
	}

	/** Change the admin label of a code (any time, used or not). Audited. */
	public function rename( int $actor, int $id, string $name ): void {
		$this->requireCap( $actor );
		$this->ledger->atomicOp(
			$this->adminKey( 'rename', $id ),
			'code_admin',
			array( $actor ),
			function () use ( $actor, $id, $name ) {
				$row = $this->codes->getCode( $id, true );
				if ( null === $row ) {
					throw new InvalidOperation( 'Unknown code.' );
				}
				$new = self::cleanName( array( 'name' => $name ) );
				$this->codes->updateCode( $id, array( 'name' => $new ) );
				$this->ledger->auditWithin( $actor, 'code_renamed', null, array( 'code_id' => $id, 'name' => array( (string) $row['name'], (string) $new ) ) );
				return array( 'ok' => true );
			}
		);
	}

	/**
	 * Value rule for one code, the same as on creation. Pure. Null when the value is fine.
	 *
	 * @param string $kind 'percent'|'fixed'|'' (wallet credit has no kind).
	 */
	public static function valueError( string $type, string $kind, string $raw ): ?string {
		if ( 'gift_card_game' === $type ) {
			return 'A gift card has no value to change.';
		}
		try {
			$value = Money::fromDecimalString( trim( $raw ) );
		} catch ( \InvalidArgumentException $x ) {
			return 'Enter a value greater than 0 (up to 8 decimals).';
		}
		if ( ! $value->isPositive() ) {
			return 'Enter a value greater than 0 (up to 8 decimals).';
		}
		if ( $value->compare( Money::fromUnits( 100000000 * Money::UNIT ) ) >= 0 ) {
			return 'The value is too large.';
		}
		if ( 'cart_discount' === $type && 'percent' === $kind && $value->compare( Money::fromUnits( 100 * Money::UNIT ) ) > 0 ) {
			return 'A percentage cannot exceed 100.';
		}
		return null;
	}

	/**
	 * Change the value of a code that has NOT been used yet (a used code keeps its value: its usage rows depend on it).
	 * Audited with the old and new value.
	 *
	 * @throws InvalidOperation
	 */
	public function editValue( int $actor, int $id, string $raw ): void {
		$this->requireCap( $actor );
		$this->ledger->atomicOp(
			$this->adminKey( 'value', $id ),
			'code_admin',
			array( $actor ),
			function () use ( $actor, $id, $raw ) {
				$row = $this->codes->getCode( $id, true );
				if ( null === $row ) {
					throw new InvalidOperation( 'Unknown code.' );
				}
				if ( (int) $row['used_count'] > 0 ) {
					throw new InvalidOperation( 'The code has been used, so its value cannot change.' );
				}
				$err = self::valueError( (string) $row['type'], (string) ( $row['discount_kind'] ?? '' ), $raw );
				if ( null !== $err ) {
					throw new InvalidOperation( $err );
				}
				$new = Money::fromDecimalString( trim( $raw ) )->toDecimalString( 8 );
				$this->codes->updateCode( $id, array( 'value' => $new ) );
				$this->ledger->auditWithin(
					$actor,
					'code_value_edited',
					null,
					array(
						'code_id' => $id,
						'value'   => array( (string) $row['value'], $new ),
					)
				);
				return array( 'ok' => true );
			}
		);
	}

	/**
	 * One admin save of the editable fields, all or nothing: every field is validated against the locked row BEFORE
	 * anything is written, then one write. A value equal to the current one is not a change (so a used code can still
	 * be renamed or extended while its value field is posted back unchanged).
	 *
	 * @param array $changes valid_until (string|null) and max_uses (int) are required; name (string) and
	 *                       value (decimal string) are optional.
	 * @return string[] What changed: any of 'name', 'value', 'valid_until', 'max_uses'.
	 * @throws InvalidOperation|NotAuthorized
	 */
	public function update( int $actor, int $id, array $changes ): array {
		$this->requireCap( $actor );
		$out = $this->ledger->atomicOp(
			$this->adminKey( 'update', $id ),
			'code_admin',
			array( $actor ),
			function () use ( $actor, $id, $changes ) {
				$row = $this->codes->getCode( $id, true );
				if ( null === $row ) {
					throw new InvalidOperation( 'Unknown code.' );
				}
				$validUntil = isset( $changes['valid_until'] ) ? (string) $changes['valid_until'] : null;
				$maxUses    = isset( $changes['max_uses'] ) ? (int) $changes['max_uses'] : (int) $row['max_uses'];
				if ( null !== $validUntil && ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $validUntil ) ) {
					throw new InvalidOperation( 'Invalid expiry.' );
				}
				if ( $maxUses < 0 || ( $maxUses > 0 && $maxUses < (int) $row['used_count'] ) ) {
					throw new InvalidOperation( 'Max uses cannot be below the number of uses already made.' );
				}
				$fields  = array();
				$changed = array();
				if ( array_key_exists( 'value', $changes ) && '' !== trim( (string) $changes['value'] ) && 'gift_card_game' !== $row['type'] ) {
					$raw = trim( (string) $changes['value'] );
					try {
						$same = 0 === Money::fromDecimalString( $raw )->compare( Money::fromDecimalString( (string) $row['value'] ) );
					} catch ( \InvalidArgumentException $x ) {
						$same = false;
					}
					if ( ! $same ) {
						if ( (int) $row['used_count'] > 0 ) {
							throw new InvalidOperation( 'The code has been used, so its value cannot change.' );
						}
						$err = self::valueError( (string) $row['type'], (string) ( $row['discount_kind'] ?? '' ), $raw );
						if ( null !== $err ) {
							throw new InvalidOperation( $err );
						}
						$fields['value'] = Money::fromDecimalString( $raw )->toDecimalString( 8 );
						$changed[]       = 'value';
					}
				}
				if ( array_key_exists( 'name', $changes ) ) {
					$name = self::cleanName( array( 'name' => $changes['name'] ) );
					if ( (string) $name !== (string) ( $row['name'] ?? '' ) ) {
						$fields['name'] = $name;
						$changed[]      = 'name';
					}
				}
				if ( (string) $validUntil !== (string) $row['valid_until'] ) {
					$changed[] = 'valid_until';
				}
				if ( $maxUses !== (int) $row['max_uses'] ) {
					$changed[] = 'max_uses';
				}
				$fields['valid_until'] = $validUntil;
				$fields['max_uses']    = $maxUses;
				if ( 'disabled' !== $row['status'] ) {
					$fields['status'] = CodeValidity::statusAfter( array_merge( $row, array( 'max_uses' => $maxUses ) ), (int) $row['used_count'] );
				}
				// Validation is over: from here on only writes.
				$this->codes->updateCode( $id, $fields );
				if ( in_array( 'name', $changed, true ) ) {
					$this->ledger->auditWithin( $actor, 'code_renamed', null, array( 'code_id' => $id, 'name' => array( (string) ( $row['name'] ?? '' ), (string) $fields['name'] ) ) );
				}
				if ( in_array( 'value', $changed, true ) ) {
					$this->ledger->auditWithin( $actor, 'code_value_edited', null, array( 'code_id' => $id, 'value' => array( (string) $row['value'], $fields['value'] ) ) );
				}
				if ( in_array( 'valid_until', $changed, true ) || in_array( 'max_uses', $changed, true ) ) {
					$this->ledger->auditWithin(
						$actor,
						'code_edited',
						null,
						array(
							'code_id'     => $id,
							'valid_until' => array( $row['valid_until'], $validUntil ),
							'max_uses'    => array( (int) $row['max_uses'], $maxUses ),
						)
					);
				}
				return array( 'changed' => $changed );
			}
		);
		return isset( $out['changed'] ) && is_array( $out['changed'] ) ? $out['changed'] : array();
	}

	/**
	 * The shop takes back codes it issued for an order that was refunded, cancelled or failed: every code of the list
	 * that is still UNUSED and active becomes `disabled`. Used codes are left alone. Audited per code. No capability
	 * check: this is a system action for an order ($actor is the buyer, used as the lock user and audit subject).
	 *
	 * @param int[] $ids Code ids issued for the order.
	 * @return int[] Ids that were disabled now.
	 */
	public function revokeUnused( int $actor, array $ids, string $reason ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( empty( $ids ) || $actor <= 0 ) {
			return array();
		}
		$out = $this->ledger->atomicOp(
			$this->adminKey( 'revoke', $ids[0] ),
			'code_admin',
			array( $actor ),
			function () use ( $actor, $ids, $reason ) {
				$done = array();
				foreach ( $ids as $id ) {
					$row = $this->codes->getCode( $id, true );
					if ( null === $row || 'gift_card_game' !== $row['type'] || (int) $row['used_count'] > 0 || 'active' !== $row['status'] ) {
						continue;
					}
					$this->codes->updateCode( $id, array( 'status' => 'disabled' ) );
					$this->ledger->auditWithin( 0, 'code_disabled', $actor, array( 'code_id' => $id, 'from' => 'active', 'to' => 'disabled', 'reason' => substr( $reason, 0, 100 ) ) );
					$done[] = $id;
				}
				return array( 'disabled' => $done );
			}
		);
		return isset( $out['disabled'] ) && is_array( $out['disabled'] ) ? array_map( 'intval', $out['disabled'] ) : array();
	}

	/**
	 * Admin summary of a code's usage rows. Pure. Only ACTIVE redemptions count:
	 *  - a wallet redemption is one use with its amount;
	 *  - a discount applied to an order is one use with its amount, unless that order released it later;
	 *  - a gift card is one use when it is completed; the "order created" row before it is the same use, not a second.
	 * `released` rows are never uses themselves.
	 *
	 * @param array[] $usages Usage rows (any order).
	 * @return array{uses:int,customers:int,totals:array<string,Money>}
	 */
	public static function usageSummary( array $usages ): array {
		$released = array();
		foreach ( $usages as $u ) {
			if ( 'released' === $u['kind'] && ! empty( $u['order_id'] ) ) {
				$released[ (int) $u['order_id'] ] = true;
			}
		}
		$uses   = 0;
		$users  = array();
		$totals = array();
		foreach ( $usages as $u ) {
			$kind = (string) $u['kind'];
			if ( ! in_array( $kind, array( 'redeemed_wallet', 'applied_discount', 'gift_card_completed' ), true ) ) {
				continue;
			}
			if ( 'applied_discount' === $kind && ! empty( $u['order_id'] ) && isset( $released[ (int) $u['order_id'] ] ) ) {
				continue;
			}
			++$uses;
			$users[ (int) $u['user_id'] ] = true;
			if ( isset( $u['amount'], $u['currency'] ) && '' !== (string) $u['amount'] && '' !== (string) $u['currency'] ) {
				$c            = (string) $u['currency'];
				$amount       = Money::fromDecimalString( (string) $u['amount'] );
				$totals[ $c ] = isset( $totals[ $c ] ) ? $totals[ $c ]->add( $amount ) : $amount;
			}
		}
		return array( 'uses' => $uses, 'customers' => count( $users ), 'totals' => $totals );
	}

	/* ------------------------------------------------------------------ */
	/* Customer: wallet credit                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Redeem a `wallet_credit` code. The credit is made in the CODE currency (no conversion).
	 * Max uses are checked after locking the code row, in the same transaction as the credit.
	 *
	 * @return array batch_id, currency, amount, code_id, user_id.
	 * @throws CodeRejected
	 */
	public function redeemWallet( int $codeId, int $userId ): array {
		$last = null;
		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$row = $this->codes->getCode( $codeId, false );
			if ( null === $row || 'wallet_credit' !== $row['type'] ) {
				throw new CodeRejected( 'type' );
			}
			$limit  = (int) $row['rules']['usage_limit_per_user'];
			$single = 1 === $limit;
			$usage  = (int) $row['used_count'] + 1;
			$key    = $single ? 'code:' . $codeId . ':user:' . $userId : 'code:' . $codeId . ':usage:' . $usage;
			if ( $single && null !== $this->codes->findUsageByKey( $key ) ) {
				throw new CodeRejected( 'already_used' );
			}
			try {
				$res = $this->ledger->atomicOp(
					$key,
					'code_redeem',
					array( $userId ),
					function () use ( $codeId, $userId, $single, $limit, $usage ) {
						$locked = $this->codes->getCode( $codeId, true );
						if ( null === $locked ) {
							throw new CodeRejected( 'missing' );
						}
						$reason = CodeValidity::reason( $locked, $userId, $this->ledger->now() );
						if ( null !== $reason ) {
							throw new CodeRejected( $reason );
						}
						if ( null !== $this->periodReason( $locked ) ) {
							throw new CodeRejected( 'period_limit' );
						}
						if ( ! $single && (int) $locked['used_count'] + 1 !== $usage ) {
							throw new CodeConflict( 'stale usage number' );
						}
						if ( $limit > 1 && $this->codes->countUserUsages( $codeId, $userId, 'redeemed_wallet' ) >= $limit ) {
							throw new CodeRejected( 'user_limit' );
						}
						$now    = $this->ledger->now();
						$credit = $this->ledger->creditWithin(
							$userId,
							(string) $locked['currency'],
							$locked['value'],
							'coupon',
							array(
								'expires_at' => Expiry::expiresAt( $now, (int) $locked['rules']['batch_expiry_days'] ),
								'details'    => 'Coupon #' . $codeId . ' redeemed',
								'actor_id'   => $userId,
							)
						);
						$key = $single ? 'code:' . $codeId . ':user:' . $userId : 'code:' . $codeId . ':usage:' . $usage;
						$this->consume( $locked, $userId, 'redeemed_wallet', null, $locked['value'], (string) $locked['currency'], $key, $now );
						$this->ledger->auditWithin( $userId, 'code_redeemed', $userId, array( 'code_id' => $codeId, 'batch_id' => $credit['batch_id'], 'amount' => $credit['amount'], 'currency' => $credit['currency'] ) );
						return array(
							'batch_id' => $credit['batch_id'],
							'currency' => $credit['currency'],
							'amount'   => $credit['amount'],
							'code_id'  => $codeId,
							'user_id'  => $userId,
						);
					}
				);
			} catch ( CodeConflict $c ) {
				$last = $c;
				continue;
			}
			if ( (int) $res['user_id'] !== $userId ) { // Replay of ANOTHER user's redemption under the same usage number.
				continue;
			}
			return $res;
		}
		throw new CodeRejected( 'busy' );
	}

	/**
	 * The user's own earlier successful wallet redemption of this code, for answering a RETRY of a request whose
	 * answer was lost: the newest `redeemed_wallet` usage row of this user on this code. Null when the code is
	 * unknown, not a wallet code, or this user never redeemed it. Nothing is written.
	 *
	 * @return array{code_id:int,amount:string,currency:string}|null
	 */
	public function priorWalletRedemption( string $raw, int $userId ): ?array {
		$row = $this->find( $raw );
		if ( null === $row || 'wallet_credit' !== $row['type'] || $userId <= 0 ) {
			return null;
		}
		$usage = $this->codes->lastUserUsage( (int) $row['id'], $userId, 'redeemed_wallet' );
		if ( null === $usage || null === $usage['amount'] || null === $usage['currency'] ) {
			return null;
		}
		return array( 'code_id' => (int) $row['id'], 'amount' => (string) $usage['amount'], 'currency' => (string) $usage['currency'] );
	}

	/* ------------------------------------------------------------------ */
	/* Customer: discount + gift card consumption                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Cheap, read-only check used at cart time (and again by the order hook before consuming).
	 *
	 * @param array[] $lines          DiscountMath lines in the cart currency.
	 * @param int     $completedOrders User's completed orders so far.
	 * @return array DiscountMath result plus currency; eligible=false with a reason otherwise.
	 */
	/**
	 * @param int $heldOrderId The customer's own unpaid order that already holds a use of this code and that the
	 *                         checkout is about to reuse (0 = none). That use is not counted against the customer here,
	 *                         so a retried payment keeps its discount. Read-only: applyDiscount() stays the real gate.
	 */
	public function evaluateDiscount( array $code, int $userId, array $lines, string $cartCurrency, Converter $converter, int $completedOrders, int $heldOrderId = 0 ): array {
		$fail = static function ( string $reason ): array {
			return array( 'eligible' => false, 'reason' => $reason, 'amount' => Money::zero(), 'lines' => array(), 'eligible_subtotal' => Money::zero() );
		};
		if ( 'cart_discount' !== $code['type'] ) {
			return $fail( 'type' );
		}
		$held = 0;
		if ( $heldOrderId > 0 && $this->holdsUse( (int) $code['id'], $userId, $heldOrderId ) ) {
			$held               = 1;
			$used               = max( 0, (int) $code['used_count'] - 1 );
			$code['status']     = 'used_up' === $code['status'] ? CodeValidity::statusAfter( $code, $used ) : $code['status'];
			$code['used_count'] = $used;
		}
		$reason = CodeValidity::reason( $code, $userId, $this->ledger->now() );
		if ( null !== $reason ) {
			return $fail( $reason );
		}
		if ( null !== $this->periodReason( $code, $held ) ) {
			return $fail( 'period_limit' ); // Not permanent: the code stays saved and works again next period.
		}
		$limit = (int) $code['rules']['usage_limit_per_user'];
		if ( $limit > 0 && $this->netAppliedByUser( (int) $code['id'], $userId ) - $held >= $limit ) {
			return $fail( 'user_limit' );
		}
		$cartCurrency = strtoupper( $cartCurrency );
		$codeCurrency = (string) ( isset( $code['currency'] ) ? $code['currency'] : '' );
		$rules        = $code['rules'];
		$value        = (string) $code['value'];
		try {
			if ( '' !== $codeCurrency && Currency::isSupported( $cartCurrency ) ) {
				$rules = CodeRules::toCartCurrency( $rules, $converter, $codeCurrency, $cartCurrency );
				if ( 'fixed' === $code['discount_kind'] ) {
					$value = $converter->convert( Money::fromDecimalString( $value ), $codeCurrency, $cartCurrency )->toDecimalString( 8 );
				}
			} elseif ( 'fixed' === $code['discount_kind'] ) {
				return $fail( 'currency' ); // Cannot value a fixed amount in an unsupported cart currency.
			} elseif ( '' !== $codeCurrency && ( Money::fromDecimalString( (string) $rules['min_amount'] )->isPositive() || Money::fromDecimalString( (string) $rules['max_amount'] )->isPositive() ) ) {
				return $fail( 'currency' ); // min/max are in the code currency and cannot be compared with this cart.
			}
		} catch ( RateNotConfigured $e ) {
			return $fail( 'rate' );
		}
		$cashback = CodeRules::hasCashback( $rules ) && self::feature( 'code_cashback' ); // Off: no promise, no cashback-only code.
		$res      = DiscountMath::compute( $lines, $rules, (string) $code['discount_kind'], $value, array( 'completed_orders' => $completedOrders, 'allow_zero' => $cashback ) );
		$res['cashback'] = null;
		if ( $res['eligible'] && $cashback ) {
			try {
				$res['cashback'] = $this->codeCashback( $rules, $codeCurrency, $cartCurrency, $converter, $res['eligible_subtotal']->sub( Money::min( $res['amount'], $res['eligible_subtotal'] ) ) );
			} catch ( RateNotConfigured $e ) {
				$res['cashback'] = null; // The discount still applies; a cashback that cannot be valued is not promised.
			}
		}
		return $res;
	}

	/**
	 * The cashback a discount code promises on this cart, in the cart currency: what is left of the code's base after its
	 * discount, at the code's percent or fixed amount, capped. Null when it comes to 0.
	 *
	 * @return array{amount:string,currency:string,days:int,until:string}|null
	 */
	private function codeCashback( array $rules, string $codeCurrency, string $cartCurrency, Converter $converter, Money $base ): ?array {
		$value = Money::fromDecimalString( (string) $rules['cashback_value'] );
		$max   = Money::fromDecimalString( (string) $rules['cashback_max'] );
		if ( '' !== $codeCurrency && $codeCurrency !== $cartCurrency ) {
			if ( 'fixed' === $rules['cashback_kind'] ) {
				$value = $converter->convert( $value, $codeCurrency, $cartCurrency );
			}
			if ( $max->isPositive() ) {
				$max = $converter->convert( $max, $codeCurrency, $cartCurrency );
			}
		}
		$amount = \DrWallet\Cashback::compute( $base, (string) $rules['cashback_kind'], $value, $max );
		if ( ! $amount->isPositive() ) {
			return null;
		}
		return array(
			'amount'   => $amount->toDecimalString( 2 ),
			'currency' => $cartCurrency,
			'days'     => (int) $rules['cashback_days'],
			'until'    => (string) $rules['cashback_until'],
		);
	}

	/** True when this order of this user holds a use of the code that was not given back. */
	public function holdsUse( int $codeId, int $userId, int $orderId ): bool {
		if ( $orderId <= 0 ) {
			return false;
		}
		$applied = $this->codes->findUsageByKey( 'code:' . $codeId . ':order:' . $orderId );
		return null !== $applied
			&& (int) $applied['user_id'] === $userId
			&& null === $this->codes->findUsageByKey( 'code:' . $codeId . ':release:' . $orderId );
	}

	private function netAppliedByUser( int $codeId, int $userId ): int {
		return max( 0, $this->codes->countUserUsages( $codeId, $userId, 'applied_discount' ) - $this->codes->countUserUsages( $codeId, $userId, 'released' ) );
	}

	/**
	 * Consume one use of a discount code for an order (idempotent: key code:{id}:order:{order}).
	 *
	 * @throws CodeRejected When the code is no longer usable (the caller must not keep the discount).
	 */
	public function applyDiscount( int $codeId, int $userId, int $orderId, Money $amount, string $currency ): array {
		return $this->ledger->atomicOp(
			'code:' . $codeId . ':order:' . $orderId,
			'code_apply',
			array( $userId ),
			function () use ( $codeId, $userId, $orderId, $amount, $currency ) {
				$row = $this->codes->getCode( $codeId, true );
				if ( null === $row || 'cart_discount' !== $row['type'] ) {
					throw new CodeRejected( 'missing' );
				}
				$reason = CodeValidity::reason( $row, $userId, $this->ledger->now() );
				if ( null !== $reason ) {
					throw new CodeRejected( $reason );
				}
				if ( null !== $this->periodReason( $row ) ) {
					throw new CodeRejected( 'period_limit' );
				}
				$limit = (int) $row['rules']['usage_limit_per_user'];
				if ( $limit > 0 && $this->netAppliedByUser( $codeId, $userId ) >= $limit ) {
					throw new CodeRejected( 'user_limit' );
				}
				$now = $this->ledger->now();
				$this->consume( $row, $userId, 'applied_discount', $orderId, $amount->toDecimalString( 8 ), $currency, 'code:' . $codeId . ':order:' . $orderId, $now );
				$this->ledger->auditWithin( $userId, 'code_discount_applied', $userId, array( 'code_id' => $codeId, 'order_id' => $orderId, 'amount' => $amount->toDecimalString( 2 ), 'currency' => $currency ) );
				return array( 'code_id' => $codeId, 'order_id' => $orderId, 'user_id' => $userId );
			}
		);
	}

	/** Give the use back when the order is cancelled/refunded. Once per order (key code:{id}:release:{order}). */
	public function releaseDiscount( int $codeId, int $userId, int $orderId ): array {
		return $this->ledger->atomicOp(
			'code:' . $codeId . ':release:' . $orderId,
			'code_release',
			array( $userId ),
			function () use ( $codeId, $userId, $orderId ) {
				$applied = $this->codes->findUsageByKey( 'code:' . $codeId . ':order:' . $orderId );
				$row     = $this->codes->getCode( $codeId, true );
				if ( null === $applied || null === $row ) {
					return array( 'released' => false, 'code_id' => $codeId, 'order_id' => $orderId );
				}
				$now  = $this->ledger->now();
				$used = max( 0, (int) $row['used_count'] - 1 );
				$this->codes->insertUsage(
					array(
						'code_id'         => $codeId,
						'user_id'         => $userId,
						'order_id'        => $orderId,
						'amount'          => $applied['amount'],
						'currency'        => $applied['currency'],
						'kind'            => 'released',
						'created_at'      => $now,
						'idempotency_key' => 'code:' . $codeId . ':release:' . $orderId,
					)
				);
				$this->codes->updateCode( $codeId, array( 'used_count' => $used, 'status' => CodeValidity::statusAfter( $row, $used ) ) );
				$this->ledger->auditWithin( $userId, 'code_discount_released', $userId, array( 'code_id' => $codeId, 'order_id' => $orderId ) );
				return array( 'released' => true, 'code_id' => $codeId, 'order_id' => $orderId );
			}
		);
	}

	/** Record that a gift-card order was created. Does NOT consume a use. */
	public function recordGiftOrder( int $codeId, int $userId, int $orderId ): void {
		$this->ledger->atomicOp(
			'code:' . $codeId . ':giftorder:' . $orderId,
			'code_gift_order',
			array( $userId ),
			function () use ( $codeId, $userId, $orderId ) {
				$this->codes->insertUsage(
					array(
						'code_id'         => $codeId,
						'user_id'         => $userId,
						'order_id'        => $orderId,
						'amount'          => null,
						'currency'        => null,
						'kind'            => 'gift_card_order',
						'created_at'      => $this->ledger->now(),
						'idempotency_key' => 'code:' . $codeId . ':giftorder:' . $orderId,
					)
				);
				$this->ledger->auditWithin( $userId, 'code_gift_order_created', $userId, array( 'code_id' => $codeId, 'order_id' => $orderId ) );
				return array( 'code_id' => $codeId, 'order_id' => $orderId );
			}
		);
	}

	/**
	 * The customer completed the details: consume the use (once per order, key code:{id}:gift:{order}).
	 * Re-running for the same order returns the stored result and writes nothing.
	 *
	 * @throws CodeRejected When the code is disabled/expired/used up meanwhile.
	 */
	public function completeGift( int $codeId, int $userId, int $orderId ): array {
		return $this->ledger->atomicOp(
			'code:' . $codeId . ':gift:' . $orderId,
			'code_gift_done',
			array( $userId ),
			function () use ( $codeId, $userId, $orderId ) {
				$row = $this->codes->getCode( $codeId, true );
				if ( null === $row || 'gift_card_game' !== $row['type'] ) {
					throw new CodeRejected( 'missing' );
				}
				$reason = CodeValidity::reason( $row, $userId, $this->ledger->now() );
				if ( null !== $reason ) {
					throw new CodeRejected( $reason );
				}
				if ( null !== $this->periodReason( $row ) ) {
					throw new CodeRejected( 'period_limit' );
				}
				$limit = (int) ( isset( $row['rules']['usage_limit_per_user'] ) ? $row['rules']['usage_limit_per_user'] : 0 );
				if ( $limit > 0 && $this->codes->countUserUsages( $codeId, $userId, 'gift_card_completed' ) >= $limit ) {
					throw new CodeRejected( 'user_limit' );
				}
				$now = $this->ledger->now();
				$this->consume( $row, $userId, 'gift_card_completed', $orderId, null, null, 'code:' . $codeId . ':gift:' . $orderId, $now );
				$this->ledger->auditWithin( $userId, 'code_gift_completed', $userId, array( 'code_id' => $codeId, 'order_id' => $orderId ) );
				return array( 'code_id' => $codeId, 'order_id' => $orderId, 'user_id' => $userId );
			}
		);
	}

	/**
	 * Usage row + counter + status, inside an open atomicOp (code row already locked and validated).
	 *
	 * @param array       $row Locked code row.
	 * @param string|null $amount Decimal string or null.
	 */
	private function consume( array $row, int $userId, string $kind, ?int $orderId, ?string $amount, ?string $currency, string $key, string $now ): void {
		$used = (int) $row['used_count'] + 1;
		$this->codes->insertUsage(
			array(
				'code_id'         => (int) $row['id'],
				'user_id'         => $userId,
				'order_id'        => $orderId,
				'amount'          => $amount,
				'currency'        => $currency,
				'kind'            => $kind,
				'created_at'      => $now,
				'idempotency_key' => $key,
			)
		);
		$this->codes->updateCode( (int) $row['id'], array( 'used_count' => $used, 'status' => CodeValidity::statusAfter( $row, $used ) ) );
	}

	/** @return array{rows:array[],total:int} */
	public function listCodes( array $filters, int $page, int $perPage ): array {
		return $this->codes->listCodes( $filters, $page, $perPage );
	}

	/** @return array[] */
	public function usages( int $codeId, int $limit = 200 ): array {
		return $this->codes->usagesForCode( $codeId, $limit );
	}

	private function requireCap( int $actor ): void {
		if ( $actor <= 0 || ! call_user_func( $this->canFn, $actor, 'manage_woocommerce' ) ) {
			throw new NotAuthorized( 'Missing capability: manage_woocommerce' );
		}
	}

	/** Admin actions have no natural idempotency key: a random one keeps them from colliding. */
	private function adminKey( string $action, int $id ): string {
		return 'codeadmin:' . $action . ':' . $id . ':' . bin2hex( (string) call_user_func( $this->randomFn, 8 ) );
	}
}
