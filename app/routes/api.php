<?php

declare(strict_types=1);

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

foreach (['id', 'itemId', 'orderId', 'report'] as $parameter) {
    Route::pattern($parameter, '[1-9]\d*');
}

# Public routes
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{product}/image/{version}', ProductImageController::class)
    ->whereNumber('product')
    ->where('version', '[a-f0-9]{16}')
    ->name('products.image');
Route::get('/products/{id}', [ProductController::class, 'show']);

Route::get('/csrf-cookie', [AuthController::class, 'csrfCookie']);
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::post('/webhooks/yookassa', YooKassaWebhookController::class)
    ->middleware('throttle:yookassa-webhook');

# Admin routes
Route::middleware(['auth.api', 'admin'])->group(function (): void {
    Route::get('/admin/orders', [AdminOrderController::class, 'index']);
    Route::get('/admin/orders/{orderId}', [AdminOrderController::class, 'show']);

    Route::get('/admin/users', [AdminUserController::class, 'index']);
    Route::patch('/admin/users/{userId}/role', [AdminUserController::class, 'updateRole'])
        ->whereNumber('userId');

    Route::post('/products', [ProductController::class, 'store']);
    Route::put('/products/{id}', [ProductController::class, 'update']);
    Route::delete('/products/{id}', [ProductController::class, 'destroy']);

    Route::prefix('reports')->group(static function (): void {
        Route::post('/', [ReportController::class, 'store']);
        Route::get('/{report}', [ReportController::class, 'show']);
        Route::get('/{report}/download', [ReportController::class, 'download']);
    });

    Route::put('/orders/{orderId}/status', [OrderController::class, 'updateStatus']);
});

# Authenticated routes
Route::middleware(['auth.api'])->group(function (): void {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::prefix('cart')->group(static function (): void {
        Route::get('/', [CartController::class, 'show']);
        Route::post('/import', [CartController::class, 'import']);
        Route::post('/items', [CartController::class, 'store']);
        Route::put('/items/{itemId}', [CartController::class, 'update']);
        Route::delete('/items/{itemId}', [CartController::class, 'destroy']);
        Route::delete('/', [CartController::class, 'clear']);
    });

    Route::prefix('orders')->group(static function (): void {
        Route::get('/', [OrderController::class, 'index']);
        Route::get('/checkout-options', [OrderController::class, 'checkoutOptions']);
        Route::get('/{orderId}', [OrderController::class, 'show']);
        Route::post('/', [OrderController::class, 'store']);
        Route::post('/{orderId}/payments/{paymentId}', [OrderPaymentController::class, 'resume'])
            ->name('orders.payments.resume');
        Route::post('/{orderId}/payments/{paymentId}/retry', [OrderPaymentController::class, 'retry'])
            ->name('orders.payments.retry');
    });
});
