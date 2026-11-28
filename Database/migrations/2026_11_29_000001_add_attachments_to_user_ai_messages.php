<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C 端消息附件元数据（Protocol v1，评审 P0-7）
 *
 * 只存文件名/格式/摘要/截断文本引用；content 仍是用户输入正文。
 * 增量迁移、nullable、无回填；不复用 tool_calls/sources（语义不同）。
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_ai_messages') || Schema::hasColumn('user_ai_messages', 'attachments')) {
            return;
        }

        Schema::table('user_ai_messages', function (Blueprint $table): void {
            $table->json('attachments')->nullable()->after('sources');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('user_ai_messages') && Schema::hasColumn('user_ai_messages', 'attachments')) {
            Schema::table('user_ai_messages', function (Blueprint $table): void {
                $table->dropColumn('attachments');
            });
        }
    }
};
