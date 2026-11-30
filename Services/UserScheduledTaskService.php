<?php

namespace MultiTenantSaas\Modules\UserAi\Services;

use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\Ai\Services\Agent\ScheduledTaskBudgetGuard;
use MultiTenantSaas\Modules\Infrastructure\Services\TenantSettingService;

/**
 * 用户工作台计划任务服务（ADR W5 / W9）
 *
 * - 支持对话一键沉淀为定时任务；
 * - 创建与每次执行均强制经过 L1 ScheduledTaskBudgetGuard 频次与预算熔断；
 * - 记录执行历史与多渠道投递状态（in_app / email / wechat_work）。
 */
class UserScheduledTaskService
{
    public const SETTING_GROUP = 'user_ai';

    public const KEY_TASKS_PREFIX = 'scheduled_tasks:';

    public const KEY_DAILY_SPEND_PREFIX = 'scheduled_daily_spend:';

    public const VALID_CHANNELS = ['in_app', 'email', 'wechat_work'];

    public function __construct(
        private readonly TenantSettingService $settings,
        private readonly ScheduledTaskBudgetGuard $budgetGuard = new ScheduledTaskBudgetGuard,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function listTasks(int $tenantId, int $userId): array
    {
        $raw = $this->settings->get($tenantId, self::SETTING_GROUP, $this->tasksKey($userId), []);
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = json_last_error() === JSON_ERROR_NONE && is_array($decoded) ? $decoded : [];
        }

        return is_array($raw) ? array_values($raw) : [];
    }

    /**
     * 创建计划任务（强制过活跃数与最低间隔熔断闸门）。
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $tenantLimits
     * @return array<string, mixed>
     */
    public function createTask(int $tenantId, int $userId, array $input, ?array $tenantLimits = null): array
    {
        $tasks = $this->listTasks($tenantId, $userId);
        $activeCount = count(array_filter($tasks, static fn (array $t): bool => ($t['status'] ?? '') === 'active'));
        $intervalSeconds = (int) ($input['interval_seconds'] ?? 86400);

        $check = $this->budgetGuard->evaluateCreate($activeCount, $intervalSeconds, $tenantLimits);
        if (! $check['allowed']) {
            throw new DomainException('Scheduled task rejected by guard: ' . ($check['reason_code'] ?? 'unknown'));
        }

        $channels = [];
        foreach ((array) ($input['notify_channels'] ?? ['in_app']) as $ch) {
            if (is_string($ch) && in_array($ch, self::VALID_CHANNELS, true) && ! in_array($ch, $channels, true)) {
                $channels[] = $ch;
            }
        }
        if ($channels === []) {
            $channels = ['in_app'];
        }

        $task = [
            'id' => 'task_' . bin2hex(random_bytes(6)),
            'title' => mb_substr(trim((string) ($input['title'] ?? '未命名计划任务')), 0, 100),
            'employee_id' => trim((string) ($input['employee_id'] ?? 'core.secretary')),
            'prompt' => mb_substr(trim((string) ($input['prompt'] ?? '')), 0, 2000),
            'interval_seconds' => $intervalSeconds,
            'estimated_cost_micro' => max(0, (int) ($input['estimated_cost_micro'] ?? 50_000)),
            'notify_channels' => $channels,
            'status' => 'active',
            'last_run_at' => null,
            'last_status' => null,
            'circuit_break_reason' => null,
            'runs' => [],
            'created_at' => date('Y-m-d H:i:s'),
        ];

        $tasks[] = $task;
        $this->saveTasks($tenantId, $userId, $tasks);

        return $task;
    }

    /**
     * 启停指定计划任务。
     *
     * @return array<string, mixed>|null
     */
    public function toggleTask(int $tenantId, int $userId, string $taskId): ?array
    {
        $tasks = $this->listTasks($tenantId, $userId);
        $updated = null;

        foreach ($tasks as &$task) {
            if (($task['id'] ?? '') === $taskId) {
                $task['status'] = ($task['status'] ?? '') === 'active' ? 'paused' : 'active';
                if ($task['status'] === 'active') {
                    $task['circuit_break_reason'] = null;
                }
                $updated = $task;
                break;
            }
        }
        unset($task);

        if ($updated !== null) {
            $this->saveTasks($tenantId, $userId, $tasks);
        }

        return $updated;
    }

