<?php

use App\Http\Controllers\Api\Admin\AdminAuditLogController;
use App\Http\Controllers\Api\Admin\AdminGameController;
use App\Http\Controllers\Api\Admin\AdminOrderController;
use App\Http\Controllers\Api\Admin\AdminPaymentController;
use App\Http\Controllers\Api\Admin\AdminProductController;
use App\Http\Controllers\Api\Admin\AdminProviderMappingController;
use App\Http\Controllers\Api\Admin\AdminTopUpController;
use App\Http\Controllers\Api\Admin\AdminUserController;
use App\Http\Controllers\Api\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Api\Auth\EmailVerificationController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\PasswordResetController;
use App\Http\Controllers\Api\Auth\RegisterController;
use App\Http\Controllers\Api\GameController;
use App\Http\Controllers\Api\IakCallbackController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProfileController;
use Illuminate\Support\Facades\Route;

// Auth Routes
Route::prefix('auth')->group(function () {

    // Register
    Route::post('register', RegisterController::class)->middleware('throttle:register');

    // Login
    Route::post('login', [LoginController::class, 'login'])->middleware('throttle:5,1');

    // Logout
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('logout', [LoginController::class, 'logout']);
    });

    // Forgot & Reset Password
    Route::post('forgot-password', [PasswordResetController::class, 'sendResetLink'])->middleware('throttle:3,1');
    Route::post('reset-password', [PasswordResetController::class, 'reset'])->middleware('throttle:3,1');

});

// Verification Routes
Route::get('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->whereNumber('id')
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify');

Route::post('email/resend', [EmailVerificationController::class, 'resend'])
    ->middleware(['auth:sanctum', 'throttle:email-verification'])
    ->name('verification.resend');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('me', [ProfileController::class, 'show'])
        ->middleware('throttle:profile');

    // Update Profile
    Route::put('profile', [ProfileController::class, 'update'])
        ->middleware('throttle:profile');

    // Change Password
    Route::put('profile/password', [ProfileController::class, 'changePassword'])
        ->middleware('throttle:profile-password');

    // Order
    Route::post('games/{game}/validate-account', [OrderController::class, 'validateAccount'])
        ->whereNumber('game')
        ->middleware('throttle:validate-account');
    Route::get('orders', [OrderController::class, 'index']);
    Route::post('orders', [OrderController::class, 'store'])
        ->middleware('throttle:orders');
    Route::get('orders/{order}', [OrderController::class, 'show'])
        ->whereNumber('order');
    Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])
        ->whereNumber('order')
        ->middleware('throttle:orders');

    // Payment
    Route::post('payments', [PaymentController::class, 'store'])
        ->middleware('throttle:payments');
});

// Game Routes
Route::get('games', [GameController::class, 'index'])->middleware('throttle:catalog');
Route::get('games/{slug}', [GameController::class, 'show'])->middleware('throttle:catalog');

// Product Routes
Route::get('products', [ProductController::class, 'index'])->middleware('throttle:catalog');

// Webhook
Route::post('webhooks/payment', [PaymentWebhookController::class, 'handle'])
    ->middleware('throttle:webhooks');
Route::post('webhooks/topup/iak', [IakCallbackController::class, 'handle'])
    ->middleware('throttle:webhooks');

// Admin Routes
Route::prefix('admin')
    ->middleware(['auth:sanctum', 'admin', 'throttle:admin'])
    ->group(function () {
        Route::get('dashboard', [AdminDashboardController::class, 'show']);

        Route::get('games', [AdminGameController::class, 'index']);
        Route::post('games', [AdminGameController::class, 'store']);
        Route::get('games/{game}', [AdminGameController::class, 'show'])->whereNumber('game');
        Route::match(['put', 'patch'], 'games/{game}', [AdminGameController::class, 'update'])->whereNumber('game');
        Route::patch('games/{game}/status', [AdminGameController::class, 'updateStatus'])->whereNumber('game');
        Route::delete('games/{game}', [AdminGameController::class, 'destroy'])->whereNumber('game');

        Route::get('products', [AdminProductController::class, 'index']);
        Route::post('products', [AdminProductController::class, 'store']);
        Route::get('products/{product}', [AdminProductController::class, 'show'])->whereNumber('product');
        Route::match(['put', 'patch'], 'products/{product}', [AdminProductController::class, 'update'])->whereNumber('product');
        Route::patch('products/{product}/status', [AdminProductController::class, 'updateStatus'])->whereNumber('product');
        Route::delete('products/{product}', [AdminProductController::class, 'destroy'])->whereNumber('product');

        Route::get('provider-mappings', [AdminProviderMappingController::class, 'index']);
        Route::post('provider-mappings', [AdminProviderMappingController::class, 'store']);
        Route::get('provider-mappings/{productProviderMapping}', [AdminProviderMappingController::class, 'show'])->whereNumber('productProviderMapping');
        Route::match(['put', 'patch'], 'provider-mappings/{productProviderMapping}', [AdminProviderMappingController::class, 'update'])->whereNumber('productProviderMapping');
        Route::patch('provider-mappings/{productProviderMapping}/status', [AdminProviderMappingController::class, 'updateStatus'])->whereNumber('productProviderMapping');

        Route::get('orders', [AdminOrderController::class, 'index']);
        Route::get('orders/{order}', [AdminOrderController::class, 'show'])->whereNumber('order');

        Route::get('payments', [AdminPaymentController::class, 'index']);
        Route::get('payments/{payment}', [AdminPaymentController::class, 'show'])->whereNumber('payment');

        Route::get('top-ups', [AdminTopUpController::class, 'index']);
        Route::get('top-ups/{topUpTransaction}', [AdminTopUpController::class, 'show'])->whereNumber('topUpTransaction');

        Route::get('users', [AdminUserController::class, 'index']);
        Route::get('users/{user}', [AdminUserController::class, 'show'])->whereNumber('user');

        Route::get('audit-logs', [AdminAuditLogController::class, 'index']);
    });
