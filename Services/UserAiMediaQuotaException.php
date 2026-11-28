<?php

declare(strict_types=1);

namespace MultiTenantSaas\Modules\UserAi\Services;

use MultiTenantSaas\Exceptions\DomainException;

/**
 * C 端媒体配额/预算不足 → 402（与文本 ask/stream 同口径）
 */
class UserAiMediaQuotaException extends DomainException
{
    protected int $statusCode = 402;
}
