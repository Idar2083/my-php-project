<?php

declare(strict_types=1);

namespace App\Modules\Order\Presentation\Requests;

use App\Http\Requests\ApiRequest;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use Illuminate\Validation\Rule;

class StoreOrderRequest extends ApiRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $method = $this->input('payment_method');
        $online = $method === 'online' || ($method === null && TestPaymentEnvironment::allowsTestPayments() && config('yookassa.mode') !== 'disabled');

        return [
            'checkout_key' => [Rule::requiredIf($online), 'nullable', 'uuid'],
            'checkout_cart' => ['nullable', 'string', 'max:2048'],
            'payment_method' => ['sometimes', 'required', 'in:manual,online'],
            'region' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:255'],
            'street' => ['required', 'string', 'max:255'],
            'house' => ['required', 'string', 'max:255'],
            'apartment' => ['nullable', 'string', 'max:255'],
            'entrance' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['required', 'string', 'max:255'],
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
        $key = $this->validated('checkout_key');

        return is_string($key) ? strtolower($key) : null;
    }
}
