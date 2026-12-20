# Dr Wallet connector functions (Social)

Contract version **1.8** (`drwallet_connector_status()['contract']`). For the connector plugin on the **same WordPress
site**: no HTTP and no API. The connector calls these PHP functions directly and listens to the wallet's WordPress
actions. Only the connector talks to Social.

The four platform cashback functions (`drwallet_credit`, `drwallet_credit_cancel`, `drwallet_credits`,
`drwallet_get_balance`) are described in [platform-cashback.md](platform-cashback.md). They are unchanged and keep
their own switch ("Platform cashback").

## 1. Switch and access

| Setting (Dr Wallet > Settings) | Default | Effect |
|---|---|---|
| Features > Integrations > **Connector (Social)** | off | Off: every function below answers `feature_disabled`, except `drwallet_connector_status()`, and no event is fired. The site works exactly as before. |
| Connector (Social) > **Connector access** | Read and control | `read`: reads only; every write answers `read_only`. `control`: reads and writes. |
| Connector (Social) > **Customer emails** | not ticked | Ticked: the wallet stops its automatic customer emails while the connector is on, and Social sends its own messages from the events. |

What "Customer emails" mutes:

- Expiry notices. The credit still counts as notified, and `credit.expiring` is fired.
- "A game gift order was placed for you".
- "Your gift (order) was redeemed" to the previous owner.
- The "Your gift was redeemed" order note becomes a private note.

What still goes out, because the admin asked for it or because there is no other way:

- "Notify the customer" on a manual adjustment.
- "Email the codes".
- A gift code bought for someone without an account. Email is the only way it reaches them.

Every **write** needs:

1. Connector access = **Read and control** (the default).
2. A current WordPress user who can `manage_woocommerce`. This is the connector's service user: call
   `wp_set_current_user()` before the call.
3. `actor` = `{"platform": "social", "id": "12", "name": "Mohamed Kassem"}`. This is the person in Social.
   - `platform` is `a-z 0-9 _ -`, 1-20 characters. `id` is 1-64 characters of `A-Za-z0-9_.:@-`. `name` is cut to
     100 characters.
   - Every audit row written by the call carries `via: "social:12 Mohamed Kassem"`.
   - The wallet checks only the service user's WordPress capability. Who in Social may do what is decided by Social.

Customer actions (redeem a code, send an order as a gift, ask for a withdrawal) run **for** the given customer, with
every rule of the website. The service user and the actor are still required.

## 2. Answers

Every function returns an array and never throws:

```php
array( 'ok' => true, ... )
array( 'ok' => false, 'error' => 'invalid_amount', 'message' => 'English text for logs only', ... )
```

Show your own text for each `error` code. The `message` is not translated.

| Rule | Detail |
|---|---|
| Amounts | Decimal **strings** with 2 decimals (`"12.50"`). Send amounts as strings too; floats are refused. |
| Dates | ISO 8601 UTC (`"2026-12-12T10:00:00Z"`). Send dates with their zone (`Z` or `+02:00`); a date-time without a zone is refused. Rule windows (`starts_at`, `ends_at`) are the exception: they are site time, `"Y-m-d H:i:s"`. |
| Customers | `user` takes a WordPress user id (`5`), `{"id":5}`, `{"email":"..."}` (account or billing email) or `{"phone":"..."}` (billing phone). More than one match gives `user_not_found`: send the id. |
| `ref` | 1-100 printable characters, no spaces. A repeat with the same input answers the first result with `duplicate: true` and changes nothing. A repeat with other input gives `ref_conflict`. A call still running gives `busy`. Refs are case-sensitive (`aB3` and `Ab3` are two refs). A ref sent in a wrong format gives `invalid_ref` (the call is never run without it). A first call that stopped half-way (a timeout) gives `ref_stuck` after 10 minutes: check what it did before sending it again with a new ref. A finished ref is kept for 30 days; after that the same ref runs as a new call. |
| Lists | `cursor` + `limit` (1-100, default 20): send back `next_cursor` to get the next, older, page. `null` means the end. Screen-like lists use `page` + `per_page`. |

Error codes:

