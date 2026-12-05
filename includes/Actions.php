<?php
/**
 * Pure rules of the wallet actions: idempotency keys and "should this event pay" decisions.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Actions {

	/** Source value (and audit action suffix) of each credit action. */
	const SOURCES = array( 'signup', 'review', 'visit', 'referral' );

	public static function signupKey( int $userId ): string {
		return 'signup:' . $userId;
	}

	/** One credit per user per product. */
	public static function reviewKey( int $userId, int $productId ): string {
		return 'review:' . $userId . ':' . $productId;
	}

	/** One credit per user per calendar day (site time zone, `Y-m-d`). */
	public static function visitKey( int $userId, string $day ): string {
		return 'visit:' . $userId . ':' . $day;
	}

	/** @param string $role 'referrer'|'referee'. */
	public static function referralKey( string $role, int $newUserId ): string {
		return 'referral:' . ( 'referrer' === $role ? 'referrer' : 'referee' ) . ':' . $newUserId;
	}

	public static function isDay( string $day ): bool {
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $day );
	}

	/** Cheap pre-check before touching the ledger: has the stored day moved on? (The ledger key stays the real guard.) */
	public static function visitDue( string $lastDay, string $today ): bool {
		return self::isDay( $today ) && $lastDay !== $today;
	}

	/**
	 * Does a review comment earn the credit?
	 *
	 * @param bool   $approvedOnly Setting dr_wallet_act_review_approved_only.
	 * @param string $status       approved|hold|spam|trash.
	 * @param int    $parent       Parent comment id (replies earn nothing).
	 * @param int    $userId       Author (guests earn nothing).
	 */
	public static function reviewQualifies( bool $approvedOnly, string $status, int $parent, int $userId ): bool {
		if ( $userId <= 0 || $parent > 0 ) {
			return false;
		}
		if ( 'approved' === $status ) {
			return true;
		}
		return ! $approvedOnly && 'hold' === $status;
	}

	/** Map WordPress comment status words (comment_post's 1|0|'spam', transition's approved|unapproved|...) to our four. */
	public static function commentStatus( $raw ): string {
		$raw = is_scalar( $raw ) ? strtolower( (string) $raw ) : '';
		if ( '1' === $raw || 'approved' === $raw || 'approve' === $raw ) {
			return 'approved';
		}
		if ( '0' === $raw || 'hold' === $raw || 'unapproved' === $raw ) {
			return 'hold';
		}
		return 'trash' === $raw ? 'trash' : 'spam';
	}
}
