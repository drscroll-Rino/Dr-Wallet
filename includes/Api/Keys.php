<?php
/**
 * API key lifecycle.
 *
 * Why the stored value is a salt and not a hash of the secret: the server must RE-COMPUTE the request HMAC,
 * so it needs the signing secret itself; a one-way hash of it cannot do that. Instead the signing secret is
 * DERIVED on demand: secret = HMAC-SHA256(site_secret, "dr-wallet-api-v1|" key_id "|" salt). The table holds only
 * the per-key random salt, so a leak of the keys table alone reveals no secret; the site secret lives in a
 * non-autoloaded option. The admin sees the derived secret once, at creation.
 *
 * @package DrWallet
 */

namespace DrWallet\Api;

final class Keys {

	/** @var KeyStore */
	private $store;
	/** @var callable fn(): string site secret */
	private $siteSecret;
	/** @var callable fn(): string 'Y-m-d H:i:s' UTC */
	private $now;
	/** @var callable fn(int): string random bytes */
	private $random;

	public function __construct( KeyStore $store, callable $siteSecret, callable $now, ?callable $random = null ) {
		$this->store      = $store;
		$this->siteSecret = $siteSecret;
		$this->now        = $now;
		$this->random     = null === $random ? 'random_bytes' : $random;
	}

	/**
	 * @param string[] $scopes  Requested scopes (unknown ones are dropped).
	 * @return array{id:int,key_id:string,secret:string,scopes:string[],label:string} `secret` is shown once and never stored.
	 */
	public function create( string $label, array $scopes, int $createdBy ): array {
		$scopes = Policy::normalize( $scopes );
		if ( empty( $scopes ) ) {
			throw new \InvalidArgumentException( 'Choose at least one scope.' );
		}
		$label = self::cleanLabel( $label );
		if ( '' === $label ) {
			throw new \InvalidArgumentException( 'A label is required.' );
		}
		$keyId = bin2hex( (string) call_user_func( $this->random, 16 ) );
		$salt  = bin2hex( (string) call_user_func( $this->random, 32 ) );
		if ( 32 !== strlen( $keyId ) || 64 !== strlen( $salt ) ) {
			throw new \RuntimeException( 'Not enough random bytes.' );
		}
		$id = $this->store->insert(
			array(
				'key_id'       => $keyId,
				'secret_salt'  => $salt,
				'scopes'       => implode( ',', $scopes ),
				'status'       => 'active',
				'created_at'   => (string) call_user_func( $this->now ),
				'created_by'   => $createdBy,
				'last_used_at' => null,
				'label'        => $label,
			)
		);
		return array(
			'id'     => $id,
			'key_id' => $keyId,
			'secret' => $this->derive( $keyId, $salt ),
			'scopes' => $scopes,
			'label'  => $label,
		);
	}

	public function revoke( int $id ): bool {
		return $this->store->revoke( $id );
	}

	/** @return array[] Rows without any secret material. */
	public function all(): array {
		$out = array();
		foreach ( $this->store->all() as $r ) {
			unset( $r['secret_salt'] );
			$out[] = $r;
		}
		return $out;
	}

	/** Lookup callable for Signature::verify(): secret + status + scopes, or null. */
	public function lookup( string $keyId ): ?array {
		$row = $this->store->findByKeyId( $keyId );
		if ( null === $row ) {
			return null;
		}
		return array(
			'id'           => (int) $row['id'],
			'key_id'       => $row['key_id'],
			'label'        => (string) $row['label'],
			'secret'       => $this->derive( (string) $row['key_id'], (string) $row['secret_salt'] ),
			'status'       => (string) $row['status'],
			'scopes'       => Policy::parse( (string) $row['scopes'] ),
			'last_used_at' => isset( $row['last_used_at'] ) ? $row['last_used_at'] : null,
		);
	}

	/** Record use, at most once a minute per key (keeps GET traffic from writing on every request). */
	public function touch( array $key ): void {
		$now = (string) call_user_func( $this->now );
		if ( ! empty( $key['last_used_at'] ) && strtotime( $now . ' UTC' ) - strtotime( $key['last_used_at'] . ' UTC' ) < 60 ) {
			return;
		}
		$this->store->touch( (string) $key['key_id'], $now );
	}

	private function derive( string $keyId, string $salt ): string {
		$site = (string) call_user_func( $this->siteSecret );
		if ( strlen( $site ) < 32 ) {
			throw new \RuntimeException( 'The API site secret is missing or too short.' );
		}
		return hash_hmac( 'sha256', 'dr-wallet-api-v1|' . $keyId . '|' . $salt, $site );
	}

	/** Single line, max 100 chars. */
	public static function cleanLabel( string $label ): string {
		$label = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $label ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 100 ) : substr( $label, 0, 100 );
	}
}
