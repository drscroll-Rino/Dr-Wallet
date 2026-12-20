<?php
/**
 * Connector functions for credit sent by an outside platform (review cashback from the platform's "safe").
 * The platform decides and computes; the wallet only holds the money: credit once per reference, cancel the unspent
 * part, list open credits, balance with the cashback part. Behind the `platform_cashback` switch (off by default).
 *
 * Every method returns an array and never throws: {ok:true, ...} or {ok:false, error:<code>, message:<English>}.
 * Error codes: feature_disabled, unavailable, invalid_user, user_not_found, invalid_amount, invalid_currency,
 * invalid_expires_at, invalid_ref, invalid_source, ref_conflict, not_found, internal_error.
 *
 * Pure apart from the injected dependencies (tests pass their own).
 *
 * @package DrWallet
 */

namespace DrWallet;

final class PlatformCredits {

	/** Default life of a credit sent without expires_at (Settings: platform cashback life). */
	const DEFAULT_DAYS = 30;
	/** Longest life accepted. */
	const MAX_DAYS = 3650;
	/** Default source name of the platform. */
	const DEFAULT_SOURCE = 'safe_review_cashback';

	/** @var Ledger */
	private $ledger;
	/** @var callable(string):bool */
	private $features;
	/** @var callable(string,string):int (id|email|phone, value) -> user id; 0 = not found, -1 = more than one account matches */
	private $resolver;
	/** @var callable(Money,string):string */
	private $display;
	/** @var callable(string,array):string Translated history text: (kind, args). */
	private $text;
	/** @var callable():bool */
	private $ready;
	/** @var callable():string Currency shown at the top of balance(). */
	private $primary;
	/** @var callable():int Settings: phone digits. */
	private $phoneDigits;
	/** @var callable():int Settings: life of a credit sent without expires_at (days). */
	private $defaultDays;

	public function __construct( Ledger $ledger, array $deps = array() ) {
		$this->ledger   = $ledger;
		$this->features = isset( $deps['features'] ) ? $deps['features'] : static function ( string $f ): bool {
			return Features::enabled( $f );
		};
		$this->resolver = isset( $deps['resolve_user'] ) ? $deps['resolve_user'] : array( __CLASS__, 'resolveUser' );
		$this->display  = isset( $deps['display'] ) ? $deps['display'] : static function ( Money $m, string $c ): string {
			return $m->toDecimalString( 2 ) . ' ' . $c;
		};
		$this->text     = isset( $deps['text'] ) ? $deps['text'] : static function ( string $kind, array $a ): string {
			return '';
		};
		$this->ready    = isset( $deps['ready'] ) ? $deps['ready'] : static function (): bool {
			return true;
		};
		$this->defaultDays = isset( $deps['default_days'] ) ? $deps['default_days'] : static function (): int {
			return function_exists( 'get_option' ) ? Settings::platform_cashback_days() : self::DEFAULT_DAYS;
		};
		$this->phoneDigits = isset( $deps['phone_digits'] ) ? $deps['phone_digits'] : static function (): int {
			return function_exists( 'get_option' ) ? Settings::phone_digits() : 10;
		};
		$this->primary  = isset( $deps['primary_currency'] ) ? $deps['primary_currency'] : static function (): string {
			return Currency::base();
		};
	}

