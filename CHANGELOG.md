# Changelog

## Unreleased - Feature switches

- **Send a completed order as a gift** (feature `order_gift`, off by default). Settings: products and / or categories (search, multi-select; none = every product; sub-categories included) and a waiting period (default 10 days, 0 = none) counted from when the current owner got the order. The owner of an eligible completed order sees "Send as a gift" (also in My Account > Orders); before the period ends the button explains how many days are left. After a warning (code only they know, cannot be cancelled or refunded, the order leaves their account and they lose access) and a required tick, a code is shown once with Copy (only a hash is kept). Redeeming it on Redeem Code moves the order to the redeeming account with all its details and its original date (customer, billing and shipping details, download permissions); the old owner is emailed. The order keeps an ownership history (dashboard: names, emails, dates; customer: dates only). Order actions: skip / restore the waiting period for one order, disable an unused code. A cancelled / refunded / failed order disables its code; a transferred order never returns wallet money automatically.
- No return from the customer side: with "No-refund consent before payment" on, the My Account "Cancel" action (and its handler) is not offered for orders with a gift or a no-refund code product, gift card orders or gift recipient orders (`woocommerce_valid_order_statuses_for_cancel`, WC 9.4.0). Refunds are made by hand by the shop only. Fix: the prepared gift order meta key no longer collides with the recipient-order key.
- **Gift orders ready at payment** (feature `gift_order_upfront`, off by default, needs Buy as a gift). A gift bought as a code (shown or emailed) gets its game order as soon as it is paid: Pending payment, total 0, payment method Code Voucher (DR Wallet), under the buyer's name but linked to no account (no billing email), so it shows in no My Account. Redeeming the code moves that order to the redeeming account and to Processing; when someone else redeems it the buyer gets a customer note (emailed by WooCommerce) that the gift was redeemed. Stock is taken once by the purchase (the prepared order is excluded through `woocommerce_can_reduce_order_stock` / `woocommerce_can_restore_order_stock`, WC 9.4.0). A refunded or cancelled purchase cancels the prepared orders still waiting.
- No-refund consent: new wording "once I place the order and receive the code, the code or gift cannot be refunded or exchanged in any way" (checkout, classic and block); with the switch on, the Buy-as-a-gift box on the product page shows the same warning before the gift is added to the cart. Site language (translated).
- Gift card code orders now carry the payment method "Code Voucher (DR Wallet)" (id `dr_wallet_code_voucher`); older ones show the same title through `woocommerce_order_get_payment_method_title` (display only). The one-time new code is shown in a card under the Codes sub-tabs with a Copy button.
- **My wallet is on by default** (`wallet_page` default changed to on, owner's choice): customers see My Account > My wallet without a switch to turn on. A shop that turned it off keeps it off.
- **Designed My wallet and Redeem a code pages** (feature `account_design`, on by default, owner's choice; off = the plain tables and form). Balance card with the shop-currency balance, other currencies, Top up / Redeem buttons; cashback, expiring-within-30-days and pending-withdrawal tiles; balance by expiry with source and expiry badges; coloured transaction list; withdrawal form and requests as cards; a large code box on the redeem page. Follows the theme's text colour (light or dark), right-to-left ready, phone friendly; accent via the `dr_wallet_account_accent` filter or `--drw-accent`. `assets/account.css`, loaded on My Account only.
- **Wallets screen: filters and sorting** (feature `wallets_filters`, off by default; off = the screen exactly as before). Search by username, email, display name or #ID; filters for status, role, remaining / total deposits / total spent ranges in a chosen wallet currency, has cashback, balance expiring within 7/30/90 days, pending withdrawal request, registration date and last activity date; every column sorts both ways (remaining, deposits and spent per currency); 20/50/100/200 per page; new Registered and Last activity columns. One query with the totals as joined sub-queries, built from whitelisted parts only (`includes/Admin/WalletFilters.php`); checked on MariaDB 10.11 against the old wallet's history table layout.
- **Wallet history on the old wallet's table** (found on staging: `type` = credit/debit, `category` = kind such as `partial_payment`, `mode` = a number). Customer history and the API showed old rows as "other" / "partial_payment" with no sign, and the Wallets screen's deposits / spent totals missed them; our own rows had their kind stored as 0. New rows now put credit/debit in `type` and the kind in `category` (old wallet names: topup, cashback, purchase, transfer...), and write `mode` only when it is a text column; readers take credit/debit from `type` first. Spent = kinds purchase / partial_payment (or text mode wallet_payment). Both table layouts are covered (`includes/LegacyTx.php`).
- **Platform cashback** (feature `platform_cashback`, off by default), for cashback decided by an outside platform (review cashback): PHP functions for a connector plugin on the same site, `drwallet_credit()`, `drwallet_credit_cancel()`, `drwallet_credits()`, `drwallet_get_balance()`, and the `DRWALLET_VERSION` constant (`docs/platform-cashback.md`). A credit is added once per reference (a repeat returns the same transaction marked as a duplicate; another amount, user or currency with the same reference is refused), with an expiry date (default: the new "Platform cashback life" setting, 30 days) and its own history line; the customer is found by user id, email or phone. A cancellation removes only the unspent part and reports what was removed and what was already spent. Open credits are listed with their remaining amount and expiry, soonest first (their spending order). Expired platform cashback is removed on its date with a history line, even when general expiry is off. The plugin's expiry email is skipped for these credits unless the platform asks for it. An order paid with platform cashback that is later cancelled gives the cashback back to the same credit (reference, expiry and purchase-only kept).
- Platform cashback is always purchase-only: never withdrawn or transferred (an exception is a manual adjustment). **Order cashback for purchases only** (feature `cashback_purchase_only`, off by default) does the same for the plugin's own order cashback; the withdrawal form says so.

- **No-refund consent before payment** (feature `no_refund_consent`, off by default). A cart that holds a Buy-as-a-gift line, or a product marked with the new product option "Code product: no refund once paid", shows a required tick box: "once I pay, the code or gift cannot be refunded and its value cannot be returned". The order is refused on the server until it is ticked: classic checkout (`woocommerce_after_checkout_validation`) and Checkout block (cart extension `dr-wallet-consent`, checked on `woocommerce_store_api_checkout_update_order_from_request`; `assets/blocks-consent.js`). The consent time is stored on the order and shown on the admin order screen. Hooks verified against WooCommerce 9.4.0. The consent is bound to the gift / code lines (a different cart asks again), survives address or shipping changes and a declined card, and is also asked on the pay-for-order page for orders that need it.

- **Send gifts by email only** (feature `gift_email_only`, off by default, needs Buy as a gift). The gift box asks for an email address only (no phone lookup), shows a warning that the buyer is responsible for the address (a wrong address sends the gift to someone else, and a sent gift cannot be refunded or cancelled), and requires a confirmation tick before the gift is added to the cart. The time of the confirmation is kept on the order line and shown to the admin.

- **Final pre-staging review fixes** (three reviewers over the whole plugin):
  - Settings: saving or importing settings crashed (missing class import); the features panel now shows the real state of "Coupons on top-up" / "Gateway charge" on older sites; a rejected balance adjustment no longer pre-fills the Settings form; replacing a currency in one save works.
  - Money: the wallet partial-payment fee no longer lowers the order tax; legacy balances use the shop's own currency (not a currency switcher's) and wait when it is unknown; a site without the old wallet gets a history table instead of failing every wallet movement; the withdrawal form works (it crashed after holding the amount) and takes cents only; a cross-currency wallet payment covers the full order instead of falling a few cents short; an order paid again after its wallet part was returned debits that part again; refunded top-up / cashback credit is flagged on the order.
  - Codes and gifts: redeeming a gift-card code can no longer move an unrelated pending order to Processing (legacy order storage); payment-method discount rules keep their method on the pay-for-order page and update live in the Checkout block; a gift stuck in "issuing" can be retried; first-order conditions count paid orders, not only completed ones; trashed unpaid orders give their code use back.
  - Translations: two Arabic strings broke the .po file (unescaped quotes); fixed, 79 unused entries removed, Arabic `.mo` shipped.

- **Checkout block (WooCommerce Blocks) support**, checked against the WooCommerce 9.4.0 source. Every hook the classic checkout used now has its Store API counterpart:
  - **Money fix:** the wallet partial payment and discount codes were applied to a Checkout block cart but never written on the order (`woocommerce_checkout_create_order` / `woocommerce_checkout_order_processed` do not run there), so the wallet was not debited and a code use was not consumed. They now attach on `woocommerce_store_api_checkout_update_order_meta`, and the code is consumed on `woocommerce_store_api_checkout_order_processed` (a refused code stops the checkout with its message). The discount rules record attaches the same way.
  - A reused order (resumed order, Checkout block draft) no longer keeps a wallet allocation or a code the cart no longer has.
  - The wallet payment method is registered for the Checkout block (`assets/blocks-wallet-method.js`, plain script); the server still decides when it is offered.
  - "Use my wallet balance" appears in the block's order summary (`assets/blocks-wallet-toggle.js`, `extensionCartUpdate`, namespace `dr-wallet`, cart data `extensions.dr-wallet`).
  - Buy as a gift: the quantity cap and the payment-method rule are also checked on `woocommerce_store_api_checkout_update_order_from_request`. The cart clamp already ran there (the Store API runs `woocommerce_check_cart_items`), and gift lines were already saved (`woocommerce_checkout_create_order_line_item` runs for block orders too).
  - A retried payment keeps its code (single-use and per-user-limit codes included): the use held by the customer's own unpaid order that the checkout reuses (`order_awaiting_payment` / `store_api_draft_order`) is not counted against them when the cart is recalculated (`CodeService::evaluateDiscount( ..., $heldOrderId )`, read-only). If the cart changed and a new order is made, the old order is cancelled first (its use released), then the new order takes the use; `applyDiscount` stays the only gate, so no extra use is ever granted. Earlier: a code use survives a declined payment: the code stays in the session until the order is paid (removed on payment complete / thank-you page), so a retry reuses the same order instead of making a full-price one. Unpaid Checkout block orders holding a code use are cancelled by WooCommerce's unpaid-order job like classic ones, which releases the use. A refused code answers 409 so the block refreshes the cart.
  - Payment-method discount rules: on the Checkout block POST the chosen method is written to the session before the cart is recalculated (the Store API never does it), so the order is priced with the method really used.
  - Wallet payment errors are shown in the Checkout block (thrown as the message; the block clears notices); failure results carry `redirect`. The toggle script loads only on a Checkout block page.
  - Same feature switches as the classic checkout; nothing new to turn on.
- Verified against WooCommerce 9.4.0 / WordPress 6.4.0 source (previously unverified): `woocommerce_order_edit_status` (fires inside `set_status()` for manual changes, before the status hooks), `woocommerce_cancel_unpaid_order`, `woocommerce_cod_process_payment_order_status`, order meta box save order (data 40, actions 50), `payment_gateways()` does not apply the available-gateways filter, meta `LIKE` wraps the value in `%...%`, `wpmu_drop_tables( $tables, $site_id )`, core `wp_initialize_site` at priority 10.

- **Wallet currencies for any site** (feature `custom_currencies`, off by default: USD and EGP with one rate, exactly as before).
  - The Settings list "Wallet currencies" (ISO codes; the first is the base of the rates) replaces the fixed USD/EGP pair. Only 2-decimal currencies are accepted (KWD, JPY... are refused). A currency that holds balances, withdrawals or codes cannot be removed.
  - One manual rate per currency ("X per 1 base"), or FOX per currency with the manual value as fallback. A currency without a rate cannot be converted (its balance pays only orders in the same currency); never a silent default.
  - Conversion between any two currencies: from the base x rate, to the base / rate, between two others x one cross factor (rounded once). USD/EGP results are unchanged.
  - Safety: a currency that holds balances, withdrawals or codes can neither leave the list nor be dropped by turning the switch off (or by an import); a batch in a currency outside the list is skipped at checkout instead of failing, and old allocations in such a currency can still be refunded. Changing the first (base) currency clears the manual rates. The USD/EGP rate is kept while the switch is on. Cross factors never overflow for large rates (long division) and are truncated when the coverage must not exceed the debit.
  - Every allocation line records its own rate (`original_rate` per currency); older allocations keep using their single rate.
  - Screens, selects, rules, codes, actions, sell content, the API balances and the Wallets list (one "Remaining" column per currency, sortable) follow the list.

- **Multisite.** Each site of a network has its own wallet tables, settings, codes and balances.
  - Network activation installs every site (first 200 at once; any other site installs itself on its first page load). A site added later is installed at once (`wp_initialize_site`); a deleted site drops its wallet tables (`wpmu_drop_tables`, by the deleted site's own prefix). Network deactivation clears each site's cron.
  - The shared legacy ledger table is read per site (`blog_id`) on the Wallets screen, the customer history and the API.
  - Legacy balance migration (background job, CLI, and the automatic migration before a customer's first wallet write) and the legacy balance mirror run on the main site only; other sites never read the legacy balance, because that balance lives in network-wide user meta (migrating it on every site would credit it once per site). Filter `dr_wallet_is_legacy_site` to choose another site.
  - Daily-visit and "referred by" markers are kept per site (unchanged keys on a single site and the main site).

- **Phone numbers from any country** (gift recipient lookup). New setting "Digits that identify a phone number" (default 10, as before; 9 for Saudi Arabia / UAE; 6-15). The country code, a leading 0, spaces, dashes, brackets and Arabic-Indic digits are ignored. A digits-only copy of `billing_phone` (`_dr_wallet_phone_digits`) is kept in step on every save, so formatted numbers are found; accounts saved before this are still compared digit by digit. Two matching accounts still count as "not found".

- **Export / import settings** (feature `settings_transfer`, off by default; Integrations group). A card at the bottom of the Settings tab downloads the whole Settings form as a JSON file (`format: dr-wallet-settings`, `version: 1`) and imports one (file upload or pasted text).
  - The file holds settings only: no balances, codes, rules, API keys, secrets or customer lists (the top-up and withdrawal customer lists are never exported, and an import keeps this site's lists).
  - An import is merged over this site's current settings and goes through the same validator as a normal save: if anything is refused, nothing is saved and the form shows the fields. Payment gateways that are not installed here are left out and listed.
  - A file from a newer plugin version is refused. Switches missing from an older file import as off.

- **Gift orders wait for payment** (feature `gift_pay_later`, off by default, needs Buy as a gift):
  - Any payment method may pay for a gift (cash on delivery and manual methods are no longer removed from gift checkout).
  - A gift order that is not paid stays unpaid in the buyer's account: an online payment that did not go through stays **Pending payment**; a cash on delivery gift order is created **On hold** instead of Processing (On hold, not Pending, so WooCommerce still sends the new-order emails and holds the stock). WooCommerce's "cancel unpaid orders" job leaves gift orders alone.
  - Every gift line shows a visible "Gift" row (buyer's order page, admin order screen, order emails): "Code shown to you" or "Sent to: <what the buyer typed>". The admin screen also shows the recipient account (id, name, email) or "email (no account)".
  - The gift is issued once the admin confirms the money: change the status to Processing (or Completed) **by hand** (order screen or bulk edit), or use the new order action "Buy as a gift: payment received, issue the gift" (an unpaid order is moved to Processing, which issues). The confirming admin is noted on the order. Then the flow continues as before: code shown to the buyer, or sent to the other customer.
  - Orders paid online (payment complete) are still issued automatically. A gateway that collects nothing never issues by itself: the order gets a note "waiting for you to confirm the payment".
  - The confirm action is offered only for orders with a registered buyer, and always works on a fresh copy of the order.
  - Not verified against WooCommerce source (unavailable offline): the hooks `woocommerce_order_edit_status`, `woocommerce_cod_process_payment_order_status`, `woocommerce_cancel_unpaid_order`, `woocommerce_after_order_itemmeta`, and whether REST status changes count as manual.
  - Switch off: unchanged behaviour.

- **Automatic payment-gateway detection** (feature `gateway_autodetect`, off by default). The plugin scans the gateways installed on the site (enabled or not) and sorts each into:
  - *Online payment*: credited at payment complete / Completed; may pay for a gift.
  - *Manual confirmation* (bank transfer, cheque, InstaPay...): a top-up is also credited when an admin moves the order to Processing.
  - *Cash on delivery*: never credited at Processing, never offered for a gift.
  - WooCommerce core gateways and any gateway class extending them are detected for sure; others are guessed from the id and title (English and Arabic words, the safer kind wins) and marked "guessed, please check". Until the admin confirms a guess in the new **Payment gateways** card, it is treated like cash on delivery for money decisions (no Processing credit, no gift). Admin choices are kept even if a gateway plugin is removed.
  - With the switch off, nothing changes (bacs / cheque / cod as before). The three filters still apply on top of the detected lists.
- **Online gateways for top-up automatically** (feature `topup_gateways_auto`, off by default, needs detection): every enabled gateway the admin CONFIRMED as online payment is offered for top-up in addition to the ticked ones (a guess is never added).
- Note: with detection on, third-party online gateways (Stripe, Paymob...) are guesses, so they are not offered for a gift until the admin confirms them; the card lists them in red. Confirm them before turning detection on, or a paid gift order may be refused until the next status change.
- Detection words cover common spellings (hamza variants, توصيل / استلام / الباب, livraison, invoice, purchase order, pay later). Gateway ids with dots or colons are accepted; a gateway left on "Automatic" never blocks saving the settings.
- Arabic strings for both switches and the Payment gateways card.

- **Gateway ids are no longer hard-coded.** Sites with other payment plugins set their own lists through filters (arrays of gateway ids; anything that is not an array keeps the default; `dr_wallet` is dropped from the two top-up lists but kept in the gift deny-list):
  - `dr_wallet_offline_gateways` (default `bacs`, `cheque`, `cod`): marked "offline" on the top-up settings screen; the warning now names the selected offline gateways and the ones credited at Processing (new translated string).
  - `dr_wallet_topup_processing_gateways` (default `bacs`, `cheque`): a top-up paid with these is credited when an admin moves the order to Processing. Every gateway is still credited at payment complete and at Completed.
  - `dr_wallet_gift_unpaid_gateways` (default `cod`): now cleaned the same way.
- HPOS audit: orders are read only through `wc_get_orders()` / `wc_get_order()`; the one direct SQL query (lifetime spend) has separate HPOS and legacy branches. Product meta is still post meta (products are not orders).

- **Review fixes (codes and Buy as a gift).**
  - Editing a code's value now reaches the database (the production store dropped the `value` column; tests used a store that kept it). Both stores share one column list.
  - Buy as a gift is issued only for a really paid order: gateways that collect no money (`cod` by default, filter `dr_wallet_gift_unpaid_gateways`) are removed from checkout when the cart holds a gift, and issuing checks `is_paid()` and the gateway. Nothing is issued for cash on delivery.
  - Issuing happens once (database lock taken before anything is created), only for orders with gift lines, and all or nothing: a failure removes what was created, marks the order, and offers the order action "Buy as a gift: issue the gift again".
  - At most 5 units per gift line, enforced on the product page, the cart, checkout and the block cart.
  - Send to a registered customer: one paid order on their account plus an email (sender, products x quantities, order link); no code. Send to an email without an account: the code is emailed and also shown to the buyer until used. Show: shown to the buyer only.
  - The recipient field answers every refusal with one message and never says whether an email has an account; failed lookups are throttled per buyer.
  - A refunded, cancelled or failed gift order disables its unused codes. Gift orders created on other accounts are listed in a note for manual review.
  - Gift recipient orders earn no cashback and cannot be paid.
  - Code usage summary counts net uses of active redemptions (a released discount is not a use; a gift card is one use).
  - Admin code edit is one validated save (name, value, expiry, max uses), with the real reason shown on refusal.
  - `POST /me/codes/redeem`: per-user failed-attempt throttle shared with the website (`429 too_many_attempts`); a retry of a successful redemption answers the original success with `replayed: true`; optional `idempotency_key`.
  - A gift code that cannot be consumed cancels the pending order made for it. Withdrawal refusals are translated for customers.

- Buy as a gift is a separate box under the add-to-cart form. For a variable game the buyer must choose at least one variation, and can choose several variations with a quantity each; each one becomes its own cart line with the same gift choice (show the code, or send to a registered customer). Several games can be gifted in one cart, each line with its own choice.

- My Account menu entry renamed **Redeem Code**. A gift code creates the customer's normal order in one step (processing), with billing details from the account. No game account ID is asked for.
- **Buy as a gift** (game option, feature `buy_as_gift`, off by default; product checkbox "Buy as a gift"): the buyer chooses to show the gift code to themselves (kept sealed until used, shown on the order page) or to send it to a registered customer found by account email or phone number: a paid gift order is then created on that customer's account (processing) and they get an email. Nothing is issued until the order is paid.
- The app side stays a placeholder: `POST /me/codes/redeem` handles wallet-credit codes; game and discount codes answer `422` until the app flow is defined.

- Withdrawals: customers request a withdrawal only when the **withdrawal gate** allows them (closed | all | selected customers, off by default) and the Withdrawals feature is on. Requests are held at once and reviewed by the admin.
- My Account > **My wallet** (feature `wallet_page`, off by default): balances per currency with expiry dates, recent transactions, the customer's withdrawal requests and the request form.
- Codes: bulk enable/disable from the list; usage summary (uses, customers, totals) on each code page.
- Arabic strings for everything added in this round.

- Codes can be marked **Mobile app only** (new checkbox on the code form). Such codes are refused on the website and accepted by the new `POST /me/codes/redeem` endpoint (scope `codes:redeem`). Only wallet-credit codes are redeemed through the API for now.

- Every user-facing feature can be switched on or off in one grouped Settings > Features panel (Wallet, Top-up, Codes, Actions, Discount rules, Integrations). Off stops the feature fully and keeps all data. Existing defaults are unchanged.
- New switches: `codes` (master), `codes_gift_cards`, `codes_wallet_credit`, `codes_cart_discount`, `partial_payment`, `topup_gateway_charge` (default off), `topup_coupons` (default off), `sell_content`. The two top-up switches replace the separate checkboxes; sites that saved the old options keep their value until Settings is saved once.
- Pure `FeatureGate` holds the combination rules. `SettingsValidator` rejects any switch value other than 0/1 and nothing is saved on an error. Per-action and per-rule-type switches are part of the same form (rule type changes keep their audit row).
- Referral cookie capture, rewards and the My Account box need `actions` and the referral switch.
- Legacy balances migrate automatically in the background (cron, 100 users per batch, safe to repeat); the manual Apply button is gone, Dry run and Reconcile remain as reports. The text "Migrated from the legacy wallet" is used for new migration rows.
- Tests: defaults, gates, validator (0/1, junk, nothing saved), migration batches.

## Unreleased - Parity with the live legacy wallet site

- Top-up: minimum (`dr_wallet_topup_min`, default 1), maximum default now 100000, allowed payment gateways (`dr_wallet_topup_gateways`, empty = none), coupons on top-up (`dr_wallet_topup_allow_coupons`, off refuses coupons and Dr Wallet codes, on credits the full entered amount), optional "Gateway charge" fee line (`dr_wallet_topup_gateway_charge`, `_fee_percent`, `_fee_fixed`; pure `TopupFees::compute`). Pure `TopupPolicy` holds the decisions. Offline gateways can be selected (warning shown); bank transfer / cheque credit at `processing` or `completed`, cash on delivery at `completed`.
- Wallet actions (feature `actions`, each switch off by default): signup, product review, daily visit, referrals (`?dr_ref=`, 30-day signed cookie, code on My Account). One ledger operation per idempotency key with an audit row; new batch sources `signup`, `review`, `visit`, `referral`.
- Sell content shortcode `[dr-wallet-sell-content]` with unlock form, table `dr_wallet_unlocks` (DB version 5), `Ledger::debitWithin`, `Ledger::unscopedBalance`.
- Admin tab Wallets (50 per page, search, sort by USD/EGP balance, total deposits, total spent); Settings section "Actions".
- Arabic translations for all new strings. Tests: fees, top-up policy, settings validation, referrals, sell content, action idempotency, wallet rows.

## Unreleased - Phase 5 (application bridge)

- REST API `dr-wallet/v1` for the DrSocial connector (DRAFT contract in `docs/api.md`): `GET /me/balance`, `GET /me/transactions`, `GET /company` (501 placeholder), `POST /admin/adjust`, `POST /admin/withdrawals/{id}/decide`. Feature `api`, **off by default** (every route 503 `api_disabled`).
- HMAC-SHA256 request signing (`X-DrWallet-Key-Id`, `-Timestamp`, `-Signature` over `METHOD\nPATH?query\nTIMESTAMP\nsha256(body)`), +-300 s window, replay cache (10 min), per-key rate limit (`dr_wallet_api_rate_limit`, default 120/min), generic 401. Pure `Api\Signature::verify` with injected clock.
- Table `dr_wallet_api_keys` (DB version 4); keys with scopes `balance:read`, `transactions:read`, `company:read`, `admin:write`; the signing secret is derived from a per-key salt and the non-autoloaded `dr_wallet_api_secret` option and shown once. Admin tab WooCommerce > Dr Wallet > API: create, list, revoke.
- `admin/adjust` reuses `Admin\AdjustForm` validation and the same `Ledger::credit` / `Ledger::debit`; required `idempotency_key` (replay returns the stored result, different body = 409). `Ledger` accepts an `api_actor` (`api:{key_id}`; actor id stays 0, label in the audit payload) and `result_extra`; `decideWithdrawal` takes an optional API actor.
- Settings: `dr_wallet_api_rate_limit`. Arabic translations for all new strings. Tests: signature (golden string, tamper, stale/future, replay, revoked, missing), pipeline with in-memory stores (balance shape, pagination bounds, scope policy, rate limit, idempotent adjust, validation, 501 placeholder, withdrawals).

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

- Fix: every ledger write path now migrates the user's legacy balance first (`Migration::ensureUser`, same transaction, idempotent marker `migration:user:{id}`);
  prevents the legacy mirror overwrite / double count. Migration also skips users that already have batches (reported as `skipped_has_batches`).
- WooCommerce > Dr Wallet admin: overview, customer search + manual add/deduct (expiry, scope, reason, optional email), withdrawals, audit log, settings,
  migration dry run/apply and reconcile. RTL-ready `assets/admin.css`.
- Top-up gate (`closed` default | `all` | `selected`) and My Account `dr-wallet-topup` endpoint; paid top-up orders credit a `topup` batch (idempotent). Feature `topup` stays off by default.
- Rate source: `fox` (via swappable reader, unverified) or `manual` fallback; `RateNotConfigured` when neither is available.
- Settings: `dr_wallet_withdraw_min` (enforced), `dr_wallet_topup_max`, `dr_wallet_topup_expiry_days`, `dr_wallet_rate_source`, `dr_wallet_topup_mode/users`.
- `Ledger::debit` accepts `scope_filter`; new pure helpers `TopupGate`, `SettingsValidator`, `AdjustForm`, `NotifyMessage`, `AuditFormat`.
- Arabic translations for all new strings.

## Unreleased - Phase 1 (core wallet)

- Batch-based USD/EGP balance (`dr_wallet_batches`, usages, operations, withdrawals, audit log tables); reads and writes the legacy wallet ledger table.
- Integer money type (1e-8 units), half-up 2-decimal USD/EGP conversion at the operation-time rate (`RateNotConfigured` when unset).
- Pure `Allocator` (expiring batches first, open last, scope-aware, cross-currency) and atomic, idempotent `Ledger`
  (credit, debit, order spend, transfer, refund, cashback, expiry, withdrawals).
- Wallet gateway + partial-payment checkout fee, refund-to-wallet on cancel/refund, cashback on completion.
- Hourly expiry job with customer notices; feature toggles (`dr_wallet_features`).
- Legacy wallet migration (`wp dr-wallet migrate --dry-run|--apply`) and `wp dr-wallet reconcile`; legacy balance mirror.
- English POT and Arabic PO skeleton; PHPUnit suite.
