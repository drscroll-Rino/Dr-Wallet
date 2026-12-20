# Dr Wallet

WordPress / WooCommerce wallet plugin that replaces the legacy wallet plugin. It reads and keeps writing the
existing legacy wallet tables, so no history is lost, and adds a batch-based, multi-currency balance (USD / EGP by default;
any list of 2-decimal currencies with the `custom_currencies` switch). It is built for any WooCommerce site: classic checkout
and the Checkout block, any payment gateway (auto-detected kinds), multisite, HPOS or legacy order storage, any language.

See `CHANGELOG.md` for every feature switch (all new features are off by default) and `CLAUDE.md` for the design rules.
Build an installable zip (with the compiled Arabic `.mo`) with `python3 bin/build.py <output dir>`.

**Status: Phase 5 (application bridge).** The `dr-wallet/v1` REST API for the DrSocial app exists as a DRAFT (`docs/api.md`) and is off by default.

## Requirements

- PHP 7.4+, WordPress 6.4+, WooCommerce 8.0+ (HPOS compatible)
- The wallet history table is `{base_prefix}woo_wallet_transactions` (shared by a network, rows tagged with `blog_id`). On a site that
  had the legacy wallet it is reused as is (never altered or dropped); on a site that never had it, Dr Wallet creates a compatible one.
- The legacy wallet plugin must be **deactivated** before Dr Wallet runs: while it is active Dr Wallet shows an admin notice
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

### Feature switches
Settings > Features is one grouped panel with every on/off switch (stored in option `dr_wallet_features`, plus the per-action options and `dr_wallet_rule_types`). Switching off stops the feature completely: no UI, no hooks acting, no new writes. **Existing data is always kept**, never deleted. The state is read on every request, so a change applies at once.

| Switch | Default | When off |
|---|---|---|
| `wallet_payment` | on | Wallet payment method hidden and refused; partial payment also stops. |
| `partial_payment` | on | No "use my wallet balance" checkbox and no wallet fee; wallet works only as full payment through the gateway (if `wallet_payment` is on). |
| `cashback` | off | No cashback on completed orders. |
| `refunds` | on | Cancelled/refunded wallet payments are not returned automatically (an order note says so). |
| `transfers` | off | Transfers refused. |
| `wallet_page` | on | No My Account > My wallet page (on by default since this version). |
| `account_design` | on | My wallet and Redeem a code use the plain tables and form instead of the card design. |
| `withdrawals` | off | Withdrawal requests refused. |
| `expiry` / `expiry_notice` | on / on | Batches do not expire / no notice emails. |
| `topup` | off | Top-up page hidden and refused. |
| `topup_gateway_charge` | off | No gateway charge line on new top-up orders. |
| `topup_coupons` | off | Coupons and codes refused on top-up carts (on: the wallet is credited the full entered amount). |
| `codes` | on | Master: redeem page hidden and refused, codes not applied at checkout, gift cards unavailable, no new codes can be created. Existing codes stay in the Codes tab, where you can still review and disable them. |
| `codes_wallet_credit` / `codes_cart_discount` / `codes_gift_cards` | on | Only that code type is refused (answers like an unknown code) / not applied / the gift order path is closed. All need `codes`. |
| `actions` | on | Master for automatic credits and sell content. |
| action switches `signup`, `review`, `visit`, `referral`, `sell` | off | That action pays nothing. Referral cookie capture, rewards and the My Account referral box need `actions` and the referral switch. |
| `sell_content` | on | `[dr-wallet-sell-content]` renders nothing for everyone, nothing can be unlocked. Needs `actions` and the sell action switch as well. Past unlocks are kept. |
| `discount_rules` and each rule type | on | No rule (or no rule of that type) is applied to carts; rules are kept. |
| `api` | off | Every `dr-wallet/v1` route answers 503. |
| `platform_cashback` | off | `drwallet_credit()` / `drwallet_credit_cancel()` / `drwallet_credits()` / `drwallet_get_balance()` answer `feature_disabled` (see `docs/platform-cashback.md`). |
| `wallets_filters` | off | Wallets tab as before: search by username/email, sort by remaining balance only. On: filters (status, role, balance / deposits / spent ranges in a chosen currency, cashback, expiring within 7/30/90 days, pending withdrawal, registration and last activity dates), sorting on every column, page size, Registered and Last activity columns. |
| `code_guard` | off | The 15-minute throttle only. On: 5 wrong codes stop an account for an hour; 3 stopped accounts on one connection / device freeze their wallets and block it for 24 hours until an admin review, site alarm (`includes/Codes/GuessGuard.php`, `includes/WalletFreeze.php`). |
| `code_period_limit` | off | No per-period limit on codes. On: N uses a day / week / month per code (`includes/Codes/CodePeriod.php`). |
| `code_used_notice` | off | A used code answers "Invalid code". On: "This code has already been redeemed." |
| `bonus_games` | off | No free games. On: a Bonus games tab; buy a game, get a free game in the same order: fixed, chosen by the customer, random from a list, or random close in price (`includes/BonusOffers.php`, `includes/BonusGames.php`). |
| `cashback_rules` | off | Only the general cashback. On: a Cashback tab next to Codes; rules with every code filter (products, categories, groups, amount, items, first / returning / Nth order, customers, per customer, per period) (`includes/CashbackRules.php`, `includes/CashbackRuleUses.php`). |
| `code_cashback` | off | Discount codes give no cashback. On: a discount code can promise cashback on its order. |
| `connector` | off | No connector functions beyond platform cashback and no `drwallet_event` actions. On: everything for Social through `drwallet_*` functions and events (`docs/connector.md`, `includes/Connector/`). |
| `codes_customers` | off | No customer choice on Create codes. On: one code for a list of customers, or a separate code for each (`includes/Codes/CodeCustomers.php`). |
| `order_gift` | off | No "Send as a gift" on completed orders. On: chosen products / categories, waiting period, one-time code, ownership history (`includes/Codes/OrderGift.php`). |
| `cashback_purchase_only` | off | Order cashback can be withdrawn and transferred like any balance (on: purchases only). Platform cashback is always purchase-only. |

