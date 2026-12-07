<?php
/**
 * Wallet currencies.
 *
 * Default: USD and EGP (unchanged). With feature `custom_currencies` the site chooses its own list (option
 * `dr_wallet_currencies`, ISO 4217 codes, the first one is the base of the exchange rates). Only currencies with two
 * decimals are accepted: every amount in the wallet is kept to the cent.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Currency {

	const USD = 'USD';
	const EGP = 'EGP';

	const DEFAULT_LIST = array( self::USD, self::EGP );
	const OPTION       = 'dr_wallet_currencies';

	/** ISO 4217 currencies that do NOT use two decimals (0, 3 or 4). Refused: the wallet rounds everything to cents. */
	const NOT_TWO_DECIMALS = array(
		'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
		'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND', 'CLF', 'UYW',
	);

	/** @var string[]|null Test / request override of the list. */
	private static $override = null;

	/** @return string[] The wallet currencies of this site; the first one is the rate base. */
	public static function all(): array {
		if ( null !== self::$override ) {
			return self::$override;
		}
		if ( ! function_exists( 'get_option' ) || ! Features::enabled( 'custom_currencies' ) ) {
			return self::DEFAULT_LIST;
		}
		$clean = self::cleanList( get_option( self::OPTION, self::DEFAULT_LIST ) );
		return empty( $clean['list'] ) ? self::DEFAULT_LIST : $clean['list'];
	}

	/** Base of the exchange rates: the first wallet currency. */
	public static function base(): string {
		$all = self::all();
		return (string) reset( $all );
	}

	/** Tests only: force a list (null restores the normal one). @param string[]|null $list */
	public static function override( ?array $list ): void {
		self::$override = null === $list ? null : self::cleanList( $list )['list'];
	}

	public static function isSupported( string $code ): bool {
		return in_array( strtoupper( trim( $code ) ), self::all(), true );
	}

	/** A three-letter ISO code with two decimals. */
	public static function isValidCode( string $code ): bool {
		return 1 === preg_match( '/^[A-Z]{3}$/D', $code ) && ! in_array( $code, self::NOT_TWO_DECIMALS, true );
	}

	/**
	 * Clean an admin list: codes upper-cased, unique, in order; invalid ones reported.
	 *
	 * @param mixed $raw Array of codes, or a string separated by commas / spaces / new lines.
	 * @return array{list:string[],bad:string[]}
	 */
	public static function cleanList( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		}
		$list = array();
		$bad  = array();
		foreach ( is_array( $raw ) ? $raw : array() as $c ) {
			if ( ! is_scalar( $c ) ) {
				continue;
			}
			$c = strtoupper( trim( (string) $c ) );
			if ( '' === $c ) {
				continue;
			}
			if ( ! self::isValidCode( $c ) ) {
				$bad[] = substr( $c, 0, 10 );
				continue;
			}
			if ( ! in_array( $c, $list, true ) ) {
				$list[] = $c;
			}
		}
		return array( 'list' => $list, 'bad' => $bad );
	}

	/**
	 * Uppercase + validate against this site's list.
	 */
	public static function normalize( string $code ): string {
		$code = strtoupper( trim( $code ) );
		if ( ! in_array( $code, self::all(), true ) ) {
			throw new \InvalidArgumentException( 'Unsupported currency: ' . $code );
		}
		return $code;
	}
}
