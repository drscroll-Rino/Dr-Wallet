<?php
/**
 * WordPress glue of the wallet actions: signup, product review, daily visit, referrals. Every credit goes through
 * ActionCredits (one Ledger operation per idempotency key). A failure is logged and never breaks registration,
 * comments or page views.
 *
 * NOT unit-tested (needs WordPress); keys, decisions and the credit itself are tested in Actions / Referrals / ActionCredits.
 *
 * @package DrWallet
 */

namespace DrWallet;

class ActionHooks {

	const META_VISIT_DAY   = '_dr_wallet_visit_day';
	const META_REF_CODE    = '_dr_wallet_ref_code';
	const META_REFERRED_BY = '_dr_wallet_referred_by';

	/** @var ActionCredits */
	private $credits;

	public function __construct( ActionCredits $credits ) {
		$this->credits = $credits;
	}

	public function register(): void {
		add_action( 'user_register', array( $this, 'on_user_register' ), 20, 1 );
		add_action( 'comment_post', array( $this, 'on_comment_post' ), 20, 3 );
		add_action( 'transition_comment_status', array( $this, 'on_comment_transition' ), 20, 3 );
		add_action( 'template_redirect', array( $this, 'on_page_view' ), 5 );
		add_action( 'woocommerce_account_dashboard', array( $this, 'render_referral_box' ) );
	}

	private function on(): bool {
		return Features::enabled( 'actions' );
	}

	/** Referral switch: `actions` master AND the referral action switch (cookie capture, rewards, My Account box). */
	private function referrals_on(): bool {
		return FeatureGate::referralsAllowed( Features::all(), (bool) Settings::action( 'referral' )['enabled'] );
	}

