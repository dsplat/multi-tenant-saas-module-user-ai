<?php

namespace MultiTenantSaas\Modules\UserAi\Services;

use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\Infrastructure\Services\TenantSettingService;

/**
 * HITL（人机确认门）操作确认决策服务（ADR W6）
 *
 * - 仅允许发起该操作的本人（tenant_id + user_id）对 L1 写操作 / L2 高风险动作提交确认或取消；
 * - 防重放：同一 action_id 决议落盘后不可重复改写；
 * - 全量留痕（action_id / tool_name / risk_level / decision / decided_at），对接审计链。
 */
class UserHitlConfirmationService
{
    public const SETTING_GROUP = 'user_ai';

    public const KEY_PREFIX = 'hitl_decisions:';

    public const DECISION_APPROVED = 'approved';

    public const DECISION_REJECTED = 'rejected';

    public function __construct(
        private readonly TenantSettingService $settings,
    ) {}

    /**
     * 提交一次 HITL 人工确认/取消决议。
     *
     * @return array{
     *   action_id: string,
     *   tenant_id: int,
     *   user_id: int,
     *   tool_name: string,
     *   risk_level: string,
     *   decision: string,
     *   note: string,
     *   decided_at: string
     * }
     */
    public function decide(
        int $tenantId,
        int $userId,
        string $actionId,
        string $decision,
        string $toolName = '',
        string $riskLevel = 'L1',
        string $note = '',
    ): array {
        $cleanId = trim($actionId);
        if ($cleanId === '') {
            throw new DomainException('HITL action_id is required');
        }
        if (! in_array($decision, [self::DECISION_APPROVED, self::DECISION_REJECTED], true)) {
            throw new DomainException('Invalid HITL decision');
        }

        $decisions = $this->loadForUser($tenantId, $userId);
        if (isset($decisions[$cleanId])) {
            throw new DomainException('HITL action has already been decided');
        }

        $record = [
            'action_id' => $cleanId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'tool_name' => mb_substr(trim($toolName), 0, 100),
            'risk_level' => in_array($riskLevel, ['L1', 'L2'], true) ? $riskLevel : 'L1',
            'decision' => $decision,
            'note' => mb_substr(trim($note), 0, 300),
            'decided_at' => date('Y-m-d H:i:s'),
        ];

        $decisions[$cleanId] = $record;
        // 保留最近 100 条决议记录
        if (count($decisions) > 100) {
            $decisions = array_slice($decisions, -100, null, true);
        }

        $this->settings->set($tenantId, self::SETTING_GROUP, $this->key($userId), $decisions);

        return $record;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDecision(int $tenantId, int $userId, string $actionId): ?array
    {
        $decisions = $this->loadForUser($tenantId, $userId);

        return $decisions[trim($actionId)] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadForUser(int $tenantId, int $userId): array
    {
        $raw = $this->settings->get($tenantId, self::SETTING_GROUP, $this->key($userId), []);
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = json_last_error() === JSON_ERROR_NONE && is_array($decoded) ? $decoded : [];
        }

        return is_array($raw) ? $raw : [];
    }

    private function key(int $userId): string
    {
        return self::KEY_PREFIX.$userId;
    }
}
