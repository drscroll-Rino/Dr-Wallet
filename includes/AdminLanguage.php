<?php
/**
 * Arabic / English switch for the Dr Wallet screens (feature `admin_lang_switch`, on by default: owner's choice).
 *
 * Each admin chooses for themselves (user meta). It changes only the plugin's own text in the dashboard; the rest of
 * WordPress, the shop and every customer page keep the site language.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class AdminLanguage {

	const META   = '_dr_wallet_admin_lang'; // 'ar' | 'en' | '' (the site language).
	const ACTION = 'dr_wallet_admin_lang';
	const LANGS  = array( 'ar', 'en' );

	public static function enabled(): bool {
		return Features::enabled( 'admin_lang_switch' );
	}

	/** The admin's choice, or '' when the site language applies (switch off, not chosen, or not the dashboard). */
	public static function current(): string {
		if ( ! self::enabled() || ! is_admin() || wp_doing_ajax() || ! is_user_logged_in() ) {
			return '';
		}
		$v = (string) get_user_meta( get_current_user_id(), self::META, true );
		return in_array( $v, self::LANGS, true ) ? $v : '';
	}

	/**
	 * Load the plugin's text in the chosen language (called on init instead of the plain load). Returns false when the
	 * site language applies.
	 */
	public static function load(): bool {
		$lang = self::current();
		if ( '' === $lang ) {
			return false;
		}
		unload_textdomain( 'dr-wallet' );
		if ( 'ar' === $lang ) {
			// Registered under the locale in force: since WordPress 6.5 translations are looked up in the current locale,
			// and a file loaded as 'ar' on an English site would never be read (other plugins set the locale back).
			load_textdomain( 'dr-wallet', DR_WALLET_DIR . 'languages/dr-wallet-ar.mo', determine_locale() );
		} else {
			// English: the source text. Marked unloaded so WordPress does not load the site language just in time
			// (unload_textdomain() only marks a domain that was loaded).
			$GLOBALS['l10n_unloaded']                = isset( $GLOBALS['l10n_unloaded'] ) ? (array) $GLOBALS['l10n_unloaded'] : array();
			$GLOBALS['l10n_unloaded']['dr-wallet'] = true;
		}
		return true;
	}

	/** 'rtl' or 'ltr' for the plugin screens when the choice differs from the dashboard's direction, else ''. */
	public static function dir(): string {
		$lang = self::current();
		if ( '' === $lang ) {
			return '';
		}
		$rtl = 'ar' === $lang;
		return $rtl === is_rtl() ? '' : ( $rtl ? 'rtl' : 'ltr' );
	}

	/** The two links shown at the top of the plugin screens. */
	public static function links(): string {
		if ( ! self::enabled() ) {
			return '';
		}
		$now  = self::current();
		$out  = '<div class="drw-langbar" role="navigation" aria-label="Language">';
		$back = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : admin_url( 'admin.php?page=dr-wallet' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$i    = 0;
		foreach ( array( 'ar' => 'العربية', 'en' => 'English' ) as $code => $label ) {
			$url  = wp_nonce_url( add_query_arg( array( 'action' => self::ACTION, 'lang' => $code, 'back' => rawurlencode( $back ) ), admin_url( 'admin-post.php' ) ), self::ACTION );
			$active = $now === $code || ( '' === $now && ( 'ar' === $code ) === is_rtl() );
			$out   .= '<a class="button' . ( $active ? ' button-primary' : '' ) . '" href="' . esc_url( $url ) . '" lang="' . esc_attr( $code ) . '"' . ( $active ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a>';
			++$i;
		}
		return $out . '</div>';
	}

	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	public static function handle(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
		}
		$lang = isset( $_GET['lang'] ) ? sanitize_key( wp_unslash( $_GET['lang'] ) ) : '';
		if ( in_array( $lang, self::LANGS, true ) ) {
			update_user_meta( get_current_user_id(), self::META, $lang );
		}
		$back = isset( $_GET['back'] ) ? rawurldecode( (string) wp_unslash( $_GET['back'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked by wp_validate_redirect.
		wp_safe_redirect( wp_validate_redirect( $back, admin_url( 'admin.php?page=dr-wallet' ) ) );
		exit;
	}
}
