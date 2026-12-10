<?php
/**
 * The one product picker of the admin screens (rules, codes, balance scope): "Applies to" chooses the type (whole cart,
 * categories, products, groups); categories and products are search boxes with multi-select; a picked variable product
 * opens a box listing all its variations (no tick = the whole product); groups are named blocks built the same way.
 *
 * Posted field names and their parsing: PickerInput (pure). Behaviour: assets/picker.js. Matching: ProductScope.
 *
 * NOT unit-tested (needs WordPress); the logic it relies on lives in PickerInput / ProductScope.
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\ProductScope;

final class ProductPicker {

	const CAP    = 'manage_woocommerce';
	const NONCE  = 'dr_wallet_product_variations';
	const ACTION = 'dr_wallet_product_variations';

	/** @var array<int,string>|null term id => "Parent › Child" */
	private static $cats = null;

	public static function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'ajax' ) );
	}

	/** AJAX: the variations of one variable product for its box. Capability first, then nonce, then input. */
	public static function ajax(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::NONCE, 'nonce' );
		$id   = isset( $_GET['product_id'] ) ? absint( $_GET['product_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- verified above.
		$list = $id > 0 ? self::variations( $id ) : null;
		wp_send_json_success( array( 'variable' => null !== $list, 'variations' => null === $list ? array() : $list ) );
	}

	/**
	 * Every variation of a variable product (out of stock included), or null when the product is not variable.
	 *
	 * @return array[]|null Each: PickerInput::variationItem().
	 */
	public static function variations( int $productId ): ?array {
		$p = function_exists( 'wc_get_product' ) ? wc_get_product( $productId ) : false;
		if ( ! $p || ! $p->is_type( 'variable' ) ) {
			return null;
		}
		$out = array();
		foreach ( $p->get_children() as $vid ) {
			$v = wc_get_product( (int) $vid );
			if ( ! $v ) {
				continue;
			}
			$attrs = html_entity_decode( wp_strip_all_tags( (string) wc_get_formatted_variation( $v, true, true, false ) ), ENT_QUOTES, 'UTF-8' );
			$out[] = PickerInput::variationItem( (int) $vid, $attrs, (string) $v->get_sku( 'edit' ), ! $v->is_in_stock() );
		}
		return $out;
	}

	/** Same text WooCommerce shows in its product search (name, variation attributes, SKU when there is one). */
	public static function productLabel( int $id ): string {
		$p = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : false;
		return $p ? rawurldecode( wp_strip_all_tags( $p->get_formatted_name() ) ) : '#' . $id;
	}

	/**
	 * A product search select (products AND variations, out of stock included, SKU shown by WooCommerce).
	 *
	 * @param int[] $ids Selected ids.
	 */
	public static function productsSelect( string $name, array $ids, bool $multiple, string $extra = '' ): string {
		// Multiple: the list stays open after a pick (data-close-on-select), so several products are ticked in one search.
		$out = '<select class="wc-product-search" ' . ( $multiple ? 'multiple="multiple" data-close-on-select="false" name="' . esc_attr( $name ) . '[]"' : 'name="' . esc_attr( $name ) . '" data-allow_clear="true"' )
			. ' data-placeholder="' . esc_attr__( 'Search products or variations…', 'dr-wallet' ) . '" data-action="woocommerce_json_search_products_and_variations"' . $extra . '>';
		if ( ! $multiple ) {
			$out .= '<option value=""></option>';
		}
		foreach ( $ids as $id ) {
			$out .= '<option value="' . (int) $id . '" selected="selected">' . esc_html( self::productLabel( (int) $id ) ) . '</option>';
		}
		return $out . '</select>';
	}

	/**
	 * The whole picker.
	 *
	 * @param string $p      Field prefix (see PickerInput).
	 * @param string $target Current target value.
	 * @param array  $state  PickerInput::state().
	 * @param array  $o      target_name, targets (value => [label, pane: ''|category|product|group]), label, help,
	 *                       after_target (escaped HTML), groups (bool).
	 */
	public static function render( string $p, string $target, array $state, array $o ): string {
		$targets = isset( $o['targets'] ) ? $o['targets'] : array();
		$name    = isset( $o['target_name'] ) ? (string) $o['target_name'] : $p . '_target';
		$scope   = isset( $state['scope'] ) ? ProductScope::parse( $state['scope'] ) : ProductScope::none();
		$pane    = isset( $targets[ $target ] ) ? (string) $targets[ $target ][1] : '';

		$out  = '<div class="drw-picker" data-drw-picker data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '"'
			. ' data-hint="' . esc_attr__( 'No variation ticked = the whole product (all its variations).', 'dr-wallet' ) . '"'
			. ' data-sku="' . esc_attr__( 'SKU:', 'dr-wallet' ) . '" data-oos="' . esc_attr__( 'Out of stock', 'dr-wallet' ) . '" data-loading="' . esc_attr__( 'Loading variations…', 'dr-wallet' ) . '">';
		$out .= '<div class="drw-row"><label>' . esc_html( isset( $o['label'] ) ? $o['label'] : __( 'Applies to', 'dr-wallet' ) ) . '</label><div>';
		$sel  = '<select name="' . esc_attr( $name ) . '" data-drw-target>';
		foreach ( $targets as $val => $def ) {
			$sel .= '<option value="' . esc_attr( (string) $val ) . '" data-pane="' . esc_attr( (string) $def[1] ) . '"' . selected( $target, (string) $val, false ) . '>' . esc_html( $def[0] ) . '</option>';
		}
		$sel .= '</select>';
		$out .= isset( $o['after_target'] ) && '' !== $o['after_target'] ? '<div class="drw-pair">' . $sel . $o['after_target'] . '</div>' : $sel;
		if ( ! empty( $o['help'] ) ) {
			$out .= '<p class="description">' . esc_html( $o['help'] ) . '</p>';
		}
		$out .= '</div></div>';

		$row = static function ( string $kind, string $label, string $body, string $help = '' ) use ( $pane ): string {
			return '<div class="drw-row' . ( $kind === $pane ? '' : ' drw-hidden' ) . '" data-drw-pane="' . esc_attr( $kind ) . '"><label>' . esc_html( $label ) . '</label><div>' . $body
				. ( '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</div></div>';
		};
		$kinds = array();
		foreach ( $targets as $def ) {
			$kinds[ (string) $def[1] ] = true;
		}
		if ( isset( $kinds['category'] ) ) {
			$out .= $row( 'category', __( 'Categories', 'dr-wallet' ), self::categoriesSelect( $p . '_categories', $scope['categories'] ), __( 'All categories are listed, also those without products. A category covers the products in it.', 'dr-wallet' ) );
		}
		if ( isset( $kinds['product'] ) ) {
			$out .= $row( 'product', __( 'Products', 'dr-wallet' ), self::prodPick( $p . '_products', $p . '_var', $scope ), __( 'Search by name or SKU; variations and out-of-stock products are included. A variable product opens a box with its variations: tick some to limit it to them.', 'dr-wallet' ) );
		}
		if ( isset( $kinds['group'] ) && ! empty( $o['groups'] ) ) {
			$out .= $row( 'group', __( 'Product groups', 'dr-wallet' ), self::groups( $p, isset( $state['groups'] ) ? $state['groups'] : array() ), __( 'Each group has a unique name and its categories, products and variations. Every group listed here applies.', 'dr-wallet' ) );
		}
		return $out . '</div>';
	}

	/**
	 * Repeated rows (groups, bundle products, sample cart): the first row and every filled row are shown, the rest are
	 * hidden until "Add" is clicked.
	 *
	 * @param string[] $items Row HTML (escaped).
	 * @param bool[]   $filled Same keys: row has a value.
	 */
	public static function repeat( array $items, array $filled, string $addLabel, string $class = 'drw-groups' ): string {
		$out = '<div class="' . esc_attr( $class ) . '" data-drw-repeat>';
		foreach ( $items as $i => $html ) {
			$show = 0 === $i || ! empty( $filled[ $i ] );
			$out .= '<div class="drw-repeat-item' . ( $show ? '' : ' drw-hidden' ) . '" data-drw-repeat-item>' . $html . '</div>';
		}
		return $out . '<button type="button" class="button drw-hidden" data-drw-repeat-add>' . esc_html( $addLabel ) . '</button></div>';
	}

	/** @param array<int,array{0:string,1:array}> $groups */
	private static function groups( string $p, array $groups ): string {
		$items  = array();
		$filled = array();
		for ( $i = 0; $i < PickerInput::MAX_GROUPS; $i++ ) {
			$name = isset( $groups[ $i ] ) ? (string) $groups[ $i ][0] : '';
			$def  = isset( $groups[ $i ] ) ? ProductScope::parse( $groups[ $i ][1] ) : ProductScope::none();
			$filled[ $i ] = '' !== $name || ! ProductScope::isEmpty( $def );
			$items[ $i ]  = '<div class="drw-group">'
				. '<input type="text" name="' . esc_attr( $p . '_gname[' . $i . ']' ) . '" value="' . esc_attr( $name ) . '" placeholder="' . esc_attr__( 'Group name (unique)', 'dr-wallet' ) . '" maxlength="' . (int) ProductScope::NAME_MAX . '" />'
				. '<span class="drw-sub">' . esc_html__( 'Categories', 'dr-wallet' ) . '</span>' . self::categoriesSelect( $p . '_gcategories[' . $i . ']', $def['categories'] )
				. '<span class="drw-sub">' . esc_html__( 'Products and variations', 'dr-wallet' ) . '</span>' . self::prodPick( $p . '_gproducts[' . $i . ']', $p . '_gvar[' . $i . ']', $def )
				. '</div>';
		}
		return self::repeat( $items, $filled, __( 'Add another group', 'dr-wallet' ) );
	}

	/** Product search + the variation boxes of the selected variable products. */
	private static function prodPick( string $selectName, string $boxName, array $scope ): string {
		$ids   = array_values( array_unique( array_merge( $scope['products'], array_keys( $scope['variations'] ) ) ) );
		$boxes = '';
		foreach ( $ids as $pid ) {
			$boxes .= self::box( $boxName, (int) $pid, isset( $scope['variations'][ $pid ] ) ? $scope['variations'][ $pid ] : array() );
		}
		return '<div class="drw-prodpick" data-drw-prodpick>' . self::productsSelect( $selectName, $ids, true )
			. '<div class="drw-varboxes" data-drw-varboxes data-name="' . esc_attr( $boxName ) . '">' . $boxes . '</div></div>';
	}

	/** @param int[] $ticked */
	private static function box( string $boxName, int $pid, array $ticked ): string {
		$list   = self::variations( $pid );
		$ticked = ProductScope::ints( $ticked );
		if ( null === $list && empty( $ticked ) ) {
			return ''; // Simple product (or a variation picked directly): no box.
		}
		// A saved tick whose variation is gone (deleted, or the product is no longer variable) stays shown and ticked:
		// dropping it silently would turn the restriction into the whole product on the next save.
		$list = null === $list ? array() : $list;
		$have = array();
		foreach ( $list as $v ) {
			$have[ (int) $v['id'] ] = true;
		}
		foreach ( $ticked as $vid ) {
			if ( ! isset( $have[ $vid ] ) ) {
				$list[] = PickerInput::variationItem( $vid, '', '', false );
			}
		}
		$out = '<div class="drw-varbox" data-drw-varbox="' . (int) $pid . '"><p class="drw-varbox-title"><strong>' . esc_html( self::productLabel( $pid ) ) . '</strong></p>'
			. '<p class="description">' . esc_html__( 'No variation ticked = the whole product (all its variations).', 'dr-wallet' ) . '</p><div class="drw-varbox-list">';
		foreach ( $list as $v ) {
			$out .= '<label><input type="checkbox" name="' . esc_attr( $boxName . '[' . $pid . '][]' ) . '" value="' . (int) $v['id'] . '"' . checked( in_array( (int) $v['id'], array_map( 'intval', $ticked ), true ), true, false ) . ' /> '
				. esc_html( $v['label'] )
				. ( '' !== $v['sku'] ? ' <span class="drw-varbox-sku">' . esc_html__( 'SKU:', 'dr-wallet' ) . ' ' . esc_html( $v['sku'] ) . '</span>' : '' )
				. ( $v['out_of_stock'] ? ' <span class="drw-varbox-oos">' . esc_html__( 'Out of stock', 'dr-wallet' ) . '</span>' : '' )
				. '</label>';
		}
		return $out . '</div></div>';
	}

	/** @param int[] $selected */
	private static function categoriesSelect( string $name, array $selected ): string {
		$cats = self::categoryLabels();
		$out  = '<select class="wc-enhanced-select" multiple="multiple" name="' . esc_attr( $name ) . '[]" data-placeholder="' . esc_attr__( 'Search categories…', 'dr-wallet' ) . '">';
		foreach ( $cats as $id => $label ) {
			$out .= '<option value="' . (int) $id . '"' . selected( in_array( (int) $id, $selected, true ), true, false ) . '>' . esc_html( $label ) . '</option>';
		}
		foreach ( $selected as $id ) {
			if ( ! isset( $cats[ (int) $id ] ) ) { // A deleted category stays visible so saving again does not drop it silently.
				$out .= '<option value="' . (int) $id . '" selected="selected">' . esc_html( '#' . (int) $id ) . '</option>';
			}
		}
		return $out . '</select>';
	}

	/** @return array<int,string> Every product category (empty ones too) as "Parent › Child", sorted by that path. */
	private static function categoryLabels(): array {
		if ( null !== self::$cats ) {
			return self::$cats;
		}
		$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		$terms = is_wp_error( $terms ) ? array() : $terms;
		$by    = array();
		foreach ( $terms as $t ) {
			$by[ (int) $t->term_id ] = $t;
		}
		$out = array();
		foreach ( $by as $id => $t ) {
			$path = array( $t->name );
			$seen = array( $id => true );
			$up   = (int) $t->parent;
			while ( $up > 0 && isset( $by[ $up ] ) && ! isset( $seen[ $up ] ) ) {
				$seen[ $up ] = true;
				array_unshift( $path, $by[ $up ]->name );
				$up = (int) $by[ $up ]->parent;
			}
			$out[ $id ] = html_entity_decode( implode( ' › ', $path ), ENT_QUOTES, 'UTF-8' );
		}
		asort( $out, SORT_NATURAL | SORT_FLAG_CASE );
		self::$cats = $out;
		return $out;
	}
}
