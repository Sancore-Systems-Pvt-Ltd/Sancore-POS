<?php

use App\Organization\Http\ReceiptPrintCheckController;
use App\Organization\Http\SetupController;
use App\Organization\Http\SetupPostingController;
use App\Organization\Http\SetupSessionController;
use App\Organization\Http\StaffAssignmentController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/login', [SetupSessionController::class, 'create'])->name('login');
Route::post('/login', [SetupSessionController::class, 'store'])
    ->middleware('throttle:10,1')->name('login.store');
Route::post('/logout', [SetupSessionController::class, 'destroy'])
    ->middleware('auth')->name('logout');

Route::prefix('setup')
    ->name('organization.')
    ->middleware(['auth', 'can:manage-organization'])
    ->group(function () {
        Route::get('/', [SetupController::class, 'show'])->name('show');
        Route::patch('/settings', [SetupController::class, 'saveSettings'])->name('settings');
        Route::post('/locations', [SetupController::class, 'storeLocation'])->name('locations.store');
        Route::patch('/locations/{location}', [SetupController::class, 'updateLocation'])
            ->whereNumber('location')->name('locations.update');
        Route::post('/registers', [SetupController::class, 'storeRegister'])->name('registers.store');
        Route::patch('/registers/{register}', [SetupController::class, 'updateRegister'])
            ->whereNumber('register')->name('registers.update');
        Route::match(['POST', 'DELETE'], '/staff-assignments', [StaffAssignmentController::class, 'update'])
            ->name('staff-assignments');
        Route::post('/tenders', [SetupController::class, 'storeTender'])->name('tenders.store');
        Route::patch('/tenders/{tender}', [SetupController::class, 'updateTender'])
            ->whereNumber('tender')->name('tenders.update');
        Route::get('/registers/{register}/test-receipt', [ReceiptPrintCheckController::class, 'show'])
            ->whereNumber('register')->name('test-receipt.show');
        Route::post('/registers/{register}/test-receipt', [ReceiptPrintCheckController::class, 'store'])
            ->whereNumber('register')->name('test-receipt.store');
        Route::post('/cashier-role', [SetupPostingController::class, 'role'])->name('cashier-role');
        Route::post('/opening-stock', [SetupPostingController::class, 'opening'])->name('opening-stock');
        Route::patch('/opening-stock/{stock}/price', [SetupPostingController::class, 'price'])
            ->whereNumber('stock')->name('opening-stock.price');
    });

Route::prefix('sample-sales')->name('setup-sales.')->middleware(['auth', 'can:post-setup-sale'])->group(function () {
    Route::get('/', [SetupPostingController::class, 'show'])->name('show');
    Route::post('/', [SetupPostingController::class, 'store'])->name('store');
    Route::get('/{sale}', [SetupPostingController::class, 'receipt'])->whereNumber('sale')->name('receipt');
});
