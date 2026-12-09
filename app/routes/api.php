<?php

declare(strict_types=1);

use App\Http\Middleware\ValidateRouteIdentifiers;
use App\Modules\Auth\Presentation\Controllers\AdminUserController;
use App\Modules\Auth\Presentation\Controllers\AuthController;
use App\Modules\Cart\Presentation\Controllers\CartController;
use App\Modules\Catalog\Presentation\Controllers\ProductController;
use App\Modules\Catalog\Presentation\Controllers\ProductImageController;
use App\Modules\Order\Presentation\Controllers\AdminOrderController;
use App\Modules\Order\Presentation\Controllers\OrderController;
use App\Modules\Order\Presentation\Controllers\OrderPaymentController;
use App\Modules\Order\Presentation\Controllers\YooKassaWebhookController;
use App\Modules\Report\Presentation\Controllers\ReportController;
use Illuminate\Support\Facades\Route;

# Public routes
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{product}/image/{version}', ProductImageController::class)
    ->where('product', ValidateRouteIdentifiers::POSITIVE_ID)
    ->where('version', '[a-f0-9]{16}')
    ->name('products.image');
Route::get('/products/{id}', [ProductController::class, 'show'])->where('id', ValidateRouteIdentifiers::POSITIVE_ID);

Route::get('/csrf-cookie', [AuthController::class, 'csrfCookie']);
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::post('/webhooks/yookassa', YooKassaWebhookController::class)
    ->middleware('throttle:yookassa-webhook');

# Admin routes
Route::middleware(['auth.api', 'admin'])->group(function (): void {
    Route::get('/admin/orders', [AdminOrderController::class, 'index']);
    Route::get('/admin/orders/{orderId}', [AdminOrderController::class, 'show'])->where('orderId', ValidateRouteIdentifiers::POSITIVE_ID);

    Route::get('/admin/users', [AdminUserController::class, 'index']);
    Route::patch('/admin/users/{userId}/role', [AdminUserController::class, 'updateRole'])
        ->where('userId', ValidateRouteIdentifiers::POSITIVE_ID);

    Route::post('/products', [ProductController::class, 'store']);
    Route::put('/products/{id}', [ProductController::class, 'update'])->where('id', ValidateRouteIdentifiers::POSITIVE_ID);
    Route::delete('/products/{id}', [ProductController::class, 'destroy'])->where('id', ValidateRouteIdentifiers::POSITIVE_ID);

    Route::prefix('reports')->group(static function (): void {
        Route::post('/', [ReportController::class, 'store']);
        Route::get('/{report}', [ReportController::class, 'show'])->where('report', ValidateRouteIdentifiers::POSITIVE_ID);
        Route::get('/{report}/download', [ReportController::class, 'download'])->where('report', ValidateRouteIdentifiers::POSITIVE_ID);
    });

    Route::put('/orders/{orderId}/status', [OrderController::class, 'updateStatus'])->where('orderId', ValidateRouteIdentifiers::POSITIVE_ID);
});

# Authenticated routes
Route::middleware(['auth.api'])->group(function (): void {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::prefix('cart')->group(static function (): void {
        Route::get('/', [CartController::class, 'show']);
        Route::post('/import', [CartController::class, 'import']);
        Route::post('/items', [CartController::class, 'store']);
        Route::put('/items/{itemId}', [CartController::class, 'update'])->where('itemId', ValidateRouteIdentifiers::POSITIVE_ID);
        Route::delete('/items/{itemId}', [CartController::class, 'destroy'])->where('itemId', ValidateRouteIdentifiers::POSITIVE_ID);
        Route::delete('/', [CartController::class, 'clear']);
    });

    Route::prefix('orders')->group(static function (): void {
        Route::get('/', [OrderController::class, 'index']);
        Route::get('/checkout-options', [OrderController::class, 'checkoutOptions']);
        Route::get('/{orderId}', [OrderController::class, 'show'])->where('orderId', ValidateRouteIdentifiers::POSITIVE_ID);
        Route::post('/', [OrderController::class, 'store']);
        Route::post('/{orderId}/payments/{paymentId}', [OrderPaymentController::class, 'resume'])
            ->where(['orderId' => ValidateRouteIdentifiers::POSITIVE_ID, 'paymentId' => ValidateRouteIdentifiers::POSITIVE_ID])
            ->name('orders.payments.resume');
        Route::post('/{orderId}/payments/{paymentId}/retry', [OrderPaymentController::class, 'retry'])
            ->where(['orderId' => ValidateRouteIdentifiers::POSITIVE_ID, 'paymentId' => ValidateRouteIdentifiers::POSITIVE_ID])
            ->name('orders.payments.retry');
    });
});
