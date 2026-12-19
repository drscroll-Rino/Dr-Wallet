<?php
/**
 * Connector: type codes, input checks, views and the event queue (pure parts).
 *
 * @package DrWallet
 */

namespace DrWallet\Tests;

use DrWallet\Connector\Events;
use DrWallet\Connector\Input;
use DrWallet\Connector\TxType;
use DrWallet\Connector\Views;
use PHPUnit\Framework\TestCase;

final class ConnectorPureTest extends TestCase {

	protected function tearDown(): void {
		Events::reset();
	}

	public function test_types_from_our_modes() {
		$this->assertSame( 'topup', TxType::of( 'credit', 'wallet_topup' ) );
		$this->assertSame( 'purchase', TxType::of( 'debit', 'wallet_payment' ) );
		$this->assertSame( 'refund', TxType::of( 'credit', 'wallet_refund' ) );
		$this->assertSame( 'cashback', TxType::of( 'credit', 'wallet_cashback' ) );
		$this->assertSame( 'cashback_cancel', TxType::of( 'debit', 'wallet_cashback_cancel' ) );
		$this->assertSame( 'transfer_in', TxType::of( 'credit', 'wallet_transfer' ) );
		$this->assertSame( 'transfer_out', TxType::of( 'debit', 'wallet_transfer' ) );
		$this->assertSame( 'withdrawal_hold', TxType::of( 'debit', 'wallet_withdrawal' ) );
		$this->assertSame( 'withdrawal_refund', TxType::of( 'credit', 'wallet_withdrawal' ) );
		$this->assertSame( 'expiry', TxType::of( 'debit', 'wallet_expired' ) );
		$this->assertSame( 'admin_credit', TxType::of( 'credit', 'wallet_admin_credit' ) );
		$this->assertSame( 'admin_debit', TxType::of( 'debit', 'wallet_admin_debit' ) );
		$this->assertSame( 'code_credit', TxType::of( 'credit', 'wallet_coupon' ) );
		$this->assertSame( 'signup', TxType::of( 'credit', 'wallet_signup' ) );
		$this->assertSame( 'other_credit', TxType::of( 'credit', null ) );
		$this->assertSame( 'other_debit', TxType::of( 'debit', 'mystery' ) );
		foreach ( array( 'wallet_topup', 'wallet_payment', 'wallet_withdrawal', 'x' ) as $m ) {
			foreach ( array( 'credit', 'debit' ) as $d ) {
				$this->assertContains( TxType::of( $d, $m ), TxType::CODES );
			}
		}
	}

	public function test_types_from_both_table_layouts() {
		// Old wallet layout: type = direction, category = kind, numeric mode.
		$this->assertSame( 'purchase', TxType::ofRow( array( 'type' => 'debit', 'category' => 'partial_payment', 'mode' => '0' ) ) );
		$this->assertSame( 'topup', TxType::ofRow( array( 'type' => 'credit', 'category' => 'topup', 'mode' => 0 ) ) );
		$this->assertSame( 'other_credit', TxType::ofRow( array( 'type' => 'credit', 'category' => 'other', 'mode' => 0 ) ) );
		// Our rows in that table (kind written by LegacyTx) and in a table without `type`.
		$this->assertSame( 'cashback', TxType::ofRow( array( 'type' => 'credit', 'category' => 'cashback', 'mode' => '0' ) ) );
		$this->assertSame( 'withdrawal_hold', TxType::ofRow( array( 'category' => 'debit', 'mode' => 'wallet_withdrawal' ) ) );
	}

	public function test_actor() {
		$this->assertSame( 'social:12 Mohamed Kassem', Input::actor( array( 'platform' => 'Social', 'id' => 12, 'name' => " Mohamed\nKassem " ) ) );
		$this->assertSame( 'social:abc-1', Input::actor( array( 'platform' => 'social', 'id' => 'abc-1' ) ) );
		$this->assertNull( Input::actor( array( 'platform' => 'so cial', 'id' => 1 ) ) );
		$this->assertNull( Input::actor( array( 'platform' => 'social', 'id' => '' ) ) );
		$this->assertNull( Input::actor( 'social:1' ) );
		$this->assertSame( 100, mb_strlen( substr( Input::actor( array( 'platform' => 's', 'id' => 1, 'name' => str_repeat( 'é', 300 ) ) ), 4 ) ) );
	}

