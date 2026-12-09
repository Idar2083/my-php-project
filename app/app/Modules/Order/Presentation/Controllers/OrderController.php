<?php

declare(strict_types=1);

namespace App\Modules\Order\Presentation\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Domain\Models\User;
use App\Modules\Order\Application\Services\OnlinePaymentService;
use App\Modules\Order\Application\Services\OrderService;
use App\Modules\Order\Domain\Models\DTO\AddressDto;
use App\Modules\Order\Domain\TestPaymentEnvironment;
use App\Modules\Order\Presentation\Requests\IndexOrdersRequest;
use App\Modules\Order\Presentation\Requests\StoreOrderRequest;
use App\Modules\Order\Presentation\Requests\UpdateOrderStatusRequest;
use App\Modules\Order\Presentation\Resources\OrderResource;
use App\Modules\Order\Presentation\Resources\PaymentCreationResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderController extends Controller
{
    public function __construct(
        private OrderService $orderService,
        private OnlinePaymentService $onlinePayments,
    ) {
    }

    public function store(StoreOrderRequest $request): OrderResource
    {
        /** @var User $user */
        $user = $request->user();

        /**
         * @var array{
         *     delivery_method: string,
         *      region?: string|null,
         *      city?: string|null,
         *      street?: string|null,
         *      house?: string|null,
         *      entrance?: string|null,
         *      apartment?: string|null,
         *      postal_code?: string|null
         *  } $validated
         */
        $validated = $request->validated();

        $address = AddressDto::fromArray($validated);

        [$order, $payment] = $this->onlinePayments->checkout(
            $user,
            $address,
            $request->checkoutKey(),
            $request->validated('payment_method'),
            $request->validated('checkout_cart'),
        );
        if ($payment === null) {
            return new OrderResource($order);
        }

        $result = $this->onlinePayments->submit($payment);
        $order->refresh()->loadMissing('items.product');

        return (new OrderResource($order))
            ->additional(['payment' => (new PaymentCreationResource($result))->resolve($request)]);
    }

    public function index(IndexOrdersRequest $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        return OrderResource::collection(
            $this->orderService->getOrders($user, $request->has('page') ? $request->getPage() : null),
        );
    }

    public function show(Request $request, int $orderId): OrderResource
    {
        /** @var User $user */
        $user = $request->user();

        $order = $this->orderService->getOrder($user, $orderId);
        $resource = new OrderResource($order);

        if ($order->requires_online_payment) {
            $payment = $order->payments()->latest('id')->first();
            if ($payment !== null) {
                $resource->additional(['payment' => (new PaymentCreationResource(['payment' => $payment, 'error' => null]))->resolve($request)]);
            }
        }

        return $resource;
    }

    public function checkoutOptions(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'manual_checkout_available' => TestPaymentEnvironment::allowsManualCheckoutFor($user->id),
            'online_payment_available' => $this->onlinePayments->isAvailable($user),
            'pickup_address' => config('orders.pickup_address'),
        ]);
    }

    public function updateStatus(
        UpdateOrderStatusRequest $request,
        int $orderId,
    ): OrderResource {
        return new OrderResource(
            $this->orderService->updateStatus(
                orderId: $orderId,
                status: $request->getStatus(),
            ),
        );
    }
}