The Wallets tab (admin view) and the migration reports are not features and are always available to shop managers. An order that already consumed a code before the switch was turned off still finishes normally (use is consumed or released).

### Cashback
`dr_wallet_cashback_type` (`percent`|`fixed`), `dr_wallet_cashback_value`, `dr_wallet_cashback_max` (0 = no cap),
`dr_wallet_cashback_expiry_days` (0 = open). Credited once per order on `woocommerce_order_status_completed`
(key `cashback:order:{id}`), never more than the order total, based on the order total (so amounts paid from the wallet earn nothing).

### Platform cashback
Functions for a connector plugin on the same site: credit once per reference with an expiry, cancel the unspent part,
list open credits, balance with its cashback part. Details: `docs/platform-cashback.md`.

## Codes (coupons and gift cards)

One code system, three types, all in `{prefix}dr_wallet_codes` (+ `{prefix}dr_wallet_code_usages`). Manage them under
**WooCommerce > Dr Wallet > Codes**; customers use the My Account endpoint `dr-wallet-redeem` ("Redeem a code").

### Code format and the one-time plaintext
- A code is 20 bytes from `random_bytes` (160 bits) shown as 32 characters of a look-alike-free base32 alphabet in 8 dash-separated groups (`ABCD-EFGH-...`).
- **Only a hash is stored**: `hash_hmac('sha256', normalisedCode, secret)`. The secret is generated once with `random_bytes` and kept in option
  `dr_wallet_code_secret` (autoload off), unless the constant `DR_WALLET_CODE_SECRET` is defined in `wp-config.php`; the constant takes precedence and keeps the secret out of database backups. To move an existing site, copy the current option value into the constant **before** deploying, otherwise no existing code can be matched. Without the constant, **back the option up with the database: without it no existing code can be matched.**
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
  `used_up` is set when `max_uses` is reached). Idempotency key `code:{id}:user:{user}` when `usage_limit_per_user` = 1 (cart discount codes only; the form no longer sets this for wallet credit codes, which always use `code:{id}:usage:{n}`), otherwise `code:{id}:usage:{n}` (n = uses + 1, re-checked under the lock; a stale n is retried).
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

