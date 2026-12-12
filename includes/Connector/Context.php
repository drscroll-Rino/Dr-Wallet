<?php
/**
 * Who acted in Social for the connector call running now. Written into every audit row of that call as `via`.
 *
 * @package DrWallet
 */

namespace DrWallet\Connector;

final class Context {

	/** @var string|null "social:12 Mohamed Kassem" while a connector call runs. */
	public static $via = null;

	/**
	 * Run $fn with $via set; always cleared afterwards.
	 *
	 * @return mixed
	 */
	public static function run( ?string $via, callable $fn ) {
		$prev      = self::$via;
		self::$via = $via;
		try {
			return $fn();
		} finally {
			self::$via = $prev;
		}
	}
}
