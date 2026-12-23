<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use LeviLabs\LaravelFib\Contracts\Payments\FibPaymentServiceContract;
use LeviLabs\LaravelFib\Data\Payments\PaymentData;
use LeviLabs\LaravelFib\Enums\Payments\PaymentCategory;
use LeviLabs\LaravelFib\Enums\Payments\PaymentStatus;
use LeviLabs\LaravelFib\Enums\Payments\RefundStatus;
use LeviLabs\LaravelFib\Exceptions\FibPaymentException;
use LeviLabs\LaravelFib\Models\FibPayment;
use LeviLabs\LaravelFib\Models\FibRefund;

beforeEach(function () {
    Http::fake([
        '*/auth/realms/fib-online-shop/protocol/openid-connect/token' => Http::response([
            'access_token' => 'fake-token',
            'expires_in' => 60,
        ], 200),
    ]);
});

it('creates a payment and persists it', function () {
    Http::fake([
        '*/protected/v1/payments' => Http::response([
            'paymentId' => '9dfa724f-4784-4487-811b-63057b540503',
            'readableCode' => 'S3LE-NZ2S-ZNGF',
            'qrCode' => 'data:image/png;base64,fake',
            'personalAppLink' => 'https://personal.stage.first-iraqi-bank.co/x',
            'businessAppLink' => 'https://business.stage.first-iraqi-bank.co/x',
            'corporateAppLink' => 'https://corporate.stage.first-iraqi-bank.co/x',
            'validUntil' => '2022-01-31T12:15:44.020920Z',
        ], 202),
        '*/auth/realms/fib-online-shop/protocol/openid-connect/token' => Http::response([
            'access_token' => 'fake-token',
            'expires_in' => 60,
        ], 200),
    ]);

    $payment = app(FibPaymentServiceContract::class)->create(500.0, 'Order #1');

    expect($payment)->toBeInstanceOf(PaymentData::class)
        ->and($payment->paymentId)->toBe('9dfa724f-4784-4487-811b-63057b540503')
        ->and($payment->readableCode)->toBe('S3LE-NZ2S-ZNGF');

    expect(FibPayment::query()->where('payment_id', $payment->paymentId)->exists())->toBeTrue();
});

it('rejects a non-positive amount', function () {
    app(FibPaymentServiceContract::class)->create(0.0);
})->throws(InvalidArgumentException::class);

it('formats IQD amounts as whole numbers without decimals', function () {
    Http::fake([
        '*/protected/v1/payments' => Http::response([
            'paymentId' => '9dfa724f-4784-4487-811b-63057b540503',
            'readableCode' => 'S3LE-NZ2S-ZNGF',
            'qrCode' => 'data:image/png;base64,fake',
            'validUntil' => '2022-01-31T12:15:44.020920Z',
        ], 202),
    ]);

    app(FibPaymentServiceContract::class)->create(505.0, 'Order #1');

    Http::assertSent(function ($request) {
        return ($request['monetaryValue']['amount'] ?? null) === '505';
    });
});

it('sends redirectUri, expiresIn and category on create', function () {
    Http::fake([
        '*/protected/v1/payments' => Http::response([
            'paymentId' => '9dfa724f-4784-4487-811b-63057b540503',
            'readableCode' => 'S3LE-NZ2S-ZNGF',
            'qrCode' => 'data:image/png;base64,fake',
            'personalAppLink' => null,
            'businessAppLink' => null,
            'corporateAppLink' => null,
            'validUntil' => '2022-01-31T12:15:44.020920Z',
        ], 202),
    ]);

    app(FibPaymentServiceContract::class)->create(
        amount: 505.0,
        redirectUri: 'https://example.test/redirect',
        expiresIn: 'PT8H6M12.345S',
        category: PaymentCategory::Pos,
    );

    Http::assertSent(function ($request) {
        return $request->url() === 'https://fib.stage.fib.iq/protected/v1/payments'
            && $request['redirectUri'] === 'https://example.test/redirect'
            && $request['expiresIn'] === 'PT8H6M12.345S'
            && $request['category'] === 'POS'
            && $request['refundableFor'] === 'P7D';
    });
});

it('rejects a refundable_for window outside FIB\'s 12h-7d range', function () {
    config()->set('fib.refundable_for', 'PT1H');

    app(FibPaymentServiceContract::class)->create(500.0);
})->throws(InvalidArgumentException::class);

