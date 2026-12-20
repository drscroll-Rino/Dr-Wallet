<?php
/**
 * Customer email for an API adjustment with notify_customer = true (same text as the admin screen).
 * Not unit-tested (needs WordPress).
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

use DrWallet\Admin\NotifyMessage;
use DrWallet\Plugin;

final class Notifier {

	/** @param array $d Parsed adjust data (AdjustRequest::parse). */
	public static function send( array $d ): void {
		$user = get_userdata( (int) $d['user_id'] );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return;
		}
		\DrWallet\Translations::pushUser( (int) $d['user_id'] );
		$msg = NotifyMessage::build(
			NotifyMessage::templates(),
			array(
				'op'            => $d['op'],
				'name'          => $user->display_name,
				'amount'        => $d['amount']->toDecimalString( 2 ),
				'currency'      => $d['currency'],
				'site'          => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'reason'        => $d['reason'],
				'expires_local' => empty( $d['expires_at'] ) ? '' : get_date_from_gmt( $d['expires_at'], 'Y-m-d H:i' ),
				'balance'       => Plugin::ledger()->balance( (int) $d['user_id'], $d['currency'] )->toDecimalString( 2 ),
			)
		);
		\DrWallet\Translations::pop();
		wp_mail( $user->user_email, $msg['subject'], $msg['body'] );
	}
}
