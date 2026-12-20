<?php
/**
 * Bootstrap / wiring.
 *
 * @package DrWallet
 */

namespace DrWallet;

final class Plugin {

	/** @var Ledger|null */
	private static $ledger = null;
	/** @var BatchStore|null */
	private static $store = null;
	/** @var Checkout|null */
	private static $checkout = null;
	/** @var Codes\CodeService|null */
	private static $codes = null;
	/** @var Rules\RuleService|null */
	private static $rules = null;
	/** @var Api\Keys|null */
	private static $apiKeys = null;
	/** @var Api\Handler|null */
	private static $apiHandler = null;
	/** @var PlatformCredits|null */
	private static $platform = null;
	/** @var bool The wallet booted on this request (WooCommerce present, no legacy wallet plugin). */
	private static $ready = false;

	const MIGRATION_HOOK = 'dr_wallet_migrate_batch';
	const MIGRATION_DONE = 'dr_wallet_migration_done';
	const MIGRATION_SIZE = 100;
	const MIGRATION_FAILURES = 'dr_wallet_migration_failures';

	/** Entry point, hooked on plugins_loaded (priority 20, after WooCommerce and the legacy wallet plugin have loaded). */
	public static function boot(): void {
		Translations::register(); // Its own Arabic / English, on any WordPress version.
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );

