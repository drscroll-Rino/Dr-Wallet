<?php
/**
 * The API pipeline, independent of WordPress routing: feature flag -> HMAC verification -> rate limit -> scope
 * policy -> endpoint. Every dependency is injected so the whole flow runs in unit tests with in-memory stores.
 *
 * Failure answers are deliberately generic: a client never learns WHICH authentication check failed.
 *
 * Deps (array): features fn():bool, keys Keys, cache Cache, clock fn():int, rate_limit fn():int,
 * ledger Ledger, store BatchStore, tx_reader TransactionReader, user_exists fn(int):bool,
 * notifier ?fn(array $adjust):void, logger ?fn(string):void, codes ?CodeService, codes_allowed ?fn(string):bool,
 * throttle ?Throttle (failed code attempts per user; production shares the website's buckets).
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

use DrWallet\BatchStore;
use DrWallet\Codes\Throttle;
use DrWallet\Codes\CodeRejected;
use DrWallet\Codes\CodeService;
use DrWallet\Codes\RateLimiter;
use DrWallet\InsufficientBalance;
use DrWallet\InvalidOperation;
use DrWallet\Ledger;
use DrWallet\Money;

final class Handler {

	const RATE_WINDOW = 60;
	const MAX_BODY    = 65536;
	/** How long the answer to a redeem request with an idempotency_key is remembered (seconds). */
	const REDEEM_REPLAY_TTL = 86400;

	/** Route id => HTTP-method-independent endpoint method. */
	const ENDPOINTS = array(
		'me.balance'              => 'balance',
		'me.transactions'         => 'transactions',
		'company'                 => 'company',
		'me.codes.redeem'         => 'redeemCode',
		'admin.adjust'            => 'adjust',
		'admin.withdrawal_decide' => 'decide',
	);

	/** @var array */
	private $d;

	public function __construct( array $deps ) {
		$this->d = $deps;
	}

	public function handle( string $routeId, Request $req ): Response {
		try {
			return $this->pipeline( $routeId, $req );
		} catch ( \Throwable $e ) {
			// Anything thrown outside an endpoint (key lookup, cache, rate limiter) still gets the generic envelope.
			$this->log( 'pipeline ' . $routeId . ' failed: ' . get_class( $e ) . ': ' . $e->getMessage() );
			return Response::error( 500, 'server_error', 'Something went wrong.' );
		}
	}

	private function pipeline( string $routeId, Request $req ): Response {
		if ( ! isset( self::ENDPOINTS[ $routeId ] ) ) {
			return Response::error( 404, 'not_found', 'Not found.' );
		}
		if ( ! call_user_func( $this->d['features'] ) ) {
			return Response::error( 503, 'api_disabled', 'The API is disabled.' );
		}
		$now = (int) call_user_func( $this->d['clock'] );
		$v   = Signature::verify(
			array(
				'method'    => $req->method,
				'path'      => Signature::pathWithQuery( $req->route, $req->query ),
				'body'      => $req->body,
				'key_id'    => $req->header( 'X-DrWallet-Key-Id' ),
				'timestamp' => $req->header( 'X-DrWallet-Timestamp' ),
				'signature' => $req->header( 'X-DrWallet-Signature' ),
			),
			array( $this->d['keys'], 'lookup' ),
			function ( string $nonce ) use ( $now ) {
				$cache = $this->d['cache'];
				if ( null !== $cache->get( 'nonce:' . $nonce ) ) {
					return true;
				}
				$cache->set( 'nonce:' . $nonce, $now, Signature::NONCE_TTL );
				return false;
			},
			$now
		);
		if ( ! $v['ok'] ) {
			$this->log( 'auth failed: ' . $v['reason'] );
			return Response::error( 401, 'unauthorized', 'Authentication failed.' );
		}
		$key = $v['key'];

		$limited = $this->rateLimit( (string) $key['key_id'], $now );
		if ( null !== $limited ) {
			return $limited;
		}
		if ( ! Policy::allows( $key['scopes'], $routeId ) ) {
			return Response::error( 403, 'forbidden', 'This key is not allowed to use this endpoint.' );
		}
		$this->d['keys']->touch( $key );

		try {
			return $this->{self::ENDPOINTS[ $routeId ]}( $req, $key, $now );
		} catch ( \Throwable $e ) {
			$this->log( 'endpoint ' . $routeId . ' failed: ' . get_class( $e ) . ': ' . $e->getMessage() );
			return Response::error( 500, 'server_error', 'Something went wrong.' );
		}
	}

	/* ------------------------------------------------------------------ */

	private function rateLimit( string $keyId, int $now ): ?Response {
		$cache = $this->d['cache'];
		$ck    = 'rate:' . $keyId;
		$prev  = $cache->get( $ck );
		$max   = max( 1, (int) call_user_func( $this->d['rate_limit'] ) );
		$res   = RateLimiter::check( is_array( $prev ) ? $prev : array(), $now, $max, self::RATE_WINDOW );
		if ( ! $res['allowed'] ) {
			return Response::error( 429, 'rate_limited', 'Too many requests.', null, array( 'Retry-After' => (string) $res['retry_after'] ) );
		}
		$cache->set( $ck, RateLimiter::record( $res['attempts'], $now, self::RATE_WINDOW ), self::RATE_WINDOW + 5 );
		return null;
	}

	private function log( string $msg ): void {
		if ( isset( $this->d['logger'] ) && is_callable( $this->d['logger'] ) ) {
			call_user_func( $this->d['logger'], $msg );
		}
	}

	/** @return int|Response User id, or the 400/404 answer. */
	private function user( Request $req ) {
		$raw = isset( $req->query['user_id'] ) ? $req->query['user_id'] : null;
		if ( ! is_string( $raw ) || ! preg_match( '/^[1-9]\d{0,9}$/D', $raw ) ) {
			return Response::error( 400, 'validation_failed', 'user_id is required and must be a positive integer.', array( 'user_id' => 'Required positive integer.' ) );
		}
		$id = (int) $raw;
		if ( ! call_user_func( $this->d['user_exists'], $id ) ) {
			return Response::error( 404, 'not_found', 'Not found.' );
		}
		return $id;
	}

	/* ------------------------------------------------------------------ */
	/* Read endpoints                                                     */
	/* ------------------------------------------------------------------ */

	private function balance( Request $req, array $key, int $now ): Response {
		$uid = $this->user( $req );
		if ( $uid instanceof Response ) {
			return $uid;
		}
		/** @var BatchStore $store */
		$store = $this->d['store'];
		$nowS  = gmdate( 'Y-m-d H:i:s', $now );
		return Response::ok( BalanceView::build( $uid, $store->activeBatches( $uid, null, $nowS ), $nowS ) );
	}

	private function transactions( Request $req, array $key, int $now ): Response {
		$uid = $this->user( $req );
		if ( $uid instanceof Response ) {
			return $uid;
		}
		$pg = Pagination::parse( isset( $req->query['page'] ) ? $req->query['page'] : null, isset( $req->query['per_page'] ) ? $req->query['per_page'] : null );
		if ( null === $pg ) {
			return Response::error( 400, 'validation_failed', 'page must be 1 or more and per_page between 1 and ' . Pagination::MAX_PER_PAGE . '.', array( 'per_page' => 'Between 1 and ' . Pagination::MAX_PER_PAGE . '.' ) );
		}
		/** @var Ledger $ledger */
		$ledger = $this->d['ledger'];
		$res    = $this->d['tx_reader']->page( $uid, $pg['page'], $pg['per_page'] );
		$fb     = $ledger->legacyCurrency();
		$items  = array();
		foreach ( $res['rows'] as $row ) {
			$items[] = TransactionView::row( $row, $res['columns'], $fb );
		}
		return Response::ok(
			array(
				'user_id'     => $uid,
				'page'        => $pg['page'],
				'per_page'    => $pg['per_page'],
				'total'       => (int) $res['total'],
				'total_pages' => (int) max( 1, (int) ceil( $res['total'] / $pg['per_page'] ) ),
				'items'       => $items,
			)
		);
	}

	/** PLACEHOLDER: no company fields are defined until the DrSocial contract is agreed. */
	private function company( Request $req, array $key, int $now ): Response {
		return Response::error( 501, 'not_implemented', 'This endpoint is not implemented yet.' );
	}

	/* ------------------------------------------------------------------ */
	/* Admin write endpoints                                              */
	/* ------------------------------------------------------------------ */

	/** @return array|Response Decoded JSON object or the 400. */
	private function json( Request $req ) {
		if ( strlen( $req->body ) > self::MAX_BODY ) {
			return Response::error( 400, 'invalid_request', 'The request body is too large.' );
		}
		$data = json_decode( $req->body, true );
		if ( ! is_array( $data ) || ( array() !== $data && array_keys( $data ) === range( 0, count( $data ) - 1 ) ) ) {
			return Response::error( 400, 'invalid_request', 'The body must be a JSON object.' );
		}
		return $data;
	}

	/**
	 * POST /me/codes/redeem  body: {"user_id": int, "code": string, "idempotency_key"?: string}. Wallet-credit codes
	 * only (the app's own flow); gift and cart-discount codes are not available here. Every refusal is one generic
	 * answer, like the website, and counts against the same per-user attempt throttle as the website form.
	 *
	 * A RETRY never turns a success into a failure: when this user already redeemed this code and cannot redeem it
	 * again, the original amount is answered with replayed=true and nothing is credited. With an idempotency_key the
	 * same holds for codes a user may redeem several times (the first answer is remembered for a day).
	 */
	private function redeemCode( Request $req, array $key, int $now ): Response {
		$body = $this->json( $req );
		if ( $body instanceof Response ) {
			return $body;
		}
		$uid  = isset( $body['user_id'] ) && is_int( $body['user_id'] ) ? $body['user_id'] : 0;
		$code = isset( $body['code'] ) && is_string( $body['code'] ) ? $body['code'] : '';
		if ( $uid <= 0 || '' === $code || strlen( $code ) > 128 ) {
			return Response::error( 400, 'validation_failed', 'user_id and code are required.', array( 'user_id' => 'Required positive integer.', 'code' => 'Required string.' ) );
		}
		$idem = null;
		if ( array_key_exists( 'idempotency_key', $body ) ) {
			$idem = $body['idempotency_key'];
			if ( ! is_string( $idem ) || ! preg_match( '/^[A-Za-z0-9_.:\-]{8,64}$/D', $idem ) ) {
				return Response::error( 400, 'validation_failed', 'The request is invalid.', array( 'idempotency_key' => '8 to 64 characters: letters, digits, _ . : -' ) );
			}
		}
		if ( ! call_user_func( $this->d['user_exists'], $uid ) ) {
			return Response::error( 404, 'not_found', 'Not found.' );
		}
		if ( ! isset( $this->d['codes'] ) ) {
			return Response::error( 503, 'api_disabled', 'The API is disabled.' );
		}
		/** @var CodeService $codes */
		$codes    = $this->d['codes'];
		$throttle = isset( $this->d['throttle'] ) && $this->d['throttle'] instanceof Throttle ? $this->d['throttle'] : null;
		if ( null !== $throttle ) {
			$gate = $throttle->check( null, $uid );
			if ( ! $gate['allowed'] ) {
				if ( 'frozen' === ( isset( $gate['reason'] ) ? $gate['reason'] : '' ) ) {
					return Response::error( 403, 'wallet_frozen', 'This wallet is frozen until an admin reviews it.' );
				}
				return Response::error( 429, 'too_many_attempts', 'Too many failed attempts. Try again later.', null, array( 'Retry-After' => (string) $gate['retry_after'] ) );
			}
		}
		$success = static function ( string $amount, string $currency, bool $replayed ): Response {
			return Response::ok( array( 'amount' => Money::fromDecimalString( $amount )->toDecimalString( 2 ), 'currency' => $currency, 'replayed' => $replayed ) );
		};
		// The remembered answer of this exact request (same API key, user, idempotency_key and code).
		$fp       = hash( 'sha256', $codes->hash( $code ) . '|' . $uid );
		$cacheKey = null === $idem ? null : 'redeem:' . $key['key_id'] . ':' . $uid . ':' . $idem;
		if ( null !== $cacheKey ) {
			$seen = $this->d['cache']->get( $cacheKey );
			if ( is_array( $seen ) && isset( $seen['fp'], $seen['amount'], $seen['currency'] ) ) {
				if ( ! hash_equals( (string) $seen['fp'], $fp ) ) {
					return Response::error( 409, 'idempotency_conflict', 'This idempotency_key was already used for a different request.' );
				}
				return $success( (string) $seen['amount'], (string) $seen['currency'], true );
			}
		}
		$allowed = ! isset( $this->d['codes_allowed'] ) || call_user_func( $this->d['codes_allowed'], 'wallet_credit' );
		// One generic refusal, one counted failure; unless it is this user's own redemption being retried.
		$refuse = function () use ( $codes, $code, $uid, $throttle, $allowed, $success ): Response {
			$prior = $allowed ? $codes->priorWalletRedemption( $code, $uid ) : null;
			if ( null !== $prior ) {
				return $success( $prior['amount'], $prior['currency'], true );
			}
			if ( null !== $throttle ) {
				$throttle->recordFailure( null, $uid );
			}
			return Response::error( 422, 'invalid_code', 'Invalid code.' );
		};
		$look = $codes->lookupReason( $code, $uid );
		$row  = null === $look['reason'] ? $look['row'] : null;
		if ( null === $row && null !== $look['row'] && $allowed && 'wallet_credit' === $look['row']['type'] && null === $codes->priorWalletRedemption( $code, $uid ) ) {
			// A real code that is full for this period, or used (with the "already redeemed" notice on): said as it is,
			// not counted as a guess, like on the website.
			if ( 'period_limit' === $look['reason'] ) {
				return Response::error( 422, 'period_limit', 'This code has reached its limit for now.', array( 'available_at' => (string) $codes->periodEnd( $look['row'] ) ) );
			}
			if ( in_array( $look['reason'], array( 'used_up', 'already_used', 'user_limit' ), true ) && function_exists( 'get_option' ) && \DrWallet\Features::enabled( 'code_used_notice' ) ) {
				return Response::error( 422, 'already_redeemed', 'This code has already been redeemed.' );
			}
		}
		if ( null === $row || 'wallet_credit' !== $row['type'] || ! $allowed ) {
			return $refuse();
		}
		try {
			$res = $codes->redeemWallet( (int) $row['id'], $uid );
		} catch ( CodeRejected $e ) {
			return $refuse(); // Includes losing a race against the same request sent twice.
		}
		if ( null !== $cacheKey ) {
			$this->d['cache']->set( $cacheKey, array( 'fp' => $fp, 'amount' => (string) $res['amount'], 'currency' => (string) $res['currency'] ), self::REDEEM_REPLAY_TTL );
		}
		return $success( (string) $res['amount'], (string) $res['currency'], false );
	}

	private function adjust( Request $req, array $key, int $now ): Response {
		$body = $this->json( $req );
		if ( $body instanceof Response ) {
			return $body;
		}
		$exists = $this->d['user_exists'];
		$parsed = AdjustRequest::parse(
			$body,
			gmdate( 'Y-m-d H:i:s', $now ),
			static function ( string $t ) use ( $exists ) {
				return ctype_digit( $t ) && call_user_func( $exists, (int) $t ) ? (int) $t : null;
			}
		);
		if ( null === $parsed['data'] ) {
			$errors = $parsed['errors'];
			// A well-formed id that does not exist answers like the read endpoints: generic 404.
			if ( isset( $errors['user_id'] ) && 1 === count( $errors ) && isset( $body['user_id'] ) && preg_match( '/^[1-9]\d{0,9}$/D', (string) ( is_scalar( $body['user_id'] ) ? $body['user_id'] : '' ) ) ) {
				return Response::error( 404, 'not_found', 'Not found.' );
			}
			return Response::error( 400, 'validation_failed', 'The request is invalid.', $errors );
		}
		$data   = $parsed['data'];
		/** @var Ledger $ledger */
		$ledger = $this->d['ledger'];
		$opKey  = 'api:' . $key['key_id'] . ':adjust:' . $data['idempotency_key'];
		if ( strlen( $opKey ) > 191 ) { // The stored key holds 191 characters: a long key is kept as its hash (short keys as before).
			$opKey = 'api:' . $key['key_id'] . ':adjust:sha1:' . sha1( (string) $data['idempotency_key'] );
		}
		$fp     = AdjustRequest::fingerprint( $data );
		$rid    = bin2hex( random_bytes( 16 ) );

		$existing = $this->d['store']->findOperation( $opKey );
		$replayed = null !== $existing;
		if ( $replayed && ( array() === $existing || ! isset( $existing['_fp'] ) || ! hash_equals( (string) $existing['_fp'], $fp ) ) ) {
			return Response::error( 409, 'idempotency_conflict', 'This idempotency_key was already used for a different request or is still in progress.' );
		}

		$opts = array(
			'idempotency_key' => $opKey,
			'api_actor'       => 'api:' . $key['key_id'],
			'reason'          => $data['reason'],
			'details'         => ( 'add' === $data['op'] ? 'Manual credit (api): ' : 'Manual debit (api): ' ) . $data['reason'],
			// _rid is unique to THIS request: if the ledger hands back a stored result (a concurrent request with the
			// same key won the race after the pre-check above), the _rid differs and this call is a replay.
			'result_extra'    => array( '_fp' => $fp, '_rid' => $rid ),
		);
		try {
			if ( 'add' === $data['op'] ) {
				$result = $ledger->credit(
					$data['user_id'],
					$data['currency'],
					$data['amount'],
					'admin',
					$opts + array(
						'expires_at'      => $data['expires_at'],
						'scope'           => $data['scope'],
						'notify_customer' => $data['notify'],
					)
				);
			} else {
				$result = $ledger->debit( $data['user_id'], $data['currency'], $data['amount'], $opts + array( 'scope_filter' => $data['scope'] ) );
			}
		} catch ( InsufficientBalance $e ) {
			return Response::error( 409, 'insufficient_balance', 'Insufficient balance (matching the chosen scope). Nothing was changed.' );
		} catch ( InvalidOperation $e ) {
			return Response::error( 409, 'conflict', 'The operation was refused.' );
		}
		// Re-check against what the ledger actually returned (closes the find-then-write race above).
		if ( ! isset( $result['_fp'] ) || ! hash_equals( (string) $result['_fp'], $fp ) ) {
			return Response::error( 409, 'idempotency_conflict', 'This idempotency_key was already used for a different request or is still in progress.' );
		}
		$replayed = $replayed || ! isset( $result['_rid'] ) || ! hash_equals( (string) $result['_rid'], $rid );
		if ( ! $replayed && $data['notify'] && isset( $this->d['notifier'] ) && is_callable( $this->d['notifier'] ) ) {
			try {
				call_user_func( $this->d['notifier'], $data );
			} catch ( \Throwable $e ) {
				$this->log( 'adjust notifier failed: ' . $e->getMessage() );
			}
		}
		$bal = $ledger->balance( $data['user_id'], $data['currency'] );
		return Response::ok(
			array(
				'action'         => $data['op'],
				'user_id'        => $data['user_id'],
				'currency'       => $data['currency'],
				'amount'         => $data['amount']->toDecimalString( 8 ),
				'transaction_id' => isset( $result['transaction_id'] ) ? (int) $result['transaction_id'] : null,
				'batch_id'       => isset( $result['batch_id'] ) ? (int) $result['batch_id'] : null,
				'batches'        => isset( $result['batches'] ) ? $result['batches'] : null,
				'balance'        => array( 'total' => $bal->toDecimalString( 8 ), 'display' => $bal->toDecimalString( 2 ) ),
				'replayed'       => $replayed,
			)
		);
	}

	private function decide( Request $req, array $key, int $now ): Response {
		$body = $this->json( $req );
		if ( $body instanceof Response ) {
			return $body;
		}
		$id       = isset( $req->params['id'] ) && ctype_digit( (string) $req->params['id'] ) ? (int) $req->params['id'] : 0;
		$decision = isset( $body['decision'] ) && is_string( $body['decision'] ) ? $body['decision'] : '';
		$note     = isset( $body['note'] ) ? $body['note'] : '';
		$err      = array();
		if ( ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
			$err['decision'] = 'Choose approve or reject.';
		}
		if ( ! is_string( $note ) || ( function_exists( 'mb_strlen' ) ? mb_strlen( $note ) : strlen( $note ) ) > 500 ) {
			$err['note'] = 'note must be a string of at most 500 characters.';
		}
		if ( $id <= 0 ) {
			return Response::error( 404, 'not_found', 'Not found.' );
		}
		if ( ! empty( $err ) ) {
			return Response::error( 400, 'validation_failed', 'The request is invalid.', $err );
		}
		if ( null === $this->d['store']->getWithdrawal( $id, false ) ) {
			return Response::error( 404, 'not_found', 'Not found.' );
		}
		try {
			$res = $this->d['ledger']->decideWithdrawal( $id, $decision, 0, trim( $note ), 'api:' . $key['key_id'] );
		} catch ( InvalidOperation $e ) {
			return Response::error( 409, 'conflict', 'The withdrawal is not pending or was already decided differently.' );
		}
		return Response::ok(
			array(
				'withdrawal_id'  => (int) $res['withdrawal_id'],
				'decision'       => $res['decision'],
				'status'         => $res['status'],
				'transaction_id' => isset( $res['transaction_id'] ) ? $res['transaction_id'] : null,
			)
		);
	}
}
