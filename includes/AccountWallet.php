<?php
/**
 * My Account > My wallet: balances per currency with expiry dates, the customer's transactions, their withdrawal
 * requests, and (only where WithdrawGate allows it) a withdrawal request form.
 *
 * The amounts come from the same readers as the REST API (BalanceView, TransactionView), so the page and the app
 * always agree. Every write goes through Ledger::requestWithdrawal (held, idempotent, audited).
 *
 * @package DrWallet
 */

namespace DrWallet;

use DrWallet\Api\BalanceView;
use DrWallet\Api\TransactionView;

final class AccountWallet {

	const ENDPOINT = 'dr-wallet-wallet';
	const ACTION   = 'dr_wallet_withdraw';
	const NONCE    = 'dr_wallet_withdraw_nonce';
	const OPTION   = 'dr_wallet_account_wallet_flushed';

	/** @var Ledger */
	private $ledger;
	/** @var BatchStore */
	private $store;
	/** @var Api\TransactionReader */
	private $tx;
	/** @var WpdbWithdrawalReader */
	private $withdrawals;

	public function __construct( Ledger $ledger, BatchStore $store, Api\TransactionReader $tx, WpdbWithdrawalReader $withdrawals ) {
		$this->ledger      = $ledger;
		$this->store       = $store;
		$this->tx          = $tx;
		$this->withdrawals = $withdrawals;
	}

