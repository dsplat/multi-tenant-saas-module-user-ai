<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\UserAi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MultiTenantSaas\Context\ActorContext;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Http\Controllers\BaseController;
use MultiTenantSaas\Modules\UserAi\Services\UserAiUsageSummaryService;

/**
 * 工作台用户级 / 租户级消耗明细控制器（ADR W5）
 */
class UserAiUsageController extends BaseController
{
    public function __construct(
        private readonly UserAiUsageSummaryService $usage,
    ) {}

    public function myUsage(Request $request): JsonResponse
    {
        $tenantId = (int) TenantContext::getId();
        $actorId = ActorContext::getId();
        if (! is_numeric($actorId) || (int) $actorId <= 0) {
            return response()->json(['success' => false, 'message' => '请先登录后查看个人消耗'], 403);
        }

        $days = max(1, min(90, (int) $request->query('days', 7)));
        $records = $this->queryAiRequests($tenantId, (int) $actorId, $days);

        return response()->json([
            'success' => true,
            'data' => $this->usage->aggregateUserRecords($records, $days),
        ]);
    }

    public function tenantUsage(Request $request): JsonResponse
    {
        $tenantId = (int) TenantContext::getId();
        $days = max(1, min(90, (int) $request->query('days', 7)));
        $records = $this->queryAiRequests($tenantId, null, $days);

        return response()->json([
            'success' => true,
            'data' => $this->usage->aggregateTenantRecords($records, $days),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queryAiRequests(int $tenantId, ?int $userId, int $days): array
    {
        if (! Schema::hasTable('ai_requests')) {
            return [];
        }

        $since = now()->subDays($days - 1)->startOfDay();
        $query = DB::table('ai_requests')
            ->where('tenant_id', $tenantId)
            ->where('created_at', '>=', $since);

        if ($userId !== null && Schema::hasColumn('ai_requests', 'user_id')) {
            $query->where('user_id', $userId);
        }

        $rows = [];
        foreach ($query->get() as $row) {
            $meta = is_string($row->metadata ?? null) ? json_decode($row->metadata, true) : [];
            $meta = is_array($meta) ? $meta : [];
            $rows[] = [
                'user_id' => (int) ($row->user_id ?? 0),
                'prompt_tokens' => (int) ($row->prompt_tokens ?? 0),
                'completion_tokens' => (int) ($row->completion_tokens ?? 0),
                'cost_micro' => (int) ($row->cost_micro ?? 0),
                'capability' => (string) ($row->capability ?? $meta['capability'] ?? 'chat'),
                'billing_unit' => $meta['billing_unit'] ?? 'tokens',
                'billing_quantity' => $meta['billing_quantity'] ?? 0,
            ];
        }

        return $rows;
    }
}
