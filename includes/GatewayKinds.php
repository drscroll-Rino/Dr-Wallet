<?php
/**
 * Pure payment-gateway classification: what kind of money each installed gateway collects.
 * No WordPress calls; the scan itself (Gateways) only gathers id, class chain and titles.
 *
 * Kinds:
 * - online: the gateway takes the money itself and reports it (payment_complete). Credited at payment complete / completed.
 * - manual: nothing is collected online; an admin confirms the money and moves the order to Processing (bank transfer,
 *   cheque, wallet transfers). Credited at Processing as well.
 * - cash:   paid on delivery; the order reaches Processing BEFORE any money exists. Never credited at Processing, never
 *   offered for a gift, never issued for.
 *
 * When unsure, detection picks the safer kind (cash before manual before online) and marks the guess as not sure, so the
 * admin is asked to check it. Until the admin confirms a guess, every money decision treats that gateway like cash on
 * delivery (no credit at Processing, no gift); only the "offer it for top-up" list uses an unconfirmed online guess,
 * because a top-up is credited at payment complete / Completed only.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class GatewayKinds {

	const ONLINE = 'online';
	const MANUAL = 'manual';
	const CASH   = 'cash';
	const AUTO   = 'auto'; // Admin choice "use the detected kind"; never stored.

	const KINDS = array( self::ONLINE, self::MANUAL, self::CASH );

	/** WooCommerce core classes (lower case) and what they are. A subclass inherits the kind. */
	const CORE_CLASSES = array(
		'wc_gateway_cod'    => self::CASH,
		'wc_gateway_bacs'   => self::MANUAL,
		'wc_gateway_cheque' => self::MANUAL,
	);

	/** Core ids, for gateways replaced by a class that does not extend the core one. */
	const CORE_IDS = array(
		'cod'    => self::CASH,
		'bacs'   => self::MANUAL,
		'cheque' => self::MANUAL,
	);

	/** Whole words (latin, lower case) in the id or title that mean cash on delivery. */
	const CASH_WORDS = array( 'cod', 'cash', 'delivery', 'collect', 'collection', 'invoice', 'arrival' );

	/** Phrases (any script, lower case) that mean cash on delivery. */
	const CASH_PHRASES = array(
		'on delivery', 'upon delivery', 'cashondelivery', 'c.o.d', 'on arrival', 'pay at', 'in store', 'in-store', 'in person',
		'pickup', 'pick up', 'on site', 'livraison', 'invoice', 'purchase order', 'purchase_order', 'pay later', 'paylater',
		'استلام', 'إستلام', 'أستلام', 'التسليم', 'تسليم', 'توصيل', 'الباب', 'كاش', 'نقد', 'الفرع', 'المحل', 'آجل', 'اجل', 'فاتورة',
	);

	/** Whole words that mean "an admin confirms the money". */
	const MANUAL_WORDS = array( 'bank', 'bacs', 'transfer', 'wire', 'manual', 'offline', 'cheque', 'check', 'instapay', 'deposit', 'remittance' );

	/** Phrases that mean "an admin confirms the money". */
	const MANUAL_PHRASES = array( 'تحويل', 'بنك', 'بنكي', 'يدوي', 'إنستاباي', 'انستاباي', 'ايداع', 'إيداع', 'حوالة' );

	/**
	 * Detect one gateway's kind.
	 *
	 * @param string   $id         Gateway id.
	 * @param string[] $classChain Class name and parent class names.
	 * @param string[] $titles     Method title, customer-facing title, description (any of them may be empty).
	 * @return array{kind:string,sure:bool}
	 */
	public static function detect( string $id, array $classChain, array $titles ): array {
		foreach ( $classChain as $class ) {
			$c = strtolower( ltrim( (string) $class, '\\' ) );
			if ( isset( self::CORE_CLASSES[ $c ] ) ) {
				return array( 'kind' => self::CORE_CLASSES[ $c ], 'sure' => true );
			}
		}
		$lid = strtolower( trim( $id ) );
		if ( isset( self::CORE_IDS[ $lid ] ) ) {
			return array( 'kind' => self::CORE_IDS[ $lid ], 'sure' => true );
		}
		$text  = self::lower( $id . ' ' . implode( ' ', array_map( 'strval', $titles ) ) );
		$words = preg_split( '/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY );
		$words = is_array( $words ) ? $words : array();
		if ( self::matches( $text, $words, self::CASH_WORDS, self::CASH_PHRASES ) ) {
			return array( 'kind' => self::CASH, 'sure' => false );
		}
		if ( self::matches( $text, $words, self::MANUAL_WORDS, self::MANUAL_PHRASES ) ) {
			return array( 'kind' => self::MANUAL, 'sure' => false );
		}
		return array( 'kind' => self::ONLINE, 'sure' => false );
	}

	/**
	 * Final kind per gateway: the admin's choice wins over detection and counts as confirmed; stored choices for gateways
	 * that are no longer installed are kept (old orders still carry their id).
	 *
	 * @param array<string,array{kind:string,sure:bool}> $detected  Scan result.
	 * @param array<string,string>                       $overrides Stored admin choices (id => kind).
	 * @return array<string,array{kind:string,confirmed:bool}>
	 */
	public static function resolve( array $detected, array $overrides ): array {
		$out = array();
		foreach ( $detected as $id => $d ) {
			$known             = isset( $d['kind'] ) && in_array( $d['kind'], self::KINDS, true );
			$out[ (string) $id ] = array(
				'kind'      => $known ? $d['kind'] : self::CASH,
				'confirmed' => $known && ! empty( $d['sure'] ),
			);
		}
		foreach ( $overrides as $id => $kind ) {
			if ( in_array( $kind, self::KINDS, true ) ) {
				$out[ (string) $id ] = array( 'kind' => $kind, 'confirmed' => true );
			}
		}
		unset( $out[ TopupPolicy::NEVER_GATEWAY ] );
		return $out;
	}

	/**
	 * Lists the rest of the plugin uses.
	 * - online:     online kind, CONFIRMED only (core detection never says online, so: chosen by the admin): may be
	 *               offered for top-up automatically.
	 * - offline:    manual or cash (settings label and warning).
	 * - processing: CONFIRMED manual only: a top-up is credited at Processing.
	 * - unpaid:     cash, and every unconfirmed guess: never offered for a gift, never issued for.
	 *
	 * @param array<string,array{kind:string,confirmed:bool}> $kinds resolve() result.
	 * @return array{online:string[],offline:string[],processing:string[],unpaid:string[]}
	 */
	public static function lists( array $kinds ): array {
		$out = array( 'online' => array(), 'offline' => array(), 'processing' => array(), 'unpaid' => array() );
		foreach ( $kinds as $id => $k ) {
			$id        = (string) $id;
			$kind      = isset( $k['kind'] ) ? $k['kind'] : self::CASH;
			$confirmed = ! empty( $k['confirmed'] );
			if ( self::ONLINE === $kind ) {
				if ( $confirmed ) {
					$out['online'][] = $id;
				}
			} else {
				$out['offline'][] = $id;
			}
			if ( self::MANUAL === $kind && $confirmed ) {
				$out['processing'][] = $id;
			}
			if ( self::CASH === $kind || ! $confirmed ) {
				$out['unpaid'][] = $id;
			}
		}
		return $out;
	}

	/**
	 * Gateways a top-up may be paid with: the ticked ones, plus every online gateway when automatic mode is on.
	 * Never the wallet gateway.
	 *
	 * @param string[] $ticked Admin selection.
	 * @param string[] $online Online gateway ids from the scan.
	 * @return string[]
	 */
	public static function topupAllowed( array $ticked, array $online, bool $auto ): array {
		$ids = $auto ? array_merge( $ticked, $online ) : $ticked;
		$out = array();
		foreach ( $ids as $id ) {
			$id = (string) $id;
			if ( '' !== $id && TopupPolicy::NEVER_GATEWAY !== $id && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Clean posted admin choices: valid ids only, known kinds only, `auto` dropped (it means "no choice").
	 *
	 * @param mixed $raw Posted `gateway_kinds` (id => kind).
	 * @return array{values:array<string,string>,bad:string[]}
	 */
	public static function cleanOverrides( $raw ): array {
		$values = array();
		$bad    = array();
		if ( ! is_array( $raw ) ) {
			return array( 'values' => $values, 'bad' => $bad );
		}
		foreach ( $raw as $id => $kind ) {
			$id = (string) $id;
			if ( is_scalar( $kind ) && ( self::AUTO === (string) $kind || '' === (string) $kind ) ) {
				continue; // "No choice" never blocks a save, whatever the id looks like.
			}
			if ( ! self::validId( $id ) || TopupPolicy::NEVER_GATEWAY === $id || ! is_scalar( $kind ) ) {
				$bad[] = substr( $id, 0, 40 );
				continue;
			}
			$kind = (string) $kind;
			if ( ! in_array( $kind, self::KINDS, true ) ) {
				$bad[] = $id;
				continue;
			}
			$values[ $id ] = $kind;
		}
		return array( 'values' => $values, 'bad' => $bad );
	}

	/** Gateway ids as plugins really use them (letters, digits, _ - . :), at most 100 characters. */
	public static function validId( string $id ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_\-\.:]{1,100}$/D', $id );
	}

	/** @param string[] $words Latin words. @param string[] $wordList Whole words. @param string[] $phrases Substrings. */
	private static function matches( string $text, array $words, array $wordList, array $phrases ): bool {
		if ( array_intersect( $words, $wordList ) ) {
			return true;
		}
		foreach ( $phrases as $p ) {
			if ( false !== strpos( $text, self::lower( $p ) ) ) {
				return true;
			}
		}
		return false;
	}

	private static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}
}
