<?php
namespace DrWallet\Tests;

use DrWallet\Codes\AttemptThrottle;
use DrWallet\Codes\CodeHasher;
use DrWallet\Codes\CodeRejected;
use DrWallet\Codes\CodeRules;
use DrWallet\Codes\CodeService;
use DrWallet\Codes\CodeValidity;
use DrWallet\Codes\DiscountMath;
use DrWallet\Codes\GiftCardFlow;
use DrWallet\Codes\RateLimiter;
use DrWallet\Converter;
use DrWallet\Money;
use DrWallet\NotAuthorized;
use DrWallet\Tests\Support\Factory;
use DrWallet\Tests\Support\MemoryCodeStore;
use PHPUnit\Framework\TestCase;

class CodesTest extends TestCase {

	const SECRET = 'abcdefghijklmnopqrstuvwxyz0123456789abcdef';

	/** @var Factory */
	private $f;
	/** @var MemoryCodeStore */
	private $cs;
	/** @var CodeService */
	private $svc;

	protected function setUp(): void {
		$this->f   = new Factory();
		$this->cs  = new MemoryCodeStore();
		$n         = 0;
		$this->svc = new CodeService(
			$this->f->ledger,
			$this->cs,
			array(
				'secret' => static function () {
					return self::SECRET;
				},
				'random' => static function ( $bytes ) use ( &$n ) {
					++$n;
					return substr( hash( 'sha256', 'seed' . $n, true ) . hash( 'sha256', 'more' . $n, true ), 0, $bytes );
				},
				'can'    => static function ( $uid, $cap ) {
					return 1 === $uid && 'manage_woocommerce' === $cap;
				},
			)
		);
	}

	private function spec( array $over = array() ): array {
		$in = array_merge(
			array( 'type' => 'wallet_credit', 'currency' => 'USD', 'value' => '5', 'max_uses' => '1', 'rules' => array() ),
			$over
		);
		$v = CodeService::validateSpec( $in, $this->f->now );
		$this->assertSame( array(), $v['errors'] );
		return $v['spec'];
	}

	/** @return array{0:int,1:string} id and plaintext */
	private function make( array $over = array() ): array {
		$r = $this->svc->create( 1, $this->spec( $over ), 1 );
		return array( $r['ids'][0], $r['codes'][0] );
	}

	/* ---- hash / normalisation ---- */

	public function test_normalisation_makes_case_dash_space_irrelevant() {
		$a = CodeHasher::hash( 'abcd-efgh-jkmn', self::SECRET );
		$this->assertSame( $a, CodeHasher::hash( "  ABCD EFGH\tJKMN ", self::SECRET ) );
		$this->assertSame( $a, CodeHasher::hash( 'ABCDEFGHJKMN', self::SECRET ) );
		$this->assertNotSame( $a, CodeHasher::hash( 'ABCD-EFGH-JKMP', self::SECRET ) );
		$this->assertSame( 64, strlen( $a ) );
	}

	public function test_hash_is_keyed_and_needs_a_secret() {
		$this->assertNotSame( CodeHasher::hash( 'X', self::SECRET ), CodeHasher::hash( 'X', self::SECRET . '2' ) );
		$this->assertSame( hash_hmac( 'sha256', 'ABC', self::SECRET ), CodeHasher::hash( 'a-b-c', self::SECRET ) );
		$this->expectException( \InvalidArgumentException::class );
		CodeHasher::hash( 'X', '' );
	}

	public function test_generated_code_shape_and_entropy() {
		$code = CodeHasher::generate();
		$this->assertMatchesRegularExpression( '/^([A-HJ-NP-Z2-9]{4}-){7}[A-HJ-NP-Z2-9]{4}$/', $code );
		$this->assertNotSame( $code, CodeHasher::generate() );
		$this->assertGreaterThanOrEqual( 16, CodeHasher::BYTES );
		$this->assertSame( 32, strlen( CodeHasher::ALPHABET ) );
	}

	public function test_generate_uses_every_bit_of_the_randomness() {
		$zero = CodeHasher::generate( static function ( $n ) {
			return str_repeat( "\x00", $n );
		} );
		$ones = CodeHasher::generate( static function ( $n ) {
			return str_repeat( "\xff", $n );
		} );
		$this->assertSame( 'AAAA-AAAA-AAAA-AAAA-AAAA-AAAA-AAAA-AAAA', $zero );
		$this->assertSame( '9999-9999-9999-9999-9999-9999-9999-9999', $ones );
		$last = CodeHasher::generate( static function ( $n ) {
			return str_repeat( "\x00", $n - 1 ) . "\x01";
		} );
		$this->assertNotSame( $zero, $last );
	}

	public function test_generate_rejects_short_randomness() {
		$this->expectException( \RuntimeException::class );
		CodeHasher::generate( static function () {
			return 'abc';
		} );
	}

	public function test_comparison_is_constant_time_equals() {
		$h = CodeHasher::hash( 'X', self::SECRET );
		$this->assertTrue( CodeHasher::equals( $h, $h ) );
		$this->assertFalse( CodeHasher::equals( $h, CodeHasher::hash( 'Y', self::SECRET ) ) );
		$src = file_get_contents( dirname( __DIR__ ) . '/includes/Codes/CodeHasher.php' );
		$this->assertStringContainsString( 'hash_equals', $src );
	}

