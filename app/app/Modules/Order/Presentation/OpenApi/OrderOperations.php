<?php

declare(strict_types=1);

namespace App\Modules\Order\Presentation\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Post(
    path: '/api/orders',
    operationId: 'createOrder',
    description: 'Creates an order from the authenticated user cart and saves the server-calculated snapshot before clearing cart items. Choose manual or online using payment_method. Online checkout requires a UUID in Idempotency-Key, which also enables safe replay for manual checkout. Repeat the same key to recover the same order and its current payment attempt, even after the cart is cleared. The optional payment object carries the redirect or a recovery URL if the provider result is uncertain.',
    summary: 'Create an order from the current cart',
    security: [['bearerAuth' => []]],
    requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CreateOrderRequest', example: [
        'delivery_method' => 'delivery', 'region' => 'Moscow Region', 'city' => 'Moscow', 'street' => 'Tverskaya', 'house' => '1', 'postal_code' => '125009', 'entrance' => null, 'apartment' => null,
    ])),
    tags: ['Order'],
    parameters: [
        new OA\Parameter(name: 'Idempotency-Key', description: 'Required for online checkout. Use a new UUID for each intended order and reuse it after an uncertain checkout response.', in: 'header', schema: new OA\Schema(type: 'string', format: 'uuid')),
    ],
    responses: [
        new OA\Response(response: 200, description: 'Replay of an existing checkout.', content: new OA\JsonContent(ref: '#/components/schemas/CreateOrderResponse')),
        new OA\Response(response: 201, description: 'Order created and cart items cleared.', content: new OA\JsonContent(ref: '#/components/schemas/CreateOrderResponse', example: ['data' => [
            'id' => 1, 'status' => 'created', 'total_price' => '1000.00', 'delivery_method' => 'delivery',
            'address' => ['region' => 'Moscow Region', 'city' => 'Moscow', 'street' => 'Tverskaya', 'house' => '1', 'entrance' => null, 'apartment' => null, 'postal_code' => '125009'],
            'items' => [['id' => 1, 'product_id' => 1, 'product_name' => 'Pepperoni', 'quantity' => 2, 'price' => '500.00', 'product' => ['id' => 1, 'name' => 'Pepperoni', 'price' => 500, 'category' => 'pizza', 'description' => 'Test product', 'weight' => '0.550', 'weight_g' => null, 'volume_ml' => null, 'image_url' => null]]],
            'created_at' => '2026-10-09T12:00:00.000000Z',
        ]])),
        new OA\Response(response: 401, description: 'Missing or invalid JWT.', content: new OA\JsonContent(ref: '#/components/schemas/MessageError', example: ['message' => 'Unauthenticated.'])),
        new OA\Response(response: 409, description: 'The order does not allow a payment attempt.'),
        new OA\Response(response: 422, description: 'Request validation fails (including an unsupported delivery method), the cart is missing or empty, or summed quantity exceeds 30. Business errors use the cart field.', content: new OA\JsonContent(ref: '#/components/schemas/ValidationError', examples: [
            new OA\Examples(example: 'invalidDeliveryMethod', summary: 'Unsupported delivery method', value: ['message' => 'The selected delivery method is invalid.', 'errors' => ['delivery_method' => ['The selected delivery method is invalid.']]]),
            new OA\Examples(example: 'emptyCart', summary: 'Missing or empty cart', value: ['message' => 'The cart must contain at least one product.', 'errors' => ['cart' => ['The cart must contain at least one product.']]]),
            new OA\Examples(example: 'quantityLimit', summary: 'Total quantity exceeds 30', value: ['message' => 'An order cannot contain more than 30 items.', 'errors' => ['cart' => ['An order cannot contain more than 30 items.']]]),
        ])),
        new OA\Response(response: 503, description: 'Test online checkout configuration is invalid. The cart is preserved.'),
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
        new OA\Response(response: 503, description: 'Test online checkout configuration is invalid.'),
    ],
)]
final class OrderOperations
{
}
