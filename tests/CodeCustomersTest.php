<?php
/**
 * Codes for chosen customers: the form choice, the list check and "a code each".
 *
 * @package DrWallet
 */

namespace DrWallet\Tests;

use DrWallet\Codes\CodeCustomers;
use DrWallet\Codes\CodeRejected;
use DrWallet\Codes\CodeRules;
use DrWallet\Codes\CodeService;
use DrWallet\Codes\CodeValidity;
use DrWallet\InvalidOperation;
use DrWallet\Tests\Support\Factory;
use DrWallet\Tests\Support\MemoryCodeStore;
use PHPUnit\Framework\TestCase;

final class CodeCustomersTest extends TestCase {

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
					return 'test-secret-for-codes-0123456789abcdef';
				},
				'random' => static function ( $bytes ) use ( &$n ) {
					++$n;
					return substr( hash( 'sha256', 'cc' . $n, true ) . hash( 'sha256', 'dd' . $n, true ), 0, $bytes );
				},
				'can'    => static function ( $uid, $cap ) {
					return 1 === $uid && 'manage_woocommerce' === $cap;
				},
			)
		);
	}

	private function spec( array $over = array() ): array {
		$in = array_merge( array( 'type' => 'wallet_credit', 'currency' => 'USD', 'value' => '5', 'max_uses' => '0', 'rules' => array() ), $over );
		$v  = CodeService::validateSpec( $in, $this->f->now );
		$this->assertSame( array(), $v['errors'] );
		return $v['spec'];
	}

	private static function exists(): callable {
		return static function ( int $id ): bool {
			return $id < 100;
		};
	}

	public function test_parse_none_ignores_everything() {
		$p = CodeCustomers::parse( 'none', array( 5, 6 ), 'x', self::exists() );
		$this->assertSame( array( 'mode' => 'none', 'ids' => array(), 'errors' => array() ), $p );
		$this->assertSame( 'none', CodeCustomers::parse( 'weird', array( 5 ), '', self::exists() )['mode'] );
	}

	public function test_parse_lists_and_errors() {
		$ok = CodeCustomers::parse( 'shared', array( '7', 7, '0', 'x', 9 ), '', self::exists() );
		$this->assertSame( array( 7, 9 ), $ok['ids'] );
		$this->assertSame( array(), $ok['errors'] );
		$this->assertSame( array( 'Choose at least one customer.' ), CodeCustomers::parse( 'each', array(), '', self::exists() )['errors'] );
		$this->assertSame( array( 'Choose an existing customer.' ), CodeCustomers::parse( 'each', array( 7, 500 ), '', self::exists() )['errors'] );
		$this->assertContains( 'Use either "Lock to customer" or the customer list, not both.', CodeCustomers::parse( 'shared', array( 7 ), 'bob', self::exists() )['errors'] );
		$this->assertSame( array( 'Choose at most 500 customers.' ), CodeCustomers::parse( 'shared', range( 1, 501 ), '', static function () {
			return true;
		} )['errors'] );
	}

	public function test_rules_keep_the_list() {
		$this->assertSame( array( 3, 4 ), CodeRules::normalize( array( 'customers' => array( 3, '4', 3, -1 ) ) )['customers'] );
		$this->assertSame( array(), CodeRules::normalize( array() )['customers'] );
	}

	public function test_validity_refuses_customers_off_the_list() {
		$code = array( 'status' => 'active', 'max_uses' => 0, 'used_count' => 0, 'rules' => array( 'customers' => array( 7, 8 ) ) );
		$this->assertNull( CodeValidity::reason( $code, 7, $this->f->now ) );
		$this->assertSame( 'locked', CodeValidity::reason( $code, 9, $this->f->now ) );
		$code['rules'] = '{"customers":[7]}'; // A row whose rules were not decoded.
		$this->assertSame( 'locked', CodeValidity::reason( $code, 8, $this->f->now ) );
		$code['rules'] = array();
		$this->assertNull( CodeValidity::reason( $code, 9, $this->f->now ), 'no list = anyone' );
	}

	public function test_shared_code_only_for_the_list_each_up_to_the_limit() {
		$r    = $this->svc->create( 1, $this->spec( array( 'rules' => array( 'customers' => array( 7, 8 ), 'usage_limit_per_user' => 1 ) ) ), 1 );
		$id   = $r['ids'][0];
		$this->assertNotNull( $this->svc->lookupUsable( $r['codes'][0], 7 ) );
		$this->assertNull( $this->svc->lookupUsable( $r['codes'][0], 9 ), 'not on the list' );
		$this->svc->redeemWallet( $id, 7 );
		$this->svc->redeemWallet( $id, 8 );
		try {
			$this->svc->redeemWallet( $id, 7 );
			$this->fail( 'second use by the same customer' );
		} catch ( CodeRejected $e ) {
			$this->assertSame( 'already_used', $e->reason );
		}
		try {
			$this->svc->redeemWallet( $id, 9 );
			$this->fail( 'customer off the list' );
		} catch ( CodeRejected $e ) {
			$this->assertSame( 'locked', $e->reason );
		}
	}

	public function test_a_code_each_is_locked_to_its_customer() {
		$r = $this->svc->create( 1, $this->spec( array( 'max_uses' => '1' ) ), 3, false, array( 7, 8, 9 ) );
		$this->assertCount( 3, $r['codes'] );
		$this->assertCount( 3, array_unique( $r['codes'] ) );
		foreach ( array( 7, 8, 9 ) as $i => $uid ) {
			$this->assertSame( $uid, (int) $this->svc->getCode( $r['ids'][ $i ] )['locked_user_id'] );
			$this->assertNotNull( $this->svc->lookupUsable( $r['codes'][ $i ], $uid ) );
			$this->assertNull( $this->svc->lookupUsable( $r['codes'][ $i ], 7 === $uid ? 8 : 7 ), 'another customer cannot use it' );
		}
	}

	public function test_a_code_each_needs_one_customer_per_code() {
		$this->expectException( InvalidOperation::class );
		$this->svc->create( 1, $this->spec(), 2, false, array( 7 ) );
	}
}
