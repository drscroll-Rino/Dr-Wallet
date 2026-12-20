<?php
/**
 * Staging self-test for the connector functions (not shipped in the plugin zip).
 *
 * Run on a STAGING site only, as the site's file owner:
 *   wp --path=/path/to/wordpress eval-file staging-connector-test.php
 *
 * It creates two throw-away customers (drw_conntest_*), acts as the first administrator (the connector's service user),
 * turns on the switches it needs for the run, calls every connector function against the real database, then puts the
 * switches and settings back exactly as they were and deletes the customers. The original values are printed first so
 * they can be restored by hand if the process is killed. Ledger rows, audit rows and the test codes stay (append-only
 * history; the codes are disabled). Refuses to run unless the site URL contains "staging" (DRW_SELFTEST_FORCE=1 overrides).
 *
 * @package DrWallet
 */

use DrWallet\Features;
use DrWallet\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$drw   = array( 'pass' => 0, 'fail' => 0, 'skip' => 0 );
$check = static function ( string $name, bool $ok, $detail = '' ) use ( &$drw ) {
	$drw[ $ok ? 'pass' : 'fail' ]++;
	$line = ( $ok ? 'PASS ' : 'FAIL ' ) . $name;
	if ( ! $ok && '' !== $detail ) {
		$line .= '  -> ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) );
	}
	echo $line, PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
};
$skip = static function ( string $name, $why ) use ( &$drw ) {
	$drw['skip']++;
	echo 'SKIP ', $name, '  -> ', is_string( $why ) ? $why : wp_json_encode( $why, JSON_UNESCAPED_UNICODE ), PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
};
$section = static function ( string $t ) {
	echo PHP_EOL, '== ', $t, ' ==', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
};

if ( false === stripos( home_url(), 'staging' ) && '1' !== getenv( 'DRW_SELFTEST_FORCE' ) ) {
	echo 'Refusing to run: ', home_url(), ' does not look like a staging site.', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	exit( 1 );
}

$section( 'Plugin' );
$check( 'Dr Wallet booted', class_exists( Plugin::class ) && Plugin::ready() );
$check( 'connector functions exist', function_exists( 'drwallet_connector_status' ) && function_exists( 'drwallet_audit' ) );
if ( ! function_exists( 'drwallet_connector_status' ) || ! Plugin::ready() ) {
	echo 'Stopping: the plugin is not running or is too old.', PHP_EOL;
	exit( 1 );
}
echo 'Site: ', home_url(), ' | WP ', get_bloginfo( 'version' ), ' | WC ', defined( 'WC_VERSION' ) ? WC_VERSION : '?', ' | PHP ', PHP_VERSION, PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput

/* ---- What to restore ---- */
$opts = array( Features::OPTION, 'dr_wallet_connector_mode', 'dr_wallet_connector_mute_emails', 'dr_wallet_withdraw_mode', 'dr_wallet_withdraw_min', 'dr_wallet_order_gift_days', 'dr_wallet_cashback_rules', 'dr_wallet_cashback_rules_next', 'dr_wallet_bonus_offers', 'dr_wallet_bonus_offers_next' );
$orig = array();
foreach ( $opts as $o ) {
	$orig[ $o ] = array( false !== get_option( $o, false ), get_option( $o, null ) );
}
echo 'Original options: ', wp_json_encode( $orig ), PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput

$users    = array();
$restored = false;
$restore  = static function () use ( &$restored, &$users, $orig ) {
	if ( $restored ) {
		return;
	}
	$restored = true;
	foreach ( $orig as $o => $v ) {
		if ( $v[0] ) {
			update_option( $o, $v[1] );
		} else {
			delete_option( $o );
		}
	}
	// Only the refs this run made (each is md5(op|ref) and every test ref starts with conntest-<stamp>): real ones stay.
	foreach ( $GLOBALS['drw_test_refs'] ?? array() as $k ) {
		delete_option( $k );
	}
	foreach ( $GLOBALS['drw_test_offers'] ?? array() as $id ) { // A bonus offer left behind by an exception.
		try {
			drwallet_bonus_offer_delete( array( 'id' => $id, 'actor' => array( 'platform' => 'social', 'id' => 'selftest', 'name' => 'Connector self-test' ) ) );
		} catch ( \Throwable $e ) {
			echo 'bonus offer ', (int) $id, ' could not be removed: ', esc_html( $e->getMessage() ), PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}
	echo PHP_EOL, '== Cleanup ==', PHP_EOL;
	$same = true;
	foreach ( $orig as $o => $v ) {
		$same = $same && ( $v[0] ? get_option( $o ) == $v[1] : false === get_option( $o, false ) ); // phpcs:ignore WordPress.PHP.StrictComparisons
	}
	echo 'options restored: ', $same ? 'yes' : 'NO', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $u ) {
		wp_delete_user( $u );
	}
	echo 'test customers deleted: ', implode( ', ', $users ), PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
};
register_shutdown_function( $restore );

