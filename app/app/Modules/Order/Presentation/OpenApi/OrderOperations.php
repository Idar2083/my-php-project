<?php

declare(strict_types=1);

namespace App\Modules\Order\Presentation\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Post(
    path: '/api/orders',
    operationId: 'createOrder',
    description: 'When manual checkout is available to the buyer, an unkeyed legacy request or explicit manual checkout creates an unpaid order. A keyed request without a method retains online intent. Test online checkout requires a UUID and an eligible buyer. Once an online attempt exists, provider failures are returned in payment.error and the same checkout can be replayed without another charge.',
    summary: 'Create an order from the current cart',
    security: [['bearerAuth' => []]],
    requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CreateOrderRequest', example: [
        'delivery_method' => 'delivery', 'region' => 'Moscow Region', 'city' => 'Moscow', 'street' => 'Tverskaya', 'house' => '1', 'postal_code' => '125009', 'entrance' => null, 'apartment' => null,
    ])),
    tags: ['Order'],
    parameters: [
        new OA\Parameter(name: 'Idempotency-Key', description: 'Required for online payment. Optional for explicit manual checkout. Reuse the same UUID and request on retry.', in: 'header', required: false, schema: new OA\Schema(type: 'string', format: 'uuid')),
        new OA\Parameter(name: 'X-Pizza-Checkout-Cart', description: 'Optional snapshot of item IDs, quantities and unit prices in cents, ordered by cart item ID.', in: 'header', schema: new OA\Schema(type: 'string', maxLength: 2_048)),
    ],
    responses: [
        new OA\Response(response: 200, description: 'Replay of an existing checkout.', content: new OA\JsonContent(ref: '#/components/schemas/CreateOrderResponse')),
        new OA\Response(response: 201, description: 'Order created. Only online checkout includes a payment attempt.', content: new OA\JsonContent(ref: '#/components/schemas/CreateOrderResponse', example: ['data' => [
            'id' => 1, 'status' => 'created', 'total_price' => '1000.00', 'delivery_method' => 'delivery',
            'payment_method' => 'online', 'test_order' => true, 'paid_at' => null, 'pickup_address' => null,
            'address' => ['region' => 'Moscow Region', 'city' => 'Moscow', 'street' => 'Tverskaya', 'house' => '1', 'entrance' => null, 'apartment' => null, 'postal_code' => '125009'],
            'items' => [['id' => 1, 'product_id' => 1, 'product_name' => 'Pepperoni', 'quantity' => 2, 'price' => '500.00', 'product' => ['id' => 1, 'name' => 'Pepperoni', 'price' => 500, 'category' => 'pizza', 'description' => 'Test product', 'weight' => '0.550', 'weight_g' => null, 'volume_ml' => null, 'image_url' => null]]],
            'created_at' => '2026-10-09T12:00:00.000000Z',
        ], 'payment' => [
            'id' => 1, 'order_id' => 1, 'status' => 'pending', 'test' => true, 'manual_review_required' => false,
            'confirmation_url' => 'https://yoomoney.ru/confirm', 'resume_url' => '/api/orders/1/payments/1',
            'retry_url' => null, 'error' => null,
        ]])),
        new OA\Response(response: 401, description: 'Missing or invalid JWT.', content: new OA\JsonContent(ref: '#/components/schemas/MessageError', example: ['message' => 'Unauthenticated.'])),
        new OA\Response(response: 409, description: 'The checkout key was already used with different or unverifiable checkout data.'),
        new OA\Response(response: 422, description: 'Request validation fails (including an unsupported delivery method), the cart is missing or empty, or cart quantity limits are exceeded. Business errors use the cart field.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError', examples: [
            new OA\Examples(example: 'invalidDeliveryMethod', summary: 'Unsupported delivery method', value: ['message' => 'The selected delivery method is invalid.', 'errors' => ['delivery_method' => ['The selected delivery method is invalid.']]]),
            new OA\Examples(example: 'emptyCart', summary: 'Missing or empty cart', value: ['message' => 'The cart must contain at least one product.', 'errors' => ['cart' => ['The cart must contain at least one product.']]]),
            new OA\Examples(example: 'quantityLimit', summary: 'Total quantity exceeds 30', value: ['message' => 'An order cannot contain more than 30 items.', 'errors' => ['cart' => ['An order cannot contain more than 30 items.']]]),
        ])),
        new OA\Response(response: 503, description: 'Online checkout is unavailable. The cart is preserved.'),
    ],
)]
#[OA\Post(
    path: '/api/orders/{orderId}/payments/{paymentId}',
    operationId: 'resumeOrderPayment',
    summary: 'Resume the same online payment attempt',
    security: [['bearerAuth' => []]],
    tags: ['Order'],
    parameters: [
        new OA\Parameter(name: 'orderId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        new OA\Parameter(name: 'paymentId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
    ],
    responses: [
        new OA\Response(response: 200, description: 'Current attempt including any submission error.', content: new OA\JsonContent(ref: '#/components/schemas/OrderPaymentResponse')),
        new OA\Response(response: 401, description: 'Authentication required.'),
        new OA\Response(response: 404, description: 'The order or payment is unavailable to the caller.'),
        new OA\Response(response: 503, description: 'Test online checkout is unavailable to the caller.'),
    ],
)]
#[OA\Post(
    path: '/api/orders/{orderId}/payments/{paymentId}/retry',
    operationId: 'retryCanceledOrderPayment',
    summary: 'Create or return the replacement of a confirmed canceled attempt',
    security: [['bearerAuth' => []]],
    tags: ['Order'],
    parameters: [
        new OA\Parameter(name: 'orderId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
        new OA\Parameter(name: 'paymentId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
    ],
    responses: [
        new OA\Response(response: 200, description: 'Replacement attempt including any submission error.', content: new OA\JsonContent(ref: '#/components/schemas/OrderPaymentResponse')),
        new OA\Response(response: 401, description: 'Authentication required.'),
        new OA\Response(response: 404, description: 'The order or payment is unavailable to the caller.'),
        new OA\Response(response: 409, description: 'A replacement is unavailable for this attempt.'),
        new OA\Response(response: 503, description: 'Test online checkout is unavailable to the caller.'),
    ],
)]
#[OA\Get(
    path: '/api/orders/checkout-options',
    operationId: 'getCheckoutOptions',
    security: [['bearerAuth' => []]],
    tags: ['Order'],
    responses: [
        new OA\Response(response: 200, description: 'Checkout methods currently available to the authenticated buyer.', content: new OA\JsonContent(
            required: ['manual_checkout_available', 'online_payment_available', 'pickup_address'],
            properties: [
                new OA\Property(property: 'manual_checkout_available', type: 'boolean'),
                new OA\Property(property: 'online_payment_available', type: 'boolean'),
                new OA\Property(property: 'pickup_address', type: 'string', nullable: true),
            ],
        )),
        new OA\Response(response: 401, description: 'Authentication required.'),
    ],
)]
#[OA\Post(
    path: '/api/webhooks/yookassa',
    operationId: 'receiveYooKassaNotification',
    description: 'Verifies the current object via an authenticated GET to the provider before applying its state.',
    requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['type', 'event', 'object'], properties: [
        new OA\Property(property: 'type', type: 'string', enum: ['notification']),
        new OA\Property(property: 'event', type: 'string'),
        new OA\Property(property: 'object', required: ['id'], properties: [new OA\Property(property: 'id', type: 'string')], type: 'object'),
    ])),
    tags: ['Order'],
    responses: [
        new OA\Response(response: 200, description: 'Processed or acknowledged without a matching state change.'),
        new OA\Response(response: 400, description: 'Invalid envelope.'),
        new OA\Response(response: 429, description: 'Rate limit reached.'),
        new OA\Response(response: 503, description: 'Verification temporarily unavailable.'),
    ],
)]
final class OrderOperations
{
}
