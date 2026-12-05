<?php
namespace DrWallet\Tests\Support;

use DrWallet\Ledger;

/**
 * Test wiring: fixed clock, all features on, user 1 is the only administrator, legacy currency USD.
 */
class Factory {

	public $store;
	public $ledger;
	public $now = '2026-01-01 00:00:00';
	public $features;
	public $options = array();

	public function __construct( ?MemoryStore $store = null, string $legacy = 'USD' ) {
		$this->store    = $store ? $store : new MemoryStore();
		$this->features = array(
			'wallet_payment' => true,
			'refunds'        => true,
			'cashback'       => true,
			'transfers'      => true,
			'withdrawals'    => true,
			'expiry'         => true,
			'expiry_notice'  => true,
		);
		$this->ledger   = new Ledger(
			$this->store,
			array(
				'now'             => function () {
					return $this->now;
				},
				'features'        => function ( $f ) {
					return ! empty( $this->features[ $f ] );
				},
				'can'             => function ( $uid, $cap ) {
					return 1 === $uid && 'manage_woocommerce' === $cap;
				},
				'option'          => function ( $n, $d = null ) {
					return array_key_exists( $n, $this->options ) ? $this->options[ $n ] : $d;
				},
				'legacy_currency' => function () use ( $legacy ) {
					return $legacy;
				},
			)
		);
	}

	public function credit( int $user, string $cur, string $amount, array $opts = array(), string $source = 'topup' ): array {
		static $n = 0;
		$opts += array( 'idempotency_key' => 'test:credit:' . ( ++$n ) );
		return $this->ledger->credit( $user, $cur, $amount, $source, $opts );
	}
}
