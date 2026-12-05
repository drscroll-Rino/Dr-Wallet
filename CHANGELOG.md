# Changelog

## Unreleased - Phase 1 (core wallet)

- Batch-based USD/EGP balance (`dr_wallet_batches`, usages, operations, withdrawals, audit log tables); reads and writes the TeraWallet ledger table.
- Integer money type (1e-8 units), half-up 2-decimal USD/EGP conversion at the operation-time rate (`RateNotConfigured` when unset).
- Pure `Allocator` (expiring batches first, open last, scope-aware, cross-currency) and atomic, idempotent `Ledger`
  (credit, debit, order spend, transfer, refund, cashback, expiry, withdrawals).
- Wallet gateway + partial-payment checkout fee, refund-to-wallet on cancel/refund, cashback on completion.
- Hourly expiry job with customer notices; feature toggles (`dr_wallet_features`).
- TeraWallet migration (`wp dr-wallet migrate --dry-run|--apply`) and `wp dr-wallet reconcile`; legacy balance mirror.
- English POT and Arabic PO skeleton; PHPUnit suite.
