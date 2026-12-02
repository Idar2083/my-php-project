<?php

declare(strict_types=1);

namespace App\Modules\Order\Application\Services;

use App\Modules\Order\Infrastructure\Payments\YooKassaClient;

final class YooKassaWebhookService
{
    public function __construct(private YooKassaClient $provider, private YooKassaPaymentState $payments)
    {
    }

    public function handle(string $providerId, string $event): void
    {
        $snapshot = $this->provider->getPayment($providerId);

        if ($snapshot !== null) {
            $this->payments->apply($snapshot, event: $event);
        }
    }
}
