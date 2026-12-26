<?php

use App\Http\Controllers\Api\InstagramWebhookController;
use App\Http\Controllers\Api\Internal\SidecarCallController;
use App\Http\Controllers\Api\TwilioVoiceWebhookController;
use App\Http\Controllers\Api\V1\ActivityLogController;
use App\Http\Controllers\Api\V1\AddonDefinitionController;
use App\Http\Controllers\Api\V1\AiAssistantSettingController;
use App\Http\Controllers\Api\V1\AnalyticsController;
use App\Http\Controllers\Api\V1\ApiConnectionController;
use App\Http\Controllers\Api\V1\AppointmentCareController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AutomationFlowController;
use App\Http\Controllers\Api\V1\BookingController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\CampaignController;
use App\Http\Controllers\Api\V1\CatalogSyncController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\ChatbotController;
use App\Http\Controllers\Api\V1\ChatbotTrainingEntryController;
use App\Http\Controllers\Api\V1\ChatMenuFlowController;
use App\Http\Controllers\Api\V1\CommerceIntegrationController;
use App\Http\Controllers\Api\V1\CommerceRecoveryController;
use App\Http\Controllers\Api\V1\CommerceReportController;
use App\Http\Controllers\Api\V1\CommerceSettingController;
use App\Http\Controllers\Api\V1\CompanyAdminController;
use App\Http\Controllers\Api\V1\CompanyController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\ConversationController;
use App\Http\Controllers\Api\V1\DailyMetricController;
use App\Http\Controllers\Api\V1\DeliveryZoneController;
use App\Http\Controllers\Api\V1\DripSequenceController;
use App\Http\Controllers\Api\V1\ExternalStoreController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\MarketingAttributionController;
use App\Http\Controllers\Api\V1\MetaAdsController;
use App\Http\Controllers\Api\V1\MetaAdsSyncController;
use App\Http\Controllers\Api\V1\MetaAdsToolsController;
use App\Http\Controllers\Api\V1\MetaAdsWorkspaceController;
use App\Http\Controllers\Api\V1\NativeFlowFormController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\NotificationPreferenceController;
use App\Http\Controllers\Api\V1\OperationsController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\OrderSessionController;
use App\Http\Controllers\Api\V1\OrderStatusController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\PhonebookFolderController;
use App\Http\Controllers\Api\V1\PipelineStageController;
use App\Http\Controllers\Api\V1\PlatformCompanyController;
use App\Http\Controllers\Api\V1\PlatformController;
use App\Http\Controllers\Api\V1\PlatformUserController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductivityController;
use App\Http\Controllers\Api\V1\ConversationLanguageController;
use App\Http\Controllers\Api\V1\PushSubscriptionController;
use App\Http\Controllers\Api\V1\TeamMemberController;
use App\Http\Controllers\Api\V1\TeamOperationsController;
use App\Http\Controllers\Api\V1\TemplateAiController;
use App\Http\Controllers\Api\V1\VoiceAgentController;
use App\Http\Controllers\Api\V1\VoiceCallController;
use App\Http\Controllers\Api\V1\WhatsappCallController;
use App\Http\Controllers\Api\V1\WhatsappCallFlowController;
use App\Http\Controllers\Api\V1\WhatsAppEmbeddedSignupController;
use App\Http\Controllers\Api\V1\WhatsappFlowController;
use App\Http\Controllers\Api\V1\WhatsappTemplateController;
use App\Http\Controllers\Api\WhatsappCallWebhookController;
use App\Http\Controllers\Api\WhatsAppWebhookController;
use App\Http\Controllers\Api\Widget\WidgetController;
use App\Http\Middleware\EnsureActiveAccount;
use App\Http\Middleware\EnsureSuperadmin;
use App\Http\Middleware\EnsureValidWidgetKey;
use App\Http\Middleware\VerifyInternalServiceSecret;
use Illuminate\Support\Facades\Route;

