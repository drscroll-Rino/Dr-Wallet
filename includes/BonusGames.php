<?php
/**
 * Bonus games in the shop (feature `bonus_games`, offers in BonusOffers): a free game line, price 0, in the same order.
 *
 * - Game page: says what comes free; for a "choose" offer the customer picks the free game (required).
 * - Cart (classic and blocks, through the cart item data): "Free game: ...", or "a surprise game" for random offers.
 * - Checkout (classic woocommerce_checkout_order_processed and Store API woocommerce_store_api_checkout_order_processed):
 *   fixed / chosen free games are added to the order (WooCommerce reduces their stock with the rest at payment); random
 *   offers are kept on the order and picked when it becomes Processing or Completed (after payment), then their stock
 *   is reduced. A cancelled order gives the stock back like any line.
 * Gift lines (buy as a gift), gift recipient orders and wallet top-ups never get free games.
 *
 * @package DrWallet
 */

namespace DrWallet;

use DrWallet\Codes\BuyAsGift;
use DrWallet\Codes\GiftPolicy;

final class BonusGames {

	const FIELD        = 'drw_bonus_choice';    // Game page select and cart item key.
	const ITEM_CHOICE  = '_drw_bonus_choice';   // Chosen free game on the bought line.
	const ITEM_FOR     = '_drw_bonus_for';      // On a free line: the bought line's item id.
	const ITEM_FOR_NAME = '_drw_bonus_for_name'; // On a free line: the bought game's name.
	const ITEM_OFFER   = '_drw_bonus_offer';    // On a free line: offer id.
	const ORDER_PENDING = '_drw_bonus_pending'; // Random free games still to pick: JSON list.

	/** @var array|null */
	private static $offers = null;
	/** @var array<int,array[]> */
	private static $cands = array();

