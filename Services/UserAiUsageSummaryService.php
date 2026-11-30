<?php

namespace MultiTenantSaas\Modules\UserAi\Services;

/**
 * 工作台两层消耗汇总服务（ADR W5：租户共享池用户级明细 + 租户级成员分摊）
 *
 * 与 /api-keys 个人直连网关用量分离，专门核算工作台内部对话、工具与原子能力消耗。
 */
class UserAiUsageSummaryService
{
    /**
     * 汇总单用户在工作台内的消耗明细（按能力/工具分项 + 非 Token 单位 + 总成本微元）。
     *
     * @param  list<array<string, mixed>>  $records
     * @return array{
     *   days: int,
     *   requests: int,
     *   tokens_in: int,
     *   tokens_out: int,
     *   total_cost_micro: int,
     *   unit_usage: array<string, float>,
     *   by_capability: array<string, array{requests: int, cost_micro: int}>
     * }
     */
    public function aggregateUserRecords(array $records, int $days = 7): array
    {
        $requests = 0;
        $tokensIn = 0;
        $tokensOut = 0;
        $totalCostMicro = 0;
        $unitUsage = [];
        $byCapability = [];

        foreach ($records as $row) {
            $requests += 1;
            $tokensIn += max(0, (int) ($row['tokens_in'] ?? $row['prompt_tokens'] ?? 0));
            $tokensOut += max(0, (int) ($row['tokens_out'] ?? $row['completion_tokens'] ?? 0));
            $cost = max(0, (int) ($row['cost_micro'] ?? 0));
            $totalCostMicro += $cost;

            $unit = is_string($row['billing_unit'] ?? null) ? trim($row['billing_unit']) : '';
            $qty = is_numeric($row['billing_quantity'] ?? null) ? (float) $row['billing_quantity'] : 0.0;
            if ($unit !== '' && $unit !== 'tokens' && $qty > 0) {
                $unitUsage[$unit] = round(($unitUsage[$unit] ?? 0.0) + $qty, 4);
            }

            $cap = is_string($row['capability'] ?? null) && trim($row['capability']) !== ''
                ? trim($row['capability'])
                : 'chat';
            if (! isset($byCapability[$cap])) {
                $byCapability[$cap] = ['requests' => 0, 'cost_micro' => 0];
            }
            $byCapability[$cap]['requests'] += 1;
            $byCapability[$cap]['cost_micro'] += $cost;
        }

        return [
            'days' => max(1, min(90, $days)),
            'requests' => $requests,
            'tokens_in' => $tokensIn,
            'tokens_out' => $tokensOut,
            'total_cost_micro' => $totalCostMicro,
            'unit_usage' => $unitUsage,
            'by_capability' => $byCapability,
        ];
    }

    /**
     * 汇总租户工作台总消耗及成员分摊明细（Console 租户消耗视图）。
     *
     * @param  list<array<string, mixed>>  $records
     * @return array{
     *   days: int,
     *   total: array<string, mixed>,
     *   by_user: list<array{user_id: int, requests: int, tokens_in: int, tokens_out: int, cost_micro: int}>
     * }
     */
    public function aggregateTenantRecords(array $records, int $days = 7): array
    {
        $total = $this->aggregateUserRecords($records, $days);
        $perUser = [];

        foreach ($records as $row) {
            $uid = (int) ($row['user_id'] ?? 0);
            if (! isset($perUser[$uid])) {
                $perUser[$uid] = [
                    'user_id' => $uid,
                    'requests' => 0,
                    'tokens_in' => 0,
                    'tokens_out' => 0,
                    'cost_micro' => 0,
                ];
            }
            $perUser[$uid]['requests'] += 1;
            $perUser[$uid]['tokens_in'] += max(0, (int) ($row['tokens_in'] ?? $row['prompt_tokens'] ?? 0));
            $perUser[$uid]['tokens_out'] += max(0, (int) ($row['tokens_out'] ?? $row['completion_tokens'] ?? 0));
            $perUser[$uid]['cost_micro'] += max(0, (int) ($row['cost_micro'] ?? 0));
        }

        $byUser = array_values($perUser);
        usort($byUser, static fn (array $a, array $b): int => $b['cost_micro'] <=> $a['cost_micro']);

        return [
            'days' => $total['days'],
            'total' => $total,
            'by_user' => $byUser,
        ];
    }
}