| Code | Meaning |
|---|---|
| `feature_disabled` | The connector, or the part of the wallet this call needs, is off. |
| `unavailable` | Dr Wallet is not running. |
| `read_only` | Connector access is "Read only". |
| `not_allowed` | The current user cannot manage WooCommerce. |
| `invalid_actor` | `actor` is missing or malformed. |
| `invalid_input` | See `fields` (setting => message) or `errors` (list). |
| `invalid_user`, `user_not_found` | The customer could not be found. |
| `invalid_amount`, `invalid_currency`, `invalid_expires_at`, `invalid_ref` | That argument is invalid. |
| `ref_conflict`, `busy`, `ref_stuck` | See `ref` above. |
| `insufficient_balance` | Nothing was changed. |
| `not_found` | No such id. |
| `conflict` | The state does not allow it, e.g. a withdrawal that is not pending. |
| `invalid_code`, `too_many_attempts` | Comes with `retry_after` seconds. The same attempt throttle as the website. |
| `already_redeemed` | The code was used already; a single-use code works once. |
| `wallet_frozen` | The customer's wallet is frozen until an admin reviews it (code guessing protection). Nothing can be spent from it, and no code can be redeemed. |
| `period_limit` | The code's uses of this day, week or month are taken. Comes with `available_at`, when it works again. |
| `codes_disabled`, `checkout_only` | A discount code is only used in the website cart. |
| `gift_not_redeemable` | The gift code can no longer be redeemed. |
| `withdrawals_closed`, `below_minimum` | The withdrawal is refused by the settings. |
| `warning_not_accepted`, `waiting_period`, `not_eligible` | The order cannot be sent as a gift. `waiting_period` comes with `wait_seconds` and `wait_days`. |
| `internal_error` | Nothing was changed; the reason is in the PHP error log. |

## 3. Transaction types

Every history row has a stable `type`:

| Type | Meaning |
|---|---|
| `topup` | Top-up |
| `cashback`, `cashback_cancel` | Cashback and its cancellation. Platform cashback is also `cashback`; the `transaction.created` event gives `source: platform_cashback`, and so do the credits of `drwallet_wallet()`. |
| `purchase` | Paid an order, fully or partly |
| `refund` | Returned to the wallet |
| `transfer_in`, `transfer_out` | Transfer between customers |
| `withdrawal_hold`, `withdrawal_refund` | Held for a withdrawal, or returned when it was rejected |
| `expiry` | Expired balance |
| `admin_credit`, `admin_debit` | Manual adjustment |
| `content_unlock` | Paid to unlock content |
| `migration` | Moved from the old wallet |
| `code_credit` | Wallet-credit code |
| `gift_card` | Gift card |
| `signup`, `review`, `visit`, `referral` | Rewards |
| `other_credit`, `other_debit` | Old rows of an unknown kind |

Credits (`source`): `topup`, `admin`, `refund`, `cashback`, `platform_cashback`, `transfer_in`, `gift_card`, `coupon`,
`withdrawal_refund`, `signup`, `review`, `visit`, `referral`, `legacy_migration`.

## 4. Functions

### Health

**`drwallet_connector_status()`** works while the connector is off.

```
{ok, version, contract, running, connector (bool), mode ("read"|"control"|"off"), mute_customer_emails, can_write,
 features {key: bool}, currencies, base_currency, timezone, transaction_types, event_types}
```

### Phase 1: wallets, history, totals, credit and debit

**`drwallet_wallet( $user )`**

```
{ok, user {id, name, email, registered}, user_id,
 balances {CUR: {balance, cashback, withdrawable}},
 credits [{id, source, currency, amount, remaining, expires_at, limited, ref, created_at}],
 withdrawals [{id, user_id, currency, amount, status, created_at, processed_at, ...}],
 can_withdraw}
```

- `credits` are in spending order: soonest expiry first.
- `ref` is the platform reference of a platform cashback credit.
- `limited` = only for some products.

**`drwallet_wallets( $args )`** is the Wallets screen.

Arguments:

| Argument | Values |
|---|---|
| `q` | Login, email, name or `#id` |
| `status` | `active` or `empty` |
| `currency` | The currency the amount filters use |
| `balance_min`, `balance_max` | Amount |
| `deposits_min`, `deposits_max` | Amount |
| `spent_min`, `spent_max` | Amount |
| `cashback` | `yes` or `no` |
| `expiring` | `7`, `30` or `90` |
| `withdrawal` | `pending` |
| `role` | A role slug |
| `registered_from`, `registered_to`, `active_from`, `active_to` | `Y-m-d`, site time |
| `sort` | One of the returned `sorts`, e.g. `usd_desc`, `dep_egp_asc`, `activity_desc`, `registered_asc` |
| `page` | Page number |
| `per_page` | `20`, `50`, `100` or `200` |

