<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\UserAi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MultiTenantSaas\Context\ActorContext;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Http\Controllers\BaseController;
use MultiTenantSaas\Modules\UserAi\Services\UserPersonalMemoryService;

class UserAiMemoryController extends BaseController
{
    public function __construct(
        private readonly UserPersonalMemoryService $memory,
    ) {}

    public function show(): JsonResponse
    {
        [$tenantId, $userId] = $this->requireAuthenticatedUser();

        return response()->json(['success' => true, 'data' => $this->memory->get($tenantId, $userId)]);
    }

    public function update(Request $request): JsonResponse
    {
        [$tenantId, $userId] = $this->requireAuthenticatedUser();
        $data = $request->validate([
            'preferred_name' => ['nullable', 'string', 'max:100'],
            'preferred_tone' => ['nullable', 'string', 'max:100'],
            'preferred_format' => ['nullable', 'string', 'max:100'],
            'role_context' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json(['success' => true, 'data' => $this->memory->updateProfile($tenantId, $userId, $data)]);
    }

    public function addNote(Request $request): JsonResponse
    {
        [$tenantId, $userId] = $this->requireAuthenticatedUser();
        $data = $request->validate(['content' => ['required', 'string', 'max:300']]);

        return response()->json(['success' => true, 'data' => $this->memory->addNote($tenantId, $userId, (string) $data['content'])], 201);
    }

    public function deleteNote(string $noteId): JsonResponse
    {
        [$tenantId, $userId] = $this->requireAuthenticatedUser();

        return response()->json(['success' => true, 'data' => $this->memory->deleteNote($tenantId, $userId, $noteId)]);
    }

    public function clear(): JsonResponse
    {
        [$tenantId, $userId] = $this->requireAuthenticatedUser();

        return response()->json(['success' => true, 'data' => $this->memory->clearAll($tenantId, $userId)]);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function requireAuthenticatedUser(): array
    {
        $tenantId = (int) TenantContext::getId();
        $actorId = ActorContext::getId();
        if (! is_numeric($actorId) || (int) $actorId <= 0) {
            abort(403, '请先登录后管理个人偏好记忆');
        }

        return [$tenantId, (int) $actorId];
    }
}
