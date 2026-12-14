<?php
declare(strict_types=1);

/**
 * Shared bootstrap for CLI scripts (worker/seed) — loads config + all classes
 * without running the HTTP router.
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/src/Core/Util.php';
require_once __DIR__ . '/src/Core/Http.php';
require_once __DIR__ . '/src/Core/Database.php';
require_once __DIR__ . '/src/Core/Request.php';
require_once __DIR__ . '/src/Core/Response.php';
require_once __DIR__ . '/src/Core/Router.php';
require_once __DIR__ . '/src/Core/Validator.php';
require_once __DIR__ . '/src/Core/Uploads.php';
require_once __DIR__ . '/src/Core/SchemaHealer.php';
require_once __DIR__ . '/src/Services/MamePilotTenantContext.php';
require_once __DIR__ . '/src/Auth/Permissions.php';
require_once __DIR__ . '/src/Auth/AuthContext.php';
require_once __DIR__ . '/src/Auth/AuthService.php';
require_once __DIR__ . '/src/Services/AuditService.php';
require_once __DIR__ . '/src/Services/NotificationsService.php';
require_once __DIR__ . '/src/Services/CurrencyService.php';
require_once __DIR__ . '/src/Services/WalletService.php';
require_once __DIR__ . '/src/Services/UsageService.php';
require_once __DIR__ . '/src/Services/JobDispatcher.php';
require_once __DIR__ . '/src/Services/MamePilotService.php';
require_once __DIR__ . '/src/Services/MamePilotChannelSyncService.php';
require_once __DIR__ . '/src/Services/LLM/LLMProvider.php';
require_once __DIR__ . '/src/Services/LLM/ConfiguredModelProvider.php';
require_once __DIR__ . '/src/Services/LLM/MockProvider.php';
require_once __DIR__ . '/src/Services/LLM/GeminiProvider.php';
require_once __DIR__ . '/src/Services/LLM/OpenAICompatibleProvider.php';
require_once __DIR__ . '/src/Services/LLM/AnthropicProvider.php';
require_once __DIR__ . '/src/Services/LLM/LLMFactory.php';
require_once __DIR__ . '/src/Services/TenantVectorStore.php';
require_once __DIR__ . '/src/Services/VisionEmbeddingService.php';
require_once __DIR__ . '/src/Services/KnowledgeService.php';
require_once __DIR__ . '/src/Services/PromptBuilder.php';
require_once __DIR__ . '/src/Services/ModerationService.php';
require_once __DIR__ . '/src/Services/AgentConfigService.php';
require_once __DIR__ . '/src/Services/AgentRegistry.php';
require_once __DIR__ . '/src/Services/AgentTrace.php';
require_once __DIR__ . '/src/Services/PromptCacheEstimator.php';
require_once __DIR__ . '/src/Services/AgentPlanValidator.php';
require_once __DIR__ . '/src/Services/ConversationSummarizer.php';
require_once __DIR__ . '/src/Services/AgentToolExecutor.php';
require_once __DIR__ . '/src/Services/AgentExecutionEngine.php';
require_once __DIR__ . '/src/Services/AgentIntelligentToolService.php';
require_once __DIR__ . '/src/Services/ProductImageDescriptionService.php';
require_once __DIR__ . '/src/Services/AgentPlanner.php';
require_once __DIR__ . '/src/Services/ConversationAgentOrchestrator.php';
require_once __DIR__ . '/src/Services/Orchestrator.php';
require_once __DIR__ . '/src/Services/AgentPlaygroundToolAgent.php';
require_once __DIR__ . '/src/Services/AgentPlaygroundJobService.php';
require_once __DIR__ . '/src/Controllers/AuthController.php';
require_once __DIR__ . '/src/Controllers/TeamController.php';
require_once __DIR__ . '/src/Controllers/InboxController.php';
require_once __DIR__ . '/src/Controllers/KnowledgeController.php';
require_once __DIR__ . '/src/Controllers/AgentConfigController.php';
require_once __DIR__ . '/src/Controllers/ToolsController.php';
require_once __DIR__ . '/src/Controllers/ChannelsController.php';
require_once __DIR__ . '/src/Controllers/SettingsController.php';
require_once __DIR__ . '/src/Controllers/BillingController.php';
require_once __DIR__ . '/src/Controllers/PlatformAdminController.php';
require_once __DIR__ . '/src/Controllers/OverviewController.php';
require_once __DIR__ . '/src/Controllers/IngestController.php';
require_once __DIR__ . '/src/Controllers/WebhookController.php';
require_once __DIR__ . '/src/Controllers/JobController.php';

Config::load(__DIR__);
MamePilotTenantContext::boot(dirname(__DIR__, 2));
if (!Database::usesSharedConnection()) SchemaHealer::ensure();
