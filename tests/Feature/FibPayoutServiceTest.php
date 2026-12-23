<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use LeviLabs\LaravelFib\Contracts\Payouts\FibPayoutServiceContract;
use LeviLabs\LaravelFib\Data\Payouts\PayoutData;
use LeviLabs\LaravelFib\Enums\Payouts\PayoutStatus;
use LeviLabs\LaravelFib\Exceptions\FibPayoutException;
use LeviLabs\LaravelFib\Models\FibPayout;

beforeEach(function () {
    Http::fake([
        '*/auth/realms/fib-online-shop/protocol/openid-connect/token' => Http::response([
            'access_token' => 'fake-token',
            'expires_in' => 60,
        ], 200),
    ]);
});

it('creates a payout and persists it', function () {
    Http::fake([
        '*/protected/v1/payouts' => Http::response([
            'payoutId' => '40a03031-691e-4fc3-a689-1e8447b5d591',
        ], 200),
        '*/auth/realms/fib-online-shop/protocol/openid-connect/token' => Http::response([
            'access_token' => 'fake-token',
            'expires_in' => 60,
        ], 200),
    ]);

    $payout = app(FibPayoutServiceContract::class)->create(
        amount: 1000,
        targetAccountIban: 'IQ23FIQB004073628710001',
        description: 'test',
    );

    expect($payout)->toBeInstanceOf(PayoutData::class)
        ->and($payout->payoutId)->toBe('40a03031-691e-4fc3-a689-1e8447b5d591');

    expect(FibPayout::query()->where('payout_id', $payout->payoutId)->exists())->toBeTrue();
});

it('rejects an invalid iban', function () {
    app(FibPayoutServiceContract::class)->create(1000, 'not-an-iban');
})->throws(InvalidArgumentException::class);

it('rejects a non-positive amount', function () {
    app(FibPayoutServiceContract::class)->create(0, 'IQ23FIQB004073628710001');
})->throws(InvalidArgumentException::class);

it('authorizes a payout', function () {
    Http::fake([
        '*/protected/v1/payouts/*/authorize' => Http::response(null, 200),
    ]);

    $result = app(FibPayoutServiceContract::class)->authorize('40a03031-691e-4fc3-a689-1e8447b5d591');

    expect($result)->toBeTrue();
});

it('gets payout details and persists status updates', function () {
    Http::fake([
        '*/protected/v1/payouts/*' => Http::response([
            'payoutId' => '40a03031-691e-4fc3-a689-1e8447b5d591',
            'status' => 'AUTHORIZED',
            'targetAccountIban' => 'IQ23FIQB004073628710001',
            'description' => 'test',
            'amount' => ['amount' => 1000, 'currency' => 'IQD'],
            'authorizedAt' => '2025-03-09T08:45:52.516174Z',
            'failedAt' => null,
        ], 200),
    ]);

    $status = app(FibPayoutServiceContract::class)->details('40a03031-691e-4fc3-a689-1e8447b5d591');

    expect($status->status)->toBe(PayoutStatus::Authorized)
        ->and($status->isAuthorized())->toBeTrue();

    expect(FibPayout::query()->where('payout_id', $status->payoutId)->value('status'))
        ->toBe(PayoutStatus::Authorized);
});

it('sends the exact payout amount for each currency', function (float $amount, string $currency, int|float $sent) {
    Http::fake([
        '*/protected/v1/payouts' => Http::response(['payoutId' => 'payout-1'], 200),
    ]);

    app(FibPayoutServiceContract::class)->create($amount, 'IQ23FIQB004073628710001', currency: $currency);

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/payouts') && $request['amount']['amount'] === $sent);
})->with([
    [1000.0, 'IQD', 1000],
    [10.5, 'USD', 10.5],
]);

it('never retries a payout', function () {
    config()->set('fib.http.retry_times', 3);
    config()->set('fib.http.retry_sleep_ms', 0);

    Http::fake(['*/protected/v1/payouts' => Http::response(null, 500)]);

    expect(fn () => app(FibPayoutServiceContract::class)->create(1000, 'IQ23FIQB004073628710001'))
        ->toThrow(FibPayoutException::class)
        ->and(Http::recorded(fn ($request) => str_ends_with($request->url(), '/payouts')))->toHaveCount(1);
});
