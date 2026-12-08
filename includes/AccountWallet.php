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
		$now      = gmdate( 'Y-m-d H:i:s' );
		$balance  = BalanceView::build( $uid, $this->store->activeBatches( $uid, null, $now ), $now );
		$cur      = $balance['currencies'];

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
	private static function date( ?string $utc ): string {
		if ( null === $utc || '' === $utc ) {
			return __( 'Never', 'dr-wallet' );
		}
		$ts = strtotime( $utc );
		return false === $ts ? '' : date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
	}
}
