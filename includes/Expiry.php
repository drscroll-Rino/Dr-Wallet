<?php
/**
 * Batch expiry: hourly job + customer notices, plus pure time helpers.
 *
 * All datetimes are UTC 'Y-m-d H:i:s'.
 *
 * @package DrWallet
 */

namespace DrWallet;

class Expiry {

	const HOOK = 'dr_wallet_expiry_tick';

	/** @var Ledger */
	private $ledger;
	/** @var BatchStore */
	private $store;
	/** @var callable */
	private $featuresFn;
	/** @var callable */
	private $hoursFn;
	/** @var callable|null */
	private $notifier;

	/**
	 * @param array $deps features(string):bool, notice_hours():int, notifier(array $batch):bool.
	 */
	public function __construct( Ledger $ledger, BatchStore $store, array $deps = array() ) {
		$this->ledger     = $ledger;
		$this->store      = $store;
		$this->featuresFn = isset( $deps['features'] ) ? $deps['features'] : static function ( $f ) {
			return Features::enabled( $f );
		};
		$this->hoursFn    = isset( $deps['notice_hours'] ) ? $deps['notice_hours'] : static function () {
			return Settings::expiry_notice_hours();
		};
		$this->notifier   = isset( $deps['notifier'] ) ? $deps['notifier'] : null;
	}

	/**
	 * Pure: expiry datetime for a credit made at $from. Null (= open) when both are 0.
	 */
	public static function expiresAt( string $from, int $days = 0, int $hours = 0 ): ?string {
		if ( $days <= 0 && $hours <= 0 ) {
			return null;
		}
		$d = new \DateTimeImmutable( $from, new \DateTimeZone( 'UTC' ) );
		$d = $d->modify( sprintf( '+%d days +%d hours', max( 0, $days ), max( 0, $hours ) ) );
		return $d->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Pure: is the batch inside the "expires soon" window? (now < expires_at <= now + hours)
	 */
	public static function inNoticeWindow( ?string $expiresAt, string $now, int $noticeHours ): bool {
		if ( null === $expiresAt || $noticeHours <= 0 ) {
			return false;
		}
		$limit = self::expiresAt( $now, 0, $noticeHours );
		return strcmp( $expiresAt, $now ) > 0 && strcmp( $expiresAt, (string) $limit ) <= 0;
	}

	/**
	 * Cron entry point.
	 *
	 * @return array{expired:array[],errors:array,notified:int}
	 */
	public function run( ?string $now = null ): array {
		$now = null === $now ? $this->ledger->now() : $now;
		$out = array(
			'expired'  => array(),
			'errors'   => array(),
			'notified' => 0,
		);
		if ( ! call_user_func( $this->featuresFn, 'expiry' ) ) {
			// Platform cashback always ends on its date with a history line, even where general expiry is off.
			if ( call_user_func( $this->featuresFn, 'platform_cashback' ) ) {
				$res            = $this->ledger->expireDueBatches( $now, Ledger::PLATFORM_SOURCE );
				$out['expired'] = $res['expired'];
				$out['errors']  = $res['errors'];
				if ( call_user_func( $this->featuresFn, 'expiry_notice' ) && null !== $this->notifier ) {
					$out['notified'] = $this->notify( $now, Ledger::PLATFORM_SOURCE );
				}
			}
			return $out;
		}
		$res            = $this->ledger->expireDueBatches( $now );
		$out['expired'] = $res['expired'];
		$out['errors']  = $res['errors'];
		if ( call_user_func( $this->featuresFn, 'expiry_notice' ) && null !== $this->notifier ) {
			$out['notified'] = $this->notify( $now );
		}
		return $out;
	}

	/**
	 * One notice per batch: sets expiry_notified_at only when the notifier reports success. $source: only that batch source.
	 */
	public function notify( string $now, ?string $source = null ): int {
		$hours = (int) call_user_func( $this->hoursFn );
		$until = self::expiresAt( $now, 0, $hours );
		if ( null === $until || null === $this->notifier ) {
			return 0;
		}
		$sent = 0;
		foreach ( $this->store->batchesToNotify( $now, $until, 500, $source ) as $b ) {
			if ( ( null !== $source && $source !== $b['source'] ) || ! empty( $b['expiry_notified_at'] ) || ! self::inNoticeWindow( $b['expires_at'], $now, $hours ) ) {
				continue;
			}
			if ( call_user_func( $this->notifier, $b ) ) {
				$this->store->markNotified( (int) $b['id'], $now );
				++$sent;
				Connector\Events::raise(
					'credit.expiring',
					array(
						'user_id'    => (int) $b['user_id'],
						'credit'     => Connector\Views::credit( $b ),
					)
				);
			}
		}
		return $sent;
	}
}
