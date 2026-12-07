<?php
/**
 * WordPress glue of sell content: the `[dr-wallet-sell-content]` shortcode and the unlock form handler.
 * NOT unit-tested (needs WordPress); the decisions and the money live in SellContent.
 *
 * Caching: for a logged-in visitor the response differs per user, so DONOTCACHEPAGE and no-cache headers are sent. The hidden
 * content is never part of the output while locked (it is only passed to do_shortcode once unlocked or for an administrator).
 * The shortcode index is the position among the post's top-level sell shortcodes (counter reset at the start of each the_content run);
 * the price and currency used for payment are re-read from the post body on the server, never from the form.
 *
 * @package DrWallet
 */

namespace DrWallet;

class SellContentView {

	const FIELD = 'dr_wallet_unlock';
	const INDEX = 'dr_wallet_unlock_index';
	const NONCE = 'dr_wallet_unlock_nonce';

	/** @var SellContent */
	private $sell;
	/** @var Ledger */
	private $ledger;
	/** @var array<int,int> post id => shortcodes rendered so far in this the_content run. */
	private $counter = array();

	public function __construct( SellContent $sell, Ledger $ledger ) {
		$this->sell   = $sell;
		$this->ledger = $ledger;
	}

	public function register(): void {
		add_shortcode( SellContent::TAG, array( $this, 'shortcode' ) );
		add_filter( 'the_content', array( $this, 'reset_counter' ), 9 );
		add_action( 'template_redirect', array( $this, 'handle_unlock' ) );
	}

	private function enabled(): bool {
		$cfg = Settings::action( 'sell' );
		return FeatureGate::sellContentAllowed( Features::all(), $cfg['enabled'] );
	}

	/** @param string $content Post content (unchanged). */
	public function reset_counter( $content ) {
		$id = (int) get_the_ID();
		if ( $id > 0 ) {
			$this->counter[ $id ] = 0;
		}
		return $content;
	}

	private static function nonceAction( int $postId, int $index ): string {
		return 'dr_wallet_unlock_' . $postId . '_' . $index;
	}

	private static function anchor( int $postId, int $index ): string {
		return 'dr-wallet-sell-' . $postId . '-' . $index;
	}

