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

	public static function register(): void {
		add_filter( 'gettext', array( __CLASS__, 'gettext' ), 10, 3 );
	}

	/** 'ar' or 'en' for this string. */
	public static function lang(): string {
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
