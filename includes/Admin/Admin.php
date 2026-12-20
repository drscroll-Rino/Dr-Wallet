<?php
/**
 * WooCommerce > Dr Wallet admin screens and form handlers.
 *
 * Every handler: capability `manage_woocommerce` + nonce, sanitised input, escaped output.
 * Money moves only through the Ledger. NOT unit-tested (needs WordPress); the pure parts live in
 * AdjustForm, SettingsValidator, NotifyMessage, AuditFormat, TopupGate.
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\Currency;
use DrWallet\Features;
use DrWallet\InsufficientBalance;
use DrWallet\Money;
use DrWallet\NotAuthorized;
use DrWallet\Plugin;
use DrWallet\Rules\RuleTypes;
use DrWallet\Scope;
use DrWallet\Settings;
use DrWallet\Tables;
use DrWallet\ActionSettings;
use DrWallet\GatewayKinds;
use DrWallet\Gateways;
use DrWallet\Topup;
use DrWallet\TopupPolicy;
use DrWallet\SettingsTransfer;
use DrWallet\SettingsValidator;
use DrWallet\InvalidOperation;
use DrWallet\FeatureDisabled;

class Admin {

	const SLUG = 'dr-wallet';
	const CAP  = 'manage_woocommerce';

	/** @var string|false */
	private $hook = false;

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_filter( 'custom_menu_order', '__return_true' );
		add_filter( 'menu_order', array( $this, 'menu_order' ), 20 );
		// Priority 20: WooCommerce registers wc-enhanced-select (product / category search boxes) on admin_enqueue_scripts
		// at priority 10, from a hook added on `init`, i.e. after ours; at the same priority ours ran first and found nothing.
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ), 20 );
		foreach ( array( 'adjust', 'settings', 'withdraw', 'migrate', 'reconcile', 'settings_export', 'settings_import', 'freeze', 'unfreeze' ) as $a ) {
			add_action( 'admin_post_dr_wallet_' . $a, array( $this, 'handle_' . $a ) );
		}
		add_action( 'wp_ajax_dr_wallet_set', array( $this, 'ajax_set' ) ); // Instant save of every settings field.
		$this->codes()->register();
		$this->rules()->register();
		( new CashbackRulesAdmin() )->register();
		\DrWallet\AdminLanguage::register();
		( new BonusOffersAdmin() )->register();
		ProductPicker::register();
		$this->apiKeys()->register();
	}

	public function menu(): void {
		// Its own menu (not inside WooCommerce), placed right under Products by menu_order() below.
		$this->hook = add_menu_page(
			__( 'Dr Wallet', 'dr-wallet' ),
			__( 'Dr Wallet', 'dr-wallet' ),
			self::CAP,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-money-alt',
			'55.7'
		);
		if ( $this->hook ) {
			add_action( 'load-' . $this->hook, array( $this->codes(), 'on_load' ) );
			add_action( 'load-' . $this->hook, array( $this->apiKeys(), 'on_load' ) );
		}
	}

	/**
	 * `menu_order`: Dr Wallet right after Products (WooCommerce orders its own menus with this filter at priority 10).
	 *
	 * @param string[] $order Menu slugs in order.
	 */
	public function menu_order( $order ) {
		if ( ! is_array( $order ) ) {
			return $order;
		}
		$at = array_search( 'edit.php?post_type=product', $order, true );
		$me = array_search( self::SLUG, $order, true );
		if ( false === $at || false === $me ) {
			return $order;
		}
		unset( $order[ $me ] );
		$order = array_values( $order );
		$at    = array_search( 'edit.php?post_type=product', $order, true );
		array_splice( $order, $at + 1, 0, array( self::SLUG ) );
		return $order;
	}

	/** @var CodesAdmin|null */
	private $codes = null;

	private function codes(): CodesAdmin {
		if ( null === $this->codes ) {
			$this->codes = new CodesAdmin( Plugin::codes(), array( $this, 'resolveUser' ) );
		}
		return $this->codes;
	}

	/** @var RulesAdmin|null */
	private $rulesAdmin = null;

	private function rules(): RulesAdmin {
		if ( null === $this->rulesAdmin ) {
			$this->rulesAdmin = new RulesAdmin( Plugin::rules(), Plugin::ledger() );
		}
		return $this->rulesAdmin;
	}

	/** @var ApiKeysAdmin|null */
	private $apiKeysAdmin = null;

	private function apiKeys(): ApiKeysAdmin {
		if ( null === $this->apiKeysAdmin ) {
			$this->apiKeysAdmin = new ApiKeysAdmin( Plugin::api_keys() );
		}
		return $this->apiKeysAdmin;
	}

	public function assets( $hook ): void {
		if ( $hook !== $this->hook ) {
			return;
		}
		wp_enqueue_style( 'dr-wallet-admin', plugins_url( 'assets/admin.css', DR_WALLET_FILE ), array(), \DrWallet\Plugin::assetVersion( 'assets/admin.css' ) );
		$deps = array( 'jquery' );
		if ( wp_script_is( 'wc-enhanced-select', 'registered' ) ) {
			wp_enqueue_script( 'wc-enhanced-select' );
			wp_enqueue_style( 'woocommerce_admin_styles' );
			$deps[] = 'wc-enhanced-select';
		}
		wp_enqueue_script( 'dr-wallet-picker', plugins_url( 'assets/picker.js', DR_WALLET_FILE ), $deps, \DrWallet\Plugin::assetVersion( 'assets/picker.js' ), true );
		wp_enqueue_script( 'dr-wallet-instant', plugins_url( 'assets/instant.js', DR_WALLET_FILE ), array( 'jquery' ), \DrWallet\Plugin::assetVersion( 'assets/instant.js' ), true );
		wp_localize_script(
			'dr-wallet-instant',
			'drwInstant',
			array(
				'url'    => admin_url( 'admin-ajax.php' ),
				'nonce'  => wp_create_nonce( 'dr_wallet_settings' ),
				'saving' => __( 'Saving…', 'dr-wallet' ),
				'failed' => __( 'Not saved', 'dr-wallet' ),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                            */
	/* ------------------------------------------------------------------ */

	private function guard( string $nonceAction ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonceAction );
	}

	private function url( string $tab, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	private function redirect( string $tab, array $args = array() ): void {
		wp_safe_redirect( $this->url( $tab, $args ) );
		exit;
	}

	private function flash( string $type, string $msg ): void {
		$key   = 'dr_wallet_flash_' . get_current_user_id();
		$list  = get_transient( $key );
		$list  = is_array( $list ) ? $list : array();
		$list[] = array( $type, $msg );
		set_transient( $key, $list, 120 );
	}

	/** @return array[] */
	private function take( string $name ): array {
		$key = 'dr_wallet_' . $name . '_' . get_current_user_id();
		$v   = get_transient( $key );
		delete_transient( $key );
		return is_array( $v ) ? $v : array();
	}

	/** Existing user id from an id, login or email; null if none. */
	public function resolveUser( string $token ): ?int {
		$token = trim( $token );
		if ( '' === $token ) {
			return null;
		}
		$u = false;
		if ( ctype_digit( $token ) ) {
			$u = get_userdata( (int) $token );
		}
		if ( ! $u ) {
			$u = get_user_by( 'login', $token );
		}
		if ( ! $u && is_email( $token ) ) {
			$u = get_user_by( 'email', $token );
		}
		return $u ? (int) $u->ID : null;
	}

	/** @param mixed $v @return mixed */
	private function clean( $v ) {
		return map_deep( wp_unslash( $v ), 'sanitize_text_field' );
	}

	private function money( $dec ): string {
		try {
			return Money::fromDecimalString( (string) $dec )->toDecimalString( 2 );
		} catch ( \InvalidArgumentException $e ) {
			return (string) $dec;
		}
	}

	private function local( ?string $utc ): string {
		return empty( $utc ) ? '' : get_date_from_gmt( $utc, 'Y-m-d H:i' );
	}

	private function userLabel( int $id ): string {
		$u = $id > 0 ? get_userdata( $id ) : false;
		return $u ? sprintf( '%s (#%d)', $u->display_name, $id ) : ( $id > 0 ? '#' . $id : '-' );
	}

	/** Translate validator/form error messages (they are English literals). */
	private function tr( string $msg ): string {
		$map = array(
			'Invalid top-up mode.'                                   => __( 'Invalid top-up mode.', 'dr-wallet' ),
			'Invalid rate source.'                                   => __( 'Invalid rate source.', 'dr-wallet' ),
			'A rate greater than 0 is required when the source is manual.' => __( 'A rate greater than 0 is required when the source is manual.', 'dr-wallet' ),
			'The rate must be a positive decimal.'                   => __( 'The rate must be a positive decimal.', 'dr-wallet' ),
			/* translators: %s: wallet currencies. */
			'Legacy currency must be USD or EGP.'                    => sprintf( __( 'Choose one of the wallet currencies: %s', 'dr-wallet' ), implode( ', ', Currency::all() ) ),
			'The legacy currency cannot leave the list until the old balances have moved to the wallet.' => __( 'The legacy currency cannot leave the list until the old balances have moved to the wallet.', 'dr-wallet' ),
			'Hours must be a whole number of at least 1.'            => __( 'Hours must be a whole number of at least 1.', 'dr-wallet' ),
			'Cashback type must be percent or fixed.'                => __( 'Cashback type must be percent or fixed.', 'dr-wallet' ),
			'Cashback must be between 0 and 100.'                    => __( 'Cashback must be between 0 and 100.', 'dr-wallet' ),
			'Cashback must be 0 or more.'                            => __( 'Cashback must be 0 or more.', 'dr-wallet' ),
			'The cap must be 0 or more (0 = no cap).'                => __( 'The cap must be 0 or more (0 = no cap).', 'dr-wallet' ),
			'Days must be a whole number, 0 or more (0 = open).'     => __( 'Days must be a whole number, 0 or more (0 = open).', 'dr-wallet' ),
			'The minimum must be 0 or more.'                         => __( 'The minimum must be 0 or more.', 'dr-wallet' ),
			'The top-up maximum must be greater than 0.'             => __( 'The top-up maximum must be greater than 0.', 'dr-wallet' ),
			'Choose an existing customer.'                           => __( 'Choose an existing customer.', 'dr-wallet' ),
			'Choose add or deduct.'                                  => __( 'Choose add or deduct.', 'dr-wallet' ),
			/* translators: %s: wallet currencies. */
			'Choose one of the wallet currencies.'                           => sprintf( __( 'Choose one of the wallet currencies: %s', 'dr-wallet' ), implode( ', ', Currency::all() ) ),
			'Add at least one currency.'                             => __( 'Add at least one currency.', 'dr-wallet' ),
			'Enter an amount greater than 0 (up to 8 decimals).'     => __( 'Enter an amount greater than 0 (up to 8 decimals).', 'dr-wallet' ),
			'A reason is required.'                                  => __( 'A reason is required.', 'dr-wallet' ),
			'Invalid form token; reload the page.'                   => __( 'Invalid form token; reload the page.', 'dr-wallet' ),
			'Choose open or a date.'                                 => __( 'Choose open or a date.', 'dr-wallet' ),
			'Enter a valid expiry date and time.'                    => __( 'Enter a valid expiry date and time.', 'dr-wallet' ),
			'The expiry must be in the future.'                      => __( 'The expiry must be in the future.', 'dr-wallet' ),
			'Attempts must be a whole number from 1 to 1000.'        => __( 'Attempts must be a whole number from 1 to 1000.', 'dr-wallet' ),
			'Requests per minute must be a whole number from 1 to 10000.' => __( 'Requests per minute must be a whole number from 1 to 10000.', 'dr-wallet' ),
			'Choose read only or read and control.'                      => __( 'Choose read only or read and control.', 'dr-wallet' ),
			'Enter a whole number in the allowed range.'                 => __( 'Enter a whole number in the allowed range.', 'dr-wallet' ),
			'The top-up minimum must be 0 or more.'                  => __( 'The top-up minimum must be 0 or more.', 'dr-wallet' ),
			'The top-up minimum cannot be greater than the maximum.' => __( 'The top-up minimum cannot be greater than the maximum.', 'dr-wallet' ),
			'The gateway charge percentage must be between 0 and 100.' => __( 'The gateway charge percentage must be between 0 and 100.', 'dr-wallet' ),
			'The fixed gateway charge must be 0 or more.'            => __( 'The fixed gateway charge must be 0 or more.', 'dr-wallet' ),
			'A feature switch must be 0 or 1.'                       => __( 'A feature switch must be 0 or 1.', 'dr-wallet' ),
			'Phone digits must be a whole number from 6 to 15.'      => __( 'Phone digits must be a whole number from 6 to 15.', 'dr-wallet' ),
			'Days must be a whole number from 1 to 3650.'            => __( 'Days must be a whole number from 1 to 3650.', 'dr-wallet' ),
			'Days must be a whole number from 0 to 3650.'            => __( 'Days must be a whole number from 0 to 3650.', 'dr-wallet' ),
			'Invalid withdrawal mode.'                               => __( 'Invalid withdrawal mode.', 'dr-wallet' ),
			'The amount must be 0 or more.'                          => __( 'The amount must be 0 or more.', 'dr-wallet' ),
			'An enabled action needs an amount greater than 0.'      => __( 'An enabled action needs an amount greater than 0.', 'dr-wallet' ),
			'Enter valid product or category IDs, or leave the scope empty.' => __( 'Choose valid categories or products, or set the scope to any product.', 'dr-wallet' ),
			'Choose at least one category or product, or set the scope to any product.' => __( 'Choose at least one category or product, or set the scope to any product.', 'dr-wallet' ),
			'Choose what the balance can pay for.' => __( 'Choose what the balance can pay for.', 'dr-wallet' ),
		);
		if ( isset( $map[ $msg ] ) ) {
			return $map[ $msg ];
		}
		if ( 0 === strpos( $msg, 'Unknown users: ' ) ) {
			/* translators: %s: list of unknown user ids/logins. */
			return sprintf( __( 'Unknown users: %s', 'dr-wallet' ), substr( $msg, 15 ) );
		}
		foreach ( array(
			'Unknown or not allowed currency codes: '          => __( 'Unknown currency codes, or currencies without 2 decimals: %s', 'dr-wallet' ),
			'Currencies that hold balances cannot be removed: ' => __( 'Currencies that hold balances, withdrawals or codes cannot be removed: %s', 'dr-wallet' ),
		) as $prefix => $tpl ) {
			if ( 0 === strpos( $msg, $prefix ) ) {
				return sprintf( $tpl, substr( $msg, strlen( $prefix ) ) );
			}
		}
		if ( 0 === strpos( $msg, 'Unknown payment gateway or kind: ' ) ) {
			/* translators: %s: list of gateway ids. */
			return sprintf( __( 'Unknown payment gateway or kind: %s', 'dr-wallet' ), substr( $msg, strlen( 'Unknown payment gateway or kind: ' ) ) );
		}
		if ( 0 === strpos( $msg, 'Unknown or not allowed payment gateways: ' ) ) {
			/* translators: %s: list of gateway ids. */
			return sprintf( __( 'Unknown or not allowed payment gateways: %s', 'dr-wallet' ), substr( $msg, strlen( 'Unknown or not allowed payment gateways: ' ) ) );
		}
		return $msg;
	}

	/* ------------------------------------------------------------------ */
	/* Rendering                                                          */
	/* ------------------------------------------------------------------ */

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		$tabs = array(
			'overview'    => __( 'Overview', 'dr-wallet' ),
			'customers'   => __( 'Customers', 'dr-wallet' ),
			'wallets'     => __( 'Wallets', 'dr-wallet' ),
			'withdrawals' => __( 'Withdrawals', 'dr-wallet' ),
			'codes'       => __( 'Codes', 'dr-wallet' ),
			'cashback'    => __( 'Cashback', 'dr-wallet' ), // Next to Codes: the same filters.
			'rules'       => __( 'Rules', 'dr-wallet' ),
			'bonus'       => __( 'Bonus games', 'dr-wallet' ),
			'api'         => __( 'API', 'dr-wallet' ),
			'audit'       => __( 'Audit log', 'dr-wallet' ),
			'settings'    => __( 'Settings', 'dr-wallet' ),
		);
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification
		$tab  = isset( $tabs[ $tab ] ) ? $tab : 'overview';

		$dir = \DrWallet\AdminLanguage::dir();
		echo '<div class="wrap drw"' . ( '' !== $dir ? ' dir="' . esc_attr( $dir ) . '"' : '' ) . '><h1>' . esc_html__( 'Dr Wallet', 'dr-wallet' ) . '</h1>';
		echo \DrWallet\AdminLanguage::links(); // phpcs:ignore WordPress.Security.EscapeOutput -- links() escapes. Its own bar: some admin themes hide the page title.
		foreach ( $this->take( 'flash' ) as $f ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( 'success' === $f[0] ? 'success' : 'error' ), esc_html( $f[1] ) );
		}
		echo '<nav class="drw-tabs">';
		foreach ( $tabs as $k => $label ) {
			printf( '<a href="%s" class="%s">%s</a>', esc_url( $this->url( $k ) ), esc_attr( $k === $tab ? 'is-active' : '' ), esc_html( $label ) );
		}
		echo '</nav>';
		$method = 'tab_' . $tab;
		$this->$method();
		echo '</div>';
	}

	/** @var WalletsAdmin|null */
	private $walletsAdmin = null;

	private function tab_wallets(): void {
		$this->section( __( 'Wallets screen', 'dr-wallet' ), array( 'wallets_filters' ), null, true );
		if ( Features::enabled( 'code_guard' ) ) {
			$this->frozen_card();
		}
		if ( null === $this->walletsAdmin ) {
			$this->walletsAdmin = new WalletsAdmin();
		}
		$this->walletsAdmin->render();
	}

	/**
	 * Custom currencies: the list, the rates in force and one manual rate per currency (against the first one).
	 *
	 * @param callable   $row  Row renderer.
	 * @param callable   $text Text input renderer.
	 * @param callable   $v    Field value.
	 * @param array|null $old  Rejected input when the form is shown again.
	 */
	private function currencies_rows( callable $row, callable $text, callable $v, ?array $old ): void {
		$row( __( 'Wallet currencies', 'dr-wallet' ), 'currencies', $text( 'currencies' ), __( 'ISO codes separated by commas, for example USD, EGP, SAR. The first one is the base of the exchange rates: changing it clears the manual rates, enter them again. Only currencies with 2 decimals. A currency that already holds balances or codes cannot be removed.', 'dr-wallet' ) );
		$tinfo  = Settings::rate_table_info();
		$table  = $tinfo['table'];
		$base   = Currency::base();
		$manual = Settings::manual_rates();
		foreach ( array_slice( Currency::all(), 1 ) as $code ) {
			$rate  = $table->rate( $code );
			$src   = isset( $tinfo['sources'][ $code ] ) ? $tinfo['sources'][ $code ] : null;
			$state = null === $rate
				? __( 'none available - conversions with this currency are refused', 'dr-wallet' )
				/* translators: 1: rate, 2: source (FOX or manual value). */
				: sprintf( __( 'in force: %1$s (%2$s)', 'dr-wallet' ), $rate->toPlainString(), 'fox' === $src ? __( 'source: FOX', 'dr-wallet' ) : __( 'source: manual value', 'dr-wallet' ) );
			$val   = null !== $old ? ( isset( $old['rates'][ $code ] ) && is_scalar( $old['rates'][ $code ] ) ? (string) $old['rates'][ $code ] : '' ) : ( isset( $manual[ $code ] ) ? $manual[ $code ] : '' );
			/* translators: 1: currency, 2: base currency. */
			$label = sprintf( __( 'Manual rate (%1$s per 1 %2$s)', 'dr-wallet' ), $code, $base );
			$row( $label, 'rates_' . $code, '<input type="text" name="rates[' . esc_attr( $code ) . ']" value="' . esc_attr( $val ) . '" />', $state );
		}
	}

	/**
	 * Payment gateways found on this site, the detected kind and the admin's choice.
	 *
	 * @param callable   $row Row renderer.
	 * @param array|null $old Rejected input when the form is shown again.
	 */
	private function gateways_card( callable $row, ?array $old ): void {
		$labels = array(
			GatewayKinds::ONLINE => __( 'Online payment', 'dr-wallet' ),
			GatewayKinds::MANUAL => __( 'Manual confirmation (bank transfer, cheque)', 'dr-wallet' ),
			GatewayKinds::CASH   => __( 'Cash on delivery', 'dr-wallet' ),
		);
		$scan  = Gateways::scan();
		$over  = Gateways::overrides();
		$posted = null !== $old && isset( $old['gateway_kinds'] ) && is_array( $old['gateway_kinds'] ) ? $old['gateway_kinds'] : null;
		$rows  = array();
		$first = true;
		foreach ( $scan as $id => $g ) {
			$rows[ $id ] = $g + array( 'installed' => true );
		}
		foreach ( $over as $id => $kind ) { // Choices for gateways no longer installed stay visible (and saved).
			if ( ! isset( $rows[ $id ] ) ) {
				$rows[ $id ] = array( 'title' => $id, 'enabled' => false, 'kind' => $kind, 'sure' => false, 'installed' => false );
			}
		}
		echo '<div class="drw-card"><h2>' . esc_html__( 'Payment gateways', 'dr-wallet' ) . '</h2>';
		echo '<input type="hidden" name="gateway_kinds_form" value="1" />';
		echo '<p class="description">' . esc_html__( 'Found on this site. Used only when "Detect payment gateways automatically" is on. A guess is treated like cash on delivery (no credit at Processing, never offered for a gift) until you choose its kind here.', 'dr-wallet' ) . '</p>';
		if ( empty( $rows ) ) {
			echo '<p><em>' . esc_html__( 'No payment gateways found.', 'dr-wallet' ) . '</em></p></div>';
			return;
		}
		$unsure = array();
		foreach ( $rows as $id => $g ) {
			if ( $g['installed'] && ! $g['sure'] && ! isset( $over[ $id ] ) ) {
				$unsure[] = (string) $id;
			}
		}
		if ( ! empty( $unsure ) && Gateways::autodetect() ) {
			/* translators: %s: gateway ids. */
			echo '<p class="drw-err">' . esc_html( sprintf( __( 'Please choose the kind of these gateways: %s. Until you do, they are never offered for a gift, never credited at Processing, and never added to top-up automatically.', 'dr-wallet' ), implode( ', ', $unsure ) ) ) . '</p>';
		}
		foreach ( $rows as $id => $g ) {
			$id     = (string) $id;
			$chosen = null !== $posted ? ( isset( $posted[ $id ] ) && is_scalar( $posted[ $id ] ) ? (string) $posted[ $id ] : GatewayKinds::AUTO ) : ( isset( $over[ $id ] ) ? $over[ $id ] : GatewayKinds::AUTO );
			$state  = ! $g['installed'] ? __( 'not installed', 'dr-wallet' ) : ( $g['enabled'] ? __( 'Enabled', 'dr-wallet' ) : __( 'Disabled', 'dr-wallet' ) );
			$guess  = $g['installed'] ? $labels[ $g['kind'] ] . ( $g['sure'] ? '' : ' - ' . __( 'guessed, please check', 'dr-wallet' ) ) : '-';
			/* translators: %s: detected gateway kind. */
			$sel = '<select name="gateway_kinds[' . esc_attr( $id ) . ']"><option value="auto"' . selected( $chosen, GatewayKinds::AUTO, false ) . '>' . esc_html( sprintf( __( 'Automatic: %s', 'dr-wallet' ), $guess ) ) . '</option>';
			foreach ( $labels as $k => $label ) {
				$sel .= '<option value="' . esc_attr( $k ) . '"' . selected( $chosen, $k, false ) . '>' . esc_html( $label ) . '</option>';
			}
			$sel .= '</select>';
			$row( $g['title'] . ' (' . $id . ') - ' . $state, $first ? 'gateway_kinds' : 'gateway_kinds_' . $id, $sel ); // The error shows once.
			$first = false;
		}
		echo '</div>';
	}

	/** @return array<string,string> Payment gateway id => title, every gateway WooCommerce knows (enabled or not). */
	private function gateway_list(): array {
		$out = array();
		if ( function_exists( 'WC' ) && WC() && WC()->payment_gateways() ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gw ) {
				if ( TopupPolicy::NEVER_GATEWAY === (string) $id ) {
					continue; // Never offered: a wallet cannot pay a top-up.
				}
				$title        = is_object( $gw ) && method_exists( $gw, 'get_method_title' ) ? (string) $gw->get_method_title() : (string) $id;
				$out[ (string) $id ] = $title;
			}
		}
		return $out;
	}

	private function tab_codes(): void {
		$this->section(
			__( 'Code settings', 'dr-wallet' ),
			array( 'codes', 'codes_wallet_credit', 'codes_cart_discount', 'codes_gift_cards', 'code_period_limit', 'code_used_notice', 'codes_customers', 'code_guard', 'buy_as_gift', 'no_refund_consent', 'gift_email_only', 'gift_order_upfront', 'gift_pay_later', 'order_gift' ),
			function ( $row, $text, $v, $e, $flag ) {
				$old = null;
				$row( __( 'Failed code attempts allowed (per IP and per user, 15 minutes)', 'dr-wallet' ), 'code_attempts_max', $text( 'code_attempts_max' ), __( 'Default 10.', 'dr-wallet' ) );
				echo '<div data-drw-show-if="features[code_guard]">';
				if ( \DrWallet\Util::shared_ip() ) { // Every visitor shows the same address: only the device cookie links accounts.
					echo '<p class="drw-err">' . esc_html__( 'Every visitor reaches this site from the same address (a proxy, or Cloudflare with "Behind Cloudflare" off). Until the real visitor address is available, the protection links accounts by device only, not by connection.', 'dr-wallet' ) . '</p>';
				}
				$row( __( 'Wrong codes per account (1 hour)', 'dr-wallet' ), 'code_guard_account_max', $text( 'code_guard_account_max' ), __( 'Default 5: after that many wrong codes in an hour, code redemption stops on the account.', 'dr-wallet' ) );
				$row( __( 'Account stop (minutes)', 'dr-wallet' ), 'code_guard_account_lock', $text( 'code_guard_account_lock' ), __( 'Default 60.', 'dr-wallet' ) );
				$row( __( 'Stopped accounts before freezing', 'dr-wallet' ), 'code_guard_accounts', $text( 'code_guard_accounts' ), __( 'Default 3: when this many accounts were stopped (each with its own wrong codes) from the same connection or device within 24 hours, their wallets are frozen until an admin reviews them, and the customers get an email.', 'dr-wallet' ) );
				$row( __( 'Connection block (hours)', 'dr-wallet' ), 'code_guard_group_hours', $text( 'code_guard_group_hours' ), __( 'Default 24. With the freeze, that connection, that device and every account that tried codes from them cannot redeem codes for this long; each account sees a warning.', 'dr-wallet' ) );
				$row( __( 'Site alarm after (wrong attempts in 10 minutes, everyone together)', 'dr-wallet' ), 'code_guard_site_max', $text( 'code_guard_site_max' ), __( 'Default 200. The site admin gets an email (at most once an hour) and the Audit log a line.', 'dr-wallet' ) );
				$row( __( 'Pause during an attack', 'dr-wallet' ), 'code_guard_pause', '<label><input type="checkbox" name="code_guard_pause" value="1"' . checked( $flag( 'code_guard_pause', Settings::code_guard()['pause'] ), true, false ) . ' /> ' . esc_html__( 'When the site alarm goes off, pause code redemption for everyone for 15 minutes', 'dr-wallet' ) . '</label>', __( 'Off by default: real customers would wait too.', 'dr-wallet' ) );
				echo '</div>';
				$row( __( 'Behind Cloudflare', 'dr-wallet' ), 'behind_cloudflare', '<label><input type="checkbox" name="behind_cloudflare" value="1"' . checked( $flag( 'behind_cloudflare', 1 === (int) get_option( 'dr_wallet_behind_cloudflare', 0 ) ), true, false ) . ' /> ' . esc_html__( 'The site is served through Cloudflare: use the visitor\'s real address', 'dr-wallet' ) . '</label>', __( 'Without it every visitor looks like a Cloudflare address, so one person cannot be told from another. The visitor\'s address (CF-Connecting-IP) is trusted only when the request really comes from Cloudflare.', 'dr-wallet' ) );
				$row( __( 'Digits that identify a phone number', 'dr-wallet' ), 'phone_digits', $text( 'phone_digits' ), __( 'A gift sent by phone number finds the account whose phone ends with these last digits, whatever the country code or formatting. Default 10 (Egypt); 9 for Saudi Arabia or the UAE. From 6 to 15.', 'dr-wallet' ) );
				// Shown while the "Send a completed order as a gift" switch is ticked (picker.js: data-drw-show-if).
				$ogIds = static function ( string $field, string $option ) use ( $old ): array {
					$raw = null !== $old ? ( isset( $old[ $field ] ) ? $old[ $field ] : array() ) : get_option( $option, array() );
					return is_array( $raw ) ? array_values( array_filter( array_map( 'intval', $raw ) ) ) : array();
				};
				echo '<div class="drw-report" data-drw-show-if="features[order_gift]"><h3>' . esc_html__( 'Send a completed order as a gift', 'dr-wallet' ) . '</h3>';
				echo '<p class="description">' . esc_html__( 'Choose the products and / or categories whose completed orders may be sent. Nothing chosen = every product. An order is offered only when all its products are allowed.', 'dr-wallet' ) . '</p>';
				$row( __( 'Products', 'dr-wallet' ), 'order_gift_products', ProductPicker::productsSelect( 'order_gift_products', $ogIds( 'order_gift_products', \DrWallet\Codes\OrderGift::OPT_PRODUCTS ), true ), __( 'Search by name or SKU (3 letters); tick as many as you need.', 'dr-wallet' ) );
				$row( __( 'Categories', 'dr-wallet' ), 'order_gift_categories', ProductPicker::categoriesSelect( 'order_gift_categories', $ogIds( 'order_gift_categories', \DrWallet\Codes\OrderGift::OPT_CATEGORIES ) ), __( 'Sub-categories are included.', 'dr-wallet' ) );
				$row( __( 'Waiting period (days)', 'dr-wallet' ), 'order_gift_days', $text( 'order_gift_days' ), __( 'An order can be sent only this many days after its owner got it (purchase or gift received). Default 10; 0 = no wait. One order can be exempted from the order screen (Order actions).', 'dr-wallet' ) );
				echo '</div>';
			},
			true
		);
		$this->codes()->render();
	}

	private function tab_api(): void {
		$this->section(
			__( 'API settings', 'dr-wallet' ),
			array( 'api' ),
			function ( $row, $text, $v, $e, $flag ) {
				$old = null;
				$row( __( 'Requests per minute per key', 'dr-wallet' ), 'api_rate_limit', $text( 'api_rate_limit' ), __( 'Default 120. Keys are managed under the API tab.', 'dr-wallet' ) );
			},
			true
		);
		$this->apiKeys()->render();
	}

	private function tab_rules(): void {
		$this->section( __( 'Discount rules', 'dr-wallet' ), array( 'discount_rules' ) );
		$this->rules()->render();
	}

	private function tab_overview(): void {
		$q   = new AdminQueries();
		$ov  = $q->overview( Plugin::ledger()->now(), Settings::expiry_notice_hours() );
		echo '<div class="drw-grid">';
		echo '<div class="drw-card"><h2>' . esc_html__( 'Total balance', 'dr-wallet' ) . '</h2>';
		foreach ( Currency::all() as $c ) {
			$t = isset( $ov['totals'][ $c ] ) ? $ov['totals'][ $c ] : '0';
			printf( '<p class="drw-big">%s <span>%s</span></p>', esc_html( $this->money( $t ) ), esc_html( $c ) );
		}
		echo '</div>';
		printf( '<div class="drw-card"><h2>%s</h2><p class="drw-big">%d</p></div>', esc_html__( 'Active batches', 'dr-wallet' ), (int) $ov['active_batches'] );
		/* translators: %d: hours. */
		printf( '<div class="drw-card"><h2>%s</h2><p class="drw-big">%d</p></div>', esc_html( sprintf( __( 'Expiring in the next %d h', 'dr-wallet' ), Settings::expiry_notice_hours() ) ), (int) $ov['expiring'] );
		printf( '<div class="drw-card"><h2>%s</h2><p class="drw-big">%d</p></div>', esc_html__( 'Pending withdrawals', 'dr-wallet' ), (int) $ov['pending_withdrawals'] );
		echo '</div><div class="drw-card"><h2>' . esc_html__( 'Latest activity', 'dr-wallet' ) . '</h2>';
		$this->audit_table( $ov['audit'] );
		echo '</div>';
	}

	/** @param array[] $rows */
	private function audit_table( array $rows ): void {
		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'Nothing here yet.', 'dr-wallet' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped drw-table"><thead><tr><th>' . esc_html__( 'Date', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Action', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Customer', 'dr-wallet' ) . '</th><th>' . esc_html__( 'By', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Details', 'dr-wallet' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			printf(
				'<tr><td>%s</td><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( $this->local( $r['created_at'] ) ),
				esc_html( $r['action'] ),
				esc_html( empty( $r['user_id'] ) ? '-' : $this->userLabel( (int) $r['user_id'] ) ),
				esc_html( (int) $r['actor_id'] > 0 ? $this->userLabel( (int) $r['actor_id'] ) : __( 'System', 'dr-wallet' ) ),
				esc_html( AuditFormat::summary( isset( $r['payload'] ) ? (string) $r['payload'] : null ) )
			);
		}
		echo '</tbody></table>';
	}

	private function pager( int $total, int $perPage, int $page ): void {
		$pages = (int) ceil( $total / max( 1, $perPage ) );
		if ( $pages <= 1 ) {
			return;
		}
		echo '<div class="drw-pager">' . wp_kses_post(
			paginate_links(
				array(
					'base'      => add_query_arg( 'paged', '%#%' ),
					'format'    => '',
					'total'     => $pages,
					'current'   => $page,
					'prev_text' => '&lsaquo;',
					'next_text' => '&rsaquo;',
				)
			)
		) . '</div>';
	}

	private function tab_audit(): void {
		$q       = new AdminQueries();
		$action  = isset( $_GET['action_filter'] ) ? sanitize_text_field( wp_unslash( $_GET['action_filter'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$userTok = isset( $_GET['user_filter'] ) ? sanitize_text_field( wp_unslash( $_GET['user_filter'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$page    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$userId  = '' === $userTok ? 0 : (int) $this->resolveUser( $userTok );
		$res     = $q->audit( $action, $userId, $page, 30 );

		echo '<div class="drw-card"><form method="get" class="drw-inline"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="audit" />';
		echo '<select name="action_filter"><option value="">' . esc_html__( 'All actions', 'dr-wallet' ) . '</option>';
		foreach ( $q->auditActions() as $a ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $a ), selected( $a, $action, false ), esc_html( $a ) );
		}
		echo '</select> <input type="text" name="user_filter" value="' . esc_attr( $userTok ) . '" placeholder="' . esc_attr__( 'Customer id, login or email', 'dr-wallet' ) . '" /> ';
		echo '<button class="button">' . esc_html__( 'Filter', 'dr-wallet' ) . '</button></form></div><div class="drw-card">';
		$this->audit_table( $res['rows'] );
		$this->pager( $res['total'], 30, $page );
		echo '</div>';
	}

	private function tab_withdrawals(): void {
		$this->section(
			__( 'Withdrawal settings', 'dr-wallet' ),
			array( 'withdrawals' ),
			function ( $row, $text, $v, $e, $flag ) {
				$old = null;
				$row( __( 'Minimum withdrawal', 'dr-wallet' ), 'withdraw_min', $text( 'withdraw_min' ) );
				$wsel = '<select name="withdraw_mode">';
				foreach ( array( 'closed' => __( 'Closed (nobody)', 'dr-wallet' ), 'all' => __( 'All logged-in customers', 'dr-wallet' ), 'selected' => __( 'Selected customers only', 'dr-wallet' ) ) as $k => $label ) {
					$wsel .= '<option value="' . esc_attr( $k ) . '"' . selected( $v( 'withdraw_mode' ), $k, false ) . '>' . esc_html( $label ) . '</option>';
				}
				$row( __( 'Who can request a withdrawal', 'dr-wallet' ), 'withdraw_mode', $wsel . '</select>', __( 'Off for everyone until you choose. Needs the "Withdrawals" feature switch above too.', 'dr-wallet' ) );
				$row( __( 'Customers allowed to withdraw', 'dr-wallet' ), 'withdraw_users', '<textarea name="withdraw_users" rows="2">' . esc_textarea( $v( 'withdraw_users' ) ) . '</textarea>', __( 'User ids, logins or emails, separated by commas, when the mode is "Selected customers only".', 'dr-wallet' ) );
			},
			true
		);
		$q      = new AdminQueries();
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'pending'; // phpcs:ignore WordPress.Security.NonceVerification
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$res    = $q->withdrawals( $status, $page, 30 );
		echo '<div class="drw-card"><p class="drw-subnav">';
		foreach ( array( 'pending' => __( 'Pending', 'dr-wallet' ), 'approved' => __( 'Approved', 'dr-wallet' ), 'rejected' => __( 'Rejected', 'dr-wallet' ), 'all' => __( 'All', 'dr-wallet' ) ) as $k => $label ) {
			printf( '<a href="%s" class="%s">%s</a> ', esc_url( $this->url( 'withdrawals', array( 'status' => $k ) ) ), esc_attr( $k === $status ? 'is-active' : '' ), esc_html( $label ) );
		}
		echo '</p>';
		if ( empty( $res['rows'] ) ) {
			echo '<p>' . esc_html__( 'No withdrawal requests.', 'dr-wallet' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped drw-table"><thead><tr><th>#</th><th>' . esc_html__( 'Customer', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Amount', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Customer note', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Status', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Decision', 'dr-wallet' ) . '</th></tr></thead><tbody>';
		foreach ( $res['rows'] as $w ) {
			$id = (int) $w['id'];
			echo '<tr><td>' . (int) $id . '</td><td>' . esc_html( $this->userLabel( (int) $w['user_id'] ) ) . '</td><td>' . esc_html( $this->money( $w['amount'] ) . ' ' . $w['currency'] ) . '</td><td>' . esc_html( (string) $w['note'] ) . '</td><td>' . esc_html( $w['status'] ) . '</td><td>';
			if ( 'pending' === $w['status'] ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-inline">';
				wp_nonce_field( 'dr_wallet_withdraw_' . $id );
				echo '<input type="hidden" name="action" value="dr_wallet_withdraw" /><input type="hidden" name="withdrawal_id" value="' . (int) $id . '" />';
				echo '<input type="text" name="admin_note" placeholder="' . esc_attr__( 'Admin note', 'dr-wallet' ) . '" /> ';
				echo '<button class="button button-primary" name="decision" value="approve">' . esc_html__( 'Approve', 'dr-wallet' ) . '</button> ';
				echo '<button class="button" name="decision" value="reject">' . esc_html__( 'Reject', 'dr-wallet' ) . '</button></form>';
			} else {
				echo esc_html( (string) $w['admin_note'] );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		$this->pager( $res['total'], 30, $page );
		echo '</div>';
	}

	private function tab_customers(): void {
		$term = isset( $_GET['user_q'] ) ? sanitize_text_field( wp_unslash( $_GET['user_q'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<div class="drw-card"><form method="get" class="drw-inline"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" /><input type="hidden" name="tab" value="customers" />';
		echo '<input type="text" name="user_q" value="' . esc_attr( $term ) . '" placeholder="' . esc_attr__( 'Customer id, login or email', 'dr-wallet' ) . '" /> <button class="button">' . esc_html__( 'Search', 'dr-wallet' ) . '</button></form></div>';
		if ( '' === $term ) {
			return;
		}
		$uid = $this->resolveUser( $term );
		if ( null === $uid ) {
			$found = get_users( array( 'search' => '*' . $term . '*', 'search_columns' => array( 'user_login', 'user_email', 'user_nicename', 'display_name' ), 'number' => 10, 'fields' => array( 'ID', 'display_name', 'user_email' ) ) );
			echo '<div class="drw-card">';
			if ( empty( $found ) ) {
				echo '<p>' . esc_html__( 'No customer found.', 'dr-wallet' ) . '</p>';
			} else {
				echo '<ul>';
				foreach ( $found as $u ) {
					printf( '<li><a href="%s">%s &lt;%s&gt; #%d</a></li>', esc_url( $this->url( 'customers', array( 'user_q' => (string) $u->ID ) ) ), esc_html( $u->display_name ), esc_html( $u->user_email ), (int) $u->ID );
				}
				echo '</ul>';
			}
			echo '</div>';
			return;
		}
		$this->customer_panel( $uid );
	}

	private function customer_panel( int $uid ): void {
		$q       = new AdminQueries();
		$ledger  = Plugin::ledger();
		$batches = $q->userBatches( $uid );
		$labels  = $this->scope_labels( $batches );
		echo '<div class="drw-card"><h2>' . esc_html( $this->userLabel( $uid ) ) . '</h2><p>';
		foreach ( $ledger->balances( $uid ) as $c => $m ) {
			echo '<span class="drw-chip">' . esc_html( $m->toDecimalString( 2 ) . ' ' . $c ) . '</span> ';
		}
		echo '</p><h3>' . esc_html__( 'Batches', 'dr-wallet' ) . '</h3>';
		if ( empty( $batches ) ) {
			echo '<p>' . esc_html__( 'No batches.', 'dr-wallet' ) . '</p>';
		} else {
			echo '<table class="widefat striped drw-table"><thead><tr><th>#</th><th>' . esc_html__( 'Currency', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Remaining', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Expires', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Scope', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Source', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Status', 'dr-wallet' ) . '</th></tr></thead><tbody>';
			foreach ( $batches as $b ) {
				$scope = Scope::decode( isset( $b['scope'] ) ? $b['scope'] : null );
				printf(
					'<tr><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
					(int) $b['id'],
					esc_html( $b['currency'] ),
					esc_html( $this->money( $b['remaining'] ) ),
					esc_html( empty( $b['expires_at'] ) ? __( 'Open', 'dr-wallet' ) : $this->local( $b['expires_at'] ) ),
					esc_html( null === $scope ? __( 'Any product', 'dr-wallet' ) : Scope::summary( $scope, $labels, __( 'Products', 'dr-wallet' ), __( 'Categories', 'dr-wallet' ) ) ),
					esc_html( $b['source'] ),
					esc_html( $b['status'] )
				);
			}
			echo '</tbody></table>';
		}
		echo '<h3>' . esc_html__( 'Recent transactions', 'dr-wallet' ) . '</h3>';
		$tx = $q->userTransactions( $uid );
		if ( empty( $tx ) ) {
			echo '<p>' . esc_html__( 'No transactions.', 'dr-wallet' ) . '</p>';
		} else {
			echo '<table class="widefat striped drw-table"><thead><tr><th>' . esc_html__( 'Date', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Type', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Amount', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Details', 'dr-wallet' ) . '</th></tr></thead><tbody>';
			foreach ( $tx as $t ) {
				$type = \DrWallet\LegacyTx::direction( $t );
				$type = '' !== $type ? $type : ( isset( $t['type'] ) && '' !== (string) $t['type'] ? $t['type'] : ( isset( $t['category'] ) ? $t['category'] : '' ) );
				$cur  = isset( $t['currency'] ) ? ' ' . $t['currency'] : '';
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
					esc_html( isset( $t['date'] ) ? get_date_from_gmt( (string) $t['date'], 'Y-m-d H:i' ) : '' ),
					esc_html( (string) $type ),
					esc_html( $this->money( isset( $t['amount'] ) ? $t['amount'] : '0' ) . $cur ),
					esc_html( isset( $t['details'] ) ? (string) $t['details'] : '' )
				);
			}
			echo '</tbody></table>';
		}
		echo '</div>';
		$this->adjust_form( $uid );
	}

	/** @param array[] $batches @return array<string,string> */
	private function scope_labels( array $batches ): array {
		$labels = array();
		foreach ( $batches as $b ) {
			$s = Scope::decode( isset( $b['scope'] ) ? $b['scope'] : null );
			if ( null === $s ) {
				continue;
			}
			$ids = $s['products'];
			foreach ( isset( $s['variations'] ) ? $s['variations'] : array() as $pid => $vids ) {
				$ids = array_merge( $ids, array( (int) $pid ), $vids );
			}
			foreach ( $ids as $id ) {
				$labels[ 'p:' . $id ] = ProductPicker::productLabel( (int) $id );
			}
			foreach ( $s['categories'] as $id ) {
				$t                    = get_term( $id, 'product_cat' );
				$labels[ 'c:' . $id ] = ( $t && ! is_wp_error( $t ) ) ? $t->name : '#' . $id;
			}
		}
		return $labels;
	}

	private function adjust_form( int $uid ): void {
		$f   = $this->take( 'adjform' ); // Its own key: a rejected adjust must never pre-fill the Settings form.
		$old = isset( $f['input'] ) && is_array( $f['input'] ) ? $f['input'] : array();
		$err = isset( $f['errors'] ) && is_array( $f['errors'] ) ? $f['errors'] : array();
		$v   = function ( $k, $d = '' ) use ( $old ) {
			return isset( $old[ $k ] ) && is_scalar( $old[ $k ] ) ? (string) $old[ $k ] : $d;
		};
		$e   = function ( $k ) use ( $err ) {
			return isset( $err[ $k ] ) ? '<span class="drw-err">' . esc_html( $this->tr( $err[ $k ] ) ) . '</span>' : '';
		};
		echo '<div class="drw-card"><h2>' . esc_html__( 'Add or deduct balance', 'dr-wallet' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-form" novalidate>';
		wp_nonce_field( 'dr_wallet_adjust' );
		echo '<input type="hidden" name="action" value="dr_wallet_adjust" /><input type="hidden" name="user" value="' . (int) $uid . '" /><input type="hidden" name="token" value="' . esc_attr( wp_generate_uuid4() ) . '" />';
		echo $e( 'user' ) . $e( 'token' ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in closure.

		echo '<div class="drw-row"><label>' . esc_html__( 'Operation', 'dr-wallet' ) . '</label><label><input type="radio" name="op" value="add"' . checked( $v( 'op', 'add' ), 'add', false ) . ' /> ' . esc_html__( 'Add', 'dr-wallet' ) . '</label> <label><input type="radio" name="op" value="deduct"' . checked( $v( 'op' ), 'deduct', false ) . ' /> ' . esc_html__( 'Deduct', 'dr-wallet' ) . '</label>' . $e( 'op' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="drw-row"><label for="drw-currency">' . esc_html__( 'Currency', 'dr-wallet' ) . '</label><select id="drw-currency" name="currency">';
		foreach ( Currency::all() as $c ) {
			printf( '<option value="%1$s"%2$s>%1$s</option>', esc_attr( $c ), selected( strtoupper( $v( 'currency', Currency::base() ) ), $c, false ) );
		}
		echo '</select>' . $e( 'currency' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="drw-row"><label for="drw-amount">' . esc_html__( 'Amount', 'dr-wallet' ) . '</label><input id="drw-amount" type="text" inputmode="decimal" name="amount" value="' . esc_attr( $v( 'amount' ) ) . '" required />' . $e( 'amount' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<div class="drw-row"><label for="drw-reason">' . esc_html__( 'Reason (required)', 'dr-wallet' ) . '</label><textarea id="drw-reason" name="reason" rows="2" required>' . esc_textarea( $v( 'reason' ) ) . '</textarea>' . $e( 'reason' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput

		echo '<div class="drw-row"><label>' . esc_html__( 'Expiry (when adding)', 'dr-wallet' ) . '</label>';
		// The date box sits right after "Expires at" and shows only while that choice is ticked (picker.js; without JS it stays visible).
		echo '<span class="drw-expiry" data-drw-expiry>';
		echo '<label><input type="radio" name="expiry_mode" value="open"' . checked( $v( 'expiry_mode', 'open' ), 'open', false ) . ' /> ' . esc_html__( 'Open (never expires)', 'dr-wallet' ) . '</label>';
		echo '<label><input type="radio" name="expiry_mode" value="date"' . checked( $v( 'expiry_mode' ), 'date', false ) . ' /> ' . esc_html__( 'Expires at', 'dr-wallet' ) . '</label>';
		echo '<input type="datetime-local" name="expires_at" value="' . esc_attr( $v( 'expires_at' ) ) . '" data-drw-expiry-date /></span>' . $e( 'expiry_mode' ) . $e( 'expires_at' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput

		$state  = PickerInput::state( $old, 'scope' );
		$target = $v( 'scope_target' );
		if ( '' === $target ) { // Older refill without a type: show the list that holds something.
			$target = ! empty( $state['scope']['products'] ) || ! empty( $state['scope']['variations'] ) ? 'product' : ( ! empty( $state['scope']['categories'] ) ? 'category' : 'all' );
		}
		echo '<div class="drw-box"><h3>' . esc_html__( 'Scope (optional)', 'dr-wallet' ) . '</h3>';
		echo ProductPicker::render( // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
			'scope',
			$target,
			$state,
			array(
				'label'   => __( 'Can pay for', 'dr-wallet' ),
				'help'    => __( 'Add: the balance can only pay for these categories / products / variations. Deduct: only batches whose scope is fully inside this selection are debited; "Any product" debits any batch.', 'dr-wallet' ),
				'targets' => array(
					'all'      => array( __( 'Any product (no scope)', 'dr-wallet' ), '' ),
					'category' => array( __( 'A category (or categories)', 'dr-wallet' ), 'category' ),
					'product'  => array( __( 'Products and variations', 'dr-wallet' ), 'product' ),
				),
			)
		);
		echo $e( 'scope' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in closure.

		echo '<div class="drw-row"><label>&nbsp;</label><label><input type="checkbox" name="notify" value="1"' . checked( $v( 'notify' ), '1', false ) . ' /> ' . esc_html__( 'Notify the customer by email', 'dr-wallet' ) . '</label></div>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Apply', 'dr-wallet' ) . '</button></p></form></div>';
	}

	/**
	 * The Settings form's text fields as they are saved now (what the form shows, and what an export carries).
	 *
	 * @return array<string,string>
	 */
	private function settings_form_fields(): array {
		$gate = Settings::topup_gate();
		$cb   = Settings::cashback();
		$users = array_map( 'strval', $gate['users'] ); // Ids: a login with a space or made of digits cannot be misread.
		$cur = array(
			'topup_mode'          => $gate['mode'],
			'topup_users'         => implode( ', ', $users ),
			'rate_source'         => Settings::rate_source(),
			'usd_egp_rate'        => (string) get_option( 'dr_wallet_usd_egp_rate', '' ),
			'legacy_currency'     => strtoupper( (string) get_option( 'dr_wallet_legacy_currency', '' ) ), // Only what the admin chose.
			'expiry_notice_hours' => (string) Settings::expiry_notice_hours(),
			'cashback_type'       => $cb['type'],
			'cashback_value'      => $cb['value'],
			'cashback_max'        => $cb['max'],
			'cashback_expiry_days' => (string) $cb['expiry_days'],
			'refund_expiry_days'  => (string) Settings::refund_expiry_days(),
			'withdraw_min'        => Settings::withdraw_min(),
			'withdraw_mode'       => Settings::withdraw_gate()['mode'],
			'withdraw_users'      => implode( ', ', Settings::withdraw_gate()['users'] ),
			'topup_min'           => Settings::topup_min(),
			'topup_max'           => Settings::topup_max(),
			'topup_fee_percent'   => Settings::topup_fee()['percent'],
			'topup_fee_fixed'     => Settings::topup_fee()['fixed'],
			'topup_expiry_days'   => (string) Settings::topup_expiry_days(),
			'code_attempts_max'   => (string) Settings::code_attempts_max(),
			'code_guard_account_max'  => (string) Settings::code_guard()['account_max'],
			'code_guard_account_lock' => (string) Settings::code_guard()['account_lock_minutes'],
			'code_guard_group_hours'  => (string) Settings::code_guard()['group_lock_hours'],
			'code_guard_accounts'     => (string) Settings::code_guard()['accounts'],
			'behind_cloudflare'       => 1 === (int) get_option( 'dr_wallet_behind_cloudflare', 0 ) ? '1' : '0',
			'code_guard_site_max' => (string) Settings::code_guard()['site_max'],
			'code_guard_pause'    => Settings::code_guard()['pause'] ? '1' : '0',
			'currencies'          => implode( ', ', Currency::all() ),
			'phone_digits'        => (string) Settings::phone_digits(),
			'platform_cashback_days' => (string) Settings::platform_cashback_days(),
			'order_gift_days'     => (string) \DrWallet\Codes\OrderGift::days(),
			'api_rate_limit'      => (string) Settings::api_rate_limit(),
			'connector_mode'      => Settings::connector_mode(),
			'connector_mute_emails' => 1 === (int) get_option( 'dr_wallet_connector_mute_emails', 0 ) ? '1' : '0',
		);
		foreach ( array( 'signup', 'review', 'visit' ) as $a ) {
			$cur[ 'act_' . $a . '_amount' ]      = Settings::action( $a )['amount']->toPlainString() ?: '0';
			$cur[ 'act_' . $a . '_currency' ]    = Settings::action( $a )['currency'];
			$cur[ 'act_' . $a . '_expiry_days' ] = (string) Settings::action( $a )['expiry_days'];
		}
		$ref                                  = Settings::action( 'referral' );
		$cur['act_referral_referrer_amount']  = $ref['amount']->toPlainString() ?: '0';
		$cur['act_referral_referee_amount']   = $ref['referee_amount']->toPlainString() ?: '0';
		$cur['act_referral_currency']         = $ref['currency'];
		$cur['act_referral_expiry_days']      = (string) $ref['expiry_days'];
		return $cur;
	}

	/** @return string[] Currencies that hold balances, withdrawals or codes (they cannot leave the currency list). */
	private function currencies_in_use(): array {
		global $wpdb;
		$sql = 'SELECT DISTINCT currency FROM ' . Tables::batches()
			. ' UNION SELECT DISTINCT currency FROM ' . Tables::withdrawals()
			. ' UNION SELECT DISTINCT currency FROM ' . Tables::codes() . ' WHERE currency IS NOT NULL AND currency <> \'\'';
		$out  = array();
		$rows = $wpdb->get_col( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- table names only.
		if ( '' !== (string) $wpdb->last_error ) {
			return Currency::all(); // Unknown: fail closed (no current currency may be removed).
		}
		foreach ( (array) $rows as $c ) {
			$c = strtoupper( trim( (string) $c ) );
			if ( '' !== $c ) {
				$out[] = $c;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The whole Settings form as it would be posted: text fields, every switch as '0'/'1', lists and the form markers.
	 * Used by the settings export and as the base an import is merged into.
	 *
	 * @return array<string,mixed>
	 */
	public function settings_form_state(): array {
		$form = $this->settings_form_fields();
		$form['features'] = array();
		foreach ( Settings::feature_map() as $k => $on ) {
			$form['features'][ $k ] = $on ? '1' : '0';
		}
		foreach ( array( 'signup', 'review', 'visit', 'referral' ) as $a ) {
			$form[ 'act_' . $a ] = ! empty( Settings::action( $a )['enabled'] ) ? '1' : '0';
		}
		$form['act_sell']                 = (int) get_option( 'dr_wallet_act_sell', 0 ) ? '1' : '0';
		$form['act_review_approved_only'] = ! empty( Settings::action( 'review' )['approved_only'] ) ? '1' : '0';
		$form['act_form']                 = '1';
		$form['rule_types']               = array();
		foreach ( RuleTypes::enabledMap() as $t => $on ) {
			$form['rule_types'][ $t ] = $on ? '1' : '0';
		}
		$form['rule_types_form']    = '1';
		// Site-specific ids: never exported, but kept as they are when settings are imported (SettingsTransfer::EXCLUDED).
		$form['order_gift_products']   = array_map( 'strval', (array) get_option( \DrWallet\Codes\OrderGift::OPT_PRODUCTS, array() ) );
		$form['order_gift_categories'] = array_map( 'strval', (array) get_option( \DrWallet\Codes\OrderGift::OPT_CATEGORIES, array() ) );
		$form['rates']              = array_diff_key( Settings::manual_rates(), array( Currency::base() => true ) );
		$form['topup_gateways']     = Settings::topup_gateways();
		$form['gateway_kinds']      = Gateways::overrides();
		$form['gateway_kinds_form'] = '1';
		return $form;
	}


	/** Switches that change what the screens show: the page reloads after they are saved. */
	const RELOAD_SWITCHES = array( 'codes', 'codes_wallet_credit', 'codes_cart_discount', 'codes_gift_cards', 'codes_customers', 'code_period_limit', 'code_cashback', 'code_guard', 'order_gift', 'api', 'discount_rules', 'wallets_filters', 'custom_currencies', 'settings_transfer', 'admin_lang_switch', 'connector', 'topup', 'topup_gateway_charge', 'gateway_autodetect' );

	/** Switches shown on the Settings tab; every other switch sits in the tab it belongs to (one place each). */
	const SETTINGS_SWITCHES = array( 'wallet_payment', 'partial_payment', 'refunds', 'transfers', 'one_offer', 'wallet_page', 'account_design', 'expiry', 'expiry_notice', 'admin_lang_switch', 'topup', 'topup_gateway_charge', 'topup_coupons', 'gateway_autodetect', 'topup_gateways_auto', 'actions', 'act_signup', 'act_review', 'act_visit', 'act_referral', 'act_sell', 'sell_content', 'connector', 'platform_cashback', 'custom_currencies', 'settings_transfer' );

	/** Field helpers of an instant-save section: row, text input, current value, error (none), flag. */
	private function ui(): array {
		$cur  = $this->settings_form_fields();
		$e    = static function ( $k ) {
			return '';
		};
		$flag = static function ( string $field, bool $saved ): bool {
			return $saved;
		};
		$v    = static function ( $k ) use ( $cur ) {
			return isset( $cur[ $k ] ) && is_scalar( $cur[ $k ] ) ? (string) $cur[ $k ] : '';
		};
		$row  = static function ( $label, $field, $input, $help = '' ) {
			echo '<div class="drw-row"><label>' . esc_html( $label ) . '</label><div>' . $input . ( '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- inputs built escaped.
		};
		$text = static function ( $field, $help = '' ) use ( $v ) {
			return '<input type="text" name="' . esc_attr( $field ) . '" value="' . esc_attr( $v( $field ) ) . '" />';
		};
		return array( $row, $text, $v, $e, $flag );
	}

	/**
	 * A tab's own settings: its switches and fields, each saved as soon as it changes.
	 *
	 * @param string[]      $switches Feature keys (and act_* keys) of this tab.
	 * @param callable|null $body     fn($row, $text, $v, $e, $flag): the tab's fields.
	 * @param bool          $folded   Shown folded (click to open), for long settings above a list.
	 */
	private function section( string $title, array $switches, ?callable $body = null, bool $folded = false ): void {
		list( $row, $text, $v, $e, $flag ) = $this->ui();
		echo $folded ? '<details class="drw-card drw-tabcard drw-form" data-drw-instant><summary><strong>' . esc_html( $title ) . '</strong></summary>' : '<div class="drw-card drw-tabcard drw-form" data-drw-instant>';
		if ( ! empty( $switches ) ) {
			$this->features_panel( Settings::feature_map(), null, $flag, $switches, $folded ? ' ' : $title );
		} else {
			echo '<h2>' . esc_html( $title ) . '</h2>';
		}
		if ( null !== $body ) {
			$body( $row, $text, $v, $e, $flag );
		}
		echo $folded ? '</details>' : '</div>';
	}

	private function tab_cashback(): void {
		$this->section(
			__( 'Cashback settings', 'dr-wallet' ),
			array( 'cashback', 'code_cashback', 'cashback_purchase_only' ),
			function ( $row, $text, $v, $e, $flag ) {
				$old = null;
				echo '<h3>' . esc_html__( 'General cashback (every order)', 'dr-wallet' ) . '</h3>';
				$ct = '<select name="cashback_type"><option value="percent"' . selected( $v( 'cashback_type' ), 'percent', false ) . '>' . esc_html__( 'Percent', 'dr-wallet' ) . '</option><option value="fixed"' . selected( $v( 'cashback_type' ), 'fixed', false ) . '>' . esc_html__( 'Fixed amount', 'dr-wallet' ) . '</option></select>';
				$row( __( 'Cashback type', 'dr-wallet' ), 'cashback_type', $ct );
				$row( __( 'Cashback value', 'dr-wallet' ), 'cashback_value', $text( 'cashback_value' ), __( 'Percent: 0-100.', 'dr-wallet' ) );
				$row( __( 'Cashback cap (0 = none)', 'dr-wallet' ), 'cashback_max', $text( 'cashback_max' ) );
				$row( __( 'Cashback expiry (days, 0 = open)', 'dr-wallet' ), 'cashback_expiry_days', $text( 'cashback_expiry_days' ) );
			},
			true
		);
		( new CashbackRulesAdmin() )->render();
	}

	private function tab_bonus(): void {
		( new BonusOffersAdmin() )->render();
	}

	private function tab_settings(): void {
		$f   = $this->take( 'setform' );
		$old = isset( $f['input'] ) && is_array( $f['input'] ) ? $f['input'] : null;
		$err = isset( $f['errors'] ) && is_array( $f['errors'] ) ? $f['errors'] : array();
		$e   = function ( $k ) use ( $err ) {
			return isset( $err[ $k ] ) ? '<span class="drw-err">' . esc_html( $this->tr( $err[ $k ] ) ) . '</span>' : '';
		};
		$cur = $this->settings_form_fields();
		// Checkboxes and the gateway list: saved values, or the rejected input when the form is shown again.
		$flag = function ( string $field, bool $saved ) use ( $old ): bool {
			return null !== $old ? isset( $old[ $field ] ) && '1' === (string) $old[ $field ] : $saved;
		};
		$gwSel = null !== $old
			? ( isset( $old['topup_gateways'] ) && is_array( $old['topup_gateways'] ) ? array_map( 'strval', $old['topup_gateways'] ) : array() )
			: Settings::topup_gateways();
		$v = function ( $k ) use ( $old, $cur ) {
			return null !== $old && isset( $old[ $k ] ) && is_scalar( $old[ $k ] ) ? (string) $old[ $k ] : $cur[ $k ];
		};
		$feat = Settings::feature_map(); // With the legacy fallback of the two top-up switches (what runs today).
		if ( null !== $old ) {
			foreach ( array_keys( $feat ) as $k ) {
				$feat[ $k ] = isset( $old['features'][ $k ] ) && '1' === (string) $old['features'][ $k ];
			}
		}
		$row = function ( $label, $field, $input, $help = '' ) use ( $e ) {
			echo '<div class="drw-row"><label>' . esc_html( $label ) . '</label><div>' . $input . $e( $field ) . ( '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- inputs built with esc_attr below.
		};
		$text = function ( $field, $help = '' ) use ( $v ) {
			return '<input type="text" name="' . esc_attr( $field ) . '" value="' . esc_attr( $v( $field ) ) . '" />';
		};

		echo '<div class="drw-form" data-drw-instant>';
		echo '<div class="drw-card drw-features">';
		$this->features_panel( $feat, $old, $flag, self::SETTINGS_SWITCHES );
		echo '</div>';

		echo '<div class="drw-card"><h2>' . esc_html__( 'Top-up gate', 'dr-wallet' ) . '</h2>';
		$sel = '<select name="topup_mode">';
		foreach ( array( 'closed' => __( 'Closed (nobody)', 'dr-wallet' ), 'all' => __( 'All logged-in customers', 'dr-wallet' ), 'selected' => __( 'Selected customers only', 'dr-wallet' ) ) as $k => $label ) {
			$sel .= '<option value="' . esc_attr( $k ) . '"' . selected( $v( 'topup_mode' ), $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$row( __( 'Mode', 'dr-wallet' ), 'topup_mode', $sel . '</select>', __( 'The top-up page is also hidden unless the "Customer top-up" feature above is on.', 'dr-wallet' ) );
		$row( __( 'Selected customers', 'dr-wallet' ), 'topup_users', '<textarea name="topup_users" rows="2">' . esc_textarea( $v( 'topup_users' ) ) . '</textarea>', __( 'User ids, logins or emails, separated by commas. Only existing users are accepted.', 'dr-wallet' ) );
		$row( __( 'Minimum per top-up', 'dr-wallet' ), 'topup_min', $text( 'topup_min' ), __( 'Same number in every currency (no conversion). Default 1. Cannot exceed the maximum.', 'dr-wallet' ) );
		$row( __( 'Maximum per top-up', 'dr-wallet' ), 'topup_max', $text( 'topup_max' ), __( 'Default 100000.', 'dr-wallet' ) );
		$row( __( 'Top-up expiry (days, 0 = open)', 'dr-wallet' ), 'topup_expiry_days', $text( 'topup_expiry_days' ) );
		$gwHtml = '';
		$known  = $this->gateway_list();
		$offIds = Topup::offlineGateways();
		foreach ( $known as $id => $title ) {
			$off     = in_array( $id, $offIds, true );
			$gwHtml .= '<label><input type="checkbox" name="topup_gateways[]" value="' . esc_attr( $id ) . '"' . checked( in_array( $id, $gwSel, true ), true, false ) . ' /> ' . esc_html( $title . ' (' . $id . ')' . ( $off ? ' - ' . __( 'offline', 'dr-wallet' ) : '' ) ) . '</label><br />';
		}
		$gwHtml = '' === $gwHtml ? '<em>' . esc_html__( 'No payment gateways found.', 'dr-wallet' ) . '</em>' : $gwHtml;
		$row( __( 'Payment gateways allowed for top-up', 'dr-wallet' ), 'topup_gateways', $gwHtml, __( 'Only the ticked gateways are offered when a customer pays a top-up order. With none ticked, top-up cannot be paid and the customer page says so.', 'dr-wallet' ) );
		$offSel = TopupPolicy::offlineSelected( $gwSel, $offIds );
		if ( ! empty( $offSel ) ) {
			$procIds = Topup::processingGateways();
			/* translators: 1: selected offline gateway ids, 2: gateway ids credited at Processing ("-" when none). */
			$warn = __( 'Warning: an offline gateway is selected (%1$s). Money is not collected online, so the wallet is credited only when the order is moved to Processing (only for: %2$s) or to Completed (every gateway). Check the payment before you do that.', 'dr-wallet' );
			echo '<p class="drw-err">' . esc_html( sprintf( $warn, implode( ', ', $offSel ), empty( $procIds ) ? '-' : implode( ', ', $procIds ) ) ) . '</p>';
		}
		$row( __( 'Gateway charge percentage (0-100)', 'dr-wallet' ), 'topup_fee_percent', $text( 'topup_fee_percent' ) );
		$row( __( 'Gateway charge fixed amount', 'dr-wallet' ), 'topup_fee_fixed', $text( 'topup_fee_fixed' ), __( 'Same number in every currency.', 'dr-wallet' ) );
		echo '</div>';

		$this->gateways_card( $row, $old );

		$this->actions_card( $row, $text, $v, $e, $flag );

		$info = Settings::rate_info();
		echo '<div class="drw-card"><h2>' . esc_html__( 'Exchange rate and expiry', 'dr-wallet' ) . '</h2>';
		if ( ! empty( $feat['custom_currencies'] ) ) {
			$this->currencies_rows( $row, $text, $v, $old );
		}
		$fox    = Settings::fox_provider();
		$foxRate = $fox->rate( 'USD', 'EGP' );
		if ( empty( $feat['custom_currencies'] ) ) {
			echo '<p class="drw-rate"><strong>' . esc_html__( 'Rate in force (USD→EGP):', 'dr-wallet' ) . '</strong> ';
			if ( null === $info['rate'] ) {
				echo '<span class="drw-err">' . esc_html__( 'none available - cross-currency payments are refused', 'dr-wallet' ) . '</span>';
			} else {
				echo esc_html( $info['rate']->toPlainString() ) . ' (' . esc_html( 'fox' === $info['source'] ? __( 'source: FOX', 'dr-wallet' ) : __( 'source: manual value', 'dr-wallet' ) ) . ')';
			}
			echo '<br />' . esc_html__( 'Read from FOX (read-only):', 'dr-wallet' ) . ' ' . esc_html( null === $foxRate ? __( 'not available', 'dr-wallet' ) : $foxRate ) . '</p>';
		}
		$src = '<label><input type="radio" name="rate_source" value="fox"' . checked( $v( 'rate_source' ), 'fox', false ) . ' /> ' . esc_html__( 'FOX currency switcher (manual value is the fallback)', 'dr-wallet' ) . '</label><br />'
			. '<label><input type="radio" name="rate_source" value="manual"' . checked( $v( 'rate_source' ), 'manual', false ) . ' /> ' . esc_html__( 'Manual', 'dr-wallet' ) . '</label>';
		$row( __( 'Rate source', 'dr-wallet' ), 'rate_source', $src );
		if ( empty( $feat['custom_currencies'] ) ) {
			echo '<div id="drw-manual-rate" class="' . esc_attr( 'manual' === $v( 'rate_source' ) ? '' : 'drw-hidden' ) . '">';
			$row( __( 'Manual rate (EGP per 1 USD)', 'dr-wallet' ), 'usd_egp_rate', $text( 'usd_egp_rate' ) );
			echo '</div>';
		}
		$lc = '<select name="legacy_currency"><option value="">' . esc_html( sprintf( /* translators: %s: currency used when nothing is chosen. */ __( 'Automatic (%s)', 'dr-wallet' ), Settings::legacy_currency() ) ) . '</option>';
		foreach ( Currency::all() as $c ) {
			$lc .= '<option value="' . esc_attr( $c ) . '"' . selected( $v( 'legacy_currency' ), $c, false ) . '>' . esc_html( $c ) . '</option>';
		}
		$row( __( 'Legacy balance currency', 'dr-wallet' ), 'legacy_currency', $lc . '</select>', __( 'Currency mirrored into the legacy wallet balance field.', 'dr-wallet' ) );
		$row( __( 'Expiry notice window (hours)', 'dr-wallet' ), 'expiry_notice_hours', $text( 'expiry_notice_hours' ), __( 'Used by the expiry notice emails and the overview.', 'dr-wallet' ) );
		echo '</div>';

		echo '<div class="drw-card"><h2>' . esc_html__( 'Refunds', 'dr-wallet' ) . '</h2>';
		$row( __( 'Refund expiry (days, 0 = open)', 'dr-wallet' ), 'refund_expiry_days', $text( 'refund_expiry_days' ) );
		$row( __( 'Platform cashback life (days)', 'dr-wallet' ), 'platform_cashback_days', $text( 'platform_cashback_days' ), __( 'Used when the platform sends cashback without its own expiry date. Default 30 (one month). Platform cashback can only pay for purchases: it is never withdrawn or transferred; for an exception, adjust the balances by hand in Wallets.', 'dr-wallet' ) );
		echo '</div>';
		echo '<div class="drw-card" data-drw-show-if="features[connector]"><h2>' . esc_html__( 'Connector (Social)', 'dr-wallet' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'A connector plugin on this site shows the wallet in Social and acts on it through the drwallet_* functions. It runs as a WordPress user that can manage WooCommerce, and names the person in Social who acted; the audit log keeps that name.', 'dr-wallet' ) . '</p>';
		$cmSel = '<select name="connector_mode">';
		foreach ( array( 'read' => __( 'Read only', 'dr-wallet' ), 'control' => __( 'Read and control', 'dr-wallet' ) ) as $k => $label ) {
			$cmSel .= '<option value="' . esc_attr( $k ) . '"' . selected( $v( 'connector_mode' ), $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$row( __( 'Connector access', 'dr-wallet' ), 'connector_mode', $cmSel . '</select>', __( 'Read only: Social can see everything but change nothing. Read and control: Social can also credit, debit, create codes, decide withdrawals, change settings and act for customers.', 'dr-wallet' ) );
		$row( __( 'Customer emails', 'dr-wallet' ), 'connector_mute_emails', '<label><input type="checkbox" name="connector_mute_emails" value="1"' . checked( $flag( 'connector_mute_emails', 1 === (int) get_option( 'dr_wallet_connector_mute_emails', 0 ) ), true, false ) . ' /> ' . esc_html__( 'Social sends the customer messages', 'dr-wallet' ) . '</label>', __( 'When ticked, the wallet stops its automatic customer emails (expiry notices, gift notices) and Social sends its own messages from the events. Emails you send on purpose (Notify the customer, Email the codes) still go out. A gift code bought for someone without an account is still emailed: it is the only way the code reaches them.', 'dr-wallet' ) );
		echo '</div>';
		echo '</div>'; // The instant-save container.
		echo '<script>(function(){var m=document.getElementById("drw-manual-rate");if(!m)return;document.querySelectorAll("input[name=rate_source]").forEach(function(r){r.addEventListener("change",function(){m.classList.toggle("drw-hidden",this.value!=="manual"||!this.checked);});});})();</script>';

		$this->transfer_card();
		$this->migration_card();
	}

	/** Settings export / import (feature `settings_transfer`). Its own forms, outside the Settings form. */
	private function transfer_card(): void {
		if ( ! Features::enabled( 'settings_transfer' ) ) {
			return;
		}
		echo '<div class="drw-card"><h2>' . esc_html__( 'Export / import settings', 'dr-wallet' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Copy these settings to another site running this plugin. The file holds the settings only: no balances, codes, rules, API keys or customer lists. An import is checked like a normal save and replaces the settings it carries; payment gateways that do not exist on this site are left out.', 'dr-wallet' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-inline">';
		wp_nonce_field( 'dr_wallet_settings_export' );
		echo '<input type="hidden" name="action" value="dr_wallet_settings_export" /><button class="button">' . esc_html__( 'Download settings file', 'dr-wallet' ) . '</button></form>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Replace the settings of this site with the imported ones?', 'dr-wallet' ) ) . '\');">';
		wp_nonce_field( 'dr_wallet_settings_import' );
		echo '<input type="hidden" name="action" value="dr_wallet_settings_import" />';
		echo '<p><label>' . esc_html__( 'Settings file', 'dr-wallet' ) . ' <input type="file" name="settings_file" accept=".json,application/json" /></label></p>';
		echo '<p><label>' . esc_html__( 'Or paste its content', 'dr-wallet' ) . '<br /><textarea name="settings_json" rows="4" cols="60"></textarea></label></p>';
		echo '<p><button class="button">' . esc_html__( 'Import settings', 'dr-wallet' ) . '</button></p></form></div>';
	}

	/**
	 * One grouped panel with every on/off switch. Field names: `features[key]`, `act_*` (wallet actions), `rule_types[type]`.
	 *
	 * @param array<string,bool> $feat Current (or rejected) feature values.
	 * @param array|null         $old  Rejected input when the form is shown again.
	 * @param callable           $flag function($field,$saved): bool.
	 */
	private function features_panel( array $feat, $old, callable $flag, ?array $only = null, string $title = '' ): void {
		$f = function ( string $key, string $label, string $help ) use ( $feat ): array {
			return array( 'key' => $key, 'name' => 'features[' . $key . ']', 'on' => ! empty( $feat[ $key ] ), 'label' => $label, 'help' => $help );
		};
		$a = function ( string $act, string $label, string $help ) use ( $flag ): array {
			return array( 'key' => 'act_' . $act, 'name' => 'act_' . $act, 'on' => $flag( 'act_' . $act, (bool) Settings::action( $act )['enabled'] ), 'label' => $label, 'help' => $help );
		};
		$groups = array(
			__( 'Wallet', 'dr-wallet' )         => array(
				$f( 'wallet_payment', __( 'Pay with wallet balance', 'dr-wallet' ), __( 'The wallet payment method at checkout.', 'dr-wallet' ) ),
				$f( 'partial_payment', __( 'Partial payment toggle', 'dr-wallet' ), __( 'The "use my wallet balance" checkbox that covers part of an order (needs wallet payment).', 'dr-wallet' ) ),
				$f( 'cashback', __( 'Cashback', 'dr-wallet' ), __( 'Credit cashback when an order completes.', 'dr-wallet' ) ),
				$f( 'refunds', __( 'Refund to wallet', 'dr-wallet' ), __( 'Return cancelled or refunded wallet payments to the wallet.', 'dr-wallet' ) ),
				$f( 'transfers', __( 'Transfers between customers', 'dr-wallet' ), __( 'Let balances move from one customer to another.', 'dr-wallet' ) ),
				$f( 'one_offer', __( 'One offer per order', 'dr-wallet' ), __( 'At checkout the customer chooses one discount (discount code, discount rule or coupon) and one cashback (code cashback, cashback rules or general cashback). Offers of the same kind never add up; until the customer chooses, the biggest one is used.', 'dr-wallet' ) ),
				$f( 'wallet_page', __( 'My wallet page', 'dr-wallet' ), __( 'My Account > My wallet: balances with expiry dates, transactions, withdrawal requests.', 'dr-wallet' ) ),
				$f( 'account_design', __( 'Designed wallet and redeem pages', 'dr-wallet' ), __( 'My wallet and Redeem a code in My Account get a card design: balance card, cashback and expiry summary, coloured transaction list, and a large code box. Off: plain tables and form. Follows the theme colours (light or dark).', 'dr-wallet' ) ),
				$f( 'withdrawals', __( 'Withdrawals', 'dr-wallet' ), __( 'Let customers request a withdrawal (only the customers chosen in the withdrawal gate below).', 'dr-wallet' ) ),
				$f( 'expiry', __( 'Balance expiry', 'dr-wallet' ), __( 'Expire balances that have an expiry date.', 'dr-wallet' ) ),
				$f( 'expiry_notice', __( 'Expiry notice emails', 'dr-wallet' ), __( 'Email customers before a balance expires.', 'dr-wallet' ) ),
				$f( 'admin_lang_switch', __( 'Arabic / English switch', 'dr-wallet' ), __( 'Links at the top of the Dr Wallet screens to show them in Arabic or English. Each admin chooses for themselves; the rest of WordPress and the shop keep the site language. Off: the site language, as before.', 'dr-wallet' ) ),
				$f( 'wallets_filters', __( 'Wallets screen: filters and sorting', 'dr-wallet' ), __( 'The Wallets tab gets filters (status, role, balance, deposits and spent ranges, cashback, expiring balance, pending withdrawal, registration and last activity dates), sorting on every column, a page size choice, and Registered / Last activity columns.', 'dr-wallet' ) ),
				$f( 'code_cashback', __( 'Cashback with a discount code', 'dr-wallet' ), __( 'A discount code can also give cashback on its order: an amount or a percent, a cap, days after the order and a last day after which it cannot be used. A code may give cashback only, with no discount. The cashback is added when the order is completed.', 'dr-wallet' ) ),
				$f( 'cashback_purchase_only', __( 'Order cashback for purchases only', 'dr-wallet' ), __( 'The cashback this plugin gives on completed orders can only pay for orders on this site: it cannot be withdrawn or transferred to another customer. Platform cashback is always like this.', 'dr-wallet' ) ),
			),
			__( 'Top-up', 'dr-wallet' )         => array(
				$f( 'topup', __( 'Customer top-up', 'dr-wallet' ), __( 'The My Account top-up page (also needs the top-up gate below).', 'dr-wallet' ) ),
				$f( 'topup_gateway_charge', __( 'Gateway charge', 'dr-wallet' ), __( 'Add a gateway charge line to top-up orders (percentage and fixed amount below).', 'dr-wallet' ) ),
				$f( 'topup_coupons', __( 'Coupons on top-up', 'dr-wallet' ), __( 'Off: coupons and codes are refused on top-ups. On: the wallet is credited the full amount entered.', 'dr-wallet' ) ),
				$f( 'gateway_autodetect', __( 'Detect payment gateways automatically', 'dr-wallet' ), __( 'Scan the payment gateways installed on this site and sort them into online payment, manual confirmation and cash on delivery. Check the result in "Payment gateways" below: a gateway that is only guessed is not offered for a gift until you confirm it.', 'dr-wallet' ) ),
				$f( 'topup_gateways_auto', __( 'Online gateways for top-up automatically', 'dr-wallet' ), __( 'Offer every enabled gateway you confirmed as online payment for top-up, in addition to the ticked ones (needs automatic gateway detection).', 'dr-wallet' ) ),
			),
			__( 'Codes', 'dr-wallet' )          => array(
				$f( 'codes', __( 'Codes (master switch)', 'dr-wallet' ), __( 'Redeem page, cart discount codes and gift cards. Off keeps existing codes but stops all use.', 'dr-wallet' ) ),
				$f( 'codes_wallet_credit', __( 'Wallet-credit codes', 'dr-wallet' ), __( 'Codes that add credit to the wallet.', 'dr-wallet' ) ),
				$f( 'code_guard', __( 'Stronger protection against guessing codes', 'dr-wallet' ), __( '5 wrong codes on an account stop code redemption on it for an hour. When 3 accounts are stopped like that from the same connection or device within 24 hours, their wallets are frozen (no wallet page, no paying with the balance, no withdrawal) until an admin unfreezes them after a review (Wallets tab), the customers and the admin get an email, and that connection and device cannot redeem codes for 24 hours. IPv6 counts per network (/64). Many wrong codes on the whole site raise an alarm (email to the admin; optionally a short pause). Every lock is in the Audit log. Codes stay 32 random characters (160 bits): they cannot be guessed; this stops anyone from trying.', 'dr-wallet' ) ),
				$f( 'code_period_limit', __( 'Code uses per day, week or month', 'dr-wallet' ), __( 'Create codes gets "Uses per period": a code allows that many uses a day, a week or a month (all customers together), stops when they are taken and works again next period, until it expires. Codes issued for a customer (gift codes, order gift codes) are used once and never get it.', 'dr-wallet' ) ),
				$f( 'code_used_notice', __( '"Already redeemed" message', 'dr-wallet' ), __( 'Redeem Code tells the customer "This code has already been redeemed." for a used code, including a gift code and an order gift code, instead of "Invalid code".', 'dr-wallet' ) ),
				$f( 'codes_cart_discount', __( 'Cart-discount codes', 'dr-wallet' ), __( 'Codes that discount the cart at checkout.', 'dr-wallet' ) ),
				$f( 'codes_gift_cards', __( 'Gift cards', 'dr-wallet' ), __( 'Gift codes that create a game order.', 'dr-wallet' ) ),
				$f( 'buy_as_gift', __( 'Buy as a gift', 'dr-wallet' ), __( 'A game option: the buyer gets a gift code to show, or sends it to a registered customer.', 'dr-wallet' ) ),
				$f( 'no_refund_consent', __( 'No-refund consent before payment', 'dr-wallet' ), __( 'A cart with a gift, or with a product marked "Code product: no refund once paid", can only be paid after the customer accepts that the code or gift cannot be refunded once paid. Works in the classic checkout and the Checkout block; the time of the consent is kept on the order.', 'dr-wallet' ) ),
				$f( 'gift_email_only', __( 'Send gifts by email only', 'dr-wallet' ), __( 'The buyer can only type an email address (no phone number), sees a warning that a wrong address sends the gift to someone else with no refund or cancellation once it is sent, and must tick a confirmation before adding the gift to the cart.', 'dr-wallet' ) ),
				$f( 'order_gift', __( 'Send a completed order as a gift', 'dr-wallet' ), __( 'Customers can send a completed order (only the products or categories you choose below) to another account with a one-time code: after a warning and a tick, the code is shown once; whoever redeems it on Redeem Code gets the order, with all its details and its original date, and it leaves the sender\'s account. The code cannot be cancelled or refunded by the customer. The order screen shows the full ownership history.', 'dr-wallet' ) ),
				$f( 'codes_customers', __( 'Codes for chosen customers', 'dr-wallet' ), __( 'Create codes gets a customer search: one code that only the chosen customers can use (each up to "Uses per customer"), or a separate code for each chosen customer, locked to them, with an optional email to each. Every other customer is refused, on the website and in the app.', 'dr-wallet' ) ),
				$f( 'gift_order_upfront', __( 'Gift orders ready at payment', 'dr-wallet' ), __( 'When a gift is bought as a code, the game order is created as soon as the gift is paid, so you can prepare it. It shows in no customer account (Pending payment, under the buyer\'s name with a note) until the code is redeemed; then it moves to the account that redeemed it and goes to Processing. If someone else redeems it, the buyer gets a note that the gift was redeemed. Stock is taken once, by the purchase.', 'dr-wallet' ) ),
				$f( 'gift_pay_later', __( 'Gift orders wait for payment', 'dr-wallet' ), __( 'Any payment method may pay for a gift. An order that is not paid online waits unpaid (Pending payment, or On hold for cash on delivery), with the gift details written on it, and is never cancelled automatically. The gift is issued once you confirm the money: change the status to Processing by hand, or use the order action "Buy as a gift: payment received, issue the gift".', 'dr-wallet' ) ),
			),
			__( 'Actions', 'dr-wallet' )        => array(
				$f( 'actions', __( 'Wallet actions (master switch)', 'dr-wallet' ), __( 'Automatic credits and sell content; each one also has its own switch.', 'dr-wallet' ) ),
				$a( 'signup', __( 'New user registration', 'dr-wallet' ), __( 'Credit every new account once.', 'dr-wallet' ) ),
				$a( 'review', __( 'Product review reward', 'dr-wallet' ), __( 'Credit a customer for a product review.', 'dr-wallet' ) ),
				$a( 'visit', __( 'Daily visit reward', 'dr-wallet' ), __( 'Credit the first page view of each day.', 'dr-wallet' ) ),
				$a( 'referral', __( 'Referrals', 'dr-wallet' ), __( 'Referral links, cookie and rewards.', 'dr-wallet' ) ),
				$a( 'sell', __( 'Sell content: action switch', 'dr-wallet' ), __( 'The sell content action (needs the master switch and the shortcode switch).', 'dr-wallet' ) ),
				$f( 'sell_content', __( 'Sell content shortcode', 'dr-wallet' ), __( 'Off: the shortcode shows nothing and unlocking is refused. Past unlocks are kept.', 'dr-wallet' ) ),
			),
			__( 'Discount rules', 'dr-wallet' ) => array( $f( 'discount_rules', __( 'Discount rules (master switch)', 'dr-wallet' ), __( 'Off: no rule is applied to carts. Rules are kept.', 'dr-wallet' ) ) ), // Each rule type is switched in the Rules tab.
			__( 'Integrations', 'dr-wallet' )   => array(
				$f( 'connector', __( 'Connector (Social)', 'dr-wallet' ), __( 'A connector plugin on this site can read and, if you allow it below, change everything in the wallet for Social: wallets, history, totals, codes, gifts, withdrawals, rules and settings, and act for customers. The wallet also announces every saved change to it. Off: the connector functions answer feature_disabled and nothing is announced; the site works exactly as before.', 'dr-wallet' ) ),
				$f( 'api', __( 'Application API', 'dr-wallet' ), __( 'The signed REST API for the app connector (off by default; routes answer 503 while off).', 'dr-wallet' ) ),
				$f( 'platform_cashback', __( 'Platform cashback', 'dr-wallet' ), __( 'Lets a connector plugin on this site add cashback sent by an outside platform (for example a reward for an approved review): once per reference, with an expiry date (default: "Platform cashback life" below), cancellable for the unspent part, and readable with its remaining amount. It can only pay for purchases: never withdrawn or transferred. Expired cashback is removed on its date with a line in the customer history.', 'dr-wallet' ) ),
				$f( 'custom_currencies', __( 'Choose the wallet currencies', 'dr-wallet' ), __( 'Off: USD and EGP with one exchange rate, as before. On: set the currencies of this site and a rate for each one under "Exchange rate and expiry".', 'dr-wallet' ) ),
				$f( 'settings_transfer', __( 'Export / import settings', 'dr-wallet' ), __( 'Download these settings as a file and import them on another site running this plugin.', 'dr-wallet' ) ),
			),
		);
		if ( null !== $only ) { // One tab's own switches only.
			foreach ( $groups as $g => $items ) {
				$groups[ $g ] = array_values( array_filter( $items, static function ( $it ) use ( $only ) {
					return in_array( $it['key'], $only, true );
				} ) );
				if ( empty( $groups[ $g ] ) ) {
					unset( $groups[ $g ] );
				}
			}
		}
		if ( ' ' !== $title ) { // A folded section already shows its title.
			echo '<h2>' . esc_html( '' !== $title ? $title : __( 'Features', 'dr-wallet' ) ) . '</h2>';
		}
		echo '<p class="description">' . esc_html__( 'Each change is saved at once. Turning a feature off stops it; its data is kept.', 'dr-wallet' ) . '</p>';
		foreach ( $groups as $gtitle => $items ) {
			if ( null === $only || count( $groups ) > 1 ) {
				echo '<h3>' . esc_html( $gtitle ) . '</h3>';
			}
			echo '<ul class="drw-switches">';
			foreach ( $items as $it ) {
				printf(
					'<li><label><input type="checkbox" name="%1$s" value="1"%2$s%5$s /> <strong>%3$s</strong></label><span class="description">%4$s</span></li>',
					esc_attr( $it['name'] ),
					checked( $it['on'], true, false ),
					esc_html( $it['label'] ),
					esc_html( $it['help'] ),
					in_array( $it['key'], self::RELOAD_SWITCHES, true ) ? ' data-drw-reload' : '' // The screen shows or hides parts for it.
				);
			}
			echo '</ul>';
		}
	}

	/**
	 * Settings section "Actions": automated credits and sell content.
	 *
	 * @param callable $row  function($label,$field,$inputHtml,$help).
	 * @param callable $text function($field): text input html.
	 * @param callable $v    function($field): current value.
	 * @param callable $e    function($field): error html.
	 * @param callable $flag function($field,$saved): bool.
	 */
	private function actions_card( callable $row, callable $text, callable $v, callable $e, callable $flag ): void {
		echo '<div class="drw-card"><h2>' . esc_html__( 'Actions', 'dr-wallet' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Automatic wallet credits. Each action has its own switch (off by default), an amount, a currency and an expiry; each happens once per user (or per product / day) and writes an audit row. Switch them on in the Features panel above (they also need its "Wallet actions" master switch).', 'dr-wallet' ) . '</p>';
		$sw  = function ( string $field, string $label, string $saved ) use ( $flag ): string {
			return '<label><input type="checkbox" name="' . esc_attr( $field ) . '" value="1"' . checked( $flag( $field, (bool) Settings::action( $saved )['enabled'] ), true, false ) . ' /> ' . esc_html( $label ) . '</label>';
		};
		$cur = function ( string $field ) use ( $v ): string {
			$h = '<select name="' . esc_attr( $field ) . '">';
			foreach ( Currency::all() as $c ) {
				$h .= '<option value="' . esc_attr( $c ) . '"' . selected( $v( $field ), $c, false ) . '>' . esc_html( $c ) . '</option>';
			}
			return $h . '</select>';
		};
		$block = function ( string $act, string $title, string $help ) use ( $row, $text, $sw, $cur ): void {
			echo '<h3>' . esc_html( $title ) . '</h3>';
			unset( $help ); // The on/off switch of each action lives in the Features panel above.
			if ( 'referral' === $act ) {
				$row( __( 'Referrer amount', 'dr-wallet' ), 'act_referral_referrer_amount', $text( 'act_referral_referrer_amount' ) );
				$row( __( 'New user (referee) amount', 'dr-wallet' ), 'act_referral_referee_amount', $text( 'act_referral_referee_amount' ), __( 'Either amount may be 0 to pay only the other side.', 'dr-wallet' ) );
			} else {
				$row( __( 'Amount', 'dr-wallet' ), 'act_' . $act . '_amount', $text( 'act_' . $act . '_amount' ) );
			}
			$row( __( 'Currency', 'dr-wallet' ), 'act_' . $act . '_currency', $cur( 'act_' . $act . '_currency' ) );
			$row( __( 'Expiry (days, 0 = open)', 'dr-wallet' ), 'act_' . $act . '_expiry_days', $text( 'act_' . $act . '_expiry_days' ) );
		};
		$block( 'signup', __( 'New user registration', 'dr-wallet' ), __( 'Credited once to every new account (key signup:{user}).', 'dr-wallet' ) );
		$block( 'review', __( 'WooCommerce product review', 'dr-wallet' ), __( 'One credit per user per product (key review:{user}:{product}); replies and guest reviews earn nothing.', 'dr-wallet' ) );
		$row( __( 'Approved reviews only', 'dr-wallet' ), 'act_review_approved_only', '<label><input type="checkbox" name="act_review_approved_only" value="1"' . checked( $flag( 'act_review_approved_only', (bool) Settings::action( 'review' )['approved_only'] ), true, false ) . ' /> ' . esc_html__( 'Pay only when the review is approved', 'dr-wallet' ) . '</label>', __( 'When off, a review waiting for moderation also pays (and stays paid if it is deleted later).', 'dr-wallet' ) );
		$block( 'visit', __( 'Daily visits', 'dr-wallet' ), __( 'A logged-in customer\'s first page view of each calendar day (site time zone) is credited once (key visit:{user}:{date}).', 'dr-wallet' ) );
		$block( 'referral', __( 'Referrals', 'dr-wallet' ), __( 'A link with ?dr_ref=<user id or referral code> stores a 30-day cookie. When a new user registers from it, the referrer and the new user are credited once each. Self-referral is refused. Customers see their code and link on My Account.', 'dr-wallet' ) );
		echo '<h3>' . esc_html__( 'Sell content', 'dr-wallet' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'Shortcode: [dr-wallet-sell-content price="5" currency="USD" title="..."]hidden content[/dr-wallet-sell-content]. Customers unlock it once with their wallet balance (scoped credit is not spent). Switch it on in the Features panel above.', 'dr-wallet' ) . '</p>';
		echo '</div>';
	}

	private function migration_card(): void {
		$report = $this->take( 'report' );
		echo '<div class="drw-card"><h2>' . esc_html__( 'Migration from the legacy wallet', 'dr-wallet' ) . '</h2>';
		if ( ! Plugin::is_legacy_site() ) {
			echo '<p class="description">' . esc_html__( 'On this network, old balances are moved on the main site only, so they are never credited twice.', 'dr-wallet' ) . '</p></div>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Old balances are moved automatically in the background, in small batches. It is safe to repeat. The buttons below only report; they never change a balance.', 'dr-wallet' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Status:', 'dr-wallet' ) . '</strong> ' . esc_html( '1' === (string) get_option( Plugin::MIGRATION_DONE, '' ) ? __( 'finished', 'dr-wallet' ) : __( 'running in the background', 'dr-wallet' ) ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-inline">';
		wp_nonce_field( 'dr_wallet_migrate' );
		echo '<input type="hidden" name="action" value="dr_wallet_migrate" /><button class="button" name="mode" value="dry">' . esc_html__( 'Dry run', 'dr-wallet' ) . '</button></form> ';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-inline">';
		wp_nonce_field( 'dr_wallet_reconcile' );
		echo '<input type="hidden" name="action" value="dr_wallet_reconcile" /><button class="button">' . esc_html__( 'Reconcile (show drift)', 'dr-wallet' ) . '</button></form>';
		if ( isset( $report['kind'] ) ) {
			echo '<div class="drw-report">';
			if ( 'migrate' === $report['kind'] ) {
				$r = $report['data'];
				echo '<h3>' . esc_html( $r['dry_run'] ? __( 'Dry run result (nothing written)', 'dr-wallet' ) : __( 'Migration applied', 'dr-wallet' ) ) . '</h3><ul>';
				printf( '<li>%s: %d</li>', esc_html__( 'Users scanned', 'dr-wallet' ), (int) $r['scanned'] );
				printf( '<li>%s: %d</li>', esc_html__( 'To migrate', 'dr-wallet' ), (int) $r['to_migrate'] );
				printf( '<li>%s: %d</li>', esc_html__( 'Migrated now', 'dr-wallet' ), (int) $r['migrated'] );
				printf( '<li>%s: %d</li>', esc_html__( 'Already migrated', 'dr-wallet' ), (int) $r['already_migrated'] );
				printf( '<li>%s: %d</li>', esc_html__( 'Skipped (zero/invalid balance)', 'dr-wallet' ), (int) $r['skipped_non_positive'] );
				printf( '<li>%s: %d</li>', esc_html__( 'Skipped (already has batches, review)', 'dr-wallet' ), (int) $r['skipped_has_batches'] );
				foreach ( $r['totals'] as $c => $t ) {
					printf( '<li>%s: %s %s</li>', esc_html__( 'Amount to migrate', 'dr-wallet' ), esc_html( $t ), esc_html( $c ) );
				}
				echo '</ul>';
				foreach ( $r['errors'] as $uid => $msg ) {
					printf( '<p class="drw-err">#%d: %s</p>', (int) $uid, esc_html( $msg ) );
				}
				$this->drift_table( $r['drift'] );
			} else {
				$r = $report['data'];
				/* translators: 1: number of users checked, 2: currency. */
				echo '<h3>' . esc_html( sprintf( __( 'Reconcile: %1$d users with batches checked (%2$s)', 'dr-wallet' ), (int) $r['checked'], $r['legacy_currency'] ) ) . '</h3>';
				$this->drift_table( $r['mismatches'] );
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/** @param array[] $drift */
	private function drift_table( array $drift ): void {
		if ( empty( $drift ) ) {
			echo '<p>' . esc_html__( 'No drift: the legacy balance field matches the batches.', 'dr-wallet' ) . '</p>';
			return;
		}
		echo '<p class="drw-err">' . esc_html__( 'Drift detected (nothing was adjusted):', 'dr-wallet' ) . '</p><table class="widefat striped drw-table"><thead><tr><th>' . esc_html__( 'Customer', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Legacy field', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Batch total', 'dr-wallet' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $drift, 0, 200 ) as $d ) {
			printf( '<tr><td>%s</td><td>%s</td><td>%s</td></tr>', esc_html( $this->userLabel( (int) $d['user_id'] ) ), esc_html( (string) $d['legacy_meta'] ), esc_html( (string) $d['batch_total'] ) );
		}
		echo '</tbody></table>';
	}

	/* ------------------------------------------------------------------ */
	/* Handlers (admin-post.php)                                          */
	/* ------------------------------------------------------------------ */

	public function handle_adjust(): void {
		$this->guard( 'dr_wallet_adjust' );
		$in     = $this->clean( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- verified in guard().
		$ledger = Plugin::ledger();
		$parsed = AdjustForm::parse( is_array( $in ) ? $in : array(), $ledger->now(), wp_timezone_string(), array( $this, 'resolveUser' ) );
		$uidArg = isset( $in['user'] ) ? array( 'user_q' => (string) $in['user'] ) : array();
		if ( null === $parsed['data'] ) {
			set_transient( 'dr_wallet_adjform_' . get_current_user_id(), array( 'input' => $in, 'errors' => $parsed['errors'] ), 300 );
			$this->flash( 'error', __( 'Please fix the highlighted fields.', 'dr-wallet' ) );
			$this->redirect( 'customers', $uidArg );
		}
		$d       = $parsed['data'];
		$actor   = get_current_user_id();
		// One key per form token whatever the operation: a replayed token can never run a second (other) operation.
		$key     = 'admin:adjust:' . $d['token'];
		$details = ( 'add' === $d['op'] ? 'Manual credit: ' : 'Manual debit: ' ) . $d['reason'];
		try {
			if ( 'add' === $d['op'] ) {
				$ledger->credit(
					$d['user_id'],
					$d['currency'],
					$d['amount'],
					'admin',
					array(
						'idempotency_key' => $key,
						'expires_at'      => $d['expires_at'],
						'scope'           => $d['scope'],
						'reason'          => $d['reason'],
						'notify_customer' => $d['notify'],
						'actor_id'        => $actor,
						'details'         => $details,
					)
				);
			} else {
				$ledger->debit(
					$d['user_id'],
					$d['currency'],
					$d['amount'],
					array(
						'idempotency_key' => $key,
						'scope_filter'    => $d['scope'],
						'reason'          => $d['reason'],
						'actor_id'        => $actor,
						'details'         => $details,
					)
				);
			}
		} catch ( InsufficientBalance $ex ) {
			set_transient( 'dr_wallet_adjform_' . $actor, array( 'input' => $in, 'errors' => array() ), 300 );
			$this->flash( 'error', __( 'Insufficient balance (matching the chosen scope). Nothing was changed.', 'dr-wallet' ) );
			$this->redirect( 'customers', $uidArg );
		} catch ( NotAuthorized $ex ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		} catch ( InvalidOperation $ex ) {
			$this->flash( 'error', __( 'The operation was refused.', 'dr-wallet' ) );
			$this->redirect( 'customers', $uidArg );
		} catch ( \Throwable $ex ) {
			error_log( 'Dr Wallet: manual adjustment failed: ' . $ex->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$this->flash( 'error', __( 'Something went wrong; nothing was changed. See the error log.', 'dr-wallet' ) );
			$this->redirect( 'customers', $uidArg );
		}
		$this->flash( 'success', __( 'Balance updated.', 'dr-wallet' ) );
		if ( $d['notify'] ) {
			$this->notify( $d );
		}
		$this->redirect( 'customers', $uidArg );
	}

	/** @param array $d Parsed adjust data. */
	private function notify( array $d ): void {
		$guard = 'dr_wallet_mail_' . md5( $d['token'] );
		if ( get_transient( $guard ) ) {
			return; // Replayed form: do not email twice.
		}
		$user = get_userdata( $d['user_id'] );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			$this->flash( 'error', __( 'The customer has no valid email; no notification sent.', 'dr-wallet' ) );
			return;
		}
		set_transient( $guard, 1, DAY_IN_SECONDS );
		\DrWallet\Translations::pushUser( (int) $d['user_id'] ); // In the customer's language, not the admin's choice.
		$msg = NotifyMessage::build(
			NotifyMessage::templates(),
			array(
				'op'            => $d['op'],
				'name'          => $user->display_name,
				'amount'        => $d['amount']->toDecimalString( 2 ),
				'currency'      => $d['currency'],
				'site'          => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'reason'        => $d['reason'],
				'expires_local' => $this->local( $d['expires_at'] ),
				'balance'       => Plugin::ledger()->balance( $d['user_id'], $d['currency'] )->toDecimalString( 2 ),
			)
		);
		\DrWallet\Translations::pop();
		if ( ! wp_mail( $user->user_email, $msg['subject'], $msg['body'] ) ) {
			$this->flash( 'error', __( 'The balance was updated but the email could not be sent.', 'dr-wallet' ) );
		}
	}

	public function handle_settings(): void {
		$this->guard( 'dr_wallet_settings' );
		$in = $this->clean( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- verified in guard().
		$in = is_array( $in ) ? $in : array();
		if ( isset( $_POST['withdraw_users'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$in['withdraw_users'] = sanitize_textarea_field( wp_unslash( $_POST['withdraw_users'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( isset( $_POST['topup_users'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$in['topup_users'] = sanitize_textarea_field( wp_unslash( $_POST['topup_users'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		$in['topup_gateways'] = isset( $_POST['topup_gateways'] ) && is_array( $_POST['topup_gateways'] ) ? array_map( 'sanitize_text_field', array_map( 'wp_unslash', $_POST['topup_gateways'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput
		$this->save_settings( $in, __( 'Settings saved.', 'dr-wallet' ) );
	}

	/**
	 * Validate and store a full Settings form (normal save and import). Nothing is stored when anything is refused.
	 * Never returns: redirects to the Settings tab.
	 *
	 * @param array<string,mixed> $in Form input.
	 */
	private function save_settings( array $in, string $okMessage ): void {
		$res = $this->apply_settings( $in, get_current_user_id() );
		if ( ! empty( $res['errors'] ) ) {
			set_transient( 'dr_wallet_setform_' . get_current_user_id(), array( 'input' => $in, 'errors' => $res['errors'] ), 300 );
			$this->flash( 'error', __( 'Settings were NOT saved. Please fix the highlighted fields.', 'dr-wallet' ) );
			foreach ( $res['errors'] as $k => $msg ) {
				if ( 0 === strpos( (string) $k, 'features_' ) ) { // The switches panel has no place for a message: say it here.
					$this->flash( 'error', $this->tr( (string) $msg ) );
				}
			}
			$this->redirect( 'settings' );
		}
		if ( ! $res['saved'] ) {
			$this->flash( 'error', __( 'Settings were NOT saved.', 'dr-wallet' ) );
			$this->redirect( 'settings' );
		}
		$this->flash( 'success', $okMessage );
		$this->redirect( 'settings' );
	}

	/**
	 * Change some settings and save only what they move (the screens' instant save and the connector use this). The
	 * other settings stay exactly as stored, and a problem already in them (e.g. an empty manual rate) never blocks an
	 * unrelated change: only the errors this change brings, or errors on the fields it sends, refuse it.
	 *
	 * @param array $changes Form field => value (maps for features, rule_types, rates, gateway_kinds; lists for list fields).
	 * @return array{saved:bool,changed:string[],fields:array<string,string>,unknown:array<string,string>,other_problems:array<string,string>}
	 */
	public function update_settings( array $changes, int $actor ): array {
		$out  = array( 'saved' => false, 'changed' => array(), 'fields' => array(), 'unknown' => array(), 'other_problems' => array() );
		$form = $this->settings_form_state();
		$base = $form;
		$maps = array( 'features', 'rule_types', 'rates', 'gateway_kinds' );
		foreach ( $changes as $k => $v ) {
			$k = (string) $k;
			if ( ! array_key_exists( $k, $form ) || in_array( $k, array( 'rule_types_form', 'act_form', 'gateway_kinds_form' ), true ) ) {
				$out['unknown'][ $k ] = 'Unknown setting.';
				continue;
			}
			if ( in_array( $k, $maps, true ) ) {
				if ( ! is_array( $v ) ) {
					$out['unknown'][ $k ] = 'Send an object.';
					continue;
				}
				foreach ( $v as $sub => $val ) {
					if ( in_array( $k, array( 'features', 'rule_types' ), true ) && ! array_key_exists( (string) $sub, $form[ $k ] ) ) {
						$out['unknown'][ $k . '[' . $sub . ']' ] = 'Unknown setting.'; // A typo is refused, not "saved".
						continue;
					}
					$form[ $k ][ (string) $sub ] = is_scalar( $val ) ? (string) $val : '';
				}
				continue;
			}
			if ( is_array( $form[ $k ] ) ) {
				$form[ $k ] = is_array( $v ) ? array_values( array_map( 'strval', array_filter( $v, 'is_scalar' ) ) ) : array();
				continue;
			}
			$form[ $k ] = is_scalar( $v ) ? (string) $v : '';
		}
		if ( ! empty( $out['unknown'] ) ) {
			return $out;
		}
		$clean = static function ( array $f ): array {
			$keep = array( 'withdraw_users' => $f['withdraw_users'] ?? '', 'topup_users' => $f['topup_users'] ?? '' );
			$f    = map_deep( $f, 'sanitize_text_field' );
			foreach ( $keep as $k => $val ) { // Lists of customers keep their line breaks.
				$f[ $k ] = sanitize_textarea_field( (string) $val );
			}
			return $f;
		};
		$new  = $this->validate_settings( $clean( $form ) );
		$old  = $this->validate_settings( $clean( $base ) );
		$sent = array_map( 'strval', array_keys( $changes ) );
		foreach ( $new['errors'] as $field => $msg ) {
			$f = (string) $field;
			if ( ! array_key_exists( $f, $old['errors'] ) || in_array( $f, $sent, true ) || ( 0 === strpos( $f, 'features_' ) && in_array( 'features', $sent, true ) ) ) {
				$out['fields'][ $f ] = $msg;
			}
		}
		$out['other_problems'] = array_diff_key( $new['errors'], $out['fields'] );
		if ( ! empty( $out['fields'] ) ) {
			return $out;
		}
		$values = array();
		foreach ( $new['values'] as $opt => $val ) {
			if ( ! array_key_exists( $opt, $old['values'] ) || $old['values'][ $opt ] !== $val ) {
				$values[ $opt ] = $val; // Only what this change moves.
			}
		}
		if ( empty( $values ) ) {
			$out['saved'] = true;
			return $out;
		}
		$res            = $this->save_setting_values( $values, $actor );
		$out['saved']   = $res['saved'];
		$out['changed'] = $res['changed'];
		return $out;
	}

	/** Instant save of one field (AJAX): the screens send each change as soon as it is made. */
	public function ajax_set(): void {
		check_ajax_referer( 'dr_wallet_settings' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'dr-wallet' ) ), 403 );
		}
		$raw     = isset( $_POST['changes'] ) ? json_decode( (string) wp_unslash( $_POST['changes'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- decoded, then validated like the form.
		$changes = is_array( $raw ) ? $raw : array();
		$res     = empty( $changes ) ? array( 'unknown' => array( '' => '' ) ) : $this->update_settings( $changes, get_current_user_id() );
		if ( ! empty( $res['unknown'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Settings were NOT saved.', 'dr-wallet' ) ) );
		}
		if ( ! empty( $res['fields'] ) ) {
			wp_send_json_error( array( 'message' => implode( ' ', array_map( array( $this, 'tr' ), $res['fields'] ) ), 'fields' => array_keys( $res['fields'] ) ) );
		}
		if ( ! $res['saved'] ) {
			wp_send_json_error( array( 'message' => __( 'Settings were NOT saved.', 'dr-wallet' ) ) );
		}
		wp_send_json_success( array( 'message' => __( 'Saved', 'dr-wallet' ) ) );
	}

	/**
	 * Validate the whole Settings form and save it (the screen, the import and the connector use this).
	 *
	 * @param array $in The form as posted (settings_form_state() keys).
	 * @return array{errors:array<string,string>,saved:bool,changed:string[]} Errors are English literals keyed by field;
	 *         changed lists the option names whose value changed.
	 */
	public function apply_settings( array $in, int $actor ): array {
		$res = $this->validate_settings( $in );
		if ( ! empty( $res['errors'] ) ) {
			return array( 'errors' => $res['errors'], 'saved' => false, 'changed' => array() );
		}
		return $this->save_setting_values( $res['values'], $actor );
	}

	/**
	 * Validate the whole Settings form without saving.
	 *
	 * @return array{values:array,errors:array<string,string>} SettingsValidator::validate() for this site.
	 */
	public function validate_settings( array $in ): array {
		return SettingsValidator::validate( $in, array( $this, 'resolveUser' ), array_keys( $this->gateway_list() ), $this->currencies_in_use() );
	}

	/**
	 * Save validated option values (and the rule-type switches with their audit row).
	 *
	 * @param array $values option name => validated value.
	 * @return array{errors:array,saved:bool,changed:string[]}
	 */
	public function save_setting_values( array $values, int $actor ): array {
		if ( isset( $values['dr_wallet_rule_types'] ) && $values['dr_wallet_rule_types'] !== RuleTypes::enabledMap() ) {
			try {
				Plugin::rules()->recordTypes( $actor, $values['dr_wallet_rule_types'] ); // Same audit row as the Rules tab.
			} catch ( \Throwable $e ) {
				return array( 'errors' => array(), 'saved' => false, 'changed' => array() );
			}
		}
		$changed = array();
		foreach ( $values as $name => $value ) {
			if ( get_option( $name ) !== $value ) {
				$changed[] = $name;
			}
			update_option( $name, $value );
		}
		if ( ! empty( $changed ) ) {
			\DrWallet\Connector\Events::raise( 'settings.changed', array( 'changed' => $changed, 'actor_id' => $actor, 'via' => \DrWallet\Connector\Context::$via ) );
		}
		return array( 'errors' => array(), 'saved' => true, 'changed' => $changed );
	}



	public function handle_settings_export(): void {
		$this->guard( 'dr_wallet_settings_export' );
		if ( ! Features::enabled( 'settings_transfer' ) ) {
			wp_die( esc_html__( 'This feature is turned off.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		$doc  = SettingsTransfer::pack( $this->settings_form_state(), defined( 'DR_WALLET_VERSION' ) ? (string) DR_WALLET_VERSION : '', gmdate( 'c' ) );
		$host = sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="dr-wallet-settings-' . $host . '-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo wp_json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput -- a JSON download.
		exit;
	}

	public function handle_settings_import(): void {
		$this->guard( 'dr_wallet_settings_import' );
		if ( ! Features::enabled( 'settings_transfer' ) ) {
			wp_die( esc_html__( 'This feature is turned off.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		$raw  = '';
		$file = false;
		// phpcs:disable WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- nonce checked in guard(); the JSON is decoded and cleaned field by field below.
		if ( isset( $_FILES['settings_file']['tmp_name'], $_FILES['settings_file']['size'] ) && '' !== (string) $_FILES['settings_file']['tmp_name'] ) {
			$file = true;
			$tmp  = (string) $_FILES['settings_file']['tmp_name'];
			if ( (int) $_FILES['settings_file']['size'] > SettingsTransfer::MAX_BYTES ) {
				$raw = str_repeat( ' ', SettingsTransfer::MAX_BYTES + 1 ); // Reported as too large below.
			} elseif ( is_uploaded_file( $tmp ) ) {
				$raw = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		if ( ! $file && isset( $_POST['settings_json'] ) ) { // A chosen file always wins over the text box.
			$raw = (string) wp_unslash( $_POST['settings_json'] );
		}
		// phpcs:enable
		$doc = SettingsTransfer::unpack( $raw );
		if ( '' !== $doc['error'] ) {
			$why = array(
				'too_large'     => __( 'The file is too large.', 'dr-wallet' ),
				'not_json'      => __( 'This is not a settings file (not valid JSON).', 'dr-wallet' ),
				'wrong_format'  => __( 'This is not a settings file of this plugin.', 'dr-wallet' ),
				'newer_version' => __( 'The file comes from a newer version of the plugin. Update this site first.', 'dr-wallet' ),
				'empty'         => __( 'The file holds no settings.', 'dr-wallet' ),
			);
			$this->flash( 'error', __( 'Nothing was imported.', 'dr-wallet' ) . ' ' . ( isset( $why[ $doc['error'] ] ) ? $why[ $doc['error'] ] : '' ) );
			$this->redirect( 'settings' );
		}
		$form = SettingsTransfer::merge( $this->settings_form_state(), $doc['settings'] );
		$drop = SettingsTransfer::dropUnknownGateways( $form, array_keys( $this->gateway_list() ) );
		$form = map_deep( $drop['form'], 'sanitize_text_field' );
		$msg  = __( 'Settings imported.', 'dr-wallet' );
		if ( ! empty( $drop['dropped'] ) ) {
			/* translators: %s: gateway ids. */
			$msg .= ' ' . sprintf( __( 'Payment gateways not found on this site were left out: %s', 'dr-wallet' ), implode( ', ', array_map( 'sanitize_key', $drop['dropped'] ) ) );
		}
		$this->save_settings( is_array( $form ) ? $form : array(), $msg );
	}

	/** Frozen wallets: who, when, why, and "Unfreeze after review"; plus freezing one by hand. */
	private function frozen_card(): void {
		$list = \DrWallet\WalletFreeze::all();
		echo '<div class="drw-card"><h2>' . esc_html__( 'Frozen wallets', 'dr-wallet' ) . ' (' . count( $list ) . ')</h2>';
		echo '<p class="description">' . esc_html__( 'A frozen customer cannot open My wallet, pay with the balance, withdraw, transfer or redeem codes. Wallets are frozen automatically when wrong codes are tried from several accounts on one connection or device, and only an admin can unfreeze them, after a review (see the Audit log for the attempts).', 'dr-wallet' ) . '</p>';
		if ( ! empty( $list ) ) {
			echo '<table class="widefat striped drw-table"><thead><tr><th>' . esc_html__( 'Customer', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Frozen at', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Reason', 'dr-wallet' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $list as $f ) {
				$why = 'guessing' === $f['reason'] ? __( 'Wrong codes from several accounts', 'dr-wallet' ) : __( 'Frozen by an admin', 'dr-wallet' );
				echo '<tr><td>' . esc_html( $f['name'] . ' <' . $f['email'] . '> #' . $f['user_id'] ) . '</td><td>' . esc_html( $this->local( $f['at'] ) ) . '</td><td>' . esc_html( $why ) . '</td><td>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-inline">';
				wp_nonce_field( 'dr_wallet_unfreeze_' . $f['user_id'] );
				echo '<input type="hidden" name="action" value="dr_wallet_unfreeze" /><input type="hidden" name="user_id" value="' . (int) $f['user_id'] . '" />';
				echo '<input type="text" name="note" required placeholder="' . esc_attr__( 'Review note (required)', 'dr-wallet' ) . '" /> <button class="button">' . esc_html__( 'Unfreeze after review', 'dr-wallet' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-inline" style="margin-top:12px">';
		wp_nonce_field( 'dr_wallet_freeze' );
		echo '<input type="hidden" name="action" value="dr_wallet_freeze" /><input type="text" name="user" required placeholder="' . esc_attr__( 'Customer id, login or email', 'dr-wallet' ) . '" /> <input type="text" name="note" placeholder="' . esc_attr__( 'Why (for the Audit log)', 'dr-wallet' ) . '" /> <button class="button">' . esc_html__( 'Freeze a wallet', 'dr-wallet' ) . '</button></form></div>';
	}

	public function handle_freeze(): void {
		$this->guard( 'dr_wallet_freeze' );
		$uid  = $this->resolveUser( isset( $_POST['user'] ) ? sanitize_text_field( wp_unslash( $_POST['user'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification -- verified in guard().
		$note = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( null === $uid ) {
			$this->flash( 'error', __( 'Choose an existing customer.', 'dr-wallet' ) );
		} elseif ( \DrWallet\WalletFreeze::freeze( $uid, 'admin', get_current_user_id(), array( 'note' => $note ) ) ) {
			$this->flash( 'success', __( 'Wallet frozen.', 'dr-wallet' ) );
		} else {
			$this->flash( 'error', __( 'This wallet is already frozen.', 'dr-wallet' ) );
		}
		$this->redirect( 'wallets' );
	}

	public function handle_unfreeze(): void {
		$uid = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce embeds the id; verified next.
		$this->guard( 'dr_wallet_unfreeze_' . $uid );
		$note = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( '' === $note ) {
			$this->flash( 'error', __( 'Write a review note to unfreeze a wallet.', 'dr-wallet' ) );
		} elseif ( \DrWallet\WalletFreeze::unfreeze( $uid, get_current_user_id(), $note ) ) {
			$this->flash( 'success', __( 'Wallet unfrozen.', 'dr-wallet' ) );
		} else {
			$this->flash( 'error', __( 'This wallet is not frozen.', 'dr-wallet' ) );
		}
		$this->redirect( 'wallets' );
	}

	public function handle_withdraw(): void {
		if ( ! current_user_can( self::CAP ) ) { // Capability first, before any input is read.
			wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		$id = isset( $_POST['withdrawal_id'] ) ? absint( $_POST['withdrawal_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce action embeds the row id; verified next.
		$this->guard( 'dr_wallet_withdraw_' . $id );
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$note     = isset( $_POST['admin_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['admin_note'] ) ) : '';
		if ( $id <= 0 || ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
			$this->flash( 'error', __( 'Invalid request.', 'dr-wallet' ) );
			$this->redirect( 'withdrawals' );
		}
		try {
			Plugin::ledger()->decideWithdrawal( $id, $decision, get_current_user_id(), $note );
			$this->flash( 'success', 'approve' === $decision ? __( 'Withdrawal approved.', 'dr-wallet' ) : __( 'Withdrawal rejected and the amount returned to the customer.', 'dr-wallet' ) );
		} catch ( NotAuthorized $ex ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		} catch ( FeatureDisabled $ex ) {
			$this->flash( 'error', __( 'Withdrawals are disabled.', 'dr-wallet' ) );
		} catch ( \Throwable $ex ) {
			$this->flash( 'error', __( 'Could not process the withdrawal (already decided or unknown).', 'dr-wallet' ) );
		}
		$this->redirect( 'withdrawals' );
	}

	public function handle_migrate(): void {
		$this->guard( 'dr_wallet_migrate' );
		$apply = false; // Report only: the migration itself runs automatically in the background.
		try {
			$report = Plugin::migration()->run( ! $apply );
			set_transient( 'dr_wallet_report_' . get_current_user_id(), array( 'kind' => 'migrate', 'data' => $report ), 600 );
			$this->flash( 'success', $apply ? __( 'Migration finished.', 'dr-wallet' ) : __( 'Dry run finished. Nothing was written.', 'dr-wallet' ) );
		} catch ( \Throwable $ex ) {
			error_log( 'Dr Wallet: migration failed: ' . $ex->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$this->flash( 'error', __( 'The migration failed. See the error log.', 'dr-wallet' ) );
		}
		$this->redirect( 'settings' );
	}

	public function handle_reconcile(): void {
		$this->guard( 'dr_wallet_reconcile' );
		try {
			set_transient( 'dr_wallet_report_' . get_current_user_id(), array( 'kind' => 'reconcile', 'data' => Plugin::migration()->reconcile() ), 600 );
		} catch ( \Throwable $ex ) {
			$this->flash( 'error', __( 'Reconcile failed. See the error log.', 'dr-wallet' ) );
		}
		$this->redirect( 'settings' );
	}
}
