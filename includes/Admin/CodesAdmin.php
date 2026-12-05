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

use DrWallet\Codes\CodeRules;
use DrWallet\Codes\CodeService;
use DrWallet\Codes\GiftProduct;
use DrWallet\Currency;
use DrWallet\FeatureGate;
use DrWallet\Features;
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
			'Currency must be USD or EGP.'                                => __( 'Currency must be USD or EGP.', 'dr-wallet' ),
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
			'List at least one ID for the chosen restriction.'            => __( 'List at least one ID for the chosen restriction.', 'dr-wallet' ),
			'Enter the order number (1 or more).'                         => __( 'Enter the order number (1 or more).', 'dr-wallet' ),
			'Enter at least one order number.'                            => __( 'Enter at least one order number.', 'dr-wallet' ),
			'The minimum amount cannot exceed the maximum.'               => __( 'The minimum amount cannot exceed the maximum.', 'dr-wallet' ),
			'The minimum items cannot exceed the maximum.'                => __( 'The minimum items cannot exceed the maximum.', 'dr-wallet' ),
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
		$ids = CodeRules::parseList( $this->s( $raw, 'ids' ) );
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
			'rules'          => array(
				'batch_expiry_days'    => $this->s( $raw, 'batch_expiry_days', '0' ),
				'usage_limit_per_user' => $this->s( $raw, 'usage_limit_per_user', '0' ),
				'target'               => $this->s( $raw, 'target' ),
				'apply_to'             => $val,
				'mode'                 => $this->s( $raw, 'mode' ),
				'ids'                  => $ids,
				'groups'               => CodeRules::parseGroups( $this->s( $raw, 'groups' ) ),
				'min_amount'           => $this->s( $raw, 'min_amount', '0' ),
				'max_amount'           => $this->s( $raw, 'max_amount', '0' ),
				'min_items'            => $this->s( $raw, 'min_items', '0' ),
				'max_items'            => $this->s( $raw, 'max_items', '0' ),
				'order_rule'           => $this->s( $raw, 'order_rule' ),
				'nth'                  => $this->s( $raw, 'nth', '0' ),
				'ordinals'             => CodeRules::parseList( $this->s( $raw, 'ordinals' ) ),
				'product_id'           => 0,
				'variation_id'         => 0,
			),
		);
		$errors = array();
		if ( 'gift_card_game' === $in['type'] ) {
			$gift = GiftProduct::resolve( GiftProduct::parsePicker( isset( $raw['product_id'] ) ? $raw['product_id'] : '' ), $this->giftInfo( GiftProduct::parsePicker( isset( $raw['product_id'] ) ? $raw['product_id'] : '' ) ) );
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
		$count = $this->s( $raw, 'count', '1' );
		$n     = ctype_digit( $count ) ? (int) $count : 0;
		if ( $n < 1 || $n > CodeService::MAX_BATCH ) {
			self::$errors[] = sprintf(
				/* translators: %d: maximum batch size. */
				__( 'The number of codes must be between 1 and %d.', 'dr-wallet' ),
				CodeService::MAX_BATCH
			);
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$v   = CodeService::validateSpec( $in, $now );
		foreach ( array_merge( $errors, $v['errors'] ) as $e ) {
			self::$errors[] = $this->tr( $e );
		}
		if ( ! empty( self::$errors ) ) {
			return;
		}
		set_transient( 'dr_wallet_codetoken_' . $token, 1, DAY_IN_SECONDS );
		try {
			$res = $this->svc->create( get_current_user_id(), $v['spec'], $n );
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
		if ( $n > 1 ) {
			$this->stream_csv( $res['ids'], $res['codes'] );
		}
		self::$created = $res['codes'];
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
			try {
				$this->svc->edit( get_current_user_id(), $id, '' === $until ? null : $until, (int) $maxRaw );
				$this->flash( 'success', __( 'Code updated.', 'dr-wallet' ) );
			} catch ( NotAuthorized $e ) {
				$this->deny();
			} catch ( \Throwable $e ) {
				$this->flash( 'error', __( 'Max uses cannot be below the number of uses already made.', 'dr-wallet' ) );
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
		if ( ! empty( self::$created ) ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Copy the code now. It is shown only this once and cannot be recovered; only a hash is stored.', 'dr-wallet' ) . '</strong></p>';
			foreach ( self::$created as $c ) {
				echo '<p><input type="text" readonly size="48" class="drw-code" value="' . esc_attr( $c ) . '" onfocus="this.select()" /></p>';
			}
			echo '</div>';
		}
		if ( ! FeatureGate::codesAllowed( Features::all() ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Codes are switched OFF (Settings > Features). Customers cannot redeem or apply codes and new codes cannot be created. Existing codes are kept; you can still review and disable them.', 'dr-wallet' ) . '</p></div>';
		}
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification
		$id   = isset( $_GET['code'] ) ? absint( $_GET['code'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<p class="drw-subnav"><a href="' . esc_url( $this->url() ) . '" class="' . esc_attr( 'list' === $view && ! $id ? 'is-active' : '' ) . '">' . esc_html__( 'All codes', 'dr-wallet' ) . '</a><a href="' . esc_url( $this->url( array( 'view' => 'new' ) ) ) . '" class="' . esc_attr( 'new' === $view ? 'is-active' : '' ) . '">' . esc_html__( 'Create codes', 'dr-wallet' ) . '</a></p>';
		if ( $id > 0 ) {
			$this->detail( $id );
		} elseif ( 'new' === $view || ! empty( self::$errors ) ) {
			$this->form();
		} else {
			$this->listing();
		}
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
		echo '<table class="widefat striped drw-table"><thead><tr><th>#</th><th>' . esc_html__( 'Type', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Value', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Status', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Uses', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Expires', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Locked to', 'dr-wallet' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $res['rows'] as $r ) {
			printf(
				'<tr><td>%d</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><a href="%s">%s</a></td></tr>',
				(int) $r['id'],
				esc_html( $this->typeLabel( $r['type'] ) ),
				esc_html( $this->valueLabel( $r ) ),
				esc_html( $this->statusLabel( $r['status'] ) ),
				esc_html( (int) $r['used_count'] . ' / ' . ( (int) $r['max_uses'] > 0 ? (int) $r['max_uses'] : '∞' ) ),
				esc_html( empty( $r['valid_until'] ) ? __( 'Never', 'dr-wallet' ) : $this->local( $r['valid_until'] ) ),
				esc_html( empty( $r['locked_user_id'] ) ? '-' : $this->userLabel( (int) $r['locked_user_id'] ) ),
				esc_url( $this->url( array( 'code' => (int) $r['id'] ) ) ),
				esc_html__( 'Open', 'dr-wallet' )
			);
		}
		echo '</tbody></table>';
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
			__( 'Locked to', 'dr-wallet' )   => empty( $r['locked_user_id'] ) ? '-' : $this->userLabel( (int) $r['locked_user_id'] ),
			__( 'Created', 'dr-wallet' )     => $this->local( $r['created_at'] ) . ' / ' . $this->userLabel( (int) $r['created_by'] ),
			__( 'Notes', 'dr-wallet' )       => (string) $r['notes'],
			__( 'Rules', 'dr-wallet' )       => wp_json_encode( $r['rules'], JSON_UNESCAPED_UNICODE ),
		);
		foreach ( $rows as $k => $v ) {
			printf( '<tr><th>%s</th><td>%s</td></tr>', esc_html( $k ), esc_html( (string) $v ) );
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'The code itself is not stored and cannot be shown again. Type, value and currency cannot be changed.', 'dr-wallet' ) . '</p></div>';

		$enable = 'disabled' === $r['status'];
		echo '<div class="drw-card"><h2>' . esc_html__( 'Edit', 'dr-wallet' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-form">';
		wp_nonce_field( 'dr_wallet_code_edit_' . $id );
		echo '<input type="hidden" name="action" value="dr_wallet_code_edit" /><input type="hidden" name="code_id" value="' . (int) $id . '" />';
		$until = empty( $r['valid_until'] ) ? '' : str_replace( ' ', 'T', $this->local( $r['valid_until'] ) );
		echo '<div class="drw-row"><label>' . esc_html__( 'Expires at (empty = never)', 'dr-wallet' ) . '</label><input type="datetime-local" name="valid_until" value="' . esc_attr( $until ) . '" /></div>';
		echo '<div class="drw-row"><label>' . esc_html__( 'Max uses (0 = unlimited, not below uses made)', 'dr-wallet' ) . '</label><input type="text" name="max_uses" value="' . (int) $r['max_uses'] . '" /></div>';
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
		$row = function ( string $label, callable $field, string $help = '' ) {
			echo '<div class="drw-row"><label>' . esc_html( $label ) . '</label><div>';
			$field();
			if ( '' !== $help ) {
				echo '<p class="description">' . esc_html( $help ) . '</p>';
			}
			echo '</div></div>';
		};
		$text = function ( string $name, string $default = '', string $type = 'text' ) use ( $v ) {
			return function () use ( $name, $default, $v, $type ) {
				printf( '<input type="%s" name="%s" value="%s" />', esc_attr( $type ), esc_attr( $name ), esc_attr( $v( $name, $default ) ) );
			};
		};

		echo '<div class="drw-card"><h2>' . esc_html__( 'Create codes', 'dr-wallet' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( $this->url( array( 'view' => 'new' ) ) ) . '" class="drw-form">';
		wp_nonce_field( 'dr_wallet_code_create' );
		echo '<input type="hidden" name="dr_wallet_code_create" value="1" /><input type="hidden" name="token" value="' . esc_attr( wp_generate_uuid4() ) . '" />';

		$row( __( 'Type', 'dr-wallet' ), function () use ( $sel, $v ) {
			$sel( 'type', array(
				'wallet_credit'  => $this->typeLabel( 'wallet_credit' ),
				'cart_discount'  => $this->typeLabel( 'cart_discount' ),
				'gift_card_game' => $this->typeLabel( 'gift_card_game' ),
			), $v( 'type', 'wallet_credit' ) );
		} );
		$row( __( 'Number of codes (1-500)', 'dr-wallet' ), $text( 'count', '1' ), __( 'More than one: the codes are downloaded once as a CSV file and are not kept anywhere.', 'dr-wallet' ) );
		$row( __( 'Value', 'dr-wallet' ), $text( 'value' ), __( 'Wallet credit: amount. Discount: percent (0-100) or fixed amount. Not used by gift cards.', 'dr-wallet' ) );
		$row( __( 'Currency', 'dr-wallet' ), function () use ( $sel, $v ) {
			$sel( 'currency', array_combine( array_merge( array( '' ), Currency::all() ), array_merge( array( '-' ), Currency::all() ) ), $v( 'currency', 'USD' ) );
		}, __( 'Wallet credit: the wallet batch is created in THIS currency (no conversion). Fixed discount: converted to the cart currency at use. Percent discount: used only for the min/max amount rules; leave "-" to use the cart currency.', 'dr-wallet' ) );
		$row( __( 'Discount kind', 'dr-wallet' ), function () use ( $sel, $v ) {
			$sel( 'discount_kind', array( 'percent' => __( 'Percent', 'dr-wallet' ), 'fixed' => __( 'Fixed amount', 'dr-wallet' ) ), $v( 'discount_kind', 'percent' ) );
		} );
		$row( __( 'Max uses (0 = unlimited)', 'dr-wallet' ), $text( 'max_uses', '1' ) );
		$row( __( 'Valid from (empty = now)', 'dr-wallet' ), $text( 'valid_from', '', 'datetime-local' ) );
		$row( __( 'Expires at (empty = never)', 'dr-wallet' ), $text( 'valid_until', '', 'datetime-local' ) );
		$row( __( 'Lock to customer (id, login or email)', 'dr-wallet' ), $text( 'locked_user' ) );
		$row( __( 'Uses per customer (0 = no limit)', 'dr-wallet' ), $text( 'usage_limit_per_user', '0' ), __( 'Wallet credit with 1: a customer can redeem it once (idempotent).', 'dr-wallet' ) );
		$row( __( 'Notes', 'dr-wallet' ), function () use ( $v ) {
			echo '<textarea name="notes" rows="2">' . esc_textarea( $v( 'notes' ) ) . '</textarea>';
		}, __( 'Visible to admins only. Do not write the code here.', 'dr-wallet' ) );

		echo '<h3>' . esc_html__( 'Wallet credit options', 'dr-wallet' ) . '</h3>';
		$row( __( 'Credit expires after (days, 0 = open)', 'dr-wallet' ), $text( 'batch_expiry_days', '0' ) );

		echo '<h3>' . esc_html__( 'Gift card options', 'dr-wallet' ) . '</h3>';
		$row( __( 'Game product ID', 'dr-wallet' ), $text( 'product_id' ), __( 'The order uses the product\'s own price; the code is a voucher for it.', 'dr-wallet' ) );

		echo '<h3>' . esc_html__( 'Order discount rules', 'dr-wallet' ) . '</h3>';
		$row( __( 'Target', 'dr-wallet' ), function () use ( $sel, $v ) {
			$sel( 'target', array( 'cart' => __( 'Whole cart', 'dr-wallet' ), 'product' => __( 'Matching products only', 'dr-wallet' ) ), $v( 'target', 'cart' ) );
		} );
		$row( __( 'Restrict to', 'dr-wallet' ), function () use ( $sel, $v ) {
			$sel( 'apply_to', array( 'all' => __( 'All products', 'dr-wallet' ), 'categories' => __( 'Categories', 'dr-wallet' ), 'products' => __( 'Products', 'dr-wallet' ), 'groups' => __( 'Product groups', 'dr-wallet' ) ), $v( 'apply_to', 'all' ) );
			echo ' ';
			$sel( 'mode', array( 'include' => __( 'Include', 'dr-wallet' ), 'exclude' => __( 'Exclude', 'dr-wallet' ) ), $v( 'mode', 'include' ) );
		} );
		$row( __( 'IDs (or group names)', 'dr-wallet' ), $text( 'ids' ), __( 'Comma separated category or product IDs; for groups, the group names.', 'dr-wallet' ) );
		$row( __( 'Product groups', 'dr-wallet' ), function () use ( $v ) {
			echo '<textarea name="groups" rows="3" placeholder="vip: 12, 15, 20">' . esc_textarea( $v( 'groups' ) ) . '</textarea>';
		}, __( 'One group per line: name: product IDs.', 'dr-wallet' ) );
		$row( __( 'Minimum eligible subtotal (code currency)', 'dr-wallet' ), $text( 'min_amount', '0' ) );
		$row( __( 'Maximum eligible subtotal (0 = none)', 'dr-wallet' ), $text( 'max_amount', '0' ) );
		$row( __( 'Minimum items (0 = none)', 'dr-wallet' ), $text( 'min_items', '0' ) );
		$row( __( 'Maximum items (0 = none)', 'dr-wallet' ), $text( 'max_items', '0' ) );
		$row( __( 'Order rule', 'dr-wallet' ), function () use ( $sel, $v ) {
			$sel( 'order_rule', array( 'any' => __( 'Any order', 'dr-wallet' ), 'nth_order' => __( 'Only the customer\'s Nth order', 'dr-wallet' ), 'specific_orders' => __( 'Only the listed order numbers', 'dr-wallet' ) ), $v( 'order_rule', 'any' ) );
		} );
		$row( __( 'N (Nth order)', 'dr-wallet' ), $text( 'nth', '0' ) );
		$row( __( 'Order numbers', 'dr-wallet' ), $text( 'ordinals' ), __( 'Comma separated, e.g. 1, 3. Counted from the customer\'s completed orders (the order being placed is completed + 1).', 'dr-wallet' ) );

		echo '<p><button class="button button-primary">' . esc_html__( 'Create', 'dr-wallet' ) . '</button></p></form></div>';
	}
}