$setFeat = static function ( array $on ) {
	$v = get_option( Features::OPTION, array() );
	$v = is_array( $v ) ? $v : array();
	foreach ( $on as $k => $b ) {
		$v[ $k ] = $b;
	}
	update_option( Features::OPTION, $v );
};

/* ---- Service user and customers ---- */
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
if ( empty( $admins ) ) {
	echo 'Stopping: no administrator to act as the service user.', PHP_EOL;
	exit( 1 );
}
wp_set_current_user( (int) $admins[0] );
$setFeat( array( 'actions' => false ) ); // No signup bonus on the test customers.
$stamp = gmdate( 'YmdHis' ) . wp_rand( 100, 999 );
// Connector refs this run makes (only these are removed at the end; refs from real calls stay).
$GLOBALS['drw_test_refs'] = array( \DrWallet\Connector\Connector::REF_OPTION . md5( 'code_create|conntest-' . $stamp . '-code' ) );
foreach ( array( 'a', 'b' ) as $s ) {
	$id = wp_insert_user( array( 'user_login' => 'drw_conntest_' . $s . '_' . $stamp, 'user_email' => 'drw_conntest_' . $s . '_' . $stamp . '@example.invalid', 'user_pass' => wp_generate_password( 24 ), 'role' => 'customer' ) );
	if ( is_wp_error( $id ) ) {
		echo 'Stopping: could not create a test customer: ', $id->get_error_message(), PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
		exit( 1 );
	}
	$users[] = (int) $id;
}
list( $A, $B ) = $users;
$actor  = array( 'platform' => 'social', 'id' => 'selftest', 'name' => 'Connector self-test' );
$events = array();
add_action(
	'drwallet_event',
	static function ( $type, $data ) use ( &$events ) {
		$events[] = array( $type, $data );
	},
	10,
	2
);
$cur = \DrWallet\Currency::base();

