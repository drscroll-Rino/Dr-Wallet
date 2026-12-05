# Changelog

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