Answer:

```
{ok, page, per_page, total, sort, sorts,
 items [{user_id, login, name, email, registered, last_activity, active,
         balances {CUR}, deposits {CUR}, spent {CUR}, has_cashback, expiring_soon}]}
```

**`drwallet_transactions( $args )`** takes `user` (optional; without it, every customer), `cursor` and `limit`. Newest
first.

```
{ok, items [{id, user_id, type, direction (credit|debit), amount, currency, note, created_at}], next_cursor}
```

**`drwallet_totals()`**

```
{ok, as_of, day_starts_at, wallets_with_balance,
 currencies {CUR: {balance, cashback_open, expiring_30_days, topup_today, credited_today, spent_today,
                   withdrawals_pending, withdrawals_pending_amount}}}
```

"Today" starts at midnight in the site's time zone; `day_starts_at` gives that moment in UTC.

**`drwallet_adjust( $args )`** is a write: a manual credit or debit, once per `ref`.

```php
drwallet_adjust( array(
	'user' => 5, 'op' => 'credit', 'amount' => '50.00', 'currency' => 'EGP',
	'expires_at' => '2027-01-31T23:59:59+02:00', // credit only; absent = never expires
	'reason' => 'Compensation for order 123', 'ref' => 'social-adj-981',
	'actor' => array( 'platform' => 'social', 'id' => '12', 'name' => 'Mohamed Kassem' ),
) );
// {ok, duplicate, op, user_id, currency, amount, transaction_id, balance}
```

- A debit takes the soonest-expiring balance first.
- No email is sent.

### Phase 2: codes

**`drwallet_codes( $args )`** takes `search`, `type`, `status`, `page` and `per_page`.

```
{ok, page, per_page, total, items [code]}
```

A `code` is:

```
{id, name, type, status, value, discount_kind, currency, max_uses, used_count, valid_from, valid_until,
 locked_user_id, customers, rules, notes, created_at, created_by}
```

- The plaintext code is never stored, so it is never in a code.
- `type` is `wallet_credit`, `cart_discount` or `gift_card_game`.
- `status` is `active`, `disabled` or `used_up`.

**`drwallet_code( $id )`**

```
{ok, code, summary {uses, customers, totals {CUR}}, usages [{kind, user_id, order_id, amount, currency, created_at}]}
```

**`drwallet_code_create( $args )`** is a write, with the same fields as Create codes:

| Field | Value |
|---|---|
| `type` | Code type |
| `value` | Not for a gift card |
| `currency` | Currency |
| `discount_kind` | `percent` or `fixed` |
| `product_id` | Gift card: the product or variation id |
| `max_uses` | Default 1; 0 = unlimited |
| `valid_from`, `valid_until` | ISO 8601 with zone |
| `name`, `notes` | Text |
| `count` | 1-500 |
| `locked_user` | A user |
| `rules` | `period` (`day`, `week` or `month`) and `period_uses` (needs the "Code uses per day, week or month" switch), `usage_limit_per_user`, `batch_expiry_days`, `app_only`, and for a discount: `target`, `apply_to`, `mode`, `ids`, `variations`, `groups`, `min_amount`, `max_amount`, `min_items`, `max_items`, `order_rule`, `nth`, `ordinals`, and the code's cashback (below) |
| `customers_mode` | `none`, `shared` or `each`; needs the "Codes for chosen customers" switch |
| `customers` | User ids |
| `email_customers` | `each` only |
| `ref` | Optional |
| `actor` | The Social person |

Answer:

```
{ok, duplicate, ids, items [{id, code, user_id}], emails {sent, failed}|null}
```

- **The plaintext codes are in this answer only.** A repeat with the same `ref` answers the ids, with `items` empty.
- `shared`: one code that only the listed customers can use. Each customer may use it `usage_limit_per_user` times,
  default 1.
- `each`: one code per customer, locked to them; `count` is ignored.

**Uses per period** (switch "Code uses per day, week or month"; while it is off these fields are dropped):

- `rules.period` with `rules.period_uses`: the code allows that many uses a day, week or month, all customers
  together.
- When they are taken, the code answers `period_limit` with `available_at`, and works again when the next period
  starts, until `valid_until`.
- Periods follow the site time zone; a week starts on the site's "Week starts on" day.
- Codes issued for a customer (gift codes, order gift codes) are used once and never get a period.

