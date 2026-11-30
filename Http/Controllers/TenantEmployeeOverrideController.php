<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\UserAi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Http\Controllers\BaseController;
use MultiTenantSaas\Modules\UserAi\Services\DigitalEmployeeWorkspaceService;

/**
 * 租户 Console 数字员工微调覆盖控制器（/api/v1/user-ai/admin/employees*）
 */
class TenantEmployeeOverrideController extends BaseController
{
    public function __construct(
        private readonly DigitalEmployeeWorkspaceService $workspace,
    ) {}

    public function index(): JsonResponse
    {
        $tenantId = (int) TenantContext::getId();

        return response()->json([
            'success' => true,
            'data' => $this->workspace->listForUser($tenantId, null),
        ]);
    }

    public function update(Request $request, string $employeeId): JsonResponse
    {
        $tenantId = (int) TenantContext::getId();
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'role_summary' => ['nullable', 'string', 'max:255'],
            'system_prompt' => ['nullable', 'string', 'max:4000'],
            'default_model' => ['nullable', 'string', 'max:100'],
            'model_tier' => ['nullable', 'in:fast,reasoning,creative'],
            'compliance_disclaimer' => ['nullable', 'string', 'max:500'],
            'enabled' => ['nullable', 'boolean'],
            'skills' => ['nullable', 'array'],
            'skills.*' => ['string', 'max:100'],
            'tools' => ['nullable', 'array'],
            'tools.*' => ['string', 'max:100'],
            'knowledge_ids' => ['nullable', 'array'],
            'knowledge_ids.*' => ['string', 'max:100'],
        ]);

        $saved = $this->workspace->saveTenantOverride($tenantId, $employeeId, $data);

        return response()->json([
            'success' => true,
            'data' => ['employee_id' => $employeeId, 'override' => $saved],
        ]);
    }
}
