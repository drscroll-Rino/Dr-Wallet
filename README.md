# Dr Wallet

WordPress / WooCommerce wallet plugin that replaces TeraWallet. It reads and keeps writing the
existing TeraWallet tables, so no history is lost, and adds a batch-based, two-currency (USD / EGP) balance.

**Status: Phase 3 (coupons and gift cards).** The REST API (`dr-wallet/v1`) comes in a later phase.

## Requirements

- PHP 7.4+, WordPress 6.4+, WooCommerce 8.0+ (HPOS compatible)
- The TeraWallet tables (`{prefix}woo_wallet_transactions`) must exist; Dr Wallet never creates, alters or drops them.
- TeraWallet must be **deactivated** before Dr Wallet runs: while it is active Dr Wallet shows an admin notice
  and does nothing, so balances are never double-processed.

## How it works

### Balance = batches
The balance is a set of batches (`{prefix}dr_wallet_batches`), not one number. Each batch has a currency, an original
amount, a `remaining` amount, an optional expiry (`expires_at`, NULL = open), an optional scope
(`{"products":[ids],"categories":[ids]}`, NULL = any product) and a source (`legacy_migration`, `topup`, `admin`,
`refund`, `cashback`, `transfer_in`, ...). Balance per currency = sum of `remaining` over `active`, non-expired batches.
A batch reaching 0 becomes `exhausted`; a due batch becomes `expired`. Every consumption is logged in
`dr_wallet_batch_usages`.

### Money
Amounts are integers in units of 1e-8 (`Money`), stored as `DECIMAL(16,8)`; no floats are used for stored or compared amounts.
`dr_wallet_usd_egp_rate` = EGP per 1 USD. Conversions use the rate at the moment of the operation, round half-up to
2 decimals in the target currency, and the order-currency original amount/currency/rate are recorded on the
`woo_wallet_transactions` row. If the rate is unset (or <= 0), conversion throws `RateNotConfigured`; at checkout, batches in the
other currency are simply not used.

### Spending order (Allocator)
1. Batches **with** an expiry first, soonest expiry first; 2. open batches last; ties: older id first.
A scoped batch can only pay for matching cart items (product id/variation id or one of its categories), never for shipping/fees.
Cross-currency: the batch debit is computed first (converted, rounded to 2 decimals in the batch currency) and the order-currency
coverage is derived from it, truncated (not rounded up) to whole cents, so it is never worth more than the debit and never exceeds the need.

### Ledger
Every write (`credit`, `debit`, `spendForOrder`, `transfer`, `refundToWallet`, `cashback`, `expireDueBatches`,
`requestWithdrawal`, `decideWithdrawal`) is one DB transaction: user batch rows locked `FOR UPDATE` (two users in ascending id order),
idempotency key stored in `dr_wallet_operations` (UNIQUE) inside the same transaction, usages + `woo_wallet_transactions` rows written,
legacy mirror updated, audit row for admin/migration/expiry/withdrawal/transfer. A repeated key returns the stored result and writes nothing.
Transfers and withdrawals only use **unscoped** batches. A negative balance is impossible: `InsufficientBalance` is thrown before any write.

### Checkout
- Partial: the customer ticks "Use my wallet balance"; the Allocator-covered amount becomes a negative cart fee ("Wallet balance")
  and the rest is paid with the selected gateway. The allocation is stored on the order (`_dr_wallet_allocation`) and spent on
  `processing` / `on-hold` / `completed` (key `order:{id}:spend`).
- Full: the `Dr Wallet` gateway (`dr_wallet`) is offered only when the eligible balance covers the whole cart.
- Cancelled / refunded / failed orders: the spent batch amounts are returned as a new `refund` batch (`dr_wallet_refund_expiry_days`).

### Expiry
WP-Cron `dr_wallet_expiry_tick` (hourly): due batches get remaining 0 / status `expired`, a usage `expiry`, a `wallet_expired` debit row, an audit row
and the mirror is refreshed (idempotent per batch). Customers get one email per batch inside `dr_wallet_expiry_notice_hours` (default 48);
disable with feature `expiry_notice`. All datetimes are stored in UTC.

### Feature toggles
Option `dr_wallet_features`: `topup` (default **off**), `wallet_payment`, `cashback`, `refunds`, `transfers`, `withdrawals`, `expiry`, `expiry_notice`.
Defaults: on for `wallet_payment`, `refunds`, `expiry`, `expiry_notice`; off for `topup`, `cashback`, `transfers`, `withdrawals`.
A disabled feature makes its ledger operation throw `FeatureDisabled` and the hooks do nothing. Phase 2 adds the UI.

