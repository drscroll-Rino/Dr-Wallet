# Platform cashback: functions for a connector plugin

An outside platform (for example the review "safe" of a social platform) decides and computes cashback; Dr Wallet only
holds the money. A connector plugin on the **same site** calls these PHP functions directly (no HTTP, no new API).

Turn on **Dr Wallet > Settings > Features > Integrations > Platform cashback** (`platform_cashback`, off by default).
While it is off every function answers `{ok:false, error:"feature_disabled"}` and nothing is written.
Optional: **Wallet > Cashback for purchases only** (`cashback_purchase_only`, off by default).

Check that the wallet is there first: `defined( 'DRWALLET_VERSION' )` or `function_exists( 'drwallet_credit' )`.

Every function returns an array and never throws:
`{ok:true, ...}` or `{ok:false, error:"<code>", message:"<English text for logs>"}`.
Amounts are decimal strings with 2 decimals ("12.50"); dates are ISO 8601 UTC ("2026-02-01T00:00:00Z").

## Who: `user`

| Form | Meaning |
|---|---|
| `5` or `{"id": 5}` | WordPress user id |
| `"buyer@example.com"` or `{"email": "..."}` | Account email, then a unique billing email |
| `"+2010..."`, `"010..."` or `{"phone": "..."}` | Billing / account phone, matched on its trailing digits (Settings: phone digits), like the gift recipient lookup |

A digits-only string without `+` or a leading `0` is read as a user id: send `{"phone": "..."}` for such a phone.
No account (a guest who never registered) or more than one matching account: `user_not_found`.
The wallet trusts the caller: the connector decides who the customer is (from the platform session, never from the app).

## `drwallet_credit( array $args ): array`

| Key | Required | Notes |
|---|---|---|
| `user` | yes | See above |
| `amount` | yes | Positive, at most 2 decimals. The wallet computes no percentage |
| `currency` | yes | One of the wallet currencies (the order currency) |
| `ref` | yes | Once per ref (e.g. the order number): 1-100 characters, letters, digits and `. _ : # / -` |
| `expires_at` | no | ISO 8601 with a zone, `"Y-m-d H:i:s"` (UTC) or `"Y-m-d"` (end of that day, UTC). Default: 30 days. In the future, at most 10 years |
| `source` | no | Default `safe_review_cashback` (a-z, 0-9, `_`), kept in the audit log |
| `note` | no | Text of the line in the customer's wallet history (default: "Cashback (reference …)", translated) |
| `notify` | no | Default `false`: the platform sends its own messages, so the plugin's expiry email is skipped for this credit. `true` lets the plugin email the customer before it expires (`expiry_notice` switch) |

Answer: `duplicate`, `transaction_id`, `credit_id`, `ref`, `source`, `user_id`, `amount`, `currency`, `expires_at`,
`status` (`active` / `exhausted` / `expired` / `cancelled`), `balance` (that currency, after), `cashback` (its cashback part).

Same `ref` again: nothing is added; the first credit is returned with `duplicate: true` and its current `status`.
Same `ref` with another user, currency or amount: `ref_conflict` (nothing written).

## `drwallet_credit_cancel( $ref ): array`

Removes only the unspent part (one debit line in the history; the credit becomes `cancelled`).
Answer: `duplicate`, `ref`, `user_id`, `currency`, `amount` (original), `removed`, `spent`, `expired`, `transaction_id`
(null when nothing was left), `balance`. Unknown ref: `not_found`. A repeat returns the first answer with `duplicate: true`.
A cancelled ref cannot be credited again (a later `drwallet_credit` with it is a duplicate).

## `drwallet_credits( $user ): array`

Open cashback credits (active, not expired, something left) in spending order, soonest expiry first:
`credits: [{id, ref, currency, amount, remaining, expires_at, created_at}]`, plus `user_id`, `as_of`.

## `drwallet_get_balance( $user ): array`

`balance`, `cashback`, `currency`, `display` (formatted like the shop prices) for the shop currency (or the first wallet
currency), `balances: [{currency, balance, cashback, display}]` for every wallet currency, `user_id`, `as_of`.
`cashback` counts the plugin's order cashback and platform cashback.

## Rules the wallet applies

- **Spending order:** expiring balance first, soonest expiry first; then balance without an expiry; ties by the older one.
- **Expiry:** on its date the unspent part is removed by the hourly job, with a "Cashback expired (reference …)" line in
  the history. Platform cashback expires even when the general "Balance expiry" switch is off.
- **Purchases only** (`cashback_purchase_only`): cashback cannot be withdrawn or transferred; it pays orders (and sell
  content unlocks) only. The withdrawal form says so. Off: the old behaviour.
- **Refunds:** an order paid with cashback and later refunded to the wallet gets a normal refund credit, as for any
  wallet payment: that refund is ordinary balance, not cashback (so "purchases only" no longer applies to it).

## Error codes

`feature_disabled`, `unavailable` (the wallet did not start: WooCommerce missing or the old wallet plugin active),
`invalid_user`, `user_not_found`, `invalid_amount`, `invalid_currency`, `invalid_expires_at`, `invalid_ref`,
`invalid_source`, `ref_conflict`, `not_found`, `internal_error`.