	public function register(): void {
		// Always: an order paid after the last offer was switched off still gets the surprise game it was promised.
		add_action( 'woocommerce_order_status_processing', array( $this, 'reveal' ), 5, 2 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'reveal' ), 5, 2 );
		if ( ! BonusOffers::active() ) {
			return; // No enabled offer: nothing changes in the shop.
		}
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'product_box' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add' ), 10, 4 );
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'cart_item_data' ), 10, 3 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'show_in_cart' ), 10, 2 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'check_cart' ) );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'copy_choice' ), 10, 3 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_classic_order' ), 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'add_to_order' ), 20 );
		// Before wc_maybe_reduce_stock_levels (10): a line added here has its stock reduced with the others.
		add_filter( 'woocommerce_order_item_get_formatted_meta_data', array( $this, 'show_on_order' ), 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_url', array( $this, 'loop_url' ), 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', array( $this, 'loop_text' ), 10, 2 );
		add_filter( 'woocommerce_product_supports', array( $this, 'loop_ajax' ), 10, 3 );
	}

	/* ------------------------------------------------------------------ */
	/* Offers and free games                                               */
	/* ------------------------------------------------------------------ */

	/** Forget the offers and free games read in this request (after a save). */
	public static function flush(): void {
		self::$offers = null;
		self::$cands  = array();
	}

	private static function offers(): array {
		if ( null === self::$offers ) {
			self::$offers = BonusOffers::all();
		}
		return self::$offers;
	}

	private static function today(): string {
		return current_time( 'Y-m-d' );
	}

	/** The offer that covers a game (product or variation), or null. */
	public static function offerFor( int $productId, int $variationId ): ?array {
		if ( $productId <= 0 || empty( self::offers() ) ) {
			return null;
		}
		return BonusOffers::forProduct( self::offers(), $productId, $variationId, self::categories( $productId ), self::today() );
	}

	/** The offer shown on a game's page: its own, or the one of any of its variations. */
	/**
	 * @return array{0:array,1:int[]}|null The offer, and the variations it covers when it covers only some of them
	 *                                     (empty: the whole game).
	 */
	private static function offerForPage( $product ): ?array {
		$o = self::offerFor( (int) $product->get_id(), 0 );
		if ( null !== $o ) {
			return array( $o, array() );
		}
		$found = null;
		$only  = array();
		foreach ( (array) $product->get_children() as $vid ) {
			$v = self::offerFor( (int) $product->get_id(), (int) $vid );
			if ( null !== $v && ( null === $found || $v['id'] === $found['id'] ) ) {
				$found  = $v;
				$only[] = (int) $vid;
			}
		}
		return null === $found ? null : array( $found, $only );
	}

	/** @return int[] The product's categories and all their parents. */
	private static function categories( int $productId ): array {
		$out = array();
		foreach ( (array) wc_get_product_cat_ids( $productId ) as $id ) {
			$out[] = (int) $id;
			foreach ( get_ancestors( (int) $id, 'product_cat', 'taxonomy' ) as $parent ) {
				$out[] = (int) $parent;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The free games of an offer that can be sold now: published, purchasable, in stock (a variable game counts by its
	 * variations).
	 *
	 * @return array[] id, price, stock (null = not tracked), name.
	 */
	public static function candidates( array $offer ): array {
		$key = (int) $offer['id'] . ':' . md5( wp_json_encode( array( $offer['gift_products'], $offer['gift_categories'] ) ) );
		if ( isset( self::$cands[ $key ] ) ) {
			return self::$cands[ $key ];
		}
		$ids = $offer['gift_products'];
		if ( ! empty( $offer['gift_categories'] ) ) {
			$slugs = array();
			foreach ( $offer['gift_categories'] as $cid ) {
				$t = get_term( (int) $cid, 'product_cat' );
				if ( $t && ! is_wp_error( $t ) ) {
					$slugs[] = $t->slug;
				}
			}
			if ( ! empty( $slugs ) ) {
				$found = wc_get_products(
					array(
						'status'       => 'publish',
						'limit'        => 300,
						'category'     => $slugs,
						'stock_status' => 'instock',
						'return'       => 'ids',
					)
				);
				$ids = array_merge( $ids, array_map( 'intval', (array) $found ) );
			}
		}
		$out = array();
		foreach ( array_unique( $ids ) as $id ) {
			$p = wc_get_product( (int) $id );
			if ( ! $p ) {
				continue;
			}
			$list = $p->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', (array) $p->get_children() ) ) : array( $p );
			foreach ( $list as $v ) {
				$c = self::sellable( $v );
				if ( null !== $c ) {
					$out[ $c['id'] ] = $c;
				}
			}
		}
		return self::$cands[ $key ] = array_values( $out );
	}

	/** @return array|null id, price, stock, name — or null when the game cannot be given now. */
	private static function sellable( $p ): ?array {
		if ( ! $p || $p->is_type( 'variable' ) || ! $p->is_purchasable() || ! $p->is_in_stock() ) {
			return null;
		}
		$parent = $p->get_parent_id() ? wc_get_product( $p->get_parent_id() ) : $p;
		if ( ! $parent || 'publish' !== $parent->get_status() ) {
			return null;
		}
		$stock = $p->managing_stock() ? max( 0, (int) $p->get_stock_quantity() ) : null;
		if ( 0 === $stock && ! $p->backorders_allowed() ) {
			return null;
		}
		return array(
			'id'    => (int) $p->get_id(),
			'price' => (string) $p->get_price( 'edit' ),
			'stock' => $p->backorders_allowed() ? null : $stock,
			'name'  => wp_strip_all_tags( $p->get_name() ),
		);
	}

	/** @return array<int,int> Units of each product / variation already in the order (paid and free lines). */
	private static function inOrder( $order ): array {
		$out = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$id         = (int) $item->get_variation_id() ?: (int) $item->get_product_id();
			$out[ $id ] = ( $out[ $id ] ?? 0 ) + (int) $item->get_quantity();
		}
		return $out;
	}

	/** Candidates with the units this order already takes left out of their stock. */
	private static function minusOrder( array $cands, array $used ): array {
		foreach ( $cands as $i => $c ) {
			if ( null !== $c['stock'] ) {
				$cands[ $i ]['stock'] = max( 0, $c['stock'] - (int) ( $used[ $c['id'] ] ?? 0 ) );
			}
		}
		return $cands;
	}

	private static function isGiftCartItem( array $item ): bool {
		return isset( $item[ BuyAsGift::CART_KEY ] ) && GiftPolicy::isGift( $item[ BuyAsGift::CART_KEY ] );
	}

	/* ------------------------------------------------------------------ */
	/* Game page and cart                                                  */
	/* ------------------------------------------------------------------ */

	public function product_box(): void {
		global $product;
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return;
		}
		$page = self::offerForPage( $product );
		if ( null === $page ) {
			return;
		}
		list( $o, $only ) = $page;
		echo '<div class="drw-bonus" style="margin:0 0 1em;padding:.75em 1em;border:1px dashed currentColor;border-radius:8px">';
		echo '<strong>' . esc_html__( 'Free game with this game', 'dr-wallet' ) . '</strong><br />';
		if ( ! empty( $only ) ) { // Only some variations earn it: name them; the choice is checked when one of them is added.
			$names = array();
			foreach ( $only as $vid ) {
				$v = wc_get_product( $vid );
				if ( $v ) {
					$names[] = wp_strip_all_tags( wc_get_formatted_variation( $v, true, false, false ) );
				}
			}
			/* translators: %s: variation names. */
			echo '<small>' . esc_html( sprintf( __( 'Only with: %s', 'dr-wallet' ), implode( ', ', $names ) ) ) . '</small><br />';
		}
		switch ( $o['mode'] ) {
			case 'fixed':
				$p = wc_get_product( (int) ( $o['gift_products'][0] ?? 0 ) );
				/* translators: %s: free game name. */
				echo esc_html( sprintf( __( 'Get %s free with this game.', 'dr-wallet' ), $p ? wp_strip_all_tags( $p->get_name() ) : '' ) );
				break;
			case 'choose':
				$c = self::candidates( $o );
				if ( empty( $c ) ) {
					echo esc_html__( 'The free games of this offer are out of stock right now.', 'dr-wallet' );
					break;
				}
				echo '<label for="drw-bonus-choice">' . esc_html__( 'Choose your free game', 'dr-wallet' ) . '</label> ';
				echo '<select id="drw-bonus-choice" name="' . esc_attr( self::FIELD ) . '"' . ( empty( $only ) ? ' required' : '' ) . '><option value="">' . esc_html__( 'Choose…', 'dr-wallet' ) . '</option>';
				foreach ( $c as $g ) {
					echo '<option value="' . (int) $g['id'] . '">' . esc_html( $g['name'] ) . '</option>';
				}
				echo '</select>';
				break;
			case 'similar':
				echo esc_html__( 'Get a surprise free game close to this game\'s price. It is revealed after payment.', 'dr-wallet' );
				break;
			default:
				echo esc_html__( 'Get a surprise free game. It is revealed after payment.', 'dr-wallet' );
		}
		if ( $o['max'] > 1 ) {
			/* translators: %d: most free games per order. */
			echo '<br /><small>' . esc_html( sprintf( __( 'One free game per copy, up to %d per order.', 'dr-wallet' ), $o['max'] ) ) . '</small>';
		}
		echo '</div>';
	}

	/** The chosen free game of the add-to-cart request (game page form). */
	private static function postedChoice(): int {
		return isset( $_POST[ self::FIELD ] ) ? absint( wp_unslash( $_POST[ self::FIELD ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- WooCommerce's add-to-cart form carries no nonce.
	}

	private static function isCandidate( array $offer, int $id ): bool {
		foreach ( self::candidates( $offer ) as $c ) {
			if ( $c['id'] === $id ) {
				return true;
			}
		}
		return false;
	}

	/** A "choose" offer needs the free game picked on the game's page. */
	public function validate_add( $passed, $productId, $qty, $variationId = 0 ) {
		if ( ! $passed ) {
			return $passed;
		}
		$o = self::offerFor( (int) $productId, (int) $variationId );
		// Gift lines (buy as a gift) are added by their own handler without this filter, and never get a free game.
		if ( null === $o || 'choose' !== $o['mode'] ) {
			return $passed;
		}
		$choice = self::postedChoice();
		if ( $choice <= 0 ) {
			wc_add_notice( __( 'Choose your free game on the game\'s page first.', 'dr-wallet' ), 'error' );
			return false;
		}
		if ( ! self::isCandidate( $o, $choice ) ) {
			wc_add_notice( __( 'That free game is not available. Choose another one.', 'dr-wallet' ), 'error' );
			return false;
		}
		return $passed;
	}

	public function cart_item_data( $data, $productId, $variationId ) {
		$data   = is_array( $data ) ? $data : array();
		$choice = self::postedChoice();
		if ( $choice > 0 ) {
			$o = self::offerFor( (int) $productId, (int) $variationId );
			if ( null !== $o && 'choose' === $o['mode'] ) {
				$data[ self::FIELD ] = $choice; // Part of the cart item key: another choice is another line.
			}
		}
		return $data;
	}

	public function show_in_cart( $itemData, $cartItem ) {
		$itemData = is_array( $itemData ) ? $itemData : array();
		if ( ! is_array( $cartItem ) || self::isGiftCartItem( $cartItem ) ) {
			return $itemData;
		}
		$o = self::offerFor( (int) ( $cartItem['product_id'] ?? 0 ), (int) ( $cartItem['variation_id'] ?? 0 ) );
		if ( null === $o ) {
			return $itemData;
		}
		$n = min( max( 1, (int) ( $cartItem['quantity'] ?? 1 ) ), (int) $o['max'] );
		if ( 'fixed' === $o['mode'] ) {
			$p     = wc_get_product( (int) ( $o['gift_products'][0] ?? 0 ) );
			$value = $p ? wp_strip_all_tags( $p->get_name() ) : '';
		} elseif ( 'choose' === $o['mode'] ) {
			$p     = wc_get_product( (int) ( $cartItem[ self::FIELD ] ?? 0 ) );
			$value = $p ? wp_strip_all_tags( $p->get_name() ) : __( 'Not chosen', 'dr-wallet' );
		} else {
			$value = __( 'A surprise game, revealed after payment', 'dr-wallet' );
		}
		$itemData[] = array(
			'key'   => __( 'Free game', 'dr-wallet' ),
			'value' => $n > 1 ? $value . ' × ' . $n : $value,
		);
		return $itemData;
	}

	/** A chosen free game that ran out (or a game added without a choice) stops the checkout with a clear message. */
	public function check_cart(): void {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( self::isGiftCartItem( $item ) ) {
				continue;
			}
			$o = self::offerFor( (int) $item['product_id'], (int) $item['variation_id'] );
			if ( null === $o || 'choose' !== $o['mode'] ) {
				continue;
			}
			$choice = (int) ( $item[ self::FIELD ] ?? 0 );
			if ( $choice <= 0 || ! self::isCandidate( $o, $choice ) ) {
				$name = isset( $item['data'] ) && is_object( $item['data'] ) ? wp_strip_all_tags( $item['data']->get_name() ) : '';
				/* translators: %s: game name. */
				wc_add_notice( sprintf( __( 'Choose an available free game for %s: remove it from the cart and add it again from its page.', 'dr-wallet' ), $name ), 'error' );
			}
		}
	}

	public function copy_choice( $item, $cartKey, $values ): void {
		if ( is_array( $values ) && ! empty( $values[ self::FIELD ] ) && is_object( $item ) ) {
			$item->add_meta_data( self::ITEM_CHOICE, (int) $values[ self::FIELD ], true );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Order                                                               */
	/* ------------------------------------------------------------------ */

	public function on_classic_order( $orderId, $posted = array(), $order = null ): void {
		$order = is_object( $order ) ? $order : wc_get_order( (int) $orderId );
		if ( $order ) {
			$this->add_to_order( $order );
		}
	}

	private static function skipOrder( $order ): bool {
		return ! is_object( $order ) || BuyAsGift::isRecipientOrder( $order ) || $order->get_meta( Topup::META );
	}

	/**
	 * Add the fixed / chosen free games and keep the random ones for after payment. Safe to run again while the order
	 * waits for payment (a retried checkout): the free lines are rebuilt from the bought lines.
	 */
	public function add_to_order( $order ): void {
		if ( self::skipOrder( $order ) || ! $order->has_status( array( 'pending', 'failed', 'checkout-draft' ) ) ) {
			return;
		}
		foreach ( $order->get_items( 'line_item' ) as $id => $item ) {
			if ( '' !== (string) $item->get_meta( self::ITEM_FOR ) ) {
				$order->remove_item( $id );
			}
		}
		$order->delete_meta_data( self::ORDER_PENDING );
		$lines = array();
		$by    = array();
		$max   = array();
		foreach ( $order->get_items( 'line_item' ) as $id => $item ) {
			if ( '' !== (string) $item->get_meta( self::ITEM_FOR ) || ! empty( $item->get_meta( BuyAsGift::ITEM_META ) ) ) {
				continue;
			}
			$o = self::offerFor( (int) $item->get_product_id(), (int) $item->get_variation_id() );
			if ( null === $o ) {
				continue;
			}
			$lines[]             = array( 'key' => (string) $id, 'offer_id' => $o['id'], 'qty' => (int) $item->get_quantity() );
			$by[ (string) $id ]  = array( $item, $o );
			$max[ $o['id'] ]     = $o['max'];
		}
		$pending = array();
		$used    = self::inOrder( $order ); // Paid lines first: a free game never takes the stock they need.
		foreach ( BonusOffers::counts( $lines, $max ) as $key => $n ) {
			list( $item, $o ) = $by[ $key ];
			if ( 'fixed' === $o['mode'] || 'choose' === $o['mode'] ) {
				$gid = 'fixed' === $o['mode'] ? (int) ( $o['gift_products'][0] ?? 0 ) : (int) $item->get_meta( self::ITEM_CHOICE );
				$c   = null;
				foreach ( self::minusOrder( self::candidates( $o ), $used ) as $x ) {
					if ( $x['id'] === $gid ) {
						$c = $x;
					}
				}
				$give = null === $c ? 0 : ( null === $c['stock'] ? $n : min( $n, $c['stock'] ) );
				if ( $give > 0 ) {
					self::addLine( $order, $gid, $give, $item, $o );
					$used[ $gid ] = ( $used[ $gid ] ?? 0 ) + $give;
				}
				if ( $give < $n ) {
					/* translators: 1: number, 2: game name, 3: offer name. */
					$order->add_order_note( sprintf( __( '%1$d free game(s) for %2$s (offer "%3$s") not added: out of stock.', 'dr-wallet' ), $n - $give, $item->get_name(), $o['name'] ) );
				}
				continue;
			}
			$bought    = $item->get_product();
			$pending[] = array(
				'line'    => (int) $item->get_id(),
				'n'       => $n,
				'price'   => $bought ? (string) $bought->get_price( 'edit' ) : '0',
				'exclude' => array( (int) $item->get_product_id(), (int) $item->get_variation_id() ),
				'offer'   => $o,
			);
		}
		if ( ! empty( $pending ) ) {
			$order->update_meta_data( self::ORDER_PENDING, wp_json_encode( $pending ) );
		}
		$order->save();
	}

	private static function addLine( $order, int $productId, int $qty, $boughtItem, array $offer ): void {
		$p = wc_get_product( $productId );
		if ( ! $p ) {
			return;
		}
		$id   = $order->add_product( $p, $qty, array( 'subtotal' => 0, 'total' => 0 ) );
		$line = $id ? $order->get_item( $id ) : null;
		if ( ! $line ) {
			return;
		}
		$line->add_meta_data( self::ITEM_FOR, (int) $boughtItem->get_id(), true );
		$line->add_meta_data( self::ITEM_FOR_NAME, wp_strip_all_tags( $boughtItem->get_name() ), true );
		$line->add_meta_data( self::ITEM_OFFER, (int) $offer['id'], true );
		$line->save();
	}

	/** After payment: pick the random free games and add them. */
	public function reveal( $orderId, $order = null ): void {
		$order = is_object( $order ) ? $order : wc_get_order( (int) $orderId );
		if ( ! $order || self::skipOrder( $order ) ) {
			return;
		}
		$raw = (string) $order->get_meta( self::ORDER_PENDING );
		if ( '' === $raw ) {
			return;
		}
		// Claim first: a second status change (processing, then completed) finds nothing left to pick.
		$order->delete_meta_data( self::ORDER_PENDING );
		$order->save();
		$pending = json_decode( $raw, true );
		$added   = 0;
		$used    = self::inOrder( $order );
		foreach ( is_array( $pending ) ? $pending : array() as $p ) {
			$item = $order->get_item( (int) ( $p['line'] ?? 0 ) );
			$o    = BonusOffers::normalize( $p['offer'] ?? array() );
			$n    = max( 0, (int) ( $p['n'] ?? 0 ) );
			if ( ! $item || $n <= 0 ) {
				continue;
			}
			$pool = BonusOffers::eligible( $o, self::minusOrder( self::candidates( $o ), $used ), (array) ( $p['exclude'] ?? array() ), (string) ( $p['price'] ?? '0' ) );
			$ids  = BonusOffers::pick(
				$pool,
				$n,
				static function ( int $max ): int {
					return random_int( 0, max( 0, $max ) );
				}
			);
			foreach ( array_count_values( $ids ) as $gid => $qty ) {
				self::addLine( $order, (int) $gid, (int) $qty, $item, $o );
				$added             += (int) $qty;
				$used[ (int) $gid ] = ( $used[ (int) $gid ] ?? 0 ) + (int) $qty;
			}
			if ( count( $ids ) < $n ) {
				/* translators: 1: number, 2: game name, 3: offer name. */
				$order->add_order_note( sprintf( __( '%1$d free game(s) for %2$s (offer "%3$s") not added: no free game in range and in stock.', 'dr-wallet' ), $n - count( $ids ), $item->get_name(), $o['name'] ) );
			}
		}
		if ( $added > 0 ) {
			/* translators: %d: number of free games. */
			$order->add_order_note( sprintf( __( '%d surprise free game(s) added after payment.', 'dr-wallet' ), $added ) );
			$order->save();
			// The order's stock was already reduced (e.g. on hold first): reduce the new lines too (others are skipped).
			if ( $order->get_data_store()->get_stock_reduced( $order->get_id() ) && function_exists( 'wc_reduce_stock_levels' ) ) {
				wc_reduce_stock_levels( $order );
			}
		}
	}

	public function show_on_order( $meta, $item ) {
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
			return $meta;
		}
		$for = (string) $item->get_meta( self::ITEM_FOR_NAME );
		if ( '' === $for && '' === (string) $item->get_meta( self::ITEM_FOR ) ) {
			return $meta;
		}
		$meta   = is_array( $meta ) ? $meta : array();
		$meta[] = (object) array(
			'key'           => 'drw_bonus',
			'value'         => $for,
			'display_key'   => __( 'Free game with', 'dr-wallet' ),
			'display_value' => esc_html( $for ),
		);
		return $meta;
	}

	/* ------------------------------------------------------------------ */
	/* Shop lists: a "choose" game opens its page                          */
	/* ------------------------------------------------------------------ */

	private static function needsChoice( $product ): bool {
		if ( ! is_object( $product ) || ! method_exists( $product, 'is_type' ) || ! $product->is_type( 'simple' ) ) {
			return false;
		}
		$o = self::offerFor( (int) $product->get_id(), 0 );
		return null !== $o && 'choose' === $o['mode'];
	}

	public function loop_url( $url, $product ) {
		return self::needsChoice( $product ) ? $product->get_permalink() : $url;
	}

	public function loop_text( $text, $product ) {
		return self::needsChoice( $product ) ? __( 'Choose your free game', 'dr-wallet' ) : $text;
	}

	public function loop_ajax( $supports, $feature, $product ) {
		return 'ajax_add_to_cart' === $feature && self::needsChoice( $product ) ? false : $supports;
	}
}
