<?php
/**
 * Dr Wallet > Cashback: cashback rules with every filter of a code (feature `cashback_rules`), next to Codes.
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\CashbackRuleStore;
use DrWallet\CashbackRules;
use DrWallet\Codes\CodeRules;
use DrWallet\Currency;
use DrWallet\NotAuthorized;

class CashbackRulesAdmin {

	const CAP = 'manage_woocommerce';

	public function register(): void {
		foreach ( array( 'save', 'toggle', 'delete' ) as $a ) {
			add_action( 'admin_post_dr_wallet_cbrule_' . $a, array( $this, 'handle_' . $a ) );
		}
	}

	private function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => Admin::SLUG, 'tab' => 'cashback' ), $args ), admin_url( 'admin.php' ) );
	}

	private function go( string $type, string $msg, array $args = array() ): void {
		$key  = 'dr_wallet_flash_' . get_current_user_id();
		$list = get_transient( $key );
		$list = is_array( $list ) ? $list : array();
		$list[] = array( $type, $msg );
		set_transient( $key, $list, 120 );
		wp_safe_redirect( $this->url( $args ) );
		exit;
	}

	private function guard( string $nonce ): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $nonce );
	}

	/** @return string Translated message of a CashbackRules::validate() error. */
	private function tr( string $m ): string {
		$map = array(
			'Give the cashback rule a name.'                => __( 'Give the cashback rule a name.', 'dr-wallet' ),
			'Choose at least one product or category.'      => __( 'Choose at least one product or category.', 'dr-wallet' ),
			'Enter a cashback value greater than 0.'        => __( 'Enter a cashback value greater than 0.', 'dr-wallet' ),
			'A percentage cannot exceed 100.'               => __( 'A percentage cannot exceed 100.', 'dr-wallet' ),
			'Days must be a whole number from 0 to 3650.'   => __( 'Days must be a whole number from 0 to 3650.', 'dr-wallet' ),
			'Enter a valid last day (YYYY-MM-DD).'          => __( 'Enter a valid last day (YYYY-MM-DD).', 'dr-wallet' ),
			'The last day cannot be in the past.'           => __( 'The last day cannot be in the past.', 'dr-wallet' ),
			'Amounts must be numbers with at most 2 decimals.' => __( 'Amounts must be numbers with at most 2 decimals.', 'dr-wallet' ),
			'Rule not found.'                               => __( 'Rule not found.', 'dr-wallet' ),
			'Too many cashback rules.'                      => __( 'Too many cashback rules.', 'dr-wallet' ),
			'Counts must be whole numbers (0 or more).'     => __( 'Counts must be whole numbers (0 or more).', 'dr-wallet' ),
			'Choose a day, a week or a month.'              => __( 'Choose a day, a week or a month.', 'dr-wallet' ),
			'List at least one ID for the chosen restriction.' => __( 'List at least one ID for the chosen restriction.', 'dr-wallet' ),
			'Choose product groups and define them.'        => __( 'Choose product groups and define them.', 'dr-wallet' ),
			'Enter the order number (1 or more).'           => __( 'Enter the order number (1 or more).', 'dr-wallet' ),
			'Enter at least one order number.'              => __( 'Enter at least one order number.', 'dr-wallet' ),
			'The minimum amount cannot exceed the maximum.' => __( 'The minimum amount cannot exceed the maximum.', 'dr-wallet' ),
			'The minimum items cannot exceed the maximum.'  => __( 'The minimum items cannot exceed the maximum.', 'dr-wallet' ),
			'Enter how many orders the rule gives cashback to in each period (1 or more).' => __( 'Enter how many orders the rule gives cashback to in each period (1 or more).', 'dr-wallet' ),
			'Give each product group a name.'               => __( 'Give each product group a name.', 'dr-wallet' ),
			'Each product group needs a different name.'    => __( 'Each product group needs a different name.', 'dr-wallet' ),
		);
		return isset( $map[ $m ] ) ? $map[ $m ] : $m;
	}

	public function handle_save(): void {
		$this->guard( 'dr_wallet_cbrule_save' );
		$raw = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- verified in guard(); every field is sanitised below.
		$raw = is_array( $raw ) ? $raw : array();
		$in  = self::fromForm( $raw );
		$err = 'groups' === $in['rules']['apply_to'] ? CodeScopeInput::groupErrors( $raw ) : array();
		try {
			$res = empty( $err ) ? CashbackRuleStore::save( get_current_user_id(), $in ) : array( 'rule' => null, 'errors' => $err );
		} catch ( NotAuthorized $e ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		if ( ! empty( $res['errors'] ) ) {
			set_transient( 'dr_wallet_cbrule_form_' . get_current_user_id(), self::keep( $raw ), 300 );
			$this->go( 'error', __( 'The cashback rule was NOT saved.', 'dr-wallet' ) . ' ' . implode( ' ', array_map( array( $this, 'tr' ), $res['errors'] ) ), array( 'view' => 'edit', 'id' => $in['id'] ) );
		}
		$this->go( 'success', __( 'Cashback rule saved.', 'dr-wallet' ) );
	}

	/** The posted form as a rule (CashbackRules::validate input). */
	private static function fromForm( array $raw ): array {
		$s = static function ( string $k, string $d = '' ) use ( $raw ): string {
			return isset( $raw[ $k ] ) && is_scalar( $raw[ $k ] ) ? sanitize_text_field( (string) $raw[ $k ] ) : $d;
		};
		$apply = $s( 'apply_to', 'all' );
		$order = $s( 'order_rule', 'any' );
		$nth   = $s( 'nth', '0' );
		if ( 'first' === $order ) { // New customer: their first order.
			$order = 'nth_order';
			$nth   = '1';
		}
		return array(
			'id'           => absint( $s( 'rule_id', '0' ) ),
			'name'         => $s( 'name' ),
			'enabled'      => '' !== $s( 'enabled' ),
			'products'     => array(), // The older product / category lists are now part of the filters below.
			'categories'   => array(),
			'kind'         => sanitize_key( $s( 'kind', 'percent' ) ),
			'value'        => $s( 'value' ),
			'max'          => $s( 'max', '0' ),
			'days'         => $s( 'days', '0' ),
			'until'        => $s( 'until' ),
			'per_customer' => $s( 'per_customer', '0' ),
			'period'       => sanitize_key( $s( 'period' ) ),
			'period_uses'  => $s( 'period_uses', '0' ),
			'rules'        => array(
				'target'     => sanitize_key( $s( 'target', 'product' ) ),
				'apply_to'   => sanitize_key( $apply ),
				'mode'       => sanitize_key( $s( 'mode', 'include' ) ),
				'ids'        => CodeScopeInput::ids( $apply, $raw ),
				'variations' => CodeScopeInput::variations( $apply, $raw ),
				'groups'     => 'groups' === $apply ? CodeScopeInput::groups( $raw ) : array(),
				'min_amount' => $s( 'min_amount', '0' ),
				'max_amount' => $s( 'max_amount', '0' ),
				'min_items'  => $s( 'min_items', '0' ),
				'max_items'  => $s( 'max_items', '0' ),
				'order_rule' => sanitize_key( $order ),
				'nth'        => $nth,
				'ordinals'   => CodeRules::parseList( $s( 'ordinals' ) ),
				'customers'  => isset( $raw['customers'] ) && is_array( $raw['customers'] ) ? array_map( 'absint', $raw['customers'] ) : array(),
			),
		);
	}

	/** The posted fields worth showing again after an error (scalars and the picker arrays). */
	private static function keep( array $raw ): array {
		unset( $raw['_wpnonce'], $raw['_wp_http_referer'], $raw['action'] );
		return $raw;
	}

	/** A saved rule as the form's fields (the older product / category lists become the filter). */
	private static function toForm( array $r ): array {
		$f   = CodeRules::normalize( $r['rules'] );
		$raw = array(
			'rule_id' => $r['id'], 'name' => $r['name'], 'enabled' => $r['enabled'] ? '1' : '', 'kind' => $r['kind'],
			'value' => in_array( $r['value'], array( '0', '0.00' ), true ) ? '' : $r['value'], 'max' => $r['max'], 'days' => (string) $r['days'], 'until' => $r['until'],
			'per_customer' => (string) $r['per_customer'], 'period' => $r['period'], 'period_uses' => $r['period_uses'] > 0 ? (string) $r['period_uses'] : '',
			'target' => $f['target'], 'apply_to' => $f['apply_to'], 'mode' => $f['mode'],
			'min_amount' => \DrWallet\Money::fromDecimalString( $f['min_amount'] )->toDecimalString( 2 ), 'max_amount' => \DrWallet\Money::fromDecimalString( $f['max_amount'] )->toDecimalString( 2 ), 'min_items' => (string) $f['min_items'], 'max_items' => (string) $f['max_items'],
			'order_rule' => 'nth_order' === $f['order_rule'] && 1 === $f['nth'] ? 'first' : $f['order_rule'], 'nth' => (string) $f['nth'], 'ordinals' => implode( ', ', $f['ordinals'] ),
			'customers' => $f['customers'],
		);
		$p = CodeScopeInput::PREFIX;
		if ( 'categories' === $f['apply_to'] ) {
			$raw[ $p . '_categories' ] = $f['ids'];
		} elseif ( 'products' === $f['apply_to'] ) {
			$raw[ $p . '_products' ] = array_values( array_unique( array_merge( array_map( 'intval', $f['ids'] ), array_map( 'intval', array_keys( $f['variations'] ) ) ) ) );
			$raw[ $p . '_var' ]      = $f['variations'];
		} elseif ( 'groups' === $f['apply_to'] ) {
			$i = 0;
			foreach ( $f['groups'] as $name => $def ) {
				$raw[ $p . '_gname' ][ $i ]       = $name;
				$raw[ $p . '_gcategories' ][ $i ] = $def['categories'];
				$raw[ $p . '_gproducts' ][ $i ]   = array_values( array_unique( array_merge( $def['products'], array_map( 'intval', array_keys( $def['variations'] ) ) ) ) );
				$raw[ $p . '_gvar' ][ $i ]        = $def['variations'];
				++$i;
			}
		}
		if ( ! empty( $r['products'] ) || ! empty( $r['categories'] ) ) { // A rule saved before the filters: one group.
			$raw['apply_to']           = 'groups';
			$raw['mode']               = 'include';
			$raw[ $p . '_gname' ]       = array( 'Rule' );
			$raw[ $p . '_gcategories' ] = array( $r['categories'] );
			$raw[ $p . '_gproducts' ]   = array( $r['products'] );
		}
		return $raw;
	}

	public function handle_toggle(): void {
		$id = isset( $_POST['rule_id'] ) ? absint( $_POST['rule_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce embeds the id; verified next.
		$this->guard( 'dr_wallet_cbrule_toggle_' . $id );
		$on = ! empty( $_POST['enable'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$r  = CashbackRuleStore::setEnabled( get_current_user_id(), $id, $on );
		$this->go( null === $r ? 'error' : 'success', null === $r ? __( 'Rule not found.', 'dr-wallet' ) : ( $on ? __( 'Cashback rule enabled.', 'dr-wallet' ) : __( 'Cashback rule disabled.', 'dr-wallet' ) ) );
	}

	public function handle_delete(): void {
		$id = isset( $_POST['rule_id'] ) ? absint( $_POST['rule_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce embeds the id; verified next.
		$this->guard( 'dr_wallet_cbrule_delete_' . $id );
		$ok = CashbackRuleStore::delete( get_current_user_id(), $id );
		$this->go( $ok ? 'success' : 'error', $ok ? __( 'Cashback rule deleted.', 'dr-wallet' ) : __( 'Rule not found.', 'dr-wallet' ) );
	}

	public function render(): void {
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'edit' === $view ) {
			$this->form( isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		echo '<div class="drw-card"><h2>' . esc_html__( 'Cashback', 'dr-wallet' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Cashback rules with the same filters as codes: products, categories, order amount, number of items, the customer\'s order (first, returning, Nth), chosen customers and how often. Use one filter or several: all of them must match. Cashback is added when the order is completed. Each product gets the rule that pays the most for it.', 'dr-wallet' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( $this->url( array( 'view' => 'edit' ) ) ) . '">' . esc_html__( 'Add a cashback rule', 'dr-wallet' ) . '</a></p>';
		$rules = CashbackRules::all();
		if ( empty( $rules ) ) {
			echo '<p>' . esc_html__( 'No cashback rules yet.', 'dr-wallet' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped drw-table"><thead><tr><th>' . esc_html__( 'Name', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Filters', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Cashback', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Ends', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Status', 'dr-wallet' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rules as $r ) {
			$value = 'percent' === $r['kind'] ? $r['value'] . '%' : $r['value'] . ' ' . ( 'fixed_order' === $r['kind'] ? __( 'per order', 'dr-wallet' ) : __( 'per unit', 'dr-wallet' ) );
			if ( '0.00' !== $r['max'] ) {
				/* translators: %s: cap. */
				$value .= ' · ' . sprintf( __( 'max %s', 'dr-wallet' ), $r['max'] );
			}
			$ends = array();
			if ( $r['days'] > 0 ) {
				/* translators: %d: days. */
				$ends[] = sprintf( __( '%d days after the order', 'dr-wallet' ), $r['days'] );
			}
			if ( '' !== $r['until'] ) {
				/* translators: %s: date. */
				$ends[] = sprintf( __( 'last day %s', 'dr-wallet' ), $r['until'] );
			}
			echo '<tr><td><a href="' . esc_url( $this->url( array( 'view' => 'edit', 'id' => $r['id'] ) ) ) . '">' . esc_html( $r['name'] ) . '</a></td><td>' . esc_html( self::summary( $r ) ) . '</td><td>' . esc_html( $value ) . '</td><td>' . esc_html( empty( $ends ) ? __( 'Never', 'dr-wallet' ) : implode( ', ', $ends ) ) . '</td><td>' . esc_html( $r['enabled'] ? __( 'Enabled', 'dr-wallet' ) : __( 'Disabled', 'dr-wallet' ) ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
			wp_nonce_field( 'dr_wallet_cbrule_toggle_' . $r['id'] );
			echo '<input type="hidden" name="action" value="dr_wallet_cbrule_toggle" /><input type="hidden" name="rule_id" value="' . (int) $r['id'] . '" /><input type="hidden" name="enable" value="' . ( $r['enabled'] ? '' : '1' ) . '" /><button class="button">' . esc_html( $r['enabled'] ? __( 'Disable', 'dr-wallet' ) : __( 'Enable', 'dr-wallet' ) ) . '</button></form> ';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" onsubmit="return confirm(this.getAttribute(\'data-ask\'))" data-ask="' . esc_attr__( 'Delete this cashback rule?', 'dr-wallet' ) . '">';
			wp_nonce_field( 'dr_wallet_cbrule_delete_' . $r['id'] );
			echo '<input type="hidden" name="action" value="dr_wallet_cbrule_delete" /><input type="hidden" name="rule_id" value="' . (int) $r['id'] . '" /><button class="button button-link-delete">' . esc_html__( 'Delete', 'dr-wallet' ) . '</button></form>';
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/** Short text of a rule's filters for the list. */
	private static function summary( array $r ): string {
		$f   = CodeRules::normalize( $r['rules'] );
		$out = array();
		if ( ! empty( $r['products'] ) || ! empty( $r['categories'] ) ) {
			/* translators: 1: number of products, 2: number of categories. */
			$out[] = sprintf( __( '%1$d products, %2$d categories', 'dr-wallet' ), count( $r['products'] ), count( $r['categories'] ) );
		}
		if ( 'all' !== $f['apply_to'] ) {
			$what  = array( 'categories' => __( 'categories', 'dr-wallet' ), 'products' => __( 'products', 'dr-wallet' ), 'groups' => __( 'product groups', 'dr-wallet' ) );
			/* translators: 1: include / exclude, 2: number, 3: categories / products / groups. */
			$out[] = sprintf( __( '%1$s %2$d %3$s', 'dr-wallet' ), 'exclude' === $f['mode'] ? __( 'except', 'dr-wallet' ) : __( 'only', 'dr-wallet' ), count( $f['ids'] ) + count( $f['variations'] ), $what[ $f['apply_to'] ] );
		}
		$min = \DrWallet\Money::fromDecimalString( $f['min_amount'] );
		$max = \DrWallet\Money::fromDecimalString( $f['max_amount'] );
		if ( $min->isPositive() ) {
			/* translators: %s: amount. */
			$out[] = sprintf( __( 'from %s', 'dr-wallet' ), $min->toDecimalString( 2 ) );
		}
		if ( $max->isPositive() ) {
			/* translators: %s: amount. */
			$out[] = sprintf( __( 'up to %s', 'dr-wallet' ), $max->toDecimalString( 2 ) );
		}
		if ( $f['min_items'] > 0 || $f['max_items'] > 0 ) {
			/* translators: 1: minimum items, 2: maximum items (0 = none). */
			$out[] = sprintf( __( 'items %1$d-%2$s', 'dr-wallet' ), $f['min_items'], $f['max_items'] > 0 ? (string) $f['max_items'] : '∞' );
		}
		$orders = array(
			'returning'       => __( 'returning customers', 'dr-wallet' ),
			'specific_orders' => __( 'listed orders', 'dr-wallet' ),
		);
		if ( 'nth_order' === $f['order_rule'] ) {
			/* translators: %d: order number. */
			$out[] = 1 === $f['nth'] ? __( 'first order', 'dr-wallet' ) : sprintf( __( 'order #%d of the customer', 'dr-wallet' ), $f['nth'] );
		} elseif ( isset( $orders[ $f['order_rule'] ] ) ) {
			$out[] = $orders[ $f['order_rule'] ];
		}
		if ( ! empty( $f['customers'] ) ) {
			/* translators: %d: number of customers. */
			$out[] = sprintf( __( '%d chosen customers', 'dr-wallet' ), count( $f['customers'] ) );
		}
		if ( $r['per_customer'] > 0 ) {
			/* translators: %d: orders. */
			$out[] = sprintf( __( '%d per customer', 'dr-wallet' ), $r['per_customer'] );
		}
		if ( '' !== $r['period'] ) {
			$names = array( 'day' => __( 'a day', 'dr-wallet' ), 'week' => __( 'a week', 'dr-wallet' ), 'month' => __( 'a month', 'dr-wallet' ) );
			/* translators: 1: orders, 2: a day / a week / a month. */
			$out[] = sprintf( __( '%1$d %2$s', 'dr-wallet' ), $r['period_uses'], $names[ $r['period'] ] );
		}
		return empty( $out ) ? __( 'Every order', 'dr-wallet' ) : implode( ' · ', $out );
	}

	private function form( int $id ): void {
		$old = get_transient( 'dr_wallet_cbrule_form_' . get_current_user_id() );
		delete_transient( 'dr_wallet_cbrule_form_' . get_current_user_id() );
		$rule = $id > 0 ? CashbackRuleStore::get( $id ) : null;
		if ( $id > 0 && null === $rule && ! is_array( $old ) ) {
			echo '<p>' . esc_html__( 'Rule not found.', 'dr-wallet' ) . '</p>';
			return;
		}
		$v = is_array( $old ) ? $old : ( null !== $rule ? self::toForm( $rule ) : array( 'enabled' => '1', 'target' => 'product', 'apply_to' => 'all', 'kind' => 'percent', 'max' => '0', 'days' => '0', 'per_customer' => '0' ) );
		$get = static function ( string $k, string $d = '' ) use ( $v ): string {
			return isset( $v[ $k ] ) && is_scalar( $v[ $k ] ) ? (string) $v[ $k ] : $d;
		};
		$sel = static function ( string $name, array $options, string $current, string $extra = '' ): string {
			$o = '<select name="' . esc_attr( $name ) . '"' . $extra . '>';
			foreach ( $options as $k => $label ) {
				$o .= '<option value="' . esc_attr( (string) $k ) . '"' . selected( $current, (string) $k, false ) . '>' . esc_html( $label ) . '</option>';
			}
			return $o . '</select>';
		};
		$input = static function ( string $name, string $value, string $type = 'text', string $extra = '' ): string {
			return '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . $extra . ' />';
		};
		$row = static function ( string $label, string $html, string $help = '', string $show = '' ) {
			echo '<div class="drw-row"' . ( '' !== $show ? ' data-drw-order="' . esc_attr( $show ) . '"' : '' ) . '><label>' . esc_html( $label ) . '</label><div>' . $html . ( '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped.
		};
		$box = static function ( string $title ) {
			echo '<h3 style="margin-top:1.5em">' . esc_html( $title ) . '</h3>';
		};
		echo '<div class="drw-card"><h2>' . esc_html( $id > 0 ? __( 'Edit cashback rule', 'dr-wallet' ) : __( 'Add a cashback rule', 'dr-wallet' ) ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-form" novalidate id="drw-cbrule-form" novalidate>'; // Hidden rows must never block the save; the server checks every field.
		wp_nonce_field( 'dr_wallet_cbrule_save' );
		echo '<input type="hidden" name="action" value="dr_wallet_cbrule_save" /><input type="hidden" name="rule_id" value="' . (int) $id . '" />';
		$row( __( 'Name', 'dr-wallet' ), $input( 'name', $get( 'name' ) ), __( 'Customers see it in their wallet history.', 'dr-wallet' ) );
		$row( __( 'Enabled', 'dr-wallet' ), '<label><input type="checkbox" name="enabled" value="1"' . checked( '1', $get( 'enabled' ), false ) . ' /> ' . esc_html__( 'This rule gives cashback', 'dr-wallet' ) . '</label>' );

		$box( __( 'The cashback', 'dr-wallet' ) );
		$row( __( 'Type', 'dr-wallet' ), $sel( 'kind', array( 'percent' => __( 'Percent of the products', 'dr-wallet' ), 'fixed_order' => __( 'Fixed amount per order', 'dr-wallet' ), 'fixed' => __( 'Fixed amount per unit', 'dr-wallet' ) ), $get( 'kind', 'percent' ) ) );
		$row( __( 'Value', 'dr-wallet' ), $input( 'value', $get( 'value' ), 'text', ' inputmode="decimal"' ), __( 'Percent: 0-100. Fixed: in the order currency.', 'dr-wallet' ) );
		$row( __( 'Cap per order (0 = none)', 'dr-wallet' ), $input( 'max', $get( 'max', '0' ), 'text', ' inputmode="decimal"' ) );
		$row( __( 'Days to use it (0 = no limit)', 'dr-wallet' ), $input( 'days', $get( 'days', '0' ), 'number', ' min="0" max="3650"' ), __( 'Counted from the order date.', 'dr-wallet' ) );
		$row( __( 'Last day (empty = none)', 'dr-wallet' ), $input( 'until', $get( 'until' ), 'date' ), __( 'After this day the cashback cannot be used. Orders completed later get none from this rule.', 'dr-wallet' ) );

		$box( __( 'Which products', 'dr-wallet' ) );
		echo ProductPicker::render( // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside; $mode is escaped by $sel.
			CodeScopeInput::PREFIX,
			$get( 'apply_to', 'all' ),
			PickerInput::state( $v, CodeScopeInput::PREFIX ),
			array(
				'label'        => __( 'Products', 'dr-wallet' ),
				'target_name'  => 'apply_to',
				'after_target' => $sel( 'mode', array( 'include' => __( 'Only these', 'dr-wallet' ), 'exclude' => __( 'All except these', 'dr-wallet' ) ), $get( 'mode', 'include' ) ),
				'help'         => __( 'Search by name or SKU (3 letters) and tick as many as you need.', 'dr-wallet' ),
				'groups'       => true,
				'targets'      => array(
					'all'        => array( __( 'All products', 'dr-wallet' ), '' ),
					'categories' => array( __( 'Categories', 'dr-wallet' ), 'category' ),
					'products'   => array( __( 'Products and variations', 'dr-wallet' ), 'product' ),
					'groups'     => array( __( 'Product groups', 'dr-wallet' ), 'group' ),
				),
			)
		);

		$box( __( 'Which orders', 'dr-wallet' ) );
		$row( __( 'Amounts and items count', 'dr-wallet' ), $sel( 'target', array( 'product' => __( 'Of the chosen products', 'dr-wallet' ), 'cart' => __( 'Of the whole order', 'dr-wallet' ) ), $get( 'target', 'product' ) ) );
		$row( __( 'Minimum amount (0 = none)', 'dr-wallet' ), $input( 'min_amount', $get( 'min_amount', '0' ), 'text', ' inputmode="decimal"' ) );
		$row( __( 'Maximum amount (0 = none)', 'dr-wallet' ), $input( 'max_amount', $get( 'max_amount', '0' ), 'text', ' inputmode="decimal"' ) );
		$row( __( 'Minimum items (0 = none)', 'dr-wallet' ), $input( 'min_items', $get( 'min_items', '0' ), 'number', ' min="0"' ) );
		$row( __( 'Maximum items (0 = none)', 'dr-wallet' ), $input( 'max_items', $get( 'max_items', '0' ), 'number', ' min="0"' ) );
		$row( __( 'Customer\'s order', 'dr-wallet' ), $sel( 'order_rule', array( 'any' => __( 'Any order', 'dr-wallet' ), 'first' => __( 'New customer (first order)', 'dr-wallet' ), 'returning' => __( 'Returning customer (not the first order)', 'dr-wallet' ), 'nth_order' => __( 'Only the customer\'s Nth order', 'dr-wallet' ), 'specific_orders' => __( 'Only the listed order numbers', 'dr-wallet' ) ), $get( 'order_rule', 'any' ), ' id="drw-cb-order"' ), __( 'Counted from the customer\'s paid orders before this one.', 'dr-wallet' ) );
		$row( __( 'N (Nth order)', 'dr-wallet' ), $input( 'nth', '0' === $get( 'nth', '0' ) ? '' : $get( 'nth' ), 'number', ' min="1"' ), '', 'nth_order' );
		$row( __( 'Order numbers', 'dr-wallet' ), $input( 'ordinals', $get( 'ordinals' ) ), __( 'Comma separated, e.g. 1, 3.', 'dr-wallet' ), 'specific_orders' );

		$box( __( 'Which customers', 'dr-wallet' ) );
		$picked = isset( $v['customers'] ) && is_array( $v['customers'] ) ? array_map( 'absint', $v['customers'] ) : array();
		$opts   = '';
		foreach ( $picked as $uid ) {
			$u = get_userdata( $uid );
			if ( $u ) {
				$opts .= sprintf( '<option value="%d" selected="selected">%s</option>', (int) $uid, esc_html( sprintf( '%s (#%d - %s)', $u->display_name, $uid, $u->user_email ) ) );
			}
		}
		$row( __( 'Only these customers (empty = everyone)', 'dr-wallet' ), '<select class="wc-customer-search" multiple="multiple" name="customers[]" style="width:100%" data-minimum_input_length="3" data-placeholder="' . esc_attr__( 'Search by name, email or ID (3 letters)', 'dr-wallet' ) . '">' . $opts . '</select>' );
		$row( __( 'Orders per customer (0 = no limit)', 'dr-wallet' ), $input( 'per_customer', $get( 'per_customer', '0' ), 'number', ' min="0"' ), __( 'How many orders of one customer can earn this rule.', 'dr-wallet' ) );

		$box( __( 'How often', 'dr-wallet' ) );
		$row( __( 'Orders per period', 'dr-wallet' ), $sel( 'period', array( '' => __( 'No period limit', 'dr-wallet' ), 'day' => __( 'Per day', 'dr-wallet' ), 'week' => __( 'Per week', 'dr-wallet' ), 'month' => __( 'Per month', 'dr-wallet' ) ), $get( 'period' ) ) . ' ' . $input( 'period_uses', $get( 'period_uses' ), 'number', ' min="1" style="width:7em" placeholder="' . esc_attr__( 'Orders', 'dr-wallet' ) . '"' ), __( 'All customers together. When the orders of a day, week or month are reached, the rule stops and starts again in the next period.', 'dr-wallet' ) );

		/* translators: %s: currency codes. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Amounts are in the currency of each order (%s).', 'dr-wallet' ), implode( ', ', Currency::all() ) ) ) . '</p>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'dr-wallet' ) . '</button> <a class="button" href="' . esc_url( $this->url() ) . '">' . esc_html__( 'Back', 'dr-wallet' ) . '</a></p></form></div>';
		echo "<script>(function(){var s=document.getElementById('drw-cb-order');if(!s)return;function u(){[].forEach.call(document.querySelectorAll('#drw-cbrule-form [data-drw-order]'),function(r){r.style.display=r.getAttribute('data-drw-order')===s.value?'':'none';});}s.addEventListener('change',u);u();})();</script>"; // phpcs:ignore WordPress.Security.EscapeOutput
	}
}
