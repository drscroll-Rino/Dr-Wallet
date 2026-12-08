# Dr Wallet - working rules

WordPress / WooCommerce wallet plugin (WooCommerce 8+, PHP 7.4+, WordPress 6.4+). Branch: `feat/dr-wallet-parity`.

## Design for every site, not one shop

The plugin must work on any WooCommerce site. Every change considers all of these:

- **Checkout:** classic (shortcode) AND the Checkout block (Store API). A classic hook (`woocommerce_checkout_create_order`, `woocommerce_checkout_order_processed`, `woocommerce_after_checkout_validation`, `woocommerce_review_order_before_payment`...) needs its Store API counterpart (`woocommerce_store_api_checkout_update_order_meta`, `..._order_processed`, `..._update_order_from_request`, cart extensions).
- **Payment gateways:** never hard-code gateway ids; use the gateway kinds / filters (`includes/Gateways.php`, `includes/GatewayKinds.php`).
- **Currencies:** never assume USD/EGP; use `Currency::all()` / `Currency::base()` and the Converter. Two decimals only.
- **Multisite:** per-site tables and options; user meta is network-wide (use `Tables::siteKey()` for per-site markers); the legacy balance belongs to the legacy site only.
- **Languages:** every user-facing string is translatable (`dr-wallet` text domain), with a msgid in `languages/dr-wallet.pot` and an Arabic msgstr in `languages/dr-wallet-ar.po`. No msgfmt here: validate with a script (duplicates, missing, placeholders, and that every quoted string parses - an unescaped `"` breaks the file). `python3 bin/build.py <dir>` compiles `languages/*.mo` and builds the installable zip; rebuild the .mo after any .po change.
- **Phone numbers:** any country (`phone_digits` setting); **storage:** HPOS and legacy posts.

## Other rules

- Every new feature has an on/off switch (`includes/Features.php`), **off by default**; switch off = old behaviour exactly.
- Never mention the old wallet plugin's name in user-facing text.
- Buy as a gift: at most 5 units per gift line.
- Verify WooCommerce / WordPress hook names against the real source (raw.githubusercontent.com works; tag 9.4.0 / 6.4.0) and say what stays unverified.
- `vendor/bin/phpunit` must stay green; `php -l` changed files.
- Reviews are done by a separate read-only reviewer after each batch; fix what it verifies.
- Never merge into main or open a PR unless asked. Push normally (no force).