### Cashback
`dr_wallet_cashback_type` (`percent`|`fixed`), `dr_wallet_cashback_value`, `dr_wallet_cashback_max` (0 = no cap),
`dr_wallet_cashback_expiry_days` (0 = open). Credited once per order on `woocommerce_order_status_completed`
(key `cashback:order:{id}`), never more than the order total, based on the order total (so amounts paid from the wallet earn nothing).

## Codes (coupons and gift cards)

One code system, three types, all in `{prefix}dr_wallet_codes` (+ `{prefix}dr_wallet_code_usages`). Manage them under
**WooCommerce > Dr Wallet > Codes**; customers use the My Account endpoint `dr-wallet-redeem` ("Redeem a code").

### Code format and the one-time plaintext
- A code is 20 bytes from `random_bytes` (160 bits) shown as 32 characters of a look-alike-free base32 alphabet in 8 dash-separated groups (`ABCD-EFGH-...`).
- **Only a hash is stored**: `hash_hmac('sha256', normalisedCode, secret)`. The secret is generated once with `random_bytes` and kept in option
  `dr_wallet_code_secret` (autoload off). **Back it up with the database: without it no existing code can be matched.**
- Normalisation (trim, uppercase, strip spaces and dashes) happens before hashing, so case and dashes do not matter. Lookup is by hash, then compared again with `hash_equals`.
- The plaintext exists only in the request that creates it. One code is printed in that response (no redirect, no transient, not in the audit log, not in the stored
  operation result). A batch (1-500) is streamed in that same response as `text/csv` (`dr-wallet-codes-<UTC timestamp>.csv`, columns `id,code`). Nothing keeps it afterwards;
  a lost code means creating a new one. A per-form token blocks a double submit from creating twice.

### Rate limit
Failed lookups count per IP **and** per user (transients keyed by a hash of the IP / user id). Default 10 failures per 15 minutes
(`dr_wallet_code_attempts_max`, Settings tab). Either bucket full blocks the form until the oldest failure leaves the window. A successful redemption resets nothing.
All failures (unknown, disabled, expired, used up, locked) show the same "Invalid code" message, so a code's existence is not revealed.
The IP is `REMOTE_ADDR`; behind a reverse proxy make sure WordPress sees the real client address.

### Types
- **`wallet_credit`**: credits a new `coupon` batch. **The credit is made in the code's own currency (USD or EGP) with no conversion**, whatever currencies the customer holds.
  The batch expires after `rules.batch_expiry_days` (0 = open). Requires: active, inside `valid_from`/`valid_until`, user matches `locked_user_id` if set, uses left.
  Runs through `Ledger::atomicOp()` (migration marker first, then the code row is locked `FOR UPDATE`, re-validated, the batch credited and `used_count` incremented in ONE transaction;
  `used_up` is set when `max_uses` is reached). Idempotency key `code:{id}:user:{user}` when `usage_limit_per_user` = 1, otherwise `code:{id}:usage:{n}` (n = uses + 1, re-checked under the lock; a stale n is retried).
- **`cart_discount`**: a negative cart fee ("Discount code") added on `woocommerce_cart_calculate_fees` at priority 10, i.e. before the Phase 1 wallet fee (20), so the wallet only covers what is left.
  No WooCommerce coupon post is created. Entering the code only remembers its **id** in the WC session; the amount and eligibility are recomputed from server state on every cart calculation
  and again when the order is created (`woocommerce_checkout_order_processed`), where the use is consumed (`applied_discount`, key `code:{id}:order:{order}`, order meta `_dr_wallet_code`).
  If the code stopped being valid in between, the order is cancelled and checkout shows an error. Cancelled / refunded orders release the use once (`released`, key `code:{id}:release:{order}`).
  Rules (`DiscountMath`, all optional, AND-ed): `target` cart|product; `apply_to` all|categories|products|groups with `mode` include|exclude and `ids` (groups = named product lists stored in the code);
  `min_amount`/`max_amount` and `min_items`/`max_items` on the discount base; `order_rule` any|`nth_order` (`nth`)|`specific_orders` (`ordinals`) counted from the customer's **completed** orders
  (the order being placed is completed + 1); `usage_limit_per_user` (net of released uses). Semantics: with target `product` the base is the matching lines only; with target `cart` the base is the
  whole cart and `apply_to` is a condition (at least one matching line). Out-of-range min/max means no discount (not a partial one). Percent is rounded half-up to cents; fixed is converted to the cart currency
  at the current rate (code currency -> cart currency; min/max amounts too); the discount is capped at the base and spread over the base lines in whole cents.
