<?php
namespace DrWallet\Tests;

use DrWallet\Codes\BuyAsGift;
use DrWallet\Codes\CodeService;
use DrWallet\Codes\GiftIssuer;
use DrWallet\Tests\Support\Factory;
use DrWallet\Tests\Support\FakeGiftPort;
use DrWallet\Tests\Support\MemoryCodeStore;
use PHPUnit\Framework\TestCase;

/** Issuing for a paid "Buy as a gift" order: paid only, once only, all or nothing, and taken back on refund. */
class GiftIssuerTest extends TestCase {

	const BUYER     = 5;
	const RECIPIENT = 6;

	/** @var Factory */
	private $f;
	/** @var MemoryCodeStore */
	private $cs;
	/** @var CodeService */
	private $svc;

	protected function setUp(): void {
		FakeGiftPort::$locks = array();
		$this->f             = new Factory();
		$this->cs            = new MemoryCodeStore();
		$this->svc           = new CodeService(
			$this->f->ledger,
			$this->cs,
			array(
				'secret' => static function () {
					return str_repeat( 'k', 32 );
				},
				'can'    => static function ( $uid, $cap ) {
					return 1 === $uid;
				},
			)
		);
	}

	private function line( string $mode, int $qty = 1, int $toUser = 0, string $toEmail = '', int $product = 40 ): array {
		return array(
			'product_id'   => $product,
			'variation_id' => 0,
			'qty'          => $qty,
			'gift'         => array( 'mode' => $mode, 'to_user' => $toUser, 'to_email' => $toEmail ),
		);
	}

	private function order( array $lines, array $over = array() ): array {
		return $over + array( 'buyer' => self::BUYER, 'paid' => true, 'method' => 'paymob', 'unpaid' => array( 'cod' ), 'lines' => $lines );
	}

	private function port( int $orderId = 900 ): FakeGiftPort {
		return new FakeGiftPort( $orderId, self::BUYER, $this->svc );
	}

	/* ---- paid only ---- */

	public function test_cash_on_delivery_issues_nothing_even_when_woocommerce_calls_the_order_paid() {
		$port = $this->port();
		$res  = GiftIssuer::run( $this->order( array( $this->line( 'show', 2 ), $this->line( 'send', 1, self::RECIPIENT ) ), array( 'method' => 'cod', 'paid' => true ) ), $port );
		$this->assertSame( GiftIssuer::UNPAID, $res['status'] );
		$this->assertSame( 'unpaid_gateway', $res['reason'] );
		$this->assertSame( array(), $this->cs->codes );
		$this->assertSame( array(), $port->orders );
		$this->assertSame( array(), $port->log, 'not even the lock is taken' );
	}

	public function test_admin_confirmed_cash_order_is_issued_once() {
		$lines = array( $this->line( 'show', 2 ) );
		$res   = GiftIssuer::run( $this->order( $lines, array( 'method' => 'cod', 'paid' => true, 'confirmed' => true ) ), $this->port() );
		$this->assertSame( GiftIssuer::ISSUED, $res['status'] );
		$this->assertCount( 2, $this->cs->codes );
		$this->assertSame( GiftIssuer::LOCKED, GiftIssuer::run( $this->order( $lines, array( 'method' => 'cod', 'paid' => true, 'confirmed' => true ) ), $this->port() )['status'] );
		$this->assertCount( 2, $this->cs->codes );
	}

	public function test_unpaid_order_issues_nothing() {
		$port = $this->port();
		$res  = GiftIssuer::run( $this->order( array( $this->line( 'show' ), $this->line( 'send', 1, self::RECIPIENT ) ), array( 'paid' => false ) ), $port );
		$this->assertSame( GiftIssuer::UNPAID, $res['status'] );
		$this->assertSame( 'unpaid', $res['reason'] );
		$this->assertSame( array(), $this->cs->codes );
		$this->assertSame( array(), $port->orders );
		$this->assertSame( '', $port->marker );
	}

	public function test_the_same_order_issues_once_it_is_really_paid() {
		$lines = array( $this->line( 'show' ) );
		$this->assertSame( GiftIssuer::UNPAID, GiftIssuer::run( $this->order( $lines, array( 'paid' => false ) ), $this->port() )['status'] );
		$this->assertSame( GiftIssuer::ISSUED, GiftIssuer::run( $this->order( $lines ), $this->port() )['status'] );
		$this->assertCount( 1, $this->cs->codes );
	}

