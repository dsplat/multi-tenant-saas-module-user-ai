<?php

namespace MultiTenantSaas\Modules\UserAi\Services;

use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\Infrastructure\Services\TenantSettingService;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * 租户工作台配置包导出 / 导入服务（ADR W9）
 *
 * - 支持 JSON 与 YAML 双向序列化；
 * - 导出时强制剥离一切疑似密钥字段（*_key / *_secret / *token* / *password*），保证跨环境迁移安全；
 * - 导入时校验 schema_version、合法 Pack 列表、模型分层与防密钥注入，支持 dry_run 预览变更。
 */
class TenantConfigPackService
{
    public const SCHEMA_VERSION = '1.0';

    private const SETTING_GROUP = 'user_ai';

    private const KEY_WORKBENCH = 'workbench_config';

    private const KEY_EMPLOYEE_OVERRIDES = 'digital_employee_overrides';

    private const KEY_SCHEDULED_LIMITS = 'scheduled_task_limits';

    private const FORBIDDEN_KEY_PATTERN = '/(secret|password|passwd|private_key|api_key|access_key|bearer|token)/i';

    public function __construct(
        private readonly TenantSettingService $settings,
    ) {}

    /**
     * 导出指定租户的可迁移工作台配置包（脱敏无密钥）。
     *
     * @return array<string, mixed>
     */
    public function exportPack(int $tenantId): array
    {
        $workbench = $this->settings->get($tenantId, self::SETTING_GROUP, self::KEY_WORKBENCH, [
            'enabled_packs' => [DigitalEmployeePackRegistry::PACK_CORE],
            'features' => [
                'byo_client' => false,
                'user_space' => true,
            ],
        ]);
        $overrides = $this->settings->get($tenantId, self::SETTING_GROUP, self::KEY_EMPLOYEE_OVERRIDES, []);
        $limits = $this->settings->get($tenantId, self::SETTING_GROUP, self::KEY_SCHEDULED_LIMITS, [
            'max_tasks_per_user' => 10,
            'min_interval_minutes' => 15,
            'max_runs_per_day' => 24,
        ]);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'workbench' => $this->stripSecrets(is_array($workbench) ? $workbench : []),
            'digital_employee_overrides' => $this->stripSecrets(is_array($overrides) ? $overrides : []),
            'scheduled_task_limits' => $this->stripSecrets(is_array($limits) ? $limits : []),
        ];
    }

    /**
     * 序列化配置包为 JSON 或 YAML 文本。
     *
     * @param  array<string, mixed>  $pack
     */
    public function serialize(array $pack, string $format = 'json'): string
    {
        $fmt = strtolower(trim($format));
        if ($fmt === 'yaml' || $fmt === 'yml') {
            return Yaml::dump($pack, 6, 2);
        }
        if ($fmt === 'json') {
            return (string) json_encode($pack, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        throw new DomainException("不支持的配置包格式：{$format}，仅支持 json 或 yaml");
    }

    /**
     * 解析 JSON / YAML 配置包文本为数组。
     *
     * @return array<string, mixed>
     */
    public function parse(string $raw, string $format = 'auto'): array
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw new DomainException('配置包内容不能为空');
        }

        $fmt = strtolower(trim($format));
        if ($fmt === 'json' || ($fmt === 'auto' && str_starts_with($trimmed, '{'))) {
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }
            if ($fmt === 'json') {
                throw new DomainException('JSON 配置包解析失败：'.json_last_error_msg());
            }
        }

        if ($fmt === 'yaml' || $fmt === 'yml' || $fmt === 'auto') {
            try {
                $parsed = Yaml::parse($trimmed);
            } catch (ParseException $e) {
                throw new DomainException('YAML 配置包解析失败：'.$e->getMessage());
            }
            if (! is_array($parsed)) {
                throw new DomainException('配置包根节点必须是键值对象');
            }

            return $parsed;
        }

        throw new DomainException("不支持的配置包格式：{$format}");
    }

    /**
     * 校验并导入租户配置包（dryRun=true 仅返回变更预览不落库）。
     *
     * @param  array<string, mixed>  $pack
     * @return array<string, mixed>
     */
    public function importPack(int $tenantId, array $pack, bool $dryRun = false): array
    {
        $version = (string) ($pack['schema_version'] ?? '');
        if ($version !== self::SCHEMA_VERSION) {
            throw new DomainException('不支持的配置包 schema_version：'.($version === '' ? '(empty)' : $version));
        }

        $forbiddenPaths = $this->findSecretKeys($pack);
        if ($forbiddenPaths !== []) {
            throw new DomainException('配置包禁止包含密钥或凭据字段：'.implode(', ', $forbiddenPaths));
        }

        $updatedSections = [];

        if (isset($pack['workbench'])) {
            if (! is_array($pack['workbench'])) {
                throw new DomainException('workbench 段必须为对象');
            }
            if (isset($pack['workbench']['enabled_packs'])) {
                if (! is_array($pack['workbench']['enabled_packs'])) {
                    throw new DomainException('workbench.enabled_packs 必须为数组');
                }
                foreach ($pack['workbench']['enabled_packs'] as $packName) {
                    if (! is_string($packName) || ! in_array($packName, DigitalEmployeePackRegistry::VALID_PACKS, true)) {
                        throw new DomainException('非法数字员工 Pack：'.(is_scalar($packName) ? (string) $packName : 'invalid'));
                    }
                }
            }
            $updatedSections[] = 'workbench';
        }

        $overrideCount = 0;
        if (isset($pack['digital_employee_overrides'])) {
            if (! is_array($pack['digital_employee_overrides'])) {
                throw new DomainException('digital_employee_overrides 段必须为对象');
            }
            foreach ($pack['digital_employee_overrides'] as $empId => $override) {
                if (! is_string($empId) || ! is_array($override)) {
                    throw new DomainException('digital_employee_overrides 条目格式非法');
                }
                if (isset($override['model_tier']) && ! in_array($override['model_tier'], DigitalEmployeePackRegistry::VALID_MODEL_TIERS, true)) {
                    throw new DomainException("员工 {$empId} 的 model_tier 非法");
                }
                $overrideCount++;
            }
            $updatedSections[] = 'digital_employee_overrides';
        }

        if (isset($pack['scheduled_task_limits'])) {
            if (! is_array($pack['scheduled_task_limits'])) {
                throw new DomainException('scheduled_task_limits 段必须为对象');
            }
            foreach (['max_tasks_per_user', 'min_interval_minutes', 'max_runs_per_day'] as $numKey) {
                if (isset($pack['scheduled_task_limits'][$numKey]) && (! is_numeric($pack['scheduled_task_limits'][$numKey]) || (int) $pack['scheduled_task_limits'][$numKey] < 0)) {
                    throw new DomainException("scheduled_task_limits.{$numKey} 必须为非负整数");
                }
            }
            $updatedSections[] = 'scheduled_task_limits';
        }

        if (! $dryRun) {
            if (isset($pack['workbench']) && is_array($pack['workbench'])) {
                $this->settings->set($tenantId, self::SETTING_GROUP, self::KEY_WORKBENCH, $pack['workbench']);
            }
            if (isset($pack['digital_employee_overrides']) && is_array($pack['digital_employee_overrides'])) {
                $this->settings->set($tenantId, self::SETTING_GROUP, self::KEY_EMPLOYEE_OVERRIDES, $pack['digital_employee_overrides']);
            }
            if (isset($pack['scheduled_task_limits']) && is_array($pack['scheduled_task_limits'])) {
                $this->settings->set($tenantId, self::SETTING_GROUP, self::KEY_SCHEDULED_LIMITS, $pack['scheduled_task_limits']);
            }
        }

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'dry_run' => $dryRun,
            'applied' => ! $dryRun,
            'updated_sections' => $updatedSections,
            'employee_override_count' => $overrideCount,
        ];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function stripSecrets(array $data): array
    {
        $clean = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match(self::FORBIDDEN_KEY_PATTERN, $k) === 1) {
                continue;
            }
            $clean[$k] = is_array($v) ? $this->stripSecrets($v) : $v;
        }

        return $clean;
    }

    /**
     * @param  array<mixed>  $data
     * @return list<string>
     */
    private function findSecretKeys(array $data, string $prefix = ''): array
    {
        $hits = [];
        foreach ($data as $k => $v) {
            $path = $prefix === '' ? (string) $k : "{$prefix}.{$k}";
            if (is_string($k) && preg_match(self::FORBIDDEN_KEY_PATTERN, $k) === 1) {
                $hits[] = $path;

                continue;
            }
            if (is_array($v)) {
                $hits = array_merge($hits, $this->findSecretKeys($v, $path));
            }
        }

        return $hits;
    }
}
