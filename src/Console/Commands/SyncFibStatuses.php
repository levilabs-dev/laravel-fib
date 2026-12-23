<?php

declare(strict_types=1);

namespace LeviLabs\LaravelFib\Console\Commands;

use Illuminate\Console\Command;
use LeviLabs\LaravelFib\Contracts\Payments\FibPaymentServiceContract;
use LeviLabs\LaravelFib\Contracts\Payouts\FibPayoutServiceContract;
use LeviLabs\LaravelFib\Enums\Payments\PaymentStatus;
use LeviLabs\LaravelFib\Enums\Payments\RefundStatus;
use LeviLabs\LaravelFib\Enums\Payouts\PayoutStatus;
use LeviLabs\LaravelFib\Models\FibPayment;
use LeviLabs\LaravelFib\Models\FibPayout;
use Throwable;

/**
 * Re-checks payments/payouts still in a pending state directly against FIB.
 *
 * A safety net for missed or delayed webhook callbacks — payouts have no
 * webhook at all, so this is the only way to learn a payout's final status
 * without the caller polling manually. Schedule it, e.g. in
 * bootstrap/app.php: ->withSchedule(fn ($schedule) =>
 * $schedule->command('fib:sync-statuses')->everyFiveMinutes())
 */
class SyncFibStatuses extends Command
{
    protected $signature = 'fib:sync-statuses {--limit=100}';

    protected $description = 'Re-check pending FIB payment and payout statuses directly from the FIB API';

    public function handle(FibPaymentServiceContract $payments, FibPayoutServiceContract $payouts): int
    {
        $limit = (int) $this->option('limit');

        $checkedPayments = $this->syncPayments($payments, $limit);
        $checkedPayouts = $this->syncPayouts($payouts, $limit);

        $this->info("Checked {$checkedPayments} pending payment(s) and {$checkedPayouts} pending payout(s).");

        return self::SUCCESS;
    }

    private function syncPayments(FibPaymentServiceContract $payments, int $limit): int
    {
        $pending = FibPayment::query()
            ->where(fn ($query) => $query
                // One day of grace: a payment made just before it expired can
                // still have a missed callback.
                ->where(fn ($unpaid) => $unpaid
                    ->where('status', PaymentStatus::Unpaid)
                    ->where(fn ($window) => $window->whereNull('valid_until')->orWhere('valid_until', '>=', now()->subDay())))
                ->orWhere('status', PaymentStatus::RefundRequested)
                ->orWhere(fn ($paid) => $paid
                    ->where('status', PaymentStatus::Paid)
                    ->whereHas('refund', fn ($refund) => $refund->where('status', RefundStatus::Success))))
            ->oldest('updated_at')
            ->limit($limit)
            ->get();

        foreach ($pending as $payment) {
            $payment->touch();

            try {
                $payments->status($payment->payment_id, $payment->account);
            } catch (Throwable $e) {
                $this->warn("Failed to sync payment {$payment->payment_id}: {$e->getMessage()}");
            }
        }

        return $pending->count();
    }

    private function syncPayouts(FibPayoutServiceContract $payouts, int $limit): int
    {
        $pending = FibPayout::query()
            ->where('status', PayoutStatus::Created)
            ->oldest('updated_at')
            ->limit($limit)
            ->get();

        foreach ($pending as $payout) {
            $payout->touch();

            try {
                $payouts->details($payout->payout_id, $payout->account);
            } catch (Throwable $e) {
                $this->warn("Failed to sync payout {$payout->payout_id}: {$e->getMessage()}");
            }
        }

        return $pending->count();
    }
}