	/* ---- gift lines only ---- */

	public function test_an_ordinary_order_is_left_alone() {
		$port  = $this->port();
		$plain = array( 'product_id' => 40, 'variation_id' => 0, 'qty' => 3 );
		foreach ( array( array( $plain ), array( $plain + array( 'gift' => '' ) ), array( $plain + array( 'gift' => array( 'to_user' => 6 ) ) ), array() ) as $lines ) {
			$res = GiftIssuer::run( $this->order( $lines ), $port );
			$this->assertSame( GiftIssuer::NONE, $res['status'] );
		}
		$this->assertSame( array(), $port->log );
		$this->assertNull( $port->committed );
		$this->assertSame( array(), $this->cs->codes );
	}

	public function test_guest_order_is_left_alone() {
		$port = $this->port();
		$this->assertSame( GiftIssuer::NONE, GiftIssuer::run( $this->order( array( $this->line( 'show' ) ), array( 'buyer' => 0 ) ), $port )['status'] );
		$this->assertSame( array(), $port->log );
	}

	/* ---- the three deliveries ---- */

	public function test_show_mode_one_code_per_unit_for_the_buyer_and_no_email() {
		$port = $this->port();
		$res  = GiftIssuer::run( $this->order( array( $this->line( 'show', 3 ) ) ), $port );
		$this->assertSame( GiftIssuer::ISSUED, $res['status'] );
		$this->assertCount( 3, $this->cs->codes );
		$this->assertSame( array(), $port->orders );
		foreach ( $port->committed['codes'] as $c ) {
			$this->assertSame( '', $c['email'] );
			$this->assertNotSame( '', $c['plain'] );
		}
		foreach ( $this->cs->codes as $row ) {
			$this->assertSame( 'gift_card_game', $row['type'] );
			$this->assertSame( 1, $row['max_uses'] );
			$this->assertSame( 'active', $row['status'] );
		}
	}

	public function test_registered_recipient_gets_one_paid_order_and_no_code() {
		$port = $this->port();
		$res  = GiftIssuer::run( $this->order( array( $this->line( 'send', 2, self::RECIPIENT, '', 40 ), $this->line( 'send', 1, self::RECIPIENT, '', 41 ) ) ), $port );
		$this->assertSame( GiftIssuer::ISSUED, $res['status'] );
		$this->assertSame( array(), $this->cs->codes, 'no code exists for a registered recipient' );
		$this->assertCount( 1, $port->orders, 'one order holds every line of the same recipient' );
		$order = array_values( $port->orders )[0];
		$this->assertSame( self::RECIPIENT, $order['recipient'] );
		$this->assertSame( 'processing', $order['state'] );
		$this->assertSame( array( 2, 1 ), array_column( $order['lines'], 'qty' ) );
		$this->assertSame( array( 40, 41 ), array_column( $order['lines'], 'product_id' ) );
		$this->assertSame( array(), $port->committed['codes'] );
	}

	public function test_unregistered_recipient_code_is_emailed_and_also_kept_for_the_buyer() {
		$port = $this->port();
		$res  = GiftIssuer::run( $this->order( array( $this->line( 'send', 2, 0, 'friend@example.com' ) ) ), $port );
		$this->assertSame( GiftIssuer::ISSUED, $res['status'] );
		$this->assertCount( 2, $this->cs->codes );
		$this->assertSame( array(), $port->orders );
		$this->assertSame( array( 'friend@example.com', 'friend@example.com' ), array_column( $port->committed['codes'], 'email' ) );
		$this->assertSame( $port->committed, $port->activated, 'the port that emails gets the same codes the buyer keeps' );
	}

	public function test_recipient_equal_to_the_buyer_is_rechecked_and_becomes_a_code_for_the_buyer() {
		$port = $this->port();
		GiftIssuer::run( $this->order( array( $this->line( 'send', 1, self::BUYER ) ) ), $port );
		$this->assertSame( array(), $port->orders );
		$this->assertCount( 1, $this->cs->codes );
		$this->assertSame( '', $port->committed['codes'][0]['email'] );
	}

