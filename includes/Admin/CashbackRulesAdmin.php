<?php
/**
 * Dr Wallet > Cashback rules: cashback for chosen products / categories (feature `cashback_rules`).
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\CashbackRuleStore;
use DrWallet\CashbackRules;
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
		);
		return isset( $map[ $m ] ) ? $map[ $m ] : $m;
	}

	public function handle_save(): void {
		$this->guard( 'dr_wallet_cbrule_save' );
		// phpcs:disable WordPress.Security.NonceVerification -- verified in guard().
		$in = array(
			'id'         => isset( $_POST['rule_id'] ) ? absint( $_POST['rule_id'] ) : 0,
			'name'       => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'enabled'    => ! empty( $_POST['enabled'] ),
			'products'   => isset( $_POST['products'] ) && is_array( $_POST['products'] ) ? array_map( 'absint', wp_unslash( $_POST['products'] ) ) : array(),
			'categories' => isset( $_POST['categories'] ) && is_array( $_POST['categories'] ) ? array_map( 'absint', wp_unslash( $_POST['categories'] ) ) : array(),
			'kind'       => isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : 'percent',
			'value'      => isset( $_POST['value'] ) ? sanitize_text_field( wp_unslash( $_POST['value'] ) ) : '',
			'max'        => isset( $_POST['max'] ) ? sanitize_text_field( wp_unslash( $_POST['max'] ) ) : '0',
			'days'       => isset( $_POST['days'] ) ? sanitize_text_field( wp_unslash( $_POST['days'] ) ) : '0',
			'until'      => isset( $_POST['until'] ) ? sanitize_text_field( wp_unslash( $_POST['until'] ) ) : '',
		);
		// phpcs:enable
		try {
			$res = CashbackRuleStore::save( get_current_user_id(), $in );
		} catch ( NotAuthorized $e ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		if ( ! empty( $res['errors'] ) ) {
			set_transient( 'dr_wallet_cbrule_form_' . get_current_user_id(), $in, 300 );
			$this->go( 'error', __( 'The cashback rule was NOT saved.', 'dr-wallet' ) . ' ' . implode( ' ', array_map( array( $this, 'tr' ), $res['errors'] ) ), array( 'view' => 'edit', 'id' => $in['id'] ) );
		}
		$this->go( 'success', __( 'Cashback rule saved.', 'dr-wallet' ) );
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
		echo '<div class="drw-card"><h2>' . esc_html__( 'Cashback rules', 'dr-wallet' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Cashback for chosen products or categories, given when the order is completed. Each product in an order gets the rule that pays the most for it; the general cashback (Settings) pays on everything else. A rule ends at the earlier of its days after the order and its last day.', 'dr-wallet' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( $this->url( array( 'view' => 'edit' ) ) ) . '">' . esc_html__( 'Add a cashback rule', 'dr-wallet' ) . '</a></p>';
		$rules = CashbackRules::all();
		if ( empty( $rules ) ) {
			echo '<p>' . esc_html__( 'No cashback rules yet.', 'dr-wallet' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped drw-table"><thead><tr><th>' . esc_html__( 'Name', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Products / categories', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Cashback', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Ends', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Status', 'dr-wallet' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rules as $r ) {
			/* translators: 1: number of products, 2: number of categories. */
			$scope = sprintf( __( '%1$d products, %2$d categories', 'dr-wallet' ), count( $r['products'] ), count( $r['categories'] ) );
			$value = 'percent' === $r['kind'] ? $r['value'] . '%' : $r['value'] . ' ' . __( 'per unit', 'dr-wallet' );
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
			echo '<tr><td><a href="' . esc_url( $this->url( array( 'view' => 'edit', 'id' => $r['id'] ) ) ) . '">' . esc_html( $r['name'] ) . '</a></td><td>' . esc_html( $scope ) . '</td><td>' . esc_html( $value ) . '</td><td>' . esc_html( empty( $ends ) ? __( 'Never', 'dr-wallet' ) : implode( ', ', $ends ) ) . '</td><td>' . esc_html( $r['enabled'] ? __( 'Enabled', 'dr-wallet' ) : __( 'Disabled', 'dr-wallet' ) ) . '</td><td>';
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

	private function form( int $id ): void {
		$old = get_transient( 'dr_wallet_cbrule_form_' . get_current_user_id() );
		delete_transient( 'dr_wallet_cbrule_form_' . get_current_user_id() );
		$r = is_array( $old ) ? CashbackRules::normalize( $old ) : ( $id > 0 ? CashbackRuleStore::get( $id ) : null );
		if ( $id > 0 && null === $r ) {
			echo '<p>' . esc_html__( 'Rule not found.', 'dr-wallet' ) . '</p>';
			return;
		}
		$r = null === $r ? CashbackRules::normalize( array( 'enabled' => true, 'value' => '' ) ) : $r;
		if ( is_array( $old ) ) { // Keep what was typed, even when it was invalid.
			$r['value'] = (string) $old['value'];
			$r['max']   = (string) $old['max'];
			$r['days']  = (string) $old['days'];
			$r['until'] = (string) $old['until'];
		}
		$row = static function ( string $label, string $html, string $help = '' ) {
			echo '<div class="drw-row"><label>' . esc_html( $label ) . '</label><div>' . $html . ( '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped below.
		};
		echo '<div class="drw-card"><h2>' . esc_html( $id > 0 ? __( 'Edit cashback rule', 'dr-wallet' ) : __( 'Add a cashback rule', 'dr-wallet' ) ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-form">';
		wp_nonce_field( 'dr_wallet_cbrule_save' );
		echo '<input type="hidden" name="action" value="dr_wallet_cbrule_save" /><input type="hidden" name="rule_id" value="' . (int) $id . '" />';
		$row( __( 'Name', 'dr-wallet' ), '<input type="text" name="name" value="' . esc_attr( $r['name'] ) . '" />', __( 'For you; customers see it in their wallet history.', 'dr-wallet' ) );
		$row( __( 'Enabled', 'dr-wallet' ), '<label><input type="checkbox" name="enabled" value="1"' . checked( $r['enabled'], true, false ) . ' /> ' . esc_html__( 'This rule gives cashback', 'dr-wallet' ) . '</label>' );
		$row( __( 'Products', 'dr-wallet' ), ProductPicker::productsSelect( 'products', $r['products'], true ), __( 'Search by name or SKU (3 letters); tick as many as you need. A variable product covers all its variations; pick a variation to cover only it.', 'dr-wallet' ) );
		$row( __( 'Categories', 'dr-wallet' ), ProductPicker::categoriesSelect( 'categories', $r['categories'] ), __( 'Sub-categories are included.', 'dr-wallet' ) );
		$kind = '<select name="kind"><option value="percent"' . selected( $r['kind'], 'percent', false ) . '>' . esc_html__( 'Percent of the product price', 'dr-wallet' ) . '</option><option value="fixed"' . selected( $r['kind'], 'fixed', false ) . '>' . esc_html__( 'Fixed amount per unit', 'dr-wallet' ) . '</option></select>';
		$row( __( 'Cashback type', 'dr-wallet' ), $kind );
		$row( __( 'Cashback value', 'dr-wallet' ), '<input type="text" inputmode="decimal" name="value" value="' . esc_attr( in_array( (string) $r['value'], array( '0', '0.00' ), true ) ? '' : (string) $r['value'] ) . '" />', __( 'Percent: 0-100. Fixed: in the order currency.', 'dr-wallet' ) );
		$row( __( 'Cashback cap per order (0 = none)', 'dr-wallet' ), '<input type="text" inputmode="decimal" name="max" value="' . esc_attr( (string) $r['max'] ) . '" />' );
		$row( __( 'Days after the order (0 = no limit)', 'dr-wallet' ), '<input type="number" min="0" max="3650" name="days" value="' . esc_attr( (string) $r['days'] ) . '" />', __( 'The cashback can be used for this many days from the order date.', 'dr-wallet' ) );
		$row( __( 'Last day (empty = none)', 'dr-wallet' ), '<input type="date" name="until" value="' . esc_attr( (string) $r['until'] ) . '" />', __( 'After this day the cashback cannot be used, even if its days after the order are not over. Orders completed after it get no cashback from this rule.', 'dr-wallet' ) );
		/* translators: %s: currency codes. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Amounts are in the currency of each order (%s).', 'dr-wallet' ), implode( ', ', Currency::all() ) ) ) . '</p>';
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'dr-wallet' ) . '</button> <a class="button" href="' . esc_url( $this->url() ) . '">' . esc_html__( 'Back', 'dr-wallet' ) . '</a></p></form></div>';
	}
}