it('polls until a paid status is returned', function () {
    $calls = 0;

    Http::fake(function ($request) use (&$calls) {
        if (str_contains($request->url(), 'openid-connect/token')) {
            return Http::response(['access_token' => 'fake-token', 'expires_in' => 60], 200);
        }

        $calls++;
        $status = $calls < 2 ? 'UNPAID' : 'PAID';

        return Http::response([
            'paymentId' => '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
            'status' => $status,
            'validUntil' => now()->addMinutes(15)->toIso8601String(),
            'paidAt' => $status === 'PAID' ? now()->toIso8601String() : null,
            'amount' => ['amount' => 500, 'currency' => 'IQD'],
            'decliningReason' => null,
            'declinedAt' => null,
            'paidBy' => ['name' => 'Test User', 'iban' => 'IQ00FIQB000000000000000'],
        ], 200);
    });

    $status = app(FibPaymentServiceContract::class)->pollForStatus(
        '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
        initialWaitSeconds: 0,
        pollIntervalSeconds: 0,
        maxAttempts: 5,
    );

    expect($status->isPaid())->toBeTrue()
        ->and($calls)->toBeGreaterThanOrEqual(2);
});

it('checks a payment status and persists it', function () {
    Http::fake([
        '*/protected/v1/payments/*/status' => Http::response([
            'paymentId' => '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
            'status' => 'UNPAID',
            'validUntil' => '2022-01-31T12:26:12.544Z',
            'paidAt' => null,
            'amount' => ['amount' => 500, 'currency' => 'IQD'],
            'decliningReason' => null,
            'declinedAt' => null,
            'paidBy' => null,
        ], 200),
    ]);

    $status = app(FibPaymentServiceContract::class)->status('4d6f7625-60f7-48e3-82e3-b4592a4eb993');

    expect($status->status)->toBe(PaymentStatus::Unpaid)
        ->and($status->isPaid())->toBeFalse()
        ->and($status->isRefundable())->toBeFalse()
        ->and($status->amount)->toBe(500.0);

    expect(FibPayment::query()->where('payment_id', $status->paymentId)->value('status'))
        ->toBe(PaymentStatus::Unpaid);
});

it('handles a status response missing validUntil without erasing a previously known one', function () {
    FibPayment::query()->create([
        'account' => 'default',
        'payment_id' => '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
        'amount' => 500,
        'currency' => 'IQD',
        'status' => PaymentStatus::Unpaid,
        'valid_until' => now()->addHour(),
    ]);

    Http::fake([
        '*/protected/v1/payments/*/status' => Http::response([
            'paymentId' => '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
            'status' => 'UNPAID',
            // validUntil intentionally omitted — FIB's staging API doesn't
            // always return it on the status endpoint.
            'paidAt' => null,
            'amount' => ['amount' => 500, 'currency' => 'IQD'],
            'decliningReason' => null,
            'declinedAt' => null,
            'paidBy' => null,
        ], 200),
    ]);

    $status = app(FibPaymentServiceContract::class)->status('4d6f7625-60f7-48e3-82e3-b4592a4eb993');

    expect($status->validUntil)->toBeNull();

    expect(FibPayment::query()->where('payment_id', $status->paymentId)->value('valid_until'))
        ->not->toBeNull();
});

it('parses REFUND_REQUESTED and REFUNDED statuses without error', function (string $status) {
    Http::fake([
        '*/protected/v1/payments/*/status' => Http::response([
            'paymentId' => '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
            'status' => $status,
            'validUntil' => '2022-01-31T12:26:12.544Z',
            'paidAt' => '2022-01-31T10:00:00.000Z',
            'amount' => ['amount' => 500, 'currency' => 'IQD'],
            'decliningReason' => null,
            'declinedAt' => null,
            'paidBy' => null,
        ], 200),
    ]);

    $result = app(FibPaymentServiceContract::class)->status('4d6f7625-60f7-48e3-82e3-b4592a4eb993');

    expect($result->status)->toBe(PaymentStatus::from($status));
})->with(['REFUND_REQUESTED', 'REFUNDED']);

it('cancels a payment', function () {
    Http::fake([
        '*/protected/v1/payments/*/cancel' => Http::response(null, 204),
    ]);

    $result = app(FibPaymentServiceContract::class)->cancel('4d6f7625-60f7-48e3-82e3-b4592a4eb993');

    expect($result)->toBeTrue();
});

