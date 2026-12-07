<?php

use App\Http\Controllers\BusinessController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CustomerUsdtTransferController;
use App\Http\Controllers\FeeQuoteController;
use App\Http\Controllers\GasTreasuryController;
use App\Http\Controllers\LabController;
use App\Http\Controllers\MobileAccessController;
use App\Http\Controllers\MobileAdminController;
use App\Http\Controllers\MobileCustomerController;
use App\Http\Controllers\MobileTestnetController;
use App\Http\Controllers\MultiredController;
use App\Http\Controllers\OperatingCostController;
use App\Http\Controllers\OperationalSecurityController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\WalletController;
use App\Http\Middleware\MobileApi;
use App\Http\Middleware\RequireAdministrator;
use Illuminate\Support\Facades\Route;

Route::prefix('mobile')->name('mobile.')->middleware(MobileApi::class)->group(function (): void {
    Route::get('policy', [MobileAccessController::class, 'policy'])->name('policy');
    Route::post('login', [MobileAccessController::class, 'login'])->middleware('throttle:feria-access')->name('login');
    Route::post('register', [MobileAccessController::class, 'register'])->middleware('throttle:feria-access')->name('register');

    Route::middleware(['auth:sanctum', 'throttle:120,1,mobile-api:'])->group(function (): void {
        Route::get('me', [MobileAccessController::class, 'me'])->name('me');
        Route::post('logout', [MobileAccessController::class, 'logout'])->name('logout');
        Route::get('sessions', [MobileAccessController::class, 'sessions'])->name('sessions');
        Route::delete('sessions/{id}', [MobileAccessController::class, 'revoke'])->whereNumber('id')->name('sessions.revoke');
        Route::post('password', [SecurityController::class, 'update'])->middleware('throttle:feria-access')->name('password');
        Route::get('overview', [MobileCustomerController::class, 'overview'])->name('overview');
        Route::get('mx-dollar', [MobileCustomerController::class, 'mxDollar'])->name('mx-dollar');
        Route::get('movements', [MobileCustomerController::class, 'movements'])->name('movements');
        Route::get('movements/{reference}', [MobileCustomerController::class, 'movement'])->whereUuid('reference')->name('movements.show');
        Route::get('alerts', [MobileCustomerController::class, 'alerts'])->name('alerts');
        Route::get('testnet', [MobileTestnetController::class, 'show'])->name('testnet');
        Route::post('testnet', [MobileTestnetController::class, 'store'])->middleware('throttle:10,1,mobile-testnet:')->name('testnet.update');
        Route::get('wallet', [WalletController::class, 'show'])->name('wallet');
        Route::post('wallet', [WalletController::class, 'update'])->middleware('throttle:10,1,mobile-wallet:')->name('wallet.update');
        Route::get('transfers', [CustomerUsdtTransferController::class, 'index'])->name('transfers');
        Route::post('transfers', [CustomerUsdtTransferController::class, 'store'])->middleware('throttle:10,1,mobile-transfers:')->name('transfers.store');
        Route::post('quotes', [FeeQuoteController::class, 'store'])->middleware('throttle:20,1,mobile-quotes:')->name('quotes.store');
        Route::get('merchant', [BusinessController::class, 'show'])->name('merchant');
        Route::post('merchant', [BusinessController::class, 'store'])->middleware('throttle:30,1,mobile-merchant:')->name('merchant.store');
        Route::get('checkout/{id}', [BusinessController::class, 'checkout'])->whereUuid('id')->name('checkout');

        Route::prefix('admin')->name('admin.')->middleware(RequireAdministrator::class)->group(function (): void {
            Route::get('overview', [MobileAdminController::class, 'overview'])->name('overview');
            Route::get('accounts', [MobileAdminController::class, 'accounts'])->name('accounts');
            Route::get('businesses', [BusinessController::class, 'admin'])->name('businesses');
            Route::post('businesses', [BusinessController::class, 'createManaged'])->middleware('throttle:10,1,mobile-businesses:')->name('businesses.store');
            Route::post('businesses/{account}/enter', [MobileAccessController::class, 'enterBusiness'])->whereUuid('account')->middleware('throttle:10,1,mobile-business-enter:')->name('businesses.enter');
            Route::get('catalog', [CatalogController::class, 'show'])->name('catalog');
            Route::post('catalog', [CatalogController::class, 'store'])->middleware('throttle:60,1,mobile-catalog:')->name('catalog.store');
            Route::get('costs', [OperatingCostController::class, 'show'])->name('costs');
            Route::post('costs', [OperatingCostController::class, 'store'])->middleware('throttle:60,1,mobile-costs:')->name('costs.store');
            Route::get('lab', [LabController::class, 'show'])->name('lab');
            Route::post('lab', [LabController::class, 'store'])->middleware('throttle:60,1,mobile-lab:')->name('lab.store');
            Route::get('security', [OperationalSecurityController::class, 'show'])->name('security');
            Route::get('multired', [MultiredController::class, 'index'])->name('multired');
            Route::get('gas', [GasTreasuryController::class, 'index'])->name('gas');
            Route::post('gas', [GasTreasuryController::class, 'store'])->middleware('throttle:10,1,mobile-gas:')->name('gas.store');
            Route::get('treasury', [MobileAdminController::class, 'treasury'])->name('treasury');
            Route::post('treasury/wallet', [MobileAdminController::class, 'treasuryWallet'])->middleware('throttle:10,1,mobile-treasury-wallet:')->name('treasury.wallet');
            Route::post('treasury/transfers', [MobileAdminController::class, 'treasuryTransfer'])->middleware('throttle:10,1,mobile-treasury-transfers:')->name('treasury.transfers');
        });
    });
});
