<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\UserAi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MultiTenantSaas\Exceptions\DomainException;
use MultiTenantSaas\Exceptions\ServiceUnavailableException;
use MultiTenantSaas\Http\Controllers\BaseController;
use MultiTenantSaas\Modules\UserAi\Services\UserAiMediaQuotaException;
use MultiTenantSaas\Modules\UserAi\Services\UserAiMediaService;
use Throwable;

/**
 * C 端附件提取 / ASR（媒体治理入口）
 *
 * 两个端点均挂 EnsureExternalActor + throttle:user-ai-media；文件/音频不落盘，
 * 计量/配额/审计由 UserAiMediaService 统一处理。
 */
class UserAiMediaController extends BaseController
{
    private const IMAGE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'bmp'];

    private const DOCUMENT_EXTENSIONS = [
        'txt', 'md', 'csv', 'json', 'xml', 'html', 'log',
        'xlsx', 'xls', 'ods', 'docx', 'doc', 'pdf',
    ];

    private const AUDIO_EXTENSIONS = ['webm', 'mp3', 'm4a', 'mp4', 'wav', 'ogg', 'oga', 'aac', 'flac'];

    public function __construct(private readonly UserAiMediaService $media) {}

    public function extract(Request $request): JsonResponse
    {
        $file = $request->file('file');
        if ($file === null) {
            return $this->error('请上传文件', 422, 'attachment_missing');
        }

        $maxMb = max(1, (int) config('user-ai.media.attachment_max_mb', 10));
        if ((int) $file->getSize() > $maxMb * 1024 * 1024) {
            return $this->error("文件超过 {$maxMb}MB 上限，请压缩或拆分后重新上传", 413, 'payload_too_large');
        }

        if (! $this->isSupportedDocument($file)) {
            return $this->error('不支持的文件类型，请上传 md/txt/csv/docx/xlsx/pdf 或图片', 415, 'unsupported_media_type');
        }

        if ($this->isImage($file) && ! (bool) config('user-ai.media.ocr_enabled', false)) {
            return $this->error('图片识别未启用，请改传文档类文件', 422, 'ocr_disabled');
        }

        try {
            $result = $this->media->extractAttachment($file);
        } catch (UserAiMediaQuotaException $e) {
            return $this->error($e->getMessage(), 402, 'media_quota_exceeded');
        } catch (ServiceUnavailableException $e) {
            return $this->error($e->getMessage(), 503, 'media_unavailable');
        } catch (DomainException $e) {
            return $this->error($e->getMessage(), $e->getStatusCode(), 'attachment_invalid');
        } catch (Throwable $e) {
            Log::warning('UserAi media extract failed', ['error' => $e->getMessage()]);

            return $this->error('文件内容提取失败，请重试', 503, 'media_unavailable');
        }

        return response()->json(['success' => true, 'data' => $result]);
    }

    public function transcribe(Request $request): JsonResponse
    {
        $file = $request->file('audio');
        if ($file === null) {
            return $this->error('请上传音频', 422, 'audio_missing');
        }

        $maxMb = max(1, (int) config('ai.asr.max_mb', 10));
        if ((int) $file->getSize() > $maxMb * 1024 * 1024) {
            return $this->error("音频超过 {$maxMb}MB 上限，请缩短录音后重试", 413, 'payload_too_large');
        }

        if (! in_array(strtolower((string) $file->getClientOriginalExtension()), self::AUDIO_EXTENSIONS, true)) {
            return $this->error('不支持的音频格式，请使用 webm/mp3/m4a/wav 等常见格式', 415, 'unsupported_media_type');
        }

        try {
            $result = $this->media->transcribe($file);
        } catch (UserAiMediaQuotaException $e) {
            return $this->error($e->getMessage(), 402, 'media_quota_exceeded');
        } catch (ServiceUnavailableException $e) {
            return $this->error($e->getMessage(), 503, 'asr_unavailable');
        } catch (DomainException $e) {
            return $this->error($e->getMessage(), $e->getStatusCode(), 'asr_failed');
        } catch (Throwable $e) {
            Log::warning('UserAi media transcribe failed', ['error' => $e->getMessage()]);

            return $this->error('语音转写失败，请重试', 503, 'asr_unavailable');
        }

        return response()->json(['success' => true, 'data' => $result]);
    }

    private function isSupportedDocument(mixed $file): bool
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());

        return in_array($extension, self::DOCUMENT_EXTENSIONS, true)
            || in_array($extension, self::IMAGE_EXTENSIONS, true)
            || str_starts_with((string) $file->getMimeType(), 'image/');
    }

    private function isImage(mixed $file): bool
    {
        $extension = strtolower((string) $file->getClientOriginalExtension());

        return in_array($extension, self::IMAGE_EXTENSIONS, true)
            || str_starts_with((string) $file->getMimeType(), 'image/');
    }

    private function error(string $message, int $status, string $code): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'code' => $code,
        ], $status);
    }
}