	public function test_ref_limit_cursor_page() {
		$this->assertSame( 'order-55', Input::ref( 'order-55' ) );
		$this->assertSame( '77', Input::ref( 77 ) );
		$this->assertNull( Input::ref( 'has space' ) );
		$this->assertNull( Input::ref( '' ) );
		$this->assertNull( Input::ref( str_repeat( 'a', 101 ) ) );
		$this->assertSame( 20, Input::limit( null ) );
		$this->assertSame( 100, Input::limit( 1000 ) );
		$this->assertSame( 1, Input::limit( -3 ) );
		$this->assertSame( 0, Input::cursor( 'x' ) );
		$this->assertSame( 55, Input::cursor( '55' ) );
		$this->assertSame( 1, Input::page( 0 ) );
		$this->assertSame( 3, Input::page( '3' ) );
	}

	public function test_dates() {
		$this->assertSame( '2026-12-12T08:00:00Z', Input::iso( '2026-12-12 08:00:00' ) );
		$this->assertNull( Input::iso( null ) );
		$this->assertNull( Input::iso( '0000-00-00 00:00:00' ) );
		$this->assertSame( '2026-12-12 08:00:00', Input::utc( '2026-12-12T10:00:00+02:00' ) );
		$this->assertSame( '2026-12-12 10:00:00', Input::utc( '2026-12-12T10:00:00Z' ) );
		$this->assertSame( '2026-12-12 10:00:00', Input::utc( '2026-12-12T10:00Z' ) );
		$this->assertNull( Input::utc( '2026-12-12T10:00:00' ), 'a date-time without its zone is refused' );
		$this->assertNull( Input::utc( '2026-12-12' ) );
	}

	public function test_amount_flag_text() {
		$this->assertSame( '12.50', Input::amount( '12.50' ) );
		$this->assertSame( '5', Input::amount( 5 ) );
		$this->assertNull( Input::amount( '0' ) );
		$this->assertNull( Input::amount( '1.234' ) );
		$this->assertNull( Input::amount( 1.5 ), 'floats are refused: send a string' );
		$this->assertTrue( Input::flag( 'yes' ) );
		$this->assertFalse( Input::flag( '0' ) );
		$this->assertSame( 'ab', Input::text( "a\x00b" ) );
	}

	public function test_views() {
		$t = Views::newTransaction( 9, array( 'user_id' => 3, 'category' => 'credit', 'mode' => 'wallet_cashback', 'amount' => '10.00000000', 'currency' => 'usd', 'details' => '<b>Cashback</b>', 'source' => 'platform_cashback' ) );
		$this->assertSame( 9, $t['id'] );
		$this->assertSame( 'cashback', $t['type'] );
		$this->assertSame( 'platform_cashback', $t['source'] );
		$this->assertSame( '10.00', $t['amount'] );
		$this->assertSame( 'USD', $t['currency'] );
		$this->assertSame( 'Cashback', $t['note'] );
		$r = Views::transaction( array( 'transaction_id' => '4', 'user_id' => '3', 'type' => 'debit', 'category' => 'purchase', 'amount' => '7.5', 'date' => '2026-01-01 05:00:00', 'date_utc' => '2026-01-01 03:00:00' ), 'EGP' );
		$this->assertSame( 'purchase', $r['type'] );
		$this->assertSame( 'debit', $r['direction'] );
		$this->assertSame( 'EGP', $r['currency'] );
		$this->assertSame( '2026-01-01T03:00:00Z', $r['created_at'] );
		$c = Views::credit( array( 'id' => 1, 'source' => 'platform_cashback', 'currency' => 'USD', 'amount' => '5', 'remaining' => '2.5', 'expires_at' => '2027-01-01 00:00:00', 'scope' => null, 'reason' => 'ord-9', 'created_at' => '2026-01-01 00:00:00' ) );
		$this->assertSame( 'ord-9', $c['ref'] );
		$this->assertSame( '2.50', $c['remaining'] );
		$this->assertNull( Views::credit( array( 'id' => 2, 'source' => 'topup', 'currency' => 'USD', 'amount' => '5', 'remaining' => '5', 'reason' => 'x' ) )['ref'] );
		$a = Views::audit( 5, array( 'action' => 'admin_debit', 'user_id' => 3, 'actor_id' => 1, 'payload' => '{"via":"social:1 A","amount":"2"}', 'created_at' => '2026-01-01 00:00:00' ) );
		$this->assertSame( 'social:1 A', $a['via'] );
		$this->assertSame( '2', $a['data']['amount'] );
	}

