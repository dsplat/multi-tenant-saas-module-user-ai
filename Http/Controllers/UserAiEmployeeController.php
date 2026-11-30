<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\UserAi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MultiTenantSaas\Context\ActorContext;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Http\Controllers\BaseController;
use MultiTenantSaas\Modules\UserAi\Services\DigitalEmployeeWorkspaceService;

/**
 * C 端工作台数字员工与个人置顶控制器（/api/v1/user-ai/employees*）
 */
class UserAiEmployeeController extends BaseController
{
    public function __construct(
        private readonly DigitalEmployeeWorkspaceService $workspace,
    ) {}

    public function index(): JsonResponse
    {
        $tenantId = (int) TenantContext::getId();
        $actorId = ActorContext::getId();
        $userId = is_numeric($actorId) ? (int) $actorId : null;

        return response()->json([
            'success' => true,
            'data' => $this->workspace->listForUser($tenantId, $userId),
        ]);
    }

    public function updatePins(Request $request): JsonResponse
    {
        $tenantId = (int) TenantContext::getId();
        $actorId = ActorContext::getId();
        if (! is_numeric($actorId) || (int) $actorId <= 0) {
            return response()->json(['success' => false, 'message' => '请先登录后保存个人置顶'], 403);
        }

        $data = $request->validate([
            'pinned_ids' => ['required', 'array', 'max:10'],
            'pinned_ids.*' => ['string', 'max:100'],
        ]);

        $pins = $this->workspace->saveUserPins($tenantId, (int) $actorId, $data['pinned_ids']);

        return response()->json([
            'success' => true,
            'data' => [
                'pinned_ids' => $pins,
                'workspace' => $this->workspace->listForUser($tenantId, (int) $actorId),
            ],
        ]);
    }
}
