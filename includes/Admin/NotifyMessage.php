<?php
/**
 * Customer notification text for manual wallet adjustments. build() is pure; templates() is the
 * translatable part (WordPress __()).
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

final class NotifyMessage {

	/** @return array{add_subject:string,deduct_subject:string,add_body:string,deduct_body:string,expiry_line:string,reason_line:string,balance_line:string} */
	public static function templates(): array {
		return array(
			/* translators: %s: amount with currency code. */
			'add_subject'    => __( '%s was added to your wallet', 'dr-wallet' ),
			/* translators: %s: amount with currency code. */
			'deduct_subject' => __( '%s was deducted from your wallet', 'dr-wallet' ),
			/* translators: 1: customer name, 2: amount with currency, 3: site name. */
			'add_body'       => __( "Hello %1\$s,\n\n%2\$s was added to your wallet at %3\$s.", 'dr-wallet' ),
			/* translators: 1: customer name, 2: amount with currency, 3: site name. */
			'deduct_body'    => __( "Hello %1\$s,\n\n%2\$s was deducted from your wallet at %3\$s.", 'dr-wallet' ),
			/* translators: %s: expiry date. */
			'expiry_line'    => __( 'This balance expires on %s.', 'dr-wallet' ),
			/* translators: %s: reason entered by the administrator. */
			'reason_line'    => __( 'Reason: %s', 'dr-wallet' ),
			/* translators: %s: balance with currency code. */
			'balance_line'   => __( 'Your current balance: %s', 'dr-wallet' ),
		);
	}

	/**
	 * @param array $t Templates (see templates()).
	 * @param array $d op (add|deduct), name, amount (decimal string), currency, site, reason, expires_local (?string),
	 *                 balance (?string decimal string in $currency).
	 * @return array{subject:string,body:string}
	 */
	public static function build( array $t, array $d ): array {
		$op     = 'deduct' === $d['op'] ? 'deduct' : 'add';
		$amount = $d['amount'] . ' ' . $d['currency'];
		$name   = self::clean( (string) $d['name'] );
		$body   = sprintf( $t[ $op . '_body' ], $name, $amount, self::clean( (string) $d['site'] ) );
		if ( 'add' === $op && ! empty( $d['expires_local'] ) ) {
			$body .= "\n" . sprintf( $t['expiry_line'], self::clean( (string) $d['expires_local'] ) );
		}
		if ( ! empty( $d['reason'] ) ) {
			$body .= "\n" . sprintf( $t['reason_line'], self::clean( (string) $d['reason'] ) );
		}
		if ( isset( $d['balance'] ) && null !== $d['balance'] ) {
			$body .= "\n" . sprintf( $t['balance_line'], $d['balance'] . ' ' . $d['currency'] );
		}
		return array(
			'subject' => self::clean( sprintf( $t[ $op . '_subject' ], $amount ) ),
			'body'    => $body,
		);
	}

	/** Strip control characters/newlines (header injection safety for subject, tidy body). */
	private static function clean( string $s ): string {
		return trim( preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $s ) );
	}
}
