<?php

declare(strict_types=1);

namespace LeviLabs\LaravelFib\Services\Payments;

use Carbon\CarbonInterval;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use LeviLabs\LaravelFib\Contracts\FibAuthServiceContract;
use LeviLabs\LaravelFib\Contracts\Payments\FibPaymentServiceContract;
use LeviLabs\LaravelFib\Data\Payments\PaymentData;
use LeviLabs\LaravelFib\Data\Payments\PaymentStatusData;
use LeviLabs\LaravelFib\Data\Payments\RefundData;
use LeviLabs\LaravelFib\Enums\Payments\PaymentCategory;
use LeviLabs\LaravelFib\Events\Payments\PaymentCreated;
use LeviLabs\LaravelFib\Events\Payments\PaymentRefundRequested;
use LeviLabs\LaravelFib\Events\Payments\PaymentStatusUpdated;
use LeviLabs\LaravelFib\Exceptions\FibAccountException;
use LeviLabs\LaravelFib\Exceptions\FibPaymentException;

final class FibPaymentService implements FibPaymentServiceContract
{
    public function __construct(
        private readonly FibAuthServiceContract $auth,
    ) {}

    public function create(
        float $amount,
        ?string $description = null,
        ?string $callbackUrl = null,
        ?string $redirectUri = null,
        ?string $expiresIn = null,
        ?PaymentCategory $category = null,
        ?string $account = null,
    ): PaymentData {
        if ($amount <= 0) {
            throw FibPaymentException::invalidAmount($amount);
        }

        $account ??= (string) config('fib.default');
        $currency = (string) config('fib.currency', 'IQD');
        $refundableFor = $this->validatedRefundableFor((string) config('fib.refundable_for'));

        $payload = array_filter([
            'monetaryValue' => [
                'amount' => $this->formatAmount($amount, $currency),
                'currency' => $currency,
            ],
            'statusCallbackUrl' => $callbackUrl ?? config('fib.callback_url'),
            'description' => $description !== null ? mb_substr($description, 0, 50) : null,
            'redirectUri' => $redirectUri,
            'expiresIn' => $expiresIn,
            'category' => $category?->value,
            'refundableFor' => $refundableFor,
        ], fn ($value) => $value !== null);

        $response = $this->client($account)->post('/protected/v1/payments', $payload);

        if ($response->failed()) {
            throw FibPaymentException::requestFailed('create payment', $response->status(), $response->body());
        }

        $payment = PaymentData::fromArray($response->json());

        PaymentCreated::dispatch($payment, $account, $amount, $currency);

        return $payment;
    }

    /**
     * Fetches the authoritative payment status directly from FIB.
     *
     * Always use this to confirm a payment's outcome — never trust the
     * `status` field from a webhook callback payload on its own, since it
     * is not signed and could be spoofed by a third party who guesses or
     * intercepts your callback URL.
     */
    public function status(string $paymentId, ?string $account = null): PaymentStatusData
    {
        $account ??= (string) config('fib.default');

        $response = $this->client($account, idempotent: true)->get('/protected/v1/payments/'.rawurlencode($paymentId).'/status');

        if ($response->failed()) {
            throw FibPaymentException::requestFailed('check payment status', $response->status(), $response->body());
        }

        $status = PaymentStatusData::fromArray($response->json());

        PaymentStatusUpdated::dispatch($status, $account);

        return $status;
    }

    public function cancel(string $paymentId, ?string $account = null): bool
    {
        $account ??= (string) config('fib.default');

        $response = $this->client($account)->post('/protected/v1/payments/'.rawurlencode($paymentId).'/cancel');

        if ($response->failed()) {
            throw FibPaymentException::requestFailed('cancel payment', $response->status(), $response->body());
        }

        return true;
    }

    public function refund(string $paymentId, ?string $account = null): RefundData
    {
        $account ??= (string) config('fib.default');

        $response = $this->client($account)->post('/protected/v1/payments/'.rawurlencode($paymentId).'/refund');

        $refund = match (true) {
            $response->status() === 202 => RefundData::accepted($paymentId),
            // Auth, timeout and rate-limit errors say nothing about the refund itself.
            $response->clientError() && ! in_array($response->status(), [401, 408, 429], true) => RefundData::declined($paymentId, $response->json() ?? []),
            default => throw FibPaymentException::requestFailed('refund payment', $response->status(), $response->body()),
        };

        PaymentRefundRequested::dispatch($refund, $account);

        return $refund;
    }

    public function pollForStatus(
        string $paymentId,
        ?int $initialWaitSeconds = null,
        ?int $pollIntervalSeconds = null,
        ?int $maxAttempts = null,
        ?string $account = null,
    ): PaymentStatusData {
        $initialWait = $initialWaitSeconds ?? (int) config('fib.status_polling.initial_wait_seconds', 15);
        $interval = $pollIntervalSeconds ?? (int) config('fib.status_polling.interval_seconds', 5);
        $max = $maxAttempts ?? (int) config('fib.status_polling.max_attempts', 120);

        if ($initialWait > 0) {
            sleep($initialWait);
        }

        $attempts = 0;
        $status = $this->status($paymentId, $account);

        while ($status->shouldContinuePolling() && $attempts < $max) {
            if ($interval > 0) {
                sleep($interval);
            }

            $status = $this->status($paymentId, $account);
            $attempts++;
        }

        return $status;
    }

    /**
     * FIB only accepts a refundableFor duration between 12 hours and 7 days.
     */
    private function validatedRefundableFor(?string $refundableFor): ?string
    {
        if ($refundableFor === null) {
            return null;
        }

        $seconds = (new CarbonInterval($refundableFor))->totalSeconds;

        if ($seconds < 12 * 3600 || $seconds > 7 * 86400) {
            throw FibPaymentException::invalidRefundableWindow($refundableFor);
        }

        return $refundableFor;
    }

    /**
     * FIB documents amounts without commas or decimal separators (whole IQD).
     */
    private function formatAmount(float $amount, string $currency): string
    {
        if (strtoupper($currency) === 'IQD') {
            return (string) (int) round($amount);
        }

        return number_format($amount, 2, '.', '');
    }

    /**
     * Retries are limited to idempotent GETs so a timeout cannot move money
     * twice.
     */
    private function client(string $account, bool $idempotent = false): PendingRequest
    {
        $baseUrl = config("fib.accounts.{$account}.base_url");

        if (! $baseUrl) {
            throw FibAccountException::unknownAccount($account);
        }

        $request = Http::baseUrl((string) $baseUrl)
            ->withToken($this->auth->token($account))
            ->timeout((int) config('fib.http.timeout', 15))
            ->acceptJson()
            ->asJson();

        if ($idempotent) {
            $request = $request->retry(
                (int) config('fib.http.retry_times', 1),
                (int) config('fib.http.retry_sleep_ms', 200),
                throw: false,
            );
        }

        return $request;
    }
}
