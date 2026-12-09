<?php
/**
 * Staging self-test for platform cashback (not shipped in the plugin zip).
 *
 * Run on a STAGING site only, as the site's file owner:
 *   wp --path=/path/to/wordpress eval-file staging-selftest.php
 *
 * What it does: creates three throw-away customers (drw_selftest_*), turns on the switches it needs for the run
 * (and turns automatic wallet actions off so no signup bonus lands on them), exercises every rule against the real
 * database and the real WooCommerce order storage, then puts the switches and the life setting back exactly as they
 * were and deletes the customers and the test orders. The original switch values are printed first, so they can be
 * restored by hand if the process is killed. Wallet ledger rows of the test customers stay (append-only history).
 * The expiry step runs the real expiry job for platform cashback, which also expires any OTHER platform cashback on
 * this site that is already past its date (exactly what the hourly job would do next).
 * Refuses to run unless the site URL contains "staging" (set DRW_SELFTEST_FORCE=1 to override).
 *
 * @package DrWallet
 */

use DrWallet\Allocation;
use DrWallet\Checkout;
use DrWallet\Currency;
use DrWallet\Expiry;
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
	'skip' => 0,
);
$check = static function ( string $name, bool $ok, $detail = '' ) use ( &$drw ) {
	$drw[ $ok ? 'pass' : 'fail' ]++;
	$line = ( $ok ? 'PASS ' : 'FAIL ' ) . $name;
	if ( ! $ok && '' !== $detail ) {
		$line .= '  -> ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
	echo $line, PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
};
$skip = static function ( string $name, string $why ) use ( &$drw ) {
	$drw['skip']++;
	echo 'SKIP ', $name, '  -> ', $why, PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
};
// A history line of this kind on either table layout: text `mode`, or the old wallet's `type` + `category`.
$isLine = static function ( $row, string $dir, string $mode ) {
	if ( ! $row || \DrWallet\LegacyTx::direction( $row ) !== $dir ) {
		return false;
	}
	$m = \DrWallet\LegacyTx::mode( $row );
	return null !== $m ? $mode === $m : \DrWallet\LegacyTx::kind( $mode ) === ( isset( $row['category'] ) ? $row['category'] : '' );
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

/* ---- State to restore (printed first: restore by hand with `wp option update` if the process is killed) ---- */
$hadOption    = false !== get_option( Features::OPTION, false );
$original     = get_option( Features::OPTION, array() );
$hadDays      = false !== get_option( 'dr_wallet_platform_cashback_days', false );
$originalDays = get_option( 'dr_wallet_platform_cashback_days', false );
echo 'Original switches (', $hadOption ? 'stored' : 'not stored, defaults', '): ', wp_json_encode( $original ), PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
echo 'Original platform cashback life: ', $hadDays ? wp_json_encode( $originalDays ) : 'not stored', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput

$setFeatures = static function ( array $on ) use ( $original ) {
	$v   = is_array( $original ) ? $original : array();
	$now = get_option( Features::OPTION, array() );
	if ( is_array( $now ) ) {
		$v = $now + $v;
	}
	foreach ( $on as $k => $b ) {
		$v[ $k ] = $b;
	}
	update_option( Features::OPTION, $v );
};
$users    = array();
$orderIds = array();
$restored = false;
$restore  = static function () use ( &$restored, &$users, &$orderIds, $hadOption, $original, $hadDays, $originalDays ) {
	if ( $restored ) {
		return;
	}
	$restored = true;
	if ( $hadOption ) {
		update_option( Features::OPTION, $original );
	} else {
		delete_option( Features::OPTION );
	}
	if ( $hadDays ) {
		update_option( 'dr_wallet_platform_cashback_days', $originalDays );
	} else {
		delete_option( 'dr_wallet_platform_cashback_days' );
	}
	echo PHP_EOL, '== Cleanup ==', PHP_EOL;
	echo 'feature switches restored: ', wp_json_encode( get_option( Features::OPTION, array() ) ) === wp_json_encode( $hadOption ? $original : array() ) ? 'yes' : 'NO', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	foreach ( $orderIds as $oid ) {
		$o = wc_get_order( $oid );
		if ( $o ) {
			$o->delete( true );
		}
	}
	if ( ! empty( $orderIds ) ) {
		echo 'test orders deleted: ', implode( ', ', $orderIds ), PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	}
	if ( ! empty( $users ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
		}
		foreach ( $users as $id ) {
			if ( is_multisite() ) {
				wpmu_delete_user( $id );
			} else {
				wp_delete_user( $id );
			}
		}
		echo 'test customers deleted: ', implode( ', ', $users ), PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	}
};
register_shutdown_function( $restore ); // Also on a fatal error or an exit inside a hook.

$ts  = gmdate( 'YmdHis' ) . wp_rand( 100, 999 );
$ref = static function ( string $tag ) use ( $ts ) {
	return 'drw-selftest-' . $ts . '-' . $tag;
};
$fakeOrder = static function ( int $userId ) {
	return new class( $userId ) {
		private $id;
		private $u;
		public function __construct( $u ) {
			$this->id = 2000000000 + wp_rand( 1, 99999999 ); // Never a real order id.
			$this->u  = $u;
		}
		public function get_id() {
			return $this->id;
		}
		public function get_user_id() {
			return $this->u;
		}
	};
};

try {
	$setFeatures(
		array(
			'platform_cashback'      => true,
			'cashback_purchase_only' => false,
			'cashback'               => true,
			'withdrawals'            => true,
			'transfers'              => true,
			'wallet_payment'         => true,
			'refunds'                => true,
			'actions'                => false, // No signup bonus on the test customers.
		)
	);
	$ledger = Plugin::ledger();
	$store  = Plugin::store();
	$cur    = Currency::isSupported( Settings::store_currency() ) ? Settings::store_currency() : Currency::base();
	$other  = null;
	foreach ( Currency::all() as $code ) {
		if ( $code !== $cur ) {
			$other = $code;
			break;
		}
	}
	$days = Settings::platform_cashback_days();
	echo 'Wallet currencies: ', implode( ', ', Currency::all() ), ' | test currency: ', $cur, ' | platform cashback life: ', $days, ' days', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput

	$phone = '';
	for ( $i = 0; $i < 20 && '' === $phone; $i++ ) {
		$try = '01' . wp_rand( 100000000, 999999999 );
		if ( 0 === \DrWallet\Codes\BuyAsGift::userByPhone( \DrWallet\Codes\BuyAsGift::phoneKey( $try, Settings::phone_digits() ) ) ) {
			$phone = $try; // No existing account ends with these digits.
		}
	}
	if ( '' === $phone ) {
		throw new RuntimeException( 'Could not find a phone number no real customer has.' );
	}
	foreach ( array( 'a', 'b', 'c' ) as $k ) {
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
	$c = $users['c'];
	update_user_meta( $c, 'billing_phone', $phone );

	$tx = static function ( $id ) {
		global $wpdb;
		return $id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Tables::legacy_transactions() . ' WHERE transaction_id = %d', (int) $id ), ARRAY_A ) : null; // phpcs:ignore WordPress.DB
	};
	$bal = static function ( int $u ) use ( $ledger, $cur ) {
		return $ledger->balance( $u, $cur )->toDecimalString( 2 );
	};
	$wd = static function ( int $u ) use ( $ledger, $cur ) {
		return $ledger->withdrawableBalance( $u, $cur )->toDecimalString( 2 );
	};
	$newOrder = static function ( int $u ) use ( $cur, &$orderIds ) {
		$o = wc_create_order( array( 'customer_id' => $u ) );
		if ( is_wp_error( $o ) || ! $o ) {
			throw new RuntimeException( 'Could not create a test order: ' . ( is_wp_error( $o ) ? $o->get_error_message() : 'unknown' ) );
		}
		$o->set_currency( $cur );
		$o->save();
		$orderIds[] = (int) $o->get_id();
		return $o;
	};
	$payFrom = static function ( $order, int $batchId, string $amount ) use ( $ledger, $cur ) {
		$alloc = array(
			'order_currency' => $cur,
			'lines'          => array( array( 'batch_id' => $batchId, 'currency' => $cur, 'batch_amount' => $amount, 'order_amount' => $amount ) ),
		);
		$ledger->spendForOrder( $order, Allocation::fromArray( $alloc ) );
		$order->update_meta_data( Checkout::META_ALLOC, wp_json_encode( Allocation::fromArray( $alloc )->toArray() ) );
		$order->update_meta_data( Checkout::META_SPENT, 'yes' );
		$order->save();
	};
	$rowFor = static function ( array $answer, string $code ) {
		foreach ( ! empty( $answer['ok'] ) ? $answer['balances'] : array() as $x ) {
			if ( $code === $x['currency'] ) {
				return $x;
			}
		}
		return null;
	};

	/* ------------------------------------------------------------------ */
	$section( 'Credit once per reference' );
	$check( 'test customer starts at 0 (no signup bonus)', '0.00' === $bal( $a ), $bal( $a ) );
	$r1 = drwallet_credit( array( 'user' => $a, 'amount' => '10.00', 'currency' => $cur, 'ref' => $ref( 'one' ) ) );
	$check( 'credit ok', ! empty( $r1['ok'] ), $r1 );
	if ( empty( $r1['ok'] ) ) {
		throw new RuntimeException( 'The first credit failed; the rest depends on it.' );
	}
	$check( 'first credit is not a duplicate', false === $r1['duplicate'], $r1 );
	$check( 'balance after = 10.00', '10.00' === $bal( $a ), $bal( $a ) );
	$r2 = drwallet_credit( array( 'user' => $a, 'amount' => '10.00', 'currency' => $cur, 'ref' => $ref( 'one' ) ) );
	$check( 'repeat = duplicate, same transaction', ! empty( $r2['duplicate'] ) && $r2['transaction_id'] === $r1['transaction_id'], $r2 );
	$check( 'repeat adds nothing', '10.00' === $bal( $a ), $bal( $a ) );
	$r3 = drwallet_credit( array( 'user' => $a, 'amount' => '11.00', 'currency' => $cur, 'ref' => $ref( 'one' ) ) );
	$check( 'same ref, other amount = ref_conflict', isset( $r3['error'] ) && 'ref_conflict' === $r3['error'], $r3 );
	$r3b = drwallet_credit( array( 'user' => $b, 'amount' => '10.00', 'currency' => $cur, 'ref' => $ref( 'one' ) ) );
	$check( 'same ref, other customer = ref_conflict', isset( $r3b['error'] ) && 'ref_conflict' === $r3b['error'], $r3b );
	if ( null !== $other ) {
		$r3c = drwallet_credit( array( 'user' => $a, 'amount' => '10.00', 'currency' => $other, 'ref' => $ref( 'one' ) ) );
		$check( 'same ref, other currency = ref_conflict', isset( $r3c['error'] ) && 'ref_conflict' === $r3c['error'], $r3c );
	} else {
		$skip( 'same ref, other currency', 'only one wallet currency on this site' );
	}
	$r4 = drwallet_credit( array( 'user' => $a, 'amount' => '10.00', 'currency' => $cur, 'ref' => strtoupper( $ref( 'one' ) ) ) );
	$check( 'ref is not case-sensitive (real DB)', ! empty( $r4['duplicate'] ), $r4 );
	$r5 = drwallet_credit( array( 'user' => $a, 'amount' => '1.00', 'currency' => $cur, 'ref' => 'has space' ) );
	$check( 'bad ref refused', isset( $r5['error'] ) && 'invalid_ref' === $r5['error'], $r5 );
	$r6 = drwallet_credit( array( 'user' => 'drw-selftest-' . $ts . 'a@example.invalid', 'amount' => '1.00', 'currency' => $cur, 'ref' => $ref( 'email' ) ) );
	$check( 'customer found by email', ! empty( $r6['ok'] ) && $a === $r6['user_id'], $r6 );
	$r6b = drwallet_credit( array( 'user' => array( 'phone' => $phone ), 'amount' => '4.00', 'currency' => $cur, 'ref' => $ref( 'phone' ) ) );
	if ( ! empty( $r6b['ok'] ) && $c !== $r6b['user_id'] ) {
		drwallet_credit_cancel( $ref( 'phone' ) ); // Landed on someone else: take it back at once.
		throw new RuntimeException( 'The phone credit matched another account (#' . $r6b['user_id'] . '); it was cancelled.' );
	}
	$check( 'customer found by billing phone', ! empty( $r6b['ok'] ) && $c === $r6b['user_id'], $r6b );
	$r7 = drwallet_credit( array( 'user' => 'nobody-' . $ts . '@example.invalid', 'amount' => '1.00', 'currency' => $cur, 'ref' => $ref( 'nobody' ) ) );
	$check( 'unknown customer = user_not_found', isset( $r7['error'] ) && 'user_not_found' === $r7['error'], $r7 );

	$row = $tx( $r1['transaction_id'] );
	$check( 'history line written (credit, cashback)', $isLine( $row, 'credit', 'wallet_cashback' ), $row );
	$check( 'history text names the reference', $row && false !== strpos( (string) $row['details'], $ref( 'one' ) ), $row ? $row['details'] : null );
	echo '   history text: ', $row ? $row['details'] : '-', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	$batch = $ledger->batch( (int) $r1['credit_id'] );
	$check( 'batch source platform_cashback', $batch && Ledger::PLATFORM_SOURCE === $batch['source'], $batch );
	$check( 'plugin expiry email muted by default', $batch && ! empty( $batch['expiry_notified_at'] ), $batch );
	$rn = drwallet_credit( array( 'user' => $b, 'amount' => '1.00', 'currency' => $cur, 'ref' => $ref( 'notify' ), 'notify' => true ) );
	$nb = ! empty( $rn['ok'] ) ? $ledger->batch( (int) $rn['credit_id'] ) : null;
	$check( 'notify:true keeps the plugin expiry email', $nb && empty( $nb['expiry_notified_at'] ), $nb );

	/* ------------------------------------------------------------------ */
	$section( 'Default life = setting' );
	$near = static function ( ?array $bt, int $d ) {
		if ( ! $bt || empty( $bt['expires_at'] ) ) {
			return false;
		}
		$diff = strtotime( (string) $bt['expires_at'] . ' UTC' ) - strtotime( (string) Expiry::expiresAt( (string) $bt['created_at'], $d ) . ' UTC' );
		return abs( $diff ) <= 2; // The two dates come from two clock readings.
	};
	$check( 'credit without expires_at uses the setting (' . $days . ' days)', $near( $batch, $days ), $batch );
	update_option( 'dr_wallet_platform_cashback_days', 7 );
	$r7d = drwallet_credit( array( 'user' => $b, 'amount' => '1.00', 'currency' => $cur, 'ref' => $ref( 'seven' ) ) );
	$b7  = ! empty( $r7d['ok'] ) ? $ledger->batch( (int) $r7d['credit_id'] ) : null;
	$check( 'changing the setting changes the life (7 days)', $near( $b7, 7 ), $b7 );
	if ( $hadDays ) {
		update_option( 'dr_wallet_platform_cashback_days', $originalDays );
	} else {
		delete_option( 'dr_wallet_platform_cashback_days' );
	}
	$given = gmdate( 'Y-m-d\TH:i:s\Z', time() + HOUR_IN_SECONDS );
	$r8    = drwallet_credit( array( 'user' => $a, 'amount' => '1.00', 'currency' => $cur, 'ref' => $ref( 'given' ), 'expires_at' => $given ) );
	$check( 'a date sent by the platform wins', ! empty( $r8['ok'] ) && $given === $r8['expires_at'], $r8 );

	/* ------------------------------------------------------------------ */
	$section( 'Read: credits and balance' );
	$list = drwallet_credits( $a );
	$refs = ! empty( $list['ok'] ) ? array_column( $list['credits'], 'ref' ) : array();
	$check( 'credits lists the open credits', in_array( $ref( 'one' ), $refs, true ) && in_array( $ref( 'given' ), $refs, true ), $list );
	$check( 'soonest expiry first', isset( $refs[0] ) && $ref( 'given' ) === $refs[0], $refs );
	$ra = $rowFor( drwallet_get_balance( $a ), $cur );
	$check( 'A: balance = cashback when only cashback (12.00)', $ra && '12.00' === $ra['balance'] && '12.00' === $ra['cashback'], $ra );
	echo '   display: ', $ra ? $ra['display'] : '-', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput

	// Customer C: ordinary balance + platform cashback (4.00, by phone) + the plugin's own order cashback.
	$ledger->credit( $c, $cur, '20', 'topup', array( 'idempotency_key' => 'drw-selftest-topup-' . $ts ) );
	$ledger->cashback( $fakeOrder( $c ), '3', $cur, 0 );
	$rc = $rowFor( drwallet_get_balance( $c ), $cur );
	$check( 'C: balance 27.00, cashback part 7.00 (platform 4 + order cashback 3)', $rc && '27.00' === $rc['balance'] && '7.00' === $rc['cashback'], $rc );

	/* ------------------------------------------------------------------ */
	$section( 'Purchases only (never withdrawn, never transferred)' );
	$check( 'A: withdrawable = 0 (all platform cashback)', '0.00' === $wd( $a ), $wd( $a ) );
	$check( 'C, order-cashback switch off: withdrawable 23.00 (top-up 20 + order cashback 3)', '23.00' === $wd( $c ), $wd( $c ) );
	$setFeatures( array( 'cashback_purchase_only' => true ) );
	$check( 'C, order-cashback switch on: withdrawable 20.00', '20.00' === $wd( $c ), $wd( $c ) );
	$setFeatures( array( 'cashback_purchase_only' => false ) );
	$min    = Money::fromNumeric( (string) get_option( 'dr_wallet_withdraw_min', '0' ) );
	$amount = $min->compare( Money::fromNumeric( '5' ) ) > 0 ? $min->toDecimalString( 2 ) : '5.00';
	foreach ( array(
		'withdrawal of cashback refused' => static function () use ( $ledger, $a, $cur, $ts, $amount ) {
			$ledger->requestWithdrawal( $a, $cur, $amount, array( 'idempotency_key' => 'drw-selftest-wd-' . $ts ) );
		},
		'transfer of cashback refused'   => static function () use ( $ledger, $a, $b, $cur, $ts ) {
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
	$check( 'nothing left the wallet', '12.00' === $bal( $a ), $bal( $a ) );
	if ( 0 === strpos( get_locale(), 'ar' ) ) {
		$en   = 'Platform cashback (for example review cashback) can only be spent on purchases: it cannot be withdrawn or transferred.';
		$note = __( 'Platform cashback (for example review cashback) can only be spent on purchases: it cannot be withdrawn or transferred.', 'dr-wallet' );
		$check( 'withdrawal form note is translated', $en !== $note, $note );
		echo '   note: ', $note, PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	} else {
		$skip( 'withdrawal form note translation', 'site language is ' . get_locale() . ' (check the My wallet page by eye)' );
	}

	/* ------------------------------------------------------------------ */
	$section( 'Cancelled order gives cashback back to the same credit (real order)' );
	$o1 = $newOrder( $a );
	$payFrom( $o1, (int) $r1['credit_id'], '4' );
	$check( 'order spent 4 from the credit', '8.00' === $bal( $a ), $bal( $a ) );
	Plugin::checkout()->reverse_for_order( (int) $o1->get_id() );
	$batch = $ledger->batch( (int) $r1['credit_id'] );
	$check( 'given back to the same credit (remaining 10, active)', $batch && 'active' === $batch['status'] && '10.00' === Money::fromDecimalString( (string) $batch['remaining'] )->toDecimalString( 2 ), $batch );
	$check( 'still purchase-only after the refund', '0.00' === $wd( $a ), $wd( $a ) );
	$fresh = wc_get_order( (int) $o1->get_id() );
	$check( 'reversal plan meta cleared', $fresh && '' === (string) $fresh->get_meta( Checkout::META_REVERSE_PLAN ), $fresh ? $fresh->get_meta( Checkout::META_REVERSE_PLAN ) : 'order gone' );

	/* ------------------------------------------------------------------ */
	$section( 'Cancel by reference' );
	$c1 = drwallet_credit_cancel( $ref( 'one' ) );
	$check( 'cancel removes the unspent part', ! empty( $c1['ok'] ) && '10.00' === $c1['removed'] && '0.00' === $c1['spent'], $c1 );
	$c2 = drwallet_credit_cancel( $ref( 'one' ) );
	$check( 'repeat cancel = duplicate', ! empty( $c2['duplicate'] ) && $c2['transaction_id'] === $c1['transaction_id'], $c2 );
	$crow = $tx( isset( $c1['transaction_id'] ) ? $c1['transaction_id'] : 0 );
	$check( 'cancel history line (debit, cashback_cancel)', $isLine( $crow, 'debit', 'wallet_cashback_cancel' ), $crow );
	$r9 = drwallet_credit( array( 'user' => $a, 'amount' => '10.00', 'currency' => $cur, 'ref' => $ref( 'one' ) ) );
	$check( 'a cancelled ref cannot be credited again', ! empty( $r9['duplicate'] ) && 'cancelled' === $r9['status'], $r9 );
	$r10  = drwallet_credit( array( 'user' => $a, 'amount' => '5.00', 'currency' => $cur, 'ref' => $ref( 'partial' ) ) );
	$fake = $fakeOrder( $a );
	$ledger->spendForOrder( $fake, Allocation::fromArray( array( 'order_currency' => $cur, 'lines' => array( array( 'batch_id' => (int) $r10['credit_id'], 'currency' => $cur, 'batch_amount' => '2', 'order_amount' => '2' ) ) ) ) );
	$pr = null;
	$lp = drwallet_credits( $a );
	foreach ( ! empty( $lp['ok'] ) ? $lp['credits'] : array() as $x ) {
		if ( $ref( 'partial' ) === $x['ref'] ) {
			$pr = $x;
		}
	}
	$check( 'credits shows remaining 3.00 of 5.00 after a partial spend', $pr && '3.00' === $pr['remaining'] && '5.00' === $pr['amount'], $pr );
	$c3 = drwallet_credit_cancel( $ref( 'partial' ) );
	$check( 'cancel after a partial spend: removed 3, spent 2', ! empty( $c3['ok'] ) && '3.00' === $c3['removed'] && '2.00' === $c3['spent'], $c3 );
	$back = $ledger->restoreToBatch( $fake, (int) $r10['credit_id'], '2' );
	$check( 'order cancelled after the platform cancel: removed again', 'cancelled' === $back['state'], $back );

	/* ------------------------------------------------------------------ */
	$section( 'Expiry on its date, with a history line (real expiry job, general expiry off)' );
	$soon = gmdate( 'Y-m-d\TH:i:s\Z', time() + 15 );
	$r11  = drwallet_credit( array( 'user' => $a, 'amount' => '7.00', 'currency' => $cur, 'ref' => $ref( 'expiry' ), 'expires_at' => $soon ) );
	$check( 'short credit added', ! empty( $r11['ok'] ), $r11 );
	$r12 = drwallet_credit( array( 'user' => $a, 'amount' => '3.00', 'currency' => $cur, 'ref' => $ref( 'late' ), 'expires_at' => $soon ) );
	if ( empty( $r12['ok'] ) ) {
		throw new RuntimeException( 'The second short credit failed: ' . wp_json_encode( $r12 ) );
	}
	$o3 = $newOrder( $a );
	$payFrom( $o3, (int) $r12['credit_id'], '3' );
	echo '   waiting for the expiry date (about 17 seconds)...', PHP_EOL;
	sleep( 17 );
	$setFeatures( array( 'expiry' => false ) );
	$run  = ( new Expiry( $ledger, $store ) )->run();
	$mine = null;
	foreach ( $run['expired'] as $e ) {
		if ( (int) $e['batch_id'] === (int) $r11['credit_id'] ) {
			$mine = $e;
		}
	}
	echo '   the expiry job expired ', count( $run['expired'] ), ' platform credit(s) on this site', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	$eb = $ledger->batch( (int) $r11['credit_id'] );
	$check( 'expired on its date (even with general expiry off)', null !== $mine || ( $eb && 'expired' === $eb['status'] ), $run );
	if ( $mine ) {
		$erow = $tx( $mine['transaction_id'] );
		$check( 'expiry history line names the reference', $isLine( $erow, 'debit', 'wallet_expired' ) && false !== strpos( (string) $erow['details'], $ref( 'expiry' ) ), $erow );
		echo '   expiry text: ', $erow ? $erow['details'] : '-', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	} else {
		$skip( 'expiry history line', 'the site\'s own hourly job expired it first' );
	}
	$c4 = drwallet_credit_cancel( $ref( 'expiry' ) );
	$check( 'cancel after expiry reports expired 7, removed 0', ! empty( $c4['ok'] ) && '7.00' === $c4['expired'] && '0.00' === $c4['removed'], $c4 );
	$used = $store->usageTotals( (int) $r11['credit_id'] );
	$check( 'usage totals (real SQL)', isset( $used['expiry'] ) && '7.00' === Money::fromDecimalString( (string) $used['expiry'] )->toDecimalString( 2 ), $used );
	Plugin::checkout()->reverse_for_order( (int) $o3->get_id() );
	$lb = $ledger->batch( (int) $r12['credit_id'] );
	$check( 'order cancelled after the credit\'s date: given back and expired at once', $lb && 'expired' === $lb['status'] && '0.00' === Money::fromDecimalString( (string) $lb['remaining'] )->toDecimalString( 2 ), $lb );
	$setFeatures( array( 'expiry' => Features::resolve( $original, 'expiry' ) ) );

	/* ------------------------------------------------------------------ */
	$section( 'Switch off = old behaviour' );
	$setFeatures( array( 'platform_cashback' => false, 'cashback_purchase_only' => false ) );
	$off = drwallet_credit( array( 'user' => $a, 'amount' => '1.00', 'currency' => $cur, 'ref' => $ref( 'off' ) ) );
	$check( 'off: credit answers feature_disabled', isset( $off['error'] ) && 'feature_disabled' === $off['error'], $off );
	$check( 'off: nothing purchase-only', array() === $ledger->purchaseOnlySources(), $ledger->purchaseOnlySources() );
	$check( 'off: C withdrawable = whole balance 27.00', '27.00' === $wd( $c ), $wd( $c ) );
	$o2 = $newOrder( $c );
	$payFrom( $o2, (int) $r6b['credit_id'], '2' );
	Plugin::checkout()->reverse_for_order( (int) $o2->get_id() );
	$refundBatch = null;
	foreach ( $store->activeBatches( $c, $cur, $ledger->now() ) as $x ) {
		if ( 'refund' === $x['source'] ) {
			$refundBatch = $x;
		}
	}
	$check( 'off: a cancelled order refunds as before (ordinary refund credit of 2.00)', $refundBatch && '2.00' === Money::fromDecimalString( (string) $refundBatch['amount'] )->toDecimalString( 2 ), $refundBatch );
} catch ( \Throwable $e ) {
	$check( 'run finished without an exception', false, get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
} finally {
	$restore();
	echo PHP_EOL, 'RESULT: ', $drw['pass'], ' passed, ', $drw['fail'], ' failed, ', $drw['skip'], ' skipped', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
}
