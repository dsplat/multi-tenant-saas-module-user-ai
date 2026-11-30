<?php

use Illuminate\Support\Facades\Route;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\TenantConfigPackController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\TenantEmployeeOverrideController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiUsageController;

Route::prefix('/user-ai/admin')->middleware(['module.enabled:user-ai'])->group(function () {
    Route::get('/employees', [TenantEmployeeOverrideController::class, 'index']);
    Route::put('/employees/{employeeId}', [TenantEmployeeOverrideController::class, 'update']);
    Route::get('/usage', [UserAiUsageController::class, 'tenantUsage']);
    Route::get('/config-pack/export', [TenantConfigPackController::class, 'export']);
    Route::post('/config-pack/import', [TenantConfigPackController::class, 'import']);
});
