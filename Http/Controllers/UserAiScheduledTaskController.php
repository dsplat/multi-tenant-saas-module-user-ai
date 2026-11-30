<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\UserAi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MultiTenantSaas\Context\ActorContext;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Http\Controllers\BaseController;
use MultiTenantSaas\Modules\UserAi\Services\UserScheduledTaskService;

class UserAiScheduledTaskController extends BaseController
{
    public function __construct(
        private readonly UserScheduledTaskService $tasks,
    ) {}

    public function index(): JsonResponse
    {
        [$tenantId, $userId] = $this->requireAuthenticatedUser();

        return response()->json(['success' => true, 'data' => ['tasks' => $this->tasks->listTasks($tenantId, $userId)]]);
    }

    public function store(Request $request): JsonResponse
    {
        [$tenantId, $userId] = $this->requireAuthenticatedUser();
        $data = $request->validate([
            'title' => ['required', 'string', 'max:100'],
            'employee_id' => ['nullable', 'string', 'max:100'],
            'prompt' => ['required', 'string', 'max:2000'],
            'interval_seconds' => ['required', 'integer', 'min:60'],
            'estimated_cost_micro' => ['nullable', 'integer', 'min:0'],
            'notify_channels' => ['nullable', 'array'],
            'notify_channels.*' => ['string', 'in:in_app,email,wechat_work'],
        ]);

        $task = $this->tasks->createTask($tenantId, $userId, $data);

        return response()->json(['success' => true, 'data' => $task], 201);
    }

    public function toggle(string $taskId): JsonResponse
    {
        [$tenantId, $userId] = $this->requireAuthenticatedUser();
        $task = $this->tasks->toggleTask($tenantId, $userId, $taskId);
        if ($task === null) {
            return response()->json(['success' => false, 'message' => '计划任务不存在'], 404);
        }

        return response()->json(['success' => true, 'data' => $task]);
    }

    public function destroy(string $taskId): JsonResponse
    {
        [$tenantId, $userId] = $this->requireAuthenticatedUser();
        if (! $this->tasks->deleteTask($tenantId, $userId, $taskId)) {
            return response()->json(['success' => false, 'message' => '计划任务不存在'], 404);
        }

        return response()->json(['success' => true]);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function requireAuthenticatedUser(): array
    {
        $tenantId = (int) TenantContext::getId();
        $actorId = ActorContext::getId();
        if (! is_numeric($actorId) || (int) $actorId <= 0) {
            abort(403, '请先登录后管理计划任务');
        }

        return [$tenantId, (int) $actorId];
    }
}