Route::get('/r/{token}', [MarketingAttributionController::class, 'redirect'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:120,1');

Route::prefix('webhooks')->group(function () {
    Route::post('/commerce/{uuid}', [CommerceRecoveryController::class, 'webhook'])->middleware('throttle:120,1');
    Route::post('/commerce/{uuid}/products', [ExternalStoreController::class, 'product'])->middleware('throttle:120,1');
    Route::post('/commerce/{uuid}/{provider}', [ExternalStoreController::class, 'webhook'])->where('provider', 'shopify|woocommerce')->middleware('throttle:120,1');
    Route::get('/whatsapp', [WhatsAppWebhookController::class, 'verify']);
    Route::post('/whatsapp', [WhatsAppWebhookController::class, 'handle']);
    Route::get('/instagram', [InstagramWebhookController::class, 'verify']);
    Route::post('/instagram', [InstagramWebhookController::class, 'handle']);
    Route::get('/meta-leads/{paidAdAccount}', [\App\Http\Controllers\Api\MetaLeadWebhookController::class, 'verify'])->middleware('throttle:30,1');
    Route::post('/meta-leads/{paidAdAccount}', [\App\Http\Controllers\Api\MetaLeadWebhookController::class, 'handle'])->middleware('throttle:180,1');
    Route::post('/whatsapp-call', [WhatsappCallWebhookController::class, 'handle']);
    Route::post('/whatsapp-call/action', [WhatsappCallWebhookController::class, 'action']);
    Route::post('/commerce-payment/razorpay', [PaymentController::class, 'razorpayWebhook']);
    Route::post('/commerce-payment/razorpay/{company:uuid}', [CommerceIntegrationController::class, 'razorpayWebhook']);

    Route::prefix('twilio')->group(function () {
        Route::post('/voice', [TwilioVoiceWebhookController::class, 'handle']);
        Route::post('/voice/gather', [TwilioVoiceWebhookController::class, 'gather']);
        Route::post('/voice/status', [TwilioVoiceWebhookController::class, 'status']);
        Route::post('/voice/recording', [TwilioVoiceWebhookController::class, 'recording']);
        Route::match(['get', 'post'], '/voice/outbound-connect/{voiceCall}', [TwilioVoiceWebhookController::class, 'outboundConnect']);
    });
});

// Public widget API: authenticated via a per-chatbot, non-secret "widget key"
// (X-Widget-Key header) + origin allow-list, not Sanctum. Laravel's built-in
// CORS handling (config/cors.php) is a single global policy matched against
// `paths`, and the dashboard's policy is intentionally locked to FRONTEND_URL
// with credentialed cookies — widening it here would loosen the authenticated
// v1 API too. So widget/* is deliberately left OUT of cors.php, and CORS
// (including the OPTIONS preflight) is handled inline by EnsureValidWidgetKey
// and the catch-all OPTIONS route below, scoped only to this prefix.
Route::prefix('widget')->middleware(['throttle:widget', EnsureValidWidgetKey::class])->group(function () {
    Route::get('/bootstrap', [WidgetController::class, 'bootstrap']);
    Route::post('/profile', [WidgetController::class, 'registerProfile']);
    Route::post('/messages', [WidgetController::class, 'sendMessage']);
    Route::get('/messages', [WidgetController::class, 'messages']);
    Route::options('/{any}', fn () => response()->noContent())->where('any', '.*');
});

// Internal service-to-service API used only by the voice-sidecar (see
// backend/config/services.php `voice_sidecar` block). Gated by a shared
// secret, not Sanctum -- the sidecar has no user session.
Route::prefix('internal')->middleware(VerifyInternalServiceSecret::class)->group(function () {
    Route::post('/whatsapp-calls/{whatsappCall}/sdp-answer', [SidecarCallController::class, 'sdpAnswer']);
    Route::post('/whatsapp-calls/{whatsappCall}/next-prompt', [SidecarCallController::class, 'nextPrompt']);
    Route::post('/whatsapp-calls/{whatsappCall}/session-event', [SidecarCallController::class, 'sessionEvent']);
    Route::post('/whatsapp-calls/{whatsappCall}/spoken', [SidecarCallController::class, 'spoken']);
    Route::post('/whatsapp-calls/{whatsappCall}/ended', [SidecarCallController::class, 'ended']);
});

Route::prefix('v1')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::get('/auth/bootstrap-status', [AuthController::class, 'bootstrapStatus']);
    Route::post('/auth/setup-superadmin', [AuthController::class, 'setupSuperadmin']);

    Route::middleware(['auth:sanctum', EnsureActiveAccount::class])->group(function () {
        Route::post('/api-connections/{apiConnection}/native-forms', [NativeFlowFormController::class, 'save']);
        Route::put('/api-connections/{apiConnection}/native-forms/{whatsappFlow}', [NativeFlowFormController::class, 'save']);
        Route::post('/native-forms/{whatsappFlow}/lifecycle', [NativeFlowFormController::class, 'lifecycle']);
        Route::get('/team-operations', [TeamOperationsController::class, 'show']);
        Route::put('/team-operations', [TeamOperationsController::class, 'update']);
        Route::get('/conversations/{conversation}/collaboration', [TeamOperationsController::class, 'collaboration']);
        Route::post('/conversations/{conversation}/presence', [TeamOperationsController::class, 'presence']);
        Route::post('/conversations/{conversation}/notes', [TeamOperationsController::class, 'note']);
        Route::delete('/conversations/{conversation}/notes/{note}', [TeamOperationsController::class, 'deleteNote']);
        Route::get('/drip-templates', [DripSequenceController::class, 'templates']);
        Route::get('/drip-sequences', [DripSequenceController::class, 'index']);
        Route::post('/drip-sequences', [DripSequenceController::class, 'save']);
        Route::put('/drip-sequences/{dripSequence}', [DripSequenceController::class, 'save']);
        Route::delete('/drip-sequences/{dripSequence}', [DripSequenceController::class, 'destroy']);
        Route::get('/drip-sequences/{dripSequence}/enrollments', [DripSequenceController::class, 'enrollments']);
        Route::post('/drip-sequences/{dripSequence}/enrollments', [DripSequenceController::class, 'enroll']);
        Route::post('/drip-sequences/{dripSequence}/stop', [DripSequenceController::class, 'stop']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::prefix('ads')->middleware('throttle:30,1')->group(function () {
            Route::get('/accounts/{paidAdAccount}/lead-intake', [\App\Http\Controllers\Api\V1\MetaLeadIntakeController::class, 'show']);
            Route::patch('/accounts/{paidAdAccount}/lead-intake', [\App\Http\Controllers\Api\V1\MetaLeadIntakeController::class, 'update']);
            Route::post('/accounts/{paidAdAccount}/lead-intake/check', [\App\Http\Controllers\Api\V1\MetaLeadIntakeController::class, 'check']);
            Route::post('/accounts/{paidAdAccount}/lead-intake/receipts/{receipt}/retry', [\App\Http\Controllers\Api\V1\MetaLeadIntakeController::class, 'retry'])->whereNumber('receipt');
            Route::get('/accounts/{id}/operations', [MetaAdsWorkspaceController::class, 'operations']);
            Route::get('/accounts/{id}/product-sets', [MetaAdsWorkspaceController::class, 'productSets']);
            Route::post('/accounts/{id}/assets', [MetaAdsWorkspaceController::class, 'createAsset'])->middleware('throttle:6,1');
            Route::post('/accounts/{id}/experiments', [MetaAdsWorkspaceController::class, 'saveExperiment']);
            Route::patch('/accounts/{id}/experiments/{experimentId}', [MetaAdsWorkspaceController::class, 'saveExperiment']);
            Route::post('/accounts/{id}/experiments/sync', [MetaAdsWorkspaceController::class, 'syncExperiments']);
            Route::post('/experiments/{id}/publish', [MetaAdsWorkspaceController::class, 'publishExperiment']);
            Route::get('/experiments/{id}/results', [MetaAdsWorkspaceController::class, 'experimentResults']);
            Route::delete('/experiments/{id}', [MetaAdsWorkspaceController::class, 'deleteExperiment']);
            Route::get('/accounts/{id}/assets', [MetaAdsToolsController::class, 'assets']);
            Route::get('/campaigns/{id}/delivery-report', [MetaAdsToolsController::class, 'report']);
            Route::patch('/campaigns/{id}/automation', [MetaAdsToolsController::class, 'automation']);
            Route::post('/ai/draft', [MetaAdsSyncController::class, 'ai'])->middleware('throttle:6,1');
            Route::patch('/accounts/{id}/sync-settings', [MetaAdsSyncController::class, 'settings']);
            Route::post('/campaigns/{id}/pull', [MetaAdsSyncController::class, 'pull']);
            Route::patch('/campaigns/{id}/changes', [MetaAdsSyncController::class, 'stage']);
            Route::post('/campaigns/{id}/resolve', [MetaAdsSyncController::class, 'resolve']);
            Route::post('/campaigns/{id}/push', [MetaAdsSyncController::class, 'push']);
            Route::get('/accounts', [MetaAdsController::class, 'accounts']);
            Route::post('/accounts', [MetaAdsController::class, 'saveAccount']);
            Route::patch('/accounts/{id}', [MetaAdsController::class, 'saveAccount']);
            Route::delete('/accounts/{id}', [MetaAdsController::class, 'deleteAccount']);
            Route::post('/accounts/{id}/readiness', [MetaAdsController::class, 'readiness'])->middleware('throttle:5,1');
            Route::post('/accounts/{id}/verify', [MetaAdsController::class, 'verify']);
            Route::post('/accounts/{id}/sync', [MetaAdsController::class, 'sync']);
            Route::get('/campaigns', [MetaAdsController::class, 'index']);
            Route::post('/campaigns', [MetaAdsController::class, 'save']);
            Route::patch('/campaigns/{id}', [MetaAdsController::class, 'save']);
            Route::delete('/campaigns/{id}', [MetaAdsController::class, 'delete']);
            Route::post('/campaigns/{id}/duplicate', [MetaAdsController::class, 'duplicate']);
            Route::post('/campaigns/{id}/publish', [MetaAdsController::class, 'publish']);
            Route::get('/campaigns/{id}/launch-check', [MetaAdsController::class, 'launchCheck'])->middleware('throttle:6,1');
            Route::get('/campaigns/{id}/details', [MetaAdsController::class, 'details']);
            Route::patch('/campaigns/{id}/status', [MetaAdsController::class, 'status']);
            Route::patch('/campaigns/{id}/budget', [MetaAdsController::class, 'budget']);
            Route::patch('/campaigns/{id}/objects/status', [MetaAdsController::class, 'objectStatus']);
        });
        Route::post('/auth/profile', [AuthController::class, 'updateProfile']);

        Route::get('/pipeline-stages', [PipelineStageController::class, 'index']);
        Route::get('/analytics/pipeline-funnel', [AnalyticsController::class, 'pipelineFunnel']);
        Route::get('/analytics/dashboard-summary', [AnalyticsController::class, 'dashboardSummary']);

        Route::get('/contacts', [ContactController::class, 'index']);
        Route::post('/contacts', [ContactController::class, 'store']);
        Route::get('/contacts/export', [ContactController::class, 'export']);
        Route::get('/contacts/{contact}', [ContactController::class, 'show']);
        Route::patch('/contacts/{contact}', [ContactController::class, 'update']);
        Route::delete('/contacts/{contact}', [ContactController::class, 'destroy']);
        Route::patch('/contacts/{contact}/pipeline-stage', [ContactController::class, 'updatePipelineStage']);
        Route::post('/contacts/{contact}/tags', [ContactController::class, 'addTag']);

        Route::get('/phonebook-folders/template', [PhonebookFolderController::class, 'template']);
        Route::post('/phonebook-folders/import-preview', [PhonebookFolderController::class, 'previewImport'])->middleware('throttle:10,1');
        Route::post('/phonebook-folders/import', [PhonebookFolderController::class, 'import']);
        Route::get('/phonebook-folders', [PhonebookFolderController::class, 'index']);
        Route::post('/phonebook-folders', [PhonebookFolderController::class, 'store']);
        Route::get('/phonebook-folders/{phonebookFolder}', [PhonebookFolderController::class, 'show']);
        Route::patch('/phonebook-folders/{phonebookFolder}', [PhonebookFolderController::class, 'update']);
        Route::delete('/phonebook-folders/{phonebookFolder}', [PhonebookFolderController::class, 'destroy']);
        Route::get('/phonebook-folders/{phonebookFolder}/export', [PhonebookFolderController::class, 'export']);
        Route::get('/phonebook-folders/{phonebookFolder}/contacts', [PhonebookFolderController::class, 'contacts']);
        Route::post('/phonebook-folders/{phonebookFolder}/contacts', [PhonebookFolderController::class, 'addContacts']);
        Route::post('/phonebook-folders/{phonebookFolder}/contacts/manual', [PhonebookFolderController::class, 'addManualContact']);
        Route::delete('/phonebook-folders/{phonebookFolder}/contacts/{contact}', [PhonebookFolderController::class, 'removeContact']);

        Route::get('/conversations', [ConversationController::class, 'index']);
        Route::get('/conversations/{conversation}/messages', [ConversationController::class, 'messages']);
        Route::post('/conversations/{conversation}/messages', [ConversationController::class, 'sendMessage']);
        Route::get('/conversations/{conversation}/media', [ConversationController::class, 'media']);
        Route::get('/messages/{message}/attachment', [ConversationController::class, 'downloadAttachment']);
        Route::post('/conversations/{conversation}/read', [ConversationController::class, 'markRead']);
        Route::patch('/conversations/{conversation}/status', [ConversationController::class, 'updateStatus']);
        Route::patch('/conversations/{conversation}/assign', [ConversationController::class, 'assign']);

        Route::get('/automation-flows', [AutomationFlowController::class, 'index']);
        Route::post('/automation-flows', [AutomationFlowController::class, 'store']);
        Route::patch('/automation-flows/{automationFlow}', [AutomationFlowController::class, 'update']);
        Route::patch('/automation-flows/{automationFlow}/status', [AutomationFlowController::class, 'updateStatus']);
        Route::delete('/automation-flows/{automationFlow}', [AutomationFlowController::class, 'destroy']);

        Route::get('/campaigns/workspace', [\App\Http\Controllers\Api\V1\CampaignWorkspaceController::class, 'index']);
        Route::get('/campaigns/{campaign}/saved-preflight', [CampaignController::class, 'savedPreflight'])->middleware('throttle:10,1');
        Route::get('/campaigns/{campaign}/workspace-recipients', [\App\Http\Controllers\Api\V1\CampaignWorkspaceController::class, 'recipients']);
        Route::get('/campaigns/dashboard', [CampaignController::class, 'dashboard']);
        Route::get('/campaigns', [CampaignController::class, 'index']);
        Route::post('/campaigns', [CampaignController::class, 'store']);
        Route::post('/campaigns/test-send', \App\Http\Controllers\Api\V1\CampaignTestSendController::class)->middleware('throttle:3,1');
        Route::post('/campaigns/preflight', [CampaignController::class, 'preflight'])->middleware('throttle:10,1');
        Route::get('/campaigns/{campaign}/recipients', [CampaignController::class, 'recipients']);
        Route::delete('/campaigns/{campaign}', [CampaignController::class, 'destroy']);

        Route::get('/daily-metrics', [DailyMetricController::class, 'index']);

        Route::get('/assignable-members', [TeamMemberController::class, 'assignable']);

        Route::get('/team-members', [TeamMemberController::class, 'index']);
        Route::post('/team-members', [TeamMemberController::class, 'store']);
        Route::patch('/team-members/{teamMember}/role', [TeamMemberController::class, 'updateRole']);
        Route::delete('/team-members/{teamMember}', [TeamMemberController::class, 'destroy']);

        Route::get('/api-connections', [ApiConnectionController::class, 'index']);
        Route::post('/api-connections/embedded-signup', [WhatsAppEmbeddedSignupController::class, 'exchange']);
        Route::patch('/api-connections/{apiConnection}', [ApiConnectionController::class, 'update']);
        Route::patch('/api-connections/{apiConnection}/calling', [ApiConnectionController::class, 'toggleCalling']);
        Route::get('/api-connections/{apiConnection}/templates', [WhatsappTemplateController::class, 'index']);
        Route::post('/api-connections/{apiConnection}/templates/sync', [WhatsappTemplateController::class, 'sync']);
        Route::post('/api-connections/{apiConnection}/templates', [WhatsappTemplateController::class, 'store']);
        Route::post('/api-connections/{apiConnection}/templates/media', [WhatsappTemplateController::class, 'uploadHeaderMedia']);
        Route::post('/api-connections/{apiConnection}/templates/ai-draft', TemplateAiController::class)->middleware('throttle:6,1');
        Route::patch('/templates/{whatsappTemplate}', [WhatsappTemplateController::class, 'update']);
        Route::post('/templates/{whatsappTemplate}/submit', [WhatsappTemplateController::class, 'submit']);
        Route::post('/templates/{whatsappTemplate}/push-meta', [WhatsappTemplateController::class, 'push']);
        Route::delete('/templates/{whatsappTemplate}', [WhatsappTemplateController::class, 'destroy']);
        Route::get('/api-connections/{apiConnection}/flows', [WhatsappFlowController::class, 'index']);
        Route::post('/api-connections/{apiConnection}/flows/sync', [WhatsappFlowController::class, 'sync']);
        Route::get('/whatsapp-flows', [WhatsappFlowController::class, 'all']);

        Route::get('/notification-preferences', [NotificationPreferenceController::class, 'show']);
        Route::patch('/notification-preferences', [NotificationPreferenceController::class, 'update']);

        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead']);
        Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);

        Route::get('/push/vapid-public-key', [PushSubscriptionController::class, 'vapidPublicKey']);
        Route::post('/push-subscriptions', [PushSubscriptionController::class, 'store']);
        Route::delete('/push-subscriptions', [PushSubscriptionController::class, 'destroy']);

        Route::get('/ai-assistant-settings', [AiAssistantSettingController::class, 'show']);
        Route::patch('/ai-assistant-settings', [AiAssistantSettingController::class, 'update']);
        Route::post('/ai-assistant-settings/models', [AiAssistantSettingController::class, 'listModels']);
        Route::get('/workspace-agents/releases', [\App\Http\Controllers\Api\V1\WorkspaceAgentReleaseController::class, 'index']);
        Route::post('/workspace-agents/releases/{revision}/restore', [\App\Http\Controllers\Api\V1\WorkspaceAgentReleaseController::class, 'restore'])->whereNumber('revision');
        Route::post('/workspace-agents/scenarios', [\App\Http\Controllers\Api\V1\WorkspaceAgentReleaseController::class, 'store']);
        Route::delete('/workspace-agents/scenarios/{scenario}', [\App\Http\Controllers\Api\V1\WorkspaceAgentReleaseController::class, 'destroy'])->whereNumber('scenario');
        Route::post('/workspace-agents/scenarios/step', [\App\Http\Controllers\Api\V1\WorkspaceAgentReleaseController::class, 'step'])->middleware('throttle:15,1');
        Route::get('/sales-workflow/fields', [\App\Http\Controllers\Api\V1\SalesWorkflowController::class, 'fields']);
        Route::get('/sales-workflow/settings', [\App\Http\Controllers\Api\V1\SalesWorkflowController::class, 'settings']);
        Route::patch('/sales-workflow/settings', [\App\Http\Controllers\Api\V1\SalesWorkflowController::class, 'updateSettings']);
        Route::get('/conversations/{conversation}/sales', [\App\Http\Controllers\Api\V1\SalesWorkflowController::class, 'index']);
        Route::post('/conversations/{conversation}/sales', [\App\Http\Controllers\Api\V1\SalesWorkflowController::class, 'store']);
        Route::post('/conversations/{conversation}/sales/{quote}', [\App\Http\Controllers\Api\V1\SalesWorkflowController::class, 'quoteAction'])->whereUuid('quote')->middleware('throttle:10,1');
        Route::get('/workspace-agents', [\App\Http\Controllers\Api\V1\WorkspaceAgentController::class, 'show']);
        Route::patch('/workspace-agents', [\App\Http\Controllers\Api\V1\WorkspaceAgentController::class, 'update']);
        Route::post('/workspace-agents/preview', [\App\Http\Controllers\Api\V1\WorkspaceAgentController::class, 'preview'])->middleware('throttle:10,1');
        Route::post('/workspace-agents/suggest-audience', [\App\Http\Controllers\Api\V1\WorkspaceAgentController::class, 'suggestAudience'])->middleware('throttle:5,1');
        Route::post('/workspace-agents/marketing', [\App\Http\Controllers\Api\V1\WorkspaceAgentController::class, 'marketing'])->middleware('throttle:5,1');
        Route::post('/conversations/{conversation}/resume-ai-agent', [\App\Http\Controllers\Api\V1\WorkspaceAgentController::class, 'resume']);
        Route::post('/ai-assistant/chat', [AiAssistantSettingController::class, 'chat']);

        Route::get('/chatbots', [ChatbotController::class, 'index']);
        Route::post('/chatbots', [ChatbotController::class, 'store']);
        Route::post('/chatbots/{chatbot}/preview', [ChatbotController::class, 'preview'])->middleware('throttle:10,1');
        Route::match(['get', 'post'], '/chatbots/{chatbot}/preview-cases', [\App\Http\Controllers\Api\V1\ConfigurationPreviewCaseController::class, 'chatbot']);
        Route::delete('/chatbots/{chatbot}/preview-cases/{caseId}', [\App\Http\Controllers\Api\V1\ConfigurationPreviewCaseController::class, 'chatbot'])->whereUuid('caseId');
        Route::get('/chatbots/{chatbot}', [ChatbotController::class, 'show']);
        Route::patch('/chatbots/{chatbot}', [ChatbotController::class, 'update']);
        Route::delete('/chatbots/{chatbot}', [ChatbotController::class, 'destroy']);
        Route::get('/chatbots/{chatbot}/training-entries', [ChatbotTrainingEntryController::class, 'index']);
        Route::post('/chatbots/{chatbot}/training-entries', [ChatbotTrainingEntryController::class, 'store']);
        Route::post('/chatbots/{chatbot}/training-entries/generate', [ChatbotTrainingEntryController::class, 'generate']);
        Route::patch('/chatbots/{chatbot}/training-entries/{trainingEntry}', [ChatbotTrainingEntryController::class, 'update']);
        Route::delete('/chatbots/{chatbot}/training-entries/{trainingEntry}', [ChatbotTrainingEntryController::class, 'destroy']);

        Route::get('/voice-agents', [VoiceAgentController::class, 'index']);
        Route::post('/voice-agents', [VoiceAgentController::class, 'store']);
        Route::get('/voice-agents/{voiceAgent}', [VoiceAgentController::class, 'show']);
        Route::patch('/voice-agents/{voiceAgent}', [VoiceAgentController::class, 'update']);
        Route::delete('/voice-agents/{voiceAgent}', [VoiceAgentController::class, 'destroy']);

        Route::get('/voice-calls', [VoiceCallController::class, 'index']);
        Route::get('/voice-calls/{voiceCall}', [VoiceCallController::class, 'show']);
        Route::post('/voice-calls/simulated', [VoiceCallController::class, 'logSimulatedCall']);
        Route::patch('/voice-calls/{voiceCall}/followup', [VoiceCallController::class, 'assignFollowup']);
        Route::patch('/voice-calls/{voiceCall}/followup/complete', [VoiceCallController::class, 'completeFollowup']);

        Route::get('/whatsapp-call-flows', [WhatsappCallFlowController::class, 'index']);
        Route::post('/whatsapp-call-flows', [WhatsappCallFlowController::class, 'store']);
        Route::get('/whatsapp-call-flows/{whatsappCallFlow}', [WhatsappCallFlowController::class, 'show']);
        Route::patch('/whatsapp-call-flows/{whatsappCallFlow}', [WhatsappCallFlowController::class, 'update']);
        Route::delete('/whatsapp-call-flows/{whatsappCallFlow}', [WhatsappCallFlowController::class, 'destroy']);
        Route::post('/whatsapp-call-flows/{whatsappCallFlow}/ai-generate', [WhatsappCallFlowController::class, 'aiGenerate']);

        Route::get('/chat-menu-flows', [ChatMenuFlowController::class, 'index']);
        Route::post('/chat-menu-flows', [ChatMenuFlowController::class, 'store']);
        Route::post('/chat-menu-flows/generate', [ChatMenuFlowController::class, 'generate']);
        Route::match(['get', 'post'], '/chat-menu-flows/{chatMenuFlow}/preview-cases', [\App\Http\Controllers\Api\V1\ConfigurationPreviewCaseController::class, 'menu']);
        Route::delete('/chat-menu-flows/{chatMenuFlow}/preview-cases/{caseId}', [\App\Http\Controllers\Api\V1\ConfigurationPreviewCaseController::class, 'menu'])->whereUuid('caseId');
        Route::get('/chat-menu-flows/{chatMenuFlow}', [ChatMenuFlowController::class, 'show']);
        Route::patch('/chat-menu-flows/{chatMenuFlow}', [ChatMenuFlowController::class, 'update']);
        Route::delete('/chat-menu-flows/{chatMenuFlow}', [ChatMenuFlowController::class, 'destroy']);

        Route::get('/whatsapp-calls', [WhatsappCallController::class, 'index']);
        Route::post('/whatsapp-calls', [WhatsappCallController::class, 'store']);
        Route::get('/whatsapp-calls/ice-servers', [WhatsappCallController::class, 'iceServers']);
        Route::get('/whatsapp-calls/{whatsappCall}', [WhatsappCallController::class, 'show']);
        Route::post('/whatsapp-calls/{whatsappCall}/offer', [WhatsappCallController::class, 'submitOffer']);
        Route::post('/whatsapp-calls/{whatsappCall}/hangup', [WhatsappCallController::class, 'hangup']);
        Route::post('/whatsapp-calls/{whatsappCall}/accept', [WhatsappCallController::class, 'accept']);
        Route::post('/whatsapp-calls/{whatsappCall}/reject', [WhatsappCallController::class, 'reject']);
        Route::post('/whatsapp-calls/{whatsappCall}/permission-request', [WhatsappCallController::class, 'requestCallPermission']);
        Route::patch('/whatsapp-calls/{whatsappCall}/followup', [WhatsappCallController::class, 'assignFollowup']);
        Route::patch('/whatsapp-calls/{whatsappCall}/followup/complete', [WhatsappCallController::class, 'completeFollowup']);

        Route::get('/commerce/branches', [BranchController::class, 'index']);
        Route::post('/commerce/branches', [BranchController::class, 'store']);
        Route::get('/commerce/branches/{branch}', [BranchController::class, 'show']);
        Route::patch('/commerce/branches/{branch}', [BranchController::class, 'update']);
        Route::delete('/commerce/branches/{branch}', [BranchController::class, 'destroy']);
        Route::put('/commerce/branches/{branch}/products/{product}/availability', [BranchController::class, 'setProductAvailability']);
        Route::put('/commerce/branches/{branch}/products/{product}/price', [BranchController::class, 'setProductPrice']);

        Route::get('/commerce/categories', [CategoryController::class, 'index']);
        Route::post('/commerce/categories', [CategoryController::class, 'store']);
        Route::get('/commerce/categories/{category}', [CategoryController::class, 'show']);
        Route::patch('/commerce/categories/{category}', [CategoryController::class, 'update']);
        Route::delete('/commerce/categories/{category}', [CategoryController::class, 'destroy']);

        Route::get('/commerce/products', [ProductController::class, 'index']);
        Route::post('/commerce/products', [ProductController::class, 'store']);
        Route::post('/commerce/products/sync-meta', [CatalogSyncController::class, 'sync']);
        Route::get('/commerce/products/{product}', [ProductController::class, 'show']);
        Route::patch('/commerce/products/{product}', [ProductController::class, 'update']);
        Route::delete('/commerce/products/{product}', [ProductController::class, 'destroy']);
        Route::post('/commerce/products/{product}/push-meta', [CatalogSyncController::class, 'push']);
        Route::post('/commerce/products/{product}/resolve-meta', [CatalogSyncController::class, 'resolve']);
        Route::post('/commerce/products/{product}/variants', [ProductController::class, 'storeVariant']);
        Route::patch('/commerce/products/{product}/variants/{variant}', [ProductController::class, 'updateVariant']);
        Route::delete('/commerce/products/{product}/variants/{variant}', [ProductController::class, 'destroyVariant']);
        Route::put('/commerce/products/{product}/addons', [ProductController::class, 'syncAddons']);

        Route::get('/commerce/addon-definitions', [AddonDefinitionController::class, 'index']);
        Route::post('/commerce/addon-definitions', [AddonDefinitionController::class, 'store']);
        Route::get('/commerce/addon-definitions/{addonDefinition}', [AddonDefinitionController::class, 'show']);
        Route::patch('/commerce/addon-definitions/{addonDefinition}', [AddonDefinitionController::class, 'update']);
        Route::delete('/commerce/addon-definitions/{addonDefinition}', [AddonDefinitionController::class, 'destroy']);

        Route::get('/commerce/inventory', [InventoryController::class, 'index']);
        Route::post('/commerce/inventory', [InventoryController::class, 'upsert']);
        Route::put('/commerce/inventory/{inventory}', [InventoryController::class, 'update']);

        Route::get('/commerce/settings', [CommerceSettingController::class, 'show']);
        Route::get('/commerce/recovery', [CommerceRecoveryController::class, 'index']);
        Route::get('/commerce/attribution', [MarketingAttributionController::class, 'index']);
        Route::post('/commerce/tracked-links', [MarketingAttributionController::class, 'link']);
        Route::put('/commerce/campaigns/{uuid}/cost', [MarketingAttributionController::class, 'cost']);
        Route::put('/commerce/stores/{uuid}/credentials', [ExternalStoreController::class, 'configure']);
        Route::post('/commerce/stores/{uuid}/sync', [ExternalStoreController::class, 'sync']);
        Route::post('/commerce/stores/{uuid}/install-webhooks', [ExternalStoreController::class, 'install']);
        Route::patch('/commerce/recovery', [CommerceRecoveryController::class, 'settings']);
        Route::post('/commerce/stores', [CommerceRecoveryController::class, 'store']);
        Route::patch('/commerce/stores/{uuid}', [CommerceRecoveryController::class, 'update']);
        Route::delete('/commerce/stores/{uuid}', [CommerceRecoveryController::class, 'destroy']);
        Route::get('/commerce/overview', [CommerceIntegrationController::class, 'overview']);
        Route::post('/commerce/integrations/check', [CommerceIntegrationController::class, 'check']);
        Route::post('/commerce/orders/{order}/request-payment', [CommerceIntegrationController::class, 'requestPayment']);
        Route::post('/commerce/payments/{payment}/verify', [CommerceIntegrationController::class, 'verifyPayment']);
        Route::patch('/commerce/settings', [CommerceSettingController::class, 'update']);

        Route::get('/commerce/orders', [OrderController::class, 'index']);
        Route::get('/commerce/orders/{order}', [OrderController::class, 'show']);
        Route::patch('/commerce/orders/{order}/status', [OrderController::class, 'updateStatus']);
        Route::patch('/commerce/orders/{order}/assign', [OrderController::class, 'assign']);

        Route::get('/commerce/delivery-zones', [DeliveryZoneController::class, 'index']);
        Route::post('/commerce/delivery-zones', [DeliveryZoneController::class, 'store']);
        Route::get('/commerce/delivery-zones/{deliveryZone}', [DeliveryZoneController::class, 'show']);
        Route::patch('/commerce/delivery-zones/{deliveryZone}', [DeliveryZoneController::class, 'update']);
        Route::delete('/commerce/delivery-zones/{deliveryZone}', [DeliveryZoneController::class, 'destroy']);

        Route::get('/commerce/payments', [PaymentController::class, 'index']);
        Route::patch('/commerce/payments/{payment}/mark-paid', [PaymentController::class, 'markPaid']);

        Route::get('/commerce/order-sessions', [OrderSessionController::class, 'index']);
        Route::get('/commerce/order-sessions/{orderSession}', [OrderSessionController::class, 'show']);

        Route::get('/commerce/reports/sales', [CommerceReportController::class, 'sales']);
        Route::get('/commerce/reports/sales-by-branch', [CommerceReportController::class, 'salesByBranch']);
        Route::get('/commerce/reports/top-products', [CommerceReportController::class, 'topProducts']);

        Route::get('/commerce/order-statuses', [OrderStatusController::class, 'index']);
        Route::patch('/commerce/order-statuses/{orderStatus}', [OrderStatusController::class, 'update']);

        Route::prefix('operations')->controller(OperationsController::class)->group(function () {
            Route::get('/health', 'health');
            Route::get('/integration-evidence', 'integrationEvidence');
            Route::post('/health/{apiConnection}/check', 'check')->middleware('throttle:10,1');
            Route::get('/failures', 'failures');
            Route::post('/failures/retry', 'retry')->middleware('throttle:10,1');
            Route::get('/workflows', 'workflows');
            Route::post('/workflows/conflicts', 'workflowConflicts')->middleware('throttle:10,1');
            Route::get('/workflows/{automationFlow}', 'history');
            Route::post('/workflows/{automationFlow}/preview', 'preview');
            Route::post('/workflows/{automationFlow}/restore/{revision}', 'restore');
            Route::get('/menus/{chatMenuFlow}', 'menuHistory');
            Route::post('/menus/{chatMenuFlow}/preview', 'menuPreview');
            Route::post('/menus/{chatMenuFlow}/restore/{revision}', 'menuRestore');
            Route::get('/support', 'support');
            Route::put('/escalation', 'escalation');
            Route::get('/ai', 'ai');
            Route::put('/ai/settings', 'aiSettings');
            Route::post('/ai/reviews/{record}', 'review');
        });
        Route::controller(BookingController::class)->group(function () {
            Route::get('/bookings', 'index');
            Route::post('/bookings/services', 'save');
            Route::put('/bookings/services/{bookingService}', 'save');
            Route::get('/bookings/services/{bookingService}/slots', 'slots');
            Route::post('/bookings/services/{bookingService}/reserve', 'reserve');
            Route::post('/bookings/services/{bookingService}/key', 'key')->middleware('throttle:5,1');
            Route::post('/bookings/appointments/{appointment}/cancel', 'cancel');
        });

        Route::controller(ConversationLanguageController::class)->group(function () {
            Route::get('/conversations/{conversation}/language', 'show');
            Route::put('/conversations/{conversation}/language', 'preference');
            Route::post('/conversations/{conversation}/translate', 'translate')->middleware('throttle:20,1');
            Route::get('/language/settings', 'settings');
            Route::post('/language/quality', 'quality')->middleware('throttle:5,1');
            Route::put('/language/settings', 'updateSettings');
        });

        Route::prefix('productivity')->controller(ProductivityController::class)->group(function () {
            Route::get('/replies', 'replies');
            Route::post('/replies', 'saveReply');
            Route::put('/replies/{savedReply}', 'saveReply');
            Route::delete('/replies/{savedReply}', 'deleteReply');
            Route::post('/replies/{savedReply}/render', 'renderReply');
            Route::get('/tasks', 'tasks');
            Route::post('/tasks', 'saveTask');
            Route::put('/tasks/{followUpTask}', 'saveTask');
            Route::delete('/tasks/{followUpTask}', 'deleteTask');
            Route::get('/conversations/{conversation}', 'conversation');
            Route::post('/conversations/{conversation}/summary', 'summary')->middleware('throttle:10,1');
            Route::get('/feedback', 'feedback');
            Route::put('/feedback/settings', 'feedbackSettings');
            Route::get('/segments', 'segments');
            Route::post('/segments', 'saveSegment');
            Route::put('/segments/{customerSegment}', 'saveSegment');
            Route::delete('/segments/{customerSegment}', 'deleteSegment');
            Route::get('/segments/{customerSegment}/preview', 'previewSegment');
        });
        Route::prefix('appointment-care')->controller(AppointmentCareController::class)->group(function () {
            Route::get('/', 'index');
            Route::put('/services/{bookingService}', 'settings');
            Route::post('/{appointment}/link', 'manage');
            Route::put('/{appointment}/consent', 'consent');
            Route::post('/{appointment}/change', 'change');
        });
        Route::get('/activity-logs', [ActivityLogController::class, 'index']);

        Route::get('/companies', [CompanyController::class, 'index']);
        Route::post('/companies', [CompanyController::class, 'store']);
        Route::get('/companies/{company}/admins', [CompanyAdminController::class, 'index']);
        Route::post('/companies/{company}/admins', [CompanyAdminController::class, 'store']);

        Route::prefix('platform')->middleware(EnsureSuperadmin::class)->group(function () {
            Route::get('/summary', [PlatformController::class, 'summary']);
            Route::get('/activity', [PlatformController::class, 'activity']);
            Route::patch('/profile', [PlatformController::class, 'profile']);
            Route::get('/companies', [PlatformCompanyController::class, 'index']);
            Route::post('/companies', [PlatformCompanyController::class, 'store']);
            Route::get('/companies/{company}', [PlatformCompanyController::class, 'show']);
            Route::patch('/companies/{company}', [PlatformCompanyController::class, 'update']);
            Route::delete('/companies/{company}', [PlatformCompanyController::class, 'destroy']);
            Route::get('/companies/{company}/branches', [PlatformCompanyController::class, 'branches']);
            Route::get('/users', [PlatformUserController::class, 'index']);
            Route::post('/users', [PlatformUserController::class, 'store']);
            Route::get('/users/{platformUser}', [PlatformUserController::class, 'show']);
            Route::patch('/users/{platformUser}', [PlatformUserController::class, 'update']);
            Route::delete('/users/{platformUser}', [PlatformUserController::class, 'destroy']);
            Route::post('/users/{platformUser}/password', [PlatformUserController::class, 'password']);
        });
    });
});

Route::match(['GET', 'POST', 'DELETE'], '/booking/{uuid}', [BookingController::class, 'external'])->middleware('throttle:60,1');

Route::get('/appointment/{token}', [AppointmentCareController::class, 'publicShow'])->middleware('throttle:60,1');
Route::post('/appointment/{token}', [AppointmentCareController::class, 'publicChange'])->middleware('throttle:20,1');
