<?php

use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\Identity\ApprovalController;
use App\Http\Controllers\Identity\IdentityController;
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
    ->middleware(['auth', 'identity.active'])->name('logout');

Route::middleware('guest')->group(function () {
    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
});

Route::prefix('identity')->name('identity.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [IdentityController::class, 'index'])
            ->middleware('permission:identity.users.view')->name('index');
        Route::post('/users', [IdentityController::class, 'store'])
            ->middleware('permission:identity.users.create')->name('users.store');
        Route::patch('/users/{user}/status', [IdentityController::class, 'status'])
            ->whereNumber('user')->name('users.status');
        Route::post('/roles', [IdentityController::class, 'role'])
            ->middleware('permission:identity.roles.assign')->name('roles.update');
        Route::delete('/sessions/{session}', [IdentityController::class, 'revokeSession'])
            ->middleware('permission:identity.sessions.revoke')->name('sessions.revoke');
    });

Route::prefix('approvals')->name('approvals.')
    ->middleware(['auth', 'identity.active', 'identity.session'])
    ->group(function () {
        Route::get('/', [ApprovalController::class, 'index'])->name('index');
        Route::post('/', [ApprovalController::class, 'store'])
            ->middleware('permission:approvals.request')->name('store');
        Route::patch('/{approval}', [ApprovalController::class, 'decide'])
            ->whereNumber('approval')->middleware('permission:approvals.decide')->name('decide');
    });

Route::prefix('setup')
    ->name('organization.')
    ->middleware(['auth', 'identity.active', 'identity.session', 'can:manage-organization'])
    ->group(function () {
        Route::get('/', [SetupController::class, 'show'])->name('show');
        Route::patch('/settings', [SetupController::class, 'saveSettings'])
            ->middleware('permission:organization.update')->name('settings');
        Route::post('/locations', [SetupController::class, 'storeLocation'])
            ->middleware('permission:organization.locations.create')->name('locations.store');
        Route::patch('/locations/{location}', [SetupController::class, 'updateLocation'])
            ->middleware('permission:organization.locations.update')->whereNumber('location')->name('locations.update');
        Route::post('/registers', [SetupController::class, 'storeRegister'])
            ->middleware('permission:organization.registers.create')->name('registers.store');
        Route::patch('/registers/{register}', [SetupController::class, 'updateRegister'])
            ->middleware('permission:organization.registers.update')->whereNumber('register')->name('registers.update');
        Route::match(['POST', 'DELETE'], '/staff-assignments', [StaffAssignmentController::class, 'update'])
            ->middleware('permission:identity.scopes.assign')->name('staff-assignments');
        Route::post('/tenders', [SetupController::class, 'storeTender'])
            ->middleware('permission:organization.tenders.create')->name('tenders.store');
        Route::patch('/tenders/{tender}', [SetupController::class, 'updateTender'])
            ->middleware('permission:organization.tenders.update')->whereNumber('tender')->name('tenders.update');
        Route::get('/registers/{register}/test-receipt', [ReceiptPrintCheckController::class, 'show'])
            ->middleware('permission:receipts.print')->whereNumber('register')->name('test-receipt.show');
        Route::post('/registers/{register}/test-receipt', [ReceiptPrintCheckController::class, 'store'])
            ->middleware('permission:receipts.print')->whereNumber('register')->name('test-receipt.store');
        Route::post('/cashier-role', [SetupPostingController::class, 'role'])
            ->middleware('permission:identity.roles.assign')->name('cashier-role');
        Route::post('/opening-stock', [SetupPostingController::class, 'opening'])
            ->middleware('permission:inventory.opening_stock.post')->name('opening-stock');
        Route::patch('/opening-stock/{stock}/price', [SetupPostingController::class, 'price'])
            ->middleware('permission:inventory.opening_stock.price.edit')->whereNumber('stock')->name('opening-stock.price');
    });

Route::prefix('sample-sales')->name('setup-sales.')
    ->middleware(['auth', 'identity.active', 'identity.session', 'can:post-setup-sale'])
    ->group(function () {
        Route::get('/', [SetupPostingController::class, 'show'])->name('show');
        Route::post('/', [SetupPostingController::class, 'store'])
            ->middleware('permission:sales.setup.post')->name('store');
        Route::get('/{sale}', [SetupPostingController::class, 'receipt'])
            ->middleware('permission:sales.setup.view')->whereNumber('sale')->name('receipt');
    });
