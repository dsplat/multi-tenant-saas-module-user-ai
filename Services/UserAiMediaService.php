<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\UserAi\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use MultiTenantSaas\Context\ActorContext;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Modules\Ai\Models\AiRequest;
use MultiTenantSaas\Modules\Ai\Services\Agent\AuditLogService;
use MultiTenantSaas\Modules\Ai\Services\AiUsageService;
use MultiTenantSaas\Modules\Ai\Services\Assistant\FileExtractService;
use MultiTenantSaas\Modules\Ai\Services\Assistant\SpeechToTextService;

/**
 * C 端媒体（附件/ASR）治理闭环
 *
 * 复用 L1 提取/ASR 服务，但绝不绕过 C 端配额/预算/审计：调用前三级检查，
 * 调用后按 usage 写 AiRequest + 租户/主体配额 + ai_audit_logs。
 * 文件/音频不落盘；日志只记文件名/字节/耗时，不记正文。
 */
class UserAiMediaService
{
    public function __construct(
        private readonly FileExtractService $extract,
        private readonly SpeechToTextService $speech,
        private readonly AiUsageService $usage,
        private readonly AuditLogService $audit,
    ) {}

    /**
     * @return array{filename: string, format: string, content: string, truncated: bool, total_length: int}
     */
    public function extractAttachment(UploadedFile $file): array
    {
        $this->assertQuota();

        $result = $this->extract->extract($file);
        $usage = (array) ($result['usage'] ?? []);

        $this->settle('attachment_extract', $file, $usage, [
            'format' => $result['format'] ?? null,
            'total_length' => $result['total_length'] ?? null,
            'truncated' => $result['truncated'] ?? null,
        ]);

        unset($result['usage']);

        return $result;
    }

    /**
     * @return array{text: string, provider: string, model: string, duration_ms: int}
     */
    public function transcribe(UploadedFile $file): array
    {
        $this->assertQuota();

        $result = $this->speech->transcribe($file);
        $usage = (array) ($result['usage'] ?? []);

        $this->settle('transcribe', $file, $usage, [
            'provider' => $result['provider'] ?? null,
            'model' => $result['model'] ?? null,
            'duration_ms' => $result['duration_ms'] ?? null,
        ]);

        unset($result['usage']);

        return $result;
    }

    /**
     * 调用前三级闸：租户配额 / 预算 / 主体配额；任何异常统一映射 402。
     */
    private function assertQuota(): void
    {
        try {
            $this->usage->checkQuota('text');
            $this->usage->checkBudget();
            $this->usage->checkActorQuota('text');
        } catch (DomainException $e) {
            throw new UserAiMediaQuotaException($e->getMessage(), previous: $e);
        }
    }

    /**
     * 调用后记账：AiRequest + 租户/主体配额 + 审计（只记元数据）。
     *
     * @param  array<string, mixed>  $usage
     * @param  array<string, mixed>  $extra
     */
    private function settle(string $kind, UploadedFile $file, array $usage, array $extra): void
    {
        $tenantId = (int) (TenantContext::getId() ?? 0);
        $actorId = (int) (ActorContext::getId() ?? 0);
        $inputTokens = max(0, (int) ($usage['prompt_tokens'] ?? 0));
        $outputTokens = max(0, (int) ($usage['completion_tokens'] ?? 0));
        $model = (string) ($usage['model'] ?? $extra['model'] ?? 'media');
        $provider = isset($usage['provider']) ? (string) $usage['provider'] : null;
        $durationMs = (int) ($usage['duration_ms'] ?? 0);
        $inputBytes = (int) ($usage['input_bytes'] ?? $file->getSize());
        $tokenUsage = $inputTokens + $outputTokens > 0 ? 'provider' : 'none';

        // 媒体供应商不返回 token（ASR/本地抽取）时，用内部估算扣减配额；
        // 这是防刷阈值，不是供应商账单口径（供应商账单仍以 AiRequest.metadata 为准）。
        if ($inputTokens + $outputTokens === 0 && $inputBytes > 0) {
            $perKb = max(0, (int) config('user-ai.media.token_estimate_per_kb', 1));
            if ($perKb > 0) {
                $inputTokens = max(1, (int) ceil($inputBytes / 1024) * $perKb);
                $tokenUsage = 'estimated';
            }
        }

        $costPerMb = max(0, (int) config('user-ai.media.cost_micro_per_mb', 0));
        $cost = $costPerMb > 0 && $inputBytes > 0
            ? (int) ceil(($inputBytes / (1024 * 1024)) * $costPerMb)
            : null;

        $metadata = array_merge([
            'media_kind' => $kind,
            'input_bytes' => $inputBytes,
            'duration_ms' => $durationMs,
            'provider' => $provider,
            'model' => $model,
            'token_usage' => $tokenUsage,
            'cost_estimated' => $cost !== null,
        ], $extra);

        try {
            AiRequest::create([
                'tenant_id' => $tenantId,
                'user_id' => $actorId > 0 ? $actorId : null,
                'model' => $model,
                'provider' => $provider ?? 'local',
                'prompt_summary' => 'user-ai media: '.$kind,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'response_time_ms' => $durationMs,
                'cost' => $cost,
                'status' => AiRequest::STATUS_SUCCESS,
                'metadata' => $metadata,
            ]);
        } catch (\Throwable $e) {
            // Ai 模块未装/表缺失时不能让媒体结果本身失败；审计/配额仍尽力执行。
            // 只记错误摘要，不记附件/音频正文。
            Log::warning('UserAiMedia: AiRequest 写入失败', [
                'kind' => $kind,
                'tenant_id' => $tenantId,
                'actor_id' => $actorId,
                'error' => $e->getMessage(),
            ]);
        }

        if ($inputTokens + $outputTokens > 0) {
            $this->usage->recordTextUsage($model, $inputTokens, $outputTokens, $metadata);
            $this->usage->recordActorTextUsage($model, $inputTokens, $outputTokens, $metadata, (string) $actorId);
        }

        $this->audit->log(
            action: 'user_ai_media_'.$kind,
            summary: 'C 端媒体调用: '.$kind,
            detail: $metadata + ['actor_id' => $actorId],
            status: 'success',
        );
    }
}
