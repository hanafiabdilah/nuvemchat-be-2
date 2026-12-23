<?php

use App\Enums\Billing\Feature;
use App\Http\Controllers\Api\Admin\AccountController as AdminAccountController;
use App\Http\Controllers\Api\Admin\AdminAiModelController;
use App\Http\Controllers\Api\Admin\AdminAiTokenPoolController;
use App\Http\Controllers\Api\Admin\AdminAiUsageController;
use App\Http\Controllers\Api\Admin\AdminApiwayController;
use App\Http\Controllers\Api\Admin\AdminBroadcastController;
use App\Http\Controllers\Api\Admin\AdminController as AdminAdminController;
use App\Http\Controllers\Api\Admin\AdminConversationOverviewController;
use App\Http\Controllers\Api\Admin\AdminCreditController;
use App\Http\Controllers\Api\Admin\AdminDashboardController;
use App\Http\Controllers\Api\Admin\AdminEntitlementController;
use App\Http\Controllers\Api\Admin\AdminHealthController;
use App\Http\Controllers\Api\Admin\AdminInvoiceController;
use App\Http\Controllers\Api\Admin\AdminLiveController;
use App\Http\Controllers\Api\Admin\AdminMarketController;
use App\Http\Controllers\Api\Admin\AdminNumbersController;
use App\Http\Controllers\Api\Admin\AdminProspectingController;
use App\Http\Controllers\Api\Admin\AdminPaymentServiceController;
use App\Http\Controllers\Api\Admin\AdminCouponController;
use App\Http\Controllers\Api\Admin\AdminPlanController;
use App\Http\Controllers\Api\Admin\AdminReportController;
use App\Http\Controllers\Api\Admin\AdminSettingsController;
use App\Http\Controllers\Api\Admin\AdminStorageController;
use App\Http\Controllers\Api\Admin\AdminSubscriptionController;
use App\Http\Controllers\Api\Admin\AdminTrainedAgentController;
use App\Http\Controllers\Api\Admin\AuditLogController as AdminAuditLogController;
use App\Http\Controllers\Api\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Api\Admin\ConnectionController as AdminConnectionController;
use App\Http\Controllers\Api\Admin\CustomerController as AdminCustomerController;
use App\Http\Controllers\Api\Admin\LogViewerController as AdminLogViewerController;
use App\Http\Controllers\Api\Admin\OtpController as AdminOtpController;
use App\Http\Controllers\Api\Admin\PermissionController as AdminPermissionController;
use App\Http\Controllers\Api\Admin\RoleController as AdminRoleController;
use App\Http\Controllers\Api\Admin\StatisticsController as AdminStatisticsController;
use App\Http\Controllers\Api\Admin\StatsController as AdminStatsController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\Admin\WhatsappLogController as AdminWhatsappLogController;
use App\Http\Controllers\Api\AgentController;
use App\Http\Controllers\Api\AgentControlController;
use App\Http\Controllers\Api\AiHub\AgentController as AiHubAgentController;
use App\Http\Controllers\Api\AiHub\AgentKnowledgeController as AiHubAgentKnowledgeController;
use App\Http\Controllers\Api\AiHub\AgentPreviewController as AiHubAgentPreviewController;
use App\Http\Controllers\Api\AiHub\AgentProfileController as AiHubAgentProfileController;
use App\Http\Controllers\Api\AiHub\AgentSkillController as AiHubAgentSkillController;
use App\Http\Controllers\Api\AiHub\AgentTrainingExampleController as AiHubAgentTrainingExampleController;
use App\Http\Controllers\Api\AiHub\ModelController as AiHubModelController;
use App\Http\Controllers\Api\AiHub\ProviderCredentialController as AiHubProviderCredentialController;
use App\Http\Controllers\Api\AiHub\ProvisionController as AiHubProvisionController;
use App\Http\Controllers\Api\AiHub\TokenRentalController as AiHubTokenRentalController;
use App\Http\Controllers\Api\AiHub\VocabularyController as AiHubVocabularyController;
use App\Http\Controllers\Api\AiHub\VocabularyTestController as AiHubVocabularyTestController;
use App\Http\Controllers\Api\AiHub\VoiceController as AiHubVoiceController;
use App\Http\Controllers\Api\AiSuggestController;
use App\Http\Controllers\Api\ApiKeyController;
use App\Http\Controllers\Api\Apiway\ApiwaySendPolicyController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Billing\BillingController;
use App\Http\Controllers\Api\Billing\SavedCardController;
use App\Http\Controllers\Api\BroadcastController;
use App\Http\Controllers\Api\Catalog\OrderController as CatalogOrderController;
use App\Http\Controllers\Api\Catalog\ProductController as CatalogProductController;
use App\Http\Controllers\Api\Incident\IncidentController;
use App\Http\Controllers\Api\InsightController;
use App\Http\Controllers\Api\Incident\IncidentTemplateController;
use App\Http\Controllers\Api\Reservations\ReservableServiceController;
use App\Http\Controllers\Api\Reservations\ReservationController;
use App\Http\Controllers\Api\ConnectionController;
use App\Http\Controllers\Api\ServiceHourScheduleController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\CallController;
use App\Http\Controllers\Api\ConnectionCallingController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\EmailRecipientController;
use App\Http\Controllers\Api\EmailPreviewController;
use App\Http\Controllers\Api\EmailSignatureController;
use App\Http\Controllers\Api\EmailTemplateController;
use App\Http\Controllers\Api\ConversationFlowController;
use App\Http\Controllers\Api\ConversationNoteController;
use App\Http\Controllers\Api\Credits\CreditController;
use App\Http\Controllers\Api\FeedSpark\FeedSparkController;
use App\Http\Controllers\Api\Admin\AdminFeedSparkController;
use App\Http\Controllers\Api\Crm\ActivityController as CrmActivityController;
use App\Http\Controllers\Api\Crm\CompanyController;
use App\Http\Controllers\Api\Crm\CrmAutomationController;
use App\Http\Controllers\Api\Crm\CrmBulkController;
use App\Http\Controllers\Api\Crm\CrmExportController;
use App\Http\Controllers\Api\Crm\CrmReportController;
use App\Http\Controllers\Api\Crm\CustomerController;
use App\Http\Controllers\Api\Crm\CustomerImportController;
use App\Http\Controllers\Api\Crm\ImportHistoryController;
use App\Http\Controllers\Api\Crm\LeadImportController;
use App\Http\Controllers\Api\Crm\CustomerSalesController;
use App\Http\Controllers\Api\Crm\CustomFieldController;
use App\Http\Controllers\Api\Crm\DealController;
use App\Http\Controllers\Api\Crm\LeadController;
use App\Http\Controllers\Api\Crm\LeadGroupController;
use App\Http\Controllers\Api\Crm\LeadScoringController;
use App\Http\Controllers\Api\Crm\PipelineController;
use App\Http\Controllers\Api\Crm\SavedViewController;
use App\Http\Controllers\Api\Crm\SegmentController;
use App\Http\Controllers\Api\Crm\TaskController as CrmTaskController;
use App\Http\Controllers\Api\Prospecting\ProspectingController;
use App\Http\Controllers\Api\EmailVerificationController;
use App\Http\Controllers\Api\FlowAssistantController;
use App\Http\Controllers\Api\FlowController;
use App\Http\Controllers\Api\FlowSplitTestController;
use App\Http\Controllers\Api\FlowTestController;
use App\Http\Controllers\Api\Gallery\GalleryAssetController;
use App\Http\Controllers\Api\Gallery\GalleryFolderController;
use App\Http\Controllers\Api\Gallery\GalleryStorageController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\ImpersonationController;
use App\Http\Controllers\Api\Instagram\InstagramAccountController;
use App\Http\Controllers\Api\Instagram\InstagramCommentAutomationController;
use App\Http\Controllers\Api\Instagram\InstagramCommentController;
use App\Http\Controllers\Api\Instagram\InstagramPostController;
use App\Http\Controllers\Api\Social\CommentAiDraftController;
use App\Http\Controllers\Api\Social\CommentMarkController;
use App\Http\Controllers\Api\TikTok\TikTokAccountController;
use App\Http\Controllers\Api\TikTok\TikTokCommentController;
use App\Http\Controllers\Api\TikTok\TikTokPostController;
use App\Http\Controllers\Api\V1\IncidentController as V1IncidentController;
use App\Http\Controllers\Api\V1\SupportDeskController as V1SupportDeskController;
use App\Http\Controllers\Api\Youtube\YoutubeAccountController;
use App\Http\Controllers\Api\Youtube\YoutubeCommentController;
use App\Http\Controllers\Api\Youtube\YoutubePostController;
use App\Http\Controllers\Api\IntegrationController;
use App\Http\Controllers\Api\MetaAdsController;
use App\Http\Controllers\Api\LiveController;
use App\Http\Controllers\Api\Mcp\AuthorizeController as McpAuthorizeController;
use App\Http\Controllers\Api\Mcp\ConnectionController as McpConnectionController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\MessageTemplateController;
use App\Http\Controllers\Api\Numbers\VirtualNumberController;
use App\Http\Controllers\Api\Onboarding\OnboardingController;
use App\Http\Controllers\Api\OtpController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\PublicBootstrapController;
use App\Http\Controllers\Api\QuickMessageController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\StarredMessageController;
use App\Http\Controllers\Api\StatisticsController;
use App\Http\Controllers\Api\TagController;
use App\Http\Controllers\Api\TrainedAgent\TrainedAgentController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\V1\ConnectionController as V1ConnectionController;
use App\Http\Controllers\Api\V1\ConversationMessageController as V1ConversationMessageController;
use App\Http\Controllers\Api\V1\ConversationToolController as V1ConversationToolController;
use App\Http\Controllers\Api\V1\SendMessageController;
use App\Http\Controllers\Api\WorkspaceController;
use App\Http\Middleware\V1\ApiKeyAuth;
use Illuminate\Support\Facades\Route;

// Sign-in. `throttle:sign-in` is the coarse per-address flood stop; the
// guessing budget itself counts failures inside the controller
// (App\Services\Auth\LoginThrottle), so signing in successfully never
// spends it.
Route::middleware('throttle:sign-in')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login']);
    // Second step for accounts with a second factor enrolled. Public by
    // necessity — there is no token yet — and safe because the challenge
    // ticket it takes is only minted by a correct password.
    Route::post('/auth/two-factor-challenge', [AuthController::class, 'twoFactorChallenge']);
});

// ⚠️ Throttled hard, because a signup is not a cheap request: it creates a
// user and a tenant, and it sends a WhatsApp message that the platform pays
// for. Unlimited, it was both a way to fill the database with workspaces and a
// way to have this platform deliver unsolicited messages to a number of the
// caller's choosing — which costs money and spends the sender's reputation.
Route::post('/auth/register', [AuthController::class, 'register'])
    ->middleware('throttle:register');

// Public: tenant app exchanges a one-time Back Office code for a session.
// Throttled even though the code is 64 random characters: an endpoint that
// takes a bearer-equivalent secret should not also be an unlimited oracle for
// guessing it.
Route::post('/impersonate/redeem', [ImpersonationController::class, 'redeem'])
    ->middleware('throttle:sign-in');

// Public: which market this domain sells in, for pages shown before sign-in.
Route::get('/public/bootstrap', [PublicBootstrapController::class, 'show'])->middleware('throttle:60,1');

// Forgotten-password recovery via WhatsApp OTP. Public by necessity (the user cannot
// log in), so throttled per IP on top of the service's own resend cooldown and
// per-code attempt cap.
Route::prefix('auth/password')->middleware('throttle:10,1')->group(function () {
    Route::post('/forgot', [PasswordResetController::class, 'forgot']);
    Route::post('/verify', [PasswordResetController::class, 'verify']);
    Route::post('/reset', [PasswordResetController::class, 'reset']);
});

// WhatsApp number verification (post-registration). Authenticated but intentionally
// outside the subscription.active gate so a brand-new tenant can verify before paying.
// Server-side logout + the mobile app's phones (push notifications). Outside
// the whatsapp.verified / subscription.active gates on purpose: logging out and
// unregistering a phone must work for an account in any state.
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::get('/user/devices', [\App\Http\Controllers\Api\Push\DeviceController::class, 'index']);
    Route::post('/user/devices', [\App\Http\Controllers\Api\Push\DeviceController::class, 'store'])->middleware('throttle:30,1');
    Route::post('/user/devices/test', [\App\Http\Controllers\Api\Push\DeviceController::class, 'test'])->middleware('throttle:5,1');
    Route::delete('/user/devices/{deviceId}', [\App\Http\Controllers\Api\Push\DeviceController::class, 'destroy']);
});

Route::middleware('auth:sanctum')->prefix('auth/otp')->group(function () {
    Route::get('/status', [OtpController::class, 'status']);
    Route::post('/send', [OtpController::class, 'send']);
    Route::post('/verify', [OtpController::class, 'verify']);
    // The number typed at signup was wrong. Here, not with the Settings change
    // flow, because that one sits behind whatsapp.verified — the gate this
    // account cannot pass with a number it cannot receive codes on.
    Route::post('/number', [OtpController::class, 'changeNumber'])->middleware('throttle:otp-number');
});

