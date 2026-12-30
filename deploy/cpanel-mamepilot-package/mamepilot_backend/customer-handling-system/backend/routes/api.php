<?php
declare(strict_types=1);

/**
 * Customer-handling routes use the active MamePilot tenant session and data.
 */
return function (Router $r): void {

    // ---------------- public ----------------
    $r->get('/health', fn() => Response::json(['ok' => true, 'service' => 'ai-support-backend', 'time' => date('c')]));

    // ---------------- authenticated ----------------
    $r->get('/auth/me', [AuthController::class, 'me']);
    $r->get('/tenant/context', static function (): void {
        $tenant = \App\TenantContext::tenant() ?? [];
        $currencyCode = strtoupper(trim((string) ($tenant['currency_code'] ?? 'BDT'))) ?: 'BDT';
        Response::json([
            'tenantId' => MamePilotTenantContext::tenantId(),
            'currencyCode' => $currencyCode,
        ]);
    });

    // Overview
    $r->get('/overview', [OverviewController::class, 'dashboard']);
    $r->post('/overview/test-agent', [OverviewController::class, 'testAgent']);
    $r->post('/overview/test-agent/jobs', [OverviewController::class, 'enqueueTestAgentJob']);
    $r->get('/overview/test-agent/jobs/{id}', [OverviewController::class, 'testAgentJobStatus']);
    $r->post('/overview/test-agent/jobs/{id}/cancel', [OverviewController::class, 'cancelTestAgentJob']);
    $r->post('/overview/test-agent/stream', [OverviewController::class, 'streamTestAgent']);
    $r->get('/platform/global-pipeline', [PlatformAdminController::class, 'globalPipeline']);
    $r->patch('/platform/global-pipeline/{id}', [PlatformAdminController::class, 'updateGlobalLayer']);
    $r->post('/overview/test-agent/attachments', [OverviewController::class, 'uploadTestAgentAttachment']);
    $r->delete('/overview/test-agent/attachments/{id}', [OverviewController::class, 'deleteTestAgentAttachment']);
    $r->get('/overview/test-agent/conversations/{id}', [OverviewController::class, 'playgroundConversation']);
    $r->delete('/overview/test-agent/conversations/{id}', [OverviewController::class, 'deletePlaygroundConversation']);
    $r->get('/overview/test-agent/customers', [OverviewController::class, 'sandboxCustomers']);
    $r->get('/overview/quick-actions', [OverviewController::class, 'quickActions']);

    // Knowledge
    $r->get('/knowledge/sources', [KnowledgeController::class, 'sources']);
    $r->post('/knowledge/upload', fn(Request $req) => Response::json(['url' => Uploads::store($req->file('file') ?? [], 'knowledge')], 201));
    $r->post('/knowledge/sources', [KnowledgeController::class, 'createSource']);
    $r->patch('/knowledge/sources/{id}', [KnowledgeController::class, 'updateSource']);
    $r->delete('/knowledge/sources/{id}', [KnowledgeController::class, 'deleteSource']);
    $r->post('/knowledge/sources/{id}/reindex', [KnowledgeController::class, 'reindexSource']);
    $r->get('/knowledge/faqs', [KnowledgeController::class, 'faqs']);
    $r->post('/knowledge/faqs', [KnowledgeController::class, 'createFaq']);
    $r->patch('/knowledge/faqs/{id}', [KnowledgeController::class, 'updateFaq']);
    $r->delete('/knowledge/faqs/{id}', [KnowledgeController::class, 'deleteFaq']);
    $r->get('/knowledge/policies', [KnowledgeController::class, 'policies']);
    $r->post('/knowledge/policies', [KnowledgeController::class, 'createPolicy']);
    $r->patch('/knowledge/policies/{id}', [KnowledgeController::class, 'updatePolicy']);
    $r->delete('/knowledge/policies/{id}', [KnowledgeController::class, 'deletePolicy']);
    $r->post('/knowledge/policies/{id}/approve', [KnowledgeController::class, 'approvePolicy']);
    $r->get('/knowledge/products', [KnowledgeController::class, 'products']);
    $r->get('/knowledge/brand', [KnowledgeController::class, 'brand']);
    $r->put('/knowledge/brand', [KnowledgeController::class, 'updateBrand']);
    $r->get('/knowledge/jobs', [KnowledgeController::class, 'jobs']);
    $r->post('/knowledge/jobs', [KnowledgeController::class, 'triggerJob']);
    $r->post('/knowledge/jobs/{id}/retry', [KnowledgeController::class, 'retryJob']);
    $r->post('/knowledge/jobs/{id}/cancel', [KnowledgeController::class, 'cancelJob']);
    $r->get('/knowledge/testing', [KnowledgeController::class, 'testCases']);
    $r->post('/knowledge/testing', [KnowledgeController::class, 'createTestCase']);
    $r->post('/knowledge/testing/{id}/run', [KnowledgeController::class, 'runTestCase']);
    $r->delete('/knowledge/testing/{id}', [KnowledgeController::class, 'deleteTestCase']);

    // Agent config
    $r->get('/agent/config', [AgentConfigController::class, 'config']);
    $r->put('/agent/identity', [AgentConfigController::class, 'saveIdentity']);
    $r->put('/agent/instructions', [AgentConfigController::class, 'saveInstructions']);
    $r->put('/agent/behavior', [AgentConfigController::class, 'saveBehavior']);
    $r->put('/agent/response-rules', [AgentConfigController::class, 'saveResponseRules']);
    $r->put('/agent/mode', [AgentConfigController::class, 'saveMode']);
    $r->get('/agent/handover-rules', [AgentConfigController::class, 'handoverRules']);
    $r->post('/agent/handover-rules', [AgentConfigController::class, 'createHandoverRule']);
    $r->patch('/agent/handover-rules/{id}', [AgentConfigController::class, 'updateHandoverRule']);
    $r->delete('/agent/handover-rules/{id}', [AgentConfigController::class, 'deleteHandoverRule']);
    $r->post('/agent/quick-templates', [AgentConfigController::class, 'createQuickTemplate']);
    $r->delete('/agent/quick-templates/{id}', [AgentConfigController::class, 'deleteQuickTemplate']);
    $r->get('/agent/pipeline', [AgentConfigController::class, 'pipeline']);
    $r->patch('/agent/pipeline/config', [AgentConfigController::class, 'updatePipelineConfig']);
    $r->patch('/agent/pipeline/{id}', [AgentConfigController::class, 'updatePipelineLayer']);
    $r->get('/agent/versions', [AgentConfigController::class, 'listVersions']);
    $r->post('/agent/publish', [AgentConfigController::class, 'publish']);
    $r->post('/agent/versions/{id}/rollback', [AgentConfigController::class, 'rollback']);
    $r->post('/agent/discard-draft', [AgentConfigController::class, 'discardDraft']);
    $r->get('/agent/specialists', [AgentConfigController::class, 'specialists']);
    $r->patch('/agent/specialists/{id}', [AgentConfigController::class, 'updateSpecialist']);
    $r->get('/agent/runs', [AgentConfigController::class, 'orchestrationRuns']);

    // Inbox debugging
    $r->get('/inbox/control-state', [InboxControlStateController::class, 'show']);
    $r->get('/inbox/debug', [InboxController::class, 'debug']);
    $r->get('/inbox/conversations/{id}/debug', [InboxController::class, 'conversationDebug']);
    $r->delete('/inbox/conversations/{id}/debug', [InboxController::class, 'clearDebug']);
    $r->post('/inbox/conversations/{id}/ai-control', [InboxController::class, 'aiControl']);
    $r->post('/inbox/conversations/{id}/status', [InboxController::class, 'status']);
    $r->post('/inbox/conversations/{id}/order-action', [InboxController::class, 'resolveOrderAction']);
    $r->get('/inbox/profile', [InboxController::class, 'profile']);
    $r->patch('/inbox/profile', [InboxController::class, 'updateProfile']);
    $r->get('/inbox/orders', [InboxController::class, 'orders']);

    // Tools
    $r->get('/tools', [ToolsController::class, 'list']);
    $r->patch('/tools/{id}', [ToolsController::class, 'update']);
    $r->post('/tools/{id}/test', [ToolsController::class, 'test']);
    $r->get('/tools/audit-logs', [ToolsController::class, 'auditLogs']);

};
