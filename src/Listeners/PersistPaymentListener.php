<?php

declare(strict_types=1);

namespace LeviLabs\LaravelFib\Listeners;

use LeviLabs\LaravelFib\Enums\Payments\RefundStatus;
use LeviLabs\LaravelFib\Events\Payments\PaymentCreated;
use LeviLabs\LaravelFib\Events\Payments\PaymentRefundRequested;
use LeviLabs\LaravelFib\Events\Payments\PaymentStatusUpdated;
use LeviLabs\LaravelFib\Models\FibPayment;
use LeviLabs\LaravelFib\Models\FibRefund;

final class PersistPaymentListener
{
    public function onCreated(PaymentCreated $event): void
    {
        FibPayment::query()->updateOrCreate(
            ['payment_id' => $event->payment->paymentId],
            [
                'account' => $event->account,
                'readable_code' => $event->payment->readableCode,
                'amount' => $event->amount,
                'currency' => $event->currency,
                'valid_until' => $event->payment->validUntil,
            ],
        );
    }

    public function onStatusUpdated(PaymentStatusUpdated $event): void
    {
        $status = $event->status;

        // FIB's status endpoint doesn't always return validUntil (unlike
        // the create endpoint) — don't let a missing value here erase a
        // valid_until we already persisted from PaymentCreated.
        FibPayment::query()->updateOrCreate(
            ['payment_id' => $status->paymentId],
            array_filter([
                'account' => $event->account,
                'amount' => $status->amount,
                'currency' => $status->currency,
                'status' => $status->status,
                'declining_reason' => $status->decliningReason,
                'valid_until' => $status->validUntil,
                'paid_at' => $status->paidAt,
                'declined_at' => $status->declinedAt,
            ], fn ($value) => $value !== null),
        );
    }

    public function onRefundRequested(PaymentRefundRequested $event): void
    {
        $refund = $event->refund;

        $payment = FibPayment::query()->where('payment_id', $refund->paymentId)->first();

        if ($payment === null) {
            return;
        }

        $stored = FibRefund::query()->firstOrNew(['payment_id' => $payment->id]);

        // A declined second attempt must not hide a refund FIB already accepted.
        if ($stored->exists && $stored->status === RefundStatus::Success && ! $refund->isSuccessful()) {
            return;
        }

        $stored->fill([
            'fib_trace_id' => $refund->traceId,
            'status' => $refund->status,
            'error_codes' => $refund->errorCodes,
        ])->save();
    }
}
