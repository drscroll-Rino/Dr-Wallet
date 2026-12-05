<?php
namespace DrWallet\Tests\Support;

class FakeOrder {
	private $id;
	private $user;
	public function __construct( int $id, int $user ) {
		$this->id   = $id;
		$this->user = $user;
	}
	public function get_id() {
		return $this->id;
	}
	public function get_user_id() {
		return $this->user;
	}
}