**Cashback with a discount code** (switch "Cashback with a discount code"; while it is off these fields are dropped). A
`cart_discount` code can also give cashback on its order. Put these in `rules`:

| Field | Value |
|---|---|
| `cashback_kind` | `percent` or `fixed`; `''` = none |
| `cashback_value` | The percent, or the amount in the code `currency` (converted to the order currency) |
| `cashback_max` | Cap; 0 = none |
| `cashback_days` | Days the cashback can be used, counted from the order date; 0 = no limit |
| `cashback_until` | Last day it can be used, site date `Y-m-d`; `''` = none |

- The cashback is counted on what the code covers after its discount, and only on the part paid outside the wallet.
- It is added when the order is **completed**, and it ends at the **earlier** of `cashback_days` and `cashback_until`.
  An order completed after `cashback_until` gets none.
- `value` may be empty for a code that gives cashback only, with no discount.
- It comes on top of the general cashback and the cashback rules.
- A fixed cashback needs `currency`.

**`drwallet_code_update( $args )`** is a write. It takes `id` and any of `name`, `valid_until` (null = never), `max_uses`
and `value` (only before the first use), plus `actor`.

```
{ok, changed, code}
```

**`drwallet_code_status( $args )`** is a write. It takes `id`, `enable` (bool) and `actor`.

```
{ok, id, status}
```

### Phase 2: withdrawals

**`drwallet_withdrawals( $args )`** takes `status` (`pending` by default, `approved`, `rejected` or `all`), `page` and
`per_page`.

```
{ok, page, per_page, total, items [{id, user_id, name, email, currency, amount, status, note, admin_note, created_at, processed_at}]}
```

**`drwallet_withdrawal_decide( $args )`** is a write. It takes `id`, `decision` (`approve` or `reject`), `note` and
`actor`.

```
{ok, id, status, transaction_id}
```

- Rejecting returns the amount to the wallet.
- Deciding again the same way answers the same result; deciding the other way gives `conflict`.
- The payout itself is made outside the plugin.

### Phase 2: for a customer

**`drwallet_redeem_code( $args )`** is a write. It takes `user`, `code`, `ref` (optional) and `actor`.

| Kind of code | Answer |
|---|---|
| Wallet credit | `{ok, kind: "wallet_credit", amount, currency}` |
| Gift card | `{ok, kind: "gift_card", order_id}`: the order is made and goes to Processing. |
| Order gift | `{ok, kind: "order_gift", order_id}`: the order moves to this customer. |

- App-only codes are accepted here. Discount codes answer `checkout_only`.
- A used code answers `already_redeemed`. This includes a gift code and an order gift code, which work once.
- A code whose period is full answers `period_limit` with `available_at`.
- Failures count against the website's attempt throttle (`too_many_attempts`, `retry_after`).

**`drwallet_withdrawal_request( $args )`** is a write. It takes `user`, `amount`, `currency`, `note`, `ref` and `actor`.

```
{ok, duplicate, id, transaction_id, status: "pending"}
```

- The amount is held at once.
- The withdrawal gate of Settings applies: `withdrawals_closed`, `below_minimum`.
- Cashback that is for purchases only is never withdrawn (`insufficient_balance`).

### Phase 2: order gifts

**`drwallet_order_gift( $order_id )`** gives the gift state of one order:

```
{ok, order_id, number, owner_id, status, offered, eligible, wait_seconds, wait_days, code_pending, code_created_at,
 no_wait, transferred, history [{type (purchase|gift), at, from {id,name,email}, to {id,name,email}}]}
```

**`drwallet_order_gifts( $user )`** gives the customer's completed orders that are offered as a gift, with the
waiting time left, or that hold an unused code.

```
{ok, user_id, enabled, items [as above]}
```

**`drwallet_order_gift_send( $args )`** is a write. It takes `user`, `order_id`, `accept_warning` (must be `true`),
`ref` and `actor`.

```
{ok, order_id, code}
```

- Show the customer the warning first: the code cannot be cancelled or refunded, the order leaves their account, and
  they lose access to it.