	public function register(): void {
		add_action( 'init', array( $this, 'add_endpoint' ) );
		add_filter( 'query_vars', array( $this, 'query_vars' ), 0 );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_item' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'render' ) );
		// Handled on the front end (template_redirect): wc_add_notice() is not loaded on admin-post.php.
		add_action( 'template_redirect', array( $this, 'maybe_handle_withdraw' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_style' ) );
	}

	public function add_endpoint(): void {
		add_rewrite_endpoint( self::ENDPOINT, EP_ROOT | EP_PAGES );
		if ( '1' !== get_option( self::OPTION, '' ) ) {
			flush_rewrite_rules( false ); // Once, so the new endpoint resolves without visiting Permalinks.
			update_option( self::OPTION, '1' );
		}
	}

	/** @param array $vars Query vars. */
	public function query_vars( $vars ) {
		$vars[] = self::ENDPOINT;
		return $vars;
	}

	/** @param array $items My Account menu. */
	public function menu_item( $items ) {
		if ( ! is_user_logged_in() || ! Features::enabled( 'wallet_page' ) ) {
			return $items;
		}
		$new = array();
		foreach ( $items as $k => $label ) {
			if ( 'customer-logout' === $k ) {
				$new[ self::ENDPOINT ] = __( 'My wallet', 'dr-wallet' );
			}
			$new[ $k ] = $label;
		}
		if ( ! isset( $new[ self::ENDPOINT ] ) ) {
			$new[ self::ENDPOINT ] = __( 'My wallet', 'dr-wallet' );
		}
		return $new;
	}

	public function render(): void {
		$uid = get_current_user_id();
		if ( ! is_user_logged_in() || ! Features::enabled( 'wallet_page' ) ) {
			echo '<p>' . esc_html__( 'The wallet page is not available.', 'dr-wallet' ) . '</p>';
			return;
		}
		if ( WalletFreeze::isFrozen( $uid ) ) {
			echo '<div class="woocommerce-error" role="alert">' . esc_html__( 'Your wallet is frozen for a review after repeated wrong codes. You cannot use it or its balance until our team reviews it. Contact us; only our team can unfreeze it.', 'dr-wallet' ) . '</div>';
			return;
		}
		$now      = gmdate( 'Y-m-d H:i:s' );
		$balance  = BalanceView::build( $uid, $this->store->activeBatches( $uid, null, $now ), $now );
		$cur      = $balance['currencies'];
		if ( Features::enabled( 'account_design' ) ) {
			$this->render_modern( $uid, $balance );
			return;
		}

		echo '<h2>' . esc_html__( 'My wallet', 'dr-wallet' ) . '</h2>';
		echo '<div class="dr-wallet-balances">';
		foreach ( $cur as $code => $b ) {
			printf(
				'<div class="dr-wallet-balance"><strong>%s</strong> %s</div>',
				esc_html( $code ),
				esc_html( $b['display'] )
			);
		}
		echo '</div>';

		$this->batches_table( $cur );
		$this->withdraw_form( $uid, $cur );
		$this->withdrawals_table( $uid );
		$this->transactions_table( $uid );
	}

	/** @param array $cur BalanceView currencies. */
	private function batches_table( array $cur ): void {
		$rows = '';
		foreach ( $cur as $code => $b ) {
			foreach ( $b['batches'] as $batch ) {
				$rows .= '<tr><td>' . esc_html( $code ) . '</td><td>' . esc_html( $batch['display'] ) . '</td><td>' . esc_html( self::date( $batch['expires_at'] ) ) . '</td></tr>';
			}
		}
		echo '<h3>' . esc_html__( 'Balance by expiry', 'dr-wallet' ) . '</h3>';
		if ( '' === $rows ) {
			echo '<p>' . esc_html__( 'Nothing here yet.', 'dr-wallet' ) . '</p>';
			return;
		}
		echo '<table class="shop_table"><thead><tr><th>' . esc_html__( 'Currency', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Amount', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Expires', 'dr-wallet' ) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';
	}

	/** @param array $cur BalanceView currencies. */
	private function withdraw_form( int $uid, array $cur ): void {
		if ( ! WithdrawGate::currentUserCan( $uid ) ) {
			return;
		}
		$codes        = array();
		$purchaseOnly = array() !== $this->ledger->purchaseOnlySources();
		foreach ( $cur as $code => $b ) {
			$available = $purchaseOnly ? $this->ledger->withdrawableBalance( $uid, $code ) : Money::fromDecimalString( (string) $b['total'] );
			if ( $available->isPositive() ) {
				$codes[] = $code;
			}
		}
		echo '<h3>' . esc_html__( 'Request a withdrawal', 'dr-wallet' ) . '</h3>';
		if ( $purchaseOnly ) {
			$all = in_array( 'cashback', $this->ledger->purchaseOnlySources(), true ); // Order cashback is locked too.
			echo '<p class="description">' . esc_html(
				$all
					? __( 'Cashback can only be spent on purchases: it cannot be withdrawn or transferred.', 'dr-wallet' )
					: __( 'Platform cashback (for example review cashback) can only be spent on purchases: it cannot be withdrawn or transferred.', 'dr-wallet' )
			) . '</p>';
		}
		if ( empty( $codes ) ) {
			echo '<p>' . esc_html__( 'You have no balance to withdraw.', 'dr-wallet' ) . '</p>';
			return;
		}
		$min = Settings::withdraw_min();
		echo '<form method="post" action="' . esc_url( wc_get_account_endpoint_url( self::ENDPOINT ) ) . '" class="dr-wallet-withdraw">';
		wp_nonce_field( self::ACTION, self::NONCE );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		echo '<input type="hidden" name="token" value="' . esc_attr( wp_generate_uuid4() ) . '" />';
		echo '<p><label>' . esc_html__( 'Currency', 'dr-wallet' ) . ' <select name="currency">';
		foreach ( $codes as $code ) {
			echo '<option value="' . esc_attr( $code ) . '">' . esc_html( $code ) . '</option>';
		}
		echo '</select></label> <label>' . esc_html__( 'Amount', 'dr-wallet' ) . ' <input type="text" name="amount" inputmode="decimal" /></label></p>';
		/* translators: %s: minimum withdrawal amount. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Minimum: %s. The amount is held until the store reviews the request.', 'dr-wallet' ), $min ) ) . '</p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Request withdrawal', 'dr-wallet' ) . '</button></p></form>';
	}

	private function withdrawals_table( int $uid ): void {
		$rows = $this->withdrawals->forUser( $uid, 20 );
		echo '<h3>' . esc_html__( 'My withdrawal requests', 'dr-wallet' ) . '</h3>';
		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'Nothing here yet.', 'dr-wallet' ) . '</p>';
			return;
		}
		$labels = array(
			'pending'  => __( 'Pending', 'dr-wallet' ),
			'approved' => __( 'Approved', 'dr-wallet' ),
			'rejected' => __( 'Rejected', 'dr-wallet' ),
		);
		echo '<table class="shop_table"><thead><tr><th>' . esc_html__( 'Date', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Amount', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Status', 'dr-wallet' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$status = isset( $labels[ $r['status'] ] ) ? $labels[ $r['status'] ] : (string) $r['status'];
			echo '<tr><td>' . esc_html( self::date( str_replace( ' ', 'T', (string) $r['created_at'] ) . 'Z' ) ) . '</td><td>' . esc_html( $r['amount'] . ' ' . $r['currency'] ) . '</td><td>' . esc_html( $status ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private function transactions_table( int $uid ): void {
		$res = $this->tx->page( $uid, 1, 20 );
		echo '<h3>' . esc_html__( 'Recent transactions', 'dr-wallet' ) . '</h3>';
		if ( empty( $res['rows'] ) ) {
			echo '<p>' . esc_html__( 'Nothing here yet.', 'dr-wallet' ) . '</p>';
			return;
		}
		$fb = $this->ledger->legacyCurrency();
		echo '<table class="shop_table"><thead><tr><th>' . esc_html__( 'Date', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Type', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Amount', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Details', 'dr-wallet' ) . '</th></tr></thead><tbody>';
		foreach ( $res['rows'] as $row ) {
			$t = TransactionView::row( $row, $res['columns'], $fb );
			$sign = 'credit' === $t['category'] ? '+' : ( 'debit' === $t['category'] ? '-' : '' );
			echo '<tr><td>' . esc_html( self::date( $t['created_at'] ) ) . '</td><td>' . esc_html( 'credit' === $t['category'] ? __( 'Credit', 'dr-wallet' ) : ( 'debit' === $t['category'] ? __( 'Debit', 'dr-wallet' ) : $t['category'] ) ) . '</td><td>' . esc_html( $sign . $t['amount'] . ' ' . $t['currency'] ) . '</td><td>' . esc_html( $t['details'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	public function maybe_handle_withdraw(): void {
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) && isset( $_POST['action'] ) && self::ACTION === $_POST['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- nonce checked in handle_withdraw().
			$this->handle_withdraw();
		}
	}

	/** Form handler: logged-in customers only, nonce, gate, then one held withdrawal per token. */
	public function handle_withdraw(): void {
		$back = wc_get_account_endpoint_url( self::ENDPOINT );
		$uid  = get_current_user_id();
		$nonce = isset( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! is_user_logged_in() || ! wp_verify_nonce( $nonce, self::ACTION ) ) {
			wc_add_notice( __( 'Security check failed, please try again.', 'dr-wallet' ), 'error' );
			wp_safe_redirect( $back );
			exit;
		}
		if ( ! WithdrawGate::currentUserCan( $uid ) ) {
			wc_add_notice( __( 'Withdrawals are not available for your account.', 'dr-wallet' ), 'error' );
			wp_safe_redirect( $back );
			exit;
		}
		$currency = isset( $_POST['currency'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['currency'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$amountRaw = isset( $_POST['amount'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['amount'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$token    = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! in_array( $currency, Currency::all(), true ) || '' === $token || strlen( $token ) > 64 ) {
			wc_add_notice( __( 'Enter a currency and an amount.', 'dr-wallet' ), 'error' );
			wp_safe_redirect( $back );
			exit;
		}
		try {
			if ( ! preg_match( '/^\d{1,10}(\.\d{1,2})?$/D', $amountRaw ) ) { // Cents only.
				throw new \InvalidArgumentException( 'amount' );
			}
			$amount = Money::fromDecimalString( $amountRaw );
		} catch ( \InvalidArgumentException $e ) {
			wc_add_notice( __( 'Enter a valid amount.', 'dr-wallet' ), 'error' );
			wp_safe_redirect( $back );
			exit;
		}
		try {
			$this->ledger->requestWithdrawal( $uid, $currency, $amount->toDecimalString( 8 ), array( 'idempotency_key' => 'wd:' . $uid . ':' . $token ) );
			wc_add_notice( __( 'Your withdrawal request was sent. The amount is held until it is reviewed.', 'dr-wallet' ), 'success' );
		} catch ( InsufficientBalance $e ) {
			wc_add_notice( __( 'Not enough balance for this withdrawal.', 'dr-wallet' ), 'error' );
		} catch ( InvalidOperation $e ) {
			wc_add_notice( self::refusal( $e->getMessage() ), 'error' );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: withdrawal request failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			wc_add_notice( __( 'Could not send the request. Please try again.', 'dr-wallet' ), 'error' );
		}
		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Customer wording for a ledger refusal. The ledger speaks English to developers (and may name an internal key);
	 * a customer gets a translated sentence, and a generic one for anything not listed here.
	 */
	private static function refusal( string $message ): string {
		$map = array(
			'Amount is below the minimum withdrawal.' => __( 'The amount is below the minimum withdrawal.', 'dr-wallet' ),
			'Amount must be greater than zero.'       => __( 'Enter an amount greater than zero.', 'dr-wallet' ),
			'Amount is too large.'                    => __( 'The amount is too large.', 'dr-wallet' ),
		);
		if ( isset( $map[ $message ] ) ) {
			return $map[ $message ];
		}
		if ( 0 === strpos( $message, 'Operation is already in progress' ) ) {
			return __( 'This request is already being processed. Please wait a moment.', 'dr-wallet' );
		}
		return __( 'The request was refused. Nothing was changed.', 'dr-wallet' );
	}

	/** Site-local date from a UTC ISO or SQL string; empty for null. */
	/* ------------------------------------------------------------------ */
	/* Designed page (feature `account_design`)                           */
	/* ------------------------------------------------------------------ */

	/** Stylesheet of the designed wallet / redeem pages, only on My Account. */
	public function enqueue_style(): void {
		if ( ! Features::enabled( 'account_design' ) || ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}
		wp_enqueue_style( 'dr-wallet-account', plugins_url( 'assets/account.css', DR_WALLET_FILE ), array(), \DrWallet\Plugin::assetVersion( 'assets/account.css' ) );
		$accent = (string) apply_filters( 'dr_wallet_account_accent', '' ); // e.g. "#7c3aed" to match the theme.
		if ( 1 === preg_match( '/^#[0-9a-fA-F]{3,8}$/D', $accent ) ) {
			wp_add_inline_style( 'dr-wallet-account', '.drw-ui{--drw-accent:' . $accent . ';}' );
		}
	}

	/** Label of a balance source on the customer page. */
	public static function source_label( string $source ): string {
		$map = array(
			'topup'             => __( 'Top-up', 'dr-wallet' ),
			'cashback'          => __( 'Cashback', 'dr-wallet' ),
			'platform_cashback' => __( 'Cashback', 'dr-wallet' ),
			'refund'            => __( 'Refund', 'dr-wallet' ),
			'gift_card'         => __( 'Gift card', 'dr-wallet' ),
			'coupon'            => __( 'Code', 'dr-wallet' ),
			'admin'             => __( 'Added by the store', 'dr-wallet' ),
			'transfer_in'       => __( 'Transfer', 'dr-wallet' ),
			'withdrawal_refund' => __( 'Returned withdrawal', 'dr-wallet' ),
			'signup'            => __( 'Welcome bonus', 'dr-wallet' ),
			'review'            => __( 'Review reward', 'dr-wallet' ),
			'visit'             => __( 'Visit reward', 'dr-wallet' ),
			'referral'          => __( 'Referral reward', 'dr-wallet' ),
			'legacy_migration'  => __( 'Previous balance', 'dr-wallet' ),
		);
		return isset( $map[ $source ] ) ? $map[ $source ] : __( 'Balance', 'dr-wallet' );
	}

	/** Whole days from now to an ISO UTC date (0 = today), or null. */
	private static function days_left( ?string $iso, int $now ): ?int {
		if ( null === $iso || '' === $iso ) {
			return null;
		}
		$ts = strtotime( $iso );
		return false === $ts ? null : max( 0, (int) floor( ( $ts - $now ) / DAY_IN_SECONDS ) );
	}

	private function render_modern( int $uid, array $balance ): void {
		$cur     = $balance['currencies'];
		$codes   = array_keys( $cur );
		$shop    = Settings::store_currency();
		$primary = in_array( $shop, $codes, true ) ? $shop : ( isset( $codes[0] ) ? $codes[0] : '' );
		$nowTs   = time();
		$soon    = array();
		$cash    = array();
		foreach ( $cur as $code => $b ) {
			$soon[ $code ] = Money::zero();
			foreach ( $b['batches'] as $batch ) {
				$d = self::days_left( $batch['expires_at'], $nowTs );
				if ( null !== $d && $d <= 30 ) {
					$soon[ $code ] = $soon[ $code ]->add( Money::fromDecimalString( (string) $batch['remaining'] ) );
				}
			}
			$cash[ $code ] = $this->ledger->cashbackBalance( $uid, $code );
		}
		$pending = 0;
		$wrows   = $this->withdrawals->forUser( $uid, 20 );
		foreach ( $wrows as $w ) {
			$pending += 'pending' === $w['status'] ? 1 : 0;
		}
		$money = static function ( Money $m, string $code ): string {
			return $m->toDecimalString( 2 ) . ' ' . $code;
		};

		echo '<div class="drw-ui drw-wallet">';

		// Hero: the main balance, the other currencies, quick actions.
		echo '<section class="drw-hero" aria-label="' . esc_attr__( 'Wallet balance', 'dr-wallet' ) . '">';
		echo '<div class="drw-hero-top"><span class="drw-hero-label">' . esc_html__( 'Available balance', 'dr-wallet' ) . '</span>';
		echo '<span class="drw-hero-chip">' . self::icon( 'wallet' ) . esc_html__( 'My wallet', 'dr-wallet' ) . '</span></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- fixed SVG.
		if ( '' !== $primary ) {
			echo '<div class="drw-hero-amount"><span class="drw-hero-value">' . esc_html( $cur[ $primary ]['display'] ) . '</span> <span class="drw-hero-code">' . esc_html( $primary ) . '</span></div>';
		}
		$others = array_diff( $codes, array( $primary ) );
		if ( ! empty( $others ) ) {
			echo '<div class="drw-hero-others">';
			foreach ( $others as $code ) {
				echo '<span class="drw-pill">' . esc_html( $cur[ $code ]['display'] . ' ' . $code ) . '</span>';
			}
			echo '</div>';
		}
		$actions = '';
		if ( TopupGate::currentUserCan( $uid ) ) {
			$actions .= '<a class="drw-btn drw-btn-light" href="' . esc_url( wc_get_account_endpoint_url( Topup::ENDPOINT ) ) . '">' . self::icon( 'plus' ) . esc_html__( 'Top up', 'dr-wallet' ) . '</a>';
		}
		if ( Features::enabled( 'codes' ) ) {
			$actions .= '<a class="drw-btn drw-btn-ghost" href="' . esc_url( wc_get_account_endpoint_url( Codes\Redeem::ENDPOINT ) ) . '">' . self::icon( 'gift' ) . esc_html__( 'Redeem a code', 'dr-wallet' ) . '</a>';
		}
		if ( '' !== $actions ) {
			echo '<div class="drw-hero-actions">' . $actions . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
		}
		/* translators: %s: date and time. */
		echo '<div class="drw-hero-foot">' . esc_html( sprintf( __( 'Updated %s', 'dr-wallet' ), self::date( $balance['as_of'] ) ) ) . '</div>';
		echo '</section>';

		// Stats.
		if ( '' !== $primary ) {
			echo '<div class="drw-stats">';
			echo '<div class="drw-stat">' . self::icon( 'spark' ) . '<span class="drw-stat-label">' . esc_html__( 'Cashback', 'dr-wallet' ) . '</span><strong>' . esc_html( $money( $cash[ $primary ], $primary ) ) . '</strong></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<div class="drw-stat' . ( $soon[ $primary ]->isPositive() ? ' is-warn' : '' ) . '">' . self::icon( 'clock' ) . '<span class="drw-stat-label">' . esc_html__( 'Expiring within 30 days', 'dr-wallet' ) . '</span><strong>' . esc_html( $money( $soon[ $primary ], $primary ) ) . '</strong></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<div class="drw-stat">' . self::icon( 'bank' ) . '<span class="drw-stat-label">' . esc_html__( 'Pending withdrawals', 'dr-wallet' ) . '</span><strong>' . (int) $pending . '</strong></div>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '</div>';
		}

		// Balance by expiry.
		echo '<section class="drw-card"><h3 class="drw-card-title">' . esc_html__( 'Balance by expiry', 'dr-wallet' ) . '</h3>';
		$items = '';
		foreach ( $cur as $code => $b ) {
			foreach ( $b['batches'] as $batch ) {
				$d = self::days_left( $batch['expires_at'], $nowTs );
				if ( null === $d ) {
					$badge = '<span class="drw-badge">' . esc_html__( 'No expiry', 'dr-wallet' ) . '</span>';
				} else {
					/* translators: %d: days left. */
					$text  = 0 === $d ? __( 'Expires today', 'dr-wallet' ) : sprintf( __( 'Expires in %d days', 'dr-wallet' ), $d );
					$badge = '<span class="drw-badge' . ( $d <= 7 ? ' is-danger' : ( $d <= 30 ? ' is-warn' : '' ) ) . '" title="' . esc_attr( self::date( $batch['expires_at'] ) ) . '">' . esc_html( $text ) . '</span>';
				}
				$items .= '<li class="drw-row"><span class="drw-row-main"><span class="drw-row-title">' . esc_html( self::source_label( (string) $batch['source'] ) ) . '</span>' . $badge . '</span><span class="drw-amount">' . esc_html( $batch['display'] . ' ' . $code ) . '</span></li>';
			}
		}
		echo '' === $items ? '<p class="drw-empty">' . esc_html__( 'Nothing here yet.', 'dr-wallet' ) . '</p>' : '<ul class="drw-list">' . $items . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
		echo '</section>';

		// Transactions.
		echo '<section class="drw-card"><h3 class="drw-card-title">' . esc_html__( 'Recent transactions', 'dr-wallet' ) . '</h3>';
		$res = $this->tx->page( $uid, 1, 20 );
		if ( empty( $res['rows'] ) ) {
			echo '<p class="drw-empty">' . esc_html__( 'Nothing here yet.', 'dr-wallet' ) . '</p>';
		} else {
			$fb = $this->ledger->legacyCurrency();
			echo '<ul class="drw-list drw-tx">';
			foreach ( $res['rows'] as $row ) {
				$t     = TransactionView::row( $row, $res['columns'], $fb );
				$in    = 'credit' === $t['category'];
				$out   = 'debit' === $t['category'];
				$amt   = Money::fromDecimalString( (string) $t['amount'] )->toDecimalString( 2 ) . ' ' . $t['currency'];
				$title = '' !== $t['details'] ? $t['details'] : ( $in ? __( 'Credit', 'dr-wallet' ) : ( $out ? __( 'Debit', 'dr-wallet' ) : $t['category'] ) );
				echo '<li class="drw-row' . ( $in ? ' is-in' : ( $out ? ' is-out' : '' ) ) . '"><span class="drw-tx-icon" aria-hidden="true">' . ( $in ? '+' : ( $out ? '&minus;' : '&bull;' ) ) . '</span>'
					. '<span class="drw-row-main"><span class="drw-row-title">' . esc_html( $title ) . '</span><span class="drw-row-sub">' . esc_html( self::date( $t['created_at'] ) ) . '</span></span>'
					. '<span class="drw-amount">' . esc_html( ( $in ? '+' : ( $out ? '-' : '' ) ) . $amt ) . '</span></li>';
			}
			echo '</ul>';
		}
		echo '</section>';

		// Withdrawals (form only for customers the store opened it to).
		if ( WithdrawGate::currentUserCan( $uid ) ) {
			echo '<section class="drw-card">';
			$this->withdraw_form( $uid, $cur );
			echo '</section>';
		}
		if ( ! empty( $wrows ) ) {
			$labels = array(
				'pending'  => __( 'Pending', 'dr-wallet' ),
				'approved' => __( 'Approved', 'dr-wallet' ),
				'rejected' => __( 'Rejected', 'dr-wallet' ),
			);
			echo '<section class="drw-card"><h3 class="drw-card-title">' . esc_html__( 'My withdrawal requests', 'dr-wallet' ) . '</h3><ul class="drw-list">';
			foreach ( $wrows as $w ) {
				$st = (string) $w['status'];
				echo '<li class="drw-row"><span class="drw-row-main"><span class="drw-row-title drw-num">' . esc_html( Money::fromDecimalString( (string) $w['amount'] )->toDecimalString( 2 ) . ' ' . $w['currency'] ) . '</span><span class="drw-row-sub">' . esc_html( self::date( str_replace( ' ', 'T', (string) $w['created_at'] ) . 'Z' ) ) . '</span></span>'
					. '<span class="drw-badge is-' . esc_attr( $st ) . '">' . esc_html( isset( $labels[ $st ] ) ? $labels[ $st ] : $st ) . '</span></li>';
			}
			echo '</ul></section>';
		}
		echo '</div>';
	}

	/** Small inline icons (fixed markup, currentColor). */
	public static function icon( string $name ): string {
		$paths = array(
			'wallet' => '<path d="M3 7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v1h1a1 1 0 0 1 1 1v6a1 1 0 0 1-1 1h-1v1a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><circle cx="16.5" cy="12" r="1.2"/>',
			'plus'   => '<path d="M12 5v14M5 12h14"/>',
			'gift'   => '<path d="M4 11h16v9H4zM3 7h18v4H3zM12 7v13M12 7c-1.5-3-5-3-5-1s3 1 5 1zm0 0c1.5-3 5-3 5-1s-3 1-5 1z"/>',
			'spark'  => '<path d="M12 3l2.2 5.8L20 11l-5.8 2.2L12 19l-2.2-5.8L4 11l5.8-2.2z"/>',
			'clock'  => '<circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/>',
			'bank'   => '<path d="M3 10h18M5 10v8M9.5 10v8M14.5 10v8M19 10v8M3 20h18M12 4l9 4H3z"/>',
			'ticket' => '<path d="M3 8a2 2 0 0 0 2-2h14a2 2 0 0 0 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 0-2 2H5a2 2 0 0 0-2-2v-2a2 2 0 0 0 0-4z"/><path d="M14 6v12" stroke-dasharray="2 2"/>',
		);
		$p = isset( $paths[ $name ] ) ? $paths[ $name ] : '';
		return '<svg class="drw-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $p . '</svg>';
	}

	private static function date( ?string $utc ): string {
		if ( null === $utc || '' === $utc ) {
			return __( 'Never', 'dr-wallet' );
		}
		$ts = strtotime( $utc );
		return false === $ts ? '' : date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}
}
