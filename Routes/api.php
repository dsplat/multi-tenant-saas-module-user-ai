<?php

use Illuminate\Support\Facades\Route;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\TenantConfigPackController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\TenantEmployeeOverrideController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiUsageController;

// 租户 Console 管理面：复用既有 setting.view / setting.update 权限点（与 Ai/Routes/api.php 同口径），
// 防止租户内任意已登录普通 Operator 越权读取全租户消耗或导出/导入工作台配置包。
Route::prefix('/user-ai/admin')->middleware(['module.enabled:user-ai'])->group(function () {
    Route::middleware('rbac.permission:setting.view')->group(function () {
        Route::get('/employees', [TenantEmployeeOverrideController::class, 'index']);
        Route::get('/usage', [UserAiUsageController::class, 'tenantUsage']);
        Route::get('/config-pack/export', [TenantConfigPackController::class, 'export']);
    });

    Route::middleware('rbac.permission:setting.update')->group(function () {
        Route::put('/employees/{employeeId}', [TenantEmployeeOverrideController::class, 'update']);
        Route::post('/config-pack/import', [TenantConfigPackController::class, 'import']);
    });
});