    public function deleteTask(int $tenantId, int $userId, string $taskId): bool
    {
        $tasks = $this->listTasks($tenantId, $userId);
        $filtered = array_values(array_filter($tasks, static fn (array $t): bool => ($t['id'] ?? '') !== $taskId));
        if (count($filtered) === count($tasks)) {
            return false;
        }

        $this->saveTasks($tenantId, $userId, $filtered);

        return true;
    }

    /**
     * 记录一次定时触发执行（前置过单次与每日累计预算熔断，超限自动熔断任务）。
     *
     * @param  array<string, mixed>|null  $tenantLimits
     * @return array{allowed: bool, reason_code: ?string, task: array<string, mixed>, remaining_daily_micro: int}
     */
    public function executeGuardedRun(
        int $tenantId,
        int $userId,
        string $taskId,
        int $estimatedCostMicro,
        string $resultSummary = '执行完成',
        ?string $dateYmd = null,
        ?array $tenantLimits = null,
    ): array {
        $tasks = $this->listTasks($tenantId, $userId);
        $day = $dateYmd ?? date('Y-m-d');
        $spent = $this->getDailySpend($tenantId, $userId, $day);

        $eval = $this->budgetGuard->evaluateRun($estimatedCostMicro, $spent, $tenantLimits);
        $targetIndex = null;
        foreach ($tasks as $idx => $t) {
            if (($t['id'] ?? '') === $taskId) {
                $targetIndex = $idx;
                break;
            }
        }
        if ($targetIndex === null) {
            throw new DomainException('Scheduled task not found');
        }

        $now = date('Y-m-d H:i:s');
        if (! $eval['allowed']) {
            $tasks[$targetIndex]['status'] = 'circuit_broken';
            $tasks[$targetIndex]['last_run_at'] = $now;
            $tasks[$targetIndex]['last_status'] = 'blocked';
            $tasks[$targetIndex]['circuit_break_reason'] = $eval['reason_code'];
            $tasks[$targetIndex]['runs'][] = [
                'ran_at' => $now,
                'status' => 'blocked',
                'cost_micro' => 0,
                'reason_code' => $eval['reason_code'],
                'notified_channels' => $tasks[$targetIndex]['notify_channels'] ?? ['in_app'],
            ];
            $tasks[$targetIndex]['runs'] = array_slice($tasks[$targetIndex]['runs'], -20);
            $this->saveTasks($tenantId, $userId, $tasks);

            return [
                'allowed' => false,
                'reason_code' => $eval['reason_code'],
                'task' => $tasks[$targetIndex],
                'remaining_daily_micro' => $eval['remaining_daily_micro'],
            ];
        }

        $this->setDailySpend($tenantId, $userId, $day, $spent + $estimatedCostMicro);
        $tasks[$targetIndex]['last_run_at'] = $now;
        $tasks[$targetIndex]['last_status'] = 'succeeded';
        $tasks[$targetIndex]['runs'][] = [
            'ran_at' => $now,
            'status' => 'succeeded',
            'cost_micro' => $estimatedCostMicro,
            'summary' => mb_substr($resultSummary, 0, 300),
            'notified_channels' => $tasks[$targetIndex]['notify_channels'] ?? ['in_app'],
        ];
        $tasks[$targetIndex]['runs'] = array_slice($tasks[$targetIndex]['runs'], -20);
        $this->saveTasks($tenantId, $userId, $tasks);

        return [
            'allowed' => true,
            'reason_code' => null,
            'task' => $tasks[$targetIndex],
            'remaining_daily_micro' => $eval['remaining_daily_micro'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $tasks
     */
    private function saveTasks(int $tenantId, int $userId, array $tasks): void
    {
        $this->settings->set($tenantId, self::SETTING_GROUP, $this->tasksKey($userId), $tasks);
    }

    private function tasksKey(int $userId): string
    {
        return self::KEY_TASKS_PREFIX . $userId;
    }

    private function getDailySpend(int $tenantId, int $userId, string $day): int
    {
        return max(0, (int) $this->settings->get($tenantId, self::SETTING_GROUP, self::KEY_DAILY_SPEND_PREFIX . $userId . ':' . $day, 0));
    }

    private function setDailySpend(int $tenantId, int $userId, string $day, int $micro): void
    {
        $this->settings->set($tenantId, self::SETTING_GROUP, self::KEY_DAILY_SPEND_PREFIX . $userId . ':' . $day, $micro);
    }
}
