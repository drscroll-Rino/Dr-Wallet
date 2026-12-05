<?php
namespace DrWallet\Tests\Support;

use DrWallet\Money;
use DrWallet\Rules\CartSnapshot;
use DrWallet\Rules\Context;
use DrWallet\Rules\Customer;
use DrWallet\Rules\Engine;
use DrWallet\Rules\Result;
use DrWallet\Rules\Rule;

/** Builders for the rules tests. */
class Rules {

	/** @param array $cfg Raw config (see RuleConfig). @param array $row Column overrides. */
	public static function rule( int $id, string $type, array $cfg, array $row = array() ): Rule {
		return new Rule(
			array_merge(
				array(
					'id'       => $id,
					'name'     => 'Rule ' . $id,
					'type'     => $type,
					'enabled'  => 1,
					'priority' => $id,
					'config'   => $cfg,
				),
				$row
			)
		);
	}

	public static function sel( string $target, array $ids = array(), array $groups = array() ): array {
		return array( 'target' => $target, 'ids' => $ids, 'groups' => $groups );
	}

	/** @param array[] $lines Each: key, pid, qty, price, cats?, vid? */
	public static function cart( array $lines ): CartSnapshot {
		$out = array();
		foreach ( $lines as $l ) {
			$out[] = array(
				'key'          => $l['key'],
				'product_id'   => $l['pid'],
				'variation_id' => isset( $l['vid'] ) ? $l['vid'] : 0,
				'category_ids' => isset( $l['cats'] ) ? $l['cats'] : array(),
				'qty'          => $l['qty'],
				'unit_price'   => $l['price'],
				'line_total'   => Money::fromDecimalString( $l['price'] )->multiplyRounded( Money::fromDecimalString( (string) $l['qty'] ) )->toDecimalString( 2 ),
			);
		}
		return new CartSnapshot( $out );
	}

	/** @param Rule[] $rules */
	public static function run( array $rules, CartSnapshot $cart, array $ctx = array(), ?Customer $cust = null, string $now = '2026-03-10 12:00:00' ): Result {
		$tz = new \DateTimeZone( 'Africa/Cairo' );
		return Engine::evaluate( $cart, $cust ? $cust : new Customer(), new Context( $rules, new \DateTimeImmutable( $now, $tz ), $ctx ) );
	}
}
