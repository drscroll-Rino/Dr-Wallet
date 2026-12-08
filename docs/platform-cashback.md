# Platform cashback: functions for a connector plugin

An outside platform (for example the review "safe" of a social platform) decides and computes cashback; Dr Wallet only
holds the money. A connector plugin on the **same site** calls these PHP functions directly (no HTTP, no new API).

Turn on **Dr Wallet > Settings > Features > Integrations > Platform cashback** (`platform_cashback`, off by default).
While it is off every function answers `{ok:false, error:"feature_disabled"}` and nothing is written.
Platform cashback is always purchase-only: it is never withdrawn or transferred. An exception is made by hand by the shop
(Wallets screen: deduct from this customer, credit the other one).
Optional: **Wallet > Order cashback for purchases only** (`cashback_purchase_only`, off by default) does the same for the
plugin's own order cashback.
Default life: **Settings > Cashback, refunds and withdrawals > Platform cashback life (days)**, default 30 (one month).

Check that the wallet is there first: `defined( 'DRWALLET_VERSION' )` or `function_exists( 'drwallet_credit' )`.

Every function returns an array and never throws:
`{ok:true, ...}` or `{ok:false, error:"<code>", message:"<English text for logs>"}`.
Amounts are decimal strings with 2 decimals ("12.50"); dates are ISO 8601 UTC ("2026-02-01T00:00:00Z").

## Who: `user`

| Form | Meaning |
|---|---|
| `5` or `{"id": 5}` | WordPress user id |
| `"buyer@example.com"` or `{"email": "..."}` | Account email, then a unique billing email |
| `"+2010..."`, `"010..."`, `"5551234"` or `{"phone": "..."}` | Billing / account phone, matched on its trailing digits (Settings: phone digits), like the gift recipient lookup |

A digits-only string is a user id only when it has at most 6 digits, no leading 0, and fewer digits than the phone digits setting; anything longer is a phone.
For a larger id send an integer or `{"id": ...}`. No account (a guest who never registered), more than one matching
account, or (multisite) an account that is not a member of this site: `user_not_found`.
The wallet trusts the caller: the connector decides who the customer is (from the platform session, never from the app).

## `drwallet_credit( array $args ): array`

| Key | Required | Notes |
|---|---|---|
| `user` | yes | See above |
| `amount` | yes | Positive, at most 2 decimals. The wallet computes no percentage |
| `currency` | yes | One of the wallet currencies (the order currency) |
| `ref` | yes | Once per ref (e.g. the order number): 1-100 characters, letters, digits and `. _ : # / -`. Not case-sensitive (`ord-1a` = `ORD-1A`) |
| `expires_at` | no | ISO 8601 with a zone, `"Y-m-d H:i:s"` (UTC) or `"Y-m-d"` (end of that day, UTC). Default: the "Platform cashback life" setting (30 days unless changed); a date sent here wins. In the future, at most 10 years |
| `source` | no | Default `safe_review_cashback` (a-z, 0-9, `_`), kept in the audit log |
| `note` | no | Text of the line in the customer's wallet history (default: "Cashback (reference …)", translated) |
| `notify` | no | Default `false`: the platform sends its own messages, so the plugin's expiry email is skipped for this credit. `true` lets the plugin email the customer before it expires (`expiry_notice` switch; window: Settings "Expiry notice window") |

Answer: `duplicate`, `transaction_id`, `credit_id`, `ref`, `source`, `user_id`, `amount`, `currency`, `expires_at`,
`status` (`active` / `exhausted` / `expired` / `cancelled`), `balance` (that currency, after), `cashback` (its cashback part).

Same `ref` again: nothing is added; the first credit is returned with `duplicate: true` and its current `status`, even
when the retry comes after its expiry date or the account was deleted since. Same `ref` with another user, currency or
amount: `ref_conflict` (nothing written).

## `drwallet_credit_cancel( $ref ): array`

Removes only the unspent part (one debit line in the history; the credit becomes `cancelled`). A credit whose date has
passed but that the hourly job has not removed yet is reported as `expired` (with its "expired" history line), not
`removed`.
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
- **Purchases only:** platform cashback cannot be withdrawn or transferred, whatever the switches; it pays orders (and
  sell content unlocks) only, and the withdrawal form says so. `cashback_purchase_only` extends this to the plugin's
  own order cashback. With `platform_cashback` and `cashback_purchase_only` both off: the old behaviour.
- **Cancelled orders:** when an order paid with platform cashback is cancelled, refunded or fails, its share goes back
  to the same credit (same reference and expiry, still purchase-only), with a "Refund to wallet" history line. Past its
  date it is given back and expires at once; a credit the platform already cancelled is given back and removed again.
  With `cashback_purchase_only` on the same applies to the plugin's own order cashback. Other balance comes back as
  before (an open refund credit).

## Error codes

`feature_disabled`, `unavailable` (the wallet did not start: WooCommerce missing or the old wallet plugin active),
`invalid_user`, `user_not_found`, `invalid_amount`, `invalid_currency`, `invalid_expires_at`, `invalid_ref`,
`invalid_source`, `ref_conflict`, `not_found`, `internal_error`.
