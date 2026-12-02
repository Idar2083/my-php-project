<?php

declare(strict_types=1);

namespace App\Modules\Order\Presentation\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'CreateOrderRequest',
    required: ['delivery_method'],
    properties: [
        new OA\Property(property: 'payment_method', type: 'string', default: 'online', enum: ['online']),
        new OA\Property(property: 'region', type: 'string', maxLength: 255, minLength: 1),
        new OA\Property(property: 'city', type: 'string', maxLength: 255, minLength: 1),
        new OA\Property(property: 'street', type: 'string', maxLength: 255, minLength: 1),
        new OA\Property(property: 'house', type: 'string', maxLength: 255, minLength: 1),
        new OA\Property(property: 'postal_code', type: 'string', maxLength: 255, minLength: 1),
        new OA\Property(property: 'entrance', type: 'string', nullable: true, maxLength: 255),
        new OA\Property(property: 'apartment', type: 'string', nullable: true, maxLength: 255),
        new OA\Property(property: 'delivery_method', type: 'string', minLength: 1, enum: ['delivery', 'pickup', 'courier']),
    ],
    type: 'object',
    oneOf: [
        new OA\Schema(properties: [new OA\Property(property: 'delivery_method', enum: ['pickup'])]),
        new OA\Schema(
            required: ['region', 'city', 'street', 'house', 'postal_code'],
            properties: [new OA\Property(property: 'delivery_method', enum: ['delivery', 'courier'])],
        ),
    ],
)]
#[OA\Schema(
    schema: 'OrderAddress',
    required: ['region', 'city', 'street', 'house', 'postal_code', 'entrance', 'apartment'],
    properties: [
        new OA\Property(property: 'region', type: 'string'),
        new OA\Property(property: 'city', type: 'string'),
        new OA\Property(property: 'street', type: 'string'),
        new OA\Property(property: 'house', type: 'string'),
        new OA\Property(property: 'postal_code', type: 'string'),
        new OA\Property(property: 'entrance', type: 'string', nullable: true),
        new OA\Property(property: 'apartment', type: 'string', nullable: true),
    ],
    type: 'object',
    nullable: true,
)]
#[OA\Schema(
    schema: 'OrderItem',
    required: ['id', 'product_id', 'product_name', 'quantity', 'price', 'product'],
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'product_id', type: 'integer'),
        new OA\Property(property: 'product_name', description: 'Product name at the time the order was placed.', type: 'string', example: 'Pepperoni'),
        new OA\Property(property: 'quantity', type: 'integer'),
        new OA\Property(property: 'price', description: 'Server-side unit price snapshot, decimal serialized as a string with two decimal places.', type: 'string', example: '500.00'),
        new OA\Property(property: 'product', ref: '#/components/schemas/Product'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'CreatedOrder',
    required: ['id', 'status', 'total_price', 'delivery_method', 'payment_method', 'test_order', 'paid_at', 'pickup_address', 'address', 'items', 'created_at'],
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'status', description: 'Current order status. Manual checkout and pending online checkout return created.', type: 'string', enum: ['created', 'paid', 'in_process', 'completed', 'cancelled', 'delivering']),
        new OA\Property(property: 'total_price', description: 'Server-calculated sum of unit price times quantity; decimal serialized as a string with two decimal places.', type: 'string', example: '1000.00'),
        new OA\Property(property: 'delivery_method', type: 'string', enum: ['delivery', 'pickup', 'courier']),
        new OA\Property(property: 'payment_method', type: 'string', enum: ['manual', 'online']),
        new OA\Property(property: 'test_order', description: 'Whether the order was created for test payments.', type: 'boolean'),
        new OA\Property(property: 'paid_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'pickup_address', type: 'string', nullable: true),
        new OA\Property(property: 'address', ref: '#/components/schemas/OrderAddress'),
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(ref: '#/components/schemas/OrderItem')),
        new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'CreateOrderResponse',
    required: ['data', 'payment'],
    properties: [
        new OA\Property(property: 'data', ref: '#/components/schemas/CreatedOrder'),
        new OA\Property(property: 'payment', ref: '#/components/schemas/OnlinePaymentAttempt'),
    ],
    type: 'object',
)]
#[OA\Schema(
    schema: 'OnlinePaymentAttempt',
    required: ['id', 'order_id', 'status', 'test', 'manual_review_required', 'confirmation_url', 'resume_url', 'retry_url', 'error'],
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'order_id', type: 'integer'),
        new OA\Property(property: 'status', type: 'string', enum: ['pending', 'succeeded', 'canceled']),
        new OA\Property(property: 'test', type: 'boolean'),
        new OA\Property(property: 'manual_review_required', description: 'The pending attempt requires reconciliation before submission.', type: 'boolean'),
        new OA\Property(property: 'confirmation_url', type: 'string', format: 'uri', nullable: true),
        new OA\Property(property: 'resume_url', description: 'POST this URL to resume the same pending attempt.', type: 'string', nullable: true),
        new OA\Property(property: 'retry_url', description: 'POST this URL to replace a confirmed canceled attempt.', type: 'string', nullable: true),
        new OA\Property(property: 'error', required: ['code', 'message'], properties: [
            new OA\Property(property: 'code', type: 'string'),
            new OA\Property(property: 'message', type: 'string'),
        ], type: 'object', nullable: true),
    ],
    type: 'object',
)]
#[OA\Schema(schema: 'OrderPaymentResponse', required: ['data'], properties: [new OA\Property(property: 'data', ref: '#/components/schemas/OnlinePaymentAttempt')], type: 'object')]
final class OrderSchemas
{
}
