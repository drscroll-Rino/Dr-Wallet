<?php
/**
 * The plugin's own translations: every 'dr-wallet' string is translated here from languages/dr-wallet-ar.php (built
 * from the .po file), on any WordPress version, without WordPress loading a translation file.
 *
 * Language: the admin's choice on the Dr Wallet screens (AdminLanguage), else the language WordPress uses for this
 * request (a customer email switched to the customer's language included): Arabic for any `ar*` locale, else English.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Translations {

	const DOMAIN = 'dr-wallet';

	/** @var array<string,string>|null */
	private static $ar = null;

	/** @var string[] Languages forced while a customer email is written (innermost last). */
	private static $stack = array();

	/** Write the next strings in this customer's language (their profile language, else the site's), until pop(). */
	public static function pushUser( int $userId ): void {
		$loc = $userId > 0 && function_exists( 'get_user_locale' ) ? get_user_locale( $userId ) : ( function_exists( 'get_locale' ) ? get_locale() : 'en_US' );
		self::$stack[] = 0 === strpos( (string) $loc, 'ar' ) ? 'ar' : 'en';
	}

	/** Write the next strings in the site's language (an email to someone without an account), until pop(). */
	public static function pushSite(): void {
		self::pushUser( 0 );
	}

	public static function pop(): void {
		array_pop( self::$stack );
	}

	public static function register(): void {
		add_filter( 'gettext', array( __CLASS__, 'gettext' ), 10, 3 );
	}

	/** 'ar' or 'en' for this string. */
	public static function lang(): string {
		if ( ! empty( self::$stack ) ) {
			return (string) end( self::$stack ); // A customer email: the customer's language, never the admin's choice.
		}
		$switched = function_exists( 'is_locale_switched' ) && is_locale_switched(); // e.g. an email in the customer's language.
		$choice   = $switched ? '' : AdminLanguage::current();
		if ( '' !== $choice ) {
			return $choice;
		}
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		return 0 === strpos( (string) $locale, 'ar' ) ? 'ar' : 'en';
	}

	/** @return string The Arabic text, the English source, or what WordPress found when the text is not in the list. */
	public static function gettext( $translation, $text, $domain ) {
		if ( self::DOMAIN !== $domain ) {
			return $translation;
		}
		if ( 'ar' !== self::lang() ) {
			return $text; // English: the source text, whatever another translation file says.
		}
		return self::arabic()[ $text ] ?? $translation;
	}

	/** @return array<string,string> */
	public static function arabic(): array {
		if ( null === self::$ar ) {
			$file     = DR_WALLET_DIR . 'languages/dr-wallet-ar.php';
			$list     = is_readable( $file ) ? include $file : array();
			self::$ar = is_array( $list ) ? $list : array();
		}
		return self::$ar;
	}
}
