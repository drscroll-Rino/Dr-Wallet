<?php
namespace DrWallet\Tests;

use DrWallet\InvalidOperation;
use DrWallet\Codes\CodeService;
use DrWallet\Tests\Support\Factory;
use DrWallet\Tests\Support\MemoryCodeStore;
use PHPUnit\Framework\TestCase;

class ValueEditTest extends TestCase {

	const SECRET = 'SECRET-SECRET-SECRET-SECRET-SECRET-32';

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

	private function make( string $type, string $value, string $kind = '' ): int {
		$in = array( 'type' => $type, 'currency' => 'USD', 'value' => $value, 'max_uses' => '1', 'rules' => array() );
		if ( '' !== $kind ) {
			$in['discount_kind'] = $kind;
		}
		$v = CodeService::validateSpec( $in, $this->f->now );
		$this->assertSame( array(), $v['errors'] );
		return $this->svc->create( 1, $v['spec'], 1 )['ids'][0];
	}

	public function test_value_rules_match_creation() {
		$this->assertNull( CodeService::valueError( 'wallet_credit', '', '5' ) );
		$this->assertNull( CodeService::valueError( 'cart_discount', 'percent', '100' ) );
		$this->assertSame( 'A percentage cannot exceed 100.', CodeService::valueError( 'cart_discount', 'percent', '100.01' ) );
		$this->assertSame( 'Enter a value greater than 0 (up to 8 decimals).', CodeService::valueError( 'wallet_credit', '', '0' ) );
		$this->assertSame( 'Enter a value greater than 0 (up to 8 decimals).', CodeService::valueError( 'wallet_credit', '', 'abc' ) );
		$this->assertSame( 'The value is too large.', CodeService::valueError( 'wallet_credit', '', '100000000' ) );
		$this->assertNotNull( CodeService::valueError( 'gift_card_game', '', '1' ) );
	}

	public function test_unused_code_takes_the_new_value_and_redeems_with_it() {
		$id = $this->make( 'wallet_credit', '5' );
		$this->svc->editValue( 1, $id, '12.5' );
		$res = $this->svc->redeemWallet( $id, 7 );
		$this->assertSame( '12.50000000', (string) $res['amount'] );
		$this->assertSame( 'USD', $res['currency'] );
	}

	public function test_used_code_keeps_its_value() {
		$id = $this->make( 'wallet_credit', '5' );
		$this->svc->redeemWallet( $id, 7 );
		$this->expectException( InvalidOperation::class );
		$this->svc->editValue( 1, $id, '9' );
	}

	public function test_bad_percent_is_refused_and_value_unchanged() {
		$id = $this->make( 'cart_discount', '10', 'percent' );
		try {
			$this->svc->editValue( 1, $id, '150' );
			$this->fail( 'expected refusal' );
		} catch ( InvalidOperation $e ) {
			$this->assertSame( 'A percentage cannot exceed 100.', $e->getMessage() );
		}
		$this->assertSame( '10.00000000', (string) $this->cs->codes[ $id ]['value'] );
	}

	public function test_only_admin_can_edit_value() {
		$id = $this->make( 'wallet_credit', '5' );
		$this->expectException( \DrWallet\NotAuthorized::class );
		$this->svc->editValue( 2, $id, '9' );
	}

	public function test_name_is_cleaned_and_stored_on_create_and_rename() {
		$this->assertNull( CodeService::cleanName( array( 'name' => "   \n " ) ) );
		$this->assertSame( 'Ramadan offer test', CodeService::cleanName( array( 'name' => "  Ramadan \t offer  test " ) ) );
		$this->assertSame( 100, mb_strlen( CodeService::cleanName( array( 'name' => str_repeat( 'a', 150 ) ) ) ) );

		$in  = array( 'type' => 'wallet_credit', 'currency' => 'USD', 'value' => '5', 'max_uses' => '1', 'rules' => array(), 'name' => 'Gift for Sara' );
		$v   = CodeService::validateSpec( $in, $this->f->now );
		$id  = $this->svc->create( 1, $v['spec'], 1 )['ids'][0];
		$this->assertSame( 'Gift for Sara', $this->cs->codes[ $id ]['name'] );

		$this->svc->rename( 1, $id, 'Renamed' );
		$this->assertSame( 'Renamed', $this->cs->codes[ $id ]['name'] );
		$this->svc->rename( 1, $id, '' );
		$this->assertNull( $this->cs->codes[ $id ]['name'] );
	}