	public function test_quantity_is_capped_at_five_when_issuing() {
		$port = $this->port();
		GiftIssuer::run( $this->order( array( $this->line( 'show', 25 ), $this->line( 'send', 25, self::RECIPIENT ) ) ), $port );
		$this->assertCount( 5, $this->cs->codes );
		$this->assertSame( 5, array_values( $port->orders )[0]['lines'][0]['qty'] );
	}

	public function test_the_result_and_the_stored_operations_never_hold_a_plaintext_code() {
		$port   = $this->port();
		$res    = GiftIssuer::run( $this->order( array( $this->line( 'show', 2 ), $this->line( 'send', 1, 0, 'friend@example.com' ) ) ), $port );
		$plains = array_column( $port->committed['codes'], 'plain' );
		$this->assertCount( 3, $plains );
		$dump = json_encode( array( $res, $this->f->store->operations, $this->f->store->audit, $this->cs->codes, $this->cs->usages ) );
		foreach ( $plains as $plain ) {
			$this->assertStringNotContainsString( $plain, $dump );
		}
	}

	/* ---- once only ---- */

	public function test_double_call_issues_once() {
		$order = $this->order( array( $this->line( 'show', 2 ), $this->line( 'send', 1, self::RECIPIENT ) ) );
		$first = $this->port();
		$this->assertSame( GiftIssuer::ISSUED, GiftIssuer::run( $order, $first )['status'] );
		$this->assertSame( array( 'lock', 'order', 'code', 'code', 'commit', 'activate' ), $first->log, 'the lock and marker come before anything is created' );

		// The same hook again, and a concurrent request holding its own copy of the order.
		foreach ( array( $first, $this->port() ) as $port ) {
			$again = GiftIssuer::run( $order, $port );
			$this->assertSame( GiftIssuer::LOCKED, $again['status'] );
		}
		$this->assertCount( 2, $this->cs->codes );
		$this->assertCount( 1, $first->orders );
	}

	public function test_another_order_has_its_own_lock() {
		$order = $this->order( array( $this->line( 'show' ) ) );
		$this->assertSame( GiftIssuer::ISSUED, GiftIssuer::run( $order, $this->port( 900 ) )['status'] );
		$this->assertSame( GiftIssuer::ISSUED, GiftIssuer::run( $order, $this->port( 901 ) )['status'] );
		$this->assertCount( 2, $this->cs->codes );
	}

	/* ---- all or nothing ---- */

	public function test_failure_part_way_leaves_no_recipient_order_and_no_live_code() {
		$port             = $this->port();
		$port->failOnCode = 2;
		$res              = GiftIssuer::run( $this->order( array( $this->line( 'send', 1, self::RECIPIENT ), $this->line( 'show', 3 ) ) ), $port );
		$this->assertSame( GiftIssuer::FAILED, $res['status'] );
		$this->assertSame( array(), $port->orders, 'the recipient order created before the failure is gone' );
		$this->assertCount( 1, $this->cs->codes );
		$this->assertSame( 'disabled', array_values( $this->cs->codes )[0]['status'] );
		$this->assertSame( 'failed', $port->marker );
		$this->assertNull( $port->committed );
		$this->assertNull( $port->activated, 'nothing is announced' );
		// The hook firing again must not create a second set.
		$this->assertSame( GiftIssuer::LOCKED, GiftIssuer::run( $this->order( array( $this->line( 'send', 1, self::RECIPIENT ) ) ), $this->port() )['status'] );
		$this->assertSame( array(), $port->orders );
	}

	public function test_failure_creating_the_second_recipient_order_removes_the_first() {
		$port              = $this->port();
		$port->failOnOrder = 2;
		$res               = GiftIssuer::run( $this->order( array( $this->line( 'send', 1, self::RECIPIENT ), $this->line( 'send', 1, 7 ) ) ), $port );
		$this->assertSame( GiftIssuer::FAILED, $res['status'] );
		$this->assertSame( array(), $port->orders );
	}

	public function test_failure_saving_the_outcome_rolls_everything_back() {
		$port             = $this->port();
		$port->failCommit = true;
		$res              = GiftIssuer::run( $this->order( array( $this->line( 'send', 1, self::RECIPIENT ), $this->line( 'show', 2 ) ) ), $port );
		$this->assertSame( GiftIssuer::FAILED, $res['status'] );
		$this->assertSame( array(), $port->orders );
		$this->assertSame( array( 'disabled', 'disabled' ), array_column( $this->cs->codes, 'status' ) );
		$this->assertNull( $port->activated );
	}

