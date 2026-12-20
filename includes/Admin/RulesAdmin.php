<?php
/**
 * WooCommerce > Dr Wallet > Rules. Every handler: capability `manage_woocommerce` FIRST, then nonce, then input.
 * Nothing is saved when any field fails validation. Every create / update / delete / enable / priority / type switch
 * writes an audit row in the same ledger transaction (RuleService).
 *
 * NOT unit-tested (needs WordPress); the rules live in RuleConfig / RuleForm / RuleService / Engine.
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\Features;
use DrWallet\InvalidOperation;
use DrWallet\Ledger;
use DrWallet\Money;
use DrWallet\NotAuthorized;
use DrWallet\Rules\CartSnapshot;
use DrWallet\Rules\Conditions;
use DrWallet\Rules\Context;
use DrWallet\Rules\CustomerData;
use DrWallet\Rules\Engine;
use DrWallet\Rules\Rule;
use DrWallet\Rules\RuleConfig;
use DrWallet\Rules\RuleForm;
use DrWallet\Rules\RuleService;
use DrWallet\Rules\RuleTypes;
use DrWallet\Rules\Windows;

class RulesAdmin {

	const CAP = 'manage_woocommerce';

	/** @var RuleService */
	private $svc;
	/** @var Ledger */
	private $ledger;

	public function __construct( RuleService $svc, Ledger $ledger ) {
		$this->svc    = $svc;
		$this->ledger = $ledger;
	}

	public function register(): void {
		foreach ( array( 'save', 'toggle', 'delete', 'priorities', 'types', 'test' ) as $a ) {
			add_action( 'admin_post_dr_wallet_rule_' . $a, array( $this, 'handle_' . $a ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* helpers                                                            */
	/* ------------------------------------------------------------------ */

	private function deny(): void {
		wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
	}

	/** Capability first, always. */
	private function requireCap(): void {
		if ( ! current_user_can( self::CAP ) ) {
			$this->deny();
		}
	}

	private function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => 'dr-wallet', 'tab' => 'rules' ), $args ), admin_url( 'admin.php' ) );
	}

	private function go( array $args = array() ): void {
		wp_safe_redirect( $this->url( $args ) );
		exit;
	}

	private function flash( string $type, string $msg ): void {
		$key    = 'dr_wallet_flash_' . get_current_user_id();
		$list   = get_transient( $key );
		$list   = is_array( $list ) ? $list : array();
		$list[] = array( $type, $msg );
		set_transient( $key, $list, 120 );
	}

	private function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', wp_timezone() );
	}

	/** @return string[] Allow-lists for validation: only things that exist in this store. */
	private function env(): array {
		$gateways = array();
		if ( function_exists( 'WC' ) && WC()->payment_gateways() ) {
			$gateways = array_map( 'strval', array_keys( WC()->payment_gateways()->payment_gateways() ) );
		}
		$methods = array();
		if ( function_exists( 'WC' ) && WC()->shipping() ) {
			$methods = array_map( 'strval', array_keys( WC()->shipping()->get_shipping_methods() ) );
		}
		return array(
			'countries' => array_map( 'strval', array_keys( WC()->countries->get_countries() ) ),
			'gateways'  => $gateways,
			'methods'   => $methods,
			'roles'     => array_map( 'strval', array_keys( wp_roles()->roles ) ),
		);
	}

	private function typeLabel( string $t ): string {
		$map = array(
			'discount'      => __( 'Percent / fixed discount', 'dr-wallet' ),
			'qty_tiers'     => __( 'Quantity tiers', 'dr-wallet' ),
			'cart_tiers'    => __( 'Cart tiers', 'dr-wallet' ),
			'bogo'          => __( 'Buy X get Y (BOGO)', 'dr-wallet' ),
			'bundle'        => __( 'Bundle at a fixed price', 'dr-wallet' ),
			'free_shipping' => __( 'Free shipping', 'dr-wallet' ),
		);
		return isset( $map[ $t ] ) ? $map[ $t ] : $t;
	}

	private function reasonLabel( string $r, string $detail = '' ): string {
		$map = array(
			'disabled'                  => __( 'The rule is disabled.', 'dr-wallet' ),
			'invalid_config'            => __( 'The stored settings are not valid; edit and save the rule.', 'dr-wallet' ),
			'type_disabled'             => __( 'This rule type is switched off.', 'dr-wallet' ),
			'outside_window'            => __( 'Outside its date / day / time window.', 'dr-wallet' ),
			'code_applied'              => __( 'A discount code is applied and the rule does not combine with codes.', 'dr-wallet' ),
			'condition_audience'        => __( 'Condition: logged-in / guest audience not met.', 'dr-wallet' ),
			'condition_role'            => __( 'Condition: user role not met.', 'dr-wallet' ),
			'condition_customer'        => __( 'Condition: not one of the chosen customers.', 'dr-wallet' ),
			'condition_first_order'     => __( 'Condition: not a first order (or history unknown).', 'dr-wallet' ),
			'condition_lifetime_spend'  => __( 'Condition: lifetime spend below the minimum.', 'dr-wallet' ),
			'condition_payment_unknown' => __( 'Condition: no payment method chosen yet.', 'dr-wallet' ),
			'condition_payment_method'  => __( 'Condition: payment method does not match.', 'dr-wallet' ),
			'condition_wallet_payment'  => __( 'Condition: not paying with the wallet gateway.', 'dr-wallet' ),
			'condition_shipping_country' => __( 'Condition: shipping country does not match.', 'dr-wallet' ),
			'condition_shipping_city'   => __( 'Condition: shipping city does not match.', 'dr-wallet' ),
			'condition_wallet_balance'  => __( 'Condition: wallet balance below the minimum.', 'dr-wallet' ),
			'not_stackable'             => __( 'A non-stackable rule already applied.', 'dr-wallet' ),
			'no_match'                  => __( 'No cart line matches.', 'dr-wallet' ),
			'below_min_tier'            => __( 'The cart has not reached the first tier.', 'dr-wallet' ),
			'bogo_not_met'              => __( 'Not enough items for a buy-X-get-Y.', 'dr-wallet' ),
			'bundle_incomplete'         => __( 'The cart does not hold a complete bundle.', 'dr-wallet' ),
			'bundle_not_cheaper'        => __( 'The bundle price is not lower than the items.', 'dr-wallet' ),
			'below_min_subtotal'        => __( 'Cart subtotal below the minimum.', 'dr-wallet' ),
			'zero_discount'             => __( 'The discount comes to nothing.', 'dr-wallet' ),
			'error'                     => __( 'Calculation error.', 'dr-wallet' ),
		);
		$out = isset( $map[ $r ] ) ? $map[ $r ] : $r;
		if ( '' !== $detail ) {
			$d   = array(
				Windows::SCHEDULED => __( 'scheduled', 'dr-wallet' ),
				Windows::EXPIRED   => __( 'expired', 'dr-wallet' ),
				Windows::INACTIVE  => __( 'outside the allowed days or hours', 'dr-wallet' ),
			);
			$out .= ' (' . ( isset( $d[ $detail ] ) ? $d[ $detail ] : $detail ) . ')';
		}
		return $out;
	}

	/** Translate validator messages (English literals). */
	private function tr( string $msg ): string {
		$map = array(
			'Enter a rule name (up to 120 characters).'      => __( 'Enter a rule name (up to 120 characters).', 'dr-wallet' ),
			'Choose a rule type.'                            => __( 'Choose a rule type.', 'dr-wallet' ),
			'Priority must be a whole number from 0 to 9999.' => __( 'Priority must be a whole number from 0 to 9999.', 'dr-wallet' ),
			'The end must not be before the start.'          => __( 'The end must not be before the start.', 'dr-wallet' ),
			'Choose valid days of the week.'                 => __( 'Choose valid days of the week.', 'dr-wallet' ),
			'Enter both times, or none.'                     => __( 'Enter both times, or none.', 'dr-wallet' ),
			'Times must be valid HH:MM values.'              => __( 'Times must be valid HH:MM values.', 'dr-wallet' ),
			'The start and end time must differ.'            => __( 'The start and end time must differ.', 'dr-wallet' ),
			'Enter valid dates.'                             => __( 'Enter valid dates.', 'dr-wallet' ),
			'Choose what the tiers are based on.'            => __( 'Choose what the tiers are based on.', 'dr-wallet' ),
			'Choose free or percent for the reward.'         => __( 'Choose free or percent for the reward.', 'dr-wallet' ),
			'Choose how the bundle is made.'                 => __( 'Choose how the bundle is made.', 'dr-wallet' ),
			'Unknown shipping method.'                       => __( 'Unknown shipping method.', 'dr-wallet' ),
			'Choose who the rule is for.'                    => __( 'Choose who the rule is for.', 'dr-wallet' ),
			'Unknown role.'                                  => __( 'Unknown role.', 'dr-wallet' ),
			'Unknown payment method.'                        => __( 'Unknown payment method.', 'dr-wallet' ),
			'Unknown country code.'                          => __( 'Unknown country code.', 'dr-wallet' ),
			'Choose a valid currency for the wallet condition.' => __( 'Choose a valid currency for the wallet condition.', 'dr-wallet' ),
			'Each tier needs a minimum and a value.'         => __( 'Each tier needs a minimum and a value.', 'dr-wallet' ),
			'Tier minimums must be whole numbers of 1 or more.' => __( 'Tier minimums must be whole numbers of 1 or more.', 'dr-wallet' ),
			'Tier minimums must be amounts greater than 0.'  => __( 'Tier minimums must be amounts greater than 0.', 'dr-wallet' ),
			'Tier minimums must be strictly increasing.'     => __( 'Tier minimums must be strictly increasing.', 'dr-wallet' ),
			'Add at least one tier.'                         => __( 'Add at least one tier.', 'dr-wallet' ),
			'Each bundle product needs a product ID and a quantity of 1 or more.' => __( 'Each bundle product needs a product and a quantity of 1 or more.', 'dr-wallet' ),
			'Add at least one bundle product.'               => __( 'Add at least one bundle product.', 'dr-wallet' ),
			'Choose the discount kind.'                      => __( 'Choose the discount kind.', 'dr-wallet' ),
			'A percentage must be between 0 and 100.'        => __( 'A percentage must be between 0 and 100.', 'dr-wallet' ),
			'Enter a valid amount (0 or more, up to 8 decimals).' => __( 'Enter a valid amount (0 or more, up to 8 decimals).', 'dr-wallet' ),
			'Enter an amount greater than 0 (up to 8 decimals).' => __( 'Enter an amount greater than 0 (up to 8 decimals).', 'dr-wallet' ),
			'Enter a whole number of 1 or more.'             => __( 'Enter a whole number of 1 or more.', 'dr-wallet' ),
			'Enter a whole number, 0 or more.'               => __( 'Enter a whole number, 0 or more.', 'dr-wallet' ),
			'Choose what the rule applies to.'               => __( 'Choose what the rule applies to.', 'dr-wallet' ),
			'Choose product groups and define them.'         => __( 'Choose product groups and define them.', 'dr-wallet' ),
			'List at least one valid ID for the chosen target.' => __( 'Choose at least one category, product or group.', 'dr-wallet' ),
			'IDs must be positive whole numbers separated by commas.' => __( 'IDs must be positive whole numbers separated by commas.', 'dr-wallet' ),
			'Give each product group a name.'                => __( 'Give each product group a name.', 'dr-wallet' ),
			'Each product group needs a different name.'     => __( 'Each product group needs a different name.', 'dr-wallet' ),
			'Each sample line must be "product id, quantity, price".' => __( 'Each sample line needs a product, a quantity and a unit price.', 'dr-wallet' ),
			'Enter at least one sample line.'                => __( 'Enter at least one sample line.', 'dr-wallet' ),
			'At most 50 sample lines.'                       => __( 'At most 50 sample lines.', 'dr-wallet' ),
			'Choose an existing customer.'                   => __( 'Choose an existing customer.', 'dr-wallet' ),
		);
		return isset( $map[ $msg ] ) ? $map[ $msg ] : $msg;
	}

	/** @return array POST with text fields sanitised; text boxes keep their line breaks. */
	private function postData(): array {
		$raw = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification -- callers verify the nonce first.
		$raw = is_array( $raw ) ? $raw : array();
		foreach ( array( 'tiers', 'products', 'sel_groups', 'buy_groups', 'get_groups', 'set_groups', 'c_cities', 'test_lines' ) as $k ) {
			if ( isset( $_POST[ $k ] ) && is_string( $_POST[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				$raw[ $k ] = sanitize_textarea_field( wp_unslash( $_POST[ $k ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			}
		}
		return $raw;
	}

	/* ------------------------------------------------------------------ */
	/* handlers                                                           */
	/* ------------------------------------------------------------------ */

	public function handle_save(): void {
		$this->requireCap();
		check_admin_referer( 'dr_wallet_rule_save' );
		$raw = $this->postData();
		$id  = isset( $raw['rule_id'] ) ? absint( $raw['rule_id'] ) : 0;
		if ( $id > 0 ) {
			$row = $this->svc->store()->get( $id );
			if ( null === $row ) {
				$this->flash( 'error', __( 'Rule not found.', 'dr-wallet' ) );
				$this->go();
			}
			$raw['type'] = $row['type']; // The type never changes.
		}
		$form   = RuleForm::fromPost( $raw );
		$res    = RuleConfig::validate( $form['input'], $this->env() );
		$errors = array_values( array_unique( array_merge( $form['errors'], $res['errors'] ) ) );
		if ( ! empty( $errors ) ) {
			set_transient( 'dr_wallet_ruleform_' . get_current_user_id(), array( 'input' => $raw, 'errors' => $errors ), 300 );
			$this->flash( 'error', __( 'The rule was NOT saved. Please fix the problems listed in the form.', 'dr-wallet' ) );
			$this->go( $id > 0 ? array( 'view' => 'edit', 'id' => $id ) : array( 'view' => 'new', 'type' => isset( $raw['type'] ) ? sanitize_key( (string) $raw['type'] ) : '' ) );
		}
		try {
			if ( $id > 0 ) {
				$this->svc->update( get_current_user_id(), $id, $res['spec'] );
			} else {
				$id = $this->svc->create( get_current_user_id(), $res['spec'] );
			}
			$this->flash( 'success', __( 'Rule saved.', 'dr-wallet' ) );
		} catch ( NotAuthorized $e ) {
			$this->deny();
		} catch ( \Throwable $e ) {
			if ( ! ( $e instanceof InvalidOperation ) ) {
				error_log( 'Dr Wallet: saving a rule failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
			$this->flash( 'error', __( 'The rule could not be saved.', 'dr-wallet' ) );
		}
		$this->go();
	}

	public function handle_toggle(): void {
		$this->requireCap();
		$id = isset( $_POST['rule_id'] ) ? absint( $_POST['rule_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce action embeds the rule id; verified next.
		check_admin_referer( 'dr_wallet_rule_toggle_' . $id );
		$enable = isset( $_POST['enable'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['enable'] ) );
		try {
			$this->svc->setEnabled( get_current_user_id(), $id, $enable );
			$this->flash( 'success', $enable ? __( 'Rule enabled.', 'dr-wallet' ) : __( 'Rule disabled.', 'dr-wallet' ) );
		} catch ( NotAuthorized $e ) {
			$this->deny();
		} catch ( \Throwable $e ) {
			$this->flash( 'error', __( 'Could not change the rule.', 'dr-wallet' ) );
		}
		$this->go();
	}

	public function handle_delete(): void {
		$this->requireCap();
		$id = isset( $_POST['rule_id'] ) ? absint( $_POST['rule_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce action embeds the rule id; verified next.
		check_admin_referer( 'dr_wallet_rule_delete_' . $id );
		if ( empty( $_POST['confirm'] ) || '1' !== sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) ) {
			$this->flash( 'error', __( 'Tick the confirmation box to delete a rule.', 'dr-wallet' ) );
			$this->go();
		}
		try {
			$this->svc->delete( get_current_user_id(), $id );
			$this->flash( 'success', __( 'Rule deleted.', 'dr-wallet' ) );
		} catch ( NotAuthorized $e ) {
			$this->deny();
		} catch ( \Throwable $e ) {
			$this->flash( 'error', __( 'Could not delete the rule.', 'dr-wallet' ) );
		}
		$this->go();
	}

	public function handle_priorities(): void {
		$this->requireCap();
		check_admin_referer( 'dr_wallet_rule_priorities' );
		$in = isset( $_POST['priority'] ) && is_array( $_POST['priority'] ) ? map_deep( wp_unslash( $_POST['priority'] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
		$new = array();
		foreach ( $in as $id => $p ) {
			if ( ! is_scalar( $p ) || ! preg_match( '/^\d{1,4}$/', (string) $p ) || (int) $id <= 0 ) {
				$this->flash( 'error', $this->tr( 'Priority must be a whole number from 0 to 9999.' ) );
				$this->go();
			}
			$new[ (int) $id ] = (int) $p;
		}
		try {
			$changed = 0;
			foreach ( $new as $id => $p ) {
				$row = $this->svc->store()->get( $id );
				if ( null !== $row && (int) $row['priority'] !== $p ) {
					$this->svc->setPriority( get_current_user_id(), $id, $p );
					++$changed;
				}
			}
			$this->flash( 'success', $changed > 0 ? __( 'Priorities saved.', 'dr-wallet' ) : __( 'Nothing changed.', 'dr-wallet' ) );
		} catch ( NotAuthorized $e ) {
			$this->deny();
		} catch ( \Throwable $e ) {
			$this->flash( 'error', __( 'Could not save the priorities.', 'dr-wallet' ) );
		}
		$this->go();
	}

	public function handle_types(): void {
		$this->requireCap();
		check_admin_referer( 'dr_wallet_rule_types' );
		$sent = isset( $_POST['types'] ) && is_array( $_POST['types'] ) ? map_deep( wp_unslash( $_POST['types'] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
		$map  = array();
		foreach ( RuleConfig::TYPES as $t ) {
			$map[ $t ] = isset( $sent[ $t ] ) && '1' === (string) $sent[ $t ]; // An absent checkbox means off.
		}
		try {
			$this->svc->recordTypes( get_current_user_id(), $map );
			update_option( RuleTypes::OPTION, $map );
			$this->flash( 'success', __( 'Rule types saved.', 'dr-wallet' ) );
		} catch ( NotAuthorized $e ) {
			$this->deny();
		} catch ( \Throwable $e ) {
			$this->flash( 'error', __( 'Could not save the rule types.', 'dr-wallet' ) );
		}
		$this->go();
	}

	/** "Test a cart": read-only. Runs the same pure Engine over ALL stored rules and stores the result for display. */
	public function handle_test(): void {
		$this->requireCap();
		check_admin_referer( 'dr_wallet_rule_test' );
		$raw   = $this->postData();
		$lines = isset( $raw['test_pid'] ) && is_array( $raw['test_pid'] ) ? RuleForm::testRows( $raw ) : RuleForm::testLines( isset( $raw['test_lines'] ) ? (string) $raw['test_lines'] : '' );
		$errs  = $lines['errors'];
		$uid   = isset( $raw['test_user'] ) && ctype_digit( (string) $raw['test_user'] ) ? (int) $raw['test_user'] : 0;
		if ( $uid > 0 && ! get_userdata( $uid ) ) {
			$errs[] = 'Choose an existing customer.';
		}
		$now = $this->now();
		if ( ! empty( $raw['test_now'] ) ) {
			$d = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', (string) $raw['test_now'], wp_timezone() );
			if ( false === $d ) {
				$errs[] = 'Enter valid dates.';
			} else {
				$now = $d;
			}
		}
		$codeAmount = Money::zero();
		if ( ! empty( $raw['test_code'] ) ) {
			try {
				$codeAmount = Money::fromDecimalString( (string) $raw['test_code'] );
			} catch ( \InvalidArgumentException $e ) {
				$errs[] = 'Enter a valid amount (0 or more, up to 8 decimals).';
			}
		}
		if ( ! empty( $errs ) ) {
			set_transient( 'dr_wallet_ruletest_' . get_current_user_id(), array( 'input' => $raw, 'errors' => array_values( array_unique( $errs ) ) ), 600 );
			$this->go( array( 'view' => 'test' ) );
		}
		$currency = strtoupper( (string) get_woocommerce_currency() );
		$rows     = array();
		foreach ( $lines['lines'] as $i => $l ) {
			$pid  = (int) $l['product_id'];
			$prod = wc_get_product( $pid );
			$base = $prod && $prod->get_parent_id() ? (int) $prod->get_parent_id() : $pid;
			$cats = array();
			foreach ( wc_get_product_term_ids( $base, 'product_cat' ) as $tid ) {
				$cats[] = (int) $tid;
				foreach ( get_ancestors( (int) $tid, 'product_cat', 'taxonomy' ) as $a ) {
					$cats[] = (int) $a;
				}
			}
			$rows[] = array(
				'key'          => (string) ( $i + 1 ),
				'product_id'   => $base,
				'variation_id' => $prod && $prod->get_parent_id() ? $pid : 0,
				'category_ids' => $cats,
				'qty'          => $l['qty'],
				'unit_price'   => $l['price'],
				'line_total'   => Money::fromDecimalString( $l['price'] )->multiplyRounded( Money::fromDecimalString( (string) $l['qty'] ) )->toDecimalString( 2 ),
			);
		}
		$rules = array();
		foreach ( $this->svc->store()->all() as $r ) {
			$rules[] = new Rule( $r );
		}
		$ctx      = new Context(
			$rules,
			$now,
			array(
				'payment_method'   => isset( $raw['test_payment'] ) ? $raw['test_payment'] : '',
				'shipping_country' => isset( $raw['test_country'] ) ? $raw['test_country'] : '',
				'shipping_city'    => isset( $raw['test_city'] ) ? $raw['test_city'] : '',
				'code_applied'     => ! empty( $raw['test_code'] ),
				'code_discount'    => $codeAmount,
				'enabled_types'    => RuleTypes::enabledMap(),
			)
		);
		$customer = CustomerData::load( $this->ledger, $uid, Conditions::needs( $rules ), $currency );
		$result   = Engine::evaluate( new CartSnapshot( $rows ), $customer, $ctx );
		set_transient(
			'dr_wallet_ruletest_' . get_current_user_id(),
			array(
				'input'    => $raw,
				'result'   => $result->toArray(),
				'currency' => $currency,
				'subtotal' => ( new CartSnapshot( $rows ) )->subtotal()->toDecimalString( 2 ),
				'now'      => $now->format( 'Y-m-d H:i' ),
				'lines'    => $rows,
			),
			600
		);
		$this->go( array( 'view' => 'test' ) );
	}

	/* ------------------------------------------------------------------ */
	/* screens                                                            */
	/* ------------------------------------------------------------------ */

	public function render(): void {
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'new' === $view || 'edit' === $view ) {
			$this->screen_form( $view );
		} elseif ( 'test' === $view ) {
			$this->screen_test();
		} else {
			$this->screen_list();
		}
	}

	private function windowSummary( array $r ): string {
		$parts = array();
		if ( ! empty( $r['starts_at'] ) || ! empty( $r['ends_at'] ) ) {
			$parts[] = trim( ( empty( $r['starts_at'] ) ? '' : substr( $r['starts_at'], 0, 16 ) ) . ' → ' . ( empty( $r['ends_at'] ) ? '' : substr( $r['ends_at'], 0, 16 ) ) );
		}
		$days = ! empty( $r['days_of_week'] ) ? Windows::parseDays( $r['days_of_week'] ) : null;
		if ( ! empty( $days ) ) {
			$names = array( __( 'Sun', 'dr-wallet' ), __( 'Mon', 'dr-wallet' ), __( 'Tue', 'dr-wallet' ), __( 'Wed', 'dr-wallet' ), __( 'Thu', 'dr-wallet' ), __( 'Fri', 'dr-wallet' ), __( 'Sat', 'dr-wallet' ) );
			$parts[] = implode( ', ', array_map( static function ( $d ) use ( $names ) {
				return $names[ $d ];
			}, $days ) );
		}
		if ( ! empty( $r['time_from'] ) && ! empty( $r['time_to'] ) ) {
			$parts[] = $r['time_from'] . '–' . $r['time_to'];
		}
		return empty( $parts ) ? __( 'Always', 'dr-wallet' ) : implode( ' | ', $parts );
	}

	private function statusLabel( array $r, \DateTimeImmutable $now ): string {
		if ( empty( $r['enabled'] ) ) {
			return __( 'Disabled', 'dr-wallet' );
		}
		$map = array(
			Windows::ACTIVE    => __( 'Active now', 'dr-wallet' ),
			Windows::SCHEDULED => __( 'Scheduled', 'dr-wallet' ),
			Windows::EXPIRED   => __( 'Expired', 'dr-wallet' ),
			Windows::INACTIVE  => __( 'Outside hours', 'dr-wallet' ),
		);
		return $map[ Windows::status( $r, $now ) ];
	}

	private function screen_list(): void {
		$rows = $this->svc->store()->all();
		$now  = $this->now();
		echo '<div class="drw-card"><h2>' . esc_html__( 'Discount rules', 'dr-wallet' ) . '</h2>';
		if ( ! Features::enabled( 'discount_rules' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Discount rules are switched OFF (Settings > Features). Nothing below is applied to carts.', 'dr-wallet' ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Add a rule:', 'dr-wallet' ) . ' ';
		foreach ( RuleConfig::TYPES as $t ) {
			printf( '<a class="button" href="%s">%s</a> ', esc_url( $this->url( array( 'view' => 'new', 'type' => $t ) ) ), esc_html( $this->typeLabel( $t ) ) );
		}
		printf( '<a class="button button-secondary" href="%s">%s</a></p>', esc_url( $this->url( array( 'view' => 'test' ) ) ), esc_html__( 'Test a cart', 'dr-wallet' ) );

		echo '<form id="drw-prio" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dr_wallet_rule_priorities' );
		echo '<input type="hidden" name="action" value="dr_wallet_rule_priorities" /></form>';
		echo '<table class="widefat striped drw-table"><thead><tr><th>' . esc_html__( 'Name', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Type', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Enabled', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Priority', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Window', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Status', 'dr-wallet' ) . '</th><th></th></tr></thead><tbody>';
		if ( empty( $rows ) ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No rules yet.', 'dr-wallet' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			$id = (int) $r['id'];
			echo '<tr><td><a href="' . esc_url( $this->url( array( 'view' => 'edit', 'id' => $id ) ) ) . '">' . esc_html( $r['name'] ) . '</a></td>';
			echo '<td>' . esc_html( $this->typeLabel( $r['type'] ) ) . '</td>';
			echo '<td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'dr_wallet_rule_toggle_' . $id );
			echo '<input type="hidden" name="action" value="dr_wallet_rule_toggle" /><input type="hidden" name="rule_id" value="' . (int) $id . '" /><input type="hidden" name="enable" value="' . ( empty( $r['enabled'] ) ? '1' : '0' ) . '" />';
			echo '<button class="button button-small">' . esc_html( empty( $r['enabled'] ) ? __( 'Enable', 'dr-wallet' ) : __( 'Disable', 'dr-wallet' ) ) . '</button></form></td>';
			echo '<td><input type="number" min="0" max="9999" step="1" form="drw-prio" name="priority[' . (int) $id . ']" value="' . (int) $r['priority'] . '" style="width:5em" /></td>';
			echo '<td>' . esc_html( $this->windowSummary( $r ) ) . '</td>';
			echo '<td>' . esc_html( $this->statusLabel( $r, $now ) ) . '</td>';
			echo '<td><form method="post" class="drw-inline" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'dr_wallet_rule_delete_' . $id );
			echo '<input type="hidden" name="action" value="dr_wallet_rule_delete" /><input type="hidden" name="rule_id" value="' . (int) $id . '" />';
			echo '<label><input type="checkbox" name="confirm" value="1" /> ' . esc_html__( 'Confirm', 'dr-wallet' ) . '</label> <button class="button button-small button-link-delete">' . esc_html__( 'Delete', 'dr-wallet' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table>';
		if ( ! empty( $rows ) ) {
			echo '<p><button class="button" form="drw-prio">' . esc_html__( 'Save priorities', 'dr-wallet' ) . '</button> <span class="description">' . esc_html__( 'Lower number runs first: the first non-stackable rule that applies (free shipping included) blocks later non-stackable ones, and each later rule only discounts what is left of a line.', 'dr-wallet' ) . ' ' . esc_html__( 'Times are in the site time zone.', 'dr-wallet' ) . '</span></p>';
		}
		echo '</div>';

		echo '<div class="drw-card"><h2>' . esc_html__( 'Rule types', 'dr-wallet' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dr_wallet_rule_types' );
		echo '<input type="hidden" name="action" value="dr_wallet_rule_types" />';
		$on = RuleTypes::enabledMap();
		foreach ( RuleConfig::TYPES as $t ) {
			printf( '<p><label><input type="checkbox" name="types[%s]" value="1"%s /> %s</label></p>', esc_attr( $t ), checked( ! empty( $on[ $t ] ), true, false ), esc_html( $this->typeLabel( $t ) ) );
		}
		echo '<p><button class="button">' . esc_html__( 'Save rule types', 'dr-wallet' ) . '</button></p></form></div>';
	}

	/* ---- form ---- */

	/** @param array<string,mixed> $v Flat values. */
	private function field( string $label, string $html, string $help = '' ): void {
		echo '<div class="drw-row"><label>' . esc_html( $label ) . '</label><div>' . $html . ( '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- inputs are escaped where built.
	}

	private function text( array $v, string $name, string $type = 'text', string $attrs = '' ): string {
		return '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( isset( $v[ $name ] ) ? (string) $v[ $name ] : '' ) . '" ' . $attrs . ' />';
	}

	private function area( array $v, string $name, int $rows = 3 ): string {
		return '<textarea name="' . esc_attr( $name ) . '" rows="' . (int) $rows . '">' . esc_textarea( isset( $v[ $name ] ) ? (string) $v[ $name ] : '' ) . '</textarea>';
	}

	private function check( array $v, string $name, string $label ): string {
		return '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( ! empty( $v[ $name ] ), true, false ) . ' /> ' . esc_html( $label ) . '</label>';
	}

	/** @param array<string,string> $options value => label */
	private function select( array $v, string $name, array $options ): string {
		$cur = isset( $v[ $name ] ) ? (string) $v[ $name ] : '';
		$out = '<select name="' . esc_attr( $name ) . '">';
		foreach ( $options as $k => $label ) {
			$out .= '<option value="' . esc_attr( (string) $k ) . '"' . selected( $cur, (string) $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $out . '</select>';
	}

	/** @param array<string,string> $options value => label */
	private function multi( array $v, string $name, array $options ): string {
		$cur = isset( $v[ $name ] ) && is_array( $v[ $name ] ) ? array_map( 'strval', $v[ $name ] ) : array();
		$out = '<select multiple="multiple" size="6" class="drw-multi" name="' . esc_attr( $name ) . '[]">';
		foreach ( $options as $k => $label ) {
			$out .= '<option value="' . esc_attr( (string) $k ) . '"' . selected( in_array( (string) $k, $cur, true ), true, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $out . '</select>';
	}

	private function selector( array $v, string $p, bool $allowAll ): void {
		$targets = array();
		if ( $allowAll ) {
			$targets['all'] = array( __( 'Whole cart (all products)', 'dr-wallet' ), '' );
		}
		$targets += array(
			'category' => array( __( 'A category (or categories)', 'dr-wallet' ), 'category' ),
			'product'  => array( __( 'Products and variations', 'dr-wallet' ), 'product' ),
			'group'    => array( __( 'A named group of products', 'dr-wallet' ), 'group' ),
		);
		$target = isset( $v[ $p . '_target' ] ) && is_scalar( $v[ $p . '_target' ] ) ? (string) $v[ $p . '_target' ] : '';
		if ( ! isset( $targets[ $target ] ) ) {
			$target = (string) key( $targets );
		}
		echo ProductPicker::render( $p, $target, PickerInput::state( $v, $p ), array( 'targets' => $targets, 'groups' => true ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
	}

	/**
	 * Repeated rows of single product pickers with number fields (bundle products, sample cart).
	 *
	 * @param array<string,array{0:string,1:string}> $nums Field name => [placeholder, default].
	 */
	private function productRows( array $v, string $pidName, array $nums, string $addLabel, int $max ): string {
		$pids   = isset( $v[ $pidName ] ) && is_array( $v[ $pidName ] ) ? array_values( $v[ $pidName ] ) : array();
		$items  = array();
		$filled = array();
		for ( $i = 0; $i < $max; $i++ ) {
			$pid  = isset( $pids[ $i ] ) ? absint( $pids[ $i ] ) : 0;
			$html = '<div class="drw-prow">' . ProductPicker::productsSelect( $pidName . '[' . $i . ']', $pid > 0 ? array( $pid ) : array(), false );
			$any  = $pid > 0;
			foreach ( $nums as $name => $def ) {
				$vals = isset( $v[ $name ] ) && is_array( $v[ $name ] ) ? array_values( $v[ $name ] ) : array();
				$val  = isset( $vals[ $i ] ) && is_scalar( $vals[ $i ] ) ? (string) $vals[ $i ] : $def[1];
				$any  = $any || ( '' !== $val && $val !== $def[1] );
				$html .= '<input type="text" inputmode="decimal" name="' . esc_attr( $name . '[' . $i . ']' ) . '" value="' . esc_attr( $val ) . '" placeholder="' . esc_attr( $def[0] ) . '" aria-label="' . esc_attr( $def[0] ) . '" />';
			}
			$items[ $i ]  = $html . '</div>';
			$filled[ $i ] = $any;
		}
		return ProductPicker::repeat( $items, $filled, $addLabel, 'drw-prows' );
	}

	private function screen_form( string $view ): void {
		$id   = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$type = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$v    = array();
		if ( 'edit' === $view ) {
			$row = $id > 0 ? $this->svc->store()->get( $id ) : null;
			if ( null === $row ) {
				echo '<div class="drw-card"><p>' . esc_html__( 'Rule not found.', 'dr-wallet' ) . '</p></div>';
				return;
			}
			$type = $row['type'];
			$v    = RuleForm::toFlat( $row );
		} else {
			if ( ! in_array( $type, RuleConfig::TYPES, true ) ) {
				echo '<div class="drw-card"><p>' . esc_html__( 'Choose a rule type.', 'dr-wallet' ) . '</p></div>';
				return;
			}
			$v = array( 'type' => $type, 'enabled' => '1', 'priority' => '10', 'c_audience' => 'any', 'kind' => 'percent', 'sel_target' => 'all', 'buy_target' => 'all', 'get_target' => 'all', 'set_target' => 'all', 'basis' => 'subtotal', 'reward' => 'free', 'mode' => 'set', 'buy_qty' => '1', 'get_qty' => '1', 'count' => '2', 'max_applications' => '0' );
			if ( 'free_shipping' === $type || 'qty_tiers' === $type ) {
				$v['stackable'] = '1';
			}
			if ( 'qty_tiers' === $type ) {
				$v['sel_target'] = 'category';
			}
		}
		$flash = get_transient( 'dr_wallet_ruleform_' . get_current_user_id() );
		delete_transient( 'dr_wallet_ruleform_' . get_current_user_id() );
		$errors = array();
		if ( is_array( $flash ) && isset( $flash['input'] ) && is_array( $flash['input'] ) ) {
			$v      = $flash['input'] + array( 'type' => $type );
			$errors = isset( $flash['errors'] ) && is_array( $flash['errors'] ) ? $flash['errors'] : array();
		}

		echo '<div class="drw-card"><h2>' . esc_html( 'edit' === $view ? __( 'Edit rule', 'dr-wallet' ) : __( 'New rule', 'dr-wallet' ) ) . ' - ' . esc_html( $this->typeLabel( $type ) ) . '</h2>';
		foreach ( $errors as $m ) {
			echo '<span class="drw-err">' . esc_html( $this->tr( (string) $m ) ) . '</span>';
		}
		echo '<form method="post" class="drw-form" novalidate action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dr_wallet_rule_save' );
		echo '<input type="hidden" name="action" value="dr_wallet_rule_save" /><input type="hidden" name="rule_id" value="' . (int) $id . '" /><input type="hidden" name="type" value="' . esc_attr( $type ) . '" />';

		$this->field( __( 'Name', 'dr-wallet' ), $this->text( $v, 'name', 'text', 'maxlength="120"' ), __( 'Shown on the cart line "Discount: name" and in the order record.', 'dr-wallet' ) );
		$this->field( __( 'Enabled', 'dr-wallet' ), $this->check( $v, 'enabled', __( 'Active', 'dr-wallet' ) ) );
		$this->field( __( 'Priority', 'dr-wallet' ), $this->text( $v, 'priority', 'number', 'min="0" max="9999" step="1"' ), __( 'Lower number runs first: the first non-stackable rule that applies (free shipping included) blocks later non-stackable ones, and each later rule only discounts what is left of a line.', 'dr-wallet' ) );
		$this->field( __( 'Stacking', 'dr-wallet' ), $this->check( $v, 'stackable', __( 'Stackable: can combine with other rules', 'dr-wallet' ) ), __( 'Once a non-stackable rule applied, later non-stackable rules are skipped.', 'dr-wallet' ) );
		$this->field( __( 'Discount codes', 'dr-wallet' ), $this->check( $v, 'combine_with_codes', __( 'Combine with a discount code', 'dr-wallet' ) ), __( 'Off: the rule is skipped while a discount code is applied.', 'dr-wallet' ) );

		echo '<h3>' . esc_html__( 'Settings', 'dr-wallet' ) . '</h3>';
		$kinds  = array( 'percent' => __( 'Percent', 'dr-wallet' ), 'fixed' => __( 'Fixed amount (store currency)', 'dr-wallet' ) );
		switch ( $type ) {
			case 'discount':
				$this->selector( $v, 'sel', true );
				$this->field( __( 'Kind', 'dr-wallet' ), $this->select( $v, 'kind', $kinds ) );
				$this->field( __( 'Value', 'dr-wallet' ), $this->text( $v, 'value' ), __( 'Percent 0-100, or an amount taken once off the eligible items.', 'dr-wallet' ) );
				$this->field( __( 'Maximum discount (0 = none)', 'dr-wallet' ), $this->text( $v, 'max_discount' ) );
				break;
			case 'qty_tiers':
				$this->selector( $v, 'sel', false );
				$this->field( __( 'Kind', 'dr-wallet' ), $this->select( $v, 'kind', array( 'percent' => __( 'Percent', 'dr-wallet' ), 'fixed_unit' => __( 'Fixed amount per unit', 'dr-wallet' ) ) ) );
				$this->field( __( 'Tiers', 'dr-wallet' ), $this->area( $v, 'tiers', 5 ), __( 'One per line: "minimum quantity:value", e.g. "5:10". Quantities must increase. The total quantity of the matching cart lines picks the tier.', 'dr-wallet' ) );
				break;
			case 'cart_tiers':
				$this->field( __( 'Tiers are based on', 'dr-wallet' ), $this->select( $v, 'basis', array( 'subtotal' => __( 'Cart subtotal', 'dr-wallet' ), 'items' => __( 'Number of distinct items', 'dr-wallet' ), 'qty' => __( 'Total quantity', 'dr-wallet' ) ) ) );
				$this->field( __( 'Kind', 'dr-wallet' ), $this->select( $v, 'kind', $kinds ) );
				$this->field( __( 'Tiers', 'dr-wallet' ), $this->area( $v, 'tiers', 5 ), __( 'One per line: "minimum:value", e.g. "100:5". Minimums must increase.', 'dr-wallet' ) );
				$this->field( __( 'Maximum discount (0 = none)', 'dr-wallet' ), $this->text( $v, 'max_discount' ) );
				break;
			case 'bogo':
				echo '<p><strong>' . esc_html__( 'Buy', 'dr-wallet' ) . '</strong></p>';
				$this->selector( $v, 'buy', true );
				$this->field( __( 'Buy quantity (X)', 'dr-wallet' ), $this->text( $v, 'buy_qty', 'number', 'min="1" step="1"' ) );
				echo '<p><strong>' . esc_html__( 'Get', 'dr-wallet' ) . '</strong></p>';
				$this->field( __( 'Same products', 'dr-wallet' ), $this->check( $v, 'get_same', __( 'The reward comes from the same set as the purchase', 'dr-wallet' ) ) );
				$this->selector( $v, 'get', true );
				$this->field( __( 'Get quantity (Y)', 'dr-wallet' ), $this->text( $v, 'get_qty', 'number', 'min="1" step="1"' ) );
				$this->field( __( 'Reward', 'dr-wallet' ), $this->select( $v, 'reward', array( 'free' => __( 'Free', 'dr-wallet' ), 'percent' => __( 'Percent off', 'dr-wallet' ) ) ) );
				$this->field( __( 'Percent off', 'dr-wallet' ), $this->text( $v, 'percent' ), __( 'Only for the percent reward. The cheapest eligible units are rewarded.', 'dr-wallet' ) );
				$this->field( __( 'Maximum times (0 = no limit)', 'dr-wallet' ), $this->text( $v, 'max_applications', 'number', 'min="0" step="1"' ) );
				break;
			case 'bundle':
				$this->field( __( 'Bundle made of', 'dr-wallet' ), $this->select( $v, 'mode', array( 'set' => __( 'N units of a set of products', 'dr-wallet' ), 'products' => __( 'Specific products in one order', 'dr-wallet' ) ) ) );
				$this->selector( $v, 'set', true );
				$this->field( __( 'Units per bundle (N)', 'dr-wallet' ), $this->text( $v, 'count', 'number', 'min="1" step="1"' ), __( 'Set mode only.', 'dr-wallet' ) );
				if ( ! isset( $v['bundle_pid'] ) && ! empty( $v['products'] ) && is_scalar( $v['products'] ) ) { // Refill of an older post.
					foreach ( RuleForm::products( (string) $v['products'] ) as $bp ) {
						$v['bundle_pid'][] = $bp['product_id'];
						$v['bundle_qty'][] = $bp['qty'];
					}
				}
				$this->field( __( 'Products', 'dr-wallet' ), $this->productRows( $v, 'bundle_pid', array( 'bundle_qty' => array( __( 'Quantity', 'dr-wallet' ), '1' ) ), __( 'Add another product', 'dr-wallet' ), 10 ), __( 'Products mode only. Pick each product (or one variation) and how many of it one bundle needs. A variable product counts any of its variations.', 'dr-wallet' ) );
				$this->field( __( 'Bundle price', 'dr-wallet' ), $this->text( $v, 'price' ), __( 'Price of one bundle in the store currency. Applied as many times as the cart allows; leftovers are not discounted.', 'dr-wallet' ) );
				break;
			case 'free_shipping':
				$this->field( __( 'Minimum subtotal (0 = none)', 'dr-wallet' ), $this->text( $v, 'min_subtotal' ) );
				$opts = array();
				foreach ( WC()->shipping()->get_shipping_methods() as $mid => $m ) {
					$opts[ (string) $mid ] = $m->get_method_title() . ' (' . $mid . ')';
				}
				$this->field( __( 'Shipping methods', 'dr-wallet' ), $this->multi( $v, 'methods', $opts ), __( 'Rates of these methods cost 0. Select none to cover every rate.', 'dr-wallet' ) );
				break;
		}

		echo '<h3>' . esc_html__( 'When', 'dr-wallet' ) . '</h3>';
		$this->field( __( 'Starts', 'dr-wallet' ), $this->text( $v, 'starts_at', 'datetime-local' ), __( 'Site time zone. Included.', 'dr-wallet' ) );
		$this->field( __( 'Ends', 'dr-wallet' ), $this->text( $v, 'ends_at', 'datetime-local' ), __( 'Site time zone. The rule stops at this moment.', 'dr-wallet' ) );
		$names = array( __( 'Sunday', 'dr-wallet' ), __( 'Monday', 'dr-wallet' ), __( 'Tuesday', 'dr-wallet' ), __( 'Wednesday', 'dr-wallet' ), __( 'Thursday', 'dr-wallet' ), __( 'Friday', 'dr-wallet' ), __( 'Saturday', 'dr-wallet' ) );
		$days  = isset( $v['days_of_week'] ) && is_array( $v['days_of_week'] ) ? array_map( 'strval', $v['days_of_week'] ) : array();
		$html  = '';
		foreach ( $names as $i => $n ) {
			$html .= '<label style="margin-inline-end:10px"><input type="checkbox" name="days_of_week[]" value="' . (int) $i . '"' . checked( in_array( (string) $i, $days, true ), true, false ) . ' /> ' . esc_html( $n ) . '</label>';
		}
		$this->field( __( 'Days', 'dr-wallet' ), $html, __( 'None ticked = every day. For a window that crosses midnight the day is the day it starts.', 'dr-wallet' ) );
		$this->field( __( 'From time', 'dr-wallet' ), $this->text( $v, 'time_from', 'time' ), __( 'Included. Leave both times empty for all day.', 'dr-wallet' ) );
		$this->field( __( 'To time', 'dr-wallet' ), $this->text( $v, 'time_to', 'time' ), __( 'Not included. A time earlier than "from" crosses midnight.', 'dr-wallet' ) );

		echo '<h3>' . esc_html__( 'Conditions (all must hold)', 'dr-wallet' ) . '</h3>';
		$this->field( __( 'Customers', 'dr-wallet' ), $this->select( $v, 'c_audience', array( 'any' => __( 'Everyone', 'dr-wallet' ), 'logged_in' => __( 'Logged-in customers only', 'dr-wallet' ), 'guests' => __( 'Guests only', 'dr-wallet' ) ) ) );
		$roles = array();
		foreach ( wp_roles()->get_names() as $k => $n ) {
			$roles[ (string) $k ] = translate_user_role( $n );
		}
		$this->field( __( 'User roles', 'dr-wallet' ), $this->multi( $v, 'c_roles', $roles ), __( 'Any of the selected roles. None = no restriction.', 'dr-wallet' ) );
		$this->field( __( 'Specific customers', 'dr-wallet' ), $this->text( $v, 'c_customer_ids' ), __( 'User IDs, comma separated. Empty = no restriction.', 'dr-wallet' ) );
		$this->field( __( 'First order', 'dr-wallet' ), $this->check( $v, 'c_first_order', __( 'Only customers with no completed order', 'dr-wallet' ) ) );
		$this->field( __( 'Lifetime spend at least', 'dr-wallet' ), $this->text( $v, 'c_min_spend' ), __( 'Sum of completed orders in the store currency. Empty = no restriction.', 'dr-wallet' ) );
		$gw = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $gid => $g ) {
			$gw[ (string) $gid ] = wp_strip_all_tags( $g->get_method_title() ) . ' (' . $gid . ')';
		}
		$this->field( __( 'Payment methods', 'dr-wallet' ), $this->multi( $v, 'c_payment_methods', $gw ), __( 'Checked on the gateway chosen at checkout. Until one is chosen the rule does not apply; it is applied again when the customer picks it.', 'dr-wallet' ) );
		$this->field( __( 'Wallet payment', 'dr-wallet' ), $this->check( $v, 'c_wallet_payment_only', __( 'Only when paying with the Dr Wallet gateway', 'dr-wallet' ) ), __( 'Same rule: evaluated on the gateway chosen at checkout.', 'dr-wallet' ) );
		$this->field( __( 'Shipping countries', 'dr-wallet' ), $this->multi( $v, 'c_countries', WC()->countries->get_countries() ) );
		$this->field( __( 'Shipping cities', 'dr-wallet' ), $this->area( $v, 'c_cities', 2 ), __( 'Optional, one per line. Compared case-insensitively.', 'dr-wallet' ) );
		$this->field( __( 'Wallet balance at least', 'dr-wallet' ), $this->select( $v, 'c_wallet_currency', array( '' => '-' ) + array_combine( \DrWallet\Currency::all(), \DrWallet\Currency::all() ) ) . ' ' . $this->text( $v, 'c_wallet_min' ), __( 'Empty = no restriction.', 'dr-wallet' ) );

		echo '<p><button class="button button-primary">' . esc_html__( 'Save rule', 'dr-wallet' ) . '</button> <a class="button" href="' . esc_url( $this->url() ) . '">' . esc_html__( 'Back to the list', 'dr-wallet' ) . '</a></p></form></div>';
	}

	/* ---- test panel ---- */

	private function screen_test(): void {
		$data = get_transient( 'dr_wallet_ruletest_' . get_current_user_id() );
		delete_transient( 'dr_wallet_ruletest_' . get_current_user_id() );
		$data = is_array( $data ) ? $data : array();
		$v    = isset( $data['input'] ) && is_array( $data['input'] ) ? $data['input'] : array();
		echo '<div class="drw-card"><h2>' . esc_html__( 'Test a cart', 'dr-wallet' ) . '</h2><p class="description">' . esc_html__( 'Read-only: runs every stored rule (also disabled ones, shown as skipped) over a sample cart. Nothing is saved or applied.', 'dr-wallet' ) . '</p>';
		if ( ! empty( $data['errors'] ) ) {
			foreach ( $data['errors'] as $m ) {
				echo '<span class="drw-err">' . esc_html( $this->tr( (string) $m ) ) . '</span>';
			}
		}
		echo '<form method="post" class="drw-form" novalidate action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dr_wallet_rule_test' );
		echo '<input type="hidden" name="action" value="dr_wallet_rule_test" />';
		$this->field( __( 'Cart lines', 'dr-wallet' ), $this->productRows( $v, 'test_pid', array( 'test_qty' => array( __( 'Quantity', 'dr-wallet' ), '1' ), 'test_price' => array( __( 'Unit price', 'dr-wallet' ), '' ) ), __( 'Add another line', 'dr-wallet' ), 20 ), __( 'Pick a product or a variation, its quantity and unit price. Categories are read from the real product.', 'dr-wallet' ) );
		$this->field( __( 'Customer ID', 'dr-wallet' ), $this->text( $v, 'test_user', 'number', 'min="0" step="1"' ), __( '0 or empty = guest.', 'dr-wallet' ) );
		$gw = array( '' => __( '(none chosen yet)', 'dr-wallet' ) );
		foreach ( WC()->payment_gateways()->payment_gateways() as $gid => $g ) {
			$gw[ (string) $gid ] = wp_strip_all_tags( $g->get_method_title() ) . ' (' . $gid . ')';
		}
		$this->field( __( 'Payment method', 'dr-wallet' ), $this->select( $v, 'test_payment', $gw ) );
		$this->field( __( 'Shipping country', 'dr-wallet' ), $this->select( $v, 'test_country', array( '' => '-' ) + WC()->countries->get_countries() ) );
		$this->field( __( 'Shipping city', 'dr-wallet' ), $this->text( $v, 'test_city' ) );
		$this->field( __( 'Discount code taking', 'dr-wallet' ), $this->text( $v, 'test_code' ), __( 'Optional: simulate a discount code that takes this amount.', 'dr-wallet' ) );
		$this->field( __( 'Pretend it is', 'dr-wallet' ), $this->text( $v, 'test_now', 'datetime-local' ), __( 'Optional, site time zone. Empty = now.', 'dr-wallet' ) );
		echo '<p><button class="button button-primary">' . esc_html__( 'Run the test', 'dr-wallet' ) . '</button> <a class="button" href="' . esc_url( $this->url() ) . '">' . esc_html__( 'Back to the list', 'dr-wallet' ) . '</a></p></form></div>';

		if ( empty( $data['result'] ) ) {
			return;
		}
		$res = $data['result'];
		$cur = (string) $data['currency'];
		echo '<div class="drw-card"><h2>' . esc_html__( 'Result', 'dr-wallet' ) . '</h2>';
		/* translators: 1: time used, 2: subtotal, 3: total discount, 4: currency. */
		echo '<p>' . esc_html( sprintf( __( 'Evaluated at %1$s (site time). Subtotal %2$s, total discount %3$s %4$s.', 'dr-wallet' ), $data['now'], $data['subtotal'], $res['total'], $cur ) ) . '</p>';
		echo '<h3>' . esc_html__( 'Applied rules', 'dr-wallet' ) . '</h3><table class="widefat striped drw-table"><thead><tr><th>' . esc_html__( 'Rule', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Type', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Amount', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Per line', 'dr-wallet' ) . '</th></tr></thead><tbody>';
		if ( empty( $res['applied'] ) ) {
			echo '<tr><td colspan="4">' . esc_html__( 'None.', 'dr-wallet' ) . '</td></tr>';
		}
		foreach ( $res['applied'] as $a ) {
			$lines = array();
			foreach ( $a['lines'] as $k => $amt ) {
				$lines[] = '#' . $k . ': ' . $amt;
			}
			echo '<tr><td>' . esc_html( $a['name'] ) . ' (#' . (int) $a['rule_id'] . ')</td><td>' . esc_html( $this->typeLabel( $a['type'] ) ) . '</td><td>' . esc_html( $a['amount'] ) . '</td><td>' . esc_html( implode( ', ', $lines ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><strong>' . esc_html__( 'Free shipping:', 'dr-wallet' ) . '</strong> ' . esc_html( ! empty( $res['shipping']['free'] ) ? __( 'yes', 'dr-wallet' ) : __( 'no', 'dr-wallet' ) ) . '</p>';
		echo '<h3>' . esc_html__( 'Skipped rules', 'dr-wallet' ) . '</h3><table class="widefat striped drw-table"><thead><tr><th>' . esc_html__( 'Rule', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Type', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Why', 'dr-wallet' ) . '</th></tr></thead><tbody>';
		if ( empty( $res['skipped'] ) ) {
			echo '<tr><td colspan="3">' . esc_html__( 'None.', 'dr-wallet' ) . '</td></tr>';
		}
		foreach ( $res['skipped'] as $s ) {
			echo '<tr><td>' . esc_html( $s['name'] ) . ' (#' . (int) $s['rule_id'] . ')</td><td>' . esc_html( $this->typeLabel( $s['type'] ) ) . '</td><td>' . esc_html( $this->reasonLabel( (string) $s['reason'], (string) $s['detail'] ) ) . ' <code>' . esc_html( $s['reason'] ) . '</code></td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
