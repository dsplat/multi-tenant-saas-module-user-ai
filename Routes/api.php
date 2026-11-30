<?php

use Illuminate\Support\Facades\Route;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\TenantEmployeeOverrideController;

Route::prefix('/user-ai/admin')->middleware(['module.enabled:user-ai'])->group(function () {
    Route::get('/employees', [TenantEmployeeOverrideController::class, 'index']);
    Route::put('/employees/{employeeId}', [TenantEmployeeOverrideController::class, 'update']);
});
