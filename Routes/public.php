<?php

use Illuminate\Support\Facades\Route;
use MultiTenantSaas\Modules\AiStreaming\Http\Middleware\VerifyStreamingServiceToken;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiCapabilitiesController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiConversationController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiEmployeeController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiHitlController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiMediaController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiMemoryController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiScheduledTaskController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiStreamMessageController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiStreamResolveController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiStreamToolController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiStreamUsageController;
use MultiTenantSaas\Modules\UserAi\Http\Controllers\UserAiUsageController;
use MultiTenantSaas\Modules\UserAi\Http\Middleware\EnsureExternalActor;
use MultiTenantSaas\Modules\UserAi\Http\Middleware\EnsureExternalStreamActor;

/*
|--------------------------------------------------------------------------
| User AI Public Routes
|--------------------------------------------------------------------------
|
| 公开路由（入口闸内强制认证和有效租户成员校验），供外部主体（学生 / 家长 / 访客）提问。
|
| 基类 ModuleServiceProvider::loadModuleRoutes() 对 public.php 的处理：
|   前缀 api/v1，仅挂 `api` 中间件（无 auth / 无 tenant.identify）。
| 因此以下两项必须在此显式声明：
|
|   throttle:user-ai      —— 限流器在 UserAiServiceProvider::bootModule 注册，
|                            速率读 config('user-ai.throttle.per_minute')。
|                            公开 AI 接口有真实 LLM/RAG 成本，漏了等于无限制烧钱。
|   EnsureExternalActor   —— 外部主体入口闸：解析租户 + 租户级模块门控 +
|                            **设置 ActorContext**（暴露层闸门的前提）+ 结束清理。
|
| ⚠ 新增任何公开路由都必须带 EnsureExternalActor。忘记挂载会让该路由上的
|   工具调用绕过暴露层闸门（ActorContext 未设置 → 闸门跳过）。UserAiWiringTest
|   会对此断言并失败。
|
*/

Route::get('/user-ai/capabilities', UserAiCapabilitiesController::class)
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);

Route::post('/user-ai/ask', [UserAiController::class, 'ask'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);

/*
| C 端媒体（附件/ASR）：媒体专用限流（tenant+actor），不占普通问答桶。
| 文件/音频不落盘；计量/配额/审计由 UserAiMediaService 统一处理。
*/
Route::post('/user-ai/attachments/extract', [UserAiMediaController::class, 'extract'])
    ->middleware([EnsureExternalActor::class, 'throttle:user-ai-media']);

Route::post('/user-ai/transcribe', [UserAiMediaController::class, 'transcribe'])
    ->middleware([EnsureExternalActor::class, 'throttle:user-ai-media']);

/*
|--------------------------------------------------------------------------
| C 端会话（F4：独立会话表，不复用 operator conversations）
|--------------------------------------------------------------------------
|
| 归属只由服务端身份判定（租户经 EnsureExternalActor，主体经已装载身份）；
| 请求体里的 user_id 不参与。他人 / 不存在的 conversation_id 统一 404。
|
*/
Route::get('/user-ai/conversations', [UserAiConversationController::class, 'index'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);

Route::get('/user-ai/conversations/{id}', [UserAiConversationController::class, 'show'])
    ->whereNumber('id')
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);

Route::delete('/user-ai/conversations/{id}', [UserAiConversationController::class, 'destroy'])
    ->whereNumber('id')
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);

