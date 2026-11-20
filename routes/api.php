<?php

use App\Http\Controllers\MobileAuthController;
use App\Http\Controllers\MobileAdminController;
use App\Http\Controllers\MobileAlertController;
use App\Http\Controllers\MobileBusinessController;
use App\Http\Controllers\MobileCheckoutController;
use App\Http\Controllers\MobileMovementController;
use App\Http\Controllers\MobileOverviewController;
use App\Http\Controllers\MobileTransferController;
use App\Http\Controllers\MobileWalletController;
use App\Http\Controllers\MobileGasController;
use App\Http\Controllers\MobileTreasuryController;
use App\Http\Controllers\MobileTestnetController;
use App\Http\Controllers\BusinessController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\LabController;
use App\Http\Controllers\OperatingCostController;
use App\Http\Controllers\OperationalSecurityController;
use App\Http\Middleware\RequireAdministrator;
use Illuminate\Support\Facades\Route;

Route::prefix('mobile')->group(function (): void {
    Route::post('/login', [MobileAuthController::class, 'login'])->middleware('throttle:10,1');
    Route::get('/policy', [MobileAuthController::class, 'policy']);
    Route::post('/register', [MobileAuthController::class, 'register'])->middleware('throttle:5,1');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/me', [MobileAuthController::class, 'me']);
        Route::post('/logout', [MobileAuthController::class, 'logout']);
        Route::get('/sessions', [MobileAuthController::class, 'sessions']);
        Route::delete('/sessions/{token}', [MobileAuthController::class, 'revokeSession'])->whereNumber('token')->middleware('throttle:10,1');
        Route::post('/password', [MobileAuthController::class, 'changePassword'])->middleware('throttle:5,1');
        Route::get('/overview', [MobileOverviewController::class, 'overview']);
        Route::get('/alerts', [MobileAlertController::class, 'index']);
        Route::get('/wallet', [MobileOverviewController::class, 'wallet']);
        Route::post('/wallet', [MobileWalletController::class, 'update'])->middleware('throttle:10,1');
        Route::get('/testnet', [MobileTestnetController::class, 'show']);
        Route::post('/testnet', [MobileTestnetController::class, 'store'])->middleware('throttle:10,1');
        Route::get('/movements', [MobileOverviewController::class, 'movements']);
        Route::get('/movements/{reference}', [MobileMovementController::class, 'show'])->whereUuid('reference');
        Route::get('/transfers', [MobileTransferController::class, 'index']);
        Route::post('/quotes', [MobileTransferController::class, 'quote'])->middleware('throttle:20,1');
        Route::post('/transfers', [MobileTransferController::class, 'action'])->middleware('throttle:10,1');
        Route::get('/merchant', [BusinessController::class, 'show']);
        Route::post('/merchant', [BusinessController::class, 'store'])->middleware('throttle:30,1');
        Route::get('/checkout/{id}', [MobileCheckoutController::class, 'show'])->whereUuid('id');

        Route::middleware(RequireAdministrator::class)->prefix('admin')->group(function (): void {
            Route::get('/overview', [MobileAdminController::class, 'overview']);
            Route::get('/accounts', [MobileAdminController::class, 'accounts']);
            Route::get('/multired', [MobileAdminController::class, 'multired']);
            Route::get('/businesses', [MobileBusinessController::class, 'index']);
            Route::post('/businesses', [MobileBusinessController::class, 'store'])->middleware('throttle:10,1');
            Route::post('/businesses/{account}/enter', [MobileBusinessController::class, 'enter'])->whereUuid('account')->middleware('throttle:10,1');
            Route::get('/catalog', [CatalogController::class, 'show']);
            Route::post('/catalog', [CatalogController::class, 'store'])->middleware('throttle:30,1');
            Route::get('/security', [OperationalSecurityController::class, 'show']);
            Route::get('/costs', [OperatingCostController::class, 'show']);
            Route::post('/costs', [OperatingCostController::class, 'store'])->middleware('throttle:30,1');
            Route::get('/lab', [LabController::class, 'show']);
            Route::post('/lab', [LabController::class, 'store'])->middleware('throttle:30,1');
            Route::get('/gas', [MobileAdminController::class, 'gas']);
            Route::post('/gas', [MobileGasController::class, 'store'])->middleware('throttle:10,1');
            Route::get('/treasury', [MobileTreasuryController::class, 'show']);
            Route::post('/treasury/wallet', [MobileTreasuryController::class, 'wallet'])->middleware('throttle:10,1');
            Route::post('/treasury/transfers', [MobileTreasuryController::class, 'transfer'])->middleware('throttle:10,1');
        });
    });
});