		if ( self::legacy_wallet_active() ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice_legacy_wallet' ) );
			return; // Never double-process wallet operations.
		}
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'notice_woocommerce' ) );
			return;
		}

		Installer::maybe_upgrade();
		self::$ready = true;
		Connector\Events::$balanceFn = array( Connector\Connector::class, 'balanceOf' );
		add_action( 'admin_notices', array( __CLASS__, 'notice_legacy_currency' ) );

		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register_gateway' ) );
		add_action( Expiry::HOOK, array( __CLASS__, 'run_expiry' ) );
		add_action( Expiry::HOOK, array( Connector\Connector::class, 'purgeRefs' ) ); // Old connector refs.
		add_action( self::MIGRATION_HOOK, array( __CLASS__, 'run_migration_batch' ) );
		self::schedule_migration();
		self::checkout()->register();
		( new Topup( self::ledger() ) )->register();
		( new AccountWallet( self::ledger(), self::store(), new Api\WpdbTransactionReader(), new WpdbWithdrawalReader() ) )->register();
		( new Codes\Redeem( self::codes() ) )->register();
		( new Codes\BuyAsGift() )->register();
		( new Codes\GiftReserve() )->register();
		( new Codes\OrderGift() )->register();
		( new BonusGames() )->register();
		( new OneOffer() )->register();
		( new NoRefundConsent() )->register();
		( new ActionHooks( new ActionCredits( self::ledger() ) ) )->register();
		( new SellContentView( new SellContent( self::ledger(), new WpdbUnlockStore() ), self::ledger() ) )->register();
		( new Rules\Hooks( self::rules()->store(), self::ledger() ) )->register();
		( new Api\Rest( array( __CLASS__, 'api_handler' ) ) )->register();
		if ( is_admin() ) {
			( new Admin\Admin() )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'dr-wallet', CLI::class );
		}
	}

	/** Version of an asset file: the plugin version and the file's time, so every update gets a new URL (no stale CDN copy). */
	public static function assetVersion( string $rel ): string {
		$t = @filemtime( DR_WALLET_DIR . $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a missing file keeps the plugin version.
		return DR_WALLET_VERSION . ( $t ? '.' . $t : '' );
	}

	public static function load_textdomain(): void {
		// The plugin translates its own strings (Translations); the .mo file is only a fallback for other tools.
		load_plugin_textdomain( 'dr-wallet', false, dirname( plugin_basename( DR_WALLET_FILE ) ) . '/languages' );
	}

	public static function legacy_wallet_active(): bool {
		return function_exists( 'woo_wallet' )
			|| class_exists( 'WooWallet', false )
			|| class_exists( 'Woo_Wallet_Wallet', false )
			|| defined( 'WOO_WALLET_PLUGIN_FILE' );
	}

	public static function store(): BatchStore {
		if ( null === self::$store ) {
			self::$store = new WpdbStore();
		}
		return self::$store;
	}

	public static function ledger(): Ledger {
		if ( null === self::$ledger ) {
			self::$ledger = new Ledger( self::store(), array( 'text' => array( __CLASS__, 'history_text' ) ) );
		}
		return self::$ledger;
	}

	/** True once boot() has wired the wallet on this request. */
	public static function ready(): bool {
		return self::$ready;
	}

	/** @var Connector\Connector|null */
	private static $connector = null;

	/** Everything else for the connector (drwallet_wallet() and friends). */
	public static function connector(): Connector\Connector {
		if ( null === self::$connector ) {
			self::$connector = new Connector\Connector();
		}
		return self::$connector;
	}

	/** Connector functions for platform cashback (drwallet_credit() and friends). */
	public static function platform(): PlatformCredits {
		if ( null === self::$platform ) {
			self::$platform = new PlatformCredits(
				self::ledger(),
				array(
					'text'    => array( __CLASS__, 'history_text' ),
					'ready'   => array( __CLASS__, 'ready' ),
					'primary_currency' => static function (): string {
						$shop = Settings::store_currency();
						return Currency::isSupported( $shop ) ? $shop : Currency::base();
					},
					'display' => static function ( Money $m, string $currency ): string {
						if ( function_exists( 'wc_price' ) ) {
							return trim( html_entity_decode( wp_strip_all_tags( wc_price( (float) $m->toDecimalString( 2 ), array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' ) );
						}
						return $m->toDecimalString( 2 ) . ' ' . $currency;
					},
				)
			);
		}
		return self::$platform;
	}

	/**
	 * Translated history text written with a platform credit, its cancellation or its expiry ('' = English default).
	 *
	 * @param array $args ref.
	 */
	public static function history_text( string $kind, array $args ): string {
		$ref = isset( $args['ref'] ) ? (string) $args['ref'] : '';
		switch ( $kind ) {
			case 'credit':
				/* translators: %s: reference sent by the platform (usually the order number). */
				return sprintf( __( 'Cashback (reference %s)', 'dr-wallet' ), $ref );
			case 'cancel':
				/* translators: %s: reference sent by the platform (usually the order number). */
				return sprintf( __( 'Cashback cancelled (reference %s)', 'dr-wallet' ), $ref );
			case 'platform_expired':
				/* translators: %s: reference sent by the platform (usually the order number). */
				return sprintf( __( 'Cashback expired (reference %s)', 'dr-wallet' ), $ref );
		}
		return '';
	}

	public static function checkout(): Checkout {
		if ( null === self::$checkout ) {
			self::$checkout = new Checkout( self::ledger(), self::store() );
		}
		return self::$checkout;
	}

	public static function codes(): Codes\CodeService {
		if ( null === self::$codes ) {
			self::$codes = new Codes\CodeService( self::ledger(), new Codes\WpdbCodeStore() );
		}
		return self::$codes;
	}

	public static function rules(): Rules\RuleService {
		if ( null === self::$rules ) {
			self::$rules = new Rules\RuleService( self::ledger(), new Rules\WpdbRuleStore() );
		}
		return self::$rules;
	}

	public static function api_keys(): Api\Keys {
		if ( null === self::$apiKeys ) {
			self::$apiKeys = new Api\Keys(
				new Api\WpdbKeyStore(),
				array( Api\SiteSecret::class, 'get' ),
				static function () {
					return gmdate( 'Y-m-d H:i:s' );
				}
			);
		}
		return self::$apiKeys;
	}

	public static function api_handler(): Api\Handler {
		if ( null === self::$apiHandler ) {
			self::$apiHandler = new Api\Handler(
				array(
					'features'    => static function () {
						return Features::enabled( 'api' );
					},
					'keys'        => self::api_keys(),
					'cache'       => new Api\TransientCache(),
					'clock'       => 'time',
					'rate_limit'  => array( Settings::class, 'api_rate_limit' ),
					'ledger'      => self::ledger(),
					'store'       => self::store(),
					'codes'       => self::codes(),
					'codes_allowed' => static function ( string $type ) {
						return FeatureGate::codesAllowed( Features::all(), $type );
					},
					// Same storage and limit as the website's Redeem Code form: failures in the app and on the site add up.
					'throttle'    => Codes\Throttles::forCodes(),
					'tx_reader'   => new Api\WpdbTransactionReader(),
					'user_exists' => static function ( int $id ) {
						return false !== get_userdata( $id );
					},
					'notifier'    => array( Api\Notifier::class, 'send' ),
					'logger'      => static function ( string $msg ) {
						error_log( 'Dr Wallet API: ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
					},
				)
			);
		}
		return self::$apiHandler;
	}

	/** Queue the automatic legacy-balance migration until it reports that nothing is left. */
	/**
	 * The site that owns the legacy wallet balances. Always true on a single site. On a multisite, only the main site by
	 * default: the legacy balance meta lives in the network-wide user meta, so migrating it on every site would credit
	 * the same money once per site. Filter `dr_wallet_is_legacy_site` to choose another site.
	 */
	public static function is_legacy_site(): bool {
		$own = ! function_exists( 'is_multisite' ) || ! is_multisite() || is_main_site();
		return (bool) apply_filters( 'dr_wallet_is_legacy_site', $own );
	}

	public static function schedule_migration(): void {
		if ( ! self::is_legacy_site() || ! Settings::legacy_currency_known() ) {
			return;
		}
		if ( '1' === (string) get_option( self::MIGRATION_DONE, '' ) || wp_next_scheduled( self::MIGRATION_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + 60, self::MIGRATION_HOOK );
	}

	/**
	 * Cron callback: migrate the next batch of users that still hold a legacy balance. Safe to repeat (each user has an
	 * idempotency marker). Runs again in a minute while `more` is set. A user that fails is retried on later cycles, at
	 * most Migration::MAX_ATTEMPTS times, then skipped (and logged), so the job always finishes and marks itself done.
	 */
	public static function run_migration_batch(): void {
		if ( ! self::is_legacy_site() || ! Settings::legacy_currency_known() ) {
			return;
		}
		$failures = get_option( self::MIGRATION_FAILURES, array() );
		$failures = is_array( $failures ) ? $failures : array();
		try {
			$report = self::migration()->run( false, self::MIGRATION_SIZE, Migration::givenUp( $failures ) );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: migration batch failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			wp_schedule_single_event( time() + 300, self::MIGRATION_HOOK );
			return;
		}
		if ( ! empty( $report['errors'] ) ) {
			$failures = Migration::nextFailures( $failures, $report['errors'] );
			update_option( self::MIGRATION_FAILURES, $failures, false );
			foreach ( $report['errors'] as $uid => $msg ) {
				error_log( 'Dr Wallet: migrating user ' . (int) $uid . ' failed (attempt ' . (int) $failures[ (int) $uid ] . '): ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
		}
		if ( ! empty( $report['more'] ) || ! empty( $report['errors'] ) ) {
			wp_schedule_single_event( time() + ( empty( $report['more'] ) ? 900 : 60 ), self::MIGRATION_HOOK );
			return;
		}
		update_option( self::MIGRATION_DONE, '1' );
	}

	public static function migration(): Migration {
		return new Migration( self::ledger(), self::store() );
	}

	/** @param string[] $gateways Registered gateway classes. */
	public static function register_gateway( $gateways ) {
		$gateways[] = Gateway::class;
		return $gateways;
	}

	/** Hourly cron callback. */
	public static function run_expiry(): void {
		$expiry = new Expiry(
			self::ledger(),
			self::store(),
			array( 'notifier' => array( __CLASS__, 'send_expiry_notice' ) )
		);
		$expiry->run();
	}

	/**
	 * Email one expiry notice. Returns true when wp_mail accepted it.
	 *
	 * @param array $batch Batch row.
	 */
	public static function send_expiry_notice( array $batch ): bool {
		if ( Settings::mute_customer_emails() ) {
			return true; // Social sends the message (event credit.expiring); the batch counts as notified.
		}
		$user = get_userdata( (int) $batch['user_id'] );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return false;
		}
		Translations::pushUser( (int) $user->ID );
		$amount  = Money::fromDecimalString( (string) $batch['remaining'] )->toDecimalString( 2 ) . ' ' . $batch['currency'];
		$when    = get_date_from_gmt( (string) $batch['expires_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
		/* translators: %s: amount with currency code. */
		$subject = sprintf( __( 'Your wallet balance of %s expires soon', 'dr-wallet' ), $amount );
		/* translators: 1: customer name, 2: amount, 3: expiry date, 4: site name. */
		$body = sprintf(
			__( "Hello %1\$s,\n\n%2\$s of your wallet balance will expire on %3\$s.\nUse it before then on your next order at %4\$s.", 'dr-wallet' ),
			$user->display_name,
			$amount,
			$when,
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
		Translations::pop();
		return (bool) wp_mail( $user->user_email, $subject, $body );
	}

	public static function notice_legacy_wallet(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Dr Wallet is disabled because the legacy wallet plugin is still active. Deactivate it (its tables are kept and read by Dr Wallet) to avoid double-processing wallet balances.', 'dr-wallet' ) . '</p></div>';
	}

	/** The old balances wait until their currency is known (the shop currency is not a wallet currency). */
	public static function notice_legacy_currency(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::is_legacy_site() || Settings::legacy_currency_known() || '1' === (string) get_option( self::MIGRATION_DONE, '' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Dr Wallet: old wallet balances are not moved yet because their currency is unknown (the shop currency is not a wallet currency). Choose "Legacy balance currency" in Dr Wallet > Settings.', 'dr-wallet' ) . '</p></div>';
	}

	public static function notice_woocommerce(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Dr Wallet requires WooCommerce to be installed and active.', 'dr-wallet' ) . '</p></div>';
	}
}
