<?php
/**
 * "No refund once paid" consent (feature `no_refund_consent`, off by default).
 *
 * A cart that holds a gift line (Buy as a gift) or a product marked "Code product: no refund once paid" cannot be
 * placed until the customer ticks the notice that, once paid, the code or gift cannot be refunded and its value cannot
 * be returned. Checked on the server in the classic checkout and in the Checkout block (Store API). The time of the
 * consent is kept on the order and shown to the admin.
 *
 * @package DrWallet
 */

namespace DrWallet;

use DrWallet\Codes\BuyAsGift;
use DrWallet\Codes\GiftPolicy;

final class NoRefundConsent {

	const PRODUCT_META = '_dr_wallet_no_refund';
	const FIELD        = 'dr_wallet_no_refund';
	const SESSION      = 'dr_wallet_no_refund_ok';
	const ORDER_META   = '_dr_wallet_no_refund_accepted';
	const ORDER_SIG    = '_dr_wallet_no_refund_lines';
	const NAMESPACE_ID = 'dr-wallet-consent';

	public static function enabled(): bool {
		return Features::enabled( 'no_refund_consent' );
	}

	/** Pure: does a cart with these lines need the consent? @param array[] $lines gift (bool), flagged (bool). */
	public static function needed( array $lines ): bool {
		foreach ( $lines as $l ) {
			if ( ! empty( $l['gift'] ) || ! empty( $l['flagged'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pure: what the consent was given for. Lines that need it (gift or flagged), as product / variation / quantity, in a
	 * stable order: the consent stays valid while those lines do not change (totals and addresses may).
	 *
	 * @param array[] $lines product_id, variation_id, qty, gift (bool), flagged (bool).
	 */
	public static function signature( array $lines ): string {
		$keep = array();
		foreach ( $lines as $l ) {
			if ( ! empty( $l['gift'] ) || ! empty( $l['flagged'] ) ) {
				$keep[] = (int) $l['product_id'] . ':' . (int) $l['variation_id'] . ':' . (int) $l['qty'] . ':' . ( empty( $l['gift'] ) ? 0 : 1 );
			}
		}
		sort( $keep );
		return empty( $keep ) ? '' : md5( implode( '|', $keep ) );
	}

	public static function label(): string {
		return __( 'I understand that once I place the order and receive the code, the code or gift cannot be refunded or exchanged in any way.', 'dr-wallet' );
	}

	public static function refusal(): string {
		return __( 'Please accept the notice: once the order is placed and the code is received, the code or gift cannot be refunded or exchanged in any way.', 'dr-wallet' );
	}

	public function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'product_field' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_field' ) );
		// Classic checkout: outside the refreshed payment fragment, so the tick survives address / shipping changes.
		add_action( 'woocommerce_checkout_before_order_review_heading', array( $this, 'render_checkbox' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic' ), 20, 2 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'record_classic' ), 20, 1 );
		// Checkout block (Store API).
		add_action( 'init', array( $this, 'register_store_api' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_block_script' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate_block' ), 20, 2 );
		// Forgotten once the order is paid (not when it is placed: a declined card is retried with the same consent).
		add_action( 'woocommerce_payment_complete', array( $this, 'forget' ), 20, 1 );
		add_action( 'woocommerce_thankyou', array( $this, 'forget' ), 20, 1 );
		// Pay-for-order page (an order created by an admin, or before the switch was turned on).
		add_action( 'woocommerce_pay_order_before_submit', array( $this, 'render_pay_checkbox' ) );
		add_action( 'woocommerce_before_pay_action', array( $this, 'validate_pay' ), 10, 1 );
		// Admin order screen.
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'admin_order_line' ), 20, 1 );
		// No return from the customer side: the My Account "Cancel" action (and its handler) is not offered for gift or
		// code orders; a refund is only ever made by hand by the shop (WC 9.4.0: wc_get_account_orders_actions(),
		// WC_Form_Handler::cancel_order()).
		add_filter( 'woocommerce_valid_order_statuses_for_cancel', array( $this, 'no_customer_cancel' ), 20, 2 );
	}

	/* ---------------- product option ---------------- */

	public function product_field(): void {
		if ( ! self::enabled() || ! function_exists( 'woocommerce_wp_checkbox' ) ) {
			return;
		}
		woocommerce_wp_checkbox(
			array(
				'id'          => self::PRODUCT_META,
				'label'       => __( 'Code product: no refund once paid', 'dr-wallet' ),
				'description' => __( 'The customer must accept, before paying, that the code cannot be refunded once paid.', 'dr-wallet' ),
			)
		);
	}

	/** @param int $productId Product id. */
	public function save_product_field( $productId ): void {
		if ( ! self::enabled() ) {
			return;
		}
		update_post_meta( (int) $productId, self::PRODUCT_META, isset( $_POST[ self::PRODUCT_META ] ) ? 'yes' : 'no' ); // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verifies its product nonce.
	}

	/* ---------------- cart ---------------- */

	private static function flagged( int $productId, int $variationId ): bool {
		foreach ( array_filter( array( $variationId, $productId ) ) as $id ) {
			if ( 'yes' === get_post_meta( (int) $id, self::PRODUCT_META, true ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return array[] The current cart as signature() / needed() lines. */
	private static function cartLines(): array {
		$lines = array();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				$vid     = (int) ( isset( $item['variation_id'] ) ? $item['variation_id'] : 0 );
				$lines[] = array(
					'product_id'   => (int) $item['product_id'],
					'variation_id' => $vid,
					'qty'          => (int) $item['quantity'],
					'gift'         => isset( $item[ BuyAsGift::CART_KEY ] ) && GiftPolicy::isGift( $item[ BuyAsGift::CART_KEY ] ),
					'flagged'      => self::flagged( (int) $item['product_id'], $vid ),
				);
			}
		}
		return $lines;
	}

	/**
	 * @param string[]       $statuses Statuses the customer may cancel from.
	 * @param \WC_Order|null $order    Order.
	 */
	public function no_customer_cancel( $statuses, $order = null ) {
		if ( ! self::enabled() || ! $order instanceof \WC_Order ) {
			return $statuses;
		}
		if ( self::needed( self::orderLines( $order ) ) || $order->get_meta( Codes\Redeem::META_GIFT ) || $order->get_meta( Codes\BuyAsGift::RECIPIENT_META ) ) {
			return array();
		}
		return $statuses;
	}

	/** @param \WC_Order $order @return array[] The order as signature() / needed() lines. */
	private static function orderLines( $order ): array {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) ) {
				continue;
			}
			if ( '' !== (string) $item->get_meta( \DrWallet\BonusGames::ITEM_FOR, true ) ) {
				continue; // A free game (bonus games) is not in the cart the customer agreed on.
			}
			$lines[] = array(
				'product_id'   => (int) $item->get_product_id(),
				'variation_id' => (int) $item->get_variation_id(),
				'qty'          => (int) $item->get_quantity(),
				'gift'         => GiftPolicy::isGift( $item->get_meta( BuyAsGift::ITEM_META, true ) ),
				'flagged'      => self::flagged( (int) $item->get_product_id(), (int) $item->get_variation_id() ),
			);
		}
		return $lines;
	}

	/** Does the current cart need the consent? */
	public static function cartNeeds(): bool {
		return self::enabled() && self::needed( self::cartLines() );
	}

	/** The customer ticked the box (Checkout block) for exactly these gift / code lines. */
	private static function sessionAccepted( array $lines ): bool {
		$sig = self::signature( $lines );
		return '' !== $sig && function_exists( 'WC' ) && WC()->session && WC()->session->get( self::SESSION ) === $sig;
	}

	/* ---------------- classic checkout ---------------- */

	public function render_checkbox(): void {
		if ( self::cartNeeds() ) {
			$this->checkbox_html();
		}
	}

	private function checkbox_html(): void {
		echo '<p class="form-row validate-required dr-wallet-no-refund"><label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">';
		echo '<input type="checkbox" class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="' . esc_attr( self::FIELD ) . '" value="1" /> ';
		echo '<span>' . esc_html( self::label() ) . '</span>&nbsp;<abbr class="required" title="' . esc_attr__( 'required', 'dr-wallet' ) . '">*</abbr></label></p>';
	}

	/**
	 * @param array     $data   Posted checkout data.
	 * @param \WP_Error $errors Errors.
	 */
	public function validate_classic( $data, $errors ): void {
		if ( self::cartNeeds() && empty( $_POST[ self::FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verified the checkout nonce.
			$errors->add( 'dr_wallet_no_refund', self::refusal() );
		}
	}

	/** @param \WC_Order $order Order being created. */
	public function record_classic( $order ): void {
		if ( self::cartNeeds() && ! empty( $_POST[ self::FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verified the checkout nonce.
			self::record( $order );
		}
	}

	/** Consent time, and the gift / code lines it was given for (an order reused with other lines asks again). */
	private static function record( $order ): void {
		$order->update_meta_data( self::ORDER_META, gmdate( 'Y-m-d H:i:s' ) );
		$order->update_meta_data( self::ORDER_SIG, self::signature( self::orderLines( $order ) ) );
	}

	/** The order holds a consent given for exactly its current gift / code lines. */
	private static function orderAccepted( $order ): bool {
		return '' !== (string) $order->get_meta( self::ORDER_META )
			&& (string) $order->get_meta( self::ORDER_SIG ) === self::signature( self::orderLines( $order ) );
	}

	/* ---------------- Checkout block ---------------- */

	public function register_store_api(): void {
		if ( ! self::enabled() || ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'cart',
				'namespace'       => self::NAMESPACE_ID,
				'data_callback'   => array( $this, 'cart_data' ),
				'schema_callback' => array( $this, 'cart_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::NAMESPACE_ID,
				'callback'  => array( $this, 'store_api_update' ),
			)
		);
	}

	/** @return array{required:bool,accepted:bool,label:string} */
	public function cart_data(): array {
		$need = self::cartNeeds();
		return array(
			'required' => $need,
			'accepted' => $need && self::sessionAccepted( self::cartLines() ),
			'label'    => $need ? self::label() : '',
		);
	}

	public function cart_schema(): array {
		return array(
			'required' => array( 'type' => 'boolean', 'context' => array( 'view', 'edit' ), 'readonly' => true ),
			'accepted' => array( 'type' => 'boolean', 'context' => array( 'view', 'edit' ), 'readonly' => true ),
			'label'    => array( 'type' => 'string', 'context' => array( 'view', 'edit' ), 'readonly' => true ),
		);
	}

	/** @param array $data { accepted: bool } from the block. */
	public function store_api_update( $data ): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			// Bound to the gift / code lines ticked for: a later, different cart asks again.
			WC()->session->set( self::SESSION, is_array( $data ) && ! empty( $data['accepted'] ) ? self::signature( self::cartLines() ) : '' );
		}
	}

	public function enqueue_block_script(): void {
		if ( ! self::enabled() || ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		// Draws only inside the Checkout block (on a classic page there is no checkout plugin area).
		wp_enqueue_script( 'dr-wallet-blocks-consent', plugins_url( 'assets/blocks-consent.js', DR_WALLET_FILE ), array( 'wc-blocks-checkout', 'wp-plugins', 'wp-element' ), \DrWallet\Plugin::assetVersion( 'assets/blocks-consent.js' ), true );
	}

	/**
	 * Store API checkout: refuse the order when the consent is needed and was not given.
	 *
	 * @param \WC_Order        $order   Draft order.
	 * @param \WP_REST_Request $request Request.
	 */
	public function validate_block( $order, $request ): void {
		if ( ! self::enabled() || ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
			return;
		}
		$lines = self::orderLines( $order ); // The order being paid (cart checkout or an existing order).
		if ( ! self::needed( $lines ) || self::orderAccepted( $order ) ) {
			return;
		}
		if ( ! self::sessionAccepted( $lines ) ) {
			if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'dr_wallet_no_refund', esc_html( self::refusal() ), 400 );
			}
			return;
		}
		if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) ) {
			self::record( $order ); // Saved by WooCommerce right after this hook.
			$this->forget();         // The order keeps the consent for its retries; the next cart asks again.
		}
	}

	/** The consent is asked again for the next order. */
	public function forget(): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::SESSION, '' );
		}
	}

	/* ---------------- pay-for-order page ---------------- */

	private static function payOrder() {
		return function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-pay' ) ? wc_get_order( absint( get_query_var( 'order-pay' ) ) ) : null;
	}

	private static function orderNeeds( $order ): bool {
		return self::enabled() && $order instanceof \WC_Order && self::needed( self::orderLines( $order ) ) && ! self::orderAccepted( $order );
	}

	public function render_pay_checkbox(): void {
		if ( self::orderNeeds( self::payOrder() ) ) {
			$this->checkbox_html();
		}
	}

	/** `woocommerce_before_pay_action`: an error notice stops WooCommerce before the payment is processed. */
	public function validate_pay( $order ): void {
		if ( ! self::orderNeeds( $order ) ) {
			return;
		}
		if ( empty( $_POST[ self::FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce verified the pay nonce.
			wc_add_notice( self::refusal(), 'error' );
			return;
		}
		self::record( $order );
		$order->save();
	}

	/* ---------------- admin ---------------- */

	/** @param \WC_Order $order Order. */
	public function admin_order_line( $order ): void {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return;
		}
		$at = (string) $order->get_meta( self::ORDER_META );
		if ( '' === $at ) {
			return;
		}
		/* translators: %s: date and time (UTC). */
		echo '<p class="form-field form-field-wide dr-wallet-no-refund-admin"><strong>' . esc_html( sprintf( __( 'Customer accepted "no refund once paid" on %s UTC', 'dr-wallet' ), $at ) ) . '</strong></p>';
	}
}