try {
	$section( 'Switch off = nothing' );
	$setFeat( array( 'connector' => false ) );
	$st = drwallet_connector_status();
	$check( 'status works while off', ! empty( $st['ok'] ) && false === $st['connector'] && 'off' === $st['mode'], $st );
	$r = drwallet_wallet( $A );
	$check( 'off: wallet answers feature_disabled', 'feature_disabled' === ( $r['error'] ?? '' ), $r );
	$events = array();
	Plugin::ledger()->credit( $A, $cur, '1', 'admin', array( 'idempotency_key' => 'conntest:' . $stamp . ':off', 'actor_id' => get_current_user_id() ) );
	$check( 'off: no event is fired', empty( $events ), $events );

	$section( 'Read only' );
	$setFeat( array( 'connector' => true ) );
	update_option( 'dr_wallet_connector_mode', 'read' );
	$r = drwallet_adjust( array( 'user' => $A, 'op' => 'credit', 'amount' => '10', 'currency' => $cur, 'ref' => 'conntest-' . $stamp . '-1', 'actor' => $actor ) );
	$check( 'read mode refuses writes (read_only)', 'read_only' === ( $r['error'] ?? '' ), $r );
	$check( 'read mode reads', ! empty( drwallet_wallet( $A )['ok'] ) );

	$section( 'Wallet, adjust, history, totals' );
	update_option( 'dr_wallet_connector_mode', 'control' );
	$st = drwallet_connector_status();
	$check( 'status: control, can_write', 'control' === $st['mode'] && true === $st['can_write'], $st );
	$r = drwallet_adjust( array( 'user' => $A, 'op' => 'credit', 'amount' => '10', 'currency' => $cur, 'ref' => 'conntest-' . $stamp . '-1' ) );
	$check( 'no actor = invalid_actor', 'invalid_actor' === ( $r['error'] ?? '' ), $r );
	$events = array();
	$r      = drwallet_adjust( array( 'user' => $A, 'op' => 'credit', 'amount' => '10', 'currency' => $cur, 'reason' => 'self-test', 'ref' => 'conntest-' . $stamp . '-1', 'actor' => $actor ) );
	$check( 'credit 10', ! empty( $r['ok'] ) && false === $r['duplicate'] && '11.00' === $r['balance'], $r );
	$types = array_column( $events, 0 );
	$check( 'events: transaction.created, wallet.adjusted, balance.changed', in_array( 'transaction.created', $types, true ) && in_array( 'wallet.adjusted', $types, true ) && in_array( 'balance.changed', $types, true ), $types );
	$tx = null;
	foreach ( $events as $e ) {
		if ( 'transaction.created' === $e[0] ) {
			$tx = $e[1];
		}
	}
	$check( 'transaction event: type admin_credit, amount 10.00', $tx && 'admin_credit' === $tx['type'] && '10.00' === $tx['amount'] && $A === $tx['user_id'], $tx );
	$r2 = drwallet_adjust( array( 'user' => $A, 'op' => 'credit', 'amount' => '10', 'currency' => $cur, 'ref' => 'conntest-' . $stamp . '-1', 'actor' => $actor ) );
	$check( 'same ref again = duplicate, nothing added', ! empty( $r2['ok'] ) && true === $r2['duplicate'] && '11.00' === $r2['balance'], $r2 );
	$r3 = drwallet_adjust( array( 'user' => $A, 'op' => 'credit', 'amount' => '11', 'currency' => $cur, 'ref' => 'conntest-' . $stamp . '-1', 'actor' => $actor ) );
	$check( 'same ref, other amount = ref_conflict', 'ref_conflict' === ( $r3['error'] ?? '' ), $r3 );
	$r = drwallet_adjust( array( 'user' => $A, 'op' => 'debit', 'amount' => '3', 'currency' => $cur, 'ref' => 'conntest-' . $stamp . '-2', 'actor' => $actor ) );
	$check( 'debit 3', ! empty( $r['ok'] ) && '8.00' === $r['balance'], $r );
	$r = drwallet_adjust( array( 'user' => $A, 'op' => 'debit', 'amount' => '500', 'currency' => $cur, 'ref' => 'conntest-' . $stamp . '-3', 'actor' => $actor ) );
	$check( 'debit too much = insufficient_balance', 'insufficient_balance' === ( $r['error'] ?? '' ), $r );
	$w = drwallet_wallet( array( 'email' => get_userdata( $A )->user_email ) );
	$check( 'wallet by email: balance 8.00', ! empty( $w['ok'] ) && '8.00' === $w['balances'][ $cur ]['balance'], $w );
	$t = drwallet_transactions( array( 'user' => $A, 'limit' => 2 ) );
	$check( 'history: newest first, debit then credit', ! empty( $t['ok'] ) && 'admin_debit' === $t['items'][0]['type'] && 'admin_credit' === $t['items'][1]['type'], $t );
	$check( 'history: next_cursor when there is more', ! empty( $t['next_cursor'] ), $t );
	$t2 = drwallet_transactions( array( 'user' => $A, 'cursor' => $t['next_cursor'], 'limit' => 5 ) );
	$check( 'history: second page holds older rows', ! empty( $t2['ok'] ) && ! empty( $t2['items'] ) && $t2['items'][0]['id'] < $t['next_cursor'], $t2 );
	$check( 'history dates are ISO UTC', (bool) preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $t['items'][0]['created_at'] ), $t['items'][0] );
	$g = drwallet_transactions( array( 'limit' => 3 ) );
	$check( 'all customers history', ! empty( $g['ok'] ) && count( $g['items'] ) >= 1, $g );
	$tot = drwallet_totals();
	$check( 'totals', ! empty( $tot['ok'] ) && isset( $tot['currencies'][ $cur ]['balance'] ) && $tot['wallets_with_balance'] >= 1, $tot );
	$l = drwallet_wallets( array( 'q' => 'drw_conntest_a_' . $stamp ) );
	$check( 'wallets list finds the customer', ! empty( $l['ok'] ) && 1 === (int) $l['total'] && $A === $l['items'][0]['user_id'], $l );
	$au = drwallet_audit( array( 'user' => $A, 'action' => 'admin_debit', 'limit' => 1 ) );
	$check( 'audit row names the Social person (via)', ! empty( $au['ok'] ) && 'social:selftest Connector self-test' === ( $au['items'][0]['via'] ?? '' ), $au );

	$section( 'Codes' );
	$c = drwallet_code_create( array( 'type' => 'wallet_credit', 'value' => '5', 'currency' => $cur, 'max_uses' => 1, 'name' => 'conntest ' . $stamp, 'ref' => 'conntest-' . $stamp . '-code', 'actor' => $actor ) );
	$check( 'create a wallet-credit code', ! empty( $c['ok'] ) && 1 === count( $c['items'] ) && '' !== (string) $c['items'][0]['code'], $c );
	$c2 = drwallet_code_create( array( 'type' => 'wallet_credit', 'value' => '5', 'currency' => $cur, 'max_uses' => 1, 'name' => 'conntest ' . $stamp, 'ref' => 'conntest-' . $stamp . '-code', 'actor' => $actor ) );
	$check( 'same ref = duplicate, ids only (no code)', ! empty( $c2['ok'] ) && true === $c2['duplicate'] && $c2['ids'] === $c['ids'] && empty( $c2['items'] ), $c2 );
	$bad = drwallet_code_create( array( 'type' => 'wallet_credit', 'value' => '0', 'currency' => $cur, 'actor' => $actor ) );
	$check( 'invalid code = invalid_input', 'invalid_input' === ( $bad['error'] ?? '' ), $bad );
	$plain = $c['items'][0]['code'] ?? '';
	$events = array();
	$rd = drwallet_redeem_code( array( 'user' => $B, 'code' => $plain, 'actor' => $actor ) );
	$check( 'customer B redeems it: +5', ! empty( $rd['ok'] ) && 'wallet_credit' === $rd['kind'] && '5.00' === $rd['amount'], $rd );
	$check( 'event code.used', in_array( 'code.used', array_column( $events, 0 ), true ), array_column( $events, 0 ) );
	$rd2 = drwallet_redeem_code( array( 'user' => $B, 'code' => $plain, 'actor' => $actor ) );
	// The connector always names a used code (the website's message follows the code_used_notice switch).
	$check( 'used code again = already_redeemed', 'already_redeemed' === ( $rd2['error'] ?? '' ), $rd2 );
	$cd = drwallet_code( $c['ids'][0] ?? 0 );
	$check( 'code detail: 1 use', ! empty( $cd['ok'] ) && 1 === $cd['summary']['uses'], $cd );
	$cs = drwallet_code_status( array( 'id' => $c['ids'][0] ?? 0, 'enable' => false, 'actor' => $actor ) );
	$check( 'disable the code', ! empty( $cs['ok'] ), $cs );
	$cl = drwallet_codes( array( 'search' => 'conntest ' . $stamp ) );
	$check( 'codes list', ! empty( $cl['ok'] ) && $cl['total'] >= 1, $cl );
	$setFeat( array( 'codes_customers' => true ) );
	$ce = drwallet_code_create( array( 'type' => 'wallet_credit', 'value' => '1', 'currency' => $cur, 'max_uses' => 1, 'customers_mode' => 'each', 'customers' => array( $A, $B ), 'name' => 'conntest each ' . $stamp, 'actor' => $actor ) );
	$check( 'a code for each customer', ! empty( $ce['ok'] ) && 2 === count( $ce['items'] ) && $A === $ce['items'][0]['user_id'], $ce );
	$x = drwallet_redeem_code( array( 'user' => $B, 'code' => $ce['items'][0]['code'] ?? '', 'actor' => $actor ) );
	$check( "B cannot use A's code", 'invalid_code' === ( $x['error'] ?? '' ), $x );
	foreach ( (array) ( $ce['ids'] ?? array() ) as $cid ) {
		drwallet_code_status( array( 'id' => $cid, 'enable' => false, 'actor' => $actor ) );
	}

	$setFeat( array( 'code_period_limit' => true ) );
	$pc = drwallet_code_create( array( 'type' => 'wallet_credit', 'value' => '1', 'currency' => $cur, 'max_uses' => 0, 'rules' => array( 'period' => 'day', 'period_uses' => 1 ), 'name' => 'conntest period ' . $stamp, 'actor' => $actor ) );
	$p1 = drwallet_redeem_code( array( 'user' => $A, 'code' => $pc['items'][0]['code'] ?? '', 'actor' => $actor ) );
	$p2 = drwallet_redeem_code( array( 'user' => $B, 'code' => $pc['items'][0]['code'] ?? '', 'actor' => $actor ) );
	$check( '1 use a day: first works, second = period_limit with available_at', ! empty( $p1['ok'] ) && 'period_limit' === ( $p2['error'] ?? '' ) && ! empty( $p2['available_at'] ), array( $p1, $p2 ) );
	foreach ( (array) ( $pc['ids'] ?? array() ) as $cid ) {
		drwallet_code_status( array( 'id' => $cid, 'enable' => false, 'actor' => $actor ) );
	}

	$section( 'Frozen wallets' );
	$setFeat( array( 'code_guard' => true ) );
	$fz = drwallet_wallet_freeze( array( 'user' => $B, 'note' => 'self-test', 'actor' => $actor ) );
	$check( 'freeze a wallet', ! empty( $fz['ok'] ) && ! empty( drwallet_wallet( $B )['frozen'] ), $fz );
	$fr = drwallet_redeem_code( array( 'user' => $B, 'code' => 'AAAA-BBBB', 'actor' => $actor ) );
	$check( 'a frozen wallet redeems nothing (wallet_frozen)', 'wallet_frozen' === ( $fr['error'] ?? '' ), $fr );
	$check( 'listed as frozen', in_array( $B, array_column( drwallet_frozen_wallets()['items'] ?? array(), 'user_id' ), true ) );
	$un0 = drwallet_wallet_unfreeze( array( 'user' => $B, 'actor' => $actor ) );
	$check( 'unfreeze needs a review note', 'invalid_input' === ( $un0['error'] ?? '' ), $un0 );
	$un = drwallet_wallet_unfreeze( array( 'user' => $B, 'note' => 'reviewed by self-test', 'actor' => $actor ) );
	$check( 'unfreeze after review', ! empty( $un['ok'] ) && null === drwallet_wallet( $B )['frozen'], $un );
	$setFeat( array( 'code_guard' => false ) );

	$section( 'Withdrawals' );
	$setFeat( array( 'withdrawals' => true ) );
	update_option( 'dr_wallet_withdraw_mode', 'all' );
	update_option( 'dr_wallet_withdraw_min', '0' );
	$before = drwallet_wallet( $A )['balances'][ $cur ]['balance'] ?? '';
	$wr     = drwallet_withdrawal_request( array( 'user' => $A, 'amount' => '2', 'currency' => $cur, 'note' => 'self-test', 'ref' => 'conntest-' . $stamp . '-wd', 'actor' => $actor ) );
	$check( 'withdrawal request for A', ! empty( $wr['ok'] ) && 'pending' === $wr['status'], $wr );
	$wl = drwallet_withdrawals( array( 'status' => 'pending' ) );
	$check( 'pending list holds it', ! empty( $wl['ok'] ) && in_array( $wr['id'] ?? 0, array_column( $wl['items'], 'id' ), true ), $wl );
	$held = drwallet_wallet( $A )['balances'][ $cur ]['balance'] ?? '';
	$check( 'request: the amount is held', '' !== $before && (float) $before - 2 === (float) $held, array( 'before' => $before, 'held' => $held ) );
	$wd = drwallet_withdrawal_decide( array( 'id' => $wr['id'] ?? 0, 'decision' => 'reject', 'note' => 'self-test', 'actor' => $actor ) );
	$after = drwallet_wallet( $A )['balances'][ $cur ]['balance'] ?? '';
	$check( 'reject: money back', ! empty( $wd['ok'] ) && 'rejected' === $wd['status'] && $before === $after, array( $wd, 'before' => $before, 'after' => $after ) );

	$section( 'Settings' );
	$s = drwallet_settings();
	$check( 'read settings', ! empty( $s['ok'] ) && isset( $s['settings']['order_gift_days'] ), $s['error'] ?? '' );
	$days = (int) ( $s['settings']['order_gift_days'] ?? 10 );
	$u    = drwallet_settings_update( array( 'changes' => array( 'order_gift_days' => (string) ( $days + 1 ) ), 'actor' => $actor ) );
	$check( 'change one setting', ! empty( $u['ok'] ) && in_array( 'dr_wallet_order_gift_days', $u['changed'], true ) && $days + 1 === (int) get_option( 'dr_wallet_order_gift_days' ), $u );
	$u2 = drwallet_settings_update( array( 'changes' => array( 'order_gift_days' => 'abc' ), 'actor' => $actor ) );
	$check( 'invalid value: nothing saved', 'invalid_input' === ( $u2['error'] ?? '' ) && $days + 1 === (int) get_option( 'dr_wallet_order_gift_days' ), $u2 );
	$u3 = drwallet_settings_update( array( 'changes' => array( 'no_such_field' => '1' ), 'actor' => $actor ) );
	$check( 'unknown field refused', 'invalid_input' === ( $u3['error'] ?? '' ), $u3 );

	$section( 'Cashback rules and code cashback' );
	$setFeat( array( 'code_cashback' => true ) );
	$cats = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 1, 'fields' => 'ids' ) );
	$cr   = drwallet_cashback_rule_save( array( 'name' => 'conntest ' . $stamp, 'categories' => is_array( $cats ) ? $cats : array(), 'kind' => 'percent', 'value' => '10', 'max' => '50', 'days' => 30, 'until' => gmdate( 'Y-m-d', time() + 90 * DAY_IN_SECONDS ), 'actor' => $actor ) );
	$check( 'save a cashback rule', ! empty( $cr['ok'] ) && $cr['rule']['id'] > 0, $cr );
	$crf = drwallet_cashback_rule_save( array( 'name' => 'conntest filters ' . $stamp, 'kind' => 'fixed_order', 'value' => '5', 'per_customer' => 1, 'period' => 'day', 'period_uses' => 10, 'rules' => array( 'apply_to' => 'categories', 'ids' => is_array( $cats ) ? $cats : array(), 'target' => 'cart', 'min_amount' => '20', 'order_rule' => 'nth_order', 'nth' => 1 ), 'actor' => $actor ) );
	$check( 'a cashback rule with filters (category, minimum, first order, caps)', ! empty( $crf['ok'] ) && 'categories' === $crf['rule']['rules']['apply_to'] && 1 === $crf['rule']['rules']['nth'] && 'day' === $crf['rule']['period'], $crf );
	if ( ! empty( $crf['rule']['id'] ) ) {
		drwallet_cashback_rule_delete( array( 'id' => $crf['rule']['id'], 'actor' => $actor ) );
	}
	$crBad = drwallet_cashback_rule_save( array( 'name' => '', 'value' => '0', 'actor' => $actor ) );
	$check( 'invalid rule = invalid_input', 'invalid_input' === ( $crBad['error'] ?? '' ), $crBad );
	$crl = drwallet_cashback_rules();
	$check( 'list cashback rules', ! empty( $crl['ok'] ) && in_array( $cr['rule']['id'] ?? 0, array_column( $crl['items'], 'id' ), true ), $crl );
	$crs = drwallet_cashback_rule_status( array( 'id' => $cr['rule']['id'] ?? 0, 'enable' => false, 'actor' => $actor ) );
	$check( 'disable a cashback rule', ! empty( $crs['ok'] ) && false === $crs['rule']['enabled'], $crs );
	$crd = drwallet_cashback_rule_delete( array( 'id' => $cr['rule']['id'] ?? 0, 'actor' => $actor ) );
	$check( 'delete a cashback rule', ! empty( $crd['ok'] ), $crd );
	$cc = drwallet_code_create( array( 'type' => 'cart_discount', 'value' => '', 'max_uses' => 1, 'name' => 'conntest cb ' . $stamp, 'rules' => array( 'cashback_kind' => 'percent', 'cashback_value' => '5', 'cashback_max' => '20', 'cashback_days' => 14 ), 'actor' => $actor ) );
	$check( 'a cashback-only discount code', ! empty( $cc['ok'] ) && 'percent' === ( drwallet_code( $cc['ids'][0] ?? 0 )['code']['rules']['cashback_kind'] ?? '' ), $cc );
	foreach ( (array) ( $cc['ids'] ?? array() ) as $cid ) {
		drwallet_code_status( array( 'id' => $cid, 'enable' => false, 'actor' => $actor ) );
	}

	$section( 'Bonus games (real orders, emails muted)' );
	$prods = array();
	foreach ( wc_get_products( array( 'status' => 'publish', 'type' => 'simple', 'stock_status' => 'instock', 'limit' => 30, 'orderby' => 'ID', 'order' => 'DESC' ) ) as $p ) {
		if ( $p->is_purchasable() && (float) $p->get_price() > 0 && ( ! $p->managing_stock() || (int) $p->get_stock_quantity() >= 3 ) ) {
			$prods[] = $p;
		}
	}
	if ( count( $prods ) < 3 ) {
		$skip( 'bonus games', 'fewer than 3 simple games in stock with a price' );
	} else {
		add_filter( 'pre_wp_mail', '__return_false' ); // No order emails from the test orders.
		list( $buy, $g1, $g2 ) = $prods;
		$stockOf = static function ( $p ) {
			$p = wc_get_product( $p->get_id() );
			return $p->managing_stock() ? (int) $p->get_stock_quantity() : null;
		};
		$before = array( $stockOf( $buy ), $stockOf( $g1 ), $stockOf( $g2 ) );
		$bonusLines = static function ( int $oid ) {
			$out = array();
			foreach ( wc_get_order( $oid )->get_items() as $it ) {
				if ( '' !== (string) $it->get_meta( \DrWallet\BonusGames::ITEM_FOR ) ) {
					$out[] = array( 'product' => (int) $it->get_product_id(), 'qty' => (int) $it->get_quantity(), 'total' => (float) $it->get_total(), 'reduced' => (int) $it->get_meta( '_reduced_stock' ) );
				}
			}
			return $out;
		};
		$orders = array();
		$bonus  = new \DrWallet\BonusGames();
		$bo = drwallet_bonus_offer_save( array( 'name' => 'conntest bonus ' . $stamp, 'products' => array( $buy->get_id() ), 'mode' => 'fixed', 'gift_products' => array( $g1->get_id() ), 'actor' => $actor ) );
		$check( 'save a fixed bonus offer', ! empty( $bo['ok'] ) && $bo['offer']['id'] > 0, $bo );
		if ( ! empty( $bo['offer']['id'] ) ) {
			$GLOBALS['drw_test_offers'] = array( (int) $bo['offer']['id'] ); // Removed at the end if the test stops early.
		}
		$bad = drwallet_bonus_offer_save( array( 'name' => 'x', 'products' => array( $buy->get_id() ), 'mode' => 'choose', 'gift_products' => array( $g1->get_id() ), 'actor' => $actor ) );
		$check( 'choose with one game = invalid_input', 'invalid_input' === ( $bad['error'] ?? '' ), $bad );
		$check( 'the game has the offer', ( \DrWallet\BonusGames::offerFor( $buy->get_id(), 0 )['id'] ?? 0 ) === ( $bo['offer']['id'] ?? -1 ) );
		$o1 = wc_create_order( array( 'customer_id' => $A ) );
		$o1->add_product( $buy, 2 );
		$o1->calculate_totals();
		$o1->save();
		$orders[] = $o1->get_id();
		$total1   = (float) $o1->get_total();
		$bonus->add_to_order( wc_get_order( $o1->get_id() ) );
		$l = $bonusLines( $o1->get_id() );
		$check( 'fixed: one free line, price 0 (max 1)', 1 === count( $l ) && $g1->get_id() === $l[0]['product'] && 1 === $l[0]['qty'] && 0.0 === $l[0]['total'], $l );
		$check( 'order total unchanged', abs( (float) wc_get_order( $o1->get_id() )->get_total() - $total1 ) < 0.001 );
		drwallet_bonus_offer_save( array( 'id' => $bo['offer']['id'], 'name' => 'conntest bonus ' . $stamp, 'products' => array( $buy->get_id() ), 'mode' => 'fixed', 'gift_products' => array( $g1->get_id() ), 'max' => 2, 'actor' => $actor ) );
		$bonus->add_to_order( wc_get_order( $o1->get_id() ) );
		$l = $bonusLines( $o1->get_id() );
		$check( 'run again with max 2: rebuilt, one line of 2', 1 === count( $l ) && 2 === $l[0]['qty'], $l );

		drwallet_bonus_offer_save( array( 'id' => $bo['offer']['id'], 'name' => 'conntest bonus ' . $stamp, 'products' => array( $buy->get_id() ), 'mode' => 'random', 'gift_products' => array( $g1->get_id(), $g2->get_id() ), 'actor' => $actor ) );
		$o2 = wc_create_order( array( 'customer_id' => $A ) );
		$o2->add_product( $buy, 1 );
		$o2->calculate_totals();
		$o2->save();
		$orders[] = $o2->get_id();
		$bonus->add_to_order( wc_get_order( $o2->get_id() ) );
		$check( 'random: nothing before payment, kept for later', array() === $bonusLines( $o2->get_id() ) && '' !== (string) wc_get_order( $o2->get_id() )->get_meta( \DrWallet\BonusGames::ORDER_PENDING ) );
		wc_get_order( $o2->get_id() )->update_status( 'processing' );
		$bonus->reveal( $o2->get_id() ); // Also runs from the status hook when the switch was on at load; the second run finds nothing.
		$l = $bonusLines( $o2->get_id() );
		$check( 'random: one free game after payment', 1 === count( $l ) && in_array( $l[0]['product'], array( $g1->get_id(), $g2->get_id() ), true ), $l );
		$picked = 1 === count( $l ) ? ( $l[0]['product'] === $g1->get_id() ? $g1 : $g2 ) : null;
		if ( $picked && null !== $stockOf( $picked ) ) {
			$check( 'random: its stock was reduced', 1 === $l[0]['reduced'], $l );
		}
		$check( 'random: no second pick', '' === (string) wc_get_order( $o2->get_id() )->get_meta( \DrWallet\BonusGames::ORDER_PENDING ) );

		$o3 = wc_create_order( array( 'customer_id' => $A ) );
		$o3->add_product( $buy, 1 );
		foreach ( $o3->get_items() as $it ) {
			$it->add_meta_data( \DrWallet\Codes\BuyAsGift::ITEM_META, array( 'mode' => 'self' ), true );
			$it->save();
		}
		$o3->save();
		$orders[] = $o3->get_id();
		$bonus->add_to_order( wc_get_order( $o3->get_id() ) );
		$check( 'a gift line gets no free game', array() === $bonusLines( $o3->get_id() ) && '' === (string) wc_get_order( $o3->get_id() )->get_meta( \DrWallet\BonusGames::ORDER_PENDING ) );

		$bs = drwallet_bonus_offer_status( array( 'id' => $bo['offer']['id'], 'enable' => false, 'actor' => $actor ) );
		$check( 'disable the offer: the game has none', ! empty( $bs['ok'] ) && null === \DrWallet\BonusGames::offerFor( $buy->get_id(), 0 ), $bs );
		$bl = drwallet_bonus_offers();
		$check( 'list offers', ! empty( $bl['ok'] ) && in_array( $bo['offer']['id'], array_column( $bl['items'], 'id' ), true ), $bl );
		$bd = drwallet_bonus_offer_delete( array( 'id' => $bo['offer']['id'], 'actor' => $actor ) );
		$check( 'delete the offer', ! empty( $bd['ok'] ), $bd );
		$GLOBALS['drw_test_offers'] = array();

		foreach ( $orders as $oid ) {
			$o = wc_get_order( $oid );
			if ( $o && $o->has_status( 'processing' ) ) {
				$o->update_status( 'cancelled' ); // Gives the stock back.
			}
			if ( $o ) {
				$o->delete( true );
			}
		}
		$check( 'stock back as before', array( $stockOf( $buy ), $stockOf( $g1 ), $stockOf( $g2 ) ) === $before, array( $before, array( $stockOf( $buy ), $stockOf( $g1 ), $stockOf( $g2 ) ) ) );
		echo 'test orders deleted: ', implode( ', ', $orders ), PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
		remove_filter( 'pre_wp_mail', '__return_false' );
	}

	$section( 'Rules, order gifts' );
	$rl = drwallet_rules();
	$check( 'rules list', ! empty( $rl['ok'] ), $rl );
	$og = drwallet_order_gifts( $A );
	$check( 'order gifts of a customer', ! empty( $og['ok'] ) && is_array( $og['items'] ), $og );
	$setFeat( array( 'order_gift' => true ) ); // On, so the refusal is about the order, not the switch.
	$ns = drwallet_order_gift_send( array( 'user' => $A, 'order_id' => 999999999, 'accept_warning' => true, 'actor' => $actor ) );
	$check( 'gift of an order that is not theirs = not_found', 'not_found' === ( $ns['error'] ?? '' ), $ns );
} catch ( \Throwable $e ) {
	$check( 'no exception escaped', false, get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
}

$restore();
echo PHP_EOL, 'RESULT: ', $drw['pass'], ' passed, ', $drw['fail'], ' failed, ', $drw['skip'], ' skipped', PHP_EOL; // phpcs:ignore WordPress.Security.EscapeOutput
