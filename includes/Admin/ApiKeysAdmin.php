<?php
/**
 * WooCommerce > Dr Wallet > API: create (secret shown once), list, revoke API keys.
 *
 * Order in every handler: capability `manage_woocommerce` FIRST, then nonce, then input.
 * The secret exists only in the response to the create request (no redirect, no transient, no log, not stored).
 * NOT unit-tested (needs WordPress); the pure parts are Api\Keys, Api\Policy, Api\Signature.
 *
 * @package DrWallet
 */

namespace DrWallet\Admin;

use DrWallet\Api\Keys;
use DrWallet\Api\Policy;
use DrWallet\Features;
use DrWallet\Plugin;

class ApiKeysAdmin {

	const CAP = 'manage_woocommerce';

	/** @var Keys */
	private $keys;
	/** @var array|null Created key (with the one-time secret) for the current response only. */
	private static $created = null;
	/** @var string[] */
	private static $errors = array();

	public function __construct( Keys $keys ) {
		$this->keys = $keys;
	}

	public function register(): void {
		add_action( 'admin_post_dr_wallet_api_key_revoke', array( $this, 'handle_revoke' ) );
	}

	private function deny(): void {
		wp_die( esc_html__( 'You are not allowed to do this.', 'dr-wallet' ), '', array( 'response' => 403 ) );
	}

	private function url(): string {
		return add_query_arg( array( 'page' => 'dr-wallet', 'tab' => 'api' ), admin_url( 'admin.php' ) );
	}