## Discount rules

Admin-configured automatic discounts (WooCommerce > Dr Wallet > Rules), stored in `{prefix}dr_wallet_rules` (DB version 3). They are our own rule set: nothing is imported from another plugin.
Master switch: feature `discount_rules` (Settings > Features, default ON); each type also has its own switch on the Rules tab (option `dr_wallet_rule_types`). All amounts are in the **store (order) currency**; no conversion is done.

### Types
1. **Percent / fixed discount** on the whole store, a category, products, or a named group of products (`name: id, id` lists in the rule). Percent 0-100; fixed = an amount taken once off the eligible lines (never above them); optional maximum discount.
2. **Quantity tiers** on a product / category / group: `min quantity:value` rows (strictly increasing). The server sums the quantity of ALL matching cart lines and applies the highest tier reached, as a percent or a fixed amount per unit. The product page shows the tier table (read-only, built from the stored rule: active window, matching product, customer-level conditions; checkout-time conditions are ignored for the preview).
3. **Cart tiers** on the cart subtotal, the number of distinct products (`min_items`) or the total quantity (`min_qty`); percent or fixed; optional cap. Tier thresholds use the cart's pre-rule values.
4. **BOGO** - buy X of set A, get Y of set B (or the same set) free or at a percent off. **Cheapest free**: units are ordered by (unit price, cart order, unit number). One application reserves the X most expensive unused units of A, then rewards the Y cheapest unused units of B; it repeats while both can be filled (optional "maximum times"). With A = B this is "the cheapest units are free". Percent rewards are rounded half-up per rewarded unit.
5. **Bundle** at a fixed price: `N` units of a set, or specific `product id:qty` rows in one order. It applies as many times as the cart holds complete bundles; the cheapest matching units are consumed; the discount is (value of the consumed units - bundle price x times); **leftover units are not discounted**; no discount when the bundle is not cheaper.
6. **Free shipping**: shipping cost 0 when conditions match (optional minimum cart subtotal). Applied through `woocommerce_package_rates`: the rule lists shipping **method ids** (flat_rate, free_shipping, local_pickup, plugin methods); selected methods' rates get cost 0 and no shipping tax; **no method selected = every rate of the package**. It is evaluated on the whole cart and the package destination. The outcome is stamped into the shipping package so WooCommerce's cached rates are rebuilt when it changes.

### Date and time windows (every rule)
Evaluated in the **WordPress time zone** (`wp_timezone()`); `starts_at` / `ends_at` are site-time wall-clock values. `starts_at` is **inclusive**, `ends_at` is **exclusive** (live on `[starts, ends)`). `days_of_week` 0 = Sunday ... 6 = Saturday, none = every day. `time_from` inclusive, `time_to` exclusive; `time_from > time_to` crosses midnight and then the day of week is the day the window **started** (Friday 22:00-02:00 runs until Saturday 02:00). Both times or none. Pure and tested: `Windows::isActive($rule, DateTimeImmutable $now)`; the zone of `$now` decides, never PHP's default zone.

### Conditions (optional, AND-ed)
User role(s); specific customers (ids) or logged-in only / guests only; first order only (zero completed orders; a guest cannot be verified, so it fails); lifetime spend >= X (sum of completed order totals in the store currency, one prepared query, cached per request; refunds are not subtracted); payment method(s); shipping country (+ optional cities, case-insensitive) of the cart's shipping destination; wallet balance >= X in USD or EGP (Ledger balance read, no writes); only when paying with the Dr Wallet gateway (`dr_wallet`).
Unknown data fails closed (no discount rather than a wrong one).

**Payment-based conditions are evaluated at checkout.** They look at the gateway chosen so far (WooCommerce session `chosen_payment_method`, updated by the checkout AJAX before totals are calculated). While no gateway is chosen (cart page, first checkout render) the rule is **not applied** (reason `condition_payment_unknown`); a small script re-runs `update_checkout` when the customer changes the gateway, so the discount appears or disappears as they pick. The totals are recalculated again when the order is placed.