it('accepts a refund and persists it', function () {
    FibPayment::query()->create([
        'account' => 'default',
        'payment_id' => '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
        'amount' => 500,
        'currency' => 'IQD',
        'status' => PaymentStatus::Paid,
    ]);

    Http::fake([
        '*/protected/v1/payments/*/refund' => Http::response(null, 202),
    ]);

    $refund = app(FibPaymentServiceContract::class)->refund('4d6f7625-60f7-48e3-82e3-b4592a4eb993');

    expect($refund->isSuccessful())->toBeTrue()
        ->and($refund->status)->toBe(RefundStatus::Success);

    expect(FibRefund::query()->where('fib_trace_id', null)->value('status'))
        ->toBe(RefundStatus::Success);
});

it('records a declined refund with its trace id and error codes', function () {
    FibPayment::query()->create([
        'account' => 'default',
        'payment_id' => '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
        'amount' => 500,
        'currency' => 'IQD',
        'status' => PaymentStatus::Paid,
    ]);

    Http::fake([
        '*/protected/v1/payments/*/refund' => Http::response([
            'traceId' => 'trace-123',
            'errors' => [['code' => 'REFUND_WINDOW_EXPIRED']],
        ], 400),
    ]);

    $refund = app(FibPaymentServiceContract::class)->refund('4d6f7625-60f7-48e3-82e3-b4592a4eb993');

    expect($refund->isSuccessful())->toBeFalse()
        ->and($refund->traceId)->toBe('trace-123')
        ->and($refund->errorCodes)->toBe(['REFUND_WINDOW_EXPIRED']);

    expect(FibRefund::query()->where('fib_trace_id', 'trace-123')->value('status'))
        ->toBe(RefundStatus::Failed);
});

it('throws on an unexpected refund response', function () {
    Http::fake([
        '*/protected/v1/payments/*/refund' => Http::response(['ok' => true], 200),
    ]);

    app(FibPaymentServiceContract::class)->refund('4d6f7625-60f7-48e3-82e3-b4592a4eb993');
})->throws(FibPaymentException::class);

it('does not record a gateway failure as a declined refund', function (int $httpStatus) {
    Http::fake([
        '*/protected/v1/payments/*/refund' => Http::response(null, $httpStatus),
    ]);

    app(FibPaymentServiceContract::class)->refund('4d6f7625-60f7-48e3-82e3-b4592a4eb993');
})->with([500, 401])->throws(FibPaymentException::class);

it('keeps an accepted refund when a second attempt is declined', function () {
    FibPayment::query()->create([
        'account' => 'default',
        'payment_id' => '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
        'amount' => 500,
        'currency' => 'IQD',
        'status' => PaymentStatus::Paid,
    ]);

    Http::fake([
        '*/protected/v1/payments/*/refund' => Http::sequence()
            ->push(null, 202)
            ->push(['traceId' => 'trace-2', 'errors' => [['code' => 'ALREADY_REFUNDED']]], 400),
    ]);

    app(FibPaymentServiceContract::class)->refund('4d6f7625-60f7-48e3-82e3-b4592a4eb993');
    app(FibPaymentServiceContract::class)->refund('4d6f7625-60f7-48e3-82e3-b4592a4eb993');

    expect(FibRefund::query()->sole()->status)->toBe(RefundStatus::Success);
});

it('accepts a declining reason it does not know', function () {
    Http::fake([
        '*/protected/v1/payments/*/status' => Http::response([
            'paymentId' => '4d6f7625-60f7-48e3-82e3-b4592a4eb993',
            'status' => 'DECLINED',
            'amount' => ['amount' => 500, 'currency' => 'IQD'],
            'decliningReason' => 'SOMETHING_NEW',
        ], 200),
    ]);

    $status = app(FibPaymentServiceContract::class)->status('4d6f7625-60f7-48e3-82e3-b4592a4eb993');

    expect($status->status)->toBe(PaymentStatus::Declined)
        ->and($status->decliningReason)->toBeNull();
});

it('retries status checks but never a payment creation', function () {
    config()->set('fib.http.retry_times', 3);
    config()->set('fib.http.retry_sleep_ms', 0);

    Http::fake([
        '*/protected/v1/payments' => Http::response(null, 500),
        '*/protected/v1/payments/*/status' => Http::sequence()
            ->push(null, 500)
            ->push(['paymentId' => 'pay-1', 'status' => 'PAID', 'amount' => ['amount' => 500, 'currency' => 'IQD']]),
    ]);

    expect(fn () => app(FibPaymentServiceContract::class)->create(500.0))->toThrow(FibPaymentException::class)
        ->and(Http::recorded(fn ($request) => str_ends_with($request->url(), '/payments')))->toHaveCount(1)
        ->and(app(FibPaymentServiceContract::class)->status('pay-1')->status)->toBe(PaymentStatus::Paid);
});
