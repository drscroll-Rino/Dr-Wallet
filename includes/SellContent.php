<?php
/**
 * Sell content: pure decisions plus the unlock operation (one Ledger transaction: debit + unlock row + audit row).
 * The shortcode and the unlock form live in SellContentView.
 *
 * @package DrWallet
 */

namespace DrWallet;

class SellContent {

	const TAG = 'dr-wallet-sell-content';

	/** @var Ledger */
	private $ledger;
	/** @var UnlockStore */
	private $unlocks;

	public function __construct( Ledger $ledger, UnlockStore $unlocks ) {
		$this->ledger  = $ledger;
		$this->unlocks = $unlocks;
	}

	/**
	 * What a visitor sees.
	 *
	 * @return string login (logged out) | unlocked | insufficient (balance below the price) | show_unlock (title, price, button).
	 */
	public static function decision( bool $isLoggedIn, bool $unlocked, Money $balance, Money $price ): string {
		if ( ! $isLoggedIn ) {
			return 'login';
		}
		if ( $unlocked ) {
			return 'unlocked';
		}
		return $balance->compare( $price ) < 0 ? 'insufficient' : 'show_unlock';
	}

	/** Idempotency key AND unique unlock key: sell:{post_id}:{shortcode_index}:{user_id}. */
	public static function key( int $postId, int $index, int $userId ): string {
		return 'sell:' . $postId . ':' . $index . ':' . $userId;
	}

	/** Positive price with at most 2 decimals, else null. */
	public static function parsePrice( string $raw ): ?Money {
		$m = SettingsValidator::decimal( $raw );
		if ( null === $m || ! $m->isPositive() || ! $m->equals( Money::fromDecimalString( $m->toDecimalString( 2 ) ) ) ) {
			return null;
		}
		return $m;
	}

	public function isUnlocked( int $userId, int $postId, int $index ): bool {
		return $userId > 0 && $this->unlocks->has( $userId, self::key( $postId, $index, $userId ) );
	}

	/**
	 * Debit the price and record the unlock, once.
	 *
	 * @return string 'unlocked' (paid now or replayed) | 'insufficient'.
	 * @throws \Throwable Anything else (nothing is written).
	 */
	public function unlock( int $userId, int $postId, int $index, string $currency, Money $price ): string {
		$key = self::key( $postId, $index, $userId );
		if ( $this->unlocks->has( $userId, $key ) ) {
			return 'unlocked';
		}
		try {
			$this->ledger->atomicOp(
				$key,
				'sell_unlock',
				array( $userId ),
				function () use ( $userId, $postId, $index, $currency, $price, $key ) {
					$res = $this->ledger->debitWithin(
						$userId,
						$currency,
						$price,
						array(
							'details' => 'Content unlock (post #' . $postId . ')',
							'audit'   => 'sell_unlock',
						)
					);
					if ( ! $this->unlocks->insert( $userId, $postId, $key, $this->ledger->now() ) ) {
						throw new InvalidOperation( 'Content already unlocked.' ); // Rolls the debit back.
					}
					return array(
						'post_id'        => $postId,
						'index'          => $index,
						'currency'       => $res['currency'],
						'amount'         => $res['amount'],
						'transaction_id' => $res['transaction_id'],
					);
				}
			);
		} catch ( InsufficientBalance $e ) {
			return 'insufficient';
		}
		return 'unlocked';
	}

	/** An administrator saw the content without paying: one audit row per administrator and block. */
	public function logPreview( int $adminId, int $postId, int $index ): void {
		$this->ledger->atomicOp(
			'sell_preview:' . $postId . ':' . $index . ':' . $adminId,
			'sell_preview',
			array( $adminId ),
			function () use ( $adminId, $postId, $index ) {
				$this->ledger->auditWithin( $adminId, 'sell_preview_free', $adminId, array( 'post_id' => $postId, 'index' => $index ) );
				return array( 'post_id' => $postId, 'index' => $index );
			}
		);
	}

	/**
	 * Top-level sell shortcodes of a post body, in document order (escaped `[[...]]` skipped). Needs WordPress.
	 *
	 * @return array[] Attribute arrays.
	 */
	public static function blocks( string $content ): array {
		$out = array();
		if ( ! function_exists( 'get_shortcode_regex' ) || false === strpos( $content, '[' . self::TAG ) ) {
			return $out;
		}
		if ( preg_match_all( '/' . get_shortcode_regex( array( self::TAG ) ) . '/', $content, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $one ) {
				if ( '[' === $one[1] && ']' === $one[6] ) {
					continue;
				}
				$atts  = shortcode_parse_atts( $one[3] );
				$out[] = is_array( $atts ) ? $atts : array();
			}
		}
		return $out;
	}
}