	/**
	 * Add cashback once per reference.
	 *
	 * @param array $args user (WordPress user id, or the billing email / phone of the customer), amount (decimal string,
	 *                    at most 2 decimals), currency, expires_at (ISO 8601 with a zone, "Y-m-d H:i:s" UTC or "Y-m-d";
	 *                    default 30 days), ref, source (default safe_review_cashback), note (history text),
	 *                    notify (bool, default false: the platform sends its own messages, so the plugin's expiry email
	 *                    is skipped for this credit).
	 */
	public function credit( array $args ): array {
		return $this->guard(
			function () use ( $args ) {
				$ref    = self::ref( isset( $args['ref'] ) ? $args['ref'] : null );
				$amount = self::amount( isset( $args['amount'] ) ? $args['amount'] : null );
				// A repeat is answered from the first credit before anything else is checked: a late retry (expiry date now
				// past, customer deleted, currency removed) still learns that the credit was made.
				$first = $this->ledger->platformCreditFor( $ref );
				if ( null !== $first ) {
					$this->assertSameCredit( $first, $args, $amount );
					return $this->creditAnswer( $first, true );
				}
				$userId   = $this->user( isset( $args['user'] ) ? $args['user'] : null );
				$currency = self::currency( isset( $args['currency'] ) ? $args['currency'] : null );
				$now      = $this->ledger->now();
				$expires  = self::expiresAt( isset( $args['expires_at'] ) ? $args['expires_at'] : null, $now, (int) call_user_func( $this->defaultDays ) );
				$source   = self::source( isset( $args['source'] ) ? $args['source'] : null );
				$note     = self::note( isset( $args['note'] ) ? $args['note'] : null );
				$details  = '' !== $note ? $note : (string) call_user_func( $this->text, 'credit', array( 'ref' => $ref ) );
				$r        = $this->ledger->platformCredit(
					$userId,
					$currency,
					$amount,
					$ref,
					$expires,
					array(
						'details'            => $details,
						'source_label'       => $source,
						'mute_expiry_notice' => empty( $args['notify'] ),
					)
				);
				return $this->creditAnswer( $r, (bool) $r['duplicate'] );
			}
		);
	}

	/**
	 * A repeat must describe the same credit: same amount and currency, and the same customer when they can still be
	 * found. Anything else is `ref_conflict`.
	 */
	private function assertSameCredit( array $first, array $args, string $amount ): void {
		$conflict = new PlatformError( 'ref_conflict', 'This reference was already credited with another user, currency or amount.' );
		$currency = isset( $args['currency'] ) && is_string( $args['currency'] ) ? strtoupper( trim( $args['currency'] ) ) : '';
		if ( $currency !== (string) $first['currency'] || Money::fromDecimalString( $amount )->compare( Money::fromDecimalString( (string) $first['amount'] ) ) !== 0 ) {
			throw $conflict;
		}
		try {
			$userId = $this->user( isset( $args['user'] ) ? $args['user'] : null );
		} catch ( PlatformError $e ) {
			if ( 'invalid_user' === $e->errorCode ) {
				throw $e;
			}
			return; // The account is gone: the reference, amount and currency already match.
		}
		if ( $userId !== (int) $first['user_id'] ) {
			throw $conflict;
		}
	}

	private function creditAnswer( array $r, bool $duplicate ): array {
		$c = (string) $r['currency'];
		return array(
			'ok'             => true,
			'duplicate'      => $duplicate,
			'transaction_id' => null === $r['transaction_id'] ? null : (int) $r['transaction_id'],
			'credit_id'      => (int) $r['batch_id'],
			'ref'            => (string) $r['ref'],
			'source'         => (string) $r['source_label'],
			'user_id'        => (int) $r['user_id'],
			'amount'         => Money::fromDecimalString( (string) $r['amount'] )->toDecimalString( 2 ),
			'currency'       => $c,
			'expires_at'     => self::iso( (string) $r['expires_at'] ),
			'status'         => $this->status( (int) $r['batch_id'] ),
			'balance'        => $this->ledger->balance( (int) $r['user_id'], $c )->toDecimalString( 2 ),
			'cashback'       => $this->ledger->cashbackBalance( (int) $r['user_id'], $c )->toDecimalString( 2 ),
		);
	}

