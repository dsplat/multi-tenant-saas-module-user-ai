<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\UserAi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MultiTenantSaas\Context\ActorContext;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Http\Controllers\BaseController;
use MultiTenantSaas\Modules\UserAi\Services\UserHitlConfirmationService;

class UserAiHitlController extends BaseController
{
    public function __construct(
        private readonly UserHitlConfirmationService $hitl,
    ) {}

    public function decide(Request $request, string $actionId): JsonResponse
    {
        $tenantId = (int) TenantContext::getId();
        $actorId = ActorContext::getId();
        if (! is_numeric($actorId) || (int) $actorId <= 0) {
            return response()->json(['success' => false, 'message' => '请先登录后确认该操作'], 403);
        }

        $data = $request->validate([
            'decision' => ['required', 'string', 'in:approved,rejected'],
            'tool_name' => ['nullable', 'string', 'max:100'],
            'risk_level' => ['nullable', 'string', 'in:L1,L2'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $record = $this->hitl->decide(
            $tenantId,
            (int) $actorId,
            $actionId,
            (string) $data['decision'],
            (string) ($data['tool_name'] ?? ''),
            (string) ($data['risk_level'] ?? 'L1'),
            (string) ($data['note'] ?? ''),
        );

        return response()->json(['success' => true, 'data' => $record]);
    }
}
