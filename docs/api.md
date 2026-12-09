# Dr Wallet application API (`dr-wallet/v1`) - DRAFT

> **Status: DRAFT, not yet agreed with DrSocial.** Every shape below is expected to change until the open
> questions at the end are answered. Nothing outside the wallet (company data, app-side fields) is defined here.
> Version rules are in "Versioning".

Server-to-server only: the DrSocial connector calls Dr Wallet; Dr Wallet never calls the app. Base URL:
`https://<site>/wp-json/dr-wallet/v1/...` (with plain permalinks `?rest_route=/dr-wallet/v1/...`; the signature does not depend on which).

The API is **off by default**. While the `api` feature (Dr Wallet > Settings > Features) is off, every route answers `503 api_disabled`.

## 1. Authentication

Every request carries three headers:

| Header | Value |
|---|---|
| `X-DrWallet-Key-Id` | the key id (32 hex chars), public |
| `X-DrWallet-Timestamp` | unix time in seconds |
| `X-DrWallet-Signature` | lower-case hex `HMAC-SHA256(secret, canonical_string)` |

The HMAC key is the **secret string exactly as shown to the admin** (64 hex characters, used as text, not decoded).

### Canonical string

```
METHOD "\n" PATH_WITH_QUERY "\n" TIMESTAMP "\n" sha256_hex(BODY)
```

* `METHOD`: upper-case HTTP method.
* `PATH_WITH_QUERY`: the REST **route** - `/dr-wallet/v1/...` - without `/wp-json`, without a trailing slash, without host.
  If there is a query string, append `?` and the **canonical query**: parameters sorted by name (bytewise), names and values
  `rawurlencode`d (RFC 3986, space = `%20`), joined as `a=1&b=2`. The query is signed, so `user_id` cannot be changed in transit.
* `TIMESTAMP`: the same decimal string sent in the header.
* `sha256_hex(BODY)`: lower-case hex SHA-256 of the raw request body bytes; for GET the hash of the empty string
  (`e3b0c442...b855`).
* No trailing newline.

### Example

Secret `example-secret` (illustration only), `POST /dr-wallet/v1/admin/adjust`, timestamp `1767225600`, body `{"a":1}`:

```
POST
/dr-wallet/v1/admin/adjust
1767225600
015abd7f5cc57a2dd94b7590f04ad8084273905ee33ec5cebeae62276a97f862
```

signature = `44d7b399f96a7cba425f380074a30acb921f52341e99e737b301c466bbcb8369`.

A GET example: `GET /dr-wallet/v1/me/balance?user_id=5` signs the path `/dr-wallet/v1/me/balance?user_id=5`.

```php
$ts   = (string) time();
$path = '/dr-wallet/v1/me/transactions?page=1&per_page=20&user_id=5';   // params sorted by name
$sig  = hash_hmac( 'sha256', "GET\n{$path}\n{$ts}\n" . hash( 'sha256', '' ), $secret );
```

### Checks (all failures are the same generic `401`)

1. Headers present and well-formed; the key exists and is `active` (revoked keys fail).
2. `|now - timestamp| <= 300` seconds.
3. Signature compared with `hash_equals`.
4. Replay: a signature already accepted for that key is refused for 10 minutes (so every request needs a fresh timestamp or body).
5. Rate limit per key (default **120 requests / minute**, setting `dr_wallet_api_rate_limit`, 1-10000): `429` with `Retry-After`.
6. Scope check: `403` when the key lacks the endpoint's scope.

The `401` response never says which check failed.

### Scopes

| Scope | Endpoints |
|---|---|
| `balance:read` | `GET /me/balance` |
| `transactions:read` | `GET /me/transactions` |
| `company:read` | `GET /company` (placeholder) |
| `codes:redeem` | `POST /me/codes/redeem` (wallet-credit codes, including codes marked "mobile app only") |
| `admin:write` | `POST /admin/adjust`, `POST /admin/withdrawals/{id}/decide` |

## 2. Envelope and errors

```json
{ "ok": true,  "data": { } }
{ "ok": false, "error": { "code": "validation_failed", "message": "...", "fields": { "amount": "..." } } }
```

`fields` appears only on validation errors. No stack traces, SQL or internal messages are ever returned.

| HTTP | `error.code` | When |
|---|---|---|
| 400 | `validation_failed`, `invalid_request` | bad parameter / body (not a JSON object, too large > 64 KB, field errors) |
| 401 | `unauthorized` | any authentication failure |
| 403 | `forbidden` | key lacks the scope |
| 404 | `not_found` | unknown user id / withdrawal id (generic, no detail) |
| 409 | `idempotency_conflict` | `idempotency_key` reused with a different body, or still in progress |
| 409 | `insufficient_balance` | deduct larger than the matching balance (nothing changed) |
| 409 | `conflict` | operation refused (e.g. withdrawal not pending, decided differently) |
| 429 | `rate_limited` | over the per-key limit (`Retry-After` header) |
| 500 | `server_error` | anything unexpected (detail only in the server log) |
| 501 | `not_implemented` | `GET /company` placeholder |
| 503 | `api_disabled` | API feature is off |