// onboarding.completed before subscription.active: a workspace that has not
// chosen how to start is told so, not that a plan it never had is suspended.
// throttle:dashboard right after auth, so a refused request costs nothing
// beyond the token lookup (config/api_limits.php).
Route::middleware(['auth:sanctum', 'throttle:dashboard', 'whatsapp.verified', 'onboarding.completed', 'subscription.active'])->group(function () {
    Route::post('/uploads', [UploadController::class, 'store']);

    Route::get('/user', [UserController::class, 'index']);
    Route::put('/user', [UserController::class, 'update']);
    // Cosmetic per-user UI state (theme preset + appearance). Separate from the
    // profile update so the frontend can persist a click without resending
    // name/email/password.
    Route::put('/user/preferences', [UserController::class, 'updatePreferences']);
    Route::put('/user/list-columns', [UserController::class, 'updateListColumns']);
    // Settings that belong to the workspace, not to the person reading it.
    // Readable by anyone in it (the zone explains every date they are shown);
    // changing it is gated on billing.manage, the grant that already means
    // "may change this company's own details" and the one guarding the page
    // this field lives on.
    Route::get('/workspace', [WorkspaceController::class, 'show']);
    Route::put('/workspace', [WorkspaceController::class, 'update'])
        ->middleware('permission:billing.manage');
    // Who is allowed to interrupt this user, and from which connections. Stored
    // on the account so the choice follows them to another browser; applied by
    // the dashboard, which is the only place that knows who is looking at what.
    Route::put('/user/notification-preferences', [UserController::class, 'updateNotificationPreferences']);
    // The affiliator's own page (Settings → Affiliate): their link, earnings,
    // payouts and where to be paid. The person's, not the workspace's, so no
    // permission — only being an affiliator (404 otherwise).
    Route::get('/user/affiliate', [\App\Http\Controllers\Api\AffiliateController::class, 'show'])->name('affiliate.show');
    Route::get('/user/affiliate/commissions', [\App\Http\Controllers\Api\AffiliateController::class, 'commissions'])->name('affiliate.commissions');
    Route::put('/user/affiliate/payout-details', [\App\Http\Controllers\Api\AffiliateController::class, 'updatePayoutDetails'])
        ->middleware('throttle:10,1,affiliate-payout-details')
        ->name('affiliate.payout-details');
    // The number WhatsApp alerts go to (the account's own) and a test send. Throttled:
    // each call sends a WhatsApp message on the platform's number.
    Route::post('/user/whatsapp-number', [\App\Http\Controllers\Api\WhatsappAlertController::class, 'requestNumber'])->middleware('throttle:5,1,whatsapp-number');
    Route::post('/user/whatsapp-number/verify', [\App\Http\Controllers\Api\WhatsappAlertController::class, 'verifyNumber'])->middleware('throttle:10,1,whatsapp-number-verify');
    Route::post('/user/whatsapp-alerts/test', [\App\Http\Controllers\Api\WhatsappAlertController::class, 'test'])->middleware('throttle:3,1,whatsapp-alert-test');
    // Your own photo. No permission gate: changing your own picture is not an
    // act on somebody else's account, and an agent whose role happened to omit
    // the grant could otherwise never replace a photo taken of them.
    Route::post('/user/avatar', [UserController::class, 'updateAvatar']);
    Route::delete('/user/avatar', [UserController::class, 'destroyAvatar']);
    // Presence ping from the open dashboard: once a minute, per tab. The limit
    // is well above that because agents keep several tabs open and the throttle
    // counts per user — it is here to bound abuse, not to pace the SPA.
    Route::post('/user/heartbeat', [UserController::class, 'heartbeat'])->middleware('throttle:30,1');
    Route::put('/user/presence', [UserController::class, 'updatePresence'])->middleware('throttle:30,1,user-presence');
    // The devices this account is signed in on (Profile). The caller's own.
    Route::get('/user/sessions', [\App\Http\Controllers\Api\UserSessionController::class, 'index']);

    // Video tutorials beside each feature (Back Office → Tutorials). Exempt
    // from the onboarding and subscription gates: a video on how to get
    // started is most useful before anything is set up or paid.
    Route::prefix('tutorials')->name('tutorials.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\TutorialController::class, 'index'])->name('index');
        Route::post('/auto-open', [\App\Http\Controllers\Api\TutorialController::class, 'autoOpen'])
            ->middleware('throttle:60,1,tutorial-auto-open')->name('auto-open');
        Route::post('/{video}/view', [\App\Http\Controllers\Api\TutorialController::class, 'view'])
            ->whereNumber('video')->middleware('throttle:60,1,tutorial-view')->name('view');
    });

    // Billing (tenant-side). Exempt from the subscription.active gate so a
    // suspended tenant can still load the page and pay (see EnsureSubscriptionActive).
    Route::prefix('billing')->name('billing.')->group(function () {
        // What the payment service can actually take right now, plus whether a
        // card can be auto-renewed at all. Ungated like /config was: the
        // checkout needs it before it can render a single button.
        Route::get('/payment-methods', [BillingController::class, 'paymentMethods'])->name('payment-methods');
        // Opens a tokenisation session: the SDK to load and the key to load it
        // with. billing.manage, because it is the first step of paying.
        Route::post('/card-session', [BillingController::class, 'cardSession'])->middleware('permission:billing.manage')->name('card-session');
        Route::post('/card-checkout', [BillingController::class, 'cardCheckout'])->middleware('permission:billing.manage')->name('card-checkout');
        // Saved cards (Brazil, Mercado Pago). Listing is billing.view; keeping
        // or removing one spends nothing but changes what can be charged.
        Route::get('/cards', [SavedCardController::class, 'index'])->middleware('permission:billing.view')->name('cards');
        Route::post('/cards', [SavedCardController::class, 'store'])->middleware('permission:billing.manage')->name('cards.store');
        Route::delete('/cards/{card}', [SavedCardController::class, 'destroy'])->whereNumber('card')->middleware('permission:billing.manage')->name('cards.destroy');
        // The CPF/CNPJ every charge needs. Stored on the tenant because a
        // renewal runs with nobody at a screen to supply it.
        Route::get('/profile', [BillingController::class, 'billingProfile'])->middleware('permission:billing.view')->name('profile');
        Route::put('/profile', [BillingController::class, 'updateBillingProfile'])->middleware('permission:billing.manage')->name('profile-update');
        Route::get('/subscription', [BillingController::class, 'subscription'])->middleware('permission:billing.view')->name('subscription');
        // The card behind a plan we renew ourselves: change it, and pay the
        // cycle a refused renewal left owing. Throttled — each call reaches
        // the issuer, and a page retrying in a loop would look like card testing.
        Route::post('/subscription/card', [BillingController::class, 'updateRenewalCard'])
            ->middleware(['permission:billing.manage', 'throttle:10,1'])->name('subscription.card');
        Route::post('/subscription/card/confirm', [BillingController::class, 'confirmRenewalCard'])
            ->middleware(['permission:billing.manage', 'throttle:20,1'])->name('subscription.card.confirm');
        Route::get('/invoices', [BillingController::class, 'invoices'])->middleware('permission:billing.view')->name('invoices');
        Route::get('/invoices/{invoice}/status', [BillingController::class, 'invoiceStatus'])->middleware('permission:billing.view')->name('invoice-status');
        Route::post('/invoices/{invoice}/pay-card', [BillingController::class, 'payInvoiceWithCard'])->middleware('permission:billing.manage')->name('invoice-pay-card');
        Route::post('/subscribe', [BillingController::class, 'subscribe'])->middleware('permission:billing.manage')->name('subscribe');
        // Coupons: the public list, and a typed top-up coupon checked before
        // paying (throttled — a code is something that can be guessed at).
        Route::get('/coupons', [BillingController::class, 'coupons'])->middleware('permission:billing.view')->name('coupons');
        Route::post('/coupons/check', [BillingController::class, 'checkCoupon'])
            ->middleware(['permission:billing.manage', 'throttle:20,1,coupon-check'])->name('coupons.check');
        Route::get('/plan-change', [BillingController::class, 'planChangeQuote'])->middleware('permission:billing.view')->name('plan-change.quote');
        Route::post('/plan-change/schedule', [BillingController::class, 'schedulePlanChange'])->middleware('permission:billing.manage')->name('plan-change.schedule');
        Route::delete('/plan-change/schedule', [BillingController::class, 'cancelScheduledPlanChange'])->middleware('permission:billing.manage')->name('plan-change.cancel');
        // Extra agents and WhatsApp numbers on the running plan. Reading and
        // pricing are billing.view; buying (or scheduling fewer) is billing.manage.
        Route::get('/addons', [BillingController::class, 'addons'])->middleware('permission:billing.view')->name('addons');
        Route::post('/addons/quote', [BillingController::class, 'addonsQuote'])->middleware('permission:billing.view')->name('addons.quote');
        Route::post('/addons', [BillingController::class, 'purchaseAddons'])->middleware(['permission:billing.manage', 'throttle:20,1'])->name('addons.purchase');
        Route::post('/pix/refresh', [BillingController::class, 'refreshPix'])->middleware('permission:billing.manage')->name('pix-refresh');
        Route::post('/cancel', [BillingController::class, 'cancel'])->middleware('permission:billing.manage')->name('cancel');
        // Undo a scheduled cancellation before the period actually ends.
        Route::post('/resume', [BillingController::class, 'resume'])->middleware('permission:billing.manage')->name('resume');
        // Abandon an unpaid checkout (frees the tenant to pick another plan).
        Route::post('/pending/cancel', [BillingController::class, 'cancelPending'])->middleware('permission:billing.manage')->name('pending-cancel');
        Route::post('/invoices/{invoice}/cancel', [BillingController::class, 'cancelInvoice'])->middleware('permission:billing.manage')->name('invoice-cancel');
    });
    Route::get('/plans', [BillingController::class, 'plans'])->middleware('permission:billing.view')->name('plans.index');

    // Incidents: something is broken, and everyone who writes in on the
    // chosen connections is told — once per conversation — until it is fixed
    // (App\Services\Incident). `active` is the banner over the inbox and
    // needs no permission: knowing why the inbox is answering itself is not a
    // privilege, and it only lists the inboxes the person can see.
    Route::middleware('user.locale')->group(function () {
        Route::prefix('incidents')->name('incidents.')->group(function () {
            Route::get('/active', [IncidentController::class, 'active'])->name('active');
            Route::post('/keywords/test', [IncidentController::class, 'testKeywords'])->middleware('permission:incidents.view')->name('keywords-test');
            Route::get('/', [IncidentController::class, 'index'])->middleware('permission:incidents.view')->name('index');
            Route::post('/', [IncidentController::class, 'store'])->middleware('permission:incidents.manage')->name('store');
            Route::get('/{id}', [IncidentController::class, 'show'])->whereNumber('id')->middleware('permission:incidents.view')->name('show');
            Route::put('/{id}', [IncidentController::class, 'update'])->whereNumber('id')->middleware('permission:incidents.manage')->name('update');
            Route::post('/{id}/extend', [IncidentController::class, 'extend'])->whereNumber('id')->middleware('permission:incidents.manage')->name('extend');
            Route::post('/{id}/resolve', [IncidentController::class, 'resolve'])->whereNumber('id')->middleware('permission:incidents.manage')->name('resolve');
            Route::post('/{id}/cancel', [IncidentController::class, 'cancel'])->whereNumber('id')->middleware('permission:incidents.manage')->name('cancel');
            Route::get('/{id}/deliveries', [IncidentController::class, 'deliveries'])->whereNumber('id')->middleware('permission:incidents.view')->name('deliveries');
            Route::post('/{id}/deliveries/{deliveryId}/send', [IncidentController::class, 'sendDelivery'])->whereNumber(['id', 'deliveryId'])->middleware('permission:incidents.manage')->name('deliveries.send');
        });

        Route::prefix('incident-templates')->name('incident-templates.')->group(function () {
            Route::get('/', [IncidentTemplateController::class, 'index'])->middleware('permission:incidents.view')->name('index');
            Route::post('/', [IncidentTemplateController::class, 'store'])->middleware('permission:incidents.manage')->name('store');
            Route::put('/{id}', [IncidentTemplateController::class, 'update'])->whereNumber('id')->middleware('permission:incidents.manage')->name('update');
            Route::delete('/{id}', [IncidentTemplateController::class, 'destroy'])->whereNumber('id')->middleware('permission:incidents.manage')->name('destroy');
        });

        // AI reports (App\Services\Insights): every resolved conversation is
        // read once by the workspace's AI analyst, in the background; these
        // routes are SQL over what it stored. Owner-only permissions by
        // default — they judge the team's work and quote customers. Under
        // user.locale so the written summary comes back in the reader's
        // language.
        Route::prefix('insights')->name('insights.')->middleware('feature:ai_insights')->group(function () {
            Route::get('/settings', [InsightController::class, 'settings'])->middleware('permission:insights.view|insights.manage')->name('settings');
            Route::put('/settings', [InsightController::class, 'updateSettings'])->middleware(['permission:insights.manage', 'throttle:30,1,insights-settings'])->name('settings.update');
            Route::get('/settings/key', [InsightController::class, 'keySettings'])->middleware('permission:insights.manage')->name('key');
            Route::put('/settings/key', [InsightController::class, 'updateKeySettings'])->middleware(['permission:insights.manage', 'throttle:20,1,insights-key'])->name('key.update');

            Route::get('/overview', [InsightController::class, 'overview'])->middleware('permission:insights.view')->name('overview');
            Route::get('/opportunities', [InsightController::class, 'opportunities'])->middleware('permission:insights.view')->name('opportunities');
            Route::get('/agents/{userId}', [InsightController::class, 'agent'])->whereNumber('userId')->middleware('permission:insights.view')->name('agent');
            Route::get('/contacts/{contactId}', [InsightController::class, 'contact'])->whereNumber('contactId')->middleware('permission:insights.view')->name('contact');

            // "Analisar agora": a run over a chosen period. Preview spends
            // nothing; Start spends the workspace's AI key, so it is manage.
            Route::post('/audits/preview', [InsightController::class, 'auditPreview'])->middleware(['permission:insights.manage', 'throttle:30,1,insights-preview'])->name('audits.preview');
            Route::post('/audits', [InsightController::class, 'auditStart'])->middleware(['permission:insights.manage', 'throttle:10,1,insights-audit'])->name('audits.store');
            Route::get('/audits', [InsightController::class, 'audits'])->middleware('permission:insights.view')->name('audits.index');
            Route::get('/audits/{id}', [InsightController::class, 'audit'])->whereNumber('id')->middleware('permission:insights.view')->name('audits.show');
            Route::post('/audits/{id}/cancel', [InsightController::class, 'auditCancel'])->whereNumber('id')->middleware('permission:insights.manage')->name('audits.cancel');

            Route::get('/summaries', [InsightController::class, 'summaries'])->middleware('permission:insights.view')->name('summaries');
            // One paid AI run per press.
            Route::post('/summaries', [InsightController::class, 'createSummary'])->middleware(['permission:insights.view', 'throttle:10,1,insights-summary'])->name('summaries.store');
        });
    });

    // Virtual numbers rented from API Way (SMS / OTP reception). Exempt from
    // the subscription.active gate, and for a reason of their own:
    // these are prepaid assets the workspace already owns, and a plan that
    // lapses must not lock somebody out of a code arriving on a number they
    // paid for — nor out of cancelling it before it renews.
    Route::prefix('numbers')->name('numbers.')->group(function () {
        // The stock is Brazilian, so the catalog and the purchase are gated on
        // the country — but a number already rented stays listed, readable and
        // cancellable, because it keeps billing the platform until it is not.
        Route::get('/catalog', [VirtualNumberController::class, 'catalog'])->middleware(['permission:numbers.view', 'capability:virtual_numbers'])->name('catalog');
        Route::get('/', [VirtualNumberController::class, 'index'])->middleware('permission:numbers.view')->name('index');
        Route::post('/', [VirtualNumberController::class, 'store'])->middleware(['permission:numbers.manage', 'capability:virtual_numbers'])->name('store');
        Route::get('/{id}', [VirtualNumberController::class, 'show'])->middleware('permission:numbers.view')->name('show');
        Route::post('/{id}/cancel', [VirtualNumberController::class, 'cancel'])->middleware('permission:numbers.manage')->name('cancel');
    });

    // The workspace's media library. No plan feature gates it — the storage is
    // sold to anyone with the permission and the balance, and gating the page
    // that sells it on a capability only buyers have is the mistake the API Way
    // pages had to be walked back from. The exemption from subscription.active
    // is in EnsureSubscriptionActive, for the reason given there.
    Route::prefix('gallery')->name('gallery.')->group(function () {
        // Space, price and balance. Declared before `{id}` — and `{id}` pinned
        // to digits — because otherwise `PUT /gallery/storage` matches the
        // rename route with an id of "storage" and 404s on a lookup nobody can
        // explain. Readable with `gallery.view`: the meter is part of the
        // library, and an agent who cannot see why an upload was refused will
        // report it as a bug.
        Route::get('/storage', [GalleryStorageController::class, 'show'])->middleware('permission:gallery.view')->name('storage');
        Route::post('/storage/quote', [GalleryStorageController::class, 'quote'])->middleware('permission:gallery.view')->name('storage-quote');
        Route::put('/storage', [GalleryStorageController::class, 'update'])->middleware('permission:gallery.manage')->name('storage-update');
        Route::delete('/storage', [GalleryStorageController::class, 'destroy'])->middleware('permission:gallery.manage')->name('storage-cancel');

        // Folders organise; they never move bytes or change a URL. Deleting
        // one moves what it held up a level — see GalleryFolderService.
        Route::get('/folders', [GalleryFolderController::class, 'index'])->middleware('permission:gallery.view')->name('folders.index');
        Route::post('/folders', [GalleryFolderController::class, 'store'])->middleware('permission:gallery.manage')->name('folders.store');
        Route::put('/folders/{id}', [GalleryFolderController::class, 'update'])->whereNumber('id')->middleware('permission:gallery.manage')->name('folders.update');
        Route::delete('/folders/{id}', [GalleryFolderController::class, 'destroy'])->whereNumber('id')->middleware('permission:gallery.manage')->name('folders.destroy');
        Route::post('/move', [GalleryAssetController::class, 'move'])->middleware('permission:gallery.manage')->name('move');

        Route::get('/', [GalleryAssetController::class, 'index'])->middleware('permission:gallery.view')->name('index');
        Route::post('/', [GalleryAssetController::class, 'store'])->middleware('permission:gallery.manage')->name('store');
        // Files over PHP's one-request limit (64 MB), up to gallery.max_upload_mb, in pieces.
        Route::post('/uploads/chunks', [GalleryAssetController::class, 'uploadChunk'])->middleware('permission:gallery.manage')->name('upload-chunk');
        Route::put('/{id}', [GalleryAssetController::class, 'update'])->whereNumber('id')->middleware('permission:gallery.manage')->name('update');
        Route::delete('/{id}', [GalleryAssetController::class, 'destroy'])->whereNumber('id')->middleware('permission:gallery.manage')->name('destroy');
        Route::post('/{id}/keep', [GalleryAssetController::class, 'keep'])->whereNumber('id')->middleware('permission:gallery.manage')->name('keep');
    });

    // External apps the workspace connects its own accounts to: payment
    // gateways and pixels, used by the flow builder's Payment and Pixel nodes.
    // The list is readable with `flows.update` as well, because the builder's
    // pickers need it — the resource never carries a secret, and the webhook
    // URL only appears for `integrations.view`. Everything that writes a key is
    // `integrations.manage`, which editing a flow deliberately does not imply.
    Route::prefix('integrations')->name('integrations.')->group(function () {
        Route::get('/', [IntegrationController::class, 'index'])->middleware('permission:integrations.view|flows.update')->name('index');
        Route::post('/', [IntegrationController::class, 'store'])->middleware('permission:integrations.manage')->name('store');
        Route::put('/{id}', [IntegrationController::class, 'update'])->whereNumber('id')->middleware('permission:integrations.manage')->name('update');
        Route::post('/{id}/test', [IntegrationController::class, 'test'])->whereNumber('id')->middleware(['permission:integrations.manage', 'throttle:20,1'])->name('test');
        Route::delete('/{id}', [IntegrationController::class, 'destroy'])->whereNumber('id')->middleware('permission:integrations.manage')->name('destroy');
        Route::get('/{id}/payments', [IntegrationController::class, 'payments'])->whereNumber('id')->middleware('permission:integrations.view')->name('payments');
        Route::get('/{id}/invoices', [IntegrationController::class, 'invoices'])->whereNumber('id')->middleware('permission:integrations.view')->name('invoices');
    });

    // The workspace's Meta ad accounts (ad spend per ad, for cost per lead and
    // ROAS in Statistics → Sales). Connected through a Facebook popup — see
    // MetaAdsService; the popup lands on /oauth/facebook/callback.
    Route::prefix('meta-ads')->name('meta-ads.')->middleware('feature:'.Feature::MetaAds->value)->group(function () {
        Route::get('/', [MetaAdsController::class, 'index'])->middleware('permission:integrations.view')->name('index');
        Route::post('/oauth', [MetaAdsController::class, 'oauth'])->middleware(['permission:integrations.manage', 'throttle:20,1'])->name('oauth');
        Route::post('/sync', [MetaAdsController::class, 'sync'])->middleware(['permission:integrations.manage', 'throttle:6,1'])->name('sync');
        Route::put('/accounts/{id}', [MetaAdsController::class, 'update'])->whereNumber('id')->middleware('permission:integrations.manage')->name('update');
        Route::delete('/', [MetaAdsController::class, 'destroy'])->middleware('permission:integrations.manage')->name('destroy');
    });

    // The product catalog the "Agente IA com ações" node sells from, and the
    // orders it took. Behind the `catalog` plan feature — the pages, the API
    // and the node are one product. The literal paths are registered before
    // `/{id}`, which is numeric-only anyway.
    Route::middleware('feature:'.Feature::Catalog->value)->group(function () {
        Route::prefix('products')->name('products.')->group(function () {
            Route::get('/', [CatalogProductController::class, 'index'])->middleware('permission:products.view|flows.update')->name('index');
            Route::post('/', [CatalogProductController::class, 'store'])->middleware('permission:products.manage')->name('store');
            Route::post('/import/preview', [CatalogProductController::class, 'importPreview'])->middleware(['permission:products.manage', 'throttle:20,1'])->name('import-preview');
            Route::post('/import', [CatalogProductController::class, 'importCommit'])->middleware(['permission:products.manage', 'throttle:20,1'])->name('import');
            Route::get('/{id}', [CatalogProductController::class, 'show'])->whereNumber('id')->middleware('permission:products.view')->name('show');
            Route::put('/{id}', [CatalogProductController::class, 'update'])->whereNumber('id')->middleware('permission:products.manage')->name('update');
            Route::delete('/{id}', [CatalogProductController::class, 'destroy'])->whereNumber('id')->middleware('permission:products.manage')->name('destroy');
        });

        Route::prefix('orders')->name('orders.')->group(function () {
            Route::get('/', [CatalogOrderController::class, 'index'])->middleware('permission:orders.view')->name('index');
            Route::get('/{id}', [CatalogOrderController::class, 'show'])->whereNumber('id')->middleware('permission:orders.view')->name('show');
        });
    });

    // The reservation calendar: the services customers can book, every
    // booking (the AI's and the team's), and the team's answer to the ones
    // waiting on them. Behind the `reservations` plan feature — the page, the
    // API and the node's "Take reservations" are one product. The services
    // list is also readable with flows.update (the flow builder's picker).
    Route::middleware('feature:'.Feature::Reservations->value)->group(function () {
        Route::prefix('reservation-services')->name('reservation-services.')->group(function () {
            Route::get('/', [ReservableServiceController::class, 'index'])->middleware('permission:reservations.view|reservations.manage|flows.update')->name('index');
            Route::post('/', [ReservableServiceController::class, 'store'])->middleware('permission:reservations.manage')->name('store');
            Route::get('/{id}', [ReservableServiceController::class, 'show'])->whereNumber('id')->middleware('permission:reservations.view|reservations.manage')->name('show');
            Route::get('/{id}/availability', [ReservableServiceController::class, 'availability'])->whereNumber('id')->middleware('permission:reservations.view|reservations.manage|reservations.confirm')->name('availability');
            Route::put('/{id}', [ReservableServiceController::class, 'update'])->whereNumber('id')->middleware('permission:reservations.manage')->name('update');
            Route::delete('/{id}', [ReservableServiceController::class, 'destroy'])->whereNumber('id')->middleware('permission:reservations.manage')->name('destroy');
        });

        Route::prefix('reservations')->name('reservations.')->group(function () {
            Route::get('/', [ReservationController::class, 'index'])->middleware('permission:reservations.view|reservations.manage')->name('index');
            Route::get('/calendar', [ReservationController::class, 'calendar'])->middleware('permission:reservations.view|reservations.manage')->name('calendar');
            Route::post('/', [ReservationController::class, 'store'])->middleware('permission:reservations.manage')->name('store');
            Route::get('/{id}', [ReservationController::class, 'show'])->whereNumber('id')->middleware('permission:reservations.view|reservations.manage')->name('show');
            Route::put('/{id}', [ReservationController::class, 'update'])->whereNumber('id')->middleware('permission:reservations.manage')->name('update');
            Route::post('/{id}/status', [ReservationController::class, 'status'])->whereNumber('id')->middleware('permission:reservations.manage')->name('status');
            Route::post('/{id}/decision', [ReservationController::class, 'decision'])->whereNumber('id')->middleware('permission:reservations.confirm|reservations.manage')->name('decision');
            Route::delete('/{id}', [ReservationController::class, 'destroy'])->whereNumber('id')->middleware('permission:reservations.manage')->name('destroy');
        });

        Route::get('/conversations/{id}/reservations', [ReservationController::class, 'forConversation'])->whereNumber('id')
            ->middleware('permission:reservations.confirm|reservations.view|reservations.manage')->name('conversations.reservations');
    });

    // API keys — the one credential of the public API (/v1/*). One permission
    // for all three: listing names is harmless, but nobody without the right to
    // create or revoke a key has a reason to be here.
    Route::prefix('api-keys')->name('api-keys.')->middleware('permission:api-keys.manage')->group(function () {
        Route::get('/', [ApiKeyController::class, 'index'])->name('index');
        Route::post('/', [ApiKeyController::class, 'store'])->name('store');
        Route::delete('/{id}', [ApiKeyController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });

    // MCP — connecting an LLM client (Claude, Codex) to this workspace.
    //
    // ⚠️ The consent screen these serve is a route in the SPA, not a page here:
    // the dashboard holds a bearer token and sends no cookies, so a
    // server-rendered page would have no session to read. See
    // App\Services\Mcp\McpUrls::authorizationEndpoint().
    //
    // Listing and disconnecting need no `mcp.connect` — somebody who can see a
    // connection they think is wrong should not need a second permission to end
    // it, and the safe direction is always off.
    Route::prefix('mcp')->name('mcp.')->group(function () {
        Route::get('/authorize', [McpAuthorizeController::class, 'show'])
            ->middleware(['permission:mcp.connect', 'throttle:30,1'])->name('authorize.show');
        Route::post('/authorize', [McpAuthorizeController::class, 'store'])
            ->middleware(['permission:mcp.connect', 'throttle:30,1'])->name('authorize.store');

        Route::get('/connections', [McpConnectionController::class, 'index'])->name('connections.index');
        Route::delete('/connections/{id}', [McpConnectionController::class, 'destroy'])
            ->whereNumber('id')->name('connections.destroy');
        Route::get('/scopes', [McpConnectionController::class, 'scopes'])->name('scopes');
    });

    Route::middleware('feature:'.Feature::Chat->value)->group(function () {
        Route::get('/messages', [MessageController::class, 'index']);
        // Message search runs here rather than over the client's own cache —
        // see MessageController::search(). Throttled because it is wired to a
        // text box: a debounce keeps the normal case to a few calls per phrase,
        // and this bounds the abnormal one.
        Route::get('/messages/search', [MessageController::class, 'search'])->middleware('throttle:90,1');
        // The last messages of the most recent threads, in one request — what a
        // browser with an empty cache asks for instead of the whole history.
        Route::get('/messages/recent', [MessageController::class, 'recent'])->middleware('throttle:30,1,messages-recent');

        Route::get('/conversations', [ConversationController::class, 'index']);
        Route::post('/conversations', [ConversationController::class, 'store']);
        Route::post('/conversations/compose-email', [ConversationController::class, 'composeEmail']);
        // Suggestions for the composer's "To" box: CRM customers with an
        // address and the people already e-mailed. Wired to a text box.
        Route::get('/email/recipients', [EmailRecipientController::class, 'index'])->middleware('throttle:120,1,email-recipients');
        // E-mail templates (shared ones need email-templates.manage, checked
        // in the controller since a personal one needs nothing) and the
        // person's own signature.
        Route::get('/email/templates', [EmailTemplateController::class, 'index']);
        Route::post('/email/templates', [EmailTemplateController::class, 'store'])->middleware('throttle:60,1,email-templates');
        Route::put('/email/templates/{id}', [EmailTemplateController::class, 'update'])->middleware('throttle:60,1,email-templates');
        Route::delete('/email/templates/{id}', [EmailTemplateController::class, 'destroy']);
        Route::get('/email/signature', [EmailSignatureController::class, 'show']);
        Route::put('/email/signature', [EmailSignatureController::class, 'update'])->middleware('throttle:30,1,email-signature');
        // The cleaned version of an HTML e-mail, for the preview beside the code.
        Route::post('/email/html-preview', EmailPreviewController::class)->middleware('throttle:120,1,email-html-preview');
        Route::get('/conversations/{id}', [ConversationController::class, 'show']);
        Route::get('/conversations/{id}/variables', [ConversationController::class, 'variables']);
        Route::get('/conversations/{id}/participants', [ConversationController::class, 'participants']);
        // The thread's own history, paged. Commented out for as long as the
        // client mirrored every message it could reach into IndexedDB; that is
        // the read path being retired, and this is what replaces it.
        Route::get('/conversations/{id}/messages', [ConversationController::class, 'messages'])->whereNumber('id');
        // Every outbound path is gated on the channel's session window: on
        // WhatsApp Official / TikTok a late message is refused here instead of
        // being stored and silently dropped by the platform.
        Route::middleware('messaging.window')->group(function () {
            Route::post('/conversations/{id}/send-message', [ConversationController::class, 'sendMessage']);
            Route::post('/conversations/{id}/send-image', [ConversationController::class, 'sendImage']);
            Route::post('/conversations/{id}/send-audio', [ConversationController::class, 'sendAudio']);
            Route::post('/conversations/{id}/send-video', [ConversationController::class, 'sendVideo']);
            // A video bigger than PHP takes in one request (up to 200 MB),
            // uploaded in pieces before the send that names it. See ComposerVideo.
            Route::post('/conversations/{id}/video-upload', [ConversationController::class, 'uploadVideoChunk']);
            Route::post('/conversations/{id}/send-document', [ConversationController::class, 'sendDocument']);
            Route::post('/conversations/{id}/send-interactive', [ConversationController::class, 'sendInteractive']);
        });
        Route::get('/conversations/{id}/read', [ConversationController::class, 'read']);
        // Called on a timer by every open composer, and each call is an
        // outbound request to the channel — throttled so a stuck client cannot
        // turn one agent's keyboard into a rate-limit problem on the account.
        // The ceiling is well above the fastest channel's pace (Telegram, every
        // 4s ≈ 15/min) across a handful of threads at once.
        Route::post('/conversations/{id}/typing', [ConversationController::class, 'typing'])
            ->middleware('throttle:90,1');
        Route::post('/conversations/bulk-status', [ConversationController::class, 'bulkUpdateStatus']);
        Route::post('/conversations/{id}/accept', [ConversationController::class, 'accept']);
        Route::post('/conversations/{id}/resolve', [ConversationController::class, 'resolve']);
        // Mute silences notifications for a thread; any tenant member may
        // toggle it, including on an unassigned group nobody owns yet.
        Route::post('/conversations/{id}/mute', [ConversationController::class, 'mute']);
        Route::delete('/conversations/{id}/mute', [ConversationController::class, 'unmute']);
        // Exclusive: the thread stays in every agent's list but only its
        // handler and the owners can read it. Gated in the controller on
        // being the handler (or an owner), like transfer.
        Route::post('/conversations/{id}/exclusive', [ConversationController::class, 'makeExclusive']);
        Route::delete('/conversations/{id}/exclusive', [ConversationController::class, 'removeExclusive']);

        // WhatsApp calls answered in the dashboard (CallService). Seeing who is
        // on the phone is open to everyone on the connection; being rung for
        // and answering a call is `calls.answer`. Heartbeat runs every few
        // seconds per call, hence its own, looser throttle.
        Route::get('/calls/active', [CallController::class, 'active']);
        Route::get('/calls/{id}', [CallController::class, 'show'])->whereNumber('id');
        Route::middleware('permission:calls.answer')->group(function () {
            Route::post('/calls/{id}/claim', [CallController::class, 'claim'])->whereNumber('id');
            Route::post('/calls/{id}/answer', [CallController::class, 'answer'])->whereNumber('id');
            Route::post('/calls/{id}/accept', [CallController::class, 'accept'])->whereNumber('id');
            Route::post('/calls/{id}/decline', [CallController::class, 'decline'])->whereNumber('id');
            Route::post('/calls/{id}/hangup', [CallController::class, 'hangup'])->whereNumber('id');
            Route::post('/calls/{id}/heartbeat', [CallController::class, 'heartbeat'])->whereNumber('id')->middleware('throttle:30,1,call-heartbeat');
            // The recording, uploaded in pieces by the browser on the call.
            Route::post('/calls/{id}/recording', [CallController::class, 'recordingPiece'])->whereNumber('id')->middleware('throttle:60,1,call-recording');
            Route::post('/calls/{id}/recording/complete', [CallController::class, 'recordingComplete'])->whereNumber('id');
        });

        // Removing a group drops its inbound messages at ingest; the group's
        // contact (name, photo) carries on being maintained either way.
        Route::get('/groups/removed', [GroupController::class, 'removed']);
        Route::post('/groups/{id}/remove', [GroupController::class, 'remove']);
        Route::delete('/groups/{id}/remove', [GroupController::class, 'restore']);
        Route::get('/conversations/{id}/transfer-targets', [ConversationController::class, 'transferTargets'])
            ->middleware('permission:conversations.transfer');
        Route::post('/conversations/{id}/transfer', [ConversationController::class, 'transfer'])
            ->middleware('permission:conversations.transfer');
        // Transfer's mirror image: claim an active thread that belongs to
        // someone else. Gated on connection access only — the caller is not the
        // assignee, which is the whole point of the action.
        Route::post('/conversations/{id}/take-over', [ConversationController::class, 'takeOver'])
            ->middleware('permission:conversations.take-over');
        // Open a closed thread again. Its own permission (a workspace that
        // wants "closed means closed" takes it away); beyond that, connection
        // access like take-over. The latest thread only, and inside the
        // channel's reply window where there is one — see ConversationReopen.
        Route::post('/conversations/{id}/reopen', [ConversationController::class, 'reopen'])
            ->middleware('permission:conversations.reopen');
        // Steering one conversation's automation by hand: start a flow of the
        // agent's choosing, pause the one that is running, resume it. Its own
        // permission, because starting a flow can charge a customer or hand the
        // thread to an AI — not something every seat should do by default
        // forever, even though every seat gets it on the day it ships.
        Route::middleware(['feature:flow', 'permission:conversations.manage-flow'])->group(function () {
            Route::get('/conversations/{id}/flows', [ConversationFlowController::class, 'options']);
            Route::post('/conversations/{id}/flow/trigger', [ConversationFlowController::class, 'trigger'])->middleware('throttle:30,1');
            Route::post('/conversations/{id}/flow/pause', [ConversationFlowController::class, 'pause']);
            Route::post('/conversations/{id}/flow/resume', [ConversationFlowController::class, 'resume']);
        });
        // Suggestions run on the tenant's AI Hub agents, so the plan must
        // include the hub feature.
        Route::post('/conversations/{id}/ai-suggest', [AiSuggestController::class, 'suggest'])->middleware(['feature:ai_agent_hub', 'throttle:15,1']);
        Route::post('/conversations/{id}/tags', [ConversationController::class, 'syncTags']);
        Route::put('/conversations/{id}/messages/{message_id}', [ConversationController::class, 'editMessage']);
        Route::delete('/conversations/{id}/messages/{message_id}', [ConversationController::class, 'deleteMessage']);
        Route::get('/conversations/{id}/messages/{message_id}/email-html', [ConversationController::class, 'emailHtml']);
        Route::post('/conversations/{id}/messages/{message_id}/forward', [ConversationController::class, 'forwardEmail'])->middleware('throttle:30,1,email-forward');

        // Internal notes about a thread. Never leave the dashboard; any member
        // holding the connection may write one, only the author (or an owner)
        // may change it.
        Route::get('/conversations/{id}/notes', [ConversationNoteController::class, 'index']);
        Route::post('/conversations/{id}/notes', [ConversationNoteController::class, 'store']);
        Route::put('/conversations/{id}/notes/{note_id}', [ConversationNoteController::class, 'update']);
        Route::delete('/conversations/{id}/notes/{note_id}', [ConversationNoteController::class, 'destroy']);

        // Starring bookmarks a message for the whole workspace. Like mute, any
        // member may toggle it — including on a thread nobody has accepted.
        Route::get('/starred-messages', [StarredMessageController::class, 'index']);
        Route::post('/conversations/{id}/messages/{message_id}/star', [StarredMessageController::class, 'store']);
        Route::delete('/conversations/{id}/messages/{message_id}/star', [StarredMessageController::class, 'destroy']);

        Route::get('/tags', [TagController::class, 'index']);

        Route::get('/quick-messages', [QuickMessageController::class, 'index']);
        Route::post('/quick-messages', [QuickMessageController::class, 'store']);
        Route::put('/quick-messages/{quick_message}', [QuickMessageController::class, 'update']);
        Route::delete('/quick-messages/{quick_message}', [QuickMessageController::class, 'destroy']);

        Route::get('/contacts', [ContactController::class, 'index']);
        Route::post('/contacts', [ContactController::class, 'store']);
        Route::put('/contacts/{id}', [ContactController::class, 'update'])->middleware('permission:contacts.update');
        // Tags that stay with the person. Same tag vocabulary as
        // /conversations/{id}/tags, different lifetime — see
        // ContactController@syncTags.
        Route::post('/contacts/{id}/tags', [ContactController::class, 'syncTags'])->middleware('permission:contacts.update');
        // CRM (the `crm` plan feature): the customer above the channel
        // contacts (one per person), the companies they work for, custom
        // fields, leads, deals on pipeline boards, follow-up tasks, logged
        // activity, insights and automations.
        Route::middleware(['feature:crm', 'user.locale'])->group(function () {
            Route::get('/contacts/{id}/customer', [CustomerController::class, 'forContact'])->middleware('permission:customers.view');
            Route::prefix('customers')->group(function () {
                Route::get('/', [CustomerController::class, 'index'])->middleware('permission:customers.view');
                // Bulk changes and spreadsheets in — before the {id} routes.
                Route::post('/bulk', [CrmBulkController::class, 'customers'])->middleware(['permission:customers.update|customers.delete', 'throttle:30,1']);
                Route::post('/import/preview', [CustomerImportController::class, 'preview'])->middleware(['permission:crm-data.import', 'throttle:20,1']);
                Route::post('/import/review', [CustomerImportController::class, 'review'])->middleware(['permission:crm-data.import', 'throttle:60,1,crm-import-review']);
                Route::post('/import', [CustomerImportController::class, 'commit'])->middleware(['permission:crm-data.import', 'throttle:20,1']);
                Route::get('/owners', [CustomerController::class, 'owners'])->middleware('permission:customers.view|companies.view|leads.view|deals.view|crm-tasks.manage');
                Route::post('/', [CustomerController::class, 'store'])->middleware('permission:customers.update');
                Route::get('/{id}', [CustomerController::class, 'show'])->middleware('permission:customers.view');
                Route::put('/{id}', [CustomerController::class, 'update'])->middleware('permission:customers.update');
                Route::delete('/{id}', [CustomerController::class, 'destroy'])->middleware('permission:customers.delete');
                Route::get('/{id}/conversations', [CustomerController::class, 'conversations'])->middleware('permission:customers.view');
                Route::get('/{id}/timeline', [CustomerController::class, 'timeline'])->middleware('permission:customers.view');
                Route::get('/{id}/duplicates', [CustomerController::class, 'duplicates'])->middleware('permission:customers.view');
                Route::post('/{id}/tags', [CustomerController::class, 'syncTags'])->middleware('permission:customers.update');
                Route::post('/{id}/contacts', [CustomerController::class, 'linkContact'])->middleware('permission:customers.update');
                Route::delete('/{id}/contacts/{contactId}', [CustomerController::class, 'unlinkContact'])->middleware('permission:customers.update');
                Route::post('/{id}/merge', [CustomerController::class, 'merge'])->middleware('permission:customers.merge');
                Route::post('/{id}/relationships', [CustomerController::class, 'addRelationship'])->middleware('permission:customers.update');
                Route::delete('/{id}/relationships/{relatedId}', [CustomerController::class, 'removeRelationship'])->middleware('permission:customers.update');
            });
            Route::prefix('companies')->group(function () {
                Route::get('/', [CompanyController::class, 'index'])->middleware('permission:companies.view');
                Route::post('/', [CompanyController::class, 'store'])->middleware('permission:companies.manage');
                Route::get('/{id}', [CompanyController::class, 'show'])->middleware('permission:companies.view');
                Route::put('/{id}', [CompanyController::class, 'update'])->middleware('permission:companies.manage');
                Route::delete('/{id}', [CompanyController::class, 'destroy'])->middleware('permission:companies.manage');
            });
            // Prospecting (the `prospecting` plan feature, inside the CRM):
            // businesses by segment and city from the CNPJ register and
            // Overture Maps, their websites read for WhatsApp, imported into
            // the CRM. Paid from the prepaid balance per business delivered;
            // the throttle only stops a runaway script, not a busy workspace.
            Route::prefix('prospecting')->middleware(['feature:prospecting', 'permission:prospecting.use'])->group(function () {
                Route::get('/meta', [ProspectingController::class, 'meta']);
                Route::get('/cnaes', [ProspectingController::class, 'cnaes']);
                Route::get('/categories', [ProspectingController::class, 'categories']);
                Route::get('/municipalities', [ProspectingController::class, 'municipalities']);
                Route::get('/searches', [ProspectingController::class, 'index']);
                Route::post('/searches', [ProspectingController::class, 'store'])->middleware('throttle:60,1,prospecting-search');
                Route::get('/searches/{id}', [ProspectingController::class, 'show'])->whereNumber('id');
                Route::delete('/searches/{id}', [ProspectingController::class, 'destroy'])->whereNumber('id');
                Route::get('/searches/{id}/prospects', [ProspectingController::class, 'prospects'])->whereNumber('id');
                Route::get('/searches/{id}/points', [ProspectingController::class, 'points'])->whereNumber('id');
                Route::post('/prospects/import', [ProspectingController::class, 'import'])->middleware('permission:leads.manage', 'permission:customers.update');
                Route::get('/prospects/{id}', [ProspectingController::class, 'prospect'])->whereNumber('id');
                Route::post('/prospects/{id}/discard', [ProspectingController::class, 'discard'])->whereNumber('id');
            });
            // CRM data out, as CSV.
            // Spreadsheets brought in, and taking a wrong one back.
            Route::prefix('crm/imports')->middleware('permission:crm-data.import')->group(function () {
                Route::get('/', [ImportHistoryController::class, 'index']);
                Route::get('/{id}/undo', [ImportHistoryController::class, 'preview'])->whereNumber('id');
                Route::post('/{id}/undo', [ImportHistoryController::class, 'undo'])->whereNumber('id')->middleware('throttle:10,1,crm-import-undo');
            });
            Route::get('/crm/export/{entity}', [CrmExportController::class, 'download'])
                ->middleware(['permission:crm-data.export', 'throttle:20,1']);
            Route::get('/crm/custom-fields', [CustomFieldController::class, 'index'])->middleware('permission:customers.view|leads.view');
            Route::middleware('permission:crm-settings.manage')->group(function () {
                Route::post('/crm/custom-fields', [CustomFieldController::class, 'store']);
                Route::put('/crm/custom-fields/{id}', [CustomFieldController::class, 'update']);
                Route::delete('/crm/custom-fields/{id}', [CustomFieldController::class, 'destroy']);
            });

            Route::get('/customers/{id}/sales', [CustomerSalesController::class, 'show'])->middleware('permission:customers.view');

            // Insights (phase 3): the overview, the reports, segments, saved
            // views, lead scoring, bulk changes and sales data out.
            Route::get('/crm/overview', [CrmReportController::class, 'overview'])->middleware('permission:leads.view|deals.view|crm-tasks.manage');
            Route::prefix('crm/reports')->middleware('permission:crm-reports.view')->group(function () {
                Route::get('/sales', [CrmReportController::class, 'sales']);
                Route::get('/sources', [CrmReportController::class, 'sources']);
                Route::get('/pipeline', [CrmReportController::class, 'pipeline']);
                Route::get('/forecast', [CrmReportController::class, 'forecast']);
                Route::get('/activities', [CrmReportController::class, 'activities']);
            });

            Route::prefix('crm/segments')->group(function () {
                Route::get('/', [SegmentController::class, 'index'])->middleware('permission:customers.view');
                Route::post('/preview', [SegmentController::class, 'preview'])->middleware('permission:customers.view');
                Route::post('/', [SegmentController::class, 'store'])->middleware('permission:segments.manage');
                Route::get('/{id}', [SegmentController::class, 'show'])->middleware('permission:customers.view');
                Route::put('/{id}', [SegmentController::class, 'update'])->middleware('permission:segments.manage');
                Route::delete('/{id}', [SegmentController::class, 'destroy'])->middleware('permission:segments.manage');
            });

            Route::prefix('crm/views')->middleware('permission:customers.view|companies.view|leads.view|deals.view|crm-tasks.manage')->group(function () {
                Route::get('/', [SavedViewController::class, 'index']);
                Route::post('/', [SavedViewController::class, 'store']);
                Route::put('/{id}', [SavedViewController::class, 'update']);
                Route::delete('/{id}', [SavedViewController::class, 'destroy']);
            });

            Route::get('/crm/lead-scoring', [LeadScoringController::class, 'show'])->middleware('permission:leads.view|crm-settings.manage');
            Route::put('/crm/lead-scoring', [LeadScoringController::class, 'update'])->middleware('permission:crm-settings.manage');

            // CRM automations: trigger → conditions → actions, with the
            // history of every run (phase 4).
            Route::prefix('crm/automations')->middleware('permission:crm-automations.manage')->group(function () {
                Route::get('/', [CrmAutomationController::class, 'index']);
                Route::get('/meta', [CrmAutomationController::class, 'meta']);
                Route::get('/runs', [CrmAutomationController::class, 'runs']);
                Route::post('/', [CrmAutomationController::class, 'store']);
                Route::get('/{id}', [CrmAutomationController::class, 'show'])->whereNumber('id');
                Route::put('/{id}', [CrmAutomationController::class, 'update'])->whereNumber('id');
                Route::delete('/{id}', [CrmAutomationController::class, 'destroy'])->whereNumber('id');
                Route::get('/{id}/runs', [CrmAutomationController::class, 'runs'])->whereNumber('id');
            });

            Route::post('/leads/bulk', [CrmBulkController::class, 'leads'])->middleware(['permission:leads.manage|leads.delete', 'throttle:30,1']);
            Route::post('/deals/bulk', [CrmBulkController::class, 'deals'])->middleware(['permission:deals.manage|deals.delete', 'throttle:30,1']);
            Route::post('/crm/tasks/bulk', [CrmBulkController::class, 'tasks'])->middleware(['permission:crm-tasks.manage', 'throttle:30,1']);

            // Groups of leads (a chain and its branches, a region…). What the
            // Companies page used to be: a lead is the business itself.
            Route::prefix('lead-groups')->group(function () {
                Route::get('/', [LeadGroupController::class, 'index'])->middleware('permission:leads.view');
                Route::post('/', [LeadGroupController::class, 'store'])->middleware('permission:leads.manage');
                Route::get('/{id}', [LeadGroupController::class, 'show'])->middleware('permission:leads.view');
                Route::put('/{id}', [LeadGroupController::class, 'update'])->middleware('permission:leads.manage');
                Route::delete('/{id}', [LeadGroupController::class, 'destroy'])->middleware('permission:leads.manage');
            });

            Route::prefix('leads')->group(function () {
                Route::get('/', [LeadController::class, 'index'])->middleware('permission:leads.view');
                // A spreadsheet of leads: preview, review, import — before the {id} routes.
                Route::post('/import/preview', [LeadImportController::class, 'preview'])->middleware(['permission:crm-data.import', 'permission:leads.manage', 'throttle:20,1']);
                Route::post('/import/review', [LeadImportController::class, 'review'])->middleware(['permission:crm-data.import', 'permission:leads.manage', 'throttle:60,1,crm-import-review']);
                Route::post('/import', [LeadImportController::class, 'commit'])->middleware(['permission:crm-data.import', 'permission:leads.manage', 'throttle:20,1']);
                Route::post('/', [LeadController::class, 'store'])->middleware('permission:leads.manage');
                Route::get('/{id}', [LeadController::class, 'show'])->middleware('permission:leads.view');
                Route::put('/{id}', [LeadController::class, 'update'])->middleware('permission:leads.manage');
                Route::post('/{id}/convert', [LeadController::class, 'convert'])->middleware('permission:leads.manage|deals.manage');
                Route::delete('/{id}', [LeadController::class, 'destroy'])->middleware('permission:leads.delete');
            });

            Route::prefix('deals')->group(function () {
                Route::get('/', [DealController::class, 'index'])->middleware('permission:deals.view');
                Route::get('/board', [DealController::class, 'board'])->middleware('permission:deals.view');
                Route::post('/', [DealController::class, 'store'])->middleware('permission:deals.manage');
                Route::get('/{id}', [DealController::class, 'show'])->middleware('permission:deals.view');
                Route::put('/{id}', [DealController::class, 'update'])->middleware('permission:deals.manage');
                Route::post('/{id}/move', [DealController::class, 'move'])->middleware('permission:deals.manage');
                Route::delete('/{id}', [DealController::class, 'destroy'])->middleware('permission:deals.delete');
            });

            Route::get('/crm/pipelines', [PipelineController::class, 'index'])->middleware('permission:deals.view|pipelines.manage');
            Route::middleware('permission:pipelines.manage')->prefix('crm/pipelines')->group(function () {
                Route::post('/', [PipelineController::class, 'store']);
                Route::put('/{id}', [PipelineController::class, 'update']);
                Route::delete('/{id}', [PipelineController::class, 'destroy']);
                Route::post('/{id}/stages', [PipelineController::class, 'storeStage']);
                Route::put('/{id}/stages/order', [PipelineController::class, 'orderStages']);
                Route::put('/{id}/stages/{stageId}', [PipelineController::class, 'updateStage']);
                Route::delete('/{id}/stages/{stageId}', [PipelineController::class, 'destroyStage']);
            });

            Route::middleware('permission:crm-tasks.manage')->prefix('crm/tasks')->group(function () {
                Route::get('/', [CrmTaskController::class, 'index']);
                Route::post('/', [CrmTaskController::class, 'store']);
                Route::put('/{id}', [CrmTaskController::class, 'update']);
                Route::post('/{id}/complete', [CrmTaskController::class, 'complete']);
                Route::post('/{id}/reopen', [CrmTaskController::class, 'reopen']);
                Route::delete('/{id}', [CrmTaskController::class, 'destroy']);
            });

            Route::middleware('permission:crm-activities.manage')->prefix('crm/activities')->group(function () {
                Route::get('/', [CrmActivityController::class, 'index']);
                Route::post('/', [CrmActivityController::class, 'store']);
                Route::put('/{id}', [CrmActivityController::class, 'update']);
                Route::delete('/{id}', [CrmActivityController::class, 'destroy']);
            });
        });


        // Tag routes - protected by permissions
        Route::post('/tags', [TagController::class, 'store'])->middleware('permission:tags.create');
        Route::put('/tags/{id}', [TagController::class, 'update'])->middleware('permission:tags.update');
        Route::delete('/tags/{id}', [TagController::class, 'destroy'])->middleware('permission:tags.delete');

        // WhatsApp message templates (Cloud API). CRUD is proxied to Meta; send
        // supports re-engaging outside the 24h window (existing conv or new number).
        Route::get('/templates', [MessageTemplateController::class, 'index'])->middleware('permission:templates.view');
        Route::post('/templates', [MessageTemplateController::class, 'store'])->middleware('permission:templates.create');
        // Media headers (incl. carousel cards) are created from an uploaded
        // sample, not a URL — this returns the handle `store` then references.
        Route::post('/templates/media', [MessageTemplateController::class, 'media'])->middleware('permission:templates.create');
        Route::delete('/templates/{name}', [MessageTemplateController::class, 'destroy'])->middleware('permission:templates.delete');
        Route::post('/templates/send', [MessageTemplateController::class, 'send'])->middleware('permission:templates.send');

        // Broadcast campaigns. Sending is a separate permission from creating:
        // drafting a blast and actually firing it at thousands of customers are
        // very different levels of trust.
        //
        // Their own plan feature on top of `chat`, so mass sending can be sold
        // separately from the inbox — the send-to-selection route included,
        // since it is the same engine reached from the inbox.
        Route::middleware('feature:'.Feature::Campaigns->value)->group(function () {
            Route::get('/broadcasts', [BroadcastController::class, 'index'])->middleware('permission:broadcasts.view');
            Route::post('/broadcasts', [BroadcastController::class, 'store'])->middleware('permission:broadcasts.create');
            // One message into the active threads selected in the inbox (optionally
            // resolving each). It creates a campaign and starts it in one click, so
            // it needs both halves of the create/send split `store` + `start` do.
            Route::post('/broadcasts/conversations', [BroadcastController::class, 'storeForConversations'])
                ->middleware(['permission:broadcasts.create', 'permission:broadcasts.send']);
            // One e-mail to CRM customers picked on the customer list. Same
            // create-and-start in one click as above, plus the customer list's
            // own gates (`crm`, customers.view).
            Route::post('/broadcasts/customers', [BroadcastController::class, 'storeForCustomers'])
                ->middleware(['feature:'.Feature::Crm->value, 'permission:customers.view', 'permission:broadcasts.create', 'permission:broadcasts.send', 'throttle:20,1,broadcast-customers']);
            Route::get('/broadcasts/{id}', [BroadcastController::class, 'show'])->middleware('permission:broadcasts.view');
            Route::get('/broadcasts/{id}/recipients', [BroadcastController::class, 'recipients'])->middleware('permission:broadcasts.view');
            Route::put('/broadcasts/{id}', [BroadcastController::class, 'update'])->middleware('permission:broadcasts.create');
            Route::delete('/broadcasts/{id}', [BroadcastController::class, 'destroy'])->middleware('permission:broadcasts.delete');
            Route::post('/broadcasts/{id}/start', [BroadcastController::class, 'start'])->middleware('permission:broadcasts.send');
            Route::post('/broadcasts/{id}/pause', [BroadcastController::class, 'pause'])->middleware('permission:broadcasts.send');
            Route::post('/broadcasts/{id}/resume', [BroadcastController::class, 'resume'])->middleware('permission:broadcasts.send');
            Route::post('/broadcasts/{id}/cancel', [BroadcastController::class, 'cancel'])->middleware('permission:broadcasts.send');
            Route::post('/broadcasts/{id}/retry-failed', [BroadcastController::class, 'retryFailed'])->middleware('permission:broadcasts.send');

            // E-mail campaigns through Amazon SES: the workspace's sender
            // domains, and what its campaign e-mails cost (plan allowance,
            // then the balance). The summary is read by the campaign wizard
            // too, so either permission opens it.
            Route::get('/email-sending', [\App\Http\Controllers\Api\Email\EmailSendingController::class, 'summary'])
                ->middleware('permission:broadcasts.view|email-domains.manage');
            Route::post('/email-sending/domains', [\App\Http\Controllers\Api\Email\EmailSendingController::class, 'store'])
                ->middleware(['permission:email-domains.manage', 'throttle:20,1,email-domains']);
            Route::post('/email-sending/domains/{id}/refresh', [\App\Http\Controllers\Api\Email\EmailSendingController::class, 'refresh'])
                ->whereNumber('id')
                ->middleware(['permission:email-domains.manage', 'throttle:30,1,email-domains-refresh']);
            Route::delete('/email-sending/domains/{id}', [\App\Http\Controllers\Api\Email\EmailSendingController::class, 'destroy'])
                ->whereNumber('id')
                ->middleware('permission:email-domains.manage');
        });

        // Instagram publishing. Two id spaces meet here and are kept apart by
        // the path: `/instagram/posts/{post}` is one of our rows (a draft or a
        // schedule), `/instagram/accounts/{connection}/media/{mediaId}` is a
        // post that already lives on Instagram. Everything about a live post
        // needs the connection, because the account's token is what authorises
        // the call.
        //
        // Posting and comment moderation are separate jobs with separate
        // permissions: the account list and the account itself open to either,
        // so someone who only moderates comments still reaches the account.
        //
        // Each network is its own plan feature on top of `chat`
        // (Feature::splitFromChat()), so a plan can sell them one by one.
        Route::prefix('instagram')->middleware('feature:'.Feature::InstagramManagement->value)->group(function () {
            Route::get('/accounts', [InstagramAccountController::class, 'index'])->middleware('permission:instagram-posts.view|instagram-comments.manage');
            Route::get('/accounts/{connection}', [InstagramAccountController::class, 'show'])->middleware('permission:instagram-posts.view|instagram-comments.manage');
            // One card's profile (followers, following, posts), cached an hour.
            Route::get('/accounts/{connection}/profile', [InstagramAccountController::class, 'profile'])->middleware('permission:instagram-posts.view|instagram-comments.manage');

            Route::get('/accounts/{connection}/posts', [InstagramPostController::class, 'index'])->middleware('permission:instagram-posts.view');
            Route::post('/accounts/{connection}/posts', [InstagramPostController::class, 'store'])->middleware('permission:instagram-posts.create');
            // Media has to exist at a public URL before a post can reference it
            // — Meta fetches images, it does not accept them.
            Route::post('/accounts/{connection}/uploads', [InstagramPostController::class, 'upload'])->middleware('permission:instagram-posts.create');
            // Videos over PHP's one-request limit (64 MB), up to 100 MB, in 8 MB pieces.
            Route::post('/accounts/{connection}/uploads/chunks', [InstagramPostController::class, 'uploadChunk'])->middleware(['permission:instagram-posts.create', 'throttle:600,1']);

            Route::get('/posts/{post}', [InstagramPostController::class, 'show'])->middleware('permission:instagram-posts.view');
            Route::put('/posts/{post}', [InstagramPostController::class, 'update'])->middleware('permission:instagram-posts.create');
            Route::delete('/posts/{post}', [InstagramPostController::class, 'destroy'])->middleware('permission:instagram-posts.delete');
            Route::post('/posts/{post}/publish', [InstagramPostController::class, 'publish'])->middleware('permission:instagram-posts.publish');

            // Comment moderation on a live post. Read is bundled with viewing
            // posts; every write needs the moderation permission. Off while
            // Meta reviews the comment permissions (config/social.php) —
            // publishing above stays on.
            Route::get('/accounts/{connection}/media/{media}/comments', [InstagramCommentController::class, 'index'])->middleware(['social:instagram_comments', 'permission:instagram-posts.view']);
            Route::middleware(['social:instagram_comments', 'permission:instagram-comments.manage'])->group(function () {
                // The account's Comments section: its latest comments in one list.
                Route::get('/accounts/{connection}/comments', [InstagramCommentController::class, 'inbox']);
                Route::post('/accounts/{connection}/comments/{comment}/replies', [InstagramCommentController::class, 'reply']);
                Route::patch('/accounts/{connection}/comments/{comment}', [InstagramCommentController::class, 'update']);
                Route::delete('/accounts/{connection}/comments/{comment}', [InstagramCommentController::class, 'destroy']);
                Route::patch('/accounts/{connection}/media/{media}/comments', [InstagramCommentController::class, 'setCommentsEnabled']);

                // "Comentário → Direct": rules that answer a comment with a DM.
                Route::get('/accounts/{connection}/comment-automations', [InstagramCommentAutomationController::class, 'index']);
                Route::post('/accounts/{connection}/comment-automations', [InstagramCommentAutomationController::class, 'store']);
                Route::put('/accounts/{connection}/comment-automations/{automation}', [InstagramCommentAutomationController::class, 'update']);
                Route::delete('/accounts/{connection}/comment-automations/{automation}', [InstagramCommentAutomationController::class, 'destroy']);
            });
        });

        // Read and starred marks on comments, shared by the Instagram, YouTube
        // and TikTok Comments sections (none of the platforms has either).
        // The moderation permission and the plan feature of each platform are
        // checked inside — the platform is a route parameter, so a middleware
        // cannot name the feature.
        Route::patch('/social/{platform}/accounts/{account}/comments/{comment}/marks', [CommentMarkController::class, 'update'])
            ->whereIn('platform', \App\Services\Social\CommentMarks::PLATFORMS);
        Route::post('/social/{platform}/accounts/{account}/comments/marks', [CommentMarkController::class, 'markRead'])
            ->whereIn('platform', \App\Services\Social\CommentMarks::PLATFORMS);

        // "Responder com IA" on a comment: a draft for the reply box, never a
        // post. Same checks inside as the marks above.
        Route::middleware('feature:'.Feature::AiAgentHub->value)->group(function () {
            Route::post('/social/{platform}/accounts/{account}/comments/{comment}/ai-draft', [CommentAiDraftController::class, 'draft'])
                ->whereIn('platform', \App\Services\Social\CommentMarks::PLATFORMS)
                ->middleware('throttle:20,1');
            Route::get('/social/{platform}/accounts/{account}/ai-agent', [CommentAiDraftController::class, 'agent'])
                ->whereIn('platform', \App\Services\Social\CommentMarks::PLATFORMS);
            Route::put('/social/{platform}/accounts/{account}/ai-agent', [CommentAiDraftController::class, 'linkAgent'])
                ->whereIn('platform', \App\Services\Social\CommentMarks::PLATFORMS);
        });

        // TikTok publishing, on the TikTok inbox connections — the same shape
        // as Instagram's: `/tiktok/posts/{post}` is one of our rows,
        // `/tiktok/accounts/{connection}/videos/{video}` a live post. Live
        // posts are read only; the Accounts API neither edits nor deletes them.
        Route::prefix('tiktok')->middleware(['social:tiktok', 'feature:'.Feature::TiktokManagement->value])->group(function () {
            Route::get('/accounts', [TikTokAccountController::class, 'index'])->middleware('permission:tiktok-posts.view|tiktok-comments.manage');
            Route::get('/accounts/{connection}', [TikTokAccountController::class, 'show'])->middleware('permission:tiktok-posts.view|tiktok-comments.manage');
            Route::get('/accounts/{connection}/profile', [TikTokAccountController::class, 'profile'])->middleware('permission:tiktok-posts.view|tiktok-comments.manage');

            Route::get('/accounts/{connection}/posts', [TikTokPostController::class, 'index'])->middleware('permission:tiktok-posts.view|tiktok-comments.manage');
            Route::post('/accounts/{connection}/posts', [TikTokPostController::class, 'store'])->middleware('permission:tiktok-posts.create');
            Route::post('/accounts/{connection}/uploads', [TikTokPostController::class, 'upload'])->middleware('permission:tiktok-posts.create');
            Route::post('/accounts/{connection}/uploads/chunks', [TikTokPostController::class, 'uploadChunk'])->middleware(['permission:tiktok-posts.create', 'throttle:600,1']);

            Route::get('/posts/{post}', [TikTokPostController::class, 'show'])->middleware('permission:tiktok-posts.view');
            Route::put('/posts/{post}', [TikTokPostController::class, 'update'])->middleware('permission:tiktok-posts.create');
            Route::delete('/posts/{post}', [TikTokPostController::class, 'destroy'])->middleware('permission:tiktok-posts.delete');
            Route::post('/posts/{post}/publish', [TikTokPostController::class, 'publish'])->middleware('permission:tiktok-posts.publish');

            Route::get('/accounts/{connection}/videos/{video}/comments', [TikTokCommentController::class, 'index'])->middleware('permission:tiktok-posts.view|tiktok-comments.manage');
            Route::middleware('permission:tiktok-comments.manage')->group(function () {
                // The all-posts view: latest comments across the latest posts.
                Route::get('/accounts/{connection}/comments', [TikTokCommentController::class, 'inbox']);
                Route::get('/accounts/{connection}/videos/{video}/comments/{comment}/replies', [TikTokCommentController::class, 'replies']);
                Route::post('/accounts/{connection}/videos/{video}/comments', [TikTokCommentController::class, 'store']);
                Route::post('/accounts/{connection}/videos/{video}/comments/{comment}/replies', [TikTokCommentController::class, 'reply']);
                Route::patch('/accounts/{connection}/videos/{video}/comments/{comment}', [TikTokCommentController::class, 'update']);
                Route::delete('/accounts/{connection}/comments/{comment}', [TikTokCommentController::class, 'destroy']);
            });
        });

        // YouTube publishing. Same two id spaces as Instagram, kept apart the
        // same way: `/youtube/posts/{post}` is one of our rows (a draft or an
        // upload on its way), `/youtube/accounts/{account}/videos/{videoId}` is
        // a video that lives on YouTube. Unlike Instagram, a live video can be
        // edited and deleted — the API offers both.
        //
        // A channel is connected from the YouTube page itself (no Connection
        // row), which is why connecting has a permission of its own.
        Route::prefix('youtube')->middleware(['social:youtube', 'feature:'.Feature::YoutubeManagement->value])->group(function () {
            Route::get('/accounts', [YoutubeAccountController::class, 'index'])->middleware('permission:youtube-posts.view|youtube-comments.manage|youtube-accounts.manage');
            Route::get('/oauth-url', [YoutubeAccountController::class, 'authorizeUrl'])->middleware('permission:youtube-accounts.manage');
            Route::get('/accounts/{account}', [YoutubeAccountController::class, 'show'])->middleware('permission:youtube-posts.view|youtube-comments.manage|youtube-accounts.manage');
            Route::get('/accounts/{account}/statistics', [YoutubeAccountController::class, 'statistics'])->middleware('permission:youtube-posts.view|youtube-comments.manage|youtube-accounts.manage');
            Route::delete('/accounts/{account}', [YoutubeAccountController::class, 'destroy'])->middleware('permission:youtube-accounts.manage');

            Route::get('/accounts/{account}/posts', [YoutubePostController::class, 'index'])->middleware('permission:youtube-posts.view');
            Route::post('/accounts/{account}/posts', [YoutubePostController::class, 'store'])->middleware('permission:youtube-posts.create');
            Route::post('/accounts/{account}/uploads', [YoutubePostController::class, 'upload'])->middleware('permission:youtube-posts.create');
            Route::post('/accounts/{account}/uploads/chunks', [YoutubePostController::class, 'uploadChunk'])->middleware(['permission:youtube-posts.create', 'throttle:600,1']);
            Route::get('/accounts/{account}/categories', [YoutubePostController::class, 'categories'])->middleware('permission:youtube-posts.view');

            // Live videos. Editing changes what the channel's audience sees, so
            // it is `publish`, not `create`; deleting removes it for good.
            Route::patch('/accounts/{account}/videos/{video}', [YoutubePostController::class, 'updateVideo'])->middleware('permission:youtube-posts.publish');
            Route::delete('/accounts/{account}/videos/{video}', [YoutubePostController::class, 'destroyVideo'])->middleware('permission:youtube-posts.delete');

            Route::get('/posts/{post}', [YoutubePostController::class, 'show'])->middleware('permission:youtube-posts.view');
            Route::put('/posts/{post}', [YoutubePostController::class, 'update'])->middleware('permission:youtube-posts.create');
            Route::delete('/posts/{post}', [YoutubePostController::class, 'destroy'])->middleware('permission:youtube-posts.delete');
            Route::post('/posts/{post}/publish', [YoutubePostController::class, 'publish'])->middleware('permission:youtube-posts.publish');

            Route::get('/accounts/{account}/videos/{video}/comments', [YoutubeCommentController::class, 'index'])->middleware('permission:youtube-posts.view');
            Route::middleware('permission:youtube-comments.manage')->group(function () {
                Route::get('/accounts/{account}/comments', [YoutubeCommentController::class, 'inbox']);
                Route::get('/accounts/{account}/comments/{comment}/replies', [YoutubeCommentController::class, 'replies']);
                Route::post('/accounts/{account}/comments/{comment}/replies', [YoutubeCommentController::class, 'reply']);
                Route::patch('/accounts/{account}/comments/{comment}', [YoutubeCommentController::class, 'moderate']);
                Route::delete('/accounts/{account}/comments/{comment}', [YoutubeCommentController::class, 'destroy']);
            });
        });
    });

    Route::get('/connections', [ConnectionController::class, 'index']);
    Route::get('/connections/metrics', [ConnectionController::class, 'metrics']);
    Route::get('/connections/meta-config', [ConnectionController::class, 'metaConfig']);
    // Health + recent activity for the detail drawer. No extra permission: it
    // reports on messages the caller can already read, and the controller still
    // gates on connection access.
    Route::get('/connections/{id}/activity', [ConnectionController::class, 'activity']);

    // Connection routes - protected by permissions
    Route::post('/connections', [ConnectionController::class, 'store'])->middleware('permission:connections.create');
    Route::post('/connections/{id}/duplicate', [ConnectionController::class, 'duplicate'])->middleware('permission:connections.create');
    Route::post('/connections/{id}/connect', [ConnectionController::class, 'connect'])->middleware('permission:connections.connect');
    Route::get('/connections/{id}/oauth', [ConnectionController::class, 'oauth'])->middleware('permission:connections.oauth');
    Route::get('/connections/{id}/business-profile', [ConnectionController::class, 'businessProfile']);
    Route::put('/connections/{id}/business-profile', [ConnectionController::class, 'updateBusinessProfile'])->middleware('permission:connections.update');
    // WhatsApp calls on the number: Meta's on/off switch (read live) and the
    // busy message. Part of the chat feature, like answering them.
    Route::middleware('feature:'.Feature::Chat->value)->group(function () {
        Route::get('/connections/{id}/calling', [ConnectionCallingController::class, 'show']);
        Route::put('/connections/{id}/calling', [ConnectionCallingController::class, 'update'])->middleware('permission:connections.update');
    });
    // Bringing a number in from another BSP: claim → send code → verify.
    // Gated on connections.connect, same as any other act of attaching a
    // number to a connection.
    Route::post('/connections/{id}/migration/phone-number', [ConnectionController::class, 'migrateNumber'])->middleware('permission:connections.connect');
    Route::post('/connections/{id}/migration/request-code', [ConnectionController::class, 'migrationRequestCode'])->middleware('permission:connections.connect');
    Route::post('/connections/{id}/migration/verify-code', [ConnectionController::class, 'migrationVerifyCode'])->middleware('permission:connections.connect');
    // Email only — edits the stored mailbox credentials in place (see updateCredentials).
    Route::put('/connections/{id}/credentials', [ConnectionController::class, 'updateCredentials'])->middleware('permission:connections.connect');
    Route::put('/connections/{id}', [ConnectionController::class, 'update'])->middleware('permission:connections.update');
    Route::post('/connections/{id}/check-status', [ConnectionController::class, 'checkStatus'])->middleware('permission:connections.check-status');
    // The number's anti-ban send policy on the API Way core (daily cap, pace)
    // and the queue it builds up. Reading is open to whoever sees the
    // connection; changing the policy or emptying the queue is connection
    // management.
    Route::get('/connections/apiway/send-policy/presets', [ApiwaySendPolicyController::class, 'presets']);
    Route::get('/connections/{id}/apiway/send-policy', [ApiwaySendPolicyController::class, 'show'])->middleware('throttle:60,1');
    Route::put('/connections/{id}/apiway/send-policy', [ApiwaySendPolicyController::class, 'update'])->middleware(['permission:connections.update', 'throttle:20,1']);
    Route::delete('/connections/{id}/apiway/send-queue', [ApiwaySendPolicyController::class, 'clearQueue'])->middleware(['permission:connections.update', 'throttle:10,1']);
    // Reuses the check-status permission on purpose: both are "poke this
    // connection", and a new permission would not be granted to existing roles.
    Route::post('/connections/{id}/sync', [ConnectionController::class, 'syncInbox'])->middleware('permission:connections.check-status');
    Route::post('/connections/{id}/disconnect', [ConnectionController::class, 'disconnect'])->middleware('permission:connections.disconnect');
    Route::delete('/connections/{id}', [ConnectionController::class, 'destroy'])->middleware('permission:connections.delete');
    Route::put('/connections/{id}/automated-messages', [ConnectionController::class, 'updateAutomatedMessages'])->middleware('permission:connections.update-automated-messages');
    // `connections.connect` rather than `.update`: this decides what happens the
    // moment the phone pairs, which is the same act as connecting.
    Route::put('/connections/{id}/history-import', [ConnectionController::class, 'updateHistoryImport'])->middleware('permission:connections.connect');
    Route::post('/connections/{id}/history-import/rerun', [ConnectionController::class, 'rerunHistoryImport'])->middleware(['permission:connections.connect', 'throttle:6,1']);
    // Throttle with its own prefix: the bare `throttle:6,1` above shares one
    // counter per user with every route that spells it the same way.
    Route::post('/connections/{id}/phone-contacts/preview', [ConnectionController::class, 'startPhoneContactsPreview'])->middleware(['permission:connections.connect', 'throttle:6,1,phone-contacts-preview']);
    Route::get('/connections/{id}/phone-contacts/preview', [ConnectionController::class, 'phoneContactsPreview'])->middleware(['permission:connections.connect', 'throttle:60,1,phone-contacts-preview-read']);
    Route::post('/connections/{id}/phone-contacts/import', [ConnectionController::class, 'importPhoneContacts'])->middleware(['permission:connections.connect', 'throttle:6,1,phone-contacts-import']);
    Route::put('/connections/{id}/ai-suggest', [ConnectionController::class, 'updateAiSuggest'])->middleware(['feature:ai_agent_hub', 'permission:connections.update']);

    // "Respond with AI" — tenant-managed AI agents (openai/gemini/anthropic keys).
    // Listing is also allowed for connections.update so the link picker works.

    // Service hours (business hours that gate AI → human handoff), per connection
    Route::get('/connections/{id}/service-hours', [ConnectionController::class, 'serviceHours'])->middleware('permission:service-hours.view');
    Route::put('/connections/{id}/service-hours', [ConnectionController::class, 'updateServiceHours'])->middleware('permission:service-hours.update');

    // Settings → Service hours: the workspace's library of schedules that
    // connections pick instead of typing the same week on each one.
    Route::get('/service-hour-schedules', [ServiceHourScheduleController::class, 'index'])->middleware('permission:service-hours.view');
    Route::post('/service-hour-schedules', [ServiceHourScheduleController::class, 'store'])->middleware('permission:service-hours.update');
    Route::put('/service-hour-schedules/{id}', [ServiceHourScheduleController::class, 'update'])->middleware('permission:service-hours.update');
    Route::delete('/service-hour-schedules/{id}', [ServiceHourScheduleController::class, 'destroy'])->middleware('permission:service-hours.update');

    // Agent routes - protected by permissions
    Route::get('/agents', [AgentController::class, 'index'])->middleware('permission:agents.view');
    Route::post('/agents', [AgentController::class, 'store'])->middleware('permission:agents.create');
    Route::put('/agents/{id}', [AgentController::class, 'update'])->middleware('permission:agents.update');
    Route::delete('/agents/{id}', [AgentController::class, 'destroy'])->middleware('permission:agents.delete');
    // Someone who left the company: access ends and the seat frees up, their
    // history stays (AgentDeactivation). Reversible, unlike the delete above.
    Route::post('/agents/{id}/deactivate', [AgentController::class, 'deactivate'])
        ->whereNumber('id')
        ->middleware(['permission:agents.deactivate', 'throttle:30,1,agent-deactivation']);
    Route::post('/agents/{id}/reactivate', [AgentController::class, 'reactivate'])
        ->whereNumber('id')
        ->middleware(['permission:agents.deactivate', 'throttle:30,1,agent-deactivation']);
    // A photo, on its own permission. `agents.update` carries the e-mail and the
    // password an agent signs in with; putting a face on a roster should not
    // have to come with that.
    Route::post('/agents/{id}/avatar', [AgentController::class, 'updateAvatar'])->middleware('permission:agents.update-avatar');
    Route::delete('/agents/{id}/avatar', [AgentController::class, 'destroyAvatar'])->middleware('permission:agents.update-avatar');
    Route::post('/agents/{id}/connections', [AgentController::class, 'syncConnections'])->middleware('permission:agents.sync-connections');
    Route::post('/agents/{id}/assign-roles', [AgentController::class, 'assignRoles'])->middleware('permission:agents.assign-roles');
    Route::post('/agents/{id}/assign-permissions', [AgentController::class, 'assignPermissions'])->middleware('permission:agents.assign-permissions');

    // The agent control page: the team's day, not its setup. One action for
    // now — turning a colleague's switch to Offline, never back (going Online
    // stays the agent's own act). Its own prefix so the page can grow without
    // its routes colliding with /agents/{id}.
    Route::get('/agent-control', [AgentControlController::class, 'index'])->middleware('permission:agents.set-offline');
    Route::post('/agent-control/{id}/offline', [AgentControlController::class, 'setOffline'])
        ->whereNumber('id')
        ->middleware(['permission:agents.set-offline', 'throttle:60,1,agent-control-offline']);

    // Role management - protected by permissions
    // Also readable with agents.assign-roles: that permission's dialog is a
    // list of roles to pick from, and without the list it cannot be used.
    Route::get('/roles', [RoleController::class, 'index'])->middleware('permission:roles.view|agents.assign-roles');
    Route::post('/roles', [RoleController::class, 'store'])->middleware('permission:roles.create');
    Route::put('/roles/{id}', [RoleController::class, 'update'])->middleware('permission:roles.update');
    Route::delete('/roles/{id}', [RoleController::class, 'destroy'])->middleware('permission:roles.delete');

    // Flow routes - protected by permissions + the `flow` plan feature
    Route::middleware('feature:flow')->group(function () {
        Route::get('/flows', [FlowController::class, 'index'])->middleware('permission:flows.view');
        Route::post('/flows', [FlowController::class, 'store'])->middleware('permission:flows.create');
        Route::post('/flows/import', [FlowController::class, 'import'])->middleware('permission:flows.create');

        // The AI that writes flows. Its own plan feature on top of `flow`: a
        // plan can sell the builder without selling the assistant. It runs on
        // the workspace's own key or one it rents (billed to the balance) —
        // chosen through the settings routes below.
        //
        // ⚠️ Registered before `/flows/{id}` — that route has no numeric
        // constraint, so anything declared after it would be swallowed as an id.
        Route::middleware(['feature:flow_assistant', 'permission:flows.update'])->group(function () {
            Route::get('/flows/assistant/status', [FlowAssistantController::class, 'status']);
            Route::get('/flows/assistant/specification', [FlowAssistantController::class, 'specification']);
            // Which key the assistant runs on. Here rather than under /ai-hub:
            // those routes need the AI agent feature and permissions, and the
            // person setting up the assistant may have neither.
            Route::get('/flows/assistant/settings', [FlowAssistantController::class, 'settings']);
            Route::put('/flows/assistant/settings', [FlowAssistantController::class, 'updateSettings'])->middleware('throttle:20,1');
            // A turn is one synchronous hub call plus up to two repairs, so the
            // throttle is per-minute rather than generous: it is a chat box, and
            // nobody types faster than this on purpose.
            Route::post('/flows/{id}/assistant/stream', [FlowAssistantController::class, 'stream'])->middleware('throttle:20,1');
            Route::post('/flows/{id}/assistant', [FlowAssistantController::class, 'ask'])->middleware('throttle:20,1');
            // The thread is per flow, not per person: whoever may edit the flow
            // reads why it looks the way it does.
            Route::get('/flows/{id}/assistant/messages', [FlowAssistantController::class, 'messages']);
            Route::delete('/flows/{id}/assistant/messages', [FlowAssistantController::class, 'clear']);
        });

        // Answer each customer in their own language (FlowLocalization). The
        // translation runs on the workspace's flow-assistant key, so it shares
        // that plan feature.
        Route::put('/flows/{id}/translation', [FlowController::class, 'updateTranslation'])
            ->middleware(['feature:flow_assistant', 'permission:flows.update']);

        // The builder's test panel. The test itself runs in the browser and
        // touches nothing; these are only the steps it cannot pretend — an AI
        // turn and an HTTP call, both real — plus what it starts from. Running
        // either spends something (tokens, a request to somebody's system), so
        // they need `flows.update`, like any other way of acting on a flow.
        Route::get('/flows/{id}/test/settings', [FlowTestController::class, 'settings'])->middleware('permission:flows.view');
        Route::post('/flows/{id}/test/ai/opening', [FlowTestController::class, 'opening'])
            ->middleware(['feature:ai_agent_hub', 'permission:flows.update', 'throttle:60,1']);
        Route::post('/flows/{id}/test/ai/turn', [FlowTestController::class, 'aiTurn'])
            ->middleware(['feature:ai_agent_hub', 'permission:flows.update', 'throttle:30,1']);
        Route::post('/flows/{id}/test/http', [FlowTestController::class, 'http'])
            ->middleware(['permission:flows.update', 'throttle:30,1']);

        Route::get('/flows/{id}/export', [FlowController::class, 'export'])->middleware('permission:flows.view');
        // How each split test variant is doing: conversations, replies, sales.
        Route::get('/flows/{id}/split-tests', [FlowSplitTestController::class, 'index'])->middleware('permission:flows.view');
        Route::get('/flows/{id}', [FlowController::class, 'show'])->middleware('permission:flows.view');
        Route::put('/flows/{id}', [FlowController::class, 'update'])->middleware('permission:flows.update');
        Route::delete('/flows/{id}', [FlowController::class, 'destroy'])->middleware('permission:flows.delete');
        Route::post('/flows/{id}/save', [FlowController::class, 'saveNodesAndEdges'])->middleware('permission:flows.update');
    });

    // Permission list (read-only) - permissions are managed via seeders/migrations only
    Route::get('/permissions', [PermissionController::class, 'index']);

    // Statistics - gated by the `statistics` plan feature. One route per
    // section of the page; all of them take the same filter set.
    // ⚠️ Throttled: each of these is a multi-join aggregate over `messages`,
    // and they were the one authenticated surface where a single user could
    // put real load on a database that shares its host with the application.
    // Generous for a person reading a dashboard, useless as a loop.
    Route::middleware(['feature:statistics', 'throttle:30,1'])->group(function () {
        Route::middleware('permission:statistics.tenant.view')->group(function () {
            Route::get('/statistics/filters', [StatisticsController::class, 'filters']);
            Route::get('/statistics/overview', [StatisticsController::class, 'overview']);
            Route::get('/statistics/volume', [StatisticsController::class, 'volume']);
            Route::get('/statistics/sales', [StatisticsController::class, 'sales']);
            Route::put('/statistics/sales/goal', [StatisticsController::class, 'updateSalesGoal']);
            Route::get('/statistics/service', [StatisticsController::class, 'service']);
            Route::get('/statistics/topics', [StatisticsController::class, 'topics']);
            Route::get('/statistics/automation', [StatisticsController::class, 'automation']);
            Route::get('/statistics/health', [StatisticsController::class, 'health']);
        });

        Route::get('/statistics/agents', [StatisticsController::class, 'agents'])->middleware('permission:statistics.agents.view');

        // The live monitor. Same feature and same viewing permission as the
        // rest of Statistics, but no filter set and no period: it only ever
        // describes the last few minutes. Polled every couple of seconds by an
        // open wallboard, so it is throttled well above that — a stuck client
        // must not be able to hammer the database in a tight loop.
        Route::get('/statistics/live', [LiveController::class, 'index'])
            ->middleware(['permission:statistics.tenant.view', 'throttle:120,1']);
    });

    // AI Agent Hub routes - protected by permissions + the `ai_agent_hub` feature
    Route::prefix('ai-hub')->middleware('feature:ai_agent_hub')->group(function () {
        Route::post('/provision', [AiHubProvisionController::class, 'store'])->middleware('permission:ai-agents.create');
        Route::get('/models', [AiHubModelController::class, 'index'])->middleware('permission:ai-agents.view');

        // The ElevenLabs voice library — shared, credential-free, and read by
        // the flow builder so a voice is chosen rather than pasted.
        Route::get('/voices', [AiHubVoiceController::class, 'index'])->middleware('permission:ai-agents.view|flows.update');

        // The workspace's own words, so a voice note about "SOCKS5" is not
        // transcribed as "socks five". Tenant-wide on purpose — see
        // App\Services\AiAgentHub\AiVocabulary.
        Route::get('/vocabulary', [AiHubVocabularyController::class, 'show'])->middleware('permission:ai-agents.view');
        Route::put('/vocabulary', [AiHubVocabularyController::class, 'update'])->middleware('permission:ai-agents.update');

        // Try the list out — saved or not — without sending a voice note to a
        // real number first. Each test is a real agent run (counted, billed),
        // so it takes the edit permission and a throttle.
        Route::post('/vocabulary/test/listen', [AiHubVocabularyTestController::class, 'listen'])
            ->middleware(['permission:ai-agents.update', 'throttle:20,1']);
        Route::post('/vocabulary/test/speak', [AiHubVocabularyTestController::class, 'speak'])
            ->middleware(['permission:ai-agents.update', 'throttle:20,1']);

        Route::get('/provider-credentials', [AiHubProviderCredentialController::class, 'index'])->middleware('permission:ai-agents.view');
        Route::post('/provider-credentials', [AiHubProviderCredentialController::class, 'store'])->middleware('permission:ai-agents.create');
        Route::patch('/provider-credentials/{id}', [AiHubProviderCredentialController::class, 'update'])->middleware('permission:ai-agents.update');
        Route::delete('/provider-credentials/{id}', [AiHubProviderCredentialController::class, 'destroy'])->middleware('permission:ai-agents.delete');

        // Renting a key from the platform instead of bringing your own. The
        // result is an ordinary provider credential, which is why nothing else
        // on this surface had to change.
        //
        // Renting is free — what it costs is the usage, out of the prepaid
        // balance — so it sits behind the agent permissions rather than
        // billing.manage. Buying the credit is the billing act, and that lives
        // under /credits.
        Route::get('/rentals', [AiHubTokenRentalController::class, 'index'])->middleware('permission:ai-agents.view');
        Route::post('/rentals', [AiHubTokenRentalController::class, 'store'])->middleware('permission:ai-agents.create');
        Route::delete('/rentals/{id}', [AiHubTokenRentalController::class, 'destroy'])->middleware('permission:ai-agents.delete');

        // connections.update may also list: the Connections page needs the
        // agent roster for the "Respond with AI" link dropdown.
        Route::get('/agents', [AiHubAgentController::class, 'index'])->middleware('permission:ai-agents.view|connections.update');
        Route::post('/agents', [AiHubAgentController::class, 'store'])->middleware('permission:ai-agents.create');
        Route::get('/agents/{id}', [AiHubAgentController::class, 'show'])->middleware('permission:ai-agents.view');
        Route::patch('/agents/{id}', [AiHubAgentController::class, 'update'])->middleware('permission:ai-agents.update');
        Route::delete('/agents/{id}', [AiHubAgentController::class, 'destroy'])->middleware('permission:ai-agents.delete');

        // Agent training — Profile (1-to-1 with agent, upsert via PUT)
        Route::get('/agents/{agentId}/profile', [AiHubAgentProfileController::class, 'show'])->middleware('permission:ai-agents.view');
        Route::put('/agents/{agentId}/profile', [AiHubAgentProfileController::class, 'update'])->middleware('permission:ai-agents.update');

        // Agent training — Knowledge (1-to-many, CRUD)
        Route::get('/agents/{agentId}/knowledge', [AiHubAgentKnowledgeController::class, 'index'])->middleware('permission:ai-agents.view');
        Route::post('/agents/{agentId}/knowledge', [AiHubAgentKnowledgeController::class, 'store'])->middleware('permission:ai-agents.create');
        Route::patch('/agents/{agentId}/knowledge/{knowledgeId}', [AiHubAgentKnowledgeController::class, 'update'])->middleware('permission:ai-agents.update');
        Route::delete('/agents/{agentId}/knowledge/{knowledgeId}', [AiHubAgentKnowledgeController::class, 'destroy'])->middleware('permission:ai-agents.delete');

        // Agent training — Skills (1-to-many, CRUD)
        Route::get('/agents/{agentId}/skills', [AiHubAgentSkillController::class, 'index'])->middleware('permission:ai-agents.view');
        Route::post('/agents/{agentId}/skills', [AiHubAgentSkillController::class, 'store'])->middleware('permission:ai-agents.create');
        Route::patch('/agents/{agentId}/skills/{skillId}', [AiHubAgentSkillController::class, 'update'])->middleware('permission:ai-agents.update');
        Route::delete('/agents/{agentId}/skills/{skillId}', [AiHubAgentSkillController::class, 'destroy'])->middleware('permission:ai-agents.delete');

        // Agent training — Training Examples (1-to-many, CRUD)
        Route::get('/agents/{agentId}/training-examples', [AiHubAgentTrainingExampleController::class, 'index'])->middleware('permission:ai-agents.view');
        Route::post('/agents/{agentId}/training-examples', [AiHubAgentTrainingExampleController::class, 'store'])->middleware('permission:ai-agents.create');
        Route::patch('/agents/{agentId}/training-examples/{exampleId}', [AiHubAgentTrainingExampleController::class, 'update'])->middleware('permission:ai-agents.update');
        Route::delete('/agents/{agentId}/training-examples/{exampleId}', [AiHubAgentTrainingExampleController::class, 'destroy'])->middleware('permission:ai-agents.delete');
    });

    // The prepaid balance, and the only way to add to it. Never behind
    // `feature:ai_agent_hub` — it started as an AI-only wallet but now also pays
    // for API Way instances and trained agent hires, so a workspace whose plan
    // has no AI feature at all still spends from here. Even without that, money
    // sitting in a balance whose statement is hidden is how a refund request
    // turns into a support ticket.
    // First-run guide. Exempt from subscription.active (prefix `onboarding.`):
    // it exists for the workspace that has not paid for anything yet.
    Route::post('/onboarding/skip', [OnboardingController::class, 'skip'])
        ->middleware('permission:billing.manage')->name('onboarding.skip');

    Route::prefix('credits')->name('credits.')->group(function () {
        Route::get('/', [CreditController::class, 'index'])
            ->middleware('permission:billing.view')->name('index');
        // Read on every dashboard load by the balance banner, so it is kept
        // apart from the statement above rather than sharing its payload.
        Route::get('/alerts', [CreditController::class, 'alerts'])
            ->middleware('permission:billing.view')->name('alerts');
        Route::post('/topup', [CreditController::class, 'topup'])
            ->middleware('permission:billing.manage')->name('topup');
    });

    // Feed Spark (partner): each person opens their own Feed Spark account
    // with a one-time link, and credit is carried there from the workspace's
    // prepaid balance. Opening is anyone's; spending the balance is billing.
    Route::prefix('feed-spark')->name('feed-spark.')->group(function () {
        Route::get('/', [FeedSparkController::class, 'show'])->name('show');
        Route::post('/link', [FeedSparkController::class, 'link'])
            ->middleware('throttle:20,1,feed-spark-link')->name('link');
        Route::post('/transfers', [FeedSparkController::class, 'transfer'])
            ->middleware(['permission:billing.manage', 'throttle:10,1,feed-spark-transfer'])->name('transfers');
    });

    // Trained agents — the platform's pre-trained catalog. Under the same
    // `ai_agent_hub` feature gate as the hub itself: hiring one produces an
    // ordinary AI Hub agent, so a workspace that cannot run agents has nothing
    // to do with the catalog.
    Route::prefix('trained-agents')->name('trained-agents.')->middleware('feature:ai_agent_hub')->group(function () {
        Route::get('/', [TrainedAgentController::class, 'index'])
            ->middleware('permission:ai-agents.view')->name('index');
        // The paid path additionally requires billing.manage — checked in the
        // controller, because whether this hire costs money depends on the
        // plan's remaining allowance, not on the route.
        Route::post('/{blueprint}/hire', [TrainedAgentController::class, 'hire'])
            ->middleware('permission:ai-agents.create')->name('hire');
        Route::post('/hires/{hire}/retry', [TrainedAgentController::class, 'retry'])
            ->middleware('permission:ai-agents.create')->name('hires.retry');
        Route::delete('/hires/{hire}', [TrainedAgentController::class, 'abandon'])
            ->middleware('permission:ai-agents.create')->name('hires.abandon');
    });
});

// Public API: authenticated by the workspace's API key (Developer › API keys);
// a request names the connection it acts on by `connection_id`, the
// connection's public id. Throttle after auth, so it counts per key.
Route::prefix('/v1')->middleware([ApiKeyAuth::class, 'throttle:public-api'])->group(function () {
    Route::post('send-message', [SendMessageController::class, 'handle']);
    Route::get('connections', [V1ConnectionController::class, 'index']);

    // Reading the support queue from the workspace's own back office (who is
    // waiting, since when, and the last lines), and only for the
    // workspaces listed in services.support_desk.tenants — 404 for the rest.
    Route::get('support-desk/conversations', [V1SupportDeskController::class, 'index']);
    Route::get('support-desk/conversations/{id}', [V1SupportDeskController::class, 'show'])->whereNumber('id');
    // The team answering from that back office, and the group where its notices land.
    Route::post('support-desk/conversations/{id}/messages', [V1SupportDeskController::class, 'reply'])->whereNumber('id');
    Route::get('support-desk/groups/{jid}/messages', [V1SupportDeskController::class, 'groupMessages'])->where('jid', '[0-9\-]+@g\.us');

    // Incidents opened and closed from another system — the monitoring tool
    // that notices the outage first. Connections by public id (conn_…).
    Route::get('incidents', [V1IncidentController::class, 'index']);
    Route::post('incidents', [V1IncidentController::class, 'store']);
    Route::get('incidents/{id}', [V1IncidentController::class, 'show'])->whereNumber('id');
    Route::patch('incidents/{id}', [V1IncidentController::class, 'update'])->whereNumber('id');
    Route::post('incidents/{id}/resolve', [V1IncidentController::class, 'resolve'])->whereNumber('id');

    // The AI Hub answering in a conversation it is already serving. Named by
    // the signed reference minted inside the run, never by a conversation id —
    // see AiCallbackRef. A per-conversation ceiling applies on top of the
    // per-key throttle above.
    Route::post('conversations/messages', [V1ConversationMessageController::class, 'store']);

    // The AI Hub running one of our tools mid-run ("Agente IA com ações").
    // Called with the workspace API key the hub holds per agent (registered
    // by AiToolHubSync); the signed callback_ref scopes each call to one
    // conversation. Off until switched on (config ai.tools.enabled).
    Route::post('conversations/tools', [V1ConversationToolController::class, 'store']);
});

/*
|--------------------------------------------------------------------------
| Back Office (Platform Admin) API
|--------------------------------------------------------------------------
| Separate, isolated admin surface for managing every tenant/customer.
| Login is public; everything else requires a Sanctum token belonging to a
| `super-admin` user with no tenant scope (see EnsureUserIsSuperAdmin).
*/
// Platform-only: the Back Office lives on the platform domain; a country domain
// answers 404 here (EnsurePlatformHost), before authentication is even tried.
Route::prefix('admin')->middleware('platform.only')->group(function () {
    Route::middleware('throttle:sign-in')->group(function () {
        Route::post('/auth/login', [AdminAuthController::class, 'login']);
        Route::post('/auth/two-factor-challenge', [AdminAuthController::class, 'twoFactorChallenge']);
    });

    Route::middleware(['auth:sanctum', 'super-admin', 'admin.mfa'])->group(function () {
        // Available to any Back Office admin
        Route::get('/auth/me', [AdminAuthController::class, 'me']);
        Route::post('/auth/logout', [AdminAuthController::class, 'logout']);
        // Platform-wide totals. Behind the same permission the statistics
        // page uses — it was the only non-account Back Office route with no
        // gate at all, so an admin stripped down to one narrow role still
        // saw every customer's numbers.
        Route::get('/stats', [AdminStatsController::class, 'index'])
            ->middleware('permission:bo.statistics.view');
        Route::get('/statistics', [AdminStatisticsController::class, 'index'])
            ->middleware('permission:bo.statistics.view');
        Route::put('/account', [AdminAccountController::class, 'updateProfile']);
        Route::put('/account/password', [AdminAccountController::class, 'updatePassword']);

        // Second factor, for the account making the request. Each of these
        // asks for the current password again — adding or removing a factor
        // from a stolen session is how a thief locks the real operator out.
        Route::post('/account/two-factor', [AdminAccountController::class, 'startTwoFactor']);
        Route::post('/account/two-factor/confirm', [AdminAccountController::class, 'confirmTwoFactor']);
        Route::post('/account/two-factor/recovery-codes', [AdminAccountController::class, 'regenerateRecoveryCodes']);
        Route::delete('/account/two-factor', [AdminAccountController::class, 'disableTwoFactor']);

        // Impersonation
        Route::post('/impersonate', [ImpersonationController::class, 'start'])
            ->middleware('permission:bo.impersonate');

        // Customers (tenants) — platform-wide, not tenant-scoped
        // Registered before /customers/{tenant} so "meta" is not read as an id.
        Route::middleware('permission:bo.customers.create')->group(function () {
            Route::get('/customers/meta', [AdminCustomerController::class, 'meta']);
            Route::post('/customers', [AdminCustomerController::class, 'store']);
        });

        Route::middleware('permission:bo.customers.view')->group(function () {
            Route::get('/customers', [AdminCustomerController::class, 'index']);
            // Before {tenant}: "summary" is not a customer id.
            Route::get('/customers/summary', [AdminCustomerController::class, 'summary']);
            Route::get('/customers/{tenant}', [AdminCustomerController::class, 'show']);
        });

        Route::middleware('permission:bo.customers.update')->group(function () {
            // Before {tenant}: "category" is not a customer id.
            Route::put('/customers/category', [AdminCustomerController::class, 'setCategory']);
            Route::put('/customers/{tenant}', [AdminCustomerController::class, 'update']);
        });

        // Prospects: people who signed up and never activated a plan, and the
        // attempt to win them back. The message goes out in the platform's name.
        Route::middleware('permission:bo.prospects.manage')->group(function () {
            Route::get('/prospects', [\App\Http\Controllers\Api\Admin\AdminProspectController::class, 'index']);
            Route::get('/prospects/summary', [\App\Http\Controllers\Api\Admin\AdminProspectController::class, 'summary']);
            Route::put('/prospects/{tenant}', [\App\Http\Controllers\Api\Admin\AdminProspectController::class, 'update']);
            Route::post('/prospects/{tenant}/message', [\App\Http\Controllers\Api\Admin\AdminProspectController::class, 'message'])
                ->middleware('throttle:30,1,prospect-message');
        });

        // Users (tenant users) — platform-wide
        Route::get('/users', [AdminUserController::class, 'index'])
            ->middleware('permission:bo.users.view');
        Route::put('/users/{user}', [AdminUserController::class, 'update'])
            ->middleware('permission:bo.users.manage');

        // Connections — platform-wide channel health
        Route::get('/connections', [AdminConnectionController::class, 'index'])
            ->middleware('permission:bo.connections.view');

        // Audit log
        Route::get('/audit-logs', [AdminAuditLogController::class, 'index'])
            ->middleware('permission:bo.audit.view');
        Route::get('/audit-logs/meta', [AdminAuditLogController::class, 'meta'])
            ->middleware('permission:bo.audit.view');

        // Backend server logs (storage/logs)
        Route::middleware('permission:bo.logs.view')->group(function () {
            Route::get('/logs', [AdminLogViewerController::class, 'index']);
            Route::get('/logs/download', [AdminLogViewerController::class, 'download']);
        });

        // Admins management
        Route::middleware('permission:bo.admins.manage')->group(function () {
            Route::get('/admins', [AdminAdminController::class, 'index']);
            Route::post('/admins', [AdminAdminController::class, 'store']);
            Route::put('/admins/{admin}/role', [AdminAdminController::class, 'updateRole']);
            Route::delete('/admins/{admin}', [AdminAdminController::class, 'destroy']);
        });

        // Platform settings (API Way credentials, etc.) + WhatsApp delivery audit.
        Route::middleware('permission:bo.settings.manage')->group(function () {
            Route::get('/settings', [AdminSettingsController::class, 'show']);
            Route::put('/settings', [AdminSettingsController::class, 'update']);

            // ProxyBR partner catalog — doubles as the "test connection" probe.
            Route::get('/apiway/catalog', [AdminApiwayController::class, 'catalog']);

            // The payment service credential's own proof: what can be charged,
            // and whether any active gateway can auto-renew a card at all.
            Route::get('/payment-service/test', [AdminPaymentServiceController::class, 'test']);
            // Firebase service account for mobile push (uploaded as the JSON file).
            Route::get('/firebase', [\App\Http\Controllers\Api\Admin\AdminFirebaseController::class, 'show']);
            Route::post('/firebase', [\App\Http\Controllers\Api\Admin\AdminFirebaseController::class, 'store']);
            Route::delete('/firebase', [\App\Http\Controllers\Api\Admin\AdminFirebaseController::class, 'destroy']);
            Route::post('/firebase/test', [\App\Http\Controllers\Api\Admin\AdminFirebaseController::class, 'test']);
            Route::get('/billing-gateways/{gateway}/test', [AdminPaymentServiceController::class, 'testDirect']);
            // TikTok publishing: prove to TikTok the media address is ours.
            Route::get('/tiktok/url-property', [\App\Http\Controllers\Api\Admin\AdminTikTokController::class, 'urlProperty']);
            Route::post('/tiktok/url-property/verify', [\App\Http\Controllers\Api\Admin\AdminTikTokController::class, 'verifyUrlProperty']);
            // The Google OAuth client YouTube channels connect through.
            Route::get('/youtube/test', [\App\Http\Controllers\Api\Admin\AdminYoutubeController::class, 'test']);

            // API Way *numbers* — a different account and a different API from
            // the ProxyBR partner surface above. These sit with the settings
            // because they are the credential's own proof and plumbing: log in
            // and read the catalog, and register the one webhook the platform
            // account has.
            Route::get('/numbers/test', [AdminNumbersController::class, 'test']);
            Route::get('/numbers/webhook', [AdminNumbersController::class, 'webhook']);
            Route::post('/numbers/webhook', [AdminNumbersController::class, 'registerWebhook']);
            // Feed Spark partner key: proves it with a read Feed Spark answers for anyone.
            Route::get('/feed-spark/test', [AdminFeedSparkController::class, 'test']);
            // Prospecting: proves the CNPJá key works.
            Route::get('/prospecting/test', [AdminProspectingController::class, 'test']);

            // Amazon SES: the platform account e-mail campaigns go out
            // through, its price, and workspaces paused for their reputation.
            Route::get('/ses', [\App\Http\Controllers\Api\Admin\AdminSesController::class, 'show']);
            Route::put('/ses', [\App\Http\Controllers\Api\Admin\AdminSesController::class, 'update']);
            Route::get('/ses/test', [\App\Http\Controllers\Api\Admin\AdminSesController::class, 'test']);
            Route::post('/ses/events', [\App\Http\Controllers\Api\Admin\AdminSesController::class, 'setUpEvents']);
            Route::post('/ses/paused/{tenant}/lift', [\App\Http\Controllers\Api\Admin\AdminSesController::class, 'liftPause']);

            // WhatsApp message logs + issued OTPs (monitoring).
            Route::get('/whatsapp-logs', [AdminWhatsappLogController::class, 'index']);
            Route::get('/otps', [AdminOtpController::class, 'index']);
        });

        // Rented numbers, across every workspace. Its own permission because
        // it is an operations view of a shared upstream account — one ceiling,
        // one monthly bill — rather than a credentials screen.
        Route::middleware('permission:bo.numbers.view')->group(function () {
            Route::get('/numbers', [AdminNumbersController::class, 'index']);
            Route::get('/numbers/summary', [AdminNumbersController::class, 'summary']);
        });

        // AI spend. The platform's largest variable cost, and until this
        // endpoint the only one with no reader — ai_hub_runs has recorded
        // tokens and provider cost since the AI Hub shipped.
        Route::get('/ai-usage', [AdminAiUsageController::class, 'index'])
            ->middleware('permission:bo.ai-usage.view');

        // How much of the CNPJá quota this period's prospecting searches spent
        // (dashboard tab). Read-only: the quota and renewal day it measures
        // against are settings, edited in Integrations (bo.settings.manage).
        Route::get('/prospecting/usage', [AdminProspectingController::class, 'usage'])
            ->middleware('permission:bo.prospecting.view');

        // Providers and models, for every admin form that names one. Readable
        // by any of the three permissions whose screens need it — this is a
        // catalogue, not a secret, and gating it on one of them would break the
        // other two.
        Route::get('/ai-models', [AdminAiModelController::class, 'index'])
            ->middleware('permission:bo.ai-tokens.manage|bo.credits.manage|bo.trained-agents.manage');

        // The pool of provider keys rented out to workspaces. Its own
        // permission because this is where the platform's provider secrets are
        // held: revoking a key here stops AI for every workspace sharing it.
        Route::middleware('permission:bo.ai-tokens.manage')->group(function () {
            Route::get('/ai-tokens', [AdminAiTokenPoolController::class, 'index']);
            Route::post('/ai-tokens', [AdminAiTokenPoolController::class, 'store']);
            Route::put('/ai-tokens/{key}', [AdminAiTokenPoolController::class, 'update']);
            Route::delete('/ai-tokens/{key}', [AdminAiTokenPoolController::class, 'destroy']);
        });

        // The balances those rentals are spent from, and the ability to comp or
        // claw back. Separate from the pool: support should be able to fix a
        // balance without holding the keys.
        Route::middleware('permission:bo.credits.manage')->group(function () {
            Route::get('/credits', [AdminCreditController::class, 'index']);
            // Held balance per currency, for the dashboard card.
            Route::get('/credits/summary', [AdminCreditController::class, 'summary']);
            // The top-up floor and the low-balance warning of one market, in
            // that market's own money.
            Route::put('/credits/balance-settings', [AdminCreditController::class, 'updateBalanceSettings']);
            // The markup and FX rate the whole offering is priced on. Under the
            // credits permission rather than the token pool's: setting a price
            // is a commercial act, not custody of the platform's secrets.
            Route::put('/credits/pricing', [AdminCreditController::class, 'updatePricing'])
                ->withoutMiddleware('permission:bo.credits.manage')
                ->middleware('permission:bo.ai-tokens.manage|bo.credits.manage');
            // Per-model list prices and margins. The margin is real (it prices
            // the run); the list price is shown to customers but never billed —
            // see the ai_model_prices migration.
            // The model catalogue lives on the AI Tokens page — it is the
            // offering, not a balance — so that permission has to reach it.
            Route::middleware(['permission:bo.ai-tokens.manage|bo.credits.manage'])
                ->withoutMiddleware('permission:bo.credits.manage')
                ->group(function () {
                    Route::get('/credits/models', [AdminCreditController::class, 'models']);
                    Route::post('/credits/models', [AdminCreditController::class, 'upsertModel']);
                    Route::post('/credits/models/reorder', [AdminCreditController::class, 'reorderModels']);
                    Route::delete('/credits/models/{model}', [AdminCreditController::class, 'destroyModel']);
                });
            Route::get('/customers/{tenant}/credits', [AdminCreditController::class, 'show']);
            Route::post('/customers/{tenant}/credits/adjust', [AdminCreditController::class, 'adjust']);
        });

        // Campaigns platform-wide, plus the ability to stop one. A bad blast
        // spends the platform's WhatsApp reputation, not just the tenant's.
        Route::middleware('permission:bo.broadcasts.manage')->group(function () {
            Route::get('/broadcasts', [AdminBroadcastController::class, 'index']);
            Route::post('/broadcasts/{broadcast}/pause', [AdminBroadcastController::class, 'pause']);
            Route::post('/broadcasts/{broadcast}/cancel', [AdminBroadcastController::class, 'cancel']);
        });

        // Are the daemons, workers and scheduler alive? Nothing else answers
        // this: they never serve a request, so their death is silent.
        Route::get('/health', [AdminHealthController::class, 'index'])
            ->middleware('permission:bo.health.view');

        // Disk per customer + whether retention is keeping up, plus the half of
        // the disk that is sold rather than absorbed (the media galleries).
        Route::get('/storage', [AdminStorageController::class, 'index'])
            ->middleware('permission:bo.storage.view');
        // Changing what a gigabyte sells for is a commercial decision, not a
        // reporting one — so it takes the settings permission, not the one that
        // opens the page.
        Route::put('/storage/gallery-pricing', [AdminStorageController::class, 'updatePricing'])
            ->middleware('permission:bo.settings.manage');

        // Volume and backlog per customer. Deliberately not a message reader —
        // impersonation is the audited path for actually looking at a thread.
        Route::get('/conversations-overview', [AdminConversationOverviewController::class, 'index'])
            ->middleware('permission:bo.conversations.view');

        // The same question with the period removed: what is moving right now,
        // and who is staffing it. Keeps the metadata-only rule above — see
        // AdminLiveController. Polled, so throttled above the poll rate.
        Route::get('/live', [AdminLiveController::class, 'index'])
            ->middleware(['permission:bo.live.view', 'throttle:120,1']);

        // CSV exports for the tables people were copying by hand.
        Route::middleware('permission:bo.reports.export')->group(function () {
            Route::get('/reports', [AdminReportController::class, 'index']);
            Route::get('/reports/{report}', [AdminReportController::class, 'download']);
        });

        // Billing — plan catalogue management
        Route::middleware('permission:bo.plans.manage')->group(function () {
            Route::get('/plans', [AdminPlanController::class, 'index']);
            // The feature/quota vocabulary, so the plan editor stops keeping
            // its own copy of it — the copy went stale and silently dropped a
            // feature from every plan it saved.
            Route::get('/plans/meta', [AdminPlanController::class, 'meta']);
            Route::post('/plans', [AdminPlanController::class, 'store']);
            Route::put('/plans/{plan}', [AdminPlanController::class, 'update']);
            Route::delete('/plans/{plan}', [AdminPlanController::class, 'destroy']);
        });

        // Affiliators: terms, what their link brought in, what they are owed,
        // and the payouts made to them by hand.
        Route::middleware('permission:bo.affiliates.manage')->group(function () {
            Route::get('/affiliates', [\App\Http\Controllers\Api\Admin\AdminAffiliateController::class, 'index']);
            Route::get('/affiliates/candidates', [\App\Http\Controllers\Api\Admin\AdminAffiliateController::class, 'candidates']);
            Route::get('/affiliates/commissions', [\App\Http\Controllers\Api\Admin\AdminAffiliateController::class, 'commissions']);
            Route::post('/affiliates/commissions/pay', [\App\Http\Controllers\Api\Admin\AdminAffiliateController::class, 'payCommissions']);
            Route::put('/affiliates/settings', [\App\Http\Controllers\Api\Admin\AdminAffiliateController::class, 'updateSettings']);
            Route::post('/affiliates', [\App\Http\Controllers\Api\Admin\AdminAffiliateController::class, 'store']);
            Route::get('/affiliates/{affiliate}', [\App\Http\Controllers\Api\Admin\AdminAffiliateController::class, 'show'])->whereNumber('affiliate');
            Route::put('/affiliates/{affiliate}', [\App\Http\Controllers\Api\Admin\AdminAffiliateController::class, 'update'])->whereNumber('affiliate');
            Route::delete('/affiliates/{affiliate}', [\App\Http\Controllers\Api\Admin\AdminAffiliateController::class, 'destroy'])->whereNumber('affiliate');
            Route::post('/affiliates/{affiliate}/payouts', [\App\Http\Controllers\Api\Admin\AdminAffiliateController::class, 'recordPayout'])->whereNumber('affiliate');
        });

        // Tutorial videos: the library every workspace's dashboard shows next
        // to the feature each one explains. Uploads arrive in 8 MB pieces.
        Route::middleware('permission:bo.tutorials.manage')->group(function () {
            Route::get('/tutorials', [\App\Http\Controllers\Api\Admin\AdminTutorialController::class, 'index']);
            Route::get('/tutorials/meta', [\App\Http\Controllers\Api\Admin\AdminTutorialController::class, 'meta']);
            Route::post('/tutorials/uploads', [\App\Http\Controllers\Api\Admin\AdminTutorialController::class, 'uploadChunk'])
                ->middleware('throttle:600,1,tutorial-upload');
            Route::put('/tutorials/order', [\App\Http\Controllers\Api\Admin\AdminTutorialController::class, 'reorder']);
            Route::post('/tutorials', [\App\Http\Controllers\Api\Admin\AdminTutorialController::class, 'store']);
            Route::get('/tutorials/{video}', [\App\Http\Controllers\Api\Admin\AdminTutorialController::class, 'show'])->whereNumber('video');
            Route::put('/tutorials/{video}', [\App\Http\Controllers\Api\Admin\AdminTutorialController::class, 'update'])->whereNumber('video');
            Route::delete('/tutorials/{video}', [\App\Http\Controllers\Api\Admin\AdminTutorialController::class, 'destroy'])->whereNumber('video');
            Route::post('/tutorials/{video}/thumbnail', [\App\Http\Controllers\Api\Admin\AdminTutorialController::class, 'storeThumbnail'])->whereNumber('video');
            Route::delete('/tutorials/{video}/thumbnail', [\App\Http\Controllers\Api\Admin\AdminTutorialController::class, 'destroyThumbnail'])->whereNumber('video');
        });

        // Billing — coupons: a percentage off plan charges, or a bonus on
        // balance top-ups. Usage is read off the invoices that carry them.
        Route::middleware('permission:bo.coupons.manage')->group(function () {
            Route::get('/coupons', [AdminCouponController::class, 'index']);
            Route::get('/coupons/meta', [AdminCouponController::class, 'meta']);
            Route::post('/coupons', [AdminCouponController::class, 'store']);
            Route::get('/coupons/{coupon}', [AdminCouponController::class, 'show'])->whereNumber('coupon');
            Route::put('/coupons/{coupon}', [AdminCouponController::class, 'update'])->whereNumber('coupon');
            Route::delete('/coupons/{coupon}', [AdminCouponController::class, 'destroy'])->whereNumber('coupon');
        });

        // Per-tenant exceptions to the plan: a feature for a month, a raised
        // cap during a migration. Never grants platform access — that is what
        // a comped subscription is for.
        Route::middleware('permission:bo.entitlements.manage')->group(function () {
            Route::get('/customers/{tenant}/entitlements', [AdminEntitlementController::class, 'show']);
            Route::put('/customers/{tenant}/entitlements', [AdminEntitlementController::class, 'update']);
            Route::delete('/customers/{tenant}/entitlements', [AdminEntitlementController::class, 'destroy']);
        });

        // Billing — subscriptions + manual (comp) assignment
        Route::middleware('permission:bo.subscriptions.manage')->group(function () {
            Route::get('/subscriptions', [AdminSubscriptionController::class, 'index']);
            Route::get('/subscriptions/meta', [AdminSubscriptionController::class, 'meta']);
            Route::get('/apiway/subscriptions', [AdminApiwayController::class, 'subscriptions']);
            Route::get('/apiway/subscriptions/summary', [AdminApiwayController::class, 'summary']);
            // One row = one API Way instance (free since Nov 2026). Actions
            // for troubleshooting, all audited: re-read from ProxyBR, retry a
            // stuck provision, renew by hand, revoke.
            Route::post('/apiway/subscriptions/{subscription}/sync', [AdminApiwayController::class, 'sync']);
            Route::post('/apiway/subscriptions/{subscription}/retry', [AdminApiwayController::class, 'retry']);
            Route::post('/apiway/subscriptions/{subscription}/renew', [AdminApiwayController::class, 'renew']);
            Route::post('/apiway/subscriptions/{subscription}/cancel', [AdminApiwayController::class, 'cancel']);
            Route::get('/customers/{tenant}/subscription', [AdminSubscriptionController::class, 'show']);
            Route::post('/customers/{tenant}/subscription', [AdminSubscriptionController::class, 'assign']);
            Route::delete('/customers/{tenant}/subscription', [AdminSubscriptionController::class, 'cancel']);
        });

        // Markets — the countries the platform sells in and the domains each is
        // reached on. What a domain means lives here; the DNS and Caddy block
        // that bring requests to it do not (docs/country-domains.md).
        Route::middleware('permission:bo.markets.manage')->group(function () {
            Route::get('/markets', [AdminMarketController::class, 'index']);
            Route::get('/markets/meta', [AdminMarketController::class, 'meta']);
            // Declared before /markets/{market}: without this, a PUT to
            // "rates" would be read as an edit of a market with that code.
            Route::get('/markets/rates', [AdminMarketController::class, 'rates']);
            Route::put('/markets/rates', [AdminMarketController::class, 'updateRates']);
            Route::post('/markets', [AdminMarketController::class, 'store']);
            Route::put('/markets/{market}', [AdminMarketController::class, 'update']);
            Route::delete('/markets/{market}', [AdminMarketController::class, 'destroy']);
            Route::post('/markets/{market}/domains', [AdminMarketController::class, 'storeDomain']);

            // Scoped: a domain id only resolves inside its own market.
            Route::scopeBindings()->group(function () {
                Route::put('/markets/{market}/domains/{domain}/primary', [AdminMarketController::class, 'makePrimary']);
                // Calls out to the domain over the public internet.
                Route::post('/markets/{market}/domains/{domain}/check', [AdminMarketController::class, 'checkDomain'])
                    ->middleware('throttle:30,1');
                Route::delete('/markets/{market}/domains/{domain}', [AdminMarketController::class, 'destroyDomain']);
            });
        });

        // Trained agent catalog — categories, blueprints, and who took what.
        Route::middleware('permission:bo.trained-agents.manage')->group(function () {
            // Before the {blueprint} routes, like "reorder" below: "meta" is
            // not a blueprint id.
            Route::get('/trained-agents/meta', [AdminTrainedAgentController::class, 'meta']);
            Route::get('/trained-agents/categories', [AdminTrainedAgentController::class, 'categories']);
            Route::post('/trained-agents/categories', [AdminTrainedAgentController::class, 'storeCategory']);
            // Ordering is dragged, not typed. Declared before the {blueprint}
            // routes so "reorder" is never read as a blueprint id.
            Route::post('/trained-agents/reorder', [AdminTrainedAgentController::class, 'reorder']);
            Route::put('/trained-agents/categories/{category}', [AdminTrainedAgentController::class, 'updateCategory']);
            Route::delete('/trained-agents/categories/{category}', [AdminTrainedAgentController::class, 'destroyCategory']);

            Route::get('/trained-agents/hires', [AdminTrainedAgentController::class, 'hires']);
            // Books a manual refund against a purchase that was captured but
            // never forked — clears it off the attention list.
            Route::post('/trained-agents/hires/{hire}/settle-refund', [AdminTrainedAgentController::class, 'settleRefund']);

            Route::get('/trained-agents', [AdminTrainedAgentController::class, 'index']);
            Route::post('/trained-agents', [AdminTrainedAgentController::class, 'store']);
            Route::get('/trained-agents/{blueprint}', [AdminTrainedAgentController::class, 'show']);
            Route::put('/trained-agents/{blueprint}', [AdminTrainedAgentController::class, 'update']);
            Route::post('/trained-agents/{blueprint}/duplicate', [AdminTrainedAgentController::class, 'duplicate']);
            Route::delete('/trained-agents/{blueprint}', [AdminTrainedAgentController::class, 'destroy']);
        });

        // Billing — invoices. Backs both the Invoices and the Payments page:
        // there is no separate payments table, an invoice is the charge record.
        Route::get('/invoices', [AdminInvoiceController::class, 'index'])
            ->middleware('permission:bo.invoices.view');

        // Billing — money received, aggregated.
        Route::get('/statistics/revenue', [AdminStatisticsController::class, 'revenue'])
            ->middleware('permission:bo.revenue.view');

        // Roles & permissions management
        Route::middleware('permission:bo.roles.manage')->group(function () {
            Route::get('/permissions', [AdminPermissionController::class, 'index']);
            Route::get('/roles', [AdminRoleController::class, 'index']);
            Route::post('/roles', [AdminRoleController::class, 'store']);
            Route::put('/roles/{role}', [AdminRoleController::class, 'update']);
            Route::delete('/roles/{role}', [AdminRoleController::class, 'destroy']);
        });
    });
});