### Engine, stacking and the order of application
`Rules\Engine::evaluate(CartSnapshot, Customer, Context): Result` is pure (no WordPress, no clock). Rules run by priority (lower first, then id). Gates, first failure is the recorded reason: `disabled`, `invalid_config`, `type_disabled`, `outside_window`, `code_applied`, `condition_*`, `not_stackable`, then the type math (`no_match`, `below_min_tier`, `bogo_not_met`, `bundle_incomplete`, `bundle_not_cheaper`, `below_min_subtotal`, `zero_discount`).
- **Stacking**: once a non-stackable rule applied, later non-stackable rules are skipped (`not_stackable`); stackable rules combine. A later rule works on what is LEFT of each line (line total minus earlier discounts), so no line goes below zero and no rule exceeds its eligible base. Free-shipping rules take part in the same chain.
- **Rounding**: half-up to 2 decimals per line; fixed amounts and caps are spread proportionally in whole cents; a rule's total is the sum of its line discounts, so no cent is created or lost.
- **Codes (Phase 3)**: per rule `combine_with_codes` (default 0). With a code applied and the flag at 0 the rule is skipped with `code_applied`. With 1, the rules together never take more than the cart holds after the code.
- **How it reaches WooCommerce**: every applied rule becomes ONE negative, non-taxable cart fee "Discount: <rule name>" with exactly the engine's rule total; prices and line totals are never changed, so cart total = items + shipping + fees. Rebuilt on every `woocommerce_cart_calculate_fees`. Fee priorities: **10** discount code, **12** rules, **20** wallet balance (so the wallet only covers what is left).

### Checkout vs order time
Everything is computed at checkout (cart calculation). When the order is created (`woocommerce_checkout_create_order`) the last calculated result is stored on the order as `_dr_wallet_rules` (JSON: currency, total, rules `id/name/type/amount`, free-shipping rule ids). **The order is never evaluated again**; WooCommerce recalculates the cart when the order is submitted, so the stored record matches the fees on the order.

### Admin
List (name, type, enable/disable per row with its own nonce, priority inputs, window summary, status: active now / scheduled / expired / outside hours / disabled), create/edit per type, delete with a confirmation box. Every field is validated (percent 0-100, amounts >= 0, tiers strictly increasing, `ends_at >= starts_at`, HH:MM times, country codes from WooCommerce, gateway ids / roles / shipping methods that exist); **nothing is saved if any field fails**. Capability `manage_woocommerce` first, then nonce, then input. Create / update / enable / disable / priority / delete / type-switch changes write an audit row in the same ledger transaction. **Test a cart**: sample lines `product id, qty, price`, a customer id, payment method, destination, optional "pretend it is" time and a simulated code amount; shows applied / skipped rules with reasons through the same pure engine; read-only.

## Application API

A server-to-server REST API (`/wp-json/dr-wallet/v1/...`) lets the DrSocial app read customer balances and transactions and, if you allow it,
adjust balances and decide withdrawals. Wallet code never calls the app. The contract is a **DRAFT** in [`docs/api.md`](docs/api.md)
(authentication, canonical string, endpoints, errors, open questions for DrSocial).

1. Turn on the feature: Dr Wallet > Settings > Features > "Application API" (off by default; while off every route answers 503).
2. Dr Wallet > API > "Create an API key": give a label and pick the narrowest scopes (`balance:read`, `transactions:read`, `company:read`, `admin:write`).
   `admin:write` moves money; do not grant it unless the app really must write.
3. The page shows the **Key ID and the Secret once**. Copy both into DrSocial's connector settings through a secure channel. They are never committed to the repository,
   never logged, and the secret cannot be shown again (lost = revoke and create a new key).
4. Requests are signed with HMAC-SHA256 as described in `docs/api.md`; timestamps must be within 5 minutes, signatures cannot be reused, and each key is limited
   to `dr_wallet_api_rate_limit` requests per minute (default 120; Settings).
5. Revoke a key from the same tab; it stops working immediately.

