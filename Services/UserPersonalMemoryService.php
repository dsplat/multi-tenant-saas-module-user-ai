<?php

namespace MultiTenantSaas\Modules\UserAi\Services;

use MultiTenantSaas\Modules\Infrastructure\Services\TenantSettingService;

/**
 * 透明可控的用户个人偏好记忆服务（ADR W6）
 *
 * - 全部存储于框架侧，按 tenant_id + user_id 强隔离，绝不进网关；
 * - 强制对用户透明可见、可逐条编辑/删除、可一键清空（高校/医疗隐私红线）。
 */
class UserPersonalMemoryService
{
    public const SETTING_GROUP = 'user_ai';

    public const KEY_PREFIX = 'personal_memory:';

    public const MAX_NOTES = 30;

    public function __construct(
        private readonly TenantSettingService $settings,
    ) {}

    /**
     * @return array{
     *   preferred_name: string,
     *   preferred_tone: string,
     *   preferred_format: string,
     *   role_context: string,
     *   notes: list<array{id: string, content: string, updated_at: string}>
     * }
     */
    public function get(int $tenantId, int $userId): array
    {
        $raw = $this->settings->get($tenantId, self::SETTING_GROUP, $this->key($userId), null);
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = json_last_error() === JSON_ERROR_NONE && is_array($decoded) ? $decoded : [];
        }

        $data = is_array($raw) ? $raw : [];
        $notes = [];
        if (isset($data['notes']) && is_array($data['notes'])) {
            foreach ($data['notes'] as $note) {
                if (is_array($note) && ! empty($note['id']) && ! empty($note['content'])) {
                    $notes[] = [
                        'id' => (string) $note['id'],
                        'content' => (string) $note['content'],
                        'updated_at' => (string) ($note['updated_at'] ?? ''),
                    ];
                }
            }
        }

        return [
            'preferred_name' => is_string($data['preferred_name'] ?? null) ? trim($data['preferred_name']) : '',
            'preferred_tone' => is_string($data['preferred_tone'] ?? null) ? trim($data['preferred_tone']) : '',
            'preferred_format' => is_string($data['preferred_format'] ?? null) ? trim($data['preferred_format']) : '',
            'role_context' => is_string($data['role_context'] ?? null) ? trim($data['role_context']) : '',
            'notes' => array_slice($notes, 0, self::MAX_NOTES),
        ];
    }

    /**
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    public function updateProfile(int $tenantId, int $userId, array $patch): array
    {
        $current = $this->get($tenantId, $userId);
        foreach (['preferred_name', 'preferred_tone', 'preferred_format', 'role_context'] as $field) {
            if (array_key_exists($field, $patch) && is_string($patch[$field])) {
                $current[$field] = mb_substr(trim($patch[$field]), 0, 200);
            }
        }

        $this->persist($tenantId, $userId, $current);

        return $current;
    }

    /**
     * @return array<string, mixed>
     */
    public function addNote(int $tenantId, int $userId, string $content): array
    {
        $clean = mb_substr(trim($content), 0, 300);
        $current = $this->get($tenantId, $userId);
        if ($clean === '') {
            return $current;
        }

        $current['notes'][] = [
            'id' => 'mem_' . bin2hex(random_bytes(6)),
            'content' => $clean,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if (count($current['notes']) > self::MAX_NOTES) {
            $current['notes'] = array_slice($current['notes'], -self::MAX_NOTES);
        }

        $this->persist($tenantId, $userId, $current);

        return $current;
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteNote(int $tenantId, int $userId, string $noteId): array
    {
        $current = $this->get($tenantId, $userId);
        $current['notes'] = array_values(array_filter(
            $current['notes'],
            static fn (array $item): bool => $item['id'] !== $noteId,
        ));

        $this->persist($tenantId, $userId, $current);

        return $current;
    }

    /**
     * 一键清空全部个人偏好与记忆条目。
     *
     * @return array<string, mixed>
     */
    public function clearAll(int $tenantId, int $userId): array
    {
        $empty = [
            'preferred_name' => '',
            'preferred_tone' => '',
            'preferred_format' => '',
            'role_context' => '',
            'notes' => [],
        ];
        $this->persist($tenantId, $userId, $empty);

        return $empty;
    }

    /**
     * 生成可安全注入对话 System Prompt 的有界偏好摘要。
     */
    public function toPromptContext(int $tenantId, int $userId): string
    {
        $mem = $this->get($tenantId, $userId);
        $lines = [];
        if ($mem['preferred_name'] !== '') {
            $lines[] = "称呼用户：{$mem['preferred_name']}";
        }
        if ($mem['role_context'] !== '') {
            $lines[] = "用户背景：{$mem['role_context']}";
        }
        if ($mem['preferred_tone'] !== '') {
            $lines[] = "偏好风格：{$mem['preferred_tone']}";
        }
        if ($mem['preferred_format'] !== '') {
            $lines[] = "常用格式：{$mem['preferred_format']}";
        }
        foreach ($mem['notes'] as $note) {
            $lines[] = '- ' . $note['content'];
        }

        return $lines === [] ? '' : "【用户个人偏好（用户可见可清空）】
" . implode("
", $lines);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function persist(int $tenantId, int $userId, array $data): void
    {
        $this->settings->set($tenantId, self::SETTING_GROUP, $this->key($userId), $data);
    }

    private function key(int $userId): string
    {
        return self::KEY_PREFIX . $userId;
    }
}