- **`gift_card_game`**: a voucher for `rules.product_id`.
  1. Redeeming creates a `pending` order for the redeeming user (`wc_create_order`, meta `_dr_wallet_gift_code`), with the product at **its own price** plus a negative "Gift card" fee line that brings the total to 0
     (the code is a voucher, not a price override; the order still shows the real price). A repeat redeem reuses the user's open pending order for that code. Usage `gift_card_order` is logged; **the use is not consumed**.
  2. The customer is sent to My Account endpoint `dr-wallet-gift/{order id}` and must enter first name, last name, phone and game account ID (stored on the order: billing fields and `_dr_wallet_game_account`).
  3. On a complete submit the code is consumed first (`gift_card_completed`, key `code:{id}:gift:{order}`, so the same order can never consume it twice), then the order moves `pending` -> `processing` (`GiftCardFlow::nextStatus`).
  Why a pending order does not consume the code: the customer may never finish; counting it would burn single-use codes on abandoned orders and let one person lock a code. The cost: with `max_uses` = 1 several people can hold
  pending orders for the same code and only the first to finish gets it (the others are refused at completion and stay `pending`). WooCommerce's unpaid-order auto-cancel is switched off for these orders.

### Admin
Capability `manage_woocommerce` first, then nonce, then input, on every action. List with search (id or note) and type/status filters; create form per type (all fields above); batch of N (1-500) as one CSV;
disable/enable; edit only `valid_until` and `max_uses` (never below uses made; value, type and currency are immutable); per-code usage log (customer, time, order, event).
Create/disable/enable/edit and every redemption write an audit row in the same transaction.

## Migration from TeraWallet

1. Take a DB backup. Keep TeraWallet **active** until step 4 only if you need it; it must be deactivated before Dr Wallet processes anything.
2. Activate Dr Wallet (creates its own tables only).
3. Preview: `wp dr-wallet migrate --dry-run` (default; writes nothing). Check users scanned, to migrate, totals, drift.
4. Deactivate TeraWallet, then apply: `wp dr-wallet migrate --apply`. Safe to re-run: users with an existing `migration:user:{id}` operation are skipped.
5. Verify: `wp dr-wallet reconcile` lists users whose `_current_woo_wallet_balance` differs from their batch total. It never auto-adjusts.