	public function test_events_wait_for_commit_and_drop_on_rollback() {
		$seen = array();
		Events::$enabled   = static function () {
			return true;
		};
		Events::$emitter   = static function ( $type, $data ) use ( &$seen ) {
			$seen[] = $type . ( isset( $data['user_id'] ) ? ':' . $data['user_id'] : '' );
		};
		Events::$balanceFn = static function ( int $uid ): array {
			return array( 'user_id' => $uid );
		};
		Events::raise( 'settings.changed', array() );
		$this->assertSame( array( 'settings.changed' ), $seen, 'outside a transaction: at once' );

		$seen = array();
		Events::begin();
		Events::transaction( array( 'id' => 1, 'user_id' => 7 ) );
		Events::transaction( array( 'id' => 2, 'user_id' => 7 ) );
		Events::audit( array( 'action' => 'admin_debit', 'user_id' => 7 ) );
		Events::audit( array( 'action' => 'something_new' ) );
		$this->assertSame( array(), $seen, 'nothing before COMMIT' );
		Events::commit();
		$this->assertSame( array( 'transaction.created:7', 'transaction.created:7', 'wallet.adjusted:7', 'audit', 'balance.changed:7' ), $seen, 'one balance event per user, after the rest' );

		$seen = array();
		Events::begin();
		Events::transaction( array( 'id' => 3, 'user_id' => 8 ) );
		Events::rollback();
		Events::raise( 'code.created', array() );
		$this->assertSame( array( 'code.created' ), $seen, 'a rolled-back change is never announced' );
	}

	public function test_events_off_by_default_and_listener_errors_contained() {
		$seen            = array();
		Events::$emitter = static function ( $type ) use ( &$seen ) {
			$seen[] = $type;
		};
		Events::raise( 'code.created', array() ); // No WordPress, no switch: off.
		$this->assertSame( array(), $seen );
		Events::$enabled = static function () {
			return true;
		};
		Events::$emitter = static function () {
			throw new \RuntimeException( 'listener bug' );
		};
		Events::raise( 'code.created', array() ); // Must not throw.
		$this->assertTrue( true );
	}

	public function test_every_mapped_audit_action_is_a_known_event() {
		foreach ( Events::AUDIT_MAP as $type ) {
			$this->assertContains( $type, Events::TYPES );
		}
	}

	public function test_connector_settings_validation() {
		$lookup = static function () {
			return null;
		};
		$ok = \DrWallet\SettingsValidator::validate( array( 'connector_mode' => 'control', 'connector_mute_emails' => '1' ), $lookup );
		$this->assertSame( 'control', $ok['values']['dr_wallet_connector_mode'] );
		$this->assertSame( 1, $ok['values']['dr_wallet_connector_mute_emails'] );
		$def = \DrWallet\SettingsValidator::validate( array(), $lookup );
		$this->assertSame( 'control', $def['values']['dr_wallet_connector_mode'] );
		$this->assertSame( 0, $def['values']['dr_wallet_connector_mute_emails'] );
		$bad = \DrWallet\SettingsValidator::validate( array( 'connector_mode' => 'admin' ), $lookup );
		$this->assertArrayHasKey( 'connector_mode', $bad['errors'] );
	}

	public function test_event_data_keeps_its_own_type() {
		$got             = null;
		Events::$enabled = static function () {
			return true;
		};
		Events::$emitter = static function ( $type, $data ) use ( &$got ) {
			$got = $data;
		};
		Events::transaction( array( 'id' => 1, 'user_id' => 2, 'type' => 'admin_credit' ) );
		$this->assertSame( 'admin_credit', $got['type'] );
		$this->assertSame( 'transaction.created', $got['event'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $got['event_at'] );
	}

	public function test_dates_that_do_not_exist_are_refused() {
		$this->assertNull( \DrWallet\Connector\Input::utc( '2026-02-31T10:00:00Z' ) );
		$this->assertNull( \DrWallet\Connector\Input::utc( '2026-03-01T24:00:00Z' ) );
		$this->assertSame( '2026-03-01 08:00:00', \DrWallet\Connector\Input::utc( '2026-03-01T10:00:00+02:00' ) );
	}
}
