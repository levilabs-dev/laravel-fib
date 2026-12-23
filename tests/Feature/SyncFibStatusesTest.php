<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use LeviLabs\LaravelFib\Enums\Payments\PaymentStatus;
use LeviLabs\LaravelFib\Enums\Payments\RefundStatus;
use LeviLabs\LaravelFib\Enums\Payouts\PayoutStatus;
use LeviLabs\LaravelFib\Models\FibPayment;
use LeviLabs\LaravelFib\Models\FibPayout;

it('re-checks pending payments and payouts', function () {
    FibPayment::create([
        'account' => 'default',
        'payment_id' => '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
        'amount' => 500,
        'currency' => 'IQD',
        'status' => PaymentStatus::Unpaid,
    ]);

    FibPayout::create([
        'account' => 'default',
        'payout_id' => '40a03031-691e-4fc3-a689-1e8447b5d591',
        'target_account_iban' => 'IQ23FIQB004073628710001',
        'amount' => 1000,
        'currency' => 'IQD',
        'status' => PayoutStatus::Created,
    ]);

    Http::fake([
        '*/auth/realms/fib-online-shop/protocol/openid-connect/token' => Http::response([
            'access_token' => 'fake-token',
            'expires_in' => 60,
        ], 200),
        '*/protected/v1/payments/*/status' => Http::response([
            'paymentId' => '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
            'status' => 'PAID',
            'validUntil' => '2022-01-31T12:26:12.544Z',
            'paidAt' => '2022-01-31T12:20:00.000Z',
            'amount' => ['amount' => 500, 'currency' => 'IQD'],
            'decliningReason' => null,
            'declinedAt' => null,
            'paidBy' => null,
        ], 200),
        '*/protected/v1/payouts/*' => Http::response([
            'payoutId' => '40a03031-691e-4fc3-a689-1e8447b5d591',
            'status' => 'AUTHORIZED',
            'targetAccountIban' => 'IQ23FIQB004073628710001',
            'description' => null,
            'amount' => ['amount' => 1000, 'currency' => 'IQD'],
            'authorizedAt' => '2025-03-09T08:45:52.516174Z',
            'failedAt' => null,
        ], 200),
    ]);

    $this->artisan('fib:sync-statuses')->assertExitCode(0);

    expect(FibPayment::query()->where('payment_id', '4d6f7625-60f7-48e3-82e3-b4592a4eb993')->value('status'))
        ->toBe(PaymentStatus::Paid);

    expect(FibPayout::query()->where('payout_id', '40a03031-691e-4fc3-a689-1e8447b5d591')->value('status'))
        ->toBe(PayoutStatus::Authorized);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function fibPaymentRow(string $paymentId, array $attributes = []): FibPayment
{
    return FibPayment::query()->create([
        'account' => 'default',
        'payment_id' => $paymentId,
        'amount' => 500,
        'currency' => 'IQD',
        'status' => PaymentStatus::Unpaid,
        ...$attributes,
    ]);
}

/**
 * @param  array<string, string>  $statuses  payment id => FIB status
 */
function fakeFibStatuses(array $statuses): void
{
    $fakes = ['*/openid-connect/token' => Http::response(['access_token' => 'fake-token', 'expires_in' => 60])];

    foreach ($statuses as $paymentId => $status) {
        $fakes["*/payments/{$paymentId}/status"] = Http::response([
            'paymentId' => $paymentId,
            'status' => $status,
            'amount' => ['amount' => 500, 'currency' => 'IQD'],
        ]);
    }

    Http::fake([...$fakes, '*' => Http::response(['errors' => []], 404)]);
}

it('reaches every pending payment and payout even when the first one keeps failing', function () {
    fibPaymentRow('stuck');
    fibPaymentRow('paid');

    foreach (['payout-stuck', 'payout-done'] as $payoutId) {
        FibPayout::query()->create([
            'account' => 'default',
            'payout_id' => $payoutId,
            'target_account_iban' => 'IQ23FIQB004073628710001',
            'amount' => 1000,
            'currency' => 'IQD',
            'status' => PayoutStatus::Created,
        ]);
    }

    Http::fake(['*/payouts/payout-done' => Http::response([
        'payoutId' => 'payout-done',
        'status' => 'AUTHORIZED',
        'targetAccountIban' => 'IQ23FIQB004073628710001',
        'amount' => ['amount' => 1000, 'currency' => 'IQD'],
    ])]);
    fakeFibStatuses(['paid' => 'PAID']);

    $this->travel(1)->minutes();
    $this->artisan('fib:sync-statuses', ['--limit' => 1])->assertExitCode(0);
    $this->travel(1)->minutes();
    $this->artisan('fib:sync-statuses', ['--limit' => 1])->assertExitCode(0);

    expect(FibPayment::query()->where('payment_id', 'paid')->value('status'))->toBe(PaymentStatus::Paid)
        ->and(FibPayout::query()->where('payout_id', 'payout-done')->value('status'))->toBe(PayoutStatus::Authorized);
});

it('still checks a payment that expired recently', function () {
    fibPaymentRow('late', ['valid_until' => now()->subHour()]);
    fibPaymentRow('old', ['valid_until' => now()->subDays(2)]);
    fakeFibStatuses(['late' => 'PAID', 'old' => 'PAID']);

    $this->artisan('fib:sync-statuses')->assertExitCode(0);

    expect(FibPayment::query()->pluck('status', 'payment_id')->all())
        ->toBe(['late' => PaymentStatus::Paid, 'old' => PaymentStatus::Unpaid]);
});

it('follows an accepted refund to its final state', function () {
    $payment = fibPaymentRow('refunded', ['status' => PaymentStatus::Paid]);
    $payment->refund()->create(['status' => RefundStatus::Success]);
    fibPaymentRow('kept', ['status' => PaymentStatus::Paid]);
    fakeFibStatuses(['refunded' => 'REFUNDED', 'kept' => 'DECLINED']);

    $this->artisan('fib:sync-statuses')->assertExitCode(0);

    expect(FibPayment::query()->pluck('status', 'payment_id')->all())
        ->toBe(['refunded' => PaymentStatus::Refunded, 'kept' => PaymentStatus::Paid]);
});
