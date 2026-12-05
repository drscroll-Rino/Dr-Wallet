<?php
/**
 * Reads exchange rates from the FOX (WOOCS) currency switcher plugin.
 *
 * ALL access to the plugin is behind ONE swappable function: the "reader". The reader returns
 * an array code => rate relative to FOX's base currency (base = 1), e.g. array('EGP' => '1', 'USD' => '0.02').
 * The default reader (self::readFromPlugin) only uses the filter `dr_wallet_fox_currencies`; it does NOT call
 * FOX internals, because the function/option names have not been verified against a live FOX install.
 * Until a reader yields both USD and EGP, available() is false and the manual rate is used.
 *
 * @package DrWallet
 */

namespace DrWallet\Rates;

final class FoxRateProvider implements RateProvider {

	/** @var callable */
	private $reader;

	/** @param callable|null $reader function(): ?array<string,mixed> */
	public function __construct( ?callable $reader = null ) {
		$this->reader = null === $reader ? array( __CLASS__, 'readFromPlugin' ) : $reader;
	}

	/**
	 * THE single place that talks to FOX. Replace through the filter after verifying FOX on a real site:
	 *   add_filter( 'dr_wallet_fox_currencies', function () { return array( 'EGP' => '1', 'USD' => '0.02' ); } );
	 *
	 * @return array<string,mixed>|null
	 */
	public static function readFromPlugin(): ?array {
		if ( ! function_exists( 'apply_filters' ) ) {
			return null;
		}
		$rates = apply_filters( 'dr_wallet_fox_currencies', null );
		return is_array( $rates ) ? $rates : null;
	}

	public function available(): bool {
		return null !== $this->rate( 'USD', 'EGP' );
	}

	public function rate( string $from, string $to ): ?string {
		$from = strtoupper( $from );
		$to   = strtoupper( $to );
		if ( $from === $to ) {
			return '1';
		}
		$rates = call_user_func( $this->reader );
		if ( ! is_array( $rates ) || ! isset( $rates[ $from ], $rates[ $to ] ) ) {
			return null;
		}
		$f = RateMath::parse( $rates[ $from ] );
		$t = RateMath::parse( $rates[ $to ] );
		if ( null === $f || null === $t ) {
			return null;
		}
		$r = RateMath::ratio( $t, $f );
		return null === $r ? null : $r->toPlainString();
	}
}
