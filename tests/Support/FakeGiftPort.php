<?php
namespace DrWallet\Tests\Support;

use DrWallet\Codes\CodeService;
use DrWallet\Codes\GiftPort;

/**
 * GiftPort on real CodeService (in-memory store) with fake recipient orders. The lock is a shared array, the way the
 * database's unique key is shared between requests: two ports for the same order contend for it.
 */
class FakeGiftPort implements GiftPort {

	/** @var array<string,bool> Shared lock table. */
	public static $locks = array();

	public $orderId;
	public $buyer;
	public $svc;
	public $marker      = '';
	public $orders      = array(); // id => [recipient, lines, state]
	public $committed   = null;
	public $activated   = null;
	public $failed      = null;
	public $failOnOrder = 0;       // Throw when creating the Nth recipient order.
	public $failOnCode  = 0;       // Throw when creating the Nth code.
	public $failCommit  = false;
	public $log         = array();
	private $nOrders    = 0;
	private $nCodes     = 0;
	private static $seq = 1000;

	public function __construct( int $orderId, int $buyer, CodeService $svc ) {
		$this->orderId = $orderId;
		$this->buyer   = $buyer;
		$this->svc     = $svc;
	}

	public function lock(): bool {
		$key = 'gift:issue:order:' . $this->orderId;
		if ( isset( self::$locks[ $key ] ) ) {
			return false;
		}
		self::$locks[ $key ] = true;
		$this->marker        = 'issuing';
		$this->log[]         = 'lock';
		return true;
	}

	public function createRecipientOrder( int $recipient, array $lines ): int {
		if ( ++$this->nOrders === $this->failOnOrder ) {
			throw new \RuntimeException( 'order creation failed' );
		}
		$id                  = ++self::$seq;
		$this->orders[ $id ] = array( 'recipient' => $recipient, 'lines' => $lines, 'state' => 'pending' );
		$this->log[]         = 'order';
		return $id;
	}

	public function discardRecipientOrder( int $orderId ): void {
		unset( $this->orders[ $orderId ] );
	}

	public function createCode( array $line ): array {
		if ( ++$this->nCodes === $this->failOnCode ) {
			throw new \RuntimeException( 'code creation failed' );
		}
		$spec = CodeService::validateSpec(
			array(
				'type'     => 'gift_card_game',
				'max_uses' => '1',
				'rules'    => array( 'product_id' => (int) $line['product_id'], 'variation_id' => (int) $line['variation_id'] ),
			),
			'2026-01-01 00:00:00'
		);
		$res         = $this->svc->create( $this->buyer, $spec['spec'], 1, true );
		$this->log[] = 'code';
		return array( 'id' => $res['ids'][0], 'plain' => $res['codes'][0] );
	}

	public function disableCode( int $codeId ): void {
		$this->svc->revokeUnused( $this->buyer, array( $codeId ), 'rolled back' );
	}

	public function commit( array $result ): void {
		if ( $this->failCommit ) {
			throw new \RuntimeException( 'save failed' );
		}
		$this->committed = $result;
		$this->marker    = 'done';
		$this->log[]     = 'commit';
	}

	public function fail( string $reason ): void {
		$this->failed = $reason;
		$this->marker = 'failed';
	}

	public function activate( array $result ): void {
		foreach ( $result['orders'] as $o ) {
			$this->orders[ $o['id'] ]['state'] = 'processing';
		}
		$this->activated = $result;
		$this->log[]     = 'activate';
	}
}
