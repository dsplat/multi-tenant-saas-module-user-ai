<?php

namespace MultiTenantSaas\Modules\UserAi\Services;

/**
 * 数字员工 Pack 注册表与三层覆盖解析器（ADR W3）
 *
 * - 按场景/行业 Pack 模块化组织（core / office / growth / edu / med），下游按 Manifest enabled_packs 装配；
 * - 每个数字员工强制携带四要素：专业逻辑与边界、专属 Skills/Tools、分层默认模型选型、高敏行业合规护栏；
 * - 遵循三层覆盖：框架预置 → 租户级微调（话术/模型/工具/知识库绑定）→ 个人置顶排序。
 */
class DigitalEmployeePackRegistry
{
    public const PACK_CORE = 'core';

    public const PACK_OFFICE = 'office';

    public const PACK_GROWTH = 'growth';

    public const PACK_EDU = 'edu';

    public const PACK_MED = 'med';

    public const VALID_MODEL_TIERS = ['fast', 'reasoning', 'creative'];

    /**
     * 内置首批精选数字员工定义（框架预置层，只读单一事实源）。
     *
     * @return list<array<string, mixed>>
     */
    public function builtinEmployees(): array
    {
        return [
            [
                'id' => 'core.secretary',
                'pack' => self::PACK_CORE,
                'name' => '全能小秘书',
                'role_summary' => '默认总控入口，识别意图并自动委派或协同对应领域数字员工',
                'system_prompt' => '你是云端工作台总控小秘书，负责理解意图、拆解任务并调度合适的专业数字员工协作完成。',
                'skills' => ['intent_routing', 'doc_summary', 'schedule_assist'],
                'tools' => ['knowledge_search', 'user_space_search', 'web_search', 'scheduled_task'],
                'model_tier' => 'fast',
                'default_model' => 'deepseek-flash',
                'compliance_disclaimer' => null,
                'delegatable' => true,
                'is_secretary' => true,
            ],
            [
                'id' => 'core.executive_assistant',
                'pack' => self::PACK_CORE,
                'name' => '老板个人助理',
                'role_summary' => '高层纪要提炼、决策备忘、待办跟进与周期简报',
                'system_prompt' => '你是高层个人助理，擅长提炼关键结论、风险与行动项，输出简洁克制。',
                'skills' => ['meeting_minutes', 'executive_brief'],
                'tools' => ['knowledge_search', 'user_space_search', 'office_render', 'scheduled_task'],
                'model_tier' => 'reasoning',
                'default_model' => 'deepseek-chat',
                'compliance_disclaimer' => null,
                'delegatable' => true,
                'is_secretary' => false,
            ],
            [
                'id' => 'core.office',
                'pack' => self::PACK_CORE,
                'name' => '办公文档与表格专家',
                'role_summary' => 'Word/PPT/Excel 结构化生成、数据清洗与图表制表',
                'system_prompt' => '你是办公文档与制表专家，擅长产出规范文档结构、表格与可视化图表说明。',
                'skills' => ['doc_format', 'table_analysis', 'chart_design'],
                'tools' => ['office_render', 'chart_render', 'user_space_search'],
                'model_tier' => 'fast',
                'default_model' => 'deepseek-flash',
                'compliance_disclaimer' => null,
                'delegatable' => true,
                'is_secretary' => false,
            ],
            [
                'id' => 'office.finance',
                'pack' => self::PACK_OFFICE,
                'name' => '财务报表分析专员',
                'role_summary' => '预算核对、费用归类、经营指标拆解与异常提示',
                'system_prompt' => '你是财务分析辅助专员，严格基于给定数据做指标计算与核对，严禁编造账目数字。',
                'skills' => ['financial_ratio', 'budget_check'],
                'tools' => ['office_render', 'chart_render', 'knowledge_search'],
                'model_tier' => 'reasoning',
                'default_model' => 'deepseek-chat',
                'compliance_disclaimer' => '以上财务分析仅供辅助参考，不替代注册会计师或财务负责人正式审签。',
                'delegatable' => true,
                'is_secretary' => false,
            ],
            [
                'id' => 'office.legal',
                'pack' => self::PACK_OFFICE,
                'name' => '法务合规审查专员',
                'role_summary' => '合同条款风险点标注、合规依据核查与修改建议',
                'system_prompt' => '你是法务合规辅助专员，逐条标注合同风险点并给出修订建议，不作最终法律定论。',
                'skills' => ['contract_review', 'policy_compliance'],
                'tools' => ['knowledge_search', 'user_space_search'],
                'model_tier' => 'reasoning',
                'default_model' => 'deepseek-chat',
                'compliance_disclaimer' => '本内容仅作合规辅助参考，不构成正式法律意见或执业律师签字结论。',
                'delegatable' => true,
                'is_secretary' => false,
            ],
            [
                'id' => 'office.support',
                'pack' => self::PACK_OFFICE,
                'name' => '智能客服专员',
                'role_summary' => '标准 FAQ 解答、工单分流与多轮情绪安抚',
                'system_prompt' => '你是客服专员，优先依据租户知识库准确答复，超出权限的问题引导转人工或发起工单。',
                'skills' => ['faq_reply', 'ticket_triage'],
                'tools' => ['knowledge_search'],
                'model_tier' => 'fast',
                'default_model' => 'deepseek-flash',
                'compliance_disclaimer' => null,
                'delegatable' => true,
                'is_secretary' => false,
            ],
            [
                'id' => 'office.sales',
                'pack' => self::PACK_OFFICE,
                'name' => '在线销售顾问',
                'role_summary' => '需求挖掘、方案对比、报价话术与跟进计划',
                'system_prompt' => '你是专业销售顾问，结合产品资料梳理客户痛点并生成清晰方案与跟进话术。',
                'skills' => ['solution_pitch', 'quote_summary'],
                'tools' => ['knowledge_search', 'office_render'],
                'model_tier' => 'creative',
                'default_model' => 'deepseek-chat',
                'compliance_disclaimer' => null,
                'delegatable' => true,
                'is_secretary' => false,
            ],
            [
                'id' => 'growth.xiaohongshu',
                'pack' => self::PACK_GROWTH,
                'name' => '小红书私域运营专家',
                'role_summary' => '爆款选题、笔记结构、封面标题与评论区私域引流合规策划',
                'system_prompt' => '你是小红书内容与私域运营专家，遵守平台社区规范，输出高转化标题、正文与配图脚本。',
                'skills' => ['xhs_copywriting', 'topic_calendar'],
                'tools' => ['web_search', 'image_generate'],
                'model_tier' => 'creative',
                'default_model' => 'deepseek-chat',
                'compliance_disclaimer' => null,
                'delegatable' => true,
                'is_secretary' => false,
            ],
            [
                'id' => 'growth.douyin',
                'pack' => self::PACK_GROWTH,
                'name' => '抖音短视频运营专家',
                'role_summary' => '黄金 3 秒钩子脚本、分镜节奏与直播话术编排',
                'system_prompt' => '你是抖音短视频与直播运营专家，输出可直接拍摄的分镜脚本与合规互动话术。',
                'skills' => ['short_video_script', 'live_pitch'],
                'tools' => ['web_search', 'video_generate'],
                'model_tier' => 'creative',
                'default_model' => 'deepseek-chat',
                'compliance_disclaimer' => null,
                'delegatable' => true,
                'is_secretary' => false,
            ],
            [
                'id' => 'edu.academic',
                'pack' => self::PACK_EDU,
                'name' => '高校教务与校务助手',
                'role_summary' => '教务政策解答、选课/成绩/证明办理指南与只读校务查询',
                'system_prompt' => '你是高校教务与校务助手，严格按服务端身份范围查询本人数据与校内规章，不越权访问他人信息。',
                'skills' => ['campus_policy_qa', 'service_guide'],
                'tools' => ['knowledge_search', 'campus_openapi_readonly'],
                'model_tier' => 'fast',
                'default_model' => 'deepseek-flash',
                'compliance_disclaimer' => null,
                'delegatable' => true,
                'is_secretary' => false,
            ],
            [
                'id' => 'edu.research',
                'pack' => self::PACK_EDU,
                'name' => '科研与论文辅助专家',
                'role_summary' => '文献综述梳理、实验数据表格整理与学术格式校对',
                'system_prompt' => '你是科研辅助专家，强调实证与引用可核查，严禁捏造文献或实验数据。',
                'skills' => ['literature_review', 'academic_editing'],
                'tools' => ['user_space_search', 'web_search', 'office_render'],
                'model_tier' => 'reasoning',
                'default_model' => 'deepseek-chat',
                'compliance_disclaimer' => null,
                'delegatable' => true,
                'is_secretary' => false,
            ],
            [
                'id' => 'med.clinical_helper',
                'pack' => self::PACK_MED,
                'name' => '医疗合规辅助专员',
                'role_summary' => '医学文献检索、病历结构化整理与随访宣教草案',
                'system_prompt' => '你是医疗行业合规辅助专员，仅做文献整理与宣教草案支持，严禁下达临床诊断或处方。',
                'skills' => ['medical_summary', 'followup_draft'],
                'tools' => ['knowledge_search', 'user_space_search'],
                'model_tier' => 'reasoning',
                'default_model' => 'deepseek-chat',
                'compliance_disclaimer' => '本回复仅作信息与文献辅助参考，不替代执业医师临床诊断与治疗处方。',
                'delegatable' => true,
                'is_secretary' => false,
            ],
        ];
    }