Each migrated user gets ONE open, unscoped `legacy_migration` batch in the legacy currency. No `woo_wallet_transactions` row is written for the
migration (TeraWallet's history already contains it; a row would double count).

### Legacy mirror currency rule
After every wallet change Dr Wallet sets user meta `_current_woo_wallet_balance` to the sum of the user's balances **in the legacy currency**
(`dr_wallet_legacy_currency`, default = the WooCommerce store currency, falling back to USD), as a decimal string.
Balances in the other currency are **not** mirrored.

## Admin panel (WooCommerce > Dr Wallet)

Capability `manage_woocommerce` + a nonce on every action; all forms post to `admin-post.php`. Styles in `assets/admin.css`
(logical CSS properties, so Arabic/RTL mirrors without a separate file). Tabs:

- **Overview**: balance per currency, active batches, batches expiring inside the notice window, pending withdrawals, last 10 audit rows.
- **Customers**: search by id/login/email, see batches (currency, remaining, expiry or Open, scope, source) and recent transactions,
  then **add or deduct**: currency, amount, required reason, required expiry choice (default Open), optional scope, optional email
  to the customer (off by default). Deduct uses the ledger debit (spending order: expiring first, open last). With a scope selected, a deduct only
  touches batches that HAVE a scope fully contained in the selection (unscoped batches are never hit); without a scope any batch can be debited.
  Each form render carries a one-time token used as idempotency key, so a double submit or reload cannot apply twice (and does not email twice).
- **Withdrawals**: pending/approved/rejected, approve or reject with an admin note (`Ledger::decideWithdrawal`, one nonce per row).
  `dr_wallet_withdraw_min` is enforced when the customer requests.
- **Audit log**: paginated (30), filter by action and customer, payload summary.
- **Settings**: feature toggles, top-up gate, rate source, legacy currency, expiry notice hours, cashback, refund expiry, minimum withdrawal,
  top-up maximum/expiry. Nothing is saved if any field is invalid (errors shown per field).

### Top-up gate
Customers can top up only when **both** the `topup` feature is on (default **off**) and `dr_wallet_topup_mode` allows them:
`closed` (default, nobody) | `all` (every logged-in customer) | `selected` (user ids/logins/emails saved as ids; unknown users are rejected).
The My Account endpoint `dr-wallet-topup` ("Wallet top-up") is only registered in the menu for allowed users, and the submit handler re-checks.
A submit creates a pending order with one fee line "شحن المحفظة / Wallet top-up" in the chosen currency (max `dr_wallet_topup_max`, default 10000),
paid with the normal gateways. On `woocommerce_payment_complete` / `woocommerce_order_status_completed` an order flagged `_dr_wallet_topup` is credited
as a `topup` batch (`dr_wallet_topup_expiry_days`, 0 = open; key `order:{id}:topup`). A payment already made is credited even if the gate was closed afterwards;
the order total and user must match the stored request, otherwise nothing is credited and an order note says so. Top-up orders earn no cashback.
Flush permalinks (Settings > Permalinks > Save) if the endpoint 404s; the plugin also flushes once on first load.

### Exchange rate source
`dr_wallet_rate_source`: `fox` (default when FOX can supply a rate) or `manual`. With `fox` the manual `dr_wallet_usd_egp_rate` is the **fallback**;
with `manual` only the manual value is used. The rate is read when each operation starts. If no source gives a positive rate, cross-currency
conversion throws `RateNotConfigured` (checkout then simply ignores the other-currency batches); nothing is defaulted silently.
The Settings tab shows the rate in force, its source and the raw FOX reading (read-only); the manual field is shown only for `manual`.

**FOX access is UNVERIFIED.** All plugin access lives in one function, `DrWallet\Rates\FoxRateProvider::readFromPlugin()`, which currently
only returns what the filter `dr_wallet_fox_currencies` provides (array `code => rate relative to FOX's base currency`, base = 1). It does not call FOX
internals because their function/option names were not confirmed. On a site with FOX: find where FOX stores/exposes its per-currency rates, then either
hook the filter (e.g. `add_filter( 'dr_wallet_fox_currencies', fn() => array( 'EGP' => '1', 'USD' => '0.02' ) );`) or implement `readFromPlugin()`; check the
Settings tab shows the same USD→EGP rate as FOX's own settings, and that the semantics (rate relative to which base) match. Until then `fox` falls back to manual.

### Running the migration from the admin
1. Back up the database. Make sure TeraWallet is deactivated (Dr Wallet does nothing while it is active).
2. Settings > Migration > **Dry run**: read users scanned / to migrate / amount / already migrated / drift. Nothing is written.
3. Tick the confirmation box and press **Apply** (safe to repeat). **Reconcile** lists users whose legacy balance field differs from their batches (report only).
4. Every wallet write also migrates that user's legacy balance first (`Migration::ensureUser`, same transaction), so an early write can never overwrite
   or double count a legacy balance. A user who already had batches but no migration marker (written by Phase 1 code before this fix) is reported as
   "skipped (already has batches)" and never re-migrated from the mirror; review those by hand.

## Development

```
composer install
vendor/bin/phpunit
find . -name '*.php' -not -path './vendor/*' -exec php -l {} \;
```
The ledger logic is tested against an in-memory `BatchStore`; the `WpdbStore` and the WooCommerce hooks need a real WordPress.

## Known limitations (phase 1)

- `WpdbStore`, the DB transaction/locking behaviour and the WooCommerce checkout/gateway code are not covered by automated tests.
- The `woo_wallet_transactions` columns are discovered at runtime (`SHOW COLUMNS`) and unknown columns are skipped; TeraWallet's
  `transaction_meta` table is never written. Verify the history page of your TeraWallet version shows the new rows.
- Checkout fee base excludes taxes (the negative fee is non-taxable); tax on a partially wallet-paid order is paid with the other gateway.
- A wallet spend can fail if the allocated batch changed between checkout and payment; the order is then put on hold with a note.
- Cancel/refund returns the wallet part in the original batch currency as a new batch; WooCommerce partial refund objects are not handled yet.
- No uninstall routine: data is kept on uninstall. No REST API yet.
- Phase 2 admin screens, nonces, `wp_mail`, the My Account endpoint, the top-up order flow and the FOX reader are not covered by automated tests (they need WordPress/WooCommerce); the pure logic is.
- A top-up order uses the chosen currency (USD/EGP) as the order currency; the store must accept that currency in its gateways (e.g. through FOX).
- Phase 3: the My Account endpoints, cart fee, order creation / status hooks, CSV download and real MySQL row locking are not covered by automated tests (no WordPress/WooCommerce/MySQL here);
  the rules (hashing, rate limiter, validity, discount math, gift flow, redemption through the ledger with the in-memory store) are. The in-memory test store has no cross-store rollback.
- Rate limiting uses transients (read-modify-write, not atomic): a burst can slip a few extra attempts through. With a persistent object cache the counters live there.
