<?php
/**
 * WooCommerce side of GiftIssuer for one buyer order. NOT unit-tested (needs WooCommerce); it only does what
 * GiftIssuer tells it to, in the order GiftIssuer decides.
 *
 * The lock is one row in dr_wallet_operations (UNIQUE idempotency_key, INSERT IGNORE): the database itself lets
 * exactly one request through, whatever the order cache says. Plaintext codes pass through memory only: they are
 * sealed before they are stored and never reach a note, a log line, an audit row or a meta value.
 *
 * @package DrWallet
 */

namespace DrWallet\Codes;

use DrWallet\BatchStore;

final class WcGiftPort implements GiftPort {

	/** @var \WC_Order */
	private $order;
	/** @var CodeService */
	private $codes;
	/** @var BatchStore */
	private $store;
	/** @var int */
	private $buyer;
	/** @var string */
	private $key = '';

	/** @param \WC_Order $order The buyer's paid order. */
	public function __construct( $order, CodeService $codes, BatchStore $store ) {
		$this->order = $order;
		$this->codes = $codes;
		$this->store = $store;
		$this->buyer = (int) $order->get_user_id();
	}

	public function lock(): bool {
		$fresh = wc_get_order( (int) $this->order->get_id() );
		$prev  = $fresh ? (int) $fresh->get_meta( BuyAsGift::ORDER_ISSUING_AT ) : 0; // Read before this run writes it.
		$this->order->update_meta_data( BuyAsGift::ORDER_ISSUING_AT, time() ); // Saved BEFORE taking the key.
		$this->order->save();
		$this->key = 'gift:issue:order:' . (int) $this->order->get_id() . ':' . (int) $this->order->get_meta( BuyAsGift::ORDER_ATTEMPT );
		if ( ! $this->store->reserveOperation( $this->key, 'gift_issue', $this->buyer, gmdate( 'Y-m-d H:i:s' ) ) ) {
			// Taken, but nothing was ever marked on the order and the run that took it started over 10 minutes ago: it
			// died between the two steps. A new attempt starts (nothing was created under the old one).
			$now = wc_get_order( (int) $this->order->get_id() );
			if ( ! $now || '' !== (string) $now->get_meta( BuyAsGift::ORDER_ISSUED ) || $prev <= 0 || $prev > time() - 600 ) {
				return false;
			}
			$this->order->update_meta_data( BuyAsGift::ORDER_ATTEMPT, (int) $this->order->get_meta( BuyAsGift::ORDER_ATTEMPT ) + 1 );
			$this->order->save();
			$this->key = 'gift:issue:order:' . (int) $this->order->get_id() . ':' . (int) $this->order->get_meta( BuyAsGift::ORDER_ATTEMPT );
			if ( ! $this->store->reserveOperation( $this->key, 'gift_issue', $this->buyer, gmdate( 'Y-m-d H:i:s' ) ) ) {
				return false;
			}
		}
		$this->order->update_meta_data( BuyAsGift::ORDER_ISSUED, 'issuing' ); // The marker is on the order before anything exists.
		$this->order->save();
		return true;
	}

	/** Published product (and parent) for a line, or an exception. */
	private function product( array $line ) {
		$product = wc_get_product( (int) ( ! empty( $line['variation_id'] ) ? $line['variation_id'] : $line['product_id'] ) );
		$parent  = ( $product && $product->get_parent_id() > 0 ) ? wc_get_product( $product->get_parent_id() ) : null;
		if ( ! $product || 'publish' !== $product->get_status() || ( $product->get_parent_id() > 0 && ( ! $parent || 'publish' !== $parent->get_status() ) ) ) {
			throw new \RuntimeException( 'Gift product is unavailable.' );
		}
		return $product;
	}

	public function createRecipientOrder( int $recipient, array $lines ): int {
		$user = get_userdata( $recipient );
		if ( ! $user || $recipient === $this->buyer ) {
			throw new \RuntimeException( 'Gift recipient is unavailable.' );
		}
		$order = wc_create_order( array( 'customer_id' => $recipient, 'status' => 'pending', 'created_via' => 'dr-wallet-gift-send' ) );
		if ( is_wp_error( $order ) ) {
			throw new \RuntimeException( $order->get_error_message() );
		}
		try {
			foreach ( $lines as $line ) {
				$order->add_product( $this->product( $line ), (int) $line['qty'] );
			}
			$order->set_billing_first_name( (string) get_user_meta( $recipient, 'billing_first_name', true ) );
			$order->set_billing_last_name( (string) get_user_meta( $recipient, 'billing_last_name', true ) );
			$order->set_billing_phone( (string) get_user_meta( $recipient, 'billing_phone', true ) );
			$order->set_billing_email( (string) $user->user_email );
			$order->set_payment_method_title( __( 'Paid as a gift by another customer', 'dr-wallet' ) );
			$order->update_meta_data( BuyAsGift::RECIPIENT_META, (int) $this->order->get_id() );
			$order->calculate_totals( false );
			$order->save();
		} catch ( \Throwable $e ) {
			$order->delete( true );
			throw $e;
		}
		return (int) $order->get_id();
	}

