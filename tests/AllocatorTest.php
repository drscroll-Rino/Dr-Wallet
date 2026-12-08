<?php
namespace DrWallet\Tests;

use DrWallet\Allocation;
use DrWallet\Allocator;
use DrWallet\Converter;
use DrWallet\LineItems;
use DrWallet\Money;
use PHPUnit\Framework\TestCase;

class AllocatorTest extends TestCase {

	private function batch( int $id, string $cur, string $rem, ?string $exp = null, $scope = null ): array {
		return array(
			'id'         => $id,
			'currency'   => $cur,
			'remaining'  => $rem,
			'expires_at' => $exp,
			'scope'      => $scope,
			'status'     => 'active',
		);
	}

	private function m( string $v ): Money {
		return Money::fromDecimalString( $v );
	}

	private function alloc( array $batches, string $cur, string $total, ?LineItems $items = null, ?Converter $conv = null ): Allocation {
		$items = $items ? $items : new LineItems( array(), $this->m( $total ) );
		$conv  = $conv ? $conv : new Converter( $this->m( '50' ) );
		return ( new Allocator( $conv ) )->allocate( $batches, $cur, $this->m( $total ), $items, '2026-01-01 00:00:00' );
	}

	private function ids( Allocation $a ): array {
		return array_map(
			static function ( $l ) {
				return $l['batch_id'];
			},
			$a->lines()
		);
	}

	public function test_expiring_first_soonest_first_open_last_ties_by_id() {
		$sorted = Allocator::sort(
			array(
				$this->batch( 1, 'USD', '5' ),
				$this->batch( 2, 'USD', '5', '2026-03-01 00:00:00' ),
				$this->batch( 3, 'USD', '5', '2026-02-01 00:00:00' ),
				$this->batch( 4, 'USD', '5', '2026-02-01 00:00:00' ),
				$this->batch( 0 + 5, 'USD', '5' ),
			)
		);
		$this->assertSame( array( 3, 4, 2, 1, 5 ), array_column( $sorted, 'id' ) );
	}

	public function test_consumes_in_order_and_partial_coverage() {
		$batches = array(
			$this->batch( 1, 'USD', '10' ),
			$this->batch( 2, 'USD', '4', '2026-02-01 00:00:00' ),
		);
		$a = $this->alloc( $batches, 'USD', '9' );
		$this->assertSame( array( 2, 1 ), $this->ids( $a ) );
		$this->assertSame( '4.00', $a->lines()[0]['batch_amount']->toDecimalString( 2 ) );
		$this->assertSame( '5.00', $a->lines()[1]['batch_amount']->toDecimalString( 2 ) );
		$this->assertSame( '9.00', $a->total()->toDecimalString( 2 ) );

		// Order bigger than balance: covers only what exists.
		$b = $this->alloc( $batches, 'USD', '20' );
		$this->assertSame( '14.00', $b->total()->toDecimalString( 2 ) );
	}

	public function test_never_over_allocates_or_goes_negative() {
		$batches = array( $this->batch( 1, 'USD', '3.33' ), $this->batch( 2, 'USD', '0.01' ) );
		$a       = $this->alloc( $batches, 'USD', '100' );
		foreach ( $a->lines() as $l ) {
			$this->assertTrue( $l['batch_amount']->isPositive() );
		}
		$this->assertSame( '3.34', $a->total()->toDecimalString( 2 ) );
		// Zero / non-active / expired batches are skipped.
		$z = $this->alloc(
			array(
				$this->batch( 1, 'USD', '0' ),
				array_merge( $this->batch( 2, 'USD', '5' ), array( 'status' => 'expired' ) ),
				$this->batch( 3, 'USD', '5', '2026-01-01 00:00:00' ),
			),
			'USD',
			'5'
		);
		$this->assertTrue( $z->isEmpty() );
	}

	public function test_deterministic() {
		$batches = array(
			$this->batch( 3, 'USD', '2', '2026-02-01 00:00:00' ),
			$this->batch( 1, 'USD', '2' ),
			$this->batch( 2, 'EGP', '300', '2026-02-01 00:00:00' ),
		);
		$first = $this->alloc( $batches, 'USD', '5' )->toArray();
		$this->assertSame( $first, $this->alloc( array_reverse( $batches ), 'USD', '5' )->toArray() );
		$this->assertSame( $first, $this->alloc( $batches, 'USD', '5' )->toArray() );
	}