	/** The production store must write every column the service edits (value was once missing: edits were lost). */
	public function test_production_store_whitelist_allows_value_and_name() {
		foreach ( array( 'status', 'valid_until', 'max_uses', 'used_count', 'value', 'name' ) as $column ) {
			$this->assertContains( $column, \DrWallet\Codes\WpdbCodeStore::MUTABLE );
		}
	}

	public function test_production_store_passes_value_and_name_to_the_database() {
		require_once __DIR__ . '/Support/wpdb.php';
		$previous        = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		$GLOBALS['wpdb'] = new \wpdb();
		try {
			$store = new \DrWallet\Codes\WpdbCodeStore();
			$store->updateCode( 7, array( 'value' => '12.50000000' ) );
			$store->updateCode( 7, array( 'name' => 'Renamed', 'code_hash' => 'x', 'type' => 'wallet_credit' ) );
			$store->updateCode( 7, array( 'code_hash' => 'x' ) ); // Nothing allowed: no query at all.
			$this->assertCount( 2, $GLOBALS['wpdb']->updates );
			$this->assertSame( array( 'value' => '12.50000000' ), $GLOBALS['wpdb']->updates[0]['data'] );
			$this->assertSame( array( 'name' => 'Renamed' ), $GLOBALS['wpdb']->updates[1]['data'] );
			$this->assertSame( array( 'id' => 7 ), $GLOBALS['wpdb']->updates[0]['where'] );
			$this->assertSame( 'wp_dr_wallet_codes', $GLOBALS['wpdb']->updates[0]['table'] );
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}
	}

	/* ---- one admin save: all or nothing ---- */

	public function test_update_writes_name_value_expiry_and_max_uses_together() {
		$id      = $this->make( 'wallet_credit', '5' );
		$changed = $this->svc->update( 1, $id, array( 'name' => 'Promo', 'value' => '7.5', 'valid_until' => '2027-01-01 00:00:00', 'max_uses' => 3 ) );
		$this->assertSame( array( 'value', 'name', 'valid_until', 'max_uses' ), $changed );
		$row = $this->cs->codes[ $id ];
		$this->assertSame( 'Promo', $row['name'] );
		$this->assertSame( '7.50000000', (string) $row['value'] );
		$this->assertSame( '2027-01-01 00:00:00', $row['valid_until'] );
		$this->assertSame( 3, $row['max_uses'] );
	}

	public function test_update_with_a_bad_value_changes_nothing_not_even_the_name() {
		$id     = $this->make( 'cart_discount', '10', 'percent' );
		$before = $this->cs->codes[ $id ];
		$audits = count( $this->f->store->audit );
		try {
			$this->svc->update( 1, $id, array( 'name' => 'New name', 'value' => '150', 'valid_until' => null, 'max_uses' => 9 ) );
			$this->fail( 'expected refusal' );
		} catch ( InvalidOperation $e ) {
			$this->assertSame( 'A percentage cannot exceed 100.', $e->getMessage() );
		}
		$this->assertSame( $before, $this->cs->codes[ $id ] );
		$this->assertCount( $audits, $this->f->store->audit );
	}

	public function test_update_with_bad_max_uses_changes_nothing_not_even_the_value() {
		$in = array( 'type' => 'wallet_credit', 'currency' => 'USD', 'value' => '5', 'max_uses' => '3', 'rules' => array() );
		$id = $this->svc->create( 1, CodeService::validateSpec( $in, $this->f->now )['spec'], 1 )['ids'][0];
		$this->svc->redeemWallet( $id, 7 );
		$this->svc->redeemWallet( $id, 8 );
		$before = $this->cs->codes[ $id ];
		try {
			$this->svc->update( 1, $id, array( 'name' => 'X', 'valid_until' => null, 'max_uses' => 1 ) );
			$this->fail( 'expected refusal' );
		} catch ( InvalidOperation $e ) {
			$this->assertSame( 'Max uses cannot be below the number of uses already made.', $e->getMessage() );
		}
		$this->assertSame( $before, $this->cs->codes[ $id ] );
	}

