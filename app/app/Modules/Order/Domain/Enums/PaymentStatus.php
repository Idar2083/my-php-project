<?php

declare(strict_types=1);

namespace App\Modules\Order\Domain\Enums;

enum PaymentStatus: string
{
    case PENDING = 'pending';
    case SUCCEEDED = 'succeeded';
    case CANCELED = 'canceled';
}
