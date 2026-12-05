<?php
namespace DrWallet\Tests\Support;

use DrWallet\Api\Cache;

class ArrayCache implements Cache {

	public $data = array();

	public function get( string $key ) {
		return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : null;
	}

	public function set( string $key, $value, int $ttl ): void {
		$this->data[ $key ] = $value;
	}
}
