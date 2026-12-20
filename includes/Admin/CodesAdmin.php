<?php
/**
 * WooCommerce > Dr Wallet > Codes. Every handler: capability `manage_woocommerce` FIRST, then nonce, then input.
 *
 * The plaintext of a new code exists only inside the request that creates it: a single code is printed in that
 * response (no redirect, no transient), a batch is streamed as a CSV in that response. Nothing else keeps it.
 *
 * NOT unit-tested (needs WordPress); the rules live in CodeService / CodeRules / CodeHasher.
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\Codes\CodeCustomers;
use DrWallet\Codes\CodePeriod;
use DrWallet\Codes\CodeRules;
use DrWallet\Codes\CodeService;
use DrWallet\Codes\GiftProduct;
use DrWallet\Currency;
use DrWallet\FeatureGate;
use DrWallet\Features;
use DrWallet\InvalidOperation;
use DrWallet\Money;
use DrWallet\NotAuthorized;

class CodesAdmin {

	const CAP = 'manage_woocommerce';

	/** @var CodeService */
	private $svc;
	/** @var callable fn(string $token): ?int */
	private $resolveUser;

	/** @var string[] Plaintext codes of the request that just created them (never persisted). */
	private static $created = array();
	/** @var array[] "A code each": rows {user:int, code:string} of the request that just created them (never persisted). */
	private static $createdFor = array();
	/** @var array{sent:int,failed:int}|null Emails sent with "a code each". */
	private static $mailed = null;
	/** @var string[] */
	private static $errors = array();
	/** @var array Posted input to refill the form after an error. */
	private static $old = array();
	/** @var string[] Field errors by form field name, shown under the field. */
	private static $fieldErrors = array();

	public function __construct( CodeService $svc, callable $resolveUser ) {
		$this->svc         = $svc;
		$this->resolveUser = $resolveUser;
	}

	public function register(): void {
		add_action( 'admin_post_dr_wallet_code_toggle', array( $this, 'handle_toggle' ) );
		add_action( 'admin_post_dr_wallet_code_edit', array( $this, 'handle_edit' ) );
		add_action( 'admin_post_dr_wallet_code_bulk', array( $this, 'handle_bulk' ) );
		add_action( 'wp_ajax_dr_wallet_gift_product', array( $this, 'ajax_gift_product' ) );
	}

	/* ------------------------------------------------------------------ */
	/* helpers                                                            */
	/* ------------------------------------------------------------------ */

	private function deny(): void {
		wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
	}

	private function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => 'dr-wallet', 'tab' => 'codes' ), $args ), admin_url( 'admin.php' ) );
	}

	private function flash( string $type, string $msg ): void {
		$key   = 'dr_wallet_flash_' . get_current_user_id();
		$list  = get_transient( $key );
		$list  = is_array( $list ) ? $list : array();
		$list[] = array( $type, $msg );
		set_transient( $key, $list, 120 );
	}

	private function local( ?string $utc ): string {
		return empty( $utc ) ? '' : get_date_from_gmt( $utc, 'Y-m-d H:i' );
	}

	private function userLabel( int $id ): string {
		$u = $id > 0 ? get_userdata( $id ) : false;
		return $u ? sprintf( '%s (#%d)', $u->display_name, $id ) : ( $id > 0 ? '#' . $id : '-' );
	}

	/** datetime-local ("Y-m-dTH:i", site time) -> UTC 'Y-m-d H:i:s'; anything else is passed on so validation flags it. */
	private function toUtc( string $v ): string {
		$v = trim( $v );
		if ( '' === $v ) {
			return '';
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $v ) ) {
			return get_gmt_from_date( str_replace( 'T', ' ', $v ) . ':00' );
		}
		return $v;
	}

	private function typeLabel( string $t ): string {
		$map = array(
			'wallet_credit'  => __( 'Wallet credit', 'dr-wallet' ),
			'cart_discount'  => __( 'Order discount', 'dr-wallet' ),
			'gift_card_game' => __( 'Gift card (game)', 'dr-wallet' ),
		);
		return isset( $map[ $t ] ) ? $map[ $t ] : $t;
	}

	private function statusLabel( string $s ): string {
		$map = array(
			'active'   => __( 'Active', 'dr-wallet' ),
			'disabled' => __( 'Disabled', 'dr-wallet' ),
			'used_up'  => __( 'Used up', 'dr-wallet' ),
		);
		return isset( $map[ $s ] ) ? $map[ $s ] : $s;
	}

	private function kindLabel( string $k ): string {
		$map = array(
			'redeemed_wallet'     => __( 'Wallet credit redeemed', 'dr-wallet' ),
			'applied_discount'    => __( 'Discount applied to an order', 'dr-wallet' ),
			'gift_card_order'     => __( 'Gift card order created', 'dr-wallet' ),
			'gift_card_completed' => __( 'Gift card completed', 'dr-wallet' ),
			'released'            => __( 'Use released', 'dr-wallet' ),
		);
		return isset( $map[ $k ] ) ? $map[ $k ] : $k;
	}

	private function tr( string $msg ): string {
		$map = array(
			'Choose a code type.'                                         => __( 'Choose a code type.', 'dr-wallet' ),
			'Enter a value greater than 0 (up to 8 decimals).'            => __( 'Enter a value greater than 0 (up to 8 decimals).', 'dr-wallet' ),
			'The value is too large.'                                     => __( 'The value is too large.', 'dr-wallet' ),
			/* translators: %s: wallet currencies. */
			'Choose one of the wallet currencies.'                                => sprintf( __( 'Choose one of the wallet currencies: %s', 'dr-wallet' ), implode( ', ', Currency::all() ) ),
			'Choose percent or fixed.'                                    => __( 'Choose percent or fixed.', 'dr-wallet' ),
			'A percentage cannot exceed 100.'                             => __( 'A percentage cannot exceed 100.', 'dr-wallet' ),
			'Max uses must be a whole number, 0 or more (0 = unlimited).' => __( 'Max uses must be a whole number, 0 or more (0 = unlimited).', 'dr-wallet' ),
			'Enter valid dates.'                                          => __( 'Enter valid dates.', 'dr-wallet' ),
			'The expiry must be in the future.'                           => __( 'The expiry must be in the future.', 'dr-wallet' ),
			'The expiry must be after the start date.'                    => __( 'The expiry must be after the start date.', 'dr-wallet' ),
			'Choose an existing customer.'                                => __( 'Choose an existing customer.', 'dr-wallet' ),
			'A gift card needs a product.'                                => __( 'A gift card needs a product.', 'dr-wallet' ),
			'The chosen product was not found.'                           => __( 'The chosen product was not found.', 'dr-wallet' ),
			'The chosen product is not published.'                        => __( 'The chosen product is not published.', 'dr-wallet' ),
			'Choose a specific variation of this product.'                => __( 'Choose a specific variation of this product.', 'dr-wallet' ),
			'This product type cannot be used for a gift card.'           => __( 'This product type cannot be used for a gift card.', 'dr-wallet' ),
			'Choose product groups and define them.'                      => __( 'Choose product groups and define them.', 'dr-wallet' ),
			'Give each product group a name.'                             => __( 'Give each product group a name.', 'dr-wallet' ),
			'Each product group needs a different name.'                  => __( 'Each product group needs a different name.', 'dr-wallet' ),
			'List at least one ID for the chosen restriction.'            => __( 'Choose at least one category, product or group.', 'dr-wallet' ),
			'Enter the order number (1 or more).'                         => __( 'Enter the order number (1 or more).', 'dr-wallet' ),
			'Enter at least one order number.'                            => __( 'Enter at least one order number.', 'dr-wallet' ),
			'The minimum amount cannot exceed the maximum.'               => __( 'The minimum amount cannot exceed the maximum.', 'dr-wallet' ),
			'The minimum items cannot exceed the maximum.'                => __( 'The minimum items cannot exceed the maximum.', 'dr-wallet' ),
			'A gift card has no value to change.'                         => __( 'A gift card has no value to change.', 'dr-wallet' ),
			'The code has been used, so its value cannot change.'         => __( 'The code has been used, so its value cannot change.', 'dr-wallet' ),
			'Max uses cannot be below the number of uses already made.'   => __( 'Max uses cannot be below the number of uses already made.', 'dr-wallet' ),
			'Unknown code.'                                               => __( 'This code does not exist.', 'dr-wallet' ),
			'Invalid expiry.'                                             => __( 'Enter valid dates.', 'dr-wallet' ),
			'Choose at least one customer.'                               => __( 'Choose at least one customer.', 'dr-wallet' ),
			'Enter a cashback value greater than 0.'                      => __( 'Enter a cashback value greater than 0.', 'dr-wallet' ),
			'Enter how many uses the code allows in each period (1 or more).' => __( 'Enter how many uses the code allows in each period (1 or more).', 'dr-wallet' ),
			'The last day cannot be in the past.'                         => __( 'The last day cannot be in the past.', 'dr-wallet' ),
			'A fixed cashback needs a currency.'                          => __( 'A fixed cashback needs a currency.', 'dr-wallet' ),
			'Choose at most 500 customers.'                               => __( 'Choose at most 500 customers.', 'dr-wallet' ),
			'Use either "Lock to customer" or the customer list, not both.' => __( 'Use either "Lock to customer" or the customer list, not both.', 'dr-wallet' ),
		);
		return isset( $map[ $msg ] ) ? $map[ $msg ] : $msg;
	}

	/* ------------------------------------------------------------------ */
	/* create (runs on load-{page}, before any output, so a CSV can stream) */
	/* ------------------------------------------------------------------ */

	public function on_load(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || empty( $_POST['dr_wallet_code_create'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( ! current_user_can( self::CAP ) ) { // Capability first, before any input is read.
			$this->deny();
		}
		check_admin_referer( 'dr_wallet_code_create' );
		if ( ! FeatureGate::codesAllowed( Features::all() ) ) { // Off: no new codes; listing, detail and disabling stay available.
			self::$errors[] = __( 'Codes are switched off (Settings > Features). No code was created.', 'dr-wallet' );
			return;
		}

		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification -- verified above.
		$raw = is_array( $raw ) ? $raw : array();
		if ( isset( $_POST['groups'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$raw['groups'] = sanitize_textarea_field( wp_unslash( $_POST['groups'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		if ( isset( $_POST['notes'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$raw['notes'] = sanitize_textarea_field( wp_unslash( $_POST['notes'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		self::$old = $raw; // The form is refilled with everything that was typed, even fields the type ignores.

		// Only the fields of the chosen type count; a hidden field of another type can never change the result.
		$raw = CodeFormFields::filter( $this->s( $raw, 'type' ), $this->s( $raw, 'discount_kind' ), $raw );

		$token = isset( $raw['token'] ) ? sanitize_key( $raw['token'] ) : '';
		if ( '' === $token || get_transient( 'dr_wallet_codetoken_' . $token ) ) {
			self::$errors[] = __( 'This form was already submitted. Codes are shown only once; check the list instead of resubmitting.', 'dr-wallet' );
			return;
		}

		$val = $this->s( $raw, 'apply_to' );
		$in  = array(
			'type'           => $this->s( $raw, 'type' ),
			'currency'       => $this->s( $raw, 'currency' ),
			'value'          => $this->s( $raw, 'value' ),
			'discount_kind'  => $this->s( $raw, 'discount_kind' ),
			'max_uses'       => $this->s( $raw, 'max_uses', '1' ),
			'valid_from'     => $this->toUtc( $this->s( $raw, 'valid_from' ) ),
			'valid_until'    => $this->toUtc( $this->s( $raw, 'valid_until' ) ),
			'locked_user_id' => '',
			'notes'          => $this->s( $raw, 'notes' ),
			'name'           => $this->s( $raw, 'name' ),
			'rules'          => array(
				'batch_expiry_days'    => $this->s( $raw, 'batch_expiry_days', '0' ),
				'usage_limit_per_user' => $this->s( $raw, 'usage_limit_per_user', '0' ),
				'target'               => $this->s( $raw, 'target' ),
				'apply_to'             => $val,
				'mode'                 => $this->s( $raw, 'mode' ),
				'ids'                  => CodeScopeInput::ids( $val, $raw ),
				'variations'           => CodeScopeInput::variations( $val, $raw ),
				'groups'               => 'groups' === $val ? CodeScopeInput::groups( $raw ) : array(),
				'min_amount'           => $this->s( $raw, 'min_amount', '0' ),
				'max_amount'           => $this->s( $raw, 'max_amount', '0' ),
				'min_items'            => $this->s( $raw, 'min_items', '0' ),
				'max_items'            => $this->s( $raw, 'max_items', '0' ),
				'order_rule'           => $this->s( $raw, 'order_rule' ),
				'nth'                  => $this->s( $raw, 'nth', '0' ),
				'ordinals'             => CodeRules::parseList( $this->s( $raw, 'ordinals' ) ),
				'product_id'           => 0,
				'variation_id'         => 0,
				'app_only'             => $this->s( $raw, 'app_only' ),
			),
		);
		if ( Features::enabled( 'code_period_limit' ) ) { // Off: no period limit is set (old behaviour).
			$in['rules']['period']      = $this->s( $raw, 'period' );
			$in['rules']['period_uses'] = $this->s( $raw, 'period_uses', '0' );
		}
		if ( Features::enabled( 'code_cashback' ) ) { // Off: the cashback fields are ignored (old behaviour).
			foreach ( array( 'cashback_kind', 'cashback_value', 'cashback_max', 'cashback_days', 'cashback_until' ) as $k ) {
				$in['rules'][ $k ] = $this->s( $raw, $k );
			}
		}
		$errors = array();
		if ( 'cart_discount' === $in['type'] && 'groups' === $val ) {
			foreach ( CodeScopeInput::groupErrors( $raw ) as $ge ) {
				self::$fieldErrors['apply_to'] = $this->tr( $ge );
				$errors[]                      = $ge;
			}
		}
		if ( 'gift_card_game' === $in['type'] ) {
			$chosen = GiftProduct::parsePicker( isset( $raw['product_id'] ) ? $raw['product_id'] : '' );
			$gift   = GiftProduct::resolve( $chosen, $this->giftInfo( $chosen ) );
			if ( ! empty( $gift['errors'] ) ) {
				self::$fieldErrors['product_id'] = $this->tr( $gift['errors'][0] );
				$errors[]                        = $gift['errors'][0];
			}
			$in['rules']['product_id']   = $gift['product_id'];
			$in['rules']['variation_id'] = $gift['variation_id'];
		}
		if ( ! FeatureGate::codesAllowed( Features::all(), $in['type'] ) && FeatureGate::codesAllowed( Features::all() ) ) {
			self::$errors[] = __( 'This code type is switched off (Settings > Features). No code was created.', 'dr-wallet' );
			return;
		}
		$lock   = $this->s( $raw, 'locked_user' );
		if ( '' !== $lock ) {
			$uid = call_user_func( $this->resolveUser, $lock );
			if ( null === $uid ) {
				$errors[] = 'Choose an existing customer.';
			} else {
				$in['locked_user_id'] = (string) $uid;
			}
		}
		$who = array( 'mode' => 'none', 'ids' => array(), 'errors' => array() );
		if ( Features::enabled( 'codes_customers' ) ) { // Off: the customer fields are ignored (old behaviour).
			$who = CodeCustomers::parse(
				$this->s( $raw, 'customers_mode', 'none' ),
				isset( $raw['customers'] ) ? $raw['customers'] : array(),
				$lock,
				static function ( int $id ): bool {
					return false !== get_userdata( $id );
				}
			);
			foreach ( $who['errors'] as $we ) {
				self::$fieldErrors['customers'] = $this->tr( $we );
				$errors[]                       = $we;
			}
			if ( 'shared' === $who['mode'] ) {
				$in['rules']['customers'] = $who['ids'];
				if ( 'cart_discount' !== $in['type'] ) { // Discount codes already have "Uses per customer" in their own rules.
					$in['rules']['usage_limit_per_user'] = $this->s( $raw, 'customers_limit', '1' );
				}
			}
		}
		if ( 'wallet_credit' === $in['type'] && 'shared' !== $who['mode'] ) {
			// A wallet code is money: one customer may use it once unless the admin allows more.
			$in['rules']['usage_limit_per_user'] = $this->s( $raw, 'wallet_uses', '1' );
		}
		$each  = 'each' === $who['mode'];
		$count = $this->s( $raw, 'count', '1' );
		$n     = $each ? count( $who['ids'] ) : ( ctype_digit( $count ) ? (int) $count : 0 );
		if ( ! $each && ( $n < 1 || $n > CodeService::MAX_BATCH ) ) {
			self::$errors[] = sprintf(
				/* translators: %d: maximum batch size. */
				__( 'The number of codes must be between 1 and %d.', 'dr-wallet' ),
				CodeService::MAX_BATCH
			);
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$v   = CodeService::validateSpec( $in, $now );
		foreach ( array_merge( $errors, $v['errors'] ) as $e ) {
			if ( ! in_array( $this->tr( $e ), self::$errors, true ) ) {
				self::$errors[] = $this->tr( $e );
			}
		}
		if ( ! empty( self::$errors ) ) {
			return;
		}
		set_transient( 'dr_wallet_codetoken_' . $token, 1, DAY_IN_SECONDS );
		try {
			$res = $this->svc->create( get_current_user_id(), $v['spec'], $n, false, $each ? $who['ids'] : array() );
		} catch ( NotAuthorized $e ) {
			$this->deny();
			return;
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: code creation failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			delete_transient( 'dr_wallet_codetoken_' . $token ); // Nothing was created: allow a retry of the same form.
			self::$errors[] = __( 'The codes could not be created. Nothing was saved.', 'dr-wallet' );
			return;
		}
		self::$old = array();
		if ( $each ) { // Shown once on the page (customer, code, Copy); optionally emailed. Never kept.
			foreach ( $res['codes'] as $i => $code ) {
				self::$createdFor[] = array( 'user' => (int) $who['ids'][ $i ], 'code' => $code );
			}
			if ( '1' === $this->s( $raw, 'customers_email' ) ) {
				self::$mailed = array( 'sent' => 0, 'failed' => 0 );
				foreach ( self::$createdFor as $c ) {
					++self::$mailed[ self::emailCode( $c['user'], $c['code'], $v['spec'] ) ? 'sent' : 'failed' ];
				}
			}
			return;
		}
		if ( $n > 1 ) {
			$this->stream_csv( $res['ids'], $res['codes'] );
		}
		self::$created = $res['codes'];
	}

	/**
	 * Email one customer their own code ("a code each"), in the customer's language. The code is in the email body
	 * only (never logged or stored).
	 *
	 * @param array $spec The created spec (type, value, currency).
	 */
	public static function emailCode( int $userId, string $code, array $spec ): bool {
		$u = get_userdata( $userId );
		if ( ! $u || ! is_email( $u->user_email ) ) {
			return false;
		}
		$switched = function_exists( 'switch_to_user_locale' ) ? switch_to_user_locale( $userId ) : false;
		\DrWallet\Translations::pushUser( $userId );
		$site     = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$url      = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( \DrWallet\Codes\Redeem::ENDPOINT ) : home_url( '/' );
		/* translators: %s: site name. */
		$subject = sprintf( __( 'Your code from %s', 'dr-wallet' ), $site );
		$lines   = array(
			/* translators: %s: customer name. */
			sprintf( __( 'Hello %s,', 'dr-wallet' ), $u->display_name ),
			'',
			/* translators: %s: the code. */
			sprintf( __( 'Here is your code: %s', 'dr-wallet' ), $code ),
			'',
			/* translators: %s: link to the Redeem Code page. */
			sprintf( __( 'Use it from My account > Redeem Code: %s', 'dr-wallet' ), $url ),
			__( 'This code works only on your account. Do not share it.', 'dr-wallet' ),
		);
		unset( $spec );
		\DrWallet\Translations::pop();
		$ok = (bool) wp_mail( $u->user_email, $subject, implode( "\n", $lines ) );
		if ( $switched ) {
			restore_previous_locale();
		}
		return $ok;
	}

	/** @param array $raw @return string */
	private function s( array $raw, string $k, string $d = '' ): string {
		return isset( $raw[ $k ] ) && is_scalar( $raw[ $k ] ) ? trim( (string) $raw[ $k ] ) : $d;
	}

	/**
	 * One-off download built in this response. File name carries a timestamp only (no user data).
	 *
	 * @param int[]    $ids   Code ids.
	 * @param string[] $codes Plaintext codes.
	 */
	private function stream_csv( array $ids, array $codes ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="dr-wallet-codes-' . gmdate( 'Ymd-His' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'id', 'code' ) );
		foreach ( $codes as $i => $code ) {
			fputcsv( $out, array( $ids[ $i ], $code ) );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* admin-post handlers                                                */
	/* ------------------------------------------------------------------ */

	public function handle_toggle(): void {
		if ( ! current_user_can( self::CAP ) ) {
			$this->deny();
		}
		$id = isset( $_POST['code_id'] ) ? absint( $_POST['code_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce action embeds the code id; verified next.
		check_admin_referer( 'dr_wallet_code_toggle_' . $id );
		$enable = isset( $_POST['enable'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['enable'] ) );
		try {
			$new = $this->svc->setStatus( get_current_user_id(), $id, $enable );
			/* translators: %s: new status. */
			$this->flash( 'success', sprintf( __( 'Code status is now: %s', 'dr-wallet' ), $this->statusLabel( $new ) ) );
		} catch ( NotAuthorized $e ) {
			$this->deny();
		} catch ( \Throwable $e ) {
			$this->flash( 'error', __( 'Could not change the code status.', 'dr-wallet' ) );
		}
		wp_safe_redirect( $this->url( array( 'code' => $id ) ) );
		exit;
	}

	/** Enable or disable many codes at once (ids from the list). Each code is one audited status change. */
	public function handle_bulk(): void {
		if ( ! current_user_can( self::CAP ) ) {
			$this->deny();
		}
		check_admin_referer( 'dr_wallet_code_bulk' );
		$ids    = isset( $_POST['code_ids'] ) && is_array( $_POST['code_ids'] ) ? array_slice( array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['code_ids'] ) ) ) ) ), 0, 200 ) : array(); // phpcs:ignore WordPress.Security.NonceVerification -- verified above.
		$enable = isset( $_POST['bulk_action'] ) && 'enable' === sanitize_key( wp_unslash( $_POST['bulk_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$done   = 0;
		foreach ( $ids as $id ) {
			try {
				$this->svc->setStatus( get_current_user_id(), (int) $id, $enable );
				++$done;
			} catch ( NotAuthorized $e ) {
				$this->deny();
			} catch ( \Throwable $e ) {
				// Skip this code (unknown id, or a status that cannot change); the others still change.
			}
		}
		/* translators: %d: number of codes changed. */
		$this->flash( 'success', sprintf( __( '%d code(s) changed.', 'dr-wallet' ), $done ) );
		wp_safe_redirect( $this->url( array() ) );
		exit;
	}

	public function handle_edit(): void {
		if ( ! current_user_can( self::CAP ) ) {
			$this->deny();
		}
		$id = isset( $_POST['code_id'] ) ? absint( $_POST['code_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce action embeds the code id; verified next.
		check_admin_referer( 'dr_wallet_code_edit_' . $id );
		$until   = $this->toUtc( isset( $_POST['valid_until'] ) ? sanitize_text_field( wp_unslash( $_POST['valid_until'] ) ) : '' );
		$maxRaw  = isset( $_POST['max_uses'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['max_uses'] ) ) ) : '';
		$valid   = '' === $until || ( preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $until ) && strcmp( $until, gmdate( 'Y-m-d H:i:s' ) ) > 0 );
		if ( $id <= 0 || ! $valid || ! ctype_digit( $maxRaw ) || (int) $maxRaw > 4000000000 ) {
			$this->flash( 'error', __( 'Enter a future expiry (or leave it empty) and a whole number of max uses.', 'dr-wallet' ) );
		} else {
			// One save: CodeService::update() checks every field first and writes only when all of them are fine, and it
			// treats a value equal to the current one as "not changed" (so editValue's rules do not fire for nothing).
			$changes = array( 'valid_until' => '' === $until ? null : $until, 'max_uses' => (int) $maxRaw );
			if ( isset( $_POST['name'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- verified above.
				$changes['name'] = sanitize_text_field( wp_unslash( $_POST['name'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			}
			if ( isset( $_POST['value'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- verified above.
				$changes['value'] = trim( sanitize_text_field( wp_unslash( $_POST['value'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
			}
			try {
				$this->svc->update( get_current_user_id(), $id, $changes );
				$this->flash( 'success', __( 'Code updated.', 'dr-wallet' ) );
			} catch ( NotAuthorized $e ) {
				$this->deny();
			} catch ( InvalidOperation $e ) {
				$this->flash( 'error', $this->tr( $e->getMessage() ) );
			} catch ( \Throwable $e ) {
				error_log( 'Dr Wallet: code update failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				$this->flash( 'error', __( 'Could not update the code. Nothing was changed.', 'dr-wallet' ) );
			}
		}
		wp_safe_redirect( $this->url( array( 'code' => $id ) ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* rendering                                                          */
	/* ------------------------------------------------------------------ */

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			$this->deny();
		}
		foreach ( self::$errors as $e ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $e ) );
		}
		if ( ! FeatureGate::codesAllowed( Features::all() ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Codes are switched OFF (Settings > Features). Customers cannot redeem or apply codes and new codes cannot be created. Existing codes are kept; you can still review and disable them.', 'dr-wallet' ) . '</p></div>';
		}
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification
		$id   = isset( $_GET['code'] ) ? absint( $_GET['code'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<p class="drw-subnav"><a href="' . esc_url( $this->url() ) . '" class="' . esc_attr( 'list' === $view && ! $id ? 'is-active' : '' ) . '">' . esc_html__( 'All codes', 'dr-wallet' ) . '</a><a href="' . esc_url( $this->url( array( 'view' => 'new' ) ) ) . '" class="' . esc_attr( 'new' === $view ? 'is-active' : '' ) . '">' . esc_html__( 'Create codes', 'dr-wallet' ) . '</a></p>';
		if ( ! empty( self::$created ) ) {
			// A card, not a WordPress `.notice` (those are moved to the top of the screen by WordPress' own script).
			echo '<div class="drw-card drw-newcode" role="status"><h2 class="drw-newcode-title">' . esc_html__( 'Your new code', 'dr-wallet' ) . '</h2>';
			foreach ( self::$created as $c ) {
				echo '<div class="drw-newcode-row"><input type="text" readonly class="drw-newcode-value" value="' . esc_attr( $c ) . '" onfocus="this.select()" aria-label="' . esc_attr__( 'New code', 'dr-wallet' ) . '" />'
					. '<button type="button" class="button button-primary drw-copy" data-drw-copy="' . esc_attr( $c ) . '" data-drw-copied="' . esc_attr__( 'Copied', 'dr-wallet' ) . '">' . esc_html__( 'Copy', 'dr-wallet' ) . '</button></div>';
			}
			echo '<p class="drw-newcode-warn">' . esc_html__( 'Copy the code now. It is shown only this once and cannot be recovered; only a hash is stored.', 'dr-wallet' ) . '</p></div>';
		}
		if ( ! empty( self::$createdFor ) ) {
			$this->createdForCard();
		}
		if ( $id > 0 ) {
			$this->detail( $id );
		} elseif ( 'new' === $view || ! empty( self::$errors ) ) {
			$this->form();
		} else {
			$this->listing();
		}
	}

	/** "A code each": one row per customer with their code and Copy, plus a CSV download built in the browser. */
	private function createdForCard(): void {
		echo '<div class="drw-card drw-newcode" role="status"><h2 class="drw-newcode-title">' . esc_html__( 'Codes for your customers', 'dr-wallet' ) . '</h2>';
		if ( null !== self::$mailed ) {
			/* translators: 1: emails sent, 2: emails that failed. */
			echo '<p>' . esc_html( sprintf( __( 'Emails sent: %1$d. Failed: %2$d.', 'dr-wallet' ), self::$mailed['sent'], self::$mailed['failed'] ) ) . '</p>';
		}
		echo '<table class="widefat striped drw-table drw-codes-for"><thead><tr><th>' . esc_html__( 'Customer', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Email', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Code', 'dr-wallet' ) . '</th></tr></thead><tbody>';
		foreach ( self::$createdFor as $c ) {
			$u = get_userdata( $c['user'] );
			echo '<tr data-drw-csv="' . esc_attr( wp_json_encode( array( $c['user'], $u ? $u->display_name : '', $u ? $u->user_email : '', $c['code'] ) ) ) . '"><td>' . esc_html( $this->userLabel( $c['user'] ) ) . '</td><td>' . esc_html( $u ? $u->user_email : '-' ) . '</td><td><div class="drw-newcode-row"><input type="text" readonly class="drw-newcode-value" value="' . esc_attr( $c['code'] ) . '" onfocus="this.select()" aria-label="' . esc_attr__( 'New code', 'dr-wallet' ) . '" />'
				. '<button type="button" class="button drw-copy" data-drw-copy="' . esc_attr( $c['code'] ) . '" data-drw-copied="' . esc_attr__( 'Copied', 'dr-wallet' ) . '">' . esc_html__( 'Copy', 'dr-wallet' ) . '</button></div></td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><button type="button" class="button" data-drw-csv-download="dr-wallet-codes-' . esc_attr( gmdate( 'Ymd-His' ) ) . '.csv">' . esc_html__( 'Download as CSV', 'dr-wallet' ) . '</button></p>';
		echo '<p class="drw-newcode-warn">' . esc_html__( 'Copy or download the codes now. They are shown only this once and cannot be recovered; only a hash is stored.', 'dr-wallet' ) . '</p></div>';
		echo '<script>' . <<<'JS'
(function () {
	var b = document.querySelector('[data-drw-csv-download]');
	if (!b) { return; }
	b.addEventListener('click', function () {
		var q = function (v) { v = String(v); if (/^[=+\-@]/.test(v)) { v = "'" + v; } return '"' + v.replace(/"/g, '""') + '"'; };
		var lines = ['"customer_id","name","email","code"'];
		[].forEach.call(document.querySelectorAll('[data-drw-csv]'), function (tr) {
			lines.push(JSON.parse(tr.getAttribute('data-drw-csv')).map(q).join(','));
		});
		var a = document.createElement('a');
		a.href = URL.createObjectURL(new Blob(['\ufeff' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' }));
		a.download = b.getAttribute('data-drw-csv-download');
		document.body.appendChild(a); a.click(); a.remove();
	});
})();
JS
			. '</script>';
	}

	/** "Locked to" text: the one locked customer, or how many customers a shared code is for. */
	private function lockedLabel( array $r ): string {
		if ( ! empty( $r['locked_user_id'] ) ) {
			return $this->userLabel( (int) $r['locked_user_id'] );
		}
		$list = CodeCustomers::of( $r );
		/* translators: %d: number of customers. */
		return empty( $list ) ? '-' : sprintf( __( '%d chosen customers', 'dr-wallet' ), count( $list ) );
	}

	private function listing(): void {
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$type   = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		$type   = in_array( $type, CodeRules::TYPES, true ) ? $type : '';
		$status = in_array( $status, CodeRules::STATUSES, true ) ? $status : '';
		$res    = $this->svc->listCodes( array( 'search' => $search, 'type' => $type, 'status' => $status ), $page, 30 );

		echo '<div class="drw-card"><form method="get" class="drw-inline"><input type="hidden" name="page" value="dr-wallet" /><input type="hidden" name="tab" value="codes" />';
		echo '<input type="text" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Code id or note', 'dr-wallet' ) . '" /> ';
		echo '<select name="type"><option value="">' . esc_html__( 'All types', 'dr-wallet' ) . '</option>';
		foreach ( CodeRules::TYPES as $t ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $t ), selected( $t, $type, false ), esc_html( $this->typeLabel( $t ) ) );
		}
		echo '</select> <select name="status"><option value="">' . esc_html__( 'All statuses', 'dr-wallet' ) . '</option>';
		foreach ( CodeRules::STATUSES as $s ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $s ), selected( $s, $status, false ), esc_html( $this->statusLabel( $s ) ) );
		}
		echo '</select> <button class="button">' . esc_html__( 'Filter', 'dr-wallet' ) . '</button></form></div><div class="drw-card">';
		if ( empty( $res['rows'] ) ) {
			echo '<p>' . esc_html__( 'Nothing here yet.', 'dr-wallet' ) . '</p></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dr_wallet_code_bulk' );
		echo '<input type="hidden" name="action" value="dr_wallet_code_bulk" />';
		echo '<table class="widefat striped drw-table"><thead><tr><th></th><th>#</th><th>' . esc_html__( 'Name', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Type', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Value', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Status', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Uses', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Expires', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Locked to', 'dr-wallet' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $res['rows'] as $r ) {
			printf(
				'<tr><td><input type="checkbox" name="code_ids[]" value="%d" /></td><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><a href="%s">%s</a></td></tr>',
				(int) $r['id'],
				(int) $r['id'],
				esc_html( (string) $r['name'] ),
				esc_html( $this->typeLabel( $r['type'] ) ),
				esc_html( $this->valueLabel( $r ) ),
				esc_html( $this->statusLabel( $r['status'] ) ),
				esc_html( (int) $r['used_count'] . ' / ' . ( (int) $r['max_uses'] > 0 ? (int) $r['max_uses'] : '∞' ) ),
				esc_html( empty( $r['valid_until'] ) ? __( 'Never', 'dr-wallet' ) : $this->local( $r['valid_until'] ) ),
				esc_html( $this->lockedLabel( $r ) ),
				esc_url( $this->url( array( 'code' => (int) $r['id'] ) ) ),
				esc_html__( 'Open', 'dr-wallet' )
			);
		}
		echo '</tbody></table>';
		echo '<p><select name="bulk_action"><option value="disable">' . esc_html__( 'Disable selected', 'dr-wallet' ) . '</option><option value="enable">' . esc_html__( 'Enable selected', 'dr-wallet' ) . '</option></select> <button class="button">' . esc_html__( 'Apply to selected', 'dr-wallet' ) . '</button></p></form>';
		$pages = (int) ceil( $res['total'] / 30 );
		if ( $pages > 1 ) {
			echo '<div class="drw-pager">' . wp_kses_post( paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'total' => $pages, 'current' => $page ) ) ) . '</div>';
		}
		echo '</div>';
	}

	/** @param array $r Code row. */
	private function valueLabel( array $r ): string {
		if ( 'gift_card_game' === $r['type'] ) {
			$pid = (int) $r['rules']['product_id'];
			$vid = isset( $r['rules']['variation_id'] ) ? (int) $r['rules']['variation_id'] : 0;
			if ( $vid > 0 ) {
				/* translators: 1: variation id, 2: product id. */
				return sprintf( __( 'Variation #%1$d (product #%2$d)', 'dr-wallet' ), $vid, $pid );
			}
			/* translators: %d: product id. */
			return sprintf( __( 'Product #%d', 'dr-wallet' ), $pid );
		}
		$v = Money::fromDecimalString( (string) $r['value'] )->toDecimalString( 2 );
		return 'percent' === $r['discount_kind'] ? $v . '%' : $v . ' ' . $r['currency'];
	}

	private function detail( int $id ): void {
		$r = $this->svc->getCode( $id );
		if ( null === $r ) {
			echo '<p>' . esc_html__( 'Code not found.', 'dr-wallet' ) . '</p>';
			return;
		}
		echo '<div class="drw-card"><h2>' . esc_html( sprintf( /* translators: %d: code id. */ __( 'Code #%d', 'dr-wallet' ), $id ) ) . '</h2><table class="widefat striped drw-table"><tbody>';
		$rows = array(
			__( 'Type', 'dr-wallet' )        => $this->typeLabel( $r['type'] ),
			__( 'Value', 'dr-wallet' )       => $this->valueLabel( $r ),
			__( 'Status', 'dr-wallet' )      => $this->statusLabel( $r['status'] ),
			__( 'Uses', 'dr-wallet' )        => (int) $r['used_count'] . ' / ' . ( (int) $r['max_uses'] > 0 ? (int) $r['max_uses'] : '∞' ),
			__( 'Valid from', 'dr-wallet' )  => empty( $r['valid_from'] ) ? __( 'Immediately', 'dr-wallet' ) : $this->local( $r['valid_from'] ),
			__( 'Expires', 'dr-wallet' )     => empty( $r['valid_until'] ) ? __( 'Never', 'dr-wallet' ) : $this->local( $r['valid_until'] ),
			__( 'Locked to', 'dr-wallet' )   => $this->lockedLabel( $r ),
			__( 'Created', 'dr-wallet' )     => $this->local( $r['created_at'] ) . ' / ' . $this->userLabel( (int) $r['created_by'] ),
			__( 'Name', 'dr-wallet' )        => (string) $r['name'],
			__( 'Notes', 'dr-wallet' )       => (string) $r['notes'],
			__( 'Rules', 'dr-wallet' )       => wp_json_encode( $r['rules'], JSON_UNESCAPED_UNICODE ),
		);
		$lim = CodePeriod::of( CodeRules::normalize( $r['rules'] ) );
		if ( null !== $lim ) {
			$names = array( 'day' => __( 'a day', 'dr-wallet' ), 'week' => __( 'a week', 'dr-wallet' ), 'month' => __( 'a month', 'dr-wallet' ) );
			/* translators: 1: number of uses, 2: "a day" / "a week" / "a month". */
			$rows[ __( 'Uses per period', 'dr-wallet' ) ] = sprintf( __( '%1$d uses %2$s (all customers)', 'dr-wallet' ), $lim['uses'], $names[ $lim['period'] ] );
		}
		if ( 'cart_discount' === $r['type'] && CodeRules::hasCashback( $r['rules'] ) ) {
			$cr  = CodeRules::normalize( $r['rules'] );
			$txt = 'percent' === $cr['cashback_kind'] ? $cr['cashback_value'] . '%' : $cr['cashback_value'] . ' ' . (string) $r['currency'];
			if ( '0.00' !== $cr['cashback_max'] ) {
				/* translators: %s: cap. */
				$txt .= ' · ' . sprintf( __( 'max %s', 'dr-wallet' ), $cr['cashback_max'] );
			}
			if ( $cr['cashback_days'] > 0 ) {
				/* translators: %d: days. */
				$txt .= ' · ' . sprintf( __( '%d days after the order', 'dr-wallet' ), $cr['cashback_days'] );
			}
			if ( '' !== $cr['cashback_until'] ) {
				/* translators: %s: date. */
				$txt .= ' · ' . sprintf( __( 'last day %s', 'dr-wallet' ), $cr['cashback_until'] );
			}
			$rows[ __( 'Cashback', 'dr-wallet' ) ] = $txt;
		}
		$list = CodeCustomers::of( $r );
		if ( ! empty( $list ) ) {
			$names = array_map( array( $this, 'userLabel' ), array_slice( $list, 0, 50 ) );
			/* translators: %d: number of more customers. */
			$more = count( $list ) > 50 ? ' ' . sprintf( __( 'and %d more', 'dr-wallet' ), count( $list ) - 50 ) : '';
			$rows[ __( 'Only these customers', 'dr-wallet' ) ] = implode( ', ', $names ) . $more;
		}
		if ( 'gift_card_game' === $r['type'] && function_exists( 'wc_get_product' ) ) {
			$rows = array_merge( $rows, $this->giftDetailRows( $r['rules'] ) );
		}
		foreach ( $rows as $k => $v ) {
			printf( '<tr><th>%s</th><td>%s</td></tr>', esc_html( $k ), esc_html( (string) $v ) );
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'The code itself is not stored and cannot be shown again. Type and currency cannot be changed; the value only before the first use.', 'dr-wallet' ) . '</p></div>';

		$enable = 'disabled' === $r['status'];
		echo '<div class="drw-card"><h2>' . esc_html__( 'Edit', 'dr-wallet' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-form" novalidate>';
		wp_nonce_field( 'dr_wallet_code_edit_' . $id );
		echo '<input type="hidden" name="action" value="dr_wallet_code_edit" /><input type="hidden" name="code_id" value="' . (int) $id . '" />';
		$until = empty( $r['valid_until'] ) ? '' : str_replace( ' ', 'T', $this->local( $r['valid_until'] ) );
		echo '<div class="drw-row"><label>' . esc_html__( 'Name (for you)', 'dr-wallet' ) . '</label><input type="text" name="name" value="' . esc_attr( (string) $r['name'] ) . '" /></div>';
		echo '<div class="drw-row"><label>' . esc_html__( 'Expires at (empty = never)', 'dr-wallet' ) . '</label><input type="datetime-local" name="valid_until" value="' . esc_attr( $until ) . '" /></div>';
		echo '<div class="drw-row"><label>' . esc_html__( 'Max uses (0 = unlimited, not below uses made)', 'dr-wallet' ) . '</label><input type="text" name="max_uses" value="' . (int) $r['max_uses'] . '" /></div>';
		if ( 'gift_card_game' !== $r['type'] ) {
			if ( (int) $r['used_count'] > 0 ) {
				echo '<p class="description">' . esc_html__( 'The value cannot change: the code has been used.', 'dr-wallet' ) . '</p>';
			} else {
				echo '<div class="drw-row"><label>' . esc_html__( 'Value (only before the first use)', 'dr-wallet' ) . '</label><input type="text" name="value" value="' . esc_attr( (string) $r['value'] ) . '" /></div>';
			}
		}
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'dr-wallet' ) . '</button></p></form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dr_wallet_code_toggle_' . $id );
		echo '<input type="hidden" name="action" value="dr_wallet_code_toggle" /><input type="hidden" name="code_id" value="' . (int) $id . '" /><input type="hidden" name="enable" value="' . ( $enable ? '1' : '0' ) . '" />';
		echo '<button class="button">' . esc_html( $enable ? __( 'Enable this code', 'dr-wallet' ) : __( 'Disable this code', 'dr-wallet' ) ) . '</button></form></div>';

		echo '<div class="drw-card"><h2>' . esc_html__( 'Usage log', 'dr-wallet' ) . '</h2>';
		$usages = $this->svc->usages( $id );
		if ( empty( $usages ) ) {
			echo '<p>' . esc_html__( 'Nothing here yet.', 'dr-wallet' ) . '</p></div>';
			return;
		}
		// Net figures: active redemptions only (a released discount is not a use; a gift card is one use, not two rows).
		$summary = CodeService::usageSummary( $this->svc->usages( $id, 5000 ) );
		$sum     = array();
		foreach ( $summary['totals'] as $c => $m ) {
			$sum[] = $m->toDecimalString( 2 ) . ' ' . $c;
		}
		/* translators: 1: number of uses, 2: number of customers, 3: total amounts. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Uses: %1$d. Customers: %2$d. Total amount: %3$s.', 'dr-wallet' ), $summary['uses'], $summary['customers'], empty( $sum ) ? '-' : implode( ', ', $sum ) ) ) . '</p>';
		echo '<table class="widefat striped drw-table"><thead><tr><th>' . esc_html__( 'Date', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Customer', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Order', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Event', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Amount', 'dr-wallet' ) . '</th></tr></thead><tbody>';
		foreach ( $usages as $u ) {
			$order = '-';
			if ( ! empty( $u['order_id'] ) ) {
				$o     = wc_get_order( (int) $u['order_id'] );
				$order = $o ? '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . (int) $u['order_id'] . '</a>' : '#' . (int) $u['order_id'];
			}
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( $this->local( $u['created_at'] ) ),
				esc_html( $this->userLabel( (int) $u['user_id'] ) ),
				wp_kses_post( $order ),
				esc_html( $this->kindLabel( $u['kind'] ) ),
				esc_html( null === $u['amount'] ? '-' : Money::fromDecimalString( (string) $u['amount'] )->toDecimalString( 2 ) . ' ' . $u['currency'] )
			);
		}
		echo '</tbody></table></div>';
	}

	/** @return array|null GiftProduct::describe() of a product or variation id, null when WooCommerce has none. */
	private function giftInfo( int $id ) {
		if ( $id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$p = wc_get_product( $id );
		if ( ! $p ) {
			return null;
		}
		$parent = $p->get_parent_id() > 0 ? wc_get_product( $p->get_parent_id() ) : null;
		return GiftProduct::describe( $p, $parent ? $parent : null );
	}

	/** AJAX: is the picked product out of stock? (capability, then nonce, then input). */
	public function ajax_gift_product(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( 'dr_wallet_gift_product', 'nonce' );
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- verified above.
		wp_send_json_success( array( 'out_of_stock' => GiftProduct::outOfStock( $this->giftInfo( $id ) ) ) );
	}

	/** Read-only product facts for the detail view. @return array<string,string> */
	private function giftDetailRows( array $rules ): array {
		$p = wc_get_product( GiftProduct::targetId( $rules ) );
		if ( ! $p ) {
			return array( __( 'Game product', 'dr-wallet' ) => sprintf( /* translators: %d: product id. */ __( 'Product #%d', 'dr-wallet' ), (int) $rules['product_id'] ) . ' (' . __( 'not found', 'dr-wallet' ) . ')' );
		}
		$parent = $p->get_parent_id() > 0 ? wc_get_product( $p->get_parent_id() ) : null;
		$rows   = array( __( 'Game product', 'dr-wallet' ) => ( $parent ? $parent : $p )->get_name() );
		if ( $parent ) {
			$rows[ __( 'Variation', 'dr-wallet' ) ] = wc_get_formatted_variation( $p, true ) . ' (#' . (int) $p->get_id() . ')';
		}
		// A variation without its own SKU shows WooCommerce's fallback: the parent's SKU.
		$rows[ __( 'SKU', 'dr-wallet' ) ] = '' !== (string) $p->get_sku() ? (string) $p->get_sku() : '-';
		return $rows;
	}

	private function form(): void {
		if ( ! FeatureGate::codesAllowed( Features::all() ) ) {
			return; // Creation is off while codes are off (the notice above says why).
		}
		$old = self::$old;
		$v   = function ( $k, $d = '' ) use ( $old ) {
			return isset( $old[ $k ] ) && is_scalar( $old[ $k ] ) ? (string) $old[ $k ] : $d;
		};
		$sel = function ( string $name, array $options, string $current ) {
			echo '<select name="' . esc_attr( $name ) . '">';
			foreach ( $options as $val => $label ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $val ), selected( $current, (string) $val, false ), esc_html( $label ) );
			}
			echo '</select>';
		};
		/**
		 * One form row. $field is the form field name (its types come from CodeFormFields). $help is a string, or an
		 * array type => text so each type shows only its own help. $attrs: extra data-* (kinds).
		 */
		$row = function ( string $field, string $label, callable $fn, $help = '', array $attrs = array() ) {
			$extra = '';
			foreach ( $attrs as $k => $val ) {
				$extra .= ' data-' . esc_attr( $k ) . '="' . esc_attr( $val ) . '"';
			}
			echo '<div class="drw-row" data-types="' . esc_attr( CodeFormFields::typesFor( $field ) ) . '"' . $extra . '><label>' . esc_html( $label ) . '</label><div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
			$fn();
			if ( is_array( $help ) ) {
				foreach ( $help as $type => $text ) {
					echo '<p class="description" data-types="' . esc_attr( $type ) . '">' . esc_html( $text ) . '</p>';
				}
			} elseif ( '' !== $help ) {
				echo '<p class="description">' . esc_html( $help ) . '</p>';
			}
			if ( isset( self::$fieldErrors[ $field ] ) ) {
				echo '<span class="drw-err">' . esc_html( self::$fieldErrors[ $field ] ) . '</span>';
			}
			echo '</div></div>';
		};
		$text = function ( string $name, string $default = '', string $type = 'text' ) use ( $v ) {
			return function () use ( $name, $default, $v, $type ) {
				printf( '<input type="%s" name="%s" value="%s" />', esc_attr( $type ), esc_attr( $name ), esc_attr( $v( $name, $default ) ) );
			};
		};
		$box = function ( string $title, string $types, callable $body ) {
			echo '<div class="drw-box" data-types="' . esc_attr( $types ) . '">';
			if ( '' !== $title ) {
				echo '<h3>' . esc_html( $title ) . '</h3>';
			}
			$body();
			echo '</div>';
		};
		$chosenGift = GiftProduct::parsePicker( isset( $old['product_id'] ) ? $old['product_id'] : '' );
		$giftOos    = $chosenGift > 0 && GiftProduct::outOfStock( $this->giftInfo( $chosenGift ) );
		$pickState  = PickerInput::state( $old, CodeScopeInput::PREFIX );

		echo '<div class="drw-card"><h2>' . esc_html__( 'Create codes', 'dr-wallet' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( $this->url( array( 'view' => 'new' ) ) ) . '" class="drw-form" novalidate id="drw-code-form">';
		wp_nonce_field( 'dr_wallet_code_create' );
		echo '<input type="hidden" name="dr_wallet_code_create" value="1" /><input type="hidden" name="token" value="' . esc_attr( wp_generate_uuid4() ) . '" />';

		echo '<div class="drw-box">';
		echo '<div class="drw-row"><label>' . esc_html__( 'Type', 'dr-wallet' ) . '</label><div>';
		$sel( 'type', array(
			'wallet_credit'  => $this->typeLabel( 'wallet_credit' ),
			'cart_discount'  => $this->typeLabel( 'cart_discount' ),
			'gift_card_game' => $this->typeLabel( 'gift_card_game' ),
		), $v( 'type', 'wallet_credit' ) );
		echo '</div></div>';
		$row( 'count', __( 'Number of codes (1-500)', 'dr-wallet' ), $text( 'count', '1' ), __( 'More than one: the codes are downloaded once as a CSV file and are not kept anywhere.', 'dr-wallet' ) );
		$row( 'discount_kind', __( 'Discount kind', 'dr-wallet' ), function () use ( $sel, $v ) {
			$sel( 'discount_kind', array( 'percent' => __( 'Percent', 'dr-wallet' ), 'fixed' => __( 'Fixed amount', 'dr-wallet' ) ), $v( 'discount_kind', 'percent' ) );
		} );
		$row( 'value', __( 'Value', 'dr-wallet' ), $text( 'value' ), array(
			'wallet_credit' => __( 'The amount added to the customer\'s wallet.', 'dr-wallet' ),
			'cart_discount' => __( 'A percent (0-100) or a fixed amount, depending on the discount kind.', 'dr-wallet' ),
		) );
		$row( 'currency', __( 'Currency', 'dr-wallet' ), function () use ( $sel, $v ) {
			$sel( 'currency', array_combine( array_merge( array( '' ), Currency::all() ), array_merge( array( '-' ), Currency::all() ) ), $v( 'currency', Currency::base() ) );
		}, array(
			'wallet_credit' => __( 'The wallet batch is created in THIS currency (no conversion).', 'dr-wallet' ),
			'cart_discount' => __( 'Fixed discount: converted to the cart currency at use. Percent discount: used only for the min/max amount rules; leave "-" to use the cart currency.', 'dr-wallet' ),
		) );
		$row( 'product_id', __( 'Game product', 'dr-wallet' ), function () use ( $chosenGift, $giftOos ) {
			echo '<div data-drw-gift data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'dr_wallet_gift_product' ) ) . '">';
			echo ProductPicker::productsSelect( 'product_id', $chosenGift > 0 ? array( $chosenGift ) : array(), false ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
			echo '</div><p class="description drw-warn' . ( $giftOos ? '' : ' drw-hidden' ) . '" data-drw-stock>' . esc_html__( 'This product is out of stock. The gift order is still created (the total is 0) and stock is not checked when the code is redeemed.', 'dr-wallet' ) . '</p>';
		}, __( 'Search by name or SKU, or pick a variation. The order uses the product\'s own price; the code is a voucher for it.', 'dr-wallet' ) );
		$row( 'max_uses', __( 'Max uses (0 = unlimited)', 'dr-wallet' ), $text( 'max_uses', '1' ) );
		$row( 'valid_from', __( 'Valid from (empty = now)', 'dr-wallet' ), $text( 'valid_from', '', 'datetime-local' ) );
		$row( 'valid_until', __( 'Expires at (empty = never)', 'dr-wallet' ), $text( 'valid_until', '', 'datetime-local' ) );
		if ( Features::enabled( 'code_period_limit' ) ) {
			$row( 'period', __( 'Uses per period', 'dr-wallet' ), function () use ( $sel, $v ) {
				$sel( 'period', array( '' => __( 'No period limit', 'dr-wallet' ), 'day' => __( 'Per day', 'dr-wallet' ), 'week' => __( 'Per week', 'dr-wallet' ), 'month' => __( 'Per month', 'dr-wallet' ) ), $v( 'period', '' ) );
				echo ' <input type="number" min="1" name="period_uses" value="' . esc_attr( $v( 'period_uses', '' ) ) . '" placeholder="' . esc_attr__( 'Uses', 'dr-wallet' ) . '" style="width:7em" />';
			}, __( 'All customers together. When the uses of a day, week or month are taken, the code stops and works again when the next period starts, until it expires. Max uses still caps the total. Days follow the site time zone; a week starts on the "Week starts on" day of Settings > General.', 'dr-wallet' ) );
		}
		$row( 'locked_user', __( 'Lock to customer (id, login or email)', 'dr-wallet' ), $text( 'locked_user' ) );
		if ( Features::enabled( 'codes_customers' ) ) {
			$row( 'customers_mode', __( 'Customers', 'dr-wallet' ), function () use ( $sel, $v ) {
				$sel( 'customers_mode', array(
					'none'   => __( 'Any customer', 'dr-wallet' ),
					'shared' => __( 'One code for the chosen customers', 'dr-wallet' ),
					'each'   => __( 'A separate code for each chosen customer', 'dr-wallet' ),
				), $v( 'customers_mode', 'none' ) );
			}, __( 'One code: only the chosen customers can use it, each up to "Uses per customer" (Max uses still caps the total). A code each: every chosen customer gets their own code, locked to them; "Number of codes" is ignored.', 'dr-wallet' ) );
			$picked = isset( $old['customers'] ) ? CodeCustomers::ids( $old['customers'] ) : array();
			$row( 'customers', __( 'Choose customers', 'dr-wallet' ), function () use ( $picked ) {
				echo '<select class="wc-customer-search" multiple="multiple" name="customers[]" style="width:100%" data-minimum_input_length="3" data-placeholder="' . esc_attr__( 'Search by name, email or ID (3 letters)', 'dr-wallet' ) . '">';
				foreach ( $picked as $id ) {
					$u = get_userdata( $id );
					if ( $u ) {
						printf( '<option value="%d" selected="selected">%s</option>', (int) $id, esc_html( sprintf( '%s (#%d - %s)', $u->display_name, $id, $u->user_email ) ) );
					}
				}
				echo '</select>';
			}, __( 'Type 3 letters, then pick as many customers as you need.', 'dr-wallet' ), array( 'drw-who' => 'shared each' ) );
			$row( 'customers_limit', __( 'Uses per customer (0 = no limit)', 'dr-wallet' ), $text( 'customers_limit', '1' ), '', array( 'drw-who' => 'shared' ) );
			$row( 'customers_email', __( 'Email the codes', 'dr-wallet' ), function () use ( $v ) {
				echo '<label><input type="checkbox" name="customers_email" value="1"' . checked( '1', $v( 'customers_email' ), false ) . ' /> ' . esc_html__( 'Email each customer their own code (in their language). The codes are also shown here once.', 'dr-wallet' ) . '</label>';
			}, '', array( 'drw-who' => 'each' ) );
		}
		$row( 'app_only', __( 'Mobile app only', 'dr-wallet' ), function () use ( $v ) {
			echo '<label><input type="checkbox" name="app_only" value="1"' . checked( '1', $v( 'app_only' ), false ) . ' /> ' . esc_html__( 'Accept this code only in the mobile app. The website refuses it.', 'dr-wallet' ) . '</label>';
		} );
		$row( 'batch_expiry_days', __( 'Credit expires after (days, 0 = open)', 'dr-wallet' ), $text( 'batch_expiry_days', '0' ) );
		$row( 'usage_limit_per_user', __( 'Uses per customer (0 = no limit)', 'dr-wallet' ), $text( 'usage_limit_per_user', '0' ) );
		$row( 'wallet_uses', __( 'Uses per customer (0 = no limit)', 'dr-wallet' ), $text( 'wallet_uses', '1' ), '', array( 'drw-who' => 'none' ) );
		$row( 'name', __( 'Name (for you, shown in the list)', 'dr-wallet' ), $text( 'name' ), __( 'Never shown to customers.', 'dr-wallet' ) );
		$row( 'notes', __( 'Notes', 'dr-wallet' ), function () use ( $v ) {
			echo '<textarea name="notes" rows="2">' . esc_textarea( $v( 'notes' ) ) . '</textarea>';
		}, __( 'Visible to admins only. Do not write the code here.', 'dr-wallet' ) );
		echo '</div>';

		$box( __( 'Order discount rules', 'dr-wallet' ), 'cart_discount', function () use ( $row, $sel, $v, $text, $pickState ) {
			$row( 'target', __( 'Target', 'dr-wallet' ), function () use ( $sel, $v ) {
				$sel( 'target', array( 'cart' => __( 'Whole cart', 'dr-wallet' ), 'product' => __( 'Matching products only', 'dr-wallet' ) ), $v( 'target', 'cart' ) );
			} );
			ob_start();
			$sel( 'mode', array( 'include' => __( 'Include', 'dr-wallet' ), 'exclude' => __( 'Exclude', 'dr-wallet' ) ), $v( 'mode', 'include' ) );
			$mode = (string) ob_get_clean();
			echo ProductPicker::render( // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside; $mode is built by $sel (escaped).
				CodeScopeInput::PREFIX,
				$v( 'apply_to', 'all' ),
				$pickState,
				array(
					'label'        => __( 'Restrict to', 'dr-wallet' ),
					'target_name'  => 'apply_to',
					'after_target' => $mode,
					'help'         => __( 'Include: only these count. Exclude: everything except these.', 'dr-wallet' ),
					'groups'       => true,
					'targets'      => array(
						'all'        => array( __( 'Whole cart (all products)', 'dr-wallet' ), '' ),
						'categories' => array( __( 'A category (or categories)', 'dr-wallet' ), 'category' ),
						'products'   => array( __( 'Products and variations', 'dr-wallet' ), 'product' ),
						'groups'     => array( __( 'A named group of products', 'dr-wallet' ), 'group' ),
					),
				)
			);
			if ( isset( self::$fieldErrors['apply_to'] ) ) {
				echo '<span class="drw-err">' . esc_html( self::$fieldErrors['apply_to'] ) . '</span>';
			}
			$row( 'min_amount', __( 'Minimum eligible subtotal (code currency)', 'dr-wallet' ), $text( 'min_amount', '0' ) );
			$row( 'max_amount', __( 'Maximum eligible subtotal (0 = none)', 'dr-wallet' ), $text( 'max_amount', '0' ) );
			$row( 'min_items', __( 'Minimum items (0 = none)', 'dr-wallet' ), $text( 'min_items', '0' ) );
			$row( 'max_items', __( 'Maximum items (0 = none)', 'dr-wallet' ), $text( 'max_items', '0' ) );
			$row( 'order_rule', __( 'Order rule', 'dr-wallet' ), function () use ( $sel, $v ) {
				$sel( 'order_rule', array( 'any' => __( 'Any order', 'dr-wallet' ), 'returning' => __( 'Returning customer (not the first order)', 'dr-wallet' ), 'nth_order' => __( 'Only the customer\'s Nth order', 'dr-wallet' ), 'specific_orders' => __( 'Only the listed order numbers', 'dr-wallet' ) ), $v( 'order_rule', 'any' ) );
			} );
			$row( 'nth', __( 'N (Nth order)', 'dr-wallet' ), $text( 'nth', '0' ) );
			$row( 'ordinals', __( 'Order numbers', 'dr-wallet' ), $text( 'ordinals' ), __( 'Comma separated, e.g. 1, 3. Counted from the customer\'s completed orders (the order being placed is completed + 1).', 'dr-wallet' ) );
		} );
		if ( Features::enabled( 'code_cashback' ) ) {
			$box( __( 'Cashback with this code', 'dr-wallet' ), 'cart_discount', function () use ( $row, $sel, $v, $text ) {
				echo '<p class="description">' . esc_html__( 'The order that uses this code also earns cashback, added to the wallet when the order is completed, on what the code covers after its discount. For cashback only, leave the discount Value empty.', 'dr-wallet' ) . '</p>';
				$row( 'cashback_kind', __( 'Cashback type', 'dr-wallet' ), function () use ( $sel, $v ) {
					$sel( 'cashback_kind', array( '' => __( 'No cashback', 'dr-wallet' ), 'percent' => __( 'Percent', 'dr-wallet' ), 'fixed' => __( 'Fixed amount', 'dr-wallet' ) ), $v( 'cashback_kind', '' ) );
				} );
				$row( 'cashback_value', __( 'Cashback value', 'dr-wallet' ), $text( 'cashback_value' ), __( 'Percent: 0-100. Fixed: in the code currency (converted to the order currency).', 'dr-wallet' ) );
				$row( 'cashback_max', __( 'Cashback cap (0 = none)', 'dr-wallet' ), $text( 'cashback_max', '0' ) );
				$row( 'cashback_days', __( 'Days after the order (0 = no limit)', 'dr-wallet' ), $text( 'cashback_days', '0' ), __( 'The cashback can be used for this many days from the order date.', 'dr-wallet' ) );
				$row( 'cashback_until', __( 'Last day (empty = none)', 'dr-wallet' ), $text( 'cashback_until', '', 'date' ), __( 'After this day the cashback cannot be used, even if its days after the order are not over. Orders completed after it get no cashback.', 'dr-wallet' ) );
			} );
		}

		echo '<p><button class="button button-primary">' . esc_html__( 'Create', 'dr-wallet' ) . '</button></p></form></div>';
		$this->form_script();
	}

	/**
	 * Shows only the fields of the chosen type (rows carry data-types, optionally data-kinds), and checks the stock of the
	 * picked game product. The "Restrict to" picker has its own script (assets/picker.js). Without JavaScript every
	 * field stays visible; the server ignores the rest.
	 */
	private function form_script(): void {
		echo '<script>' . <<<'JS'
(function () {
	var f = document.getElementById('drw-code-form');
	if (!f || !f.querySelectorAll) { return; }
	var type = f.elements.type, kind = f.elements.discount_kind;
	var els = [].slice.call(f.querySelectorAll('[data-types]'));
	function has(list, v) { return (' ' + list + ' ').indexOf(' ' + v + ' ') > -1; }
	function refresh() {
		var t = type.value, k = kind ? kind.value : '';
		els.forEach(function (el) {
			var ok = has(el.getAttribute('data-types'), t);
			var ks = el.getAttribute('data-kinds');
			if (ok && ks && t === 'cart_discount') { ok = has(ks, k); }
			el.classList.toggle('drw-hidden', !ok);
			[].forEach.call(el.querySelectorAll('input,select,textarea'), function (i) { i.disabled = !ok; });
		});
	}
	[type, kind].forEach(function (c) { if (c) { c.addEventListener('change', refresh); } });
	refresh();

	var who = f.elements.customers_mode;
	if (who) {
		var whoEls = [].slice.call(f.querySelectorAll('[data-drw-who]')), countRow = f.querySelector('[name="count"]');
		var whoRefresh = function () {
			whoEls.forEach(function (el) { el.classList.toggle('drw-who-off', !has(el.getAttribute('data-drw-who'), who.value)); });
			if (countRow) { countRow.closest('.drw-row').classList.toggle('drw-who-off', who.value === 'each'); }
		};
		who.addEventListener('change', whoRefresh);
		whoRefresh();
	}

	var pick = f.querySelector('[data-drw-gift] select'), note = f.querySelector('[data-drw-stock]');
	if (pick && note && window.jQuery) {
		var box = pick.parentNode;
		window.jQuery(pick).on('change', function () {
			var id = pick.value;
			note.classList.add('drw-hidden');
			if (!id) { return; }
			var x = new XMLHttpRequest();
			x.open('GET', box.getAttribute('data-ajax') + '?action=dr_wallet_gift_product&nonce=' + encodeURIComponent(box.getAttribute('data-nonce')) + '&id=' + encodeURIComponent(id));
			x.onload = function () {
				try {
					var r = JSON.parse(x.responseText);
					if (pick.value === id && r && r.success && r.data.out_of_stock) { note.classList.remove('drw-hidden'); }
				} catch (e) {}
			};
			x.send();
		});
	}
})();
JS
		. '</script>';
	}
}