- **The code is in this answer only.** A repeat with the same `ref` answers `code: null`.
- Possible errors: `waiting_period`, `not_eligible`, `warning_not_accepted`, `not_found` (not this customer's order).

**`drwallet_order_gift_disable( $args )`** is a write. It takes `order_id` and `actor`.

```
{ok, order_id, disabled}
```

**`drwallet_order_gift_no_wait( $args )`** is a write. It takes `order_id`, `no_wait` (bool) and `actor`, and answers
the gift state above. This is the per-order exception from the waiting period.

### Cashback rules (the Cashback tab)

No switch: the rules work as soon as one is enabled (`enabled` in `drwallet_cashback_rules()` says so). With no
enabled rule only the general cashback is given, as before.

How the cashback of a completed order is counted:

- Each product line gets the rule that pays the **most** for it; on a tie, the older rule.
- The general cashback (Settings) pays on everything no rule covers, including shipping and tax, when it is switched on.
  The same money is never counted twice.
- A rule applies only when the order passes **all** its filters (`rules`, `per_customer`, `period`); see below.
- A rule pays a percent of the line, a fixed amount **per unit**, or a fixed amount **per order** shared by its lines.
  Its `max` caps the rule on one order.
- Only the part paid outside the wallet earns cashback.
- Each rule's cashback ends at the **earlier** of `days` after the order and the end of the `until` day. An order
  completed after `until` gets nothing from that rule.

**`drwallet_cashback_rules()`**

```
{ok, enabled, general {enabled, type, value, max, expiry_days},
 items [{id, name, enabled, products, categories, kind, value, max, days, until, rules, per_customer, period, period_uses}]}
```

**`drwallet_cashback_rule_save( $args )`** is a write.

| Field | Value |
|---|---|
| `id` | Absent = a new rule |
| `name` | Rule name |
| `enabled` | Bool |
| `products` | Older field (still read): product or variation ids. Prefer `rules`. |
| `categories` | Category ids; sub-categories are included |
| `kind` | `percent`, `fixed` (per unit) or `fixed_order` (per order) |
| `value` | The percent, or the fixed amount |
| `rules` | The filters, the same keys as a code's `rules`: `apply_to` (`all`, `categories`, `products`, `groups`), `mode` (`include`, `exclude`), `ids`, `variations`, `groups`, `target` (`product`: minimum / maximum on the chosen products; `cart`: on the whole order), `min_amount`, `max_amount`, `min_items`, `max_items`, `order_rule` (`any`, `nth_order` with `nth` (1 = new customer), `returning`, `specific_orders` with `ordinals`), `customers` (user ids; empty = everyone). All optional; all must pass. |
| `per_customer` | Orders of one customer that can earn the rule; 0 = no limit |
| `period`, `period_uses` | `day`, `week` or `month` and how many orders of everybody earn it in each; `''` = no limit |
| `max` | Cap on one order; 0 = none |
| `days` | Days after the order; 0 = no limit |
| `until` | Last day, site date `Y-m-d`; `''` = none |
| `actor` | The Social person |

```
{ok, rule}   or   {ok:false, error:"invalid_input", errors [...]}
```

**`drwallet_cashback_rule_status( $args )`** is a write. It takes `id`, `enable` and `actor`.

**`drwallet_cashback_rule_delete( $args )`** is a write. It takes `id` and `actor`.

The event `cashback_rule.changed` is fired on every save, enable, disable and delete.

### Bonus games (buy a game, get a free game)

No switch: offers work as soon as one is enabled. An offer says which games earn a free game and how the free game is given. The free game is a
line at price 0 in the same order.

| `mode` | The free game |
|---|---|
| `fixed` | One game, `gift_products[0]`. Added when the order is placed. |
| `choose` | The customer picks one of the free games on the game's page. Added when the order is placed. |
| `random` | A random free game, picked when the order becomes Processing or Completed. |
| `similar` | A random free game whose price is between `percent`% below the bought game's price and that price (never above). Picked after payment. |

- The free games are `gift_products` plus every game in `gift_categories` (and their sub-categories). Only games in
  stock are offered or picked.
- One free game per copy bought, up to `max` per order (1-50, default 1).
- When a game is in several offers, the oldest offer (lowest `id`) counts.
- Gift purchases (buy as a gift), gift recipient orders and wallet top-ups get no free game.
- A cancelled order gives the free game's stock back like any line.

**`drwallet_bonus_offers()`**

```
{ok, enabled, items: [{id, name, enabled, products, categories, mode, gift_products, gift_categories, percent, max, until}]}
```

**`drwallet_bonus_offer_save( $args )`** is a write. It takes the fields above and `actor`; no `id` creates an offer.
`until` is the last day (site date `Y-m-d`, `''` = none). Errors: `invalid_input` (with `errors`), `not_found`.

**`drwallet_bonus_offer_status( $args )`** is a write. It takes `id`, `enable` and `actor`.

**`drwallet_bonus_offer_delete( $args )`** is a write. It takes `id` and `actor`.

The event `bonus_offer.changed` is fired on every save, enable, disable and delete.

### Code guessing protection and frozen wallets

Switch "Stronger protection against guessing codes". The numbers are settings.

1. 5 wrong codes on an account in an hour stop code redemption on that account for 1 hour. Each account gets its
   own 5 tries.
2. When **3 accounts** were stopped like that from the same connection or device within 24 hours (each with its own
   5 wrong codes), three things happen:
   - The connection, the device, and every account that tried codes from them are blocked from redeeming for
     24 hours. Each account sees a warning.
   - **The wallets of the stopped accounts are frozen.** They cannot open My wallet, pay with the balance, withdraw,
     transfer, unlock content or redeem codes. The customers get an email, and the site admin gets one email listing
     the accounts.
   - Only an admin can lift the freeze, after a review. It does not end by itself. The customer gets an email when it
     is lifted.
3. Many wrong codes on the whole site raise an alarm: an email to the site admin, and optionally a short pause for
   everyone.

How the protection counts and records:

- A connection is the network address; IPv6 counts per /64. The device is a browser cookie, so the website has one
  and Social and the API do not: redemptions through Social and the API count per account only (5 wrong codes stop
  the account for an hour); the "3 stopped accounts" rule needs the website's connection or device.
- When every visitor reaches the site from the same address (a proxy, or Cloudflare with "Behind Cloudflare" off),
  the address is not used as a connection; only the device is.
- Every stop and freeze is in the audit log.
- Behind Cloudflare, the setting "Behind Cloudflare" must be on: the visitor's address is then read from
  `CF-Connecting-IP`, trusted only when the request comes from a Cloudflare address.
- Freeze and unfreeze emails to the customer are not sent while "Customer emails" is muted for the connector.

A code redemption refused by the protection answers one of these:

| Answer | When |
|---|---|
| `wallet_frozen` | The wallet is frozen |
| `too_many_attempts` | Comes with `retry_after` and `reason`: `account`, `group`, `ip` or `site` |

`drwallet_wallet()` gives `frozen: {at, reason (guessing|admin), by, data}`, or `null` when the wallet is not frozen.

**`drwallet_frozen_wallets()`**

```
{ok, enabled, items [{user_id, name, email, at, reason}]}
```

**`drwallet_wallet_freeze( $args )`** is a write. It takes `user`, `note` and `actor`.

```
{ok, user_id, frozen: true, changed}
```

**`drwallet_wallet_unfreeze( $args )`** is a write. It takes `user`, `note` (required: what the review found) and
`actor`.

```
{ok, user_id, frozen: false}
```

Unfreezing also lifts the account's code-redemption stop.

### Phase 3: settings, rules, audit log

**`drwallet_settings()`**

```
{ok, settings {field: value}, feature_keys}
```

- These are the fields of the Settings screen, e.g. `withdraw_mode`, `withdraw_users`, `topup_min`,
  `platform_cashback_days`, `order_gift_days`, `connector_mode`, `features {key: "0"|"1"}`, `rule_types {type: "0"|"1"}`,
  `rates {CUR: rate}`.
- Values are strings, the way the form holds them.

**`drwallet_settings_update( $args )`** is a write. It takes `changes` (field => value) and `actor`.

```php
drwallet_settings_update( array(
	'changes' => array( 'order_gift_days' => '7', 'features' => array( 'withdrawals' => true ) ),
	'actor'   => $actor,
) );
// {ok, changed [option names], other_problems {field: message}}   or   {ok:false, error:"invalid_input", fields {field: message}}
```

- Only the fields sent change; every other setting stays exactly as stored.
- Everything is checked like the Settings screen. Nothing is saved when a field you send is wrong, or when the change
  makes another field wrong.
- A problem already in the saved settings, such as a missing manual rate, does not block an unrelated change. It is
  listed in `other_problems`.
- `features`, `rule_types`, `rates` and `gateway_kinds` merge key by key.
- The connector can turn its own switch off.

**`drwallet_rules( $args )`** takes `type` (optional).

```
{ok, types, enabled_types, items [rule]}
```

A rule is:

```
{id, name, type, enabled, priority, starts_at, ends_at, days_of_week, time_from, time_to, config, created_at, ...}
```

**`drwallet_rule( $id )`**

```
{ok, rule}
```

**`drwallet_rule_save( $args )`** is a write. It takes `id` (absent = new rule), `input` and `actor`.

```
{ok, rule}
```

- `input` has the fields of a rule: `name`, `type`, `priority`, `enabled`, `starts_at`, `ends_at`, `days_of_week`,
  `time_from`, `time_to` and `config`.
- The easiest way to change a rule: read it, change fields, send it back.
- The type of an existing rule never changes.
- The checks are those of the Rules screen (`errors`).

**`drwallet_rule_status( $args )`** is a write. It takes `id`, `enable` and `actor`.

**`drwallet_rule_delete( $args )`** is a write. It takes `id` and `actor`.

**`drwallet_audit( $args )`** takes `cursor`, `limit`, `action` and `user`. Newest first.

```
{ok, items [{id, action, user_id, actor_id, via, data, created_at}], next_cursor}
```

## 5. Events

```php
add_action( 'drwallet_event', function ( string $type, array $data ) { /* write to the outbox */ }, 10, 2 );
// or one type: add_action( 'drwallet_event_transaction_created', function ( array $data ) { ... } );
```

When events fire:

- Only while the connector switch is on.
- Only **after the change is saved**. A change that is rolled back is never announced.
- A listener that throws is logged and ignored: it never breaks the wallet.
- Every `$data` has `event` (the event type) and `event_at` (ISO UTC). They are added after the data's own fields, so a
  transaction keeps its own `type`.
- No plaintext code is ever in an event.

| Type | When | Data |
|---|---|---|
| `transaction.created` | Any history row | `id, user_id, type, direction, amount, currency, source (credits), note, created_at` |
| `balance.changed` | After the transactions of one save, once per customer | `user_id, balances {CUR: {balance, cashback, withdrawable}}` |
| `credit.expiring` | Expiry notice time (Settings: notice hours) | `user_id, credit {id, source, currency, remaining, expires_at, ref, ...}`. Raised once per credit, by the hourly job, when the Balance expiry and Expiry notice switches are on (platform credits: also while Balance expiry is off) and the credit has something left. Not raised for a platform credit sent with `notify: false`: Social set its expiry and sends its own reminder. |
| `credit.expired` | A credit expired | audit data: `batch_id, currency, expired_amount, expires_at` |
| `wallet.adjusted` | Manual credit or debit (screen, API or connector) | audit data |
| `code.created`, `code.updated`, `code.used` | Codes | audit data: `code_id`, ... |
| `withdrawal.requested`, `withdrawal.decided` | Withdrawals | audit data: `withdrawal_id, currency, amount, ...` |
| `rule.changed` | Discount rules | audit data |
| `cashback_rule.changed` | Cashback rules | audit data: `rule_id, name, rule` |
| `bonus_offer.changed` | Bonus game offers | audit data: `offer_id, name, offer` |
| `security.code_guessing` | An account stopped, a group blocked, or the site alarm | audit data: `user_id(s), until, network (masked), why` |
| `wallet.frozen`, `wallet.unfrozen` | A wallet frozen (automatically or by an admin) or unfrozen after review | audit data: `reason` / `note` |
| `platform_credit.added`, `platform_credit.cancelled` | Platform cashback | audit data |
| `settings.changed` | Settings saved (screen, import or connector) | `changed [option names], actor_id, via` |
| `gift.redeemed` | A gift bought as a code was redeemed | `order_id, purchase_order_id, buyer_id, user_id` |
| `order_gift.code_created`, `order_gift.code_disabled` | Order gift codes | `order_id, user_id` |
| `order_gift.transferred` | An order changed owner | `order_id, from_user_id, to_user_id` |
| `audit` | Any other audit row | `id, action, user_id, actor_id, via, data, created_at` |

"Audit data" events have the shape `{id, action, user_id, actor_id, via, data {…}, created_at}`.

Earlier history is not sent as events; read it with `drwallet_transactions()`.

## 6. Test on staging

`bin/staging-connector-test.php` calls every function against the real database.

```bash
wp --path=/path/to/wordpress eval-file staging-connector-test.php
```

- It uses two throw-away customers and puts the settings back when it finishes.
- It refuses to run unless the site URL contains "staging".
