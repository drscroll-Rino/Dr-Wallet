<?php
/**
 * Dr Wallet > Bonus games: buy a game, get a free game (feature `bonus_games`).
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\BonusOfferStore;
use DrWallet\BonusOffers;
use DrWallet\NotAuthorized;

class BonusOffersAdmin {

	const CAP = 'manage_woocommerce';

	public function register(): void {
		foreach ( array( 'save', 'toggle', 'delete' ) as $a ) {
			add_action( 'admin_post_dr_wallet_bonus_' . $a, array( $this, 'handle_' . $a ) );
		}
	}

	private function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => Admin::SLUG, 'tab' => 'bonus' ), $args ), admin_url( 'admin.php' ) );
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

	/** @return string Translated message of a BonusOffers::validate() error. */
	private function tr( string $m ): string {
		$map = array(
			'Give the offer a name.'                                          => __( 'Give the offer a name.', 'dr-wallet' ),
			'Choose at least one game or category that earns the free game.'  => __( 'Choose at least one game or category that earns the free game.', 'dr-wallet' ),
			'Choose how the free game is given.'                              => __( 'Choose how the free game is given.', 'dr-wallet' ),
			'Choose exactly one free game.'                                   => __( 'Choose exactly one free game.', 'dr-wallet' ),
			'Choose the free games (games or categories).'                    => __( 'Choose the free games (games or categories).', 'dr-wallet' ),
			'Give the customer at least two free games to choose from.'       => __( 'Give the customer at least two free games to choose from.', 'dr-wallet' ),
			'The price range must be a whole number from 1 to 100.'           => __( 'The price range must be a whole number from 1 to 100.', 'dr-wallet' ),
			'Free games per order must be a whole number from 1 to 50.'       => __( 'Free games per order must be a whole number from 1 to 50.', 'dr-wallet' ),
			'Enter a valid last day (YYYY-MM-DD).'                            => __( 'Enter a valid last day (YYYY-MM-DD).', 'dr-wallet' ),
			'The last day cannot be in the past.'                             => __( 'The last day cannot be in the past.', 'dr-wallet' ),
			'Offer not found.'                                                => __( 'Offer not found.', 'dr-wallet' ),
			'The fixed free game must be a game or one variation, not a variable game.' => __( 'The fixed free game must be a game or one variation, not a variable game.', 'dr-wallet' ),
			'Too many offers.'                                                => __( 'Too many offers.', 'dr-wallet' ),
		);
		return isset( $map[ $m ] ) ? $map[ $m ] : $m;
	}

	public function handle_save(): void {
		$this->guard( 'dr_wallet_bonus_save' );
		// phpcs:disable WordPress.Security.NonceVerification -- verified in guard().
		$ids = static function ( string $k ): array {
			return isset( $_POST[ $k ] ) && is_array( $_POST[ $k ] ) ? array_map( 'absint', wp_unslash( $_POST[ $k ] ) ) : array();
		};
		$in = array(
			'id'              => isset( $_POST['offer_id'] ) ? absint( $_POST['offer_id'] ) : 0,
			'name'            => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'enabled'         => ! empty( $_POST['enabled'] ),
			'products'        => $ids( 'products' ),
			'categories'      => $ids( 'categories' ),
			'mode'            => isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'fixed',
			'gift_products'   => $ids( 'gift_products' ),
			'gift_categories' => $ids( 'gift_categories' ),
			'percent'         => isset( $_POST['percent'] ) ? sanitize_text_field( wp_unslash( $_POST['percent'] ) ) : '20',
			'max'             => isset( $_POST['max'] ) ? sanitize_text_field( wp_unslash( $_POST['max'] ) ) : '1',
			'until'           => isset( $_POST['until'] ) ? sanitize_text_field( wp_unslash( $_POST['until'] ) ) : '',
		);
		if ( 'fixed' === $in['mode'] ) { // The fixed game has its own single select.
			$one                 = isset( $_POST['gift_products_fixed'] ) ? absint( wp_unslash( $_POST['gift_products_fixed'] ) ) : 0;
			$in['gift_products'] = $one > 0 ? array( $one ) : array();
		}
		// phpcs:enable
		try {
			$res = BonusOfferStore::save( get_current_user_id(), $in );
		} catch ( NotAuthorized $e ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		if ( ! empty( $res['errors'] ) ) {
			set_transient( 'dr_wallet_bonus_form_' . get_current_user_id(), $in, 300 );
			$this->go( 'error', __( 'The offer was NOT saved.', 'dr-wallet' ) . ' ' . implode( ' ', array_map( array( $this, 'tr' ), $res['errors'] ) ), array( 'view' => 'edit', 'id' => $in['id'] ) );
		}
		$this->go( 'success', __( 'Offer saved.', 'dr-wallet' ) );
	}

	public function handle_toggle(): void {
		$id = isset( $_POST['offer_id'] ) ? absint( $_POST['offer_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce embeds the id; verified next.
		$this->guard( 'dr_wallet_bonus_toggle_' . $id );
		$on = ! empty( $_POST['enable'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$r  = BonusOfferStore::setEnabled( get_current_user_id(), $id, $on );
		$this->go( null === $r ? 'error' : 'success', null === $r ? __( 'Offer not found.', 'dr-wallet' ) : ( $on ? __( 'Offer enabled.', 'dr-wallet' ) : __( 'Offer disabled.', 'dr-wallet' ) ) );
	}

	public function handle_delete(): void {
		$id = isset( $_POST['offer_id'] ) ? absint( $_POST['offer_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce embeds the id; verified next.
		$this->guard( 'dr_wallet_bonus_delete_' . $id );
		$ok = BonusOfferStore::delete( get_current_user_id(), $id );
		$this->go( $ok ? 'success' : 'error', $ok ? __( 'Offer deleted.', 'dr-wallet' ) : __( 'Offer not found.', 'dr-wallet' ) );
	}

	/** @return string[] mode => label. */
	private static function modes(): array {
		return array(
			'fixed'   => __( 'A fixed free game', 'dr-wallet' ),
			'choose'  => __( 'The customer chooses from a list', 'dr-wallet' ),
			'random'  => __( 'A random game from a list (after payment)', 'dr-wallet' ),
			'similar' => __( 'A random game close in price (after payment)', 'dr-wallet' ),
		);
	}

	public function render(): void {
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'edit' === $view ) {
			$this->form( isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0 ); // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		echo '<div class="drw-card"><h2>' . esc_html__( 'Bonus games', 'dr-wallet' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Buy a game, get a free game in the same order (price 0). The free game can be fixed, chosen by the customer on the game\'s page, or picked at random after payment: from a list, or close to the bought game\'s price (never above it). When a game is in several offers, the oldest offer counts. Gift purchases get no free game.', 'dr-wallet' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( $this->url( array( 'view' => 'edit' ) ) ) . '">' . esc_html__( 'Add an offer', 'dr-wallet' ) . '</a></p>';
		$offers = BonusOffers::all();
		if ( empty( $offers ) ) {
			echo '<p>' . esc_html__( 'No offers yet.', 'dr-wallet' ) . '</p></div>';
			return;
		}
		$modes = self::modes();
		echo '<table class="widefat striped drw-table"><thead><tr><th>' . esc_html__( 'Name', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Games that earn it', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Free game', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Per order', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Ends', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Status', 'dr-wallet' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $offers as $r ) {
			/* translators: 1: number of products, 2: number of categories. */
			$scope = sprintf( __( '%1$d products, %2$d categories', 'dr-wallet' ), count( $r['products'] ), count( $r['categories'] ) );
			$gift  = $modes[ $r['mode'] ];
			if ( 'fixed' === $r['mode'] ) {
				$gift .= ': ' . ProductPicker::productLabel( (int) ( $r['gift_products'][0] ?? 0 ) );
			} else {
				/* translators: 1: number of products, 2: number of categories. */
				$gift .= ' · ' . sprintf( __( '%1$d products, %2$d categories', 'dr-wallet' ), count( $r['gift_products'] ), count( $r['gift_categories'] ) );
			}
			if ( 'similar' === $r['mode'] ) {
				/* translators: %d: percent. */
				$gift .= ' · ' . sprintf( __( 'up to %d%% cheaper', 'dr-wallet' ), $r['percent'] );
			}
			echo '<tr><td><a href="' . esc_url( $this->url( array( 'view' => 'edit', 'id' => $r['id'] ) ) ) . '">' . esc_html( $r['name'] ) . '</a></td><td>' . esc_html( $scope ) . '</td><td>' . esc_html( $gift ) . '</td><td>' . (int) $r['max'] . '</td><td>' . esc_html( '' === $r['until'] ? __( 'Never', 'dr-wallet' ) : $r['until'] ) . '</td><td>' . esc_html( $r['enabled'] ? __( 'Enabled', 'dr-wallet' ) : __( 'Disabled', 'dr-wallet' ) ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
			wp_nonce_field( 'dr_wallet_bonus_toggle_' . $r['id'] );
			echo '<input type="hidden" name="action" value="dr_wallet_bonus_toggle" /><input type="hidden" name="offer_id" value="' . (int) $r['id'] . '" /><input type="hidden" name="enable" value="' . ( $r['enabled'] ? '' : '1' ) . '" /><button class="button">' . esc_html( $r['enabled'] ? __( 'Disable', 'dr-wallet' ) : __( 'Enable', 'dr-wallet' ) ) . '</button></form> ';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" onsubmit="return confirm(this.getAttribute(\'data-ask\'))" data-ask="' . esc_attr__( 'Delete this offer?', 'dr-wallet' ) . '">';
			wp_nonce_field( 'dr_wallet_bonus_delete_' . $r['id'] );
			echo '<input type="hidden" name="action" value="dr_wallet_bonus_delete" /><input type="hidden" name="offer_id" value="' . (int) $r['id'] . '" /><button class="button button-link-delete">' . esc_html__( 'Delete', 'dr-wallet' ) . '</button></form>';
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private function form( int $id ): void {
		$old = get_transient( 'dr_wallet_bonus_form_' . get_current_user_id() );
		delete_transient( 'dr_wallet_bonus_form_' . get_current_user_id() );
		$r = is_array( $old ) ? BonusOffers::normalize( $old ) : ( $id > 0 ? BonusOfferStore::get( $id ) : null );
		if ( $id > 0 && null === $r ) {
			echo '<p>' . esc_html__( 'Offer not found.', 'dr-wallet' ) . '</p>';
			return;
		}
		$r = null === $r ? BonusOffers::normalize( array( 'enabled' => true ) ) : $r;
		if ( is_array( $old ) ) { // Keep what was typed, even when it was invalid.
			$r['percent'] = (string) $old['percent'];
			$r['max']     = (string) $old['max'];
			$r['until']   = (string) $old['until'];
		}
		$row = static function ( string $label, string $html, string $help = '', string $modes = '' ) {
			echo '<div class="drw-row"' . ( '' !== $modes ? ' data-drw-modes="' . esc_attr( $modes ) . '"' : '' ) . '><label>' . esc_html( $label ) . '</label><div>' . $html . ( '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped below.
		};
		echo '<div class="drw-card"><h2>' . esc_html( $id > 0 ? __( 'Edit offer', 'dr-wallet' ) : __( 'Add an offer', 'dr-wallet' ) ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="drw-form" novalidate id="drw-bonus-form" novalidate>'; // Hidden rows must never block the save; the server checks every field.
		wp_nonce_field( 'dr_wallet_bonus_save' );
		echo '<input type="hidden" name="action" value="dr_wallet_bonus_save" /><input type="hidden" name="offer_id" value="' . (int) $id . '" />';
		$row( __( 'Name', 'dr-wallet' ), '<input type="text" name="name" value="' . esc_attr( $r['name'] ) . '" />', __( 'For you; customers do not see it.', 'dr-wallet' ) );
		$row( __( 'Enabled', 'dr-wallet' ), '<label><input type="checkbox" name="enabled" value="1"' . checked( $r['enabled'], true, false ) . ' /> ' . esc_html__( 'This offer gives free games', 'dr-wallet' ) . '</label>' );
		echo '<h3>' . esc_html__( 'Buy', 'dr-wallet' ) . '</h3>';
		$row( __( 'Games', 'dr-wallet' ), ProductPicker::productsSelect( 'products', $r['products'], true ), __( 'Search by name or SKU (3 letters); tick as many as you need. A variable product covers all its variations; pick a variation to cover only it.', 'dr-wallet' ) );
		$row( __( 'Categories', 'dr-wallet' ), ProductPicker::categoriesSelect( 'categories', $r['categories'] ), __( 'Sub-categories are included.', 'dr-wallet' ) );
		echo '<h3>' . esc_html__( 'Get', 'dr-wallet' ) . '</h3>';
		$sel = '<select name="mode" id="drw-bonus-mode">';
		foreach ( self::modes() as $k => $label ) {
			$sel .= '<option value="' . esc_attr( $k ) . '"' . selected( $r['mode'], $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$sel .= '</select>';
		$row( __( 'Free game', 'dr-wallet' ), $sel, __( 'Random games are picked when the order is paid (Processing or Completed); the customer sees "a surprise game" until then.', 'dr-wallet' ) );
		$row( __( 'The free game', 'dr-wallet' ), ProductPicker::productsSelect( 'gift_products_fixed', array_slice( $r['gift_products'], 0, 1 ), false ), '', 'fixed' );
		$row( __( 'Free games', 'dr-wallet' ), ProductPicker::productsSelect( 'gift_products', 'fixed' === $r['mode'] ? array() : $r['gift_products'], true ), __( 'Only games in stock are offered or picked.', 'dr-wallet' ), 'choose random similar' );
		$row( __( 'Free game categories', 'dr-wallet' ), ProductPicker::categoriesSelect( 'gift_categories', $r['gift_categories'] ), __( 'Every game in these categories (and their sub-categories) can be the free game.', 'dr-wallet' ), 'choose random similar' );
		$row( __( 'Price range (%)', 'dr-wallet' ), '<input type="number" min="1" max="100" name="percent" value="' . esc_attr( (string) $r['percent'] ) . '" />', __( 'The free game costs between this percent less than the bought game and the bought game\'s price (never more). Example: 20 with a game of 100 gives a free game from 80 to 100.', 'dr-wallet' ), 'similar' );
		$row( __( 'Free games per order', 'dr-wallet' ), '<input type="number" min="1" max="50" name="max" value="' . esc_attr( (string) $r['max'] ) . '" />', __( 'One free game per copy bought, up to this number in one order.', 'dr-wallet' ) );
		$row( __( 'Last day (empty = none)', 'dr-wallet' ), '<input type="date" name="until" value="' . esc_attr( (string) $r['until'] ) . '" />', __( 'Orders placed after this day get no free game from this offer.', 'dr-wallet' ) );
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'dr-wallet' ) . '</button> <a class="button" href="' . esc_url( $this->url() ) . '">' . esc_html__( 'Back', 'dr-wallet' ) . '</a></p></form></div>';
		// Show the rows of the chosen mode; the fixed game travels as gift_products.
		echo "<script>(function(){var f=document.getElementById('drw-bonus-form'),m=document.getElementById('drw-bonus-mode');if(!f||!m)return;function s(){[].forEach.call(f.querySelectorAll('[data-drw-modes]'),function(r){r.style.display=(' '+r.getAttribute('data-drw-modes')+' ').indexOf(' '+m.value+' ')>=0?'':'none';});}m.addEventListener('change',s);s();})();</script>"; // phpcs:ignore WordPress.Security.EscapeOutput
	}
}