	/* ---- refund / cancel / fail ---- */

	public function test_refund_disables_the_unused_codes_and_they_cannot_be_redeemed() {
		$port = $this->port();
		GiftIssuer::run( $this->order( array( $this->line( 'show', 3 ) ) ), $port );
		$ids    = array_column( $port->committed['codes'], 'id' );
		$plains = array_column( $port->committed['codes'], 'plain' );
		$this->assertNotNull( $this->svc->lookupUsable( $plains[1], 8 ) );
		// One code is used before the refund.
		$this->svc->completeGift( $ids[0], 8, 555 );

		$done = $this->svc->revokeUnused( self::BUYER, $ids, 'order refunded' );
		$this->assertSame( array( $ids[1], $ids[2] ), $done );
		$this->assertSame( 'used_up', $this->cs->codes[ $ids[0] ]['status'], 'a used code is not touched' );
		$this->assertSame( 'disabled', $this->cs->codes[ $ids[1] ]['status'] );
		$this->assertSame( 'disabled', $this->cs->codes[ $ids[2] ]['status'] );
		$this->assertNull( $this->svc->lookupUsable( $plains[1], 8 ) );
		try {
			$this->svc->completeGift( $ids[2], 8, 556 );
			$this->fail( 'a disabled gift code must not be redeemable' );
		} catch ( \DrWallet\Codes\CodeRejected $e ) {
			$this->assertSame( 0, $this->cs->codes[ $ids[2] ]['used_count'] );
		}
		// Running it again (cancelled after refunded) changes nothing.
		$this->assertSame( array(), $this->svc->revokeUnused( self::BUYER, $ids, 'order cancelled' ) );
	}

	public function test_revoke_only_touches_gift_codes_of_the_list() {
		$v     = CodeService::validateSpec( array( 'type' => 'wallet_credit', 'currency' => 'USD', 'value' => '5', 'max_uses' => '1', 'rules' => array() ), $this->f->now );
		$other = $this->svc->create( 1, $v['spec'], 1 )['ids'][0];
		$this->assertSame( array(), $this->svc->revokeUnused( self::BUYER, array( $other, 9999, 0 ), 'x' ) );
		$this->assertSame( 'active', $this->cs->codes[ $other ]['status'] );
		$this->assertSame( array(), $this->svc->revokeUnused( 0, array( $other ), 'x' ) );
	}

	/* ---- cashback ---- */

	public function test_recipient_order_earns_no_cashback_and_the_buyer_order_does() {
		$buyerOrder     = new MetaOrder( 900, self::BUYER, array() );
		$recipientOrder = new MetaOrder( 901, self::RECIPIENT, array( BuyAsGift::RECIPIENT_META => 900 ) );
		$topup          = new MetaOrder( 902, self::BUYER, array( \DrWallet\Topup::META => 'yes' ) );
		$guest          = new MetaOrder( 903, 0, array() );
		$this->assertTrue( \DrWallet\Checkout::earnsCashback( $buyerOrder ) );
		$this->assertFalse( \DrWallet\Checkout::earnsCashback( $recipientOrder ) );
		$this->assertFalse( \DrWallet\Checkout::earnsCashback( $topup ) );
		$this->assertFalse( \DrWallet\Checkout::earnsCashback( $guest ) );
		$this->assertTrue( BuyAsGift::isRecipientOrder( $recipientOrder ) );
		$this->assertFalse( BuyAsGift::isRecipientOrder( $buyerOrder ) );
		$this->assertFalse( BuyAsGift::isRecipientOrder( null ) );
	}
}

/** Order double with meta. */
class MetaOrder {
	private $id;
	private $user;
	private $meta;
	public function __construct( int $id, int $user, array $meta ) {
		$this->id   = $id;
		$this->user = $user;
		$this->meta = $meta;
	}
	public function get_id() {
		return $this->id;
	}
	public function get_user_id() {
		return $this->user;
	}
	public function get_meta( $key ) {
		return isset( $this->meta[ $key ] ) ? $this->meta[ $key ] : '';
	}
}