	public function test_unchanged_value_is_not_an_edit_so_a_used_code_can_still_be_renamed() {
		$id = $this->make( 'wallet_credit', '5' );
		$this->svc->redeemWallet( $id, 7 );
		// The form posts the value back as it was shown ("5.00000000" or "5"): not a change, so no "used" refusal.
		$changed = $this->svc->update( 1, $id, array( 'name' => 'After use', 'value' => '5', 'valid_until' => null, 'max_uses' => 1 ) );
		$this->assertSame( array( 'name' ), $changed );
		$this->assertSame( 'After use', $this->cs->codes[ $id ]['name'] );
		$this->assertSame( 'used_up', $this->cs->codes[ $id ]['status'] );
		$actions = array_column( $this->f->store->audit, 'action' );
		$this->assertNotContains( 'code_value_edited', $actions );

		$this->expectException( InvalidOperation::class );
		$this->expectExceptionMessage( 'The code has been used, so its value cannot change.' );
		$this->svc->update( 1, $id, array( 'value' => '9', 'valid_until' => null, 'max_uses' => 1 ) );
	}

	public function test_update_needs_the_capability_and_a_real_code() {
		$id = $this->make( 'wallet_credit', '5' );
		try {
			$this->svc->update( 1, 9999, array( 'valid_until' => null, 'max_uses' => 1 ) );
			$this->fail( 'expected refusal' );
		} catch ( InvalidOperation $e ) {
			$this->assertSame( 'Unknown code.', $e->getMessage() );
		}
		$this->expectException( \DrWallet\NotAuthorized::class );
		$this->svc->update( 2, $id, array( 'valid_until' => null, 'max_uses' => 1 ) );
	}

	/** The admin screen caught a class that did not exist in its namespace, so every refusal showed the wrong text. */
	public function test_admin_screen_imports_the_exception_it_catches() {
		$src = (string) file_get_contents( dirname( __DIR__ ) . '/includes/Admin/CodesAdmin.php' );
		$this->assertStringContainsString( 'use DrWallet\InvalidOperation;', $src );
		$this->assertStringContainsString( '$this->svc->update( get_current_user_id(), $id, $changes )', $src );
	}

	/* ---- usage summary: net, active redemptions only ---- */

	private function usage( string $kind, int $user, ?int $order, ?string $amount, ?string $currency ): array {
		return array( 'kind' => $kind, 'user_id' => $user, 'order_id' => $order, 'amount' => $amount, 'currency' => $currency );
	}

	public function test_summary_counts_a_gift_redemption_once() {
		$s = CodeService::usageSummary(
			array(
				$this->usage( 'gift_card_order', 7, 50, null, null ),
				$this->usage( 'gift_card_completed', 7, 50, null, null ),
			)
		);
		$this->assertSame( 1, $s['uses'] );
		$this->assertSame( 1, $s['customers'] );
		$this->assertSame( array(), $s['totals'] );
		// An order that was created but never completed is not a use.
		$open = CodeService::usageSummary( array( $this->usage( 'gift_card_order', 7, 51, null, null ) ) );
		$this->assertSame( 0, $open['uses'] );
		$this->assertSame( 0, $open['customers'] );
	}

	public function test_summary_drops_released_discounts_and_their_amounts() {
		$s = CodeService::usageSummary(
			array(
				$this->usage( 'applied_discount', 7, 60, '10.00000000', 'USD' ),
				$this->usage( 'released', 7, 60, '10.00000000', 'USD' ),
				$this->usage( 'applied_discount', 8, 61, '4.50000000', 'USD' ),
				$this->usage( 'applied_discount', 8, 62, '100.00000000', 'EGP' ),
			)
		);
		$this->assertSame( 2, $s['uses'] );
		$this->assertSame( 1, $s['customers'], 'the customer whose only use was released is not counted' );
		$this->assertSame( '4.50', $s['totals']['USD']->toDecimalString( 2 ) );
		$this->assertSame( '100.00', $s['totals']['EGP']->toDecimalString( 2 ) );
	}

	public function test_summary_of_real_usage_rows_matches_the_code_counter() {
		$in = array( 'type' => 'wallet_credit', 'currency' => 'USD', 'value' => '5', 'max_uses' => '3', 'rules' => array() );
		$id = $this->svc->create( 1, CodeService::validateSpec( $in, $this->f->now )['spec'], 1 )['ids'][0];
		$this->svc->redeemWallet( $id, 7 );
		$this->svc->redeemWallet( $id, 8 );
		$s = CodeService::usageSummary( $this->svc->usages( $id ) );
		$this->assertSame( $this->cs->codes[ $id ]['used_count'], $s['uses'] );
		$this->assertSame( 2, $s['customers'] );
		$this->assertSame( '10.00', $s['totals']['USD']->toDecimalString( 2 ) );
	}
}
