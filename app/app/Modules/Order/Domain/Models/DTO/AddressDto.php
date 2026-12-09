<?php

declare(strict_types=1);

namespace App\Modules\Order\Domain\Models\DTO;

final readonly class AddressDto
{
    public function __construct(
        public string $deliveryMethod,
        public ?string $region,
        public ?string $city,
        public ?string $street,
        public ?string $house,
        public ?string $entrance,
        public ?string $apartment,
        public ?string $postalCode,
    ) {
    }

    /**
     * @param array{
     *     delivery_method: string,
     *     region?: string|null,
     *     city?: string|null,
     *     street?: string|null,
     *     house?: string|null,
     *     entrance?: string|null,
     *     apartment?: string|null,
     *     postal_code?: string|null
     * } $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            deliveryMethod: $data['delivery_method'],
            region: $data['region'] ?? null,
            city: $data['city'] ?? null,
            street: $data['street'] ?? null,
            house: $data['house'] ?? null,
            entrance: $data['entrance'] ?? null,
            apartment: $data['apartment'] ?? null,
            postalCode: $data['postal_code'] ?? null,
        );
    }
}
