<?php

declare(strict_types=1);

namespace App\Modules\Order\Presentation\Resources;

use App\Modules\Auth\Domain\Models\User;
use App\Modules\Order\Domain\Enums\PaymentStatus;
use App\Modules\Order\Domain\Models\Payment;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PaymentCreationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var array{payment: Payment, error: ?string} $result */
        $result = $this->resource;
        $payment = $result['payment'];
        $parameters = ['orderId' => $payment->order_id, 'paymentId' => $payment->id];
        $error = $result['error'];
        $user = $request->user();
        $actionsAllowed = $user instanceof User && config('yookassa.mode') === 'test'
            && TestPaymentEnvironment::allowsReconciliation();

        $needsReview = $payment->needsReviewBeforeSubmission();
        $canResume = $actionsAllowed && $payment->status === PaymentStatus::PENDING && !$needsReview;

        return [
            'id' => $payment->id,
            'order_id' => $payment->order_id,
            'status' => $payment->status->value,
            'test' => $payment->test,
            'manual_review_required' => $needsReview,
            'confirmation_url' => $canResume ? $payment->confirmation_url : null,
            'resume_url' => $canResume
                ? route('orders.payments.resume', $parameters, false)
                : null,
            'retry_url' => $actionsAllowed && $payment->status === PaymentStatus::CANCELED && $payment->absence_confirmation === null
                ? route('orders.payments.retry', $parameters, false)
                : null,
            'error' => $error === null ? null : ['code' => $error, 'message' => __($error)],
        ];
    }
}
