<?php

namespace MultiTenantSaas\Modules\UserAi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MultiTenantSaas\Context\TenantContext;
use MultiTenantSaas\Modules\UserAi\Services\TenantConfigPackService;

/**
 * 租户管理端：工作台配置包 JSON/YAML 导出与导入（ADR W9）
 */
class TenantConfigPackController
{
    public function __construct(
        private readonly TenantConfigPackService $service,
    ) {}

    public function export(Request $request): JsonResponse
    {
        $tenantId = TenantContext::getId();
        if ($tenantId === null) {
            return response()->json(['message' => '缺少租户上下文'], 400);
        }

        $format = strtolower((string) $request->query('format', 'json'));
        $pack = $this->service->exportPack($tenantId);
        $content = $this->service->serialize($pack, $format);

        return response()->json([
            'data' => [
                'format' => $format === 'yml' ? 'yaml' : $format,
                'content' => $content,
                'pack' => $pack,
            ],
        ]);
    }

    public function import(Request $request): JsonResponse
    {
        $tenantId = TenantContext::getId();
        if ($tenantId === null) {
            return response()->json(['message' => '缺少租户上下文'], 400);
        }

        $dryRun = (bool) $request->boolean('dry_run', false);
        $pack = $request->input('pack');

        if (! is_array($pack)) {
            $raw = (string) $request->input('content', '');
            $format = (string) $request->input('format', 'auto');
            $pack = $this->service->parse($raw, $format);
        }

        $result = $this->service->importPack($tenantId, $pack, $dryRun);

        return response()->json(['data' => $result]);
    }
}
