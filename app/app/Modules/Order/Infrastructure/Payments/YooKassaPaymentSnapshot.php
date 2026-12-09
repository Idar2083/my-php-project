<?php

declare(strict_types=1);

namespace App\Modules\Order\Infrastructure\Payments;

use App\Modules\Order\Domain\Enums\PaymentStatus;

final readonly class YooKassaPaymentSnapshot
{
    /** A null status denotes the provider's waiting_for_capture state. */
    public function __construct(
        public string $id,
        public ?PaymentStatus $status,
        public string $amount,
        public string $currency,
        public bool $test,
        public ?string $confirmationUrl,
        public ?string $orderId,
        public ?string $paymentId,
        public ?string $attemptId,
        public string $merchantFingerprint,
    ) {
    }
}