/*
|--------------------------------------------------------------------------
| User AI 流式契约（Node SSE 引擎回调）
|--------------------------------------------------------------------------
|
| BL-030e「外部真·流式」：H5 C 端浏览器打 Node `/ai-stream/chat`（scope=user），
| Node 再回调以下三个端点完成鉴权/护栏/记账——拓扑与 operator 流式一致，但 PHP
| 侧走 UserAi 而非 operator AiStreaming：
|
|   为什么不放 AiStreaming/Routes/api.php：那组继承 auth:sanctum（见基类
|   ModuleServiceProvider），C 端身份和成员归属在 ExternalTenantAccess 统一校验；公开契约端点必须落本模块
|   public.php（仅 `api` 中间件）。
|
| 三个端点均挂 EnsureExternalStreamActor：按 X-Tenant-ID 解析租户 + user-ai
|   模块门控 + 设置 ActorContext（暴露层闸门前提）+ 结束清理。
| 限流走 throttle:user-ai-stream：Node→PHP 是 127.0.0.1 回环，$request->ip()
|   恒为回环地址，故按 Node 透传的 X-Client-IP 计数（见 UserAiServiceProvider）。
|
| W2/R3 服务信任边界：这三个端点只由可信 Node 引擎回环调用，**不允许浏览器直连**
|   （此前仅凭用户 token 即可直取 provider 密钥）。故统一最先挂
|   VerifyStreamingServiceToken：缺/错服务凭据 401，未配置一律 503；通过后
|   仍照常走 EnsureExternalStreamActor 的用户身份 + 成员 + 租户门。
|
*/
Route::post('/user-ai/stream/resolve', UserAiStreamResolveController::class)
    ->middleware([VerifyStreamingServiceToken::class, 'throttle:user-ai-stream', EnsureExternalStreamActor::class]);

Route::post('/user-ai/stream/tools', UserAiStreamToolController::class)
    ->middleware([VerifyStreamingServiceToken::class, 'throttle:user-ai-stream', EnsureExternalStreamActor::class]);

Route::post('/user-ai/stream/usage', UserAiStreamUsageController::class)
    ->middleware([VerifyStreamingServiceToken::class, 'throttle:user-ai-stream', EnsureExternalStreamActor::class]);

/*
| 流结束消息回环（F4）：scope=user 时 Node 在此上报 assistant / tool / usage。
| 归属仍由用户身份 + 租户门判定；operator 侧继续走 /ai-streaming/messages/report。
*/
Route::post('/user-ai/stream/messages', UserAiStreamMessageController::class)
    ->middleware([VerifyStreamingServiceToken::class, 'throttle:user-ai-stream', EnsureExternalStreamActor::class]);

/*
| C 端数字员工动态目录与个人置顶（遵循 EnsureExternalActor 入口闸）
*/
Route::get('/user-ai/employees', [UserAiEmployeeController::class, 'index'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);

Route::put('/user-ai/employees/pins', [UserAiEmployeeController::class, 'updatePins'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);

/*
| C 端透明个人偏好记忆（用户可见/可编辑/可一键清空）与计划任务（受预算熔断保护）
*/
Route::get('/user-ai/memory', [UserAiMemoryController::class, 'show'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);
Route::put('/user-ai/memory', [UserAiMemoryController::class, 'update'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);
Route::post('/user-ai/memory/notes', [UserAiMemoryController::class, 'addNote'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);
Route::delete('/user-ai/memory/notes/{noteId}', [UserAiMemoryController::class, 'deleteNote'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);
Route::delete('/user-ai/memory', [UserAiMemoryController::class, 'clear'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);

Route::get('/user-ai/scheduled-tasks', [UserAiScheduledTaskController::class, 'index'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);
Route::post('/user-ai/scheduled-tasks', [UserAiScheduledTaskController::class, 'store'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);
Route::patch('/user-ai/scheduled-tasks/{taskId}/toggle', [UserAiScheduledTaskController::class, 'toggle'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);
Route::delete('/user-ai/scheduled-tasks/{taskId}', [UserAiScheduledTaskController::class, 'destroy'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);

/*
| C 端 HITL 确认回调与本人工作台消耗明细（遵循 EnsureExternalActor 入口闸）
*/
Route::post('/user-ai/hitl/{actionId}/decision', [UserAiHitlController::class, 'decide'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);

Route::get('/user-ai/usage', [UserAiUsageController::class, 'myUsage'])
    ->middleware(['throttle:user-ai', EnsureExternalActor::class]);
