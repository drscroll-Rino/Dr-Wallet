<?php
/**
 * Staging self-test for platform cashback (not shipped in the plugin zip).
 *
 * Run on a STAGING site only, as the site's file owner:
 *   wp --path=/path/to/wordpress eval-file staging-selftest.php
 *
 * What it does: creates two throw-away customers (drw_selftest_*), turns on the switches it needs for the run
 * (platform_cashback, withdrawals, transfers, wallet_payment, refunds), exercises every rule against the real
 * database and the real WooCommerce order storage, then puts the switches back exactly as they were and deletes
 * the two customers and the test order. Wallet ledger rows of the test customers stay (append-only history).
 * Refuses to run when the site URL does not contain "staging" (set DRW_SELFTEST_FORCE=1 to override).
 *
 * @package DrWallet
 */

use DrWallet\Allocation;
use DrWallet\Currency;
use DrWallet\Features;
use DrWallet\InsufficientBalance;
use DrWallet\Ledger;
use DrWallet\Money;
use DrWallet\Plugin;
use DrWallet\Settings;
use DrWallet\Tables;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$drw = array(
	'pass' => 0,
	'fail' => 0,
);
$check = static function ( string $name, bool $ok, $detail = '' ) use ( &$drw ) {
	$drw[ $ok ? 'pass' : 'fail' ]++;
	$line = ( $ok ? 'PASS ' : 'FAIL ' ) . $name;
	if ( ! $ok && '' !== $detail ) {
		$line .= '  -> ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
	echo $line, PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
};
$section = static function ( string $title ) {
	echo PHP_EOL, '== ', $title, ' ==', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
};

if ( false === stripos( home_url(), 'staging' ) && '1' !== getenv( 'DRW_SELFTEST_FORCE' ) ) {
	echo 'Refusing to run: ', home_url(), ' does not look like a staging site.', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	exit( 1 );
}

$section( 'Plugin' );
$check( 'Dr Wallet booted', class_exists( Plugin::class ) && Plugin::ready() );
$check( 'DRWALLET_VERSION defined', defined( 'DRWALLET_VERSION' ), 'missing' );
$check( 'connector functions exist', function_exists( 'drwallet_credit' ) && function_exists( 'drwallet_credit_cancel' ) && function_exists( 'drwallet_credits' ) && function_exists( 'drwallet_get_balance' ) );
if ( ! class_exists( Plugin::class ) || ! Plugin::ready() || ! function_exists( 'drwallet_credit' ) ) {
	echo 'Stopping: the plugin is not running.', PHP_EOL;
	exit( 1 );
}
echo 'Site: ', home_url(), ' | WP ', get_bloginfo( 'version' ), ' | WC ', defined( 'WC_VERSION' ) ? WC_VERSION : '?', ' | PHP ', PHP_VERSION, ' | locale ', get_locale(), PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput

$hadOption = false !== get_option( Features::OPTION, false );
$original  = get_option( Features::OPTION, array() );
$setFeatures = static function ( array $on ) use ( $original ) {
	$v = is_array( $original ) ? $original : array();
	foreach ( $on as $k => $b ) {
		$v[ $k ] = $b;
	}
	update_option( Features::OPTION, $v );
};
$users   = array();
$orderId = 0;
$ts      = gmdate( 'YmdHis' ) . wp_rand( 100, 999 );
$ref     = static function ( string $tag ) use ( $ts ) {
	return 'drw-selftest-' . $ts . '-' . $tag;
};

try {
	$setFeatures(
		array(
			'platform_cashback'      => true,
			'cashback_purchase_only' => false,
			'withdrawals'            => true,
			'transfers'              => true,
			'wallet_payment'         => true,
			'refunds'                => true,
		)
	);
	$ledger = Plugin::ledger();
	$store  = Plugin::store();
	$cur    = Currency::isSupported( Settings::store_currency() ) ? Settings::store_currency() : Currency::base();
	echo 'Wallet currencies: ', implode( ', ', Currency::all() ), ' | test currency: ', $cur, ' | platform cashback life: ', Settings::platform_cashback_days(), ' days', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput

	foreach ( array( 'a', 'b' ) as $k ) {
		$id = wp_insert_user(
			array(
				'user_login' => 'drw_selftest_' . $ts . $k,
				'user_email' => 'drw-selftest-' . $ts . $k . '@example.invalid',
				'user_pass'  => wp_generate_password( 32 ),
				'role'       => 'customer',
			)
		);
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( 'Could not create a test customer: ' . $id->get_error_message() );
		}
		$users[ $k ] = (int) $id;
	}
	$a = $users['a'];
	$b = $users['b'];
	$tx = static function ( $id ) {
		global $wpdb;
		return $id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Tables::legacy_transactions() . ' WHERE transaction_id = %d', (int) $id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB
	};
	$bal = static function ( int $u ) use ( $ledger, $cur ) {
		return $ledger->balance( $u, $cur )->toDecimalString( 2 );
	};

	$section( 'Credit once per reference' );
	$r1 = drwallet_credit( array( 'user' => $a, 'amount' => '10.00', 'currency' => $cur, 'ref' => $ref( 'one' ) ) );
	$check( 'credit ok', ! empty( $r1['ok'] ), $r1 );
	$check( 'first credit is not a duplicate', isset( $r1['duplicate'] ) && false === $r1['duplicate'], $r1 );
	$check( 'balance after = 10.00', '10.00' === $bal( $a ), $bal( $a ) );
	$r2 = drwallet_credit( array( 'user' => $a, 'amount' => '10.00', 'currency' => $cur, 'ref' => $ref( 'one' ) ) );
	$check( 'repeat = duplicate, same transaction', ! empty( $r2['duplicate'] ) && $r2['transaction_id'] === $r1['transaction_id'], $r2 );
	$check( 'repeat adds nothing', '10.00' === $bal( $a ), $bal( $a ) );
	$r3 = drwallet_credit( array( 'user' => $a, 'amount' => '11.00', 'currency' => $cur, 'ref' => $ref( 'one' ) ) );
	$check( 'same ref, other amount = ref_conflict', isset( $r3['error'] ) && 'ref_conflict' === $r3['error'], $r3 );
	$r4 = drwallet_credit( array( 'user' => $a, 'amount' => '10.00', 'currency' => $cur, 'ref' => strtoupper( $ref( 'one' ) ) ) );
	$check( 'ref is not case-sensitive (real DB)', ! empty( $r4['duplicate'] ), $r4 );
	$r5 = drwallet_credit( array( 'user' => $a, 'amount' => '1.00', 'currency' => $cur, 'ref' => 'has space' ) );
	$check( 'bad ref refused', isset( $r5['error'] ) && 'invalid_ref' === $r5['error'], $r5 );
	$r6 = drwallet_credit( array( 'user' => 'drw-selftest-' . $ts . 'a@example.invalid', 'amount' => '1.00', 'currency' => $cur, 'ref' => $ref( 'email' ) ) );
	$check( 'customer found by email', ! empty( $r6['ok'] ) && $a === $r6['user_id'], $r6 );
	$r7 = drwallet_credit( array( 'user' => 'nobody-' . $ts . '@example.invalid', 'amount' => '1.00', 'currency' => $cur, 'ref' => $ref( 'nobody' ) ) );
	$check( 'unknown customer = user_not_found', isset( $r7['error'] ) && 'user_not_found' === $r7['error'], $r7 );

	$row = $tx( $r1['transaction_id'] );
	$check( 'history line written (credit, wallet_cashback)', $row && 'credit' === $row['category'] && 'wallet_cashback' === $row['mode'], $row );
	$check( 'history text names the reference', $row && false !== strpos( (string) $row['details'], $ref( 'one' ) ), $row ? $row['details'] : null );
	echo '   history text: ', $row ? $row['details'] : '-', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	$batch = $ledger->batch( (int) $r1['credit_id'] );
	$check( 'batch source platform_cashback', $batch && Ledger::PLATFORM_SOURCE === $batch['source'], $batch );
	$check( 'plugin expiry email skipped (notify false)', $batch && ! empty( $batch['expiry_notified_at'] ), $batch );

	$section( 'Default life = setting' );
	$days     = Settings::platform_cashback_days();
	$expected = gmdate( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
	$check( 'credit without expires_at uses the setting (' . $days . ' days)', 0 === strpos( (string) $r1['expires_at'], $expected ), array( $r1['expires_at'], $expected ) );
	$given = gmdate( 'Y-m-d\TH:i:s\Z', time() + 3 * DAY_IN_SECONDS );
	$r8    = drwallet_credit( array( 'user' => $a, 'amount' => '1.00', 'currency' => $cur, 'ref' => $ref( 'given' ), 'expires_at' => $given ) );
	$check( 'a date sent by the platform wins', ! empty( $r8['ok'] ) && $given === $r8['expires_at'], $r8 );

	$section( 'Read: credits and balance' );
	$list = drwallet_credits( $a );
	$refs = $list['ok'] ? array_column( $list['credits'], 'ref' ) : array();
	$check( 'credits lists the open credits', $list['ok'] && in_array( $ref( 'one' ), $refs, true ) && in_array( $ref( 'given' ), $refs, true ), $list );
	$check( 'soonest expiry first', $list['ok'] && $ref( 'given' ) === $refs[0], $refs );
	$gb = drwallet_get_balance( $a );
	$row = null;
	foreach ( $gb['ok'] ? $gb['balances'] : array() as $x ) {
		if ( $cur === $x['currency'] ) {
			$row = $x;
		}
	}
	$check( 'balance has the cashback part', $row && '12.00' === $row['balance'] && '12.00' === $row['cashback'], $gb );
	echo '   display: ', $row ? $row['display'] : '-', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput

	$section( 'Purchases only (never withdrawn, never transferred)' );
	$check( 'withdrawable = 0', '0.00' === $ledger->withdrawableBalance( $a, $cur )->toDecimalString( 2 ), $ledger->withdrawableBalance( $a, $cur )->toDecimalString( 2 ) );
	foreach ( array(
		'withdrawal refused' => static function () use ( $ledger, $a, $cur, $ts ) {
			$ledger->requestWithdrawal( $a, $cur, '5', array( 'idempotency_key' => 'drw-selftest-wd-' . $ts ) );
		},
		'transfer refused'   => static function () use ( $ledger, $a, $b, $cur, $ts ) {
			$ledger->transfer( $a, $b, $cur, '5', array( 'idempotency_key' => 'drw-selftest-tr-' . $ts ) );
		},
	) as $name => $try ) {
		try {
			$try();
			$check( $name, false, 'it went through' );
		} catch ( InsufficientBalance $e ) {
			$check( $name, true );
		} catch ( \Throwable $e ) {
			$check( $name, false, get_class( $e ) . ': ' . $e->getMessage() );
		}
	}
	$check( 'nothing left the wallet', '12.00' === $bal( $a ) && '0.00' === $bal( $b ), array( $bal( $a ), $bal( $b ) ) );

	$section( 'Cancelled order gives cashback back to the same credit (real order)' );
	$order = wc_create_order( array( 'customer_id' => $a ) );
	$order->set_currency( $cur );
	$order->save();
	$orderId = (int) $order->get_id();
	$alloc   = array(
		'order_currency' => $cur,
		'lines'          => array( array( 'batch_id' => (int) $r1['credit_id'], 'currency' => $cur, 'batch_amount' => '4', 'order_amount' => '4' ) ),
	);
	$ledger->spendForOrder( $order, Allocation::fromArray( $alloc ) );
	$order->update_meta_data( \DrWallet\Checkout::META_ALLOC, wp_json_encode( Allocation::fromArray( $alloc )->toArray() ) );
	$order->update_meta_data( \DrWallet\Checkout::META_SPENT, 'yes' );
	$order->save();
	$check( 'order spent 4 from the credit', '8.00' === $bal( $a ), $bal( $a ) );
	Plugin::checkout()->reverse_for_order( $orderId );
	$batch = $ledger->batch( (int) $r1['credit_id'] );
	$check( 'given back to the same credit (remaining 10, active)', $batch && 'active' === $batch['status'] && '10.00' === Money::fromDecimalString( (string) $batch['remaining'] )->toDecimalString( 2 ), $batch );
	$check( 'still purchase-only after the refund', '0.00' === $ledger->withdrawableBalance( $a, $cur )->toDecimalString( 2 ) );
	$fresh = wc_get_order( $orderId );
	$check( 'reversal plan meta cleared', '' === (string) $fresh->get_meta( \DrWallet\Checkout::META_REVERSE_PLAN ), $fresh->get_meta( \DrWallet\Checkout::META_REVERSE_PLAN ) );

	$section( 'Cancel by reference' );
	$c1 = drwallet_credit_cancel( $ref( 'one' ) );
	$check( 'cancel removes the unspent part', ! empty( $c1['ok'] ) && '10.00' === $c1['removed'] && '0.00' === $c1['spent'], $c1 );
	$c2 = drwallet_credit_cancel( $ref( 'one' ) );
	$check( 'repeat cancel = duplicate', ! empty( $c2['duplicate'] ) && $c2['transaction_id'] === $c1['transaction_id'], $c2 );
	$crow = $tx( $c1['transaction_id'] );
	$check( 'cancel history line (debit, wallet_cashback_cancel)', $crow && 'debit' === $crow['category'] && 'wallet_cashback_cancel' === $crow['mode'], $crow );
	$r9 = drwallet_credit( array( 'user' => $a, 'amount' => '10.00', 'currency' => $cur, 'ref' => $ref( 'one' ) ) );
	$check( 'a cancelled ref cannot be credited again', ! empty( $r9['duplicate'] ) && 'cancelled' === $r9['status'], $r9 );
	$r10 = drwallet_credit( array( 'user' => $a, 'amount' => '5.00', 'currency' => $cur, 'ref' => $ref( 'partial' ) ) );
	$fake   = new class( 0, $a ) {
		private $id;
		private $u;
		public function __construct( $id, $u ) {
			$this->id = 2000000000 + wp_rand( 1, 99999999 );
			$this->u  = $u;
		}
		public function get_id() {
			return $this->id;
		}
		public function get_user_id() {
			return $this->u;
		}
	};
	$ledger->spendForOrder( $fake, Allocation::fromArray( array( 'order_currency' => $cur, 'lines' => array( array( 'batch_id' => (int) $r10['credit_id'], 'currency' => $cur, 'batch_amount' => '2', 'order_amount' => '2' ) ) ) ) );
	$c3 = drwallet_credit_cancel( $ref( 'partial' ) );
	$check( 'cancel after a partial spend: removed 3, spent 2', ! empty( $c3['ok'] ) && '3.00' === $c3['removed'] && '2.00' === $c3['spent'], $c3 );
	$back = $ledger->restoreToBatch( $fake, (int) $r10['credit_id'], '2' );
	$check( 'order cancelled after the platform cancel: removed again', 'cancelled' === $back['state'], $back );

	$section( 'Expiry on its date, with a history line' );
	$soon = gmdate( 'Y-m-d\TH:i:s\Z', time() + 3 );
	$r11  = drwallet_credit( array( 'user' => $a, 'amount' => '7.00', 'currency' => $cur, 'ref' => $ref( 'expiry' ), 'expires_at' => $soon ) );
	$check( 'short credit added', ! empty( $r11['ok'] ), $r11 );
	sleep( 5 );
	$exp   = $ledger->expireDueBatches( null, Ledger::PLATFORM_SOURCE );
	$mine  = null;
	foreach ( $exp['expired'] as $e ) {
		if ( (int) $e['batch_id'] === (int) $r11['credit_id'] ) {
			$mine = $e;
		}
	}
	$check( 'expired by the expiry run', null !== $mine, $exp );
	$erow = $mine ? $tx( $mine['transaction_id'] ) : null;
	$check( 'expiry history line names the reference', $erow && 'wallet_expired' === $erow['mode'] && false !== strpos( (string) $erow['details'], $ref( 'expiry' ) ), $erow );
	echo '   expiry text: ', $erow ? $erow['details'] : '-', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	$c4 = drwallet_credit_cancel( $ref( 'expiry' ) );
	$check( 'cancel after expiry reports expired 7, removed 0', ! empty( $c4['ok'] ) && '7.00' === $c4['expired'] && '0.00' === $c4['removed'], $c4 );
	$used = $store->usageTotals( (int) $r11['credit_id'] );
	$check( 'usage totals (real SQL)', isset( $used['expiry'] ) && '7.00' === Money::fromDecimalString( (string) $used['expiry'] )->toDecimalString( 2 ), $used );

	$section( 'Switch off = old behaviour' );
	$setFeatures( array( 'platform_cashback' => false, 'cashback_purchase_only' => false ) );
	$off = drwallet_credit( array( 'user' => $a, 'amount' => '1.00', 'currency' => $cur, 'ref' => $ref( 'off' ) ) );
	$check( 'off: credit answers feature_disabled', isset( $off['error'] ) && 'feature_disabled' === $off['error'], $off );
	$check( 'off: nothing purchase-only', array() === $ledger->purchaseOnlySources(), $ledger->purchaseOnlySources() );
} catch ( \Throwable $e ) {
	$check( 'run finished without an exception', false, get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	if ( $hadOption ) {
		update_option( Features::OPTION, $original );
	} else {
		delete_option( Features::OPTION );
	}
	echo PHP_EOL, '== Cleanup ==', PHP_EOL;
	echo 'feature switches restored: ', wp_json_encode( get_option( Features::OPTION, array() ) ) === wp_json_encode( $hadOption ? $original : array() ) ? 'yes' : 'NO', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	if ( $orderId ) {
		$o = wc_get_order( $orderId );
		if ( $o ) {
			$o->delete( true );
		}
		echo 'test order #', $orderId, ' deleted', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	}
	if ( ! empty( $users ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $users as $id ) {
			wp_delete_user( $id );
		}
		echo 'test customers deleted: ', implode( ', ', $users ), PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	}
	echo PHP_EOL, 'RESULT: ', $drw['pass'], ' passed, ', $drw['fail'], ' failed', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
}