	/**
	 * @param array|string $atts    price, currency (USD|EGP), title.
	 * @param string|null  $content Hidden content.
	 */
	public function shortcode( $atts, $content = null ): string {
		if ( ! $this->enabled() ) {
			return ''; // Off: the hidden content stays hidden.
		}
		$atts   = shortcode_atts( array( 'price' => '', 'currency' => \DrWallet\Currency::base(), 'title' => '' ), is_array( $atts ) ? $atts : array(), SellContent::TAG );
		$postId = (int) get_the_ID();
		if ( $postId <= 0 ) {
			return '';
		}
		$index = isset( $this->counter[ $postId ] ) ? $this->counter[ $postId ] : 0;
		$this->counter[ $postId ] = $index + 1;

		$price    = SellContent::parsePrice( (string) $atts['price'] );
		$currency = strtoupper( trim( (string) $atts['currency'] ) );
		if ( null === $price || ! Currency::isSupported( $currency ) ) {
			return current_user_can( 'manage_woocommerce' )
				? '<p class="dr-wallet-sell-error">' . esc_html( sprintf( /* translators: %s: wallet currencies. */ __( 'Sell content: the price must be a positive amount with at most 2 decimals and one of the wallet currencies (%s).', 'dr-wallet' ), implode( ', ', \DrWallet\Currency::all() ) ) ) . '</p>'
				: '';
		}
		$uid  = get_current_user_id();
		$wrap = static function ( string $inner ) use ( $postId, $index ): string {
			return '<div class="dr-wallet-sell" id="' . esc_attr( self::anchor( $postId, $index ) ) . '">' . $inner . '</div>';
		};
		if ( $uid > 0 ) {
			$this->no_cache();
		}
		if ( $uid > 0 && current_user_can( 'manage_woocommerce' ) ) {
			try {
				$this->sell->logPreview( $uid, $postId, $index );
			} catch ( \Throwable $e ) {
				error_log( 'Dr Wallet: sell preview log failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
			return $wrap( '<p class="dr-wallet-sell-note">' . esc_html__( 'Administrator preview: visitors must unlock this content.', 'dr-wallet' ) . '</p>' . $this->inner( (string) $content ) );
		}
		$unlocked = $this->sell->isUnlocked( $uid, $postId, $index );
		$balance  = $uid > 0 ? $this->ledger->unscopedBalance( $uid, $currency ) : Money::zero();
		$decision = SellContent::decision( $uid > 0, $unlocked, $balance, $price );
		$priceTxt = $price->toDecimalString( 2 ) . ' ' . $currency;
		$title    = '' !== trim( (string) $atts['title'] ) ? '<p class="dr-wallet-sell-title"><strong>' . esc_html( (string) $atts['title'] ) . '</strong></p>' : '';

		if ( 'unlocked' === $decision ) {
			return $wrap( $this->inner( (string) $content ) );
		}
		if ( 'login' === $decision ) {
			$url = wp_login_url( (string) get_permalink( $postId ) );
			/* translators: %s: price with currency code. */
			$msg = sprintf( __( 'Log in to unlock this content for %s.', 'dr-wallet' ), $priceTxt );
			return $wrap( $title . '<p>' . esc_html( $msg ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Log in', 'dr-wallet' ) . '</a></p>' );
		}
		$out = $title . '<p class="dr-wallet-sell-price">' . esc_html( sprintf( /* translators: %s: price with currency code. */ __( 'Price: %s', 'dr-wallet' ), $priceTxt ) ) . '</p>';
		$err = $this->take_message( $uid, $postId, $index );
		if ( 'insufficient' === $decision || 'insufficient' === $err ) {
			/* translators: 1: wallet balance, 2: price with currency code. */
			$out .= '<p class="dr-wallet-sell-error">' . esc_html( sprintf( __( 'Your wallet balance (%1$s) is not enough to unlock this content (%2$s).', 'dr-wallet' ), $balance->toDecimalString( 2 ) . ' ' . $currency, $priceTxt ) ) . '</p>';
		} elseif ( 'error' === $err ) {
			$out .= '<p class="dr-wallet-sell-error">' . esc_html__( 'The content could not be unlocked. Please try again.', 'dr-wallet' ) . '</p>';
		}
		if ( 'show_unlock' === $decision ) {
			$out .= '<form method="post" action="' . esc_url( (string) get_permalink( $postId ) ) . '">'
				. wp_nonce_field( self::nonceAction( $postId, $index ), self::NONCE, true, false )
				. '<input type="hidden" name="' . esc_attr( self::FIELD ) . '" value="' . esc_attr( (string) $postId ) . '" />'
				. '<input type="hidden" name="' . esc_attr( self::INDEX ) . '" value="' . esc_attr( (string) $index ) . '" />'
				. '<button type="submit" class="button">' . esc_html__( 'Unlock', 'dr-wallet' ) . '</button></form>';
		}
		return $wrap( $out );
	}

	/** Render hidden content; nested sell shortcodes are dropped so the indexes stay stable. */
	private function inner( string $content ): string {
		$re    = '/' . get_shortcode_regex( array( SellContent::TAG ) ) . '/';
		$clean = (string) preg_replace_callback(
			$re,
			static function ( $m ) {
				return '[' === $m[1] && ']' === $m[6] ? $m[0] : '';
			},
			$content
		);
		return do_shortcode( $clean );
	}

	private function no_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
		}
	}

	private function remember( int $uid, int $postId, int $index, string $code ): void {
		set_transient( 'dr_wallet_sell_' . $uid . '_' . $postId . '_' . $index, $code, 120 );
	}

	private function take_message( int $uid, int $postId, int $index ): string {
		$k = 'dr_wallet_sell_' . $uid . '_' . $postId . '_' . $index;
		$v = get_transient( $k );
		if ( false !== $v ) {
			delete_transient( $k );
		}
		return is_string( $v ) ? $v : '';
	}

	/** POST handler: unlock one block. Logged-in user, nonce, readable post, price re-read from the post body. */
	public function handle_unlock(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || empty( $_POST[ self::FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		$postId = absint( wp_unslash( $_POST[ self::FIELD ] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$index  = isset( $_POST[ self::INDEX ] ) ? absint( wp_unslash( $_POST[ self::INDEX ] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$post   = $postId > 0 ? get_post( $postId ) : null;
		if ( ! $post || ! $this->enabled() ) {
			return;
		}
		$permalink = (string) get_permalink( $post );
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( $permalink ) );
			exit;
		}
		$nonce = isset( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::nonceAction( $postId, $index ) ) ) {
			wp_die( esc_html__( 'Security check failed, please try again.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		$uid = get_current_user_id();
		if ( ( 'publish' !== $post->post_status && ! current_user_can( 'read_post', $postId ) ) || post_password_required( $post ) ) {
			wp_die( esc_html__( 'This content is not available.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		$blocks = SellContent::blocks( (string) $post->post_content );
		$back   = $permalink . '#' . self::anchor( $postId, $index );
		if ( ! isset( $blocks[ $index ] ) ) {
			$this->remember( $uid, $postId, $index, 'error' );
			wp_safe_redirect( $back );
			exit;
		}
		$price    = SellContent::parsePrice( isset( $blocks[ $index ]['price'] ) ? (string) $blocks[ $index ]['price'] : '' );
		$currency = strtoupper( isset( $blocks[ $index ]['currency'] ) ? trim( (string) $blocks[ $index ]['currency'] ) : \DrWallet\Currency::base() );
		if ( null === $price || ! Currency::isSupported( $currency ) ) {
			$this->remember( $uid, $postId, $index, 'error' );
			wp_safe_redirect( $back );
			exit;
		}
		try {
			$res = $this->sell->unlock( $uid, $postId, $index, $currency, $price );
			if ( 'insufficient' === $res ) {
				$this->remember( $uid, $postId, $index, 'insufficient' );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: content unlock failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			$this->remember( $uid, $postId, $index, 'error' );
		}
		wp_safe_redirect( $back );
		exit;
	}
}
