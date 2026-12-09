<?php

declare(strict_types=1);

namespace App\Modules\Order\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Domain\Models\User;
use App\Modules\Order\Application\Services\OnlinePaymentService;
use App\Modules\Order\Presentation\Resources\PaymentCreationResource;
use Illuminate\Http\Request;

final class OrderPaymentController extends Controller
{
    public function __construct(private OnlinePaymentService $payments)
    {
    }

    public function resume(Request $request, int $orderId, int $paymentId): PaymentCreationResource
    {
        return $this->submit($request, $orderId, $paymentId, false);
    }

    public function retry(Request $request, int $orderId, int $paymentId): PaymentCreationResource
    {
        return $this->submit($request, $orderId, $paymentId, true);
    }

    private function submit(Request $request, int $orderId, int $paymentId, bool $replaceCanceled): PaymentCreationResource
    {
        /** @var User $user */
        $user = $request->user();
        $payment = $this->payments->attemptForOrder($user, $orderId, $paymentId, $replaceCanceled);

        return new PaymentCreationResource($this->payments->submit($payment));
    }
}
