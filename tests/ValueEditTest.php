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
}