	public function discardRecipientOrder( int $orderId ): void {
		$order = wc_get_order( $orderId );
		if ( $order && (int) $order->get_meta( BuyAsGift::RECIPIENT_META ) === (int) $this->order->get_id() ) {
			$order->delete( true );
		}
	}

	public function createCode( array $line ): array {
		$spec = CodeService::validateSpec(
			array(
				'type'     => 'gift_card_game',
				'max_uses' => '1',
				'rules'    => array( 'product_id' => (int) $line['product_id'], 'variation_id' => (int) $line['variation_id'], 'paid_by_order' => (int) $this->order->get_id() ),
				'notes'    => 'Buy as a gift, order #' . (int) $this->order->get_id(),
			),
			gmdate( 'Y-m-d H:i:s' )
		);
		if ( ! empty( $spec['errors'] ) ) {
			throw new \RuntimeException( 'Gift code spec refused: ' . implode( ' ', $spec['errors'] ) );
		}
		$res = $this->codes->create( $this->buyer, $spec['spec'], 1, true );
		return array( 'id' => (int) $res['ids'][0], 'plain' => (string) $res['codes'][0] );
	}

	public function disableCode( int $codeId ): void {
		$this->codes->revokeUnused( $this->buyer, array( $codeId ), 'gift issue rolled back' );
	}

	public function commit( array $result ): void {
		$key    = SecretBox::key( Secret::get() );
		$sealed = array();
		$ids    = array();
		foreach ( $result['codes'] as $code ) {
			$ids[]    = (int) $code['id'];
			$sealed[] = array(
				'id'     => (int) $code['id'],
				'sealed' => SecretBox::seal( (string) $code['plain'], $key ),
				'sent'   => '' !== (string) $code['email'] ? 1 : 0,
			);
		}
		$orders = array();
		foreach ( $result['orders'] as $o ) {
			$orders[] = (int) $o['id'];
		}
		$this->order->update_meta_data( BuyAsGift::ORDER_CODES, $sealed );
		$this->order->update_meta_data( BuyAsGift::ORDER_CODE_ID, $ids );
		$this->order->update_meta_data( BuyAsGift::ORDER_ORDERS, $orders );
		$this->order->update_meta_data( BuyAsGift::ORDER_ISSUED, 'done' );
		$this->order->save();
		$this->store->completeOperation( $this->key, array( 'codes' => $ids, 'orders' => $orders ) );
		/* translators: 1: number of gift codes issued, 2: number of gift orders created. */
		$this->order->add_order_note( sprintf( __( 'Buy as a gift: %1$d code(s) issued, %2$d gift order(s) created.', 'dr-wallet' ), count( $ids ), count( $orders ) ) );
	}

