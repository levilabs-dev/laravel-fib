# Changelog

All notable changes to `levilabs/laravel-fib` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `FibPayment::pollForStatus()` — configurable checkout polling aligned with FIB’s callback + Check Payment Status best practices (`fib.status_polling` / `FIB_STATUS_POLL_*` env vars).
- `PaymentStatusData::shouldContinuePolling()` and `PaymentStatus::isCheckoutTerminal()`.

### Changed

- IQD payment amounts are sent as whole numbers (no decimal point), matching FIB’s create-payment documentation.
- README: stage testing (Firebase Android apps), `fib-stage.fib.iq` vs `fib.stage.fib.iq`, and explicit status-tracking workflow.
- Config comments for stage base URL hosts and status polling defaults.
- Package namespace and Composer name moved to **Levi Labs** (`levilabs/laravel-fib`, `LeviLabs\LaravelFib`). The former `nizaamomer/laravel-fib` package should be abandoned on Packagist with replacement `levilabs/laravel-fib`.

### Fixed

- Payments, cancellations, refunds, and payouts are never sent twice. Only read-only requests are retried, and a failed retry throws the package exception instead of Laravel's `RequestException`.
- The sync command checks the least recently checked rows first, so rows that never resolve no longer block newer ones.
- `fib:sync-statuses` keeps checking an unpaid payment for one day after it expires, and follows accepted refunds until FIB reports `REFUNDED`.
- `refund()` throws on server, auth, timeout, and rate-limit errors instead of recording a declined refund.
- A declined second refund attempt no longer overwrites an accepted one.
- USD and EUR payouts keep their decimals (10.50 was sent as 11). IQD payouts are still whole numbers.
- An unknown `decliningReason` no longer breaks the status check.

## [1.0.2] - 2026-07-02

### Fixed

- `FibPayment::status()` threw `Undefined array key "validUntil"` against FIB's staging API, which doesn't always return `validUntil` on the status endpoint (unlike the create endpoint, where it's always present). `PaymentStatusData::$validUntil` is now nullable.
- The status-updated listener no longer overwrites a previously known `valid_until` (or `amount`/`currency`/`declining_reason`/`paid_at`/`declined_at`) with `null` when a later status response omits that field.

## [1.0.1] - 2026-07-01

### Added

- `docs/examples/PaymentController.php` — a full reference controller covering every public method.
- README: `payable` relation walkthrough with a copy-pasteable example, and a link to the full example controller.

## [1.0.0] - 2026-07-01

### Added

- **Payments**: `FibPayment::create()`, `status()`, `cancel()`, `refund()`.
- **Payouts**: `FibPayout::create()`, `authorize()`, `details()`.
- Typed DTOs (`PaymentData`, `PaymentStatusData`, `PayoutData`, `PayoutStatusData`, `RefundData`) and enums (`PaymentStatus`, `PaymentCategory`, `DecliningReason`, `PayoutStatus`, `PayoutCurrency`, `RefundStatus`) for every FIB response shape.
- `PaymentStatusData::isRefundable()` policy helper backed by `FIB_REFUNDABLE_FOR`.
- Optional `redirectUri`, `expiresIn`, and `category` parameters on `FibPayment::create()`.
- Multi-account support via the `accounts` array in `config/fib.php`.
- Shared, cached OAuth2 token per account (`FibAuthService`), refreshed a few seconds before real expiry.
- Automatic persistence: every create/status/refund/payout call fires an event that upserts into `fib_payments`, `fib_payouts`, and `fib_refunds` — no manual tracking code needed.
- `php artisan fib:sync-statuses` — polls pending payments/payouts directly against the FIB API, covering missed webhooks and the fact that payouts have no webhook at all.
- `payable` polymorphic relation on `FibPayment`/`FibPayout` models to link a payment/payout to your own order/subscription models.

### Security

- TLS certificate verification is always enabled and cannot be disabled through this SDK.
- Webhook payloads are never trusted — `FibPayment::status()` always re-verifies against FIB directly.
- IDs are URL-encoded before being interpolated into request paths.
- IBANs are format-validated before a payout is created.
- Amounts and the `refundableFor` window are validated against FIB's constraints (greater than zero; 12 hours–7 days) before any request is sent.

[1.0.2]: https://github.com/levilabs-dev/laravel-fib/releases/tag/v1.0.2
[1.0.1]: https://github.com/levilabs-dev/laravel-fib/releases/tag/v1.0.1
[1.0.0]: https://github.com/levilabs-dev/laravel-fib/releases/tag/v1.0.0