	/** Audit row for key management. Payload never contains the secret or the salt. */
	private function audit( string $action, array $payload ): void {
		try {
			Plugin::store()->insertAudit(
				array(
					'actor_id'   => get_current_user_id(),
					'action'     => $action,
					'user_id'    => null,
					'payload'    => $payload,
					'created_at' => gmdate( 'Y-m-d H:i:s' ),
				)
			);
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: API key audit failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	private function flash( string $type, string $msg ): void {
		$key    = 'dr_wallet_flash_' . get_current_user_id();
		$list   = get_transient( $key );
		$list   = is_array( $list ) ? $list : array();
		$list[] = array( $type, $msg );
		set_transient( $key, $list, 120 );
	}

	/** @return array<string,string> scope => label */
	private function scopeLabels(): array {
		return array(
			'balance:read'      => __( 'Read customer balances', 'dr-wallet' ),
			'transactions:read' => __( 'Read customer transactions', 'dr-wallet' ),
			'company:read'      => __( 'Read company data (placeholder, not implemented yet)', 'dr-wallet' ),
			'codes:redeem'      => __( 'Redeem wallet codes for a customer (mobile app)', 'dr-wallet' ),
			'admin:write'       => __( 'Adjust balances and decide withdrawals (powerful: moves money)', 'dr-wallet' ),
		);
	}

	/** Runs on load-{page}, before any output. Creates a key on POST. */
	public function on_load(): void {
		if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) || empty( $_POST['dr_wallet_api_key_create'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( ! current_user_can( self::CAP ) ) { // Capability first, before any input is read.
			$this->deny();
		}
		check_admin_referer( 'dr_wallet_api_key_create' );
		nocache_headers();

		$token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- verified above.
		if ( '' === $token || get_transient( 'dr_wallet_apitoken_' . $token ) ) {
			self::$errors[] = __( 'This form was already submitted. The secret is shown only once; check the list instead of resubmitting.', 'dr-wallet' );
			return;
		}
		$label  = isset( $_POST['label'] ) ? Keys::cleanLabel( sanitize_text_field( wp_unslash( $_POST['label'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$scopes = isset( $_POST['scopes'] ) ? Policy::normalize( array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['scopes'] ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		if ( '' === $label ) {
			self::$errors[] = __( 'A label is required.', 'dr-wallet' );
		}
		if ( empty( $scopes ) ) {
			self::$errors[] = __( 'Choose at least one scope.', 'dr-wallet' );
		}
		if ( ! empty( self::$errors ) ) {
			return;
		}
		try {
			set_transient( 'dr_wallet_apitoken_' . $token, 1, DAY_IN_SECONDS );
			self::$created = $this->keys->create( $label, $scopes, get_current_user_id() );
			$this->audit(
				'api_key_created',
				array(
					'key_row_id' => (int) self::$created['id'],
					'key_id'     => self::$created['key_id'],
					'label'      => self::$created['label'],
					'scopes'     => implode( ',', self::$created['scopes'] ),
				)
			);
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: API key creation failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			self::$errors[] = __( 'The key could not be created. See the error log.', 'dr-wallet' );
		}
	}

	public function handle_revoke(): void {
		if ( ! current_user_can( self::CAP ) ) {
			$this->deny();
		}
		$id = isset( $_POST['key_row_id'] ) ? absint( $_POST['key_row_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- the nonce action embeds the row id; verified next.
		check_admin_referer( 'dr_wallet_api_key_revoke_' . $id );
		if ( $id > 0 && $this->keys->revoke( $id ) ) {
			$this->audit( 'api_key_revoked', array( 'key_row_id' => $id ) );
			$this->flash( 'success', __( 'API key revoked.', 'dr-wallet' ) );
		} else {
			$this->flash( 'error', __( 'The key was not found or is already revoked.', 'dr-wallet' ) );
		}
		wp_safe_redirect( $this->url() );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			$this->deny();
		}
		foreach ( self::$errors as $e ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $e ) );
		}
		if ( ! Features::enabled( 'api' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The Application API is turned off: every endpoint answers 503. Turn on "Application API" under Settings > Features when you are ready.', 'dr-wallet' ) . '</p></div>';
		}
		if ( null !== self::$created ) {
			$c = self::$created;
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Copy the secret now. It is shown only this once and cannot be recovered. If it is lost, revoke the key and create a new one.', 'dr-wallet' ) . '</strong></p>';
			echo '<p>' . esc_html__( 'Key ID', 'dr-wallet' ) . '<br /><input type="text" readonly size="48" class="drw-code" value="' . esc_attr( $c['key_id'] ) . '" onfocus="this.select()" /></p>';
			echo '<p>' . esc_html__( 'Secret', 'dr-wallet' ) . '<br /><input type="text" readonly size="72" class="drw-code" value="' . esc_attr( $c['secret'] ) . '" onfocus="this.select()" autocomplete="off" /></p></div>';
		}

		echo '<div class="drw-card"><h2>' . esc_html__( 'Create an API key', 'dr-wallet' ) . '</h2>';
		echo '<form method="post" class="drw-form" novalidate action="' . esc_url( $this->url() ) . '">';
		wp_nonce_field( 'dr_wallet_api_key_create' );
		echo '<input type="hidden" name="dr_wallet_api_key_create" value="1" /><input type="hidden" name="token" value="' . esc_attr( wp_generate_uuid4() ) . '" />';
		echo '<div class="drw-row"><label>' . esc_html__( 'Label', 'dr-wallet' ) . '</label><div><input type="text" name="label" maxlength="100" /><p class="description">' . esc_html__( 'For example "DrSocial production".', 'dr-wallet' ) . '</p></div></div>';
		echo '<div class="drw-row"><label>' . esc_html__( 'Scopes', 'dr-wallet' ) . '</label><div>';
		foreach ( $this->scopeLabels() as $scope => $label ) {
			printf( '<p><label><input type="checkbox" name="scopes[]" value="%s" /> <code>%s</code> %s</label></p>', esc_attr( $scope ), esc_html( $scope ), esc_html( $label ) );
		}
		echo '</div></div><p><button class="button button-primary">' . esc_html__( 'Create key', 'dr-wallet' ) . '</button></p></form></div>';

		echo '<div class="drw-card"><h2>' . esc_html__( 'API keys', 'dr-wallet' ) . '</h2>';
		$rows = $this->keys->all();
		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'No keys yet.', 'dr-wallet' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Label', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Key ID', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Scopes', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Status', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Created', 'dr-wallet' ) . '</th><th>' . esc_html__( 'Last used', 'dr-wallet' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$active = 'active' === $r['status'];
			echo '<tr><td>' . esc_html( $r['label'] ) . '</td><td><code>' . esc_html( $r['key_id'] ) . '</code></td><td>' . esc_html( str_replace( ',', ', ', (string) $r['scopes'] ) ) . '</td><td>' . esc_html( $active ? __( 'Active', 'dr-wallet' ) : __( 'Revoked', 'dr-wallet' ) ) . '</td>';
			echo '<td>' . esc_html( get_date_from_gmt( $r['created_at'], 'Y-m-d H:i' ) ) . '</td><td>' . esc_html( empty( $r['last_used_at'] ) ? __( 'Never', 'dr-wallet' ) : get_date_from_gmt( $r['last_used_at'], 'Y-m-d H:i' ) ) . '</td><td>';
			if ( $active ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Revoke this key? Applications using it stop working immediately.', 'dr-wallet' ) ) . '\');">';
				wp_nonce_field( 'dr_wallet_api_key_revoke_' . (int) $r['id'] );
				echo '<input type="hidden" name="action" value="dr_wallet_api_key_revoke" /><input type="hidden" name="key_row_id" value="' . esc_attr( (string) (int) $r['id'] ) . '" /><button class="button">' . esc_html__( 'Revoke', 'dr-wallet' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
