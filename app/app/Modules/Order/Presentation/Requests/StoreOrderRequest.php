<?php

declare(strict_types=1);

namespace App\Modules\Order\Presentation\Requests;

use App\Http\Requests\ApiRequest;
use App\Modules\Auth\Domain\Models\User;
use App\Modules\Order\Domain\TestPaymentEnvironment;

class StoreOrderRequest extends ApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var User $user */
        $user = $this->user();
        $manualAvailable = TestPaymentEnvironment::allowsManualCheckoutFor($user->id);
        // A keyed manual replay can still match its saved order after the buyer is admitted.
        $manualRequestAllowed = $manualAvailable || TestPaymentEnvironment::usesDemoCheckout();

        return [
            'checkout_key' => [$manualAvailable && $this->input('payment_method') !== 'online' ? 'nullable' : 'required', 'uuid'],
            'checkout_cart' => ['nullable', 'string', 'max:2048'],
            'payment_method' => ['sometimes', 'required', $manualRequestAllowed ? 'in:manual,online' : 'in:online'],
            'region' => ['exclude_if:delivery_method,pickup', 'required', 'string', 'max:255'],
            'city' => ['exclude_if:delivery_method,pickup', 'required', 'string', 'max:255'],
            'street' => ['exclude_if:delivery_method,pickup', 'required', 'string', 'max:255'],
            'house' => ['exclude_if:delivery_method,pickup', 'required', 'string', 'max:255'],
            'apartment' => ['exclude_if:delivery_method,pickup', 'nullable', 'string', 'max:255'],
            'entrance' => ['exclude_if:delivery_method,pickup', 'nullable', 'string', 'max:255'],
            'postal_code' => ['exclude_if:delivery_method,pickup', 'required', 'string', 'max:255'],
            'delivery_method' => ['required', 'string', 'in:delivery,pickup,courier'],
        ];
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return [
            'checkout_key' => $this->header('Idempotency-Key'),
            'checkout_cart' => $this->header('X-Pizza-Checkout-Cart'),
        ] + parent::validationData();
    }

    public function checkoutKey(): ?string
    {
        /** @var ?string $key */
        $key = $this->validated('checkout_key');

        return $key === null ? null : strtolower($key);
    }
}
