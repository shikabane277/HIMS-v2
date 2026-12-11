<?php

use App\Http\Controllers\Api\AdminSyncController;
use App\Http\Controllers\Api\Hr2EmployeeReceiverController;
use App\Http\Middleware\VerifyHr2ReceiverToken;
use App\Http\Middleware\VerifySasApiKey;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/integrations/admin')
    ->middleware([VerifySasApiKey::class, 'throttle:60,1'])
    ->group(function () {
        Route::get('/users', [AdminSyncController::class, 'index']);
        Route::post('/users', [AdminSyncController::class, 'store']);
        Route::patch('/users/{external_id}', [AdminSyncController::class, 'update']);

        Route::get('/account-requests', [AdminSyncController::class, 'accountRequests']);
        Route::patch('/account-requests/{request_number}/approve', [AdminSyncController::class, 'approveAccountRequest']);
        Route::patch('/account-requests/{request_number}/reject', [AdminSyncController::class, 'rejectAccountRequest']);
    });

Route::post('v1/hr3/employees', [Hr2EmployeeReceiverController::class, 'store'])
    ->middleware([VerifyHr2ReceiverToken::class, 'throttle:60,1']);
