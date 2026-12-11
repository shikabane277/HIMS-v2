<?php

use App\Http\Controllers\Api\AdminSyncController;
use App\Http\Controllers\Api\V1\Hr3AttendanceController;
use App\Http\Middleware\VerifyHr3ReceiverToken;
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

Route::prefix('v1/hr3')
    ->middleware([
        VerifyHr3ReceiverToken::class,
        'throttle:'.max(1, (int) config('services.hr3_receiver.requests_per_minute', 120)).',1',
    ])
    ->group(function () {
        Route::post('/attendance', [Hr3AttendanceController::class, 'store']);
    });
