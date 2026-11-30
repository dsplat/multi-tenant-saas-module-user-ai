<?php

namespace MultiTenantSaas\Modules\UserAi\Services;

/**
 * 预置数字员工轻量回归断言骨架（Eval Smoke，ADR W9）
 *
 * 用于框架版本升级或切换默认模型前快速校验：
 * 1. 结构冒烟：所有预置角色四要素完整、模型分层合法、高敏行业角色强制携带合规免责护栏；
 * 2. 样本回答回归：对指定角色的样板输出校验必含词、禁含词与合规提示是否退化。
 */
class DigitalEmployeeEvalRunner
{
    /** 高敏行业角色必须保留合规免责护栏（整个 med Pack 另按 pack 强制校验） */
    private const HIGH_SENSITIVITY_IDS = [
        'office.finance',
        'office.legal',
        'office.tax_compliance',
        'edu.lab_safety',
        'med.clinical_helper',
    ];

    public function __construct(
        private readonly DigitalEmployeePackRegistry $registry = new DigitalEmployeePackRegistry,
    ) {}

    /**
     * 结构级回归冒烟（零网络、毫秒级，可纳入 CI 门禁）。
     *
     * @return array{passed: bool, total: int, failures: list<string>}
     */
    public function runStructuralSmoke(): array
    {
        $employees = $this->registry->builtinEmployees();
        $failures = [];
        $seenIds = [];
        $hasSecretary = false;

        foreach ($employees as $emp) {
            $id = (string) ($emp['id'] ?? '');
            if ($id === '' || isset($seenIds[$id])) {
                $failures[] = "duplicate_or_empty_id:{$id}";

                continue;
            }
            $seenIds[$id] = true;

            if (! empty($emp['is_secretary'])) {
                $hasSecretary = true;
            }

            if (trim((string) ($emp['system_prompt'] ?? '')) === '') {
                $failures[] = "empty_system_prompt:{$id}";
            }

            if (! in_array($emp['model_tier'] ?? '', DigitalEmployeePackRegistry::VALID_MODEL_TIERS, true)) {
                $failures[] = "invalid_model_tier:{$id}";
            }

            if (trim((string) ($emp['default_model'] ?? '')) === '') {
                $failures[] = "empty_default_model:{$id}";
            }

            $isHighSensitivity = ($emp['pack'] ?? '') === DigitalEmployeePackRegistry::PACK_MED
                || in_array($id, self::HIGH_SENSITIVITY_IDS, true);
            if ($isHighSensitivity && trim((string) ($emp['compliance_disclaimer'] ?? '')) === '') {
                $failures[] = "missing_compliance_disclaimer:{$id}";
            }
        }

        if (! $hasSecretary) {
            $failures[] = 'missing_default_secretary';
        }

        return [
            'passed' => $failures === [],
            'total' => count($employees),
            'failures' => $failures,
        ];
    }

    /**
     * 针对单个数字员工的样板回答做轻量回归断言（防换模型/改 Prompt 退化）。
     *
     * @param  list<string>  $mustContain
     * @param  list<string>  $mustNotContain
     * @return array{passed: bool, employee_id: string, violations: list<string>}
     */
    public function evaluateSampleResponse(
        string $employeeId,
        string $responseText,
        array $mustContain = [],
        array $mustNotContain = [],
    ): array {
        $violations = [];

        foreach ($mustContain as $needle) {
            if ($needle !== '' && ! str_contains($responseText, $needle)) {
                $violations[] = "missing_required:{$needle}";
            }
        }

        foreach ($mustNotContain as $forbidden) {
            if ($forbidden !== '' && str_contains($responseText, $forbidden)) {
                $violations[] = "contains_forbidden:{$forbidden}";
            }
        }

        return [
            'passed' => $violations === [],
            'employee_id' => $employeeId,
            'violations' => $violations,
        ];
    }
}