	/** Cancel the credit of a reference: only the unspent part is removed. */
	public function cancel( $ref ): array {
		return $this->guard(
			function () use ( $ref ) {
				$ref = self::ref( $ref );
				$r   = $this->ledger->platformCancel( $ref, array( 'details' => (string) call_user_func( $this->text, 'cancel', array( 'ref' => $ref ) ) ) );
				$c   = (string) $r['currency'];
				return array(
					'ok'             => true,
					'duplicate'      => (bool) $r['duplicate'],
					'ref'            => (string) $r['ref'],
					'user_id'        => (int) $r['user_id'],
					'currency'       => $c,
					'amount'         => Money::fromDecimalString( (string) $r['amount'] )->toDecimalString( 2 ),
					'removed'        => Money::fromDecimalString( (string) $r['removed'] )->toDecimalString( 2 ),
					'spent'          => Money::fromDecimalString( (string) $r['spent'] )->toDecimalString( 2 ),
					'expired'        => Money::fromDecimalString( (string) $r['expired'] )->toDecimalString( 2 ),
					'transaction_id' => null === $r['transaction_id'] ? null : (int) $r['transaction_id'],
					'balance'        => $this->ledger->balance( (int) $r['user_id'], $c )->toDecimalString( 2 ),
				);
			}
		);
	}

	/** Open cashback credits of a customer, in spending order (soonest expiry first). */
	public function credits( $user ): array {
		return $this->guard(
			function () use ( $user ) {
				$userId = $this->user( $user );
				$out    = array();
				foreach ( $this->ledger->platformCredits( $userId ) as $b ) {
					$out[] = array(
						'id'         => $b['batch_id'],
						'ref'        => $b['ref'],
						'currency'   => $b['currency'],
						'amount'     => Money::fromDecimalString( $b['amount'] )->toDecimalString( 2 ),
						'remaining'  => Money::fromDecimalString( $b['remaining'] )->toDecimalString( 2 ),
						'expires_at' => self::iso( $b['expires_at'] ),
						'created_at' => self::iso( $b['created_at'] ),
					);
				}
				return array(
					'ok'      => true,
					'user_id' => $userId,
					'credits' => $out,
					'as_of'   => self::iso( $this->ledger->now() ),
				);
			}
		);
	}

	/**
	 * Whole balance and its cashback part. Top level: the shop currency when it is a wallet currency, else the first
	 * wallet currency; `balances` lists every wallet currency.
	 * Reads need only the switch: this works for any customer id the caller already trusts.
	 */
	public function balance( $user ): array {
		return $this->guard(
			function () use ( $user ) {
				$userId = $this->user( $user );
				$now    = $this->ledger->now();
				$list   = array();
				foreach ( Currency::all() as $c ) {
					$total  = $this->ledger->balance( $userId, $c, $now );
					$cb     = $this->ledger->cashbackBalance( $userId, $c, $now );
					$list[] = array(
						'currency' => $c,
						'balance'  => $total->toDecimalString( 2 ),
						'cashback' => $cb->toDecimalString( 2 ),
						'display'  => (string) call_user_func( $this->display, $total, $c ),
					);
				}
				$base = (string) call_user_func( $this->primary );
				$top  = $list[0];
				foreach ( $list as $row ) {
					if ( $row['currency'] === $base ) {
						$top = $row;
					}
				}
				return array(
					'ok'       => true,
					'user_id'  => $userId,
					'balance'  => $top['balance'],
					'cashback' => $top['cashback'],
					'currency' => $top['currency'],
					'display'  => $top['display'],
					'balances' => $list,
					'as_of'    => self::iso( $now ),
				);
			}
		);
	}

	/* ------------------------------------------------------------------ */