Secrets: the table `dr_wallet_api_keys` stores only a random per-key salt. The signing secret is derived with HMAC from that salt and the site secret in the
option `dr_wallet_api_secret` (created at runtime, not autoloaded), unless the constant `DR_WALLET_API_SECRET` is defined in `wp-config.php`; the constant takes precedence and keeps the secret out of database backups. To move an existing site, copy the current option value into the constant **before** deploying, otherwise every key stops verifying. Without the constant, back up the option with the database: without it no key verifies and new keys must be issued.
API writes are audited with the actor `api:{key_id}` (numeric actor 0).

## Migration from the legacy wallet

1. Take a DB backup, then deactivate the legacy wallet plugin (Dr Wallet does nothing while it is active) and activate Dr Wallet (creates its own tables only).
2. Migration runs by itself: a background (cron) job moves users that still hold a legacy balance, 100 per batch, one minute apart, until none is left. Safe to repeat: users with an existing `migration:user:{id}` operation are skipped. A user whose migration fails is retried on later runs at most 3 times, then skipped by the job (logged); it still migrates on its next wallet write or with `wp dr-wallet migrate --apply`.
3. To follow it: `wp dr-wallet migrate --dry-run` (writes nothing) or the Dry run button in Settings > Migration; `wp dr-wallet reconcile` lists users whose `_current_woo_wallet_balance` differs from their batch total. Reports never adjust anything. (`wp dr-wallet migrate --apply` stays available but is not needed.)