	private function log( string $what, \Throwable $e ): void {
		error_log( 'Dr Wallet: ' . $what . ' failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}

	/** Pay one action for $uid under $key; zero amounts pay nothing. */
	private function pay( string $source, string $cfgName, int $uid, string $key, string $details, array $extra = array(), string $role = 'main' ): void {
		$cfg    = Settings::action( $cfgName );
		$amount = 'referee' === $role ? $cfg['referee_amount'] : $cfg['amount'];
		if ( ! $cfg['enabled'] || ! $amount->isPositive() ) {
			return;
		}
		$this->credits->grant( $source, $uid, $key, $cfg['currency'], $amount, $cfg['expiry_days'], $details, $extra );
	}

	/* ---------------- signup + referral ---------------- */

	/** @param int $userId New user. */
	public function on_user_register( $userId ): void {
		$userId = (int) $userId;
		if ( $userId <= 0 || ! $this->on() ) {
			return;
		}
		try {
			$this->pay( 'signup', 'signup', $userId, Actions::signupKey( $userId ), 'Welcome bonus' );
		} catch ( \Throwable $e ) {
			$this->log( 'signup credit', $e );
		}
		try {
			$this->referral_for( $userId );
		} catch ( \Throwable $e ) {
			$this->log( 'referral credit', $e );
		}
	}

	private function secret(): string {
		return wp_salt( 'auth' ) . '|dr_wallet_ref';
	}

	private function referral_for( int $newUser ): void {
		if ( ! $this->referrals_on() || empty( $_COOKIE[ Referrals::COOKIE ] ) ) {
			return;
		}
		$referrer = Referrals::decodeCookie( sanitize_text_field( wp_unslash( $_COOKIE[ Referrals::COOKIE ] ) ), $this->secret() );
		if ( $referrer > 0 && false === get_userdata( $referrer ) ) {
			$referrer = 0; // The referrer no longer exists.
		}
		$already = '' !== (string) get_user_meta( $newUser, Tables::siteKey( self::META_REFERRED_BY ), true );
		if ( ! Referrals::eligible( $referrer, $newUser, $already ) ) {
			return;
		}
		$extra = array( 'referrer' => $referrer, 'referee' => $newUser );
		$this->pay( 'referral', 'referral', $referrer, Actions::referralKey( 'referrer', $newUser ), 'Referral reward (user #' . $newUser . ' joined)', $extra, 'referrer' );
		$this->pay( 'referral', 'referral', $newUser, Actions::referralKey( 'referee', $newUser ), 'Referral welcome bonus (invited by user #' . $referrer . ')', $extra, 'referee' );
		update_user_meta( $newUser, Tables::siteKey( self::META_REFERRED_BY ), $referrer );
		if ( ! headers_sent() ) {
			setcookie( Referrals::COOKIE, '', time() - DAY_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
		}
	}

	/* ---------------- reviews ---------------- */

	/**
	 * @param int        $commentId Comment id.
	 * @param int|string $approved  1, 0 or 'spam'.
	 * @param array      $data      Comment data.
	 */
	public function on_comment_post( $commentId, $approved, $data = array() ): void {
		$this->review( (int) $commentId, Actions::commentStatus( $approved ) );
	}

	/**
	 * @param string      $new     New status (approved, unapproved, spam, trash).
	 * @param string      $old     Old status.
	 * @param \WP_Comment $comment Comment.
	 */
	public function on_comment_transition( $new, $old, $comment ): void {
		if ( is_object( $comment ) && isset( $comment->comment_ID ) ) {
			$this->review( (int) $comment->comment_ID, Actions::commentStatus( $new ) );
		}
	}

	private function review( int $commentId, string $status ): void {
		if ( $commentId <= 0 || ! $this->on() ) {
			return;
		}
		$cfg = Settings::action( 'review' );
		if ( ! $cfg['enabled'] ) {
			return;
		}
		try {
			$c = get_comment( $commentId );
			if ( ! $c || 'product' !== get_post_type( (int) $c->comment_post_ID ) ) {
				return;
			}
			if ( ! Actions::reviewQualifies( $cfg['approved_only'], $status, (int) $c->comment_parent, (int) $c->user_id ) ) {
				return;
			}
			$this->pay( 'review', 'review', (int) $c->user_id, Actions::reviewKey( (int) $c->user_id, (int) $c->comment_post_ID ), 'Product review reward (product #' . (int) $c->comment_post_ID . ')', array( 'comment_id' => $commentId, 'product_id' => (int) $c->comment_post_ID ) );
		} catch ( \Throwable $e ) {
			$this->log( 'review credit', $e );
		}
	}

	/* ---------------- page views: referral cookie + daily visit ---------------- */

	public function on_page_view(): void {
		if ( ! $this->on() || is_admin() || wp_doing_ajax() || wp_doing_cron() || is_feed() || is_robots() || is_trackback() ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( 'GET' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
			return;
		}
		$this->capture_referral();
		$this->visit();
	}

	/** Remember the first valid `?dr_ref=` for 30 days (a later link does not replace it). */
	private function capture_referral(): void {
		if ( ! isset( $_GET[ Referrals::QUERY_VAR ] ) || ! $this->referrals_on() ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		if ( ! empty( $_COOKIE[ Referrals::COOKIE ] ) && Referrals::decodeCookie( sanitize_text_field( wp_unslash( $_COOKIE[ Referrals::COOKIE ] ) ), $this->secret() ) > 0 ) {
			return;
		}
		$ref      = Referrals::parseRef( sanitize_text_field( wp_unslash( $_GET[ Referrals::QUERY_VAR ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$referrer = $this->resolve_referrer( $ref );
		if ( $referrer <= 0 || $referrer === get_current_user_id() || headers_sent() ) {
			return;
		}
		setcookie( Referrals::COOKIE, Referrals::encodeCookie( $referrer, $this->secret() ), time() + Referrals::DAYS * DAY_IN_SECONDS, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, is_ssl(), true );
	}

	/** @param array{type:string,value:string} $ref Parsed value. @return int Existing referrer id or 0. */
	private function resolve_referrer( array $ref ): int {
		if ( 'id' === $ref['type'] ) {
			return false !== get_userdata( (int) $ref['value'] ) ? (int) $ref['value'] : 0;
		}
		if ( 'code' === $ref['type'] ) {
			$ids = get_users( array( 'meta_key' => self::META_REF_CODE, 'meta_value' => $ref['value'], 'number' => 1, 'fields' => 'ID' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
			return empty( $ids ) ? 0 : (int) $ids[0];
		}
		return 0;
	}

	private function visit(): void {
		$uid = get_current_user_id();
		if ( $uid <= 0 || ! Settings::action( 'visit' )['enabled'] ) {
			return;
		}
		$today = wp_date( 'Y-m-d' ); // Site time zone.
		if ( ! Actions::visitDue( (string) get_user_meta( $uid, Tables::siteKey( self::META_VISIT_DAY ), true ), $today ) ) {
			return;
		}
		try {
			$this->pay( 'visit', 'visit', $uid, Actions::visitKey( $uid, $today ), 'Daily visit reward (' . $today . ')', array( 'day' => $today ) );
			update_user_meta( $uid, Tables::siteKey( self::META_VISIT_DAY ), $today ); // Cheap pre-check only; the ledger key is the real guard.
		} catch ( \Throwable $e ) {
			$this->log( 'visit credit', $e );
		}
	}

	/* ---------------- My Account ---------------- */

	/** Referral code and link on the My Account dashboard. */
	public function render_referral_box(): void {
		$uid = get_current_user_id();
		if ( $uid <= 0 || ! $this->referrals_on() ) {
			return;
		}
		$code = (string) get_user_meta( $uid, self::META_REF_CODE, true );
		if ( ! preg_match( '/^[A-HJ-NP-Z2-9]{8}$/D', $code ) ) {
			$code = '';
			for ( $i = 0; $i < 5; $i++ ) {
				$try = Referrals::generateCode();
				if ( 0 === $this->resolve_referrer( array( 'type' => 'code', 'value' => $try ) ) ) {
					$code = $try;
					update_user_meta( $uid, self::META_REF_CODE, $code );
					break;
				}
			}
			if ( '' === $code ) {
				return;
			}
		}
		$link = add_query_arg( Referrals::QUERY_VAR, $code, home_url( '/' ) );
		echo '<div class="dr-wallet-referral"><h3>' . esc_html__( 'Invite friends', 'dr-wallet' ) . '</h3><p>' . esc_html__( 'Your referral code:', 'dr-wallet' ) . ' <strong>' . esc_html( $code ) . '</strong></p><p>' . esc_html__( 'Your referral link:', 'dr-wallet' ) . ' <code>' . esc_html( $link ) . '</code></p></div>';
	}
}