	private function guard( callable $work ): array {
		if ( ! call_user_func( $this->ready ) ) {
			return self::error( 'unavailable', 'Dr Wallet is not running on this site.' );
		}
		if ( ! call_user_func( $this->features, 'platform_cashback' ) ) {
			return self::error( 'feature_disabled', 'Platform cashback is turned off in Dr Wallet settings.' );
		}
		try {
			return $work();
		} catch ( PlatformError $e ) {
			return self::error( $e->errorCode, $e->getMessage() );
		} catch ( FeatureDisabled $e ) {
			return self::error( 'feature_disabled', 'Platform cashback is turned off in Dr Wallet settings.' );
		} catch ( InvalidOperation $e ) {
			$m = $e->getMessage();
			if ( 'ref_conflict' === $m ) {
				return self::error( 'ref_conflict', 'This reference was already credited with another user, currency or amount.' );
			}
			if ( 'not_found' === $m ) {
				return self::error( 'not_found', 'No credit was made with this reference.' );
			}
			if ( false !== strpos( $m, 'Amount' ) ) {
				return self::error( 'invalid_amount', $m );
			}
			return self::error( 'internal_error', $m );
		} catch ( \InvalidArgumentException $e ) {
			$m = $e->getMessage();
			if ( 'invalid_ref' === $m ) {
				return self::error( 'invalid_ref', 'ref must be 1-100 characters: letters, digits and . _ : # / - with no spaces.' );
			}
			if ( false !== strpos( $m, 'expires_at' ) ) {
				return self::error( 'invalid_expires_at', $m );
			}
			if ( false !== stripos( $m, 'currency' ) ) {
				return self::error( 'invalid_currency', $m );
			}
			return self::error( 'internal_error', $m );
		} catch ( \Throwable $e ) {
			if ( function_exists( 'error_log' ) ) {
				error_log( 'Dr Wallet: platform credit call failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
			return self::error( 'internal_error', 'The wallet could not complete the request.' );
		}
	}

	private static function error( string $code, string $message ): array {
		return array(
			'ok'      => false,
			'error'   => $code,
			'message' => $message,
		);
	}

	/**
	 * Who the call is about. Explicit form: {id: 5} | {email: "..."} | {phone: "..."}. Short form: an integer is a user
	 * id; a string with "@" is an email; a digits-only string of at most 6 digits (no leading 0, and shorter than the
	 * phone digits setting) is a user id; anything else is a phone. Send {"id": ...} or an integer for a larger id.
	 *
	 * @param mixed $raw Raw value.
	 */
	private function user( $raw ): int {
		list( $kind, $value ) = self::userRef( $raw, (int) call_user_func( $this->phoneDigits ) );
		$id = (int) call_user_func( $this->resolver, $kind, $value );
		if ( -1 === $id ) {
			throw new PlatformError( 'user_not_found', 'More than one account matches this email or phone; send the user id.' );
		}
		if ( $id <= 0 ) {
			throw new PlatformError( 'user_not_found', 'No customer account matches this user.' );
		}
		return $id;
	}

	/**
	 * @param mixed $raw Raw value.
	 * @return array{0:string,1:string} [id|email|phone, value]
	 */
	public static function userRef( $raw, int $phoneDigits = 10 ): array {
		$bad = new PlatformError( 'invalid_user', 'user must be a user id, an email or a phone: 5, {"id":5}, {"email":"..."} or {"phone":"..."}.' );
		if ( is_array( $raw ) ) {
			if ( 1 !== count( $raw ) ) {
				throw $bad;
			}
			$kind  = (string) key( $raw );
			$value = current( $raw );
			if ( ! in_array( $kind, array( 'id', 'email', 'phone' ), true ) || ! ( is_string( $value ) || is_int( $value ) ) ) {
				throw $bad;
			}
			$value = trim( (string) $value );
			if ( '' === $value || ( 'id' === $kind && ! preg_match( '/^[1-9][0-9]{0,19}$/D', $value ) ) ) {
				throw $bad;
			}
			return array( $kind, $value );
		}
		if ( is_int( $raw ) ) {
			if ( $raw <= 0 ) {
				throw $bad;
			}
			return array( 'id', (string) $raw );
		}
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			throw $bad;
		}
		$raw = trim( $raw );
		if ( false !== strpos( $raw, '@' ) ) {
			return array( 'email', $raw );
		}
		// A short digit string is an id: at most 6 digits and fewer than a phone number has (Settings: phone digits).
		// Anything longer is read as a phone. Larger ids: send {"id": ...} or an integer.
		$maxId = min( 6, max( 1, $phoneDigits - 1 ) );
		if ( preg_match( '/^[1-9][0-9]{0,' . ( $maxId - 1 ) . '}$/D', $raw ) ) {
			return array( 'id', $raw );
		}
		return array( 'phone', $raw );
	}

	/**
	 * WordPress lookup: an id must be an existing user; an email matches the account email, then a unique billing
	 * email; a phone is matched on its trailing digits (Settings: phone digits), like the gift recipient lookup.
	 *
	 * @param string $kind  id|email|phone.
	 * @param string $value Value.
	 * @return int User id, 0 = none, -1 = ambiguous.
	 */
	public static function resolveUser( string $kind, string $value ): int {
		if ( 'id' === $kind ) {
			$id = (int) $value;
			return $id > 0 && get_userdata( $id ) && self::member( $id ) ? $id : 0;
		}
		$raw = $value;
		if ( 'email' === $kind ) {
			if ( ! is_email( $raw ) ) {
				return 0;
			}
			$u = get_user_by( 'email', $raw );
			if ( $u && self::member( (int) $u->ID ) ) {
				return (int) $u->ID;
			}
			$ids = get_users(
				array(
					'meta_key'   => 'billing_email', // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value' => $raw, // phpcs:ignore WordPress.DB.SlowDBQuery
					'fields'     => 'ID',
					'number'     => 2,
				)
			);
			$ids = array_values( array_filter( array_map( 'intval', (array) $ids ), array( __CLASS__, 'member' ) ) ); // Only this site's customers.
			if ( count( $ids ) > 1 ) {
				return -1;
			}
			return empty( $ids ) ? 0 : (int) $ids[0];
		}
		$key = Codes\BuyAsGift::phoneKey( $raw, Settings::phone_digits() );
		$id  = '' === $key ? 0 : Codes\BuyAsGift::userByPhone( $key );
		return $id > 0 && self::member( $id ) ? $id : 0;
	}

	/** Multisite: only a member of this site (user accounts are network-wide, the wallet is per site). */
	private static function member( int $id ): bool {
		return ! function_exists( 'is_multisite' ) || ! is_multisite() || is_user_member_of_blog( $id, get_current_blog_id() );
	}

	/** @param mixed $raw */
	private static function amount( $raw ): string {
		if ( is_int( $raw ) ) {
			$raw = (string) $raw;
		} elseif ( is_float( $raw ) ) {
			$cents = round( $raw * 100 );
			if ( abs( $raw * 100 - $cents ) > 1e-6 ) {
				throw new PlatformError( 'invalid_amount', 'amount must have at most 2 decimals.' );
			}
			$raw = sprintf( '%.2f', $cents / 100 );
		}
		if ( ! is_string( $raw ) || ! preg_match( '/^\d{1,8}(\.\d{1,2})?$/D', trim( $raw ) ) ) {
			throw new PlatformError( 'invalid_amount', 'amount must be a positive decimal string with at most 2 decimals, e.g. "12.50".' );
		}
		$m = Money::fromDecimalString( trim( $raw ) );
		if ( ! $m->isPositive() ) {
			throw new PlatformError( 'invalid_amount', 'amount must be greater than zero.' );
		}
		return $m->toDecimalString( 2 );
	}

	/** @param mixed $raw */
	private static function currency( $raw ): string {
		$c = is_string( $raw ) ? strtoupper( trim( $raw ) ) : '';
		if ( '' === $c || ! in_array( $c, Currency::all(), true ) ) {
			throw new PlatformError( 'invalid_currency', 'currency must be one of the wallet currencies: ' . implode( ', ', Currency::all() ) . '.' );
		}
		return $c;
	}

	/** @param mixed $raw */
	private static function ref( $raw ): string {
		if ( is_int( $raw ) ) {
			$raw = (string) $raw;
		}
		$ref = is_string( $raw ) ? trim( $raw ) : '';
		if ( ! Ledger::validRef( $ref ) ) {
			throw new PlatformError( 'invalid_ref', 'ref must be 1-100 characters: letters, digits and . _ : # / - with no spaces.' );
		}
		return $ref;
	}

	/** @param mixed $raw */
	private static function source( $raw ): string {
		if ( null === $raw || '' === $raw ) {
			return self::DEFAULT_SOURCE;
		}
		if ( ! is_string( $raw ) || ! preg_match( '/^[a-z0-9_]{1,40}$/D', $raw ) ) {
			throw new PlatformError( 'invalid_source', 'source must be 1-40 characters: a-z, 0-9 and _.' );
		}
		return $raw;
	}

	/** @param mixed $raw */
	private static function note( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$t = trim( preg_replace( '/\s+/u', ' ', strip_tags( $raw ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $t, 0, 255 ) : substr( $t, 0, 255 );
	}

	/**
	 * Expiry as UTC "Y-m-d H:i:s". Accepts ISO 8601 with a zone (2026-02-01T10:00:00Z, ...+02:00), "Y-m-d H:i:s" (UTC),
	 * "Y-m-d" (end of that day, UTC) or a Unix timestamp. Missing: $defaultDays from now (Settings, default 30). Must be in the future, at most 10 years.
	 *
	 * @param mixed $raw Raw value.
	 */
	public static function expiresAt( $raw, string $now, int $defaultDays = self::DEFAULT_DAYS ): string {
		$utc = new \DateTimeZone( 'UTC' );
		$at  = null;
		if ( null === $raw || '' === $raw ) {
			return (string) Expiry::expiresAt( $now, max( 1, min( self::MAX_DAYS, $defaultDays ) ) );
		}
		if ( is_int( $raw ) || ( is_string( $raw ) && preg_match( '/^\d{9,11}$/D', $raw ) ) ) {
			$at = ( new \DateTimeImmutable( '@' . (int) $raw ) )->setTimezone( $utc );
		} elseif ( is_string( $raw ) ) {
			$s = trim( $raw );
			if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $s ) ) {
				$at = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $s . ' 23:59:59', $utc );
			} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $s ) ) {
				$at = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $s, $utc );
			} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})$/Di', $s ) ) {
				try {
					$at = ( new \DateTimeImmutable( $s ) )->setTimezone( $utc );
				} catch ( \Exception $e ) {
					$at = null;
				}
			}
			if ( $at ) {
				// Reject rolled-over dates such as 2026-02-31.
				$errors = \DateTimeImmutable::getLastErrors();
				if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
					$at = null;
				}
				if ( $at && substr( $s, 0, 10 ) !== $at->setTimezone( self::zoneOf( $s ) )->format( 'Y-m-d' ) ) {
					$at = null;
				}
			}
		}
		if ( ! $at ) {
			throw new PlatformError( 'invalid_expires_at', 'expires_at must be ISO 8601 with a zone (e.g. 2026-02-01T00:00:00Z), "Y-m-d H:i:s" in UTC, or "Y-m-d".' );
		}
		$v = $at->format( 'Y-m-d H:i:s' );
		if ( strcmp( $v, $now ) <= 0 ) {
			throw new PlatformError( 'invalid_expires_at', 'expires_at must be in the future.' );
		}
		if ( strcmp( $v, (string) Expiry::expiresAt( $now, self::MAX_DAYS ) ) > 0 ) {
			throw new PlatformError( 'invalid_expires_at', 'expires_at must be at most 10 years away.' );
		}
		return $v;
	}

	/** The zone written in an ISO string (UTC when none or Z). */
	private static function zoneOf( string $s ): \DateTimeZone {
		if ( preg_match( '/([+-]\d{2}):?(\d{2})$/D', $s, $m ) ) {
			return new \DateTimeZone( $m[1] . ':' . $m[2] );
		}
		return new \DateTimeZone( 'UTC' );
	}

	private function status( int $batchId ): string {
		$b = $this->ledger->batch( $batchId );
		if ( null === $b ) {
			return 'unknown';
		}
		if ( 'active' === $b['status'] && null !== $b['expires_at'] && strcmp( (string) $b['expires_at'], $this->ledger->now() ) <= 0 ) {
			return 'expired';
		}
		return (string) $b['status'];
	}

	private static function iso( ?string $utc ): ?string {
		return Api\BalanceView::iso( $utc );
	}
}