Unknown routes / wrong methods are answered by WordPress itself (`rest_no_route`, 404/405) in WordPress's own JSON shape.

## 3. Read endpoints

Amounts are decimal **strings**. `total`/`remaining` keep the stored precision (8 decimals); `display` is rounded half-up to 2.
Datetimes are ISO 8601 UTC (`...Z`). Currencies are the site's wallet currencies (`USD` and `EGP` by default, or the list set with `custom_currencies`); every wallet currency is always present.

### `GET /me/balance?user_id=5` - scope `balance:read`

```json
{
  "ok": true,
  "data": {
    "user_id": 5,
    "currencies": {
      "USD": {
        "total": "12.50500000",
        "display": "12.51",
        "batches": [
          { "id": 11, "remaining": "10.50000000", "display": "10.50", "currency": "USD", "expires_at": null,
            "scope_summary": { "limited": false, "products": 0, "categories": 0 }, "source": "topup" },
          { "id": 14, "remaining": "2.00500000", "display": "2.01", "currency": "USD", "expires_at": "2026-02-01T00:00:00Z",
            "scope_summary": { "limited": true, "products": 2, "categories": 1 }, "source": "admin" }
        ]
      },
      "EGP": { "total": "0.00000000", "display": "0.00", "batches": [] }
    },
    "as_of": "2026-01-01T00:00:00Z"
  }
}
```

Only current batches are listed (active, not expired, remaining > 0). `scope_summary` is counts only, never product or category lists.
A customer whose legacy wallet balance has not been migrated yet (`wp dr-wallet migrate`) shows zero until it is.

### `GET /me/transactions?user_id=5&page=1&per_page=20` - scope `transactions:read`

`page` >= 1; `per_page` 1..100 (default 20); anything else is `400`. Newest first, from the shared ledger table
(`woo_wallet_transactions`: legacy rows plus every row Dr Wallet writes). Columns that the table lacks are `null`.

```json
{
  "ok": true,
  "data": {
    "user_id": 5, "page": 1, "per_page": 20, "total": 45, "total_pages": 3,
    "items": [
      { "id": 45, "category": "credit", "amount": "1.50000000", "currency": "USD", "mode": "wallet_admin_credit",
        "created_at": "2026-01-01 10:00:00", "details": "Manual credit (api): Goodwill" }
    ]
  }
}
```

`category` is always `credit` or `debit` (on the old wallet's table it is read from `type`; that table's `category`
holds the kind, e.g. `partial_payment`). `mode` is `null` when the table's `mode` column is numeric (old wallet table).
`details` is stripped of markup and cut to 200 characters. `created_at` is the stored value (see open questions: time zone).

### `GET /company?user_id=5` - scope `company:read` - PLACEHOLDER

Always `501 not_implemented` (after authentication and the scope check). No company fields are defined by the wallet.

```json
{ "ok": false, "error": { "code": "not_implemented", "message": "This endpoint is not implemented yet." } }
```

## 4. Admin write endpoints (scope `admin:write`)

Both are audited with the actor `api:{key_id}` (audit payload `actor`); the numeric actor id is `0`, never a WordPress user.
They call the same Ledger methods as the admin screen (credit with source `admin`; debit with the scope-filter rule).

### `POST /admin/adjust`

```json
{
  "user_id": 5,
  "action": "add",
  "currency": "USD",
  "amount": "10.50",
  "reason": "Goodwill",
  "expires_at": "2026-03-01T00:00:00Z",
  "scope": { "products": [4], "categories": [] },
  "notify_customer": false,
  "idempotency_key": "drsocial-2026-0001"
}
```

* `action`: `add` (new `admin` batch) or `deduct` (spending order; with `scope` only batches whose scope lies inside it are used; unscoped batches are then excluded).
* `amount`: decimal **string** (or integer), > 0, up to 8 integer digits and 8 decimals. Floats are refused.
* `reason`: required, max 500 chars. `expires_at`: `null` (open) or UTC `YYYY-MM-DDTHH:MM[:SS]Z`, in the future, `add` only.
* `scope`: `null`, or an object with `products` / `categories` arrays of positive ids (at least one id; an empty object is refused).
* `notify_customer`: boolean, default false; emails the customer once (not on replay).
* `idempotency_key`: **required**, 1-128 printable ASCII characters, no spaces. Scoped per API key. A replay with the same body returns the
  stored result (`replayed: true`) and writes nothing; the same key with a different body is `409 idempotency_conflict`.