Each migrated user gets ONE open, unscoped `legacy_migration` batch in the legacy currency. No `woo_wallet_transactions` row is written for the
migration (the legacy wallet's history already contains it; a row would double count).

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
- **Wallets**: read-only list of wallet users, 50 per page (see "Wallets tab").
- **Audit log**: paginated (30), filter by action and customer, payload summary.
- **Settings**: feature toggles, top-up gate, rate source, legacy currency, expiry notice hours, cashback, refund expiry, minimum withdrawal,
  top-up maximum/expiry. Nothing is saved if any field is invalid (errors shown per field).

### Top-up gate
Customers can top up only when **both** the `topup` feature is on (default **off**) and `dr_wallet_topup_mode` allows them:
`closed` (default, nobody) | `all` (every logged-in customer) | `selected` (user ids/logins/emails saved as ids; unknown users are rejected).
The My Account endpoint `dr-wallet-topup` ("Wallet top-up") is only registered in the menu for allowed users, and the submit handler re-checks.
A submit creates a pending order with one fee line "شحن المحفظة / Wallet top-up" in the chosen currency (min `dr_wallet_topup_min`, default 1; max `dr_wallet_topup_max`, default 100000),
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

### Migration in the admin
1. The migration runs automatically in the background (WP-Cron). Settings > Migration shows its status.
2. **Dry run** reads users scanned / to migrate / amount / already migrated / drift and writes nothing. **Reconcile** lists users whose legacy balance field differs from their batches (report only).
3. Every wallet write also migrates that user's legacy balance first (`Migration::ensureUser`, same transaction), so an early write can never overwrite
   or double count a legacy balance. A user who already had batches but no migration marker (written by Phase 1 code before this fix) is reported as
   "skipped (already has batches)" and never re-migrated from the mirror; review those by hand.

## Parity with the live legacy wallet site

### Top-up settings (Settings > Top-up gate)
- **Minimum / maximum** (`dr_wallet_topup_min` default `1`, `dr_wallet_topup_max` default `100000`): same number in every currency (no conversion), min must be <= max, enforced on submit.
  Sites that already stored a maximum keep it.
- **Allowed payment gateways** (`dr_wallet_topup_gateways`, default none): on the payment page of a top-up order (`woocommerce_available_payment_gateways`, only for orders carrying
  `_dr_wallet_topup`) just the ticked gateways are offered; the wallet gateway is never offered. With none ticked top-up cannot be paid, so the My Account page says it is unavailable and no order is created.
  Saving checks every id against WooCommerce's gateway list. Offline gateways (bacs, cheque, cod) can be ticked and the screen warns about it.
  The wallet is credited on `woocommerce_payment_complete` and `completed` (all gateways) and on `processing` for bank transfer and cheque only (an admin reaches it after confirming the money).
  Cash on delivery enters `processing` on its own before any cash exists, so it is credited at `completed` only.
- **Allow coupons** (`dr_wallet_topup_allow_coupons`, default off): off refuses every WooCommerce coupon (`woocommerce_coupon_is_valid`) on a top-up order or a cart holding a top-up line, and skips a saved Dr Wallet cart-discount code for such a cart, with a message.
  On: coupons apply to what the customer pays but the wallet is credited with the FULL amount the customer entered (the discount becomes free wallet credit).
- **Gateway charge** (`dr_wallet_topup_gateway_charge`, `dr_wallet_topup_fee_percent` 0-100, `dr_wallet_topup_fee_fixed` >= 0, default off): the order gets a second fee line "Gateway charge" =
  `TopupFees::compute(amount, percent, fixed)` = amount x percent / 100 (half-up, 2 decimals) + fixed (half-up, 2 decimals), non-taxable, paid by the customer; the credit is the entered amount only.
  There is no per-gateway fee table: the admin sets the percentage and fixed part to match the gateway's real fee.
  The request (amount, fee, coupons flag) is stored on the order; the credit step re-checks `total == amount + fee` (or `0 <= total < amount + fee` when coupons were allowed at creation).

### Actions (Settings > Actions)
Master feature `actions` (default on) plus a switch per action (default **off**), each with amount, currency (USD|EGP) and expiry days (0 = open). Every credit is ONE ledger operation
(`ActionCredits::grant`: idempotency key, user lock, legacy migration marker, batch, audit row `action_{source}`), batch sources `signup`, `review`, `visit`, `referral`.

| Action | Fires on | Key | Notes |
|---|---|---|---|
| New user registration | `user_register` | `signup:{user}` | |
| Product review | comment posted / approved on a `product` | `review:{user}:{product}` | `dr_wallet_act_review_approved_only` (default on); replies and guests earn nothing; a pending review paid when the box is off stays paid if deleted later |
| Daily visit | logged-in user's first front-end GET per day (site time zone) | `visit:{user}:{Y-m-d}` | user meta `_dr_wallet_visit_day` is a cheap pre-check; the ledger key is the real guard |
| Referral | `user_register` with a valid cookie | `referral:referrer:{new}` and `referral:referee:{new}` | amounts for both sides (either may be 0) |

Referral link: `?dr_ref=<user id or referral code>`. The code (8 chars, no ambiguous letters, stored in user meta `_dr_wallet_ref_code`) is shown with the link on the My Account dashboard.
The first valid link sets cookie `dr_wallet_ref` for 30 days, value `{referrer id}.{16 hex HMAC-SHA256 under the site salt}` (HttpOnly, Secure on HTTPS); a later link does not replace it.
`Referrals::eligible($referrerId, $refereeId, $alreadyCredited)` refuses self-referral, a missing referrer and a new user already credited (user meta `_dr_wallet_referred_by`).

### Sell content
`[dr-wallet-sell-content price="5" currency="USD" title="Premium guide"]hidden content[/dr-wallet-sell-content]`, needs `actions` and `dr_wallet_act_sell`.
Logged-out visitors get a login prompt; logged-in visitors who have not paid see title, price and an **Unlock** button (POST, nonce); an insufficient balance shows an error instead.
Unlock is one ledger operation (key `sell:{post_id}:{shortcode_index}:{user_id}`): `Ledger::debitWithin` (the customer-initiated variant of `Ledger::debit`, which is administrator-only) +
a row in `{prefix}dr_wallet_unlocks` (`sell_key` UNIQUE) + an audit row `sell_unlock`. Only unscoped batches are spent. Content is run through `do_shortcode` once unlocked.
Administrators (`manage_woocommerce`) see the content free; one audit row `sell_preview_free` per administrator and block.
- The shortcode must sit in the post body. The index is the position among the post's top-level sell shortcodes; price and currency are re-read from the post body on unlock, never from the form.
  Reordering or inserting blocks after sales changes the indexes (existing unlocks then point at other blocks); nesting is not supported (inner sell shortcodes are dropped).
- Caching: for logged-in visitors the page sends `DONOTCACHEPAGE` and no-cache headers; locked content is never in the HTML. The logged-out page (login prompt) may be cached.

### Wallets tab
WooCommerce > Dr Wallet > Wallets: read-only, capability checked, 50 per page, search by username/email, sort by remaining USD or EGP. Wallet users = anyone with a batch or a ledger row.
Remaining = active unexpired batches per currency. **Total deposits** = credit rows of `woo_wallet_transactions` (every source) except mode `wallet_migration`; **total spent** = debit rows with mode `wallet_payment`;
both per currency from one grouped query on the page's user ids (columns found with `SHOW COLUMNS`; without a `mode` column they fall back to the batches table without `legacy_migration` and to spend usages).
Native legacy wallet rows have no mode, so old legacy wallet debits are not in "spent". Status: **Active** = some spendable balance, else **Empty**. A user whose legacy balance is not yet migrated shows 0 remaining.

## Development

```
composer install
vendor/bin/phpunit
find . -name '*.php' -not -path './vendor/*' -exec php -l {} \;
```
The ledger logic is tested against an in-memory `BatchStore`; the `WpdbStore` and the WooCommerce hooks need a real WordPress.

## Known limitations (phase 1)

- Parity features: gateway filtering on the real order-pay page, coupon refusal in a real cart (a fee-only top-up order has no line items, so WooCommerce coupons discount nothing on it; the guard and the full-amount credit are in place for carts/orders that do carry a discount), cookies on real traffic, shortcode rendering and the Wallets queries on real MySQL are not covered by automated tests; the decisions, keys, validation and ledger operations are.

- `WpdbStore`, the DB transaction/locking behaviour and the WooCommerce checkout/gateway code are not covered by automated tests.
- The `woo_wallet_transactions` columns are discovered at runtime (`SHOW COLUMNS`) and unknown columns are skipped; the legacy wallet's
  `transaction_meta` table is never written. Verify the history page of your legacy wallet version shows the new rows.
- Checkout fee base excludes taxes, and the wallet fee carries no tax (WooCommerce would otherwise split a negative tax onto it); tax on a partially wallet-paid order is paid with the other gateway.
- A refunded or cancelled top-up / cashback order keeps its wallet credit (an order note tells the admin to deduct it by hand if needed); the wallet gateway does not support WooCommerce refunds (refund a wallet-paid order by cancelling it, or credit the customer by hand).
- A wallet spend can fail if the allocated batch changed between checkout and payment; the order is then put on hold with a note.
- Cancel/refund returns the wallet part in the original batch currency as a new batch; WooCommerce partial refund objects are not handled yet.
- No uninstall routine: data is kept on uninstall. No REST API yet.
- Phase 2 admin screens, nonces, `wp_mail`, the My Account endpoint, the top-up order flow and the FOX reader are not covered by automated tests (they need WordPress/WooCommerce); the pure logic is.
- A top-up order uses the chosen wallet currency as the order currency; the store must accept that currency in its gateways (e.g. through FOX).
- Phase 3: the My Account endpoints, cart fee, order creation / status hooks, CSV download and real MySQL row locking are not covered by automated tests (no WordPress/WooCommerce/MySQL here);
  the rules (hashing, rate limiter, validity, discount math, gift flow, redemption through the ledger with the in-memory store) are. The in-memory test store has no cross-store rollback.
- Rate limiting uses transients (read-modify-write, not atomic): a burst can slip a few extra attempts through. With a persistent object cache the counters live there.
- Phase 4 (discount rules): the WooCommerce glue (fees, shipping rates filter, order meta, product page table, the gateway-change script), the real order queries behind first-order / lifetime spend, and the admin screens are not covered by automated tests; the engine, windows, conditions, validation, form parsing and the audit service are.
  Rules are NOT supported on the block-based Cart/Checkout unless the store still fires the classic `woocommerce_cart_calculate_fees` hook (it does, in the standard block checkout, but the gateway-change recalculation script targets the classic checkout form only); test it on your theme.
  Discounts are negative non-taxable fees, so tax is not reduced by them (same as the wallet fee). Stores with a price-decimals setting other than 2 are not supported. Lifetime spend ignores refunds. Free shipping is judged on the whole cart even when the cart is split into several packages. With a discount code applied, the free-shipping decision reads the code state of the previous cart pass.
