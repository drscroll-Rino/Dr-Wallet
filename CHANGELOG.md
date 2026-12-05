# Changelog

## Unreleased - Phase 4 (discount rules)

- New table `dr_wallet_rules` (DB version 3) and admin tab WooCommerce > Dr Wallet > Rules: percent/fixed, quantity tiers, cart tiers, BOGO (cheapest free), bundles, free shipping; each type switchable, global kill switch `discount_rules`.
- Pure engine `Rules\Engine::evaluate(CartSnapshot, Customer, Context): Result` (priority order, stackable / non-stackable, per-line half-up rounding, no cent lost or created, never below zero), `Windows::isActive` (site time zone, cross-midnight), `Conditions`, `RuleConfig` validation, `RuleForm`, `Calc`, `Spread`.
- Conditions: roles, customers, first order, lifetime spend, payment method, shipping country/city, wallet balance, wallet gateway. Payment conditions apply once a gateway is chosen and are recalculated when it changes.
- WooCommerce glue: one negative fee per applied rule at priority 12 (code 10, wallet 20), `combine_with_codes` flag (default off, reason `code_applied`), free shipping through `woocommerce_package_rates`, `_dr_wallet_rules` order meta, read-only tier table on the product page.
- Admin: list with enable/disable, priority, window summary and status, create/edit per type, delete with confirmation, "Test a cart" debug panel, audit rows for every change.
- Arabic translations for all new strings. Tests: windows, every rule type, stacking, conditions, code interaction, validation, form parsing, audit service.

## Unreleased - Phase 3 (coupons and gift cards)

- One code system (`dr_wallet_codes`, `dr_wallet_code_usages`, DB version 2): types `wallet_credit` (coupon batch in the code currency), `cart_discount` (cart fee, rules engine) and `gift_card_game` (pending order, details step, consumed on completion).
- Codes are 160-bit random, stored only as HMAC-SHA256 under the site secret `dr_wallet_code_secret`; plaintext shown once (single notice or one-off CSV for 1-500 codes). Lookup by hash + `hash_equals`.
- Failed-attempt throttle per IP and per user (`dr_wallet_code_attempts_max`, default 10 / 15 min); one generic "Invalid code" message.
- Pure, tested: `CodeHasher`, `RateLimiter`/`AttemptThrottle`, `CodeValidity`, `CodeRules`, `DiscountMath`, `GiftCardFlow`; `CodeService` runs every change through the new `Ledger::atomicOp()` (+ `creditWithin`, `auditWithin`), so the migration marker, user locks and idempotency apply.
- My Account endpoints `dr-wallet-redeem` and `dr-wallet-gift`; admin tab WooCommerce > Dr Wallet > Codes (list, create, batch CSV, enable/disable, limited edit, usage log, audit).
- Settings: `dr_wallet_code_attempts_max`. Arabic translations for all new strings.

## Unreleased - Phase 2 (admin panel + top-up gate)

- Fix: every ledger write path now migrates the user's legacy TeraWallet balance first (`Migration::ensureUser`, same transaction, idempotent marker `migration:user:{id}`);
  prevents the legacy mirror overwrite / double count. Migration also skips users that already have batches (reported as `skipped_has_batches`).
- WooCommerce > Dr Wallet admin: overview, customer search + manual add/deduct (expiry, scope, reason, optional email), withdrawals, audit log, settings,
  migration dry run/apply and reconcile. RTL-ready `assets/admin.css`.
- Top-up gate (`closed` default | `all` | `selected`) and My Account `dr-wallet-topup` endpoint; paid top-up orders credit a `topup` batch (idempotent). Feature `topup` stays off by default.
- Rate source: `fox` (via swappable reader, unverified) or `manual` fallback; `RateNotConfigured` when neither is available.
- Settings: `dr_wallet_withdraw_min` (enforced), `dr_wallet_topup_max`, `dr_wallet_topup_expiry_days`, `dr_wallet_rate_source`, `dr_wallet_topup_mode/users`.
- `Ledger::debit` accepts `scope_filter`; new pure helpers `TopupGate`, `SettingsValidator`, `AdjustForm`, `NotifyMessage`, `AuditFormat`.
- Arabic translations for all new strings.

## Unreleased - Phase 1 (core wallet)

- Batch-based USD/EGP balance (`dr_wallet_batches`, usages, operations, withdrawals, audit log tables); reads and writes the TeraWallet ledger table.
- Integer money type (1e-8 units), half-up 2-decimal USD/EGP conversion at the operation-time rate (`RateNotConfigured` when unset).
- Pure `Allocator` (expiring batches first, open last, scope-aware, cross-currency) and atomic, idempotent `Ledger`
  (credit, debit, order spend, transfer, refund, cashback, expiry, withdrawals).
- Wallet gateway + partial-payment checkout fee, refund-to-wallet on cancel/refund, cashback on completion.
- Hourly expiry job with customer notices; feature toggles (`dr_wallet_features`).
- TeraWallet migration (`wp dr-wallet migrate --dry-run|--apply`) and `wp dr-wallet reconcile`; legacy balance mirror.
- English POT and Arabic PO skeleton; PHPUnit suite.