Response:

```json
{ "ok": true, "data": { "action": "add", "user_id": 5, "currency": "USD", "amount": "10.50000000",
  "transaction_id": 46, "batch_id": 21, "batches": null,
  "balance": { "total": "10.50000000", "display": "10.50" }, "replayed": false } }
```

For `deduct`, `batch_id` is `null` and `batches` lists `{batch_id, amount}`. `balance` is the user's current balance in that currency.

### `POST /admin/withdrawals/{id}/decide`

```json
{ "decision": "approve", "note": "Paid by bank transfer" }
```

`decision`: `approve` | `reject` (reject returns the held amount to the customer). `note`: optional string, max 500.
Idempotent by withdrawal: repeating the same decision returns the same result; the opposite decision is `409 conflict`; unknown id is `404`.

```json
{ "ok": true, "data": { "withdrawal_id": 3, "decision": "approve", "status": "approved", "transaction_id": null } }
```

## 4b. Code redemption (scope `codes:redeem`)

### `POST /me/codes/redeem`

Body: `{"user_id": 5, "code": "XXXX-XXXX-XXXX", "idempotency_key": "optional"}`. Redeems a wallet-credit code for that
customer. Codes marked "Mobile app only" in the admin are accepted here and refused on the website (the website answers
"Invalid code"). Gift-card and cart-discount codes are not redeemed through this endpoint yet (`422 invalid_code`).

- `200` `{"data":{"amount":"5.00","currency":"USD","replayed":false}}`
- **Retries.** If the answer was lost, send the request again (newly signed). When that customer already redeemed that
  code and cannot redeem it again, the answer is the original success with `"replayed": true`; nothing is credited twice.
  For a code a customer may redeem several times, send an `idempotency_key` (8 to 64 characters: letters, digits,
  `_ . : -`), unique per intended redemption: a repeat with the same key, user and code answers the first result with
  `"replayed": true` for 24 hours (this memory is a cache, so it is best effort). The same key with another code is
  `409 idempotency_conflict`.
- `400` `validation_failed` (missing `user_id` or `code`, malformed `idempotency_key`), `404` unknown user
- `422` `invalid_code` for any unusable code (unknown, used up, expired, locked to another customer, not a wallet code). One generic message; it is not said which.
- `429` `too_many_attempts` with `Retry-After` when that customer has too many failed attempts (the same limit and the
  same counter as the website's Redeem Code form: by default 10 failures in 15 minutes). Successes and retries do not count.
- `403` when the key lacks `codes:redeem`. A replayed signed request is refused as usual.

## 5. Versioning

* The namespace carries the major version: `dr-wallet/v1`. Within v1 changes are additive only: new optional request fields,
  new response fields, new endpoints. Clients must ignore unknown response fields.
* Removing or renaming a field, changing a type, or changing the canonical string requires `dr-wallet/v2`, served side by side for a deprecation period.
* While this document is marked DRAFT, v1 may still change; the version is bumped to "agreed" only after the open questions are closed.

## 6. OPEN QUESTIONS for DrSocial (to be confirmed)

1. **Company data**: which fields does `GET /company` return, where does the data live (DrSocial's storage or a WordPress user meta that
   DrSocial writes), and who owns the schema? Currently a 501 placeholder; nothing invented.
2. **Rate limits**: is 120 requests/minute per key enough? Per user or per key? Do you want burst headers (`X-RateLimit-*`)?
3. **Writes from the app**: may the app write at all (`admin/adjust`, withdrawal decisions), or only read? If only read, we will not issue `admin:write` keys.
   If it may write: which of add / deduct, what limits per request/day, and what `reason` text should customers see?
4. **Identity**: is a WordPress `user_id` the app's identifier, or does the app need a lookup by email / phone / DrSocial id?
5. **Transactions**: is the stored `created_at` (site-local or database time, legacy behaviour) acceptable, or do you need UTC with an offset?
   Do you need filtering (by date, category) or only paging?
6. **Balance shape**: are batches (with expiry) enough, or does the app want a flattened "expiring soon" field? Is `scope_summary` counts-only enough?
7. **Key handling**: one key per environment (staging / production)? Rotation period? How will the secret be delivered (the admin copies it once from the API tab)?
8. **Timestamp / clock**: confirm NTP-synced servers (tolerance is +-300 s) and that the connector can sign the canonical query as specified.
9. **CORS**: not needed (server-to-server); confirm no browser will call this API directly.
10. **Webhooks**: does the app need to be told about balance changes (expiry, top-up)? Not built; polling only.