	public function test_only_the_hash_is_stored() {
		list( $id, $plain ) = $this->make();
		$row  = $this->cs->codes[ $id ];
		$dump = json_encode( array( $row, $this->f->store->audit, $this->f->store->operations ) );
		$this->assertStringNotContainsString( $plain, $dump );
		$this->assertStringNotContainsString( str_replace( '-', '', $plain ), $dump );
		$this->assertSame( $this->svc->hash( $plain ), $row['code_hash'] );
		$this->assertSame( $id, $this->svc->find( strtolower( $plain ) )['id'] );
		$this->assertNull( $this->svc->find( 'NOPE-NOPE' ) );
		$this->assertNull( $this->svc->find( '' ) );
	}

	/* ---- rate limiter (injected clock) ---- */

	public function test_rate_limiter_blocks_at_max_and_recovers() {
		$att = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$r = RateLimiter::check( $att, 1000 + $i, 10, 900 );
			$this->assertTrue( $r['allowed'] );
			$att = RateLimiter::record( $att, 1000 + $i, 900 );
		}
		$r = RateLimiter::check( $att, 1010, 10, 900 );
		$this->assertFalse( $r['allowed'] );
		$this->assertSame( 1000 + 900 - 1010, $r['retry_after'] );
		$this->assertTrue( RateLimiter::check( $att, 1000 + 900, 10, 900 )['allowed'] ); // Oldest left the window.
		$this->assertFalse( RateLimiter::check( $att, 1000 + 899, 10, 900 )['allowed'] );
	}

	public function test_throttle_counts_ip_and_user_buckets_separately() {
		$store = array();
		$now   = 5000;
		$t     = new AttemptThrottle(
			static function ( $k ) use ( &$store ) {
				return isset( $store[ $k ] ) ? $store[ $k ] : false;
			},
			static function ( $k, $v, $ttl ) use ( &$store ) {
				$store[ $k ] = $v;
			},
			static function () use ( &$now ) {
				return $now;
			},
			3,
			900
		);
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertTrue( $t->check( '1.2.3.4', 7 )['allowed'] );
			$t->recordFailure( '1.2.3.4', 7 );
		}
		$this->assertFalse( $t->check( '1.2.3.4', 7 )['allowed'] );
		$this->assertFalse( $t->check( '9.9.9.9', 7 )['allowed'], 'same user from another IP is still blocked' );
		$this->assertFalse( $t->check( '1.2.3.4', 8 )['allowed'], 'same IP with another user is still blocked' );
		$this->assertTrue( $t->check( '9.9.9.9', 8 )['allowed'] );
		$now += 901;
		$this->assertTrue( $t->check( '1.2.3.4', 7 )['allowed'] );
		foreach ( array_keys( $store ) as $k ) {
			$this->assertStringNotContainsString( '1.2.3.4', $k );
		}
	}

	/* ---- validity ---- */

	public function test_validity_window_status_and_lock() {
		$base = array( 'status' => 'active', 'valid_from' => '2026-01-01 00:00:00', 'valid_until' => '2026-02-01 00:00:00', 'locked_user_id' => null, 'max_uses' => 0, 'used_count' => 9 );
		$this->assertNull( CodeValidity::reason( $base, 5, '2026-01-01 00:00:00' ) );
		$this->assertSame( 'not_started', CodeValidity::reason( $base, 5, '2025-12-31 23:59:59' ) );
		$this->assertNull( CodeValidity::reason( $base, 5, '2026-01-31 23:59:59' ) );
		$this->assertSame( 'expired', CodeValidity::reason( $base, 5, '2026-02-01 00:00:00' ) );
		$this->assertSame( 'status', CodeValidity::reason( array_merge( $base, array( 'status' => 'disabled' ) ), 5, '2026-01-10 00:00:00' ) );
		$this->assertSame( 'used_up', CodeValidity::reason( array_merge( $base, array( 'status' => 'used_up' ) ), 5, '2026-01-10 00:00:00' ) );
		$locked = array_merge( $base, array( 'locked_user_id' => 5 ) );
		$this->assertNull( CodeValidity::reason( $locked, 5, '2026-01-10 00:00:00' ) );
		$this->assertSame( 'locked', CodeValidity::reason( $locked, 6, '2026-01-10 00:00:00' ) );
		$open = array_merge( $base, array( 'valid_from' => null, 'valid_until' => null ) );
		$this->assertNull( CodeValidity::reason( $open, 6, '2030-01-01 00:00:00' ) );
	}

	public function test_max_uses_boundary() {
		$c = array( 'status' => 'active', 'valid_from' => null, 'valid_until' => null, 'locked_user_id' => null, 'max_uses' => 3, 'used_count' => 2 );
		$this->assertNull( CodeValidity::reason( $c, 1, '2026-01-01 00:00:00' ) );
		$c['used_count'] = 3;
		$this->assertSame( 'used_up', CodeValidity::reason( $c, 1, '2026-01-01 00:00:00' ) );
		$this->assertSame( 'used_up', CodeValidity::statusAfter( array( 'status' => 'active', 'max_uses' => 3 ), 3 ) );
		$this->assertSame( 'active', CodeValidity::statusAfter( array( 'status' => 'used_up', 'max_uses' => 0 ), 99 ) );
		$this->assertSame( 'disabled', CodeValidity::statusAfter( array( 'status' => 'disabled', 'max_uses' => 1 ), 1 ) );
	}

	/* ---- wallet credit through the ledger ---- */

	public function test_wallet_credit_redeems_in_code_currency_without_conversion() {
		list( $id, $plain ) = $this->make( array( 'currency' => 'EGP', 'value' => '250.5', 'max_uses' => '5', 'rules' => array( 'batch_expiry_days' => 30 ) ) );
		$code = $this->svc->lookupUsable( $plain, 7 );
		$this->assertNotNull( $code );
		$res = $this->svc->redeemWallet( $id, 7 );
		$this->assertSame( 'EGP', $res['currency'] );
		$this->assertSame( '250.50', Money::fromDecimalString( $res['amount'] )->toDecimalString( 2 ) );
		$b = $this->f->store->batches[ $res['batch_id'] ];
		$this->assertSame( 'coupon', $b['source'] );
		$this->assertSame( 'EGP', $b['currency'] );
		$this->assertSame( '2026-01-31 00:00:00', $b['expires_at'] );
		$this->assertSame( 1, $this->cs->codes[ $id ]['used_count'] );
		$this->assertSame( 'EGP', array_values( $this->f->store->transactions )[0]['currency'] );
		$actions = array_column( $this->f->store->audit, 'action' );
		$this->assertContains( 'code_redeemed', $actions );
		$this->assertContains( 'code_created', $actions );
	}

	public function test_single_use_per_user_is_idempotent() {
		list( $id ) = $this->make( array( 'max_uses' => '0', 'rules' => array( 'usage_limit_per_user' => 1 ) ) );
		$this->svc->redeemWallet( $id, 7 );
		try {
			$this->svc->redeemWallet( $id, 7 );
			$this->fail( 'second redemption by the same user must be refused' );
		} catch ( CodeRejected $e ) {
			$this->assertSame( 'already_used', $e->reason );
		}
		$this->assertCount( 1, $this->f->store->batches );
		$this->assertSame( 1, $this->cs->codes[ $id ]['used_count'] );
		$this->svc->redeemWallet( $id, 8 ); // Another user is fine.
		$this->assertCount( 2, $this->f->store->batches );
		$this->assertArrayHasKey( 'code:' . $id . ':user:7', $this->f->store->operations );
	}

	public function test_last_use_succeeds_and_next_fails_then_used_up() {
		list( $id ) = $this->make( array( 'max_uses' => '2' ) );
		$this->svc->redeemWallet( $id, 7 );
		$this->assertSame( 'active', $this->cs->codes[ $id ]['status'] );
		$this->svc->redeemWallet( $id, 8 );
		$this->assertSame( 'used_up', $this->cs->codes[ $id ]['status'] );
		foreach ( array( 9, 7 ) as $u ) {
			try {
				$this->svc->redeemWallet( $id, $u );
				$this->fail( 'used up' );
			} catch ( CodeRejected $e ) {
				$this->assertSame( 'used_up', $e->reason );
			}
		}
		$this->assertCount( 2, $this->f->store->batches );
		$this->assertSame( 2, $this->cs->codes[ $id ]['used_count'] );
	}

	public function test_locked_user_only() {
		list( $id ) = $this->make( array( 'locked_user_id' => '7' ) );
		try {
			$this->svc->redeemWallet( $id, 8 );
			$this->fail( 'locked' );
		} catch ( CodeRejected $e ) {
			$this->assertSame( 'locked', $e->reason );
		}
		$this->assertCount( 0, $this->f->store->batches );
		$this->svc->redeemWallet( $id, 7 );
		$this->assertCount( 1, $this->f->store->batches );
	}

	public function test_expired_disabled_and_not_started_codes_are_refused() {
		list( $id ) = $this->make( array( 'valid_from' => '2026-01-05 00:00:00', 'valid_until' => '2026-01-10 00:00:00', 'max_uses' => '0' ) );
		$expect     = function ( string $reason ) use ( $id ) {
			try {
				$this->svc->redeemWallet( $id, 7 );
				$this->fail( 'should be refused: ' . $reason );
			} catch ( CodeRejected $e ) {
				$this->assertSame( $reason, $e->reason );
			}
		};
		$expect( 'not_started' );
		$this->f->now = '2026-01-07 00:00:00';
		$this->svc->redeemWallet( $id, 7 );
		$this->svc->setStatus( 1, $id, false );
		$expect( 'status' );
		$this->svc->setStatus( 1, $id, true );
		$this->f->now = '2026-01-10 00:00:00';
		$expect( 'expired' );
		$this->assertNull( $this->svc->lookupUsable( 'x', 7 ) );
	}

	public function test_non_wallet_type_cannot_be_redeemed_as_credit() {
		list( $id ) = $this->make( array( 'type' => 'gift_card_game', 'rules' => array( 'product_id' => 5 ) ) );
		$this->expectException( CodeRejected::class );
		$this->svc->redeemWallet( $id, 7 );
	}

	public function test_per_user_limit_above_one_counts_usages() {
		list( $id ) = $this->make( array( 'max_uses' => '0', 'rules' => array( 'usage_limit_per_user' => 2 ) ) );
		$this->svc->redeemWallet( $id, 7 );
		$this->svc->redeemWallet( $id, 7 );
		$this->expectException( CodeRejected::class );
		$this->svc->redeemWallet( $id, 7 );
	}

	/* ---- admin ---- */

	public function test_admin_actions_need_the_capability() {
		$this->expectException( NotAuthorized::class );
		$this->svc->create( 2, $this->spec(), 1 );
	}

	public function test_batch_size_bounds_and_unique_codes() {
		$r = $this->svc->create( 1, $this->spec(), 50 );
		$this->assertCount( 50, array_unique( $r['codes'] ) );
		$this->assertCount( 50, $this->cs->codes );
		foreach ( array( 0, 501 ) as $bad ) {
			try {
				$this->svc->create( 1, $this->spec(), $bad );
				$this->fail( 'bad size' );
			} catch ( \DrWallet\InvalidOperation $e ) {
				$this->assertTrue( true );
			}
		}
		$this->assertCount( 50, $this->cs->codes );
	}

	public function test_edit_cannot_go_below_used_count_and_value_is_fixed() {
		list( $id ) = $this->make( array( 'max_uses' => '3' ) );
		$this->svc->redeemWallet( $id, 7 );
		$this->svc->redeemWallet( $id, 8 );
		try {
			$this->svc->edit( 1, $id, null, 1 );
			$this->fail( 'below used' );
		} catch ( \DrWallet\InvalidOperation $e ) {
			$this->assertSame( 3, $this->cs->codes[ $id ]['max_uses'] );
		}
		$this->svc->edit( 1, $id, '2027-01-01 00:00:00', 2 );
		$this->assertSame( 'used_up', $this->cs->codes[ $id ]['status'] );
		$this->svc->edit( 1, $id, null, 0 );
		$this->assertSame( 'active', $this->cs->codes[ $id ]['status'] );
		$this->assertSame( '5.00000000', $this->cs->codes[ $id ]['value'] );
		$this->assertContains( 'code_edited', array_column( $this->f->store->audit, 'action' ) );
	}

	public function test_enabling_an_exhausted_code_gives_used_up() {
		list( $id ) = $this->make();
		$this->svc->redeemWallet( $id, 7 );
		$this->svc->setStatus( 1, $id, false );
		$this->assertSame( 'used_up', $this->svc->setStatus( 1, $id, true ) );
	}

	public function test_validate_spec_rules() {
		$now = '2026-01-01 00:00:00';
		$this->assertNotEmpty( CodeService::validateSpec( array( 'type' => 'nope' ), $now )['errors'] );
		$this->assertNotEmpty( CodeService::validateSpec( array( 'type' => 'wallet_credit', 'currency' => 'EUR', 'value' => '5' ), $now )['errors'] );
		$this->assertNotEmpty( CodeService::validateSpec( array( 'type' => 'wallet_credit', 'currency' => 'USD', 'value' => '0' ), $now )['errors'] );
		$this->assertNotEmpty( CodeService::validateSpec( array( 'type' => 'cart_discount', 'discount_kind' => 'percent', 'value' => '101' ), $now )['errors'] );
		$this->assertSame( array(), CodeService::validateSpec( array( 'type' => 'cart_discount', 'discount_kind' => 'percent', 'value' => '10', 'max_uses' => '0' ), $now )['errors'] );
		$this->assertNotEmpty( CodeService::validateSpec( array( 'type' => 'cart_discount', 'discount_kind' => 'fixed', 'value' => '10' ), $now )['errors'], 'fixed needs a currency' );
		$this->assertNotEmpty( CodeService::validateSpec( array( 'type' => 'gift_card_game' ), $now )['errors'], 'gift needs a product' );
		$this->assertSame( array(), CodeService::validateSpec( array( 'type' => 'gift_card_game', 'rules' => array( 'product_id' => 9 ) ), $now )['errors'] );
		$this->assertNotEmpty( CodeService::validateSpec( array( 'type' => 'wallet_credit', 'currency' => 'USD', 'value' => '1', 'valid_until' => '2025-01-01 00:00:00' ), $now )['errors'] );
		$this->assertNotEmpty( CodeService::validateSpec( array( 'type' => 'wallet_credit', 'currency' => 'USD', 'value' => '1', 'max_uses' => '-1' ), $now )['errors'] );
	}

	/* ---- discount through the service ---- */

	private function cartLines(): array {
		return array(
			array( 'key' => 'a', 'product_id' => 1, 'category_ids' => array( 10 ), 'qty' => 1, 'unit_price' => '100', 'line_total' => '100' ),
		);
	}

	public function test_discount_apply_is_idempotent_and_release_once() {
		list( $id, $plain ) = $this->make( array( 'type' => 'cart_discount', 'discount_kind' => 'percent', 'value' => '10', 'currency' => '', 'max_uses' => '1' ) );
		$code = $this->svc->find( $plain );
		$ev   = $this->svc->evaluateDiscount( $code, 7, $this->cartLines(), 'USD', new Converter( null ), 0 );
		$this->assertTrue( $ev['eligible'] );
		$this->assertSame( '10.00', $ev['amount']->toDecimalString( 2 ) );
		$this->svc->applyDiscount( $id, 7, 100, $ev['amount'], 'USD' );
		$this->svc->applyDiscount( $id, 7, 100, $ev['amount'], 'USD' ); // Replay: no second use.
		$this->assertSame( 1, $this->cs->codes[ $id ]['used_count'] );
		$this->assertSame( 'used_up', $this->cs->codes[ $id ]['status'] );
		$this->assertFalse( $this->svc->evaluateDiscount( $this->svc->getCode( $id ), 8, $this->cartLines(), 'USD', new Converter( null ), 0 )['eligible'] );

		$r = $this->svc->releaseDiscount( $id, 7, 100 );
		$this->assertTrue( $r['released'] );
		$this->svc->releaseDiscount( $id, 7, 100 );
		$this->assertSame( 0, $this->cs->codes[ $id ]['used_count'] );
		$this->assertSame( 'active', $this->cs->codes[ $id ]['status'] );
		$this->assertCount( 1, array_filter( $this->cs->usages, static function ( $u ) {
			return 'released' === $u['kind'];
		} ) );
		$this->assertFalse( $this->svc->releaseDiscount( $id, 7, 555 )['released'], 'unknown order releases nothing' );
	}

	public function test_discount_user_limit_net_of_releases() {
		list( $id ) = $this->make( array( 'type' => 'cart_discount', 'discount_kind' => 'percent', 'value' => '10', 'max_uses' => '0', 'rules' => array( 'usage_limit_per_user' => 1 ) ) );
		$this->svc->applyDiscount( $id, 7, 1, Money::from( '10' ), 'USD' );
		try {
			$this->svc->applyDiscount( $id, 7, 2, Money::from( '10' ), 'USD' );
			$this->fail( 'limit' );
		} catch ( CodeRejected $e ) {
			$this->assertSame( 'user_limit', $e->reason );
		}
		$this->svc->releaseDiscount( $id, 7, 1 );
		$this->svc->applyDiscount( $id, 7, 2, Money::from( '10' ), 'USD' );
		$this->assertSame( 1, $this->cs->codes[ $id ]['used_count'] );
	}

	public function test_evaluate_ignores_own_held_order_use_single_use_code() {
		list( $id ) = $this->make( array( 'type' => 'cart_discount', 'discount_kind' => 'percent', 'value' => '10', 'currency' => '', 'max_uses' => '1' ) );
		$this->svc->applyDiscount( $id, 7, 100, Money::from( '10' ), 'USD' ); // Order 100 holds the only use; payment declined.
		$code = $this->svc->getCode( $id );
		$this->assertFalse( $this->svc->evaluateDiscount( $code, 7, $this->cartLines(), 'USD', new Converter( null ), 0 )['eligible'] );
		$ev = $this->svc->evaluateDiscount( $code, 7, $this->cartLines(), 'USD', new Converter( null ), 0, 100 );
		$this->assertTrue( $ev['eligible'] ); // The retry reusing order 100 keeps its discount.
		$this->assertSame( 1, $this->cs->codes[ $id ]['used_count'] ); // Read-only.
	}

	public function test_evaluate_ignores_own_held_use_for_user_limit() {
		list( $id ) = $this->make( array( 'type' => 'cart_discount', 'discount_kind' => 'percent', 'value' => '10', 'max_uses' => '0', 'rules' => array( 'usage_limit_per_user' => 1 ) ) );
		$this->svc->applyDiscount( $id, 7, 100, Money::from( '10' ), 'USD' );
		$code = $this->svc->getCode( $id );
		$this->assertSame( 'user_limit', $this->svc->evaluateDiscount( $code, 7, $this->cartLines(), 'USD', new Converter( null ), 0 )['reason'] );
		$this->assertTrue( $this->svc->evaluateDiscount( $code, 7, $this->cartLines(), 'USD', new Converter( null ), 0, 100 )['eligible'] );
	}

	public function test_held_order_of_another_user_or_released_is_not_ignored() {
		list( $id ) = $this->make( array( 'type' => 'cart_discount', 'discount_kind' => 'percent', 'value' => '10', 'currency' => '', 'max_uses' => '1' ) );
		$this->svc->applyDiscount( $id, 7, 100, Money::from( '10' ), 'USD' );
		$code = $this->svc->getCode( $id );
		$this->assertFalse( $this->svc->evaluateDiscount( $code, 8, $this->cartLines(), 'USD', new Converter( null ), 0, 100 )['eligible'] );
		$this->assertFalse( $this->svc->holdsUse( $id, 7, 999 ) );
		$this->svc->releaseDiscount( $id, 7, 100 );
		$this->assertFalse( $this->svc->holdsUse( $id, 7, 100 ) );
	}

	public function test_held_exemption_never_lets_apply_exceed_the_limit_and_release_moves_the_use() {
		list( $id ) = $this->make( array( 'type' => 'cart_discount', 'discount_kind' => 'percent', 'value' => '10', 'currency' => '', 'max_uses' => '1' ) );
		$this->svc->applyDiscount( $id, 7, 100, Money::from( '10' ), 'USD' );
		try {
			$this->svc->applyDiscount( $id, 7, 101, Money::from( '10' ), 'USD' ); // New order without releasing the old one.
			$this->fail( 'used up' );
		} catch ( CodeRejected $e ) {
			$this->assertSame( 'used_up', $e->reason );
		}
		$this->svc->releaseDiscount( $id, 7, 100 );                           // The old order is cancelled first...
		$this->svc->applyDiscount( $id, 7, 101, Money::from( '10' ), 'USD' ); // ...then the new one takes the use.
		$this->assertSame( 1, $this->cs->codes[ $id ]['used_count'] );
	}

	public function test_fixed_discount_converts_to_cart_currency() {
		list( $id ) = $this->make( array( 'type' => 'cart_discount', 'discount_kind' => 'fixed', 'value' => '2', 'currency' => 'USD', 'max_uses' => '0', 'rules' => array( 'min_amount' => '1' ) ) );
		$lines = array( array( 'product_id' => 1, 'category_ids' => array(), 'qty' => 1, 'unit_price' => '500', 'line_total' => '500' ) );
		$ev    = $this->svc->evaluateDiscount( $this->svc->getCode( $id ), 7, $lines, 'EGP', new Converter( Money::from( '50' ) ), 0 );
		$this->assertSame( '100.00', $ev['amount']->toDecimalString( 2 ) );
		// min_amount 1 USD = 50 EGP: 40 EGP cart is below it.
		$small = array( array( 'product_id' => 1, 'category_ids' => array(), 'qty' => 1, 'unit_price' => '40', 'line_total' => '40' ) );
		$this->assertSame( 'below_min_amount', $this->svc->evaluateDiscount( $this->svc->getCode( $id ), 7, $small, 'EGP', new Converter( Money::from( '50' ) ), 0 )['reason'] );
		$this->assertSame( 'rate', $this->svc->evaluateDiscount( $this->svc->getCode( $id ), 7, $lines, 'EGP', new Converter( null ), 0 )['reason'] );
	}

	/* ---- gift card ---- */

	public function test_gift_code_not_consumed_until_completed_and_only_once_per_order() {
		list( $id ) = $this->make( array( 'type' => 'gift_card_game', 'max_uses' => '1', 'rules' => array( 'product_id' => 5 ) ) );
		$this->svc->recordGiftOrder( $id, 7, 900 );
		$this->assertSame( 0, $this->cs->codes[ $id ]['used_count'], 'a pending order does not consume the code' );
		$this->assertSame( 'active', $this->cs->codes[ $id ]['status'] );
		$this->svc->completeGift( $id, 7, 900 );
		$this->svc->completeGift( $id, 7, 900 ); // Same order again: no-op.
		$this->assertSame( 1, $this->cs->codes[ $id ]['used_count'] );
		$this->assertSame( 'used_up', $this->cs->codes[ $id ]['status'] );
		try {
			$this->svc->completeGift( $id, 8, 901 ); // Another pending order of a used-up code.
			$this->fail( 'used up' );
		} catch ( CodeRejected $e ) {
			$this->assertSame( 'used_up', $e->reason );
		}
		$kinds = array_column( $this->cs->usages, 'kind' );
		$this->assertSame( array( 'gift_card_order', 'gift_card_completed' ), array_values( $kinds ) );
	}

	public function test_gift_next_status_pure_rule() {
		$this->assertSame( 'processing', GiftCardFlow::nextStatus( true, 'pending' ) );
		$this->assertSame( 'pending', GiftCardFlow::nextStatus( false, 'pending' ) );
		foreach ( array( 'processing', 'completed', 'cancelled', 'on-hold', 'refunded' ) as $s ) {
			$this->assertSame( $s, GiftCardFlow::nextStatus( true, $s ) );
			$this->assertSame( $s, GiftCardFlow::nextStatus( false, $s ) );
		}
	}

	/* ---- DiscountMath ---- */

	private function lines(): array {
		return array(
			array( 'key' => 'a', 'product_id' => 1, 'category_ids' => array( 10 ), 'qty' => 2, 'unit_price' => '30', 'line_total' => '60' ),
			array( 'key' => 'b', 'product_id' => 2, 'category_ids' => array( 20 ), 'qty' => 1, 'unit_price' => '40', 'line_total' => '40' ),
			array( 'key' => 'c', 'product_id' => 3, 'category_ids' => array( 10, 30 ), 'qty' => 1, 'unit_price' => '100', 'line_total' => '100' ),
		);
	}

	private function d( array $rules, string $kind = 'percent', string $value = '10', array $ctx = array(), ?array $lines = null ): array {
		return DiscountMath::compute( null === $lines ? $this->lines() : $lines, $rules, $kind, $value, $ctx );
	}

	public function test_whole_cart_percent() {
		$r = $this->d( array() );
		$this->assertTrue( $r['eligible'] );
		$this->assertSame( '20.00', $r['amount']->toDecimalString( 2 ) );
		$this->assertSame( '200.00', $r['eligible_subtotal']->toDecimalString( 2 ) );
		$this->assertSame( array( '6.00', '4.00', '10.00' ), array_map( static function ( $m ) {
			return $m->toDecimalString( 2 );
		}, array_values( $r['lines'] ) ) );
	}

	public function test_product_target_include_categories() {
		$r = $this->d( array( 'target' => 'product', 'apply_to' => 'categories', 'mode' => 'include', 'ids' => array( 10 ) ) );
		$this->assertSame( '160.00', $r['eligible_subtotal']->toDecimalString( 2 ) );
		$this->assertSame( '16.00', $r['amount']->toDecimalString( 2 ) );
		$this->assertSame( array( 'a', 'c' ), array_keys( $r['lines'] ) );
	}

	public function test_product_target_exclude_products() {
		$r = $this->d( array( 'target' => 'product', 'apply_to' => 'products', 'mode' => 'exclude', 'ids' => array( 3 ) ) );
		$this->assertSame( '100.00', $r['eligible_subtotal']->toDecimalString( 2 ) );
		$this->assertSame( '10.00', $r['amount']->toDecimalString( 2 ) );
		$this->assertSame( array( 'a', 'b' ), array_keys( $r['lines'] ) );
	}

	public function test_cart_target_with_restriction_is_a_condition_only() {
		$yes = $this->d( array( 'target' => 'cart', 'apply_to' => 'products', 'mode' => 'include', 'ids' => array( 2 ) ) );
		$this->assertSame( '20.00', $yes['amount']->toDecimalString( 2 ) );
		$no = $this->d( array( 'target' => 'cart', 'apply_to' => 'products', 'mode' => 'include', 'ids' => array( 99 ) ) );
		$this->assertFalse( $no['eligible'] );
		$this->assertSame( 'no_eligible_items', $no['reason'] );
		$excl = $this->d( array( 'apply_to' => 'categories', 'mode' => 'exclude', 'ids' => array( 10, 20 ) ) );
		$this->assertFalse( $excl['eligible'], 'every line is excluded' );
	}

	public function test_groups() {
		$rules = array( 'target' => 'product', 'apply_to' => 'groups', 'mode' => 'include', 'ids' => array( 'vip' ), 'groups' => array( 'vip' => array( 2, 3 ), 'other' => array( 1 ) ) );
		$r     = $this->d( $rules );
		$this->assertSame( '140.00', $r['eligible_subtotal']->toDecimalString( 2 ) );
		$rules['mode'] = 'exclude';
		$this->assertSame( '60.00', $this->d( $rules )['eligible_subtotal']->toDecimalString( 2 ) );
		$this->assertSame( array( 'vip' ), CodeRules::groupsForProduct( CodeRules::normalize( $rules ), 2 ) );
	}

	public function test_min_max_amount_and_items() {
		$this->assertSame( 'below_min_amount', $this->d( array( 'min_amount' => '200.01' ) )['reason'] );
		$this->assertTrue( $this->d( array( 'min_amount' => '200' ) )['eligible'] );
		$this->assertTrue( $this->d( array( 'max_amount' => '200' ) )['eligible'] );
		$this->assertSame( 'above_max_amount', $this->d( array( 'max_amount' => '199.99' ) )['reason'] );
		$this->assertSame( 'below_min_items', $this->d( array( 'min_items' => 5 ) )['reason'] );
		$this->assertTrue( $this->d( array( 'min_items' => 4, 'max_items' => 4 ) )['eligible'] );
		$this->assertSame( 'above_max_items', $this->d( array( 'max_items' => 3 ) )['reason'] );
		// Product target measures only the eligible lines.
		$this->assertSame( 'below_min_amount', $this->d( array( 'target' => 'product', 'apply_to' => 'products', 'ids' => array( 2 ), 'min_amount' => '50' ) )['reason'] );
	}

	public function test_fixed_is_capped_at_eligible_subtotal() {
		$r = $this->d( array( 'target' => 'product', 'apply_to' => 'products', 'ids' => array( 2 ) ), 'fixed', '75' );
		$this->assertSame( '40.00', $r['amount']->toDecimalString( 2 ) );
		$this->assertSame( array( 'b' ), array_keys( $r['lines'] ) );
		$whole = $this->d( array(), 'fixed', '999' );
		$this->assertSame( '200.00', $whole['amount']->toDecimalString( 2 ) );
		$this->assertSame( '200.00', $this->d( array(), 'percent', '100' )['amount']->toDecimalString( 2 ) );
	}

	public function test_invalid_values_yield_no_discount() {
		foreach ( array( array( 'percent', '0' ), array( 'percent', '100.01' ), array( 'percent', '-5' ), array( 'fixed', '0' ), array( 'fixed', 'abc' ), array( 'weird', '5' ) ) as $c ) {
			$r = $this->d( array(), $c[0], $c[1] );
			$this->assertFalse( $r['eligible'], implode( ' ', $c ) );
			$this->assertTrue( $r['amount']->equals( Money::zero() ) );
		}
		$this->assertFalse( DiscountMath::compute( array(), array(), 'percent', '10' )['eligible'] );
	}

	public function test_rounding_half_up_and_breakdown_sums_to_total() {
		$lines = array(
			array( 'key' => 1, 'product_id' => 1, 'category_ids' => array(), 'qty' => 1, 'unit_price' => '33.33', 'line_total' => '33.33' ),
			array( 'key' => 2, 'product_id' => 2, 'category_ids' => array(), 'qty' => 1, 'unit_price' => '33.33', 'line_total' => '33.33' ),
			array( 'key' => 3, 'product_id' => 3, 'category_ids' => array(), 'qty' => 1, 'unit_price' => '33.34', 'line_total' => '33.34' ),
		);
		$r   = $this->d( array(), 'percent', '12.5', array(), $lines ); // 100.00 * 12.5% = 12.50
		$this->assertSame( '12.50', $r['amount']->toDecimalString( 2 ) );
		$sum = Money::zero();
		foreach ( $r['lines'] as $m ) {
			$sum = $sum->add( $m );
		}
		$this->assertTrue( $sum->equals( $r['amount'] ) );
		$odd = $this->d( array(), 'percent', '33.333', array(), $lines ); // 33.333 -> 33.33 (half-up on 33.333).
		$this->assertSame( '33.33', $odd['amount']->toDecimalString( 2 ) );
	}

	public function test_half_cent_rounds_up() {
		$r = $this->d( array(), 'percent', '10', array(), array( array( 'product_id' => 1, 'category_ids' => array(), 'qty' => 1, 'unit_price' => '0.15', 'line_total' => '0.15' ) ) );
		$this->assertSame( '0.02', $r['amount']->toDecimalString( 2 ) ); // 0.015 -> 0.02
	}

	public function test_order_rules_nth_and_ordinals() {
		$nth = array( 'order_rule' => 'nth_order', 'nth' => 2 );
		$this->assertFalse( $this->d( $nth, 'percent', '10', array( 'completed_orders' => 0 ) )['eligible'] );
		$this->assertTrue( $this->d( $nth, 'percent', '10', array( 'completed_orders' => 1 ) )['eligible'] );
		$this->assertFalse( $this->d( $nth, 'percent', '10', array( 'completed_orders' => 2 ) )['eligible'] );
		$this->assertSame( 'order_unknown', $this->d( $nth )['reason'], 'unknown order count fails closed' );
		$spec = array( 'order_rule' => 'specific_orders', 'ordinals' => array( 1, 3 ) );
		$this->assertTrue( $this->d( $spec, 'percent', '10', array( 'completed_orders' => 0 ) )['eligible'] );
		$this->assertFalse( $this->d( $spec, 'percent', '10', array( 'completed_orders' => 1 ) )['eligible'] );
		$this->assertTrue( $this->d( $spec, 'percent', '10', array( 'completed_orders' => 2 ) )['eligible'] );
	}

	public function test_rules_normalisation_defaults_and_junk() {
		$r = CodeRules::normalize( '{"target":"evil","apply_to":"x","mode":"y","order_rule":"z","min_amount":"-3","ids":["5","a",0,5]}' );
		$this->assertSame( 'cart', $r['target'] );
		$this->assertSame( 'all', $r['apply_to'] );
		$this->assertSame( 'include', $r['mode'] );
		$this->assertSame( 'any', $r['order_rule'] );
		$this->assertSame( '0', $r['min_amount'] );
		$this->assertSame( array( 5 ), $r['ids'] );
		$this->assertSame( 0, CodeRules::normalize( 'not json' )['usage_limit_per_user'] );
		$this->assertNotEmpty( CodeRules::validate( 'cart_discount', CodeRules::normalize( array( 'apply_to' => 'categories' ) ) ) );
		$this->assertNotEmpty( CodeRules::validate( 'cart_discount', CodeRules::normalize( array( 'min_amount' => '9', 'max_amount' => '5' ) ) ) );
	}

	public function test_admin_input_parsers() {
		$this->assertSame( array( 'vip' => array( 1, 2, 3 ), 'b' => array( 9 ) ), CodeRules::parseGroups( "vip: 1, 2;3\n: 5\nnocolon 4\nb:9, x\nempty: x" ) );
		$this->assertSame( array( 'a', 'b', '3' ), CodeRules::parseList( ' a, b  a;3 ' ) );
	}

	public function test_settings_validator_accepts_and_rejects_attempt_limit() {
		$lookup = static function () {
			return null;
		};
		$ok = \DrWallet\SettingsValidator::validate( array( 'code_attempts_max' => '25' ), $lookup );
		$this->assertSame( 25, $ok['values']['dr_wallet_code_attempts_max'] );
		foreach ( array( '0', 'x', '1001', '-3' ) as $bad ) {
			$r = \DrWallet\SettingsValidator::validate( array( 'code_attempts_max' => $bad ), $lookup );
			$this->assertArrayHasKey( 'code_attempts_max', $r['errors'], $bad );
		}
		$this->assertSame( 10, \DrWallet\SettingsValidator::validate( array(), $lookup )['values']['dr_wallet_code_attempts_max'] );
	}

	public function test_ledger_atomic_op_requires_open_transaction_helpers() {
		try {
			$this->f->ledger->creditWithin( 7, 'USD', '1', 'coupon' );
			$this->fail( 'creditWithin outside a transaction must be refused' );
		} catch ( \LogicException $e ) {
			$this->assertCount( 0, $this->f->store->batches );
		}
		$this->expectException( \LogicException::class );
		$this->f->ledger->auditWithin( 1, 'x', null, array() );
	}

	public function test_credit_within_refuses_a_user_not_locked_by_the_transaction() {
		try {
			$this->f->ledger->atomicOp(
				'k:unlocked',
				'code_redeem',
				array( 7 ),
				function () {
					return $this->f->ledger->creditWithin( 8, 'USD', '1', 'coupon' );
				}
			);
			$this->fail( 'creditWithin for an unlocked user must be refused' );
		} catch ( \LogicException $e ) {
			$this->assertStringContainsString( 'not locked', $e->getMessage() );
			$this->assertCount( 0, $this->f->store->batches );
		}
	}

	public function test_gift_completion_respects_uses_per_customer() {
		list( $id ) = $this->make( array( 'type' => 'gift_card_game', 'max_uses' => '0', 'rules' => array( 'product_id' => 5, 'usage_limit_per_user' => 1 ) ) );
		$this->svc->completeGift( $id, 7, 900 );
		try {
			$this->svc->completeGift( $id, 7, 901 );
			$this->fail( 'second gift order of the same customer must be refused' );
		} catch ( CodeRejected $e ) {
			$this->assertSame( 'user_limit', $e->reason );
		}
		$this->svc->completeGift( $id, 8, 902 );
		$this->assertSame( 2, $this->cs->codes[ $id ]['used_count'] );
	}

	public function test_atomic_op_migrates_legacy_balance_first() {
		$this->f->store->meta[7] = '12.5';
		list( $id ) = $this->make();
		$this->svc->redeemWallet( $id, 7 );
		$sources = array_column( $this->f->store->batches, 'source' );
		$this->assertSame( array( 'legacy_migration', 'coupon' ), array_values( $sources ) );
		$this->assertArrayHasKey( 'migration:user:7', $this->f->store->operations );
	}
}