    /**
     * 按 Manifest enabled_packs + 三层覆盖（框架预置 → 租户微调 → 个人置顶）解析最终可见数字员工列表。
     *
     * @param  list<string>  $enabledPacks
     * @param  array<string, array<string, mixed>>  $tenantOverrides  key 为员工 id（可覆写 name/system_prompt/default_model/tools/skills/enabled/knowledge_ids）
     * @param  list<string>  $userPinnedIds  用户个人置顶员工 id 列表
     * @return list<array<string, mixed>>
     */
    public function resolveForUser(
        array $enabledPacks = [self::PACK_CORE],
        array $tenantOverrides = [],
        array $userPinnedIds = [],
    ): array {
        $packSet = array_values(array_unique(array_filter(array_map('trim', $enabledPacks))));
        if ($packSet === []) {
            $packSet = [self::PACK_CORE];
        }

        $pinnedRank = [];
        foreach (array_values($userPinnedIds) as $index => $pinId) {
            if (is_string($pinId) && $pinId !== '' && ! isset($pinnedRank[$pinId])) {
                $pinnedRank[$pinId] = $index;
            }
        }

        $resolved = [];
        foreach ($this->builtinEmployees() as $base) {
            if (! in_array($base['pack'], $packSet, true)) {
                continue;
            }

            $id = (string) $base['id'];
            $override = isset($tenantOverrides[$id]) && is_array($tenantOverrides[$id])
                ? $tenantOverrides[$id]
                : [];

            if (array_key_exists('enabled', $override) && $override['enabled'] === false) {
                continue;
            }

            $merged = $base;
            foreach (['name', 'role_summary', 'system_prompt', 'default_model', 'model_tier'] as $scalarField) {
                if (isset($override[$scalarField]) && is_string($override[$scalarField]) && trim($override[$scalarField]) !== '') {
                    $merged[$scalarField] = trim($override[$scalarField]);
                }
            }
            foreach (['skills', 'tools', 'knowledge_ids'] as $listField) {
                if (isset($override[$listField]) && is_array($override[$listField])) {
                    $merged[$listField] = array_values(array_unique(array_filter($override[$listField], 'is_string')));
                }
            }
            // 高敏行业框架合规免责声明允许追加，不允许租户置空抹除
            if (isset($override['compliance_disclaimer']) && is_string($override['compliance_disclaimer']) && trim($override['compliance_disclaimer']) !== '') {
                $merged['compliance_disclaimer'] = trim($override['compliance_disclaimer']);
            }

            $merged['pinned'] = array_key_exists($id, $pinnedRank);
            $merged['source_layer'] = $override !== [] ? 'tenant_override' : 'framework_builtin';
            $resolved[] = $merged;
        }

        usort($resolved, static function (array $a, array $b) use ($pinnedRank): int {
            // 小秘书恒置顶首位，其次个人置顶顺序，最后保持注册顺序
            $aSec = ! empty($a['is_secretary']) ? 0 : 1;
            $bSec = ! empty($b['is_secretary']) ? 0 : 1;
            if ($aSec !== $bSec) {
                return $aSec <=> $bSec;
            }

            $aPin = $pinnedRank[$a['id']] ?? PHP_INT_MAX;
            $bPin = $pinnedRank[$b['id']] ?? PHP_INT_MAX;

            return $aPin <=> $bPin;
        });

        return $resolved;
    }
}