	public function test_scope_limits_to_eligible_items() {
		$items = new LineItems(
			array(
				array( 'product_id' => 10, 'category_ids' => array( 7 ), 'amount' => '30' ),
				array( 'product_id' => 11, 'category_ids' => array( 8 ), 'amount' => '70' ),
			),
			$this->m( '5' ) // shipping.
		);
		$batches = array(
			$this->batch( 1, 'USD', '100', '2026-02-01 00:00:00', array( 'products' => array( 10 ), 'categories' => array() ) ),
			$this->batch( 2, 'USD', '100', null, null ),
		);
		$a = $this->alloc( $batches, 'USD', '105', $items );
		$this->assertSame( array( 1, 2 ), $this->ids( $a ) );
		$this->assertSame( '30.00', $a->lines()[0]['batch_amount']->toDecimalString( 2 ) ); // capped at eligible item.
		$this->assertSame( '75.00', $a->lines()[1]['batch_amount']->toDecimalString( 2 ) ); // open batch pays the rest + shipping.
		$this->assertSame( '105.00', $a->total()->toDecimalString( 2 ) );
	}

	public function test_scope_by_category_and_scoped_batch_cannot_pay_shipping() {
		// LineItems is stateful (it tracks what was covered), so build a fresh one per allocation.
		$items = function () {
			return new LineItems(
				array( array( 'product_id' => 11, 'variation_id' => 99, 'category_ids' => array( 8 ), 'amount' => '70' ) ),
				$this->m( '5' )
			);
		};
		$a = $this->alloc( array( $this->batch( 1, 'USD', '500', null, array( 'products' => array(), 'categories' => array( 8 ) ) ) ), 'USD', '75', $items() );
		$this->assertSame( '70.00', $a->total()->toDecimalString( 2 ) );

		$none = $this->alloc( array( $this->batch( 1, 'USD', '500', null, array( 'products' => array( 1 ), 'categories' => array( 2 ) ) ) ), 'USD', '75', $items() );
		$this->assertTrue( $none->isEmpty() );

		// Variation id match; and an empty scope matches nothing.
		$var = $this->alloc( array( $this->batch( 1, 'USD', '500', null, array( 'products' => array( 99 ), 'categories' => array() ) ) ), 'USD', '75', $items() );
		$this->assertSame( '70.00', $var->total()->toDecimalString( 2 ) );
		$empty = $this->alloc( array( $this->batch( 1, 'USD', '500', null, array( 'products' => array(), 'categories' => array() ) ) ), 'USD', '75', $items() );
		$this->assertTrue( $empty->isEmpty() );
	}

	public function test_two_scoped_batches_cannot_pay_the_same_item_twice() {
		$items = new LineItems( array( array( 'product_id' => 10, 'category_ids' => array(), 'amount' => '30' ) ), Money::zero() );
		$scope = array( 'products' => array( 10 ), 'categories' => array() );
		$a     = $this->alloc(
			array( $this->batch( 1, 'USD', '20', null, $scope ), $this->batch( 2, 'USD', '20', null, $scope ) ),
			'USD',
			'30',
			$items
		);
		$this->assertSame( '30.00', $a->total()->toDecimalString( 2 ) );
		$this->assertSame( '10.00', $a->lines()[1]['batch_amount']->toDecimalString( 2 ) );
	}

	public function test_cross_currency_egp_batch_pays_usd_order() {
		// Rate 50: EGP batch 100 covers 2.00 USD.
		$a = $this->alloc( array( $this->batch( 1, 'EGP', '100' ) ), 'USD', '10' );
		$this->assertSame( 'EGP', $a->lines()[0]['currency'] );
		$this->assertSame( '100.00', $a->lines()[0]['batch_amount']->toDecimalString( 2 ) );
		$this->assertSame( '2.00', $a->lines()[0]['order_amount']->toDecimalString( 2 ) );
		$this->assertSame( '2.00', $a->total()->toDecimalString( 2 ) );
	}

