<?php

namespace MultiTenantSaas\Modules\UserAi\Services;

use MultiTenantSaas\Modules\Infrastructure\Services\TenantSettingService;

/**
 * 数字员工工作台编排与三层配置持久化服务（ADR W2 / W3）
 *
 * - 租户启用的 Pack：租户设置 front/workbench_enabled_packs 优先 → 平台默认 → ['core']；
 * - 租户级微调：存 tenant_settings(group=user_ai, key=employee_overrides)；
 * - 个人置顶：存 tenant_settings(group=user_ai, key=user_pinned_employees:{userId})；
 * - 自动聚合当前用户可见的全部 Skills 与 Tools 供工作台左侧栏渲染。
 */
class DigitalEmployeeWorkspaceService
{
    public const SETTING_GROUP = 'user_ai';

    public const KEY_OVERRIDES = 'employee_overrides';

    public const KEY_USER_PINS_PREFIX = 'user_pinned_employees:';

    public function __construct(
        private readonly TenantSettingService $settings,
        private readonly DigitalEmployeePackRegistry $registry = new DigitalEmployeePackRegistry,
    ) {}

    /**
     * 获取当前用户在工作台可见的数字员工、可用 Skills 与可用 Tools。
     *
     * @param  list<string>|null  $overridePacks
     * @return array{
     *   enabled_packs: list<string>,
     *   employees: list<array<string, mixed>>,
     *   skills: list<string>,
     *   tools: list<string>,
     *   pinned_ids: list<string>
     * }
     */
    public function listForUser(int $tenantId, ?int $userId = null, ?array $overridePacks = null): array
    {
        $enabledPacks = $overridePacks !== null
            ? $this->normalizeList($overridePacks, [DigitalEmployeePackRegistry::PACK_CORE])
            : $this->resolveEnabledPacks($tenantId);

        $tenantOverrides = $this->getTenantOverrides($tenantId);
        $pinnedIds = $userId !== null && $userId > 0 ? $this->getUserPins($tenantId, $userId) : [];

        $employees = $this->registry->resolveForUser($enabledPacks, $tenantOverrides, $pinnedIds);

        $skills = [];
        $tools = [];
        foreach ($employees as $emp) {
            foreach ((array) ($emp['skills'] ?? []) as $skill) {
                if (is_string($skill) && $skill !== '' && ! in_array($skill, $skills, true)) {
                    $skills[] = $skill;
                }
            }
            foreach ((array) ($emp['tools'] ?? []) as $tool) {
                if (is_string($tool) && $tool !== '' && ! in_array($tool, $tools, true)) {
                    $tools[] = $tool;
                }
            }
        }

        return [
            'enabled_packs' => $enabledPacks,
            'employees' => $employees,
            'skills' => $skills,
            'tools' => $tools,
            'pinned_ids' => $pinnedIds,
        ];
    }

    /**
     * 租户管理员保存对指定数字员工的微调覆盖。
     *
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    public function saveTenantOverride(int $tenantId, string $employeeId, array $patch): array
    {
        $id = trim($employeeId);
        $overrides = $this->getTenantOverrides($tenantId);
        $current = isset($overrides[$id]) && is_array($overrides[$id]) ? $overrides[$id] : [];

        $allowedScalar = ['name', 'role_summary', 'system_prompt', 'default_model', 'model_tier', 'compliance_disclaimer'];
        foreach ($allowedScalar as $field) {
            if (array_key_exists($field, $patch) && is_string($patch[$field])) {
                $val = trim($patch[$field]);
                if ($val !== '') {
                    $current[$field] = $val;
                }
            }
        }

        if (array_key_exists('enabled', $patch)) {
            $current['enabled'] = (bool) $patch['enabled'];
        }

        foreach (['skills', 'tools', 'knowledge_ids'] as $listField) {
            if (array_key_exists($listField, $patch) && is_array($patch[$listField])) {
                $current[$listField] = $this->normalizeList($patch[$listField], []);
            }
        }

        $overrides[$id] = $current;
        $this->settings->set($tenantId, self::SETTING_GROUP, self::KEY_OVERRIDES, $overrides);

        return $current;
    }

    /**
     * 保存当前用户的个人置顶数字员工列表（最多 10 个，去重）。
     *
     * @param  list<string>  $pinnedIds
     * @return list<string>
     */
    public function saveUserPins(int $tenantId, int $userId, array $pinnedIds): array
    {
        $clean = array_slice($this->normalizeList($pinnedIds, []), 0, 10);
        $this->settings->set($tenantId, self::SETTING_GROUP, self::KEY_USER_PINS_PREFIX . $userId, $clean);

        return $clean;
    }

    /**
     * @return list<string>
     */
    public function resolveEnabledPacks(int $tenantId): array
    {
        $raw = $this->settings->get($tenantId, 'front', 'workbench_enabled_packs', null);
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $raw = $decoded;
            }
        }

        if (is_array($raw) && $raw !== []) {
            return $this->normalizeList($raw, [DigitalEmployeePackRegistry::PACK_CORE]);
        }

        $platform = config('domain.front_defaults.workbench.enabled_packs', [DigitalEmployeePackRegistry::PACK_CORE]);

        return $this->normalizeList(is_array($platform) ? $platform : [], [DigitalEmployeePackRegistry::PACK_CORE]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function getTenantOverrides(int $tenantId): array
    {
        $raw = $this->settings->get($tenantId, self::SETTING_GROUP, self::KEY_OVERRIDES, []);
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = json_last_error() === JSON_ERROR_NONE && is_array($decoded) ? $decoded : [];
        }

        return is_array($raw) ? $raw : [];
    }

    /**
     * @return list<string>
     */
    public function getUserPins(int $tenantId, int $userId): array
    {
        $raw = $this->settings->get($tenantId, self::SETTING_GROUP, self::KEY_USER_PINS_PREFIX . $userId, []);
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = json_last_error() === JSON_ERROR_NONE && is_array($decoded) ? $decoded : [];
        }

        return $this->normalizeList(is_array($raw) ? $raw : [], []);
    }

    /**
     * @param  array<mixed>  $values
     * @param  list<string>  $fallback
     * @return list<string>
     */
    private function normalizeList(array $values, array $fallback): array
    {
        $out = [];
        foreach ($values as $item) {
            if (is_string($item) && trim($item) !== '' && ! in_array(trim($item), $out, true)) {
                $out[] = trim($item);
            }
        }

        return $out !== [] ? $out : $fallback;
    }
}
