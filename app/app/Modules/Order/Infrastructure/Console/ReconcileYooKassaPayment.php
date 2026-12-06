<?php

declare(strict_types=1);

namespace App\Modules\Order\Infrastructure\Console;

use App\Modules\Order\Application\Services\YooKassaPaymentSync;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use App\Shared\Application\Exceptions\TranslatableException;
use Illuminate\Console\Command;

final class ReconcileYooKassaPayment extends Command
{
    protected $signature = 'payments:reconcile {payment : Local payments.id} {--confirmed-absent= : Reference of provider confirmation that this attempt never created a payment}';

    protected $description = 'Verify an existing test YooKassa payment using read-only provider requests';

    public function handle(YooKassaPaymentSync $sync): int
    {
        $id = filter_var($this->argument('payment'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->error('invalid_payment_id');

            return self::INVALID;
        }

        if (!TestPaymentEnvironment::allowsTestPayments() || config('yookassa.mode') !== 'test') {
            $this->error('manual_review_required: test_environment_required');

            return self::FAILURE;
        }

        $payment = Payment::query()
            ->whereRelation('order', 'requires_online_payment', true)
            ->where('test', true)
            ->find($id);
        if ($payment === null) {
            $this->error('local_payment_not_found');

            return self::FAILURE;
        }

        $confirmation = $this->option('confirmed-absent');
        if ($confirmation !== null && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,79}$/D', $confirmation) !== 1) {
            $this->error('invalid_confirmation_reference');

            return self::INVALID;
        }

        try {
            $result = $sync->reconcile($payment, $confirmation);
        } catch (TranslatableException $exception) {
            $this->error('provider_error: ' . $exception->translationKey());

            return self::FAILURE;
        } catch (\PDOException) {
            $this->error('database_error');

            return self::FAILURE;
        }

        $this->line(sprintf('payment=%d order=%d', $payment->id, $payment->order_id));

        return match ($result) {
            'succeeded', 'canceled', 'pending', 'closed_absent' => $this->report($result, self::SUCCESS),
            'provider_not_found' => $this->report('provider_payment_not_found', self::FAILURE),
            default => $this->report('manual_review_required: ' . $result, self::FAILURE),
        };
    }

    private function report(string $message, int $exitCode): int
    {
        $this->line($message);

        return $exitCode;
    }
}