	public function fail( string $reason ): void {
		error_log( 'Dr Wallet: gift issuing rolled back for order ' . (int) $this->order->get_id() . ': ' . $reason ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		try {
			$this->order->update_meta_data( BuyAsGift::ORDER_ISSUED, 'failed' );
			$this->order->delete_meta_data( BuyAsGift::ORDER_CODES );
			$this->order->delete_meta_data( BuyAsGift::ORDER_CODE_ID );
			$this->order->delete_meta_data( BuyAsGift::ORDER_ORDERS );
			$this->order->save();
			$this->order->add_order_note( __( 'Buy as a gift: issuing FAILED and was undone, so nothing was issued. Fix the cause, then use the order action "Buy as a gift: issue the gift again".', 'dr-wallet' ) );
		} catch ( \Throwable $e ) {
			error_log( 'Dr Wallet: could not mark the failed gift order ' . (int) $this->order->get_id() . ': ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	public function activate( array $result ): void {
		$sender = get_userdata( $this->buyer );
		$from   = $sender ? (string) $sender->display_name : '';
		foreach ( $result['orders'] as $o ) {
			try {
				$this->activateOrder( (int) $o['id'], (int) $o['recipient'], $from );
			} catch ( \Throwable $e ) {
				error_log( 'Dr Wallet: gift order ' . (int) $o['id'] . ' could not be activated: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
				/* translators: %d: order number of the gift order. */
				$this->order->add_order_note( sprintf( __( 'Buy as a gift: gift order #%d was created but could NOT be set to processing or announced. Check it.', 'dr-wallet' ), (int) $o['id'] ) );
			}
		}
		$perEmail = array();
		foreach ( $result['codes'] as $code ) {
			if ( '' !== (string) $code['email'] ) {
				$perEmail[ (string) $code['email'] ][] = $code;
			}
		}
		foreach ( $perEmail as $email => $codes ) {
			$sent = false;
			try {
				$sent = $this->mailCodes( (string) $email, $codes, $from );
			} catch ( \Throwable $e ) {
				error_log( 'Dr Wallet: gift code email failed for order ' . (int) $this->order->get_id() . ': ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
			$this->order->add_order_note(
				$sent
					? __( 'Buy as a gift: the gift code email was sent to the recipient. The buyer also sees the code on the order page until it is used.', 'dr-wallet' )
					: __( 'Buy as a gift: the gift code email could NOT be sent. The buyer sees the code on the order page.', 'dr-wallet' )
			);
		}
	}

	/** Recipient order: paid by the buyer's order, processing, and the recipient is told. No code is involved. */
	private function activateOrder( int $orderId, int $recipient, string $from ): void {
		$order = wc_get_order( $orderId );
		$user  = get_userdata( $recipient );
		if ( ! $order || ! $user ) {
			throw new \RuntimeException( 'Gift order or recipient missing.' );
		}
		$order->set_date_paid( time() );
		if ( method_exists( $order, 'set_order_stock_reduced' ) ) {
			$order->set_order_stock_reduced( true ); // The buyer's order already took the stock.
		}
		$order->save();
		/* translators: %s: sender name. */
		$order->add_order_note( sprintf( __( 'Buy as a gift from %s.', 'dr-wallet' ), $from ) );
		$order->update_status( 'processing', __( 'Gift order: paid by the buyer.', 'dr-wallet' ) );
		/* translators: %d: order number of the gift order. */
		$this->order->add_order_note( sprintf( __( 'Buy as a gift: gift order #%d was created for the customer.', 'dr-wallet' ), $orderId ) );

		\DrWallet\Translations::pushUser( (int) $user->ID );
		/* translators: %1$s: sender name. */
		$body = sprintf( __( 'Good news! %1$s bought you a gift.', 'dr-wallet' ), $from ) . "\n\n";
		foreach ( $order->get_items() as $item ) {
			/* translators: 1: product name, 2: quantity. */
			$body .= sprintf( __( 'Gift: %1$s x %2$d', 'dr-wallet' ), $item->get_name(), (int) $item->get_quantity() ) . "\n";
		}
		/* translators: %1$s: order number. */
		$body .= sprintf( __( 'Your order #%1$s is now processing, and we are working on it. We will send you the delivery details on this order.', 'dr-wallet' ), $order->get_order_number() ) . "\n\n"
			/* translators: %1$s: link to the order. */
			. sprintf( __( 'You can see it in your account: %1$s', 'dr-wallet' ), $order->get_view_order_url() ) . "\n";
		$subject = __( 'A game gift order was placed for you', 'dr-wallet' );
		\DrWallet\Translations::pop();
		if ( ! \DrWallet\Settings::mute_customer_emails() ) { // Social sends its own message from the events.
			wp_mail( $user->user_email, $subject, $body );
		}
	}

	/**
	 * Recipient without an account: the codes go to their email (this is the only place a plaintext code leaves the
	 * server besides the buyer's order page).
	 *
	 * @param array[] $codes plain, product_id, variation_id.
	 */
	private function mailCodes( string $email, array $codes, string $from ): bool {
		\DrWallet\Translations::pushSite(); // No account: the site's language.
		$names = array();
		foreach ( $codes as $code ) {
			$product = wc_get_product( (int) ( $code['variation_id'] ? $code['variation_id'] : $code['product_id'] ) );
			$name    = $product ? $product->get_name() : '';
			$names[ $name ][] = (string) $code['plain'];
		}
		/* translators: %1$s: sender name. */
		$body = sprintf( __( 'Good news! %1$s bought you a gift.', 'dr-wallet' ), $from ) . "\n\n";
		foreach ( $names as $name => $plains ) {
			/* translators: 1: product name, 2: quantity. */
			$body .= sprintf( __( 'Gift: %1$s x %2$d', 'dr-wallet' ), $name, count( $plains ) ) . "\n";
			foreach ( $plains as $plain ) {
				/* translators: %s: the gift code. */
				$body .= sprintf( __( 'Your gift code: %s', 'dr-wallet' ), $plain ) . "\n";
			}
			$body .= "\n";
		}
		/* translators: %s: link to the Redeem Code page. */
		$body .= sprintf( __( 'To use it, create an account or log in, then enter the code on the Redeem Code page: %s', 'dr-wallet' ), wc_get_account_endpoint_url( Redeem::ENDPOINT ) ) . "\n"
			. __( 'Each code works once.', 'dr-wallet' ) . "\n";
		$subject = __( 'You received a game gift code', 'dr-wallet' );
		\DrWallet\Translations::pop();
		return (bool) wp_mail( $email, $subject, $body );
	}
}