	public function test_cross_currency_usd_batch_pays_egp_order_and_debits_converted_amount() {
		// Order 125 EGP at rate 50 = 2.50 USD from the USD batch.
		$a = $this->alloc( array( $this->batch( 1, 'USD', '10' ) ), 'EGP', '125' );
		$this->assertSame( '2.50', $a->lines()[0]['batch_amount']->toDecimalString( 2 ) );
		$this->assertSame( '125.00', $a->total()->toDecimalString( 2 ) );
		// Small USD batch cannot cover all: 1.00 USD -> 50 EGP.
		$b = $this->alloc( array( $this->batch( 1, 'USD', '1' ) ), 'EGP', '125' );
		$this->assertSame( '1.00', $b->lines()[0]['batch_amount']->toDecimalString( 2 ) );
		$this->assertSame( '50.00', $b->total()->toDecimalString( 2 ) );
	}

	public function test_cross_currency_batch_covers_the_whole_order_when_it_can() {
		// 89.74 EGP at 50 = 1.7948 USD: 1.79 USD would cover only 89.50, so one more cent is taken and the need is met.
		$a = $this->alloc( array( $this->batch( 1, 'USD', '10' ) ), 'EGP', '89.74' );
		$this->assertSame( '1.80', $a->lines()[0]['batch_amount']->toDecimalString( 2 ) );
		$this->assertSame( '89.74', $a->total()->toDecimalString( 2 ) );
		// Brute force: every total up to 20.00 at four rates is covered in full by a large enough batch, never more.
		foreach ( array( '50', '48.37', '0.27', '3.75' ) as $rate ) {
			for ( $c = 1; $c <= 2000; $c += 7 ) {
				$total = number_format( $c / 100, 2, '.', '' );
				$b     = $this->alloc( array( $this->batch( 1, 'USD', '100000' ) ), 'EGP', $total, null, new Converter( $this->m( $rate ) ) );
				$this->assertSame( $total, $b->total()->toDecimalString( 2 ), "rate $rate total $total" );
			}
		}
	}

	public function test_cross_currency_rounding_never_over_covers_order() {
		// Rate 3: order 1.00 USD needs 3.00 EGP; batch 2.00 EGP is worth 0.6666 USD -> coverage truncated to 0.66
		// (rounding up to 0.67 would cover more than the batch is worth).
		$conv = new Converter( $this->m( '3' ) );
		$a    = $this->alloc( array( $this->batch( 1, 'EGP', '2' ) ), 'USD', '1', null, $conv );
		$this->assertSame( '2.00', $a->lines()[0]['batch_amount']->toDecimalString( 2 ) );
		$this->assertSame( '0.66', $a->total()->toDecimalString( 2 ) );
		// Sub-cent legacy remainder (0.0001 USD) can never cover a cent of an EGP order.
		$c = $this->alloc( array( $this->batch( 1, 'USD', '0.0001' ) ), 'EGP', '10', null, new Converter( $this->m( '50' ) ) );
		$this->assertTrue( $c->isEmpty() );
		// Same currency: coverage and debit are whole cents (cart fee == debit).
		$d = $this->alloc( array( $this->batch( 1, 'USD', '1.23456789' ) ), 'USD', '10', null, $conv );
		$this->assertSame( '1.23000000', $d->lines()[0]['batch_amount']->toDecimalString() );
		$this->assertSame( '1.23000000', $d->total()->toDecimalString() );
		// Odd cent: order 0.01 USD at rate 3 needs 0.03 EGP; coverage must not exceed 0.01.
		$b = $this->alloc( array( $this->batch( 1, 'EGP', '5' ) ), 'USD', '0.01', null, $conv );
		$this->assertTrue( $b->total()->compare( $this->m( '0.01' ) ) <= 0 );
		foreach ( $b->lines() as $l ) {
			$this->assertTrue( $l['batch_amount']->compare( $this->m( '5' ) ) <= 0 );
		}
	}

	public function test_cross_currency_batches_are_skipped_without_a_rate() {
		$a = $this->alloc( array( $this->batch( 1, 'EGP', '100' ), $this->batch( 2, 'USD', '3' ) ), 'USD', '10', null, new Converter( null ) );
		$this->assertSame( array( 2 ), $this->ids( $a ) );
	}

	public function test_allocation_array_roundtrip() {
		$a = $this->alloc( array( $this->batch( 1, 'EGP', '100' ) ), 'USD', '10' );
		$b = Allocation::fromArray( json_decode( json_encode( $a->toArray() ), true ) );
		$this->assertSame( $a->toArray(), $b->toArray() );
	}
}
