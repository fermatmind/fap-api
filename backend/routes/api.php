<?php

use App\Http\Controllers\API\V0_3\AttemptEmailBindingController;
use App\Http\Controllers\API\V0_3\AttemptInviteUnlockController;
use App\Http\Controllers\API\V0_3\AttemptProgressController;
use App\Http\Controllers\API\V0_3\AttemptQuestionDeliveryController;
use App\Http\Controllers\API\V0_3\AttemptReadController;
use App\Http\Controllers\API\V0_3\AttemptRewardedAdController;
use App\Http\Controllers\API\V0_3\AttemptWriteController;
use App\Http\Controllers\API\V0_3\AuthGuestController as AuthGuestV03Controller;
use App\Http\Controllers\API\V0_3\AuthPhoneController as AuthPhoneV03Controller;
use App\Http\Controllers\API\V0_3\AuthWxPhoneController as AuthWxPhoneV03Controller;
use App\Http\Controllers\API\V0_3\BigFiveOpsController;
use App\Http\Controllers\API\V0_3\BootController as BootV0_3Controller;
use App\Http\Controllers\API\V0_3\ClaimController as ClaimV03Controller;
use App\Http\Controllers\API\V0_3\ComplianceDsarController;
use App\Http\Controllers\API\V0_3\EmailCaptureController;
use App\Http\Controllers\API\V0_3\EmailPreferenceController;
use App\Http\Controllers\API\V0_3\IqOwnerOriginal30AssetController;
use App\Http\Controllers\API\V0_3\LocalReportSessionController;
use App\Http\Controllers\API\V0_3\MbtiAttributionEventController;
use App\Http\Controllers\API\V0_3\MbtiCompareInviteController;
use App\Http\Controllers\API\V0_3\MeController as MeV03Controller;
use App\Http\Controllers\API\V0_3\MembershipController;
use App\Http\Controllers\API\V0_3\OrgInvitesController;
use App\Http\Controllers\API\V0_3\OrgsController;
use App\Http\Controllers\API\V0_3\PublicGatewaySurfaceController;
use App\Http\Controllers\API\V0_3\PublicTestMetricsSummaryController;
use App\Http\Controllers\API\V0_3\ReportGiftController;
use App\Http\Controllers\API\V0_3\ResultEmailLookupController;
use App\Http\Controllers\API\V0_3\ScalesController;
use App\Http\Controllers\API\V0_3\ScalesLookupController;
use App\Http\Controllers\API\V0_3\ScalesSitemapSourceController;
use App\Http\Controllers\API\V0_3\ShareController as ShareV03Controller;
use App\Http\Controllers\API\V0_3\Webhooks\PaymentWebhookController;
use App\Http\Controllers\API\V0_4\AssessmentController;
use App\Http\Controllers\API\V0_4\BootController;
use App\Http\Controllers\API\V0_4\ExperimentGovernanceController;
use App\Http\Controllers\API\V0_4\PartnerController;
use App\Http\Controllers\API\V0_4\RotationAuditController;
use App\Http\Controllers\API\V0_5\Career\CareerAiImpactAssetPreviewController;
use App\Http\Controllers\API\V0_5\Career\CareerAliasResolutionController;
use App\Http\Controllers\API\V0_5\Career\CareerAssessmentController;
use App\Http\Controllers\API\V0_5\Career\CareerAttributionEventController;
use App\Http\Controllers\API\V0_5\Career\CareerCnProxyPublicOwnerController;
use App\Http\Controllers\API\V0_5\Career\CareerDatasetHubController;
use App\Http\Controllers\API\V0_5\Career\CareerDatasetMethodController;
use App\Http\Controllers\API\V0_5\Career\CareerDirectoryController;
use App\Http\Controllers\API\V0_5\Career\CareerFamilyHubController;
use App\Http\Controllers\API\V0_5\Career\CareerFirstWaveDiscoverabilityManifestController;
use App\Http\Controllers\API\V0_5\Career\CareerFirstWaveLaunchTierController;
use App\Http\Controllers\API\V0_5\Career\CareerFirstWaveLifecycleController;
use App\Http\Controllers\API\V0_5\Career\CareerFirstWaveNextStepLinksController;
use App\Http\Controllers\API\V0_5\Career\CareerFirstWaveOccupationCompanionLinksController;
use App\Http\Controllers\API\V0_5\Career\CareerFirstWaveReadinessController;
use App\Http\Controllers\API\V0_5\Career\CareerFirstWaveRecommendationCompanionLinksController;
use App\Http\Controllers\API\V0_5\Career\CareerFirstWaveRolloutQueueController;
use App\Http\Controllers\API\V0_5\Career\CareerIndustryDirectoryController;
use App\Http\Controllers\API\V0_5\Career\CareerJobDetailController;
use App\Http\Controllers\API\V0_5\Career\CareerJobExplainabilityController;
use App\Http\Controllers\API\V0_5\Career\CareerJobListController;
use App\Http\Controllers\API\V0_5\Career\CareerLaunchGovernanceClosureController;
use App\Http\Controllers\API\V0_5\Career\CareerLifecycleOperationalSummaryController;
use App\Http\Controllers\API\V0_5\Career\CareerPageAssemblyAssetPreviewController;
use App\Http\Controllers\API\V0_5\Career\CareerRecommendationDetailController;
use App\Http\Controllers\API\V0_5\Career\CareerRecommendationExplainabilityController;
use App\Http\Controllers\API\V0_5\Career\CareerRecommendationFeedbackController;
use App\Http\Controllers\API\V0_5\Career\CareerRecommendationIndexController;
use App\Http\Controllers\API\V0_5\Career\CareerRuntimeConfigController;
use App\Http\Controllers\API\V0_5\Career\CareerSalaryAssetPreviewController;
use App\Http\Controllers\API\V0_5\Career\CareerSearchController;
use App\Http\Controllers\API\V0_5\Career\CareerShortlistController;
use App\Http\Controllers\API\V0_5\Career\CareerTransitionPreviewController;
use App\Http\Controllers\API\V0_5\Cms\ArticleController;
use App\Http\Controllers\API\V0_5\Cms\CareerGuideController;
use App\Http\Controllers\API\V0_5\Cms\CareerJobController;
use App\Http\Controllers\API\V0_5\Cms\CareerRecommendationController;
use App\Http\Controllers\API\V0_5\Cms\ContentPageController;
use App\Http\Controllers\API\V0_5\Cms\EncyclopediaEditionController;
use App\Http\Controllers\API\V0_5\Cms\InterpretationGuideController;
use App\Http\Controllers\API\V0_5\Cms\LandingSurfaceController;
use App\Http\Controllers\API\V0_5\Cms\MediaLibraryController;
use App\Http\Controllers\API\V0_5\Cms\PersonalityController;
use App\Http\Controllers\API\V0_5\Cms\PersonalityDesktopCloneController;
use App\Http\Controllers\API\V0_5\Cms\PersonalityPublicContentAssetController;
use App\Http\Controllers\API\V0_5\Cms\PublicTopicEdgeController;
use App\Http\Controllers\API\V0_5\Cms\ResearchReportController;
use App\Http\Controllers\API\V0_5\Cms\SupportArticleController;
use App\Http\Controllers\API\V0_5\Cms\TopicController;
use App\Http\Controllers\API\V0_5\Foundation\DailyGivingRecordController;
use App\Http\Controllers\API\V0_5\Internal\Career\CareerCrosswalkOverrideController;
use App\Http\Controllers\API\V0_5\Internal\Career\CareerCrosswalkPatchController;
use App\Http\Controllers\API\V0_5\Internal\Career\CareerCrosswalkReviewQueueController;
use App\Http\Controllers\API\V0_5\Ops\PublicContentRuntimeMetricsController;
use App\Http\Controllers\API\V0_5\Ops\SeoIntel\SeoCouncilMissionController;
use App\Http\Controllers\API\V0_5\Ops\SeoIntel\SeoIntelDashboardController;
use App\Http\Controllers\API\V0_5\SEO\SitemapSourceController;
use App\Http\Controllers\HealthzController;
use App\Http\Middleware\AdminAuth;
use App\Http\Middleware\EncryptCookies;
use App\Http\Middleware\EnsureAdminTotpVerified;
use App\Http\Middleware\EnsureCmsAdminAuthorized;
use App\Http\Middleware\EnsureSeoCouncilMissionAuthorized;
use App\Http\Middleware\EnsureSeoIntelReadAuthorized;
use App\Http\Middleware\ForcePublicAttemptRealm;
use App\Http\Middleware\HealthzAccessControl;
use App\Http\Middleware\LimitWebhookPayloadSize;
use App\Http\Middleware\NormalizeApiErrorContract;
use App\Http\Middleware\OpsAccessControl;
use App\Http\Middleware\PartnerApiKeyAuth;
use App\Http\Middleware\PublicApiCacheHeaders;
use App\Http\Middleware\RecordPublicContentRuntime;
use App\Http\Middleware\ResolveOrgContext;
use App\Http\Middleware\SetOpsRequestContext;
use App\Models\PersonalityPublicContentAsset;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
| RouteServiceProvider loads this file with "/api" prefix.
| So "/v0.3/scales" becomes "/api/v0.3/scales".
|--------------------------------------------------------------------------
*/

Route::get('/user', static function (Request $request) {
    $requestId = trim((string) $request->header('X-Request-Id', ''));
    if ($requestId === '') {
        $requestId = trim((string) $request->header('X-Request-ID', ''));
    }
    if ($requestId === '') {
        $requestId = (string) Str::uuid();
    }

    return response()->json([
        'ok' => false,
        'error_code' => 'UNAUTHENTICATED',
        'message' => 'Missing or invalid fm_token. Please login.',
        'details' => (object) [],
        'request_id' => $requestId,
    ], 401)->withHeaders([
        'WWW-Authenticate' => 'Bearer realm="Fermat API", error="invalid_token"',
    ]);
});

Route::middleware([HealthzAccessControl::class, 'throttle:api_public'])
    ->get('/healthz', [HealthzController::class, 'show'])
    ->name('healthz');

Route::prefix('v0.2')->middleware([
    'throttle:api_public',
    NormalizeApiErrorContract::class,
])->group(function () {
    // Keep the retired version's existing methods when the framework adds new verbs.
    Route::match(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], '/{any?}', static function () {
        return response()->json([
            'ok' => false,
            'error_code' => 'API_VERSION_DEPRECATED',
            'message' => 'API v0.2 has been retired. Use /api/v0.3.',
        ], 410);
    })->where('any', '.*');
});

Route::prefix('v0.3')->middleware([
    'throttle:api_public',
    NormalizeApiErrorContract::class,
])->group(function () {
    Route::prefix('friendship')->controller(\App\Http\Controllers\API\V0_3\FriendshipController::class)->group(function () {
        Route::get('/catalog', 'catalog');
        Route::get('/stats', 'stats')->middleware('throttle:30,1');
        Route::post('/challenges', 'create')->middleware('throttle:10,1');
        Route::get('/challenges/{id}', 'show')->whereUuid('id');
        Route::post('/challenges/{id}/browser-grant', 'browserGrant')->whereUuid('id')->middleware('throttle:30,1,friendship-browser-grant:');
        Route::post('/challenges/{id}/backup', 'backup')->whereUuid('id')->middleware([\App\Http\Middleware\FriendshipOwnerAuth::class, 'throttle:10,1,friendship-backup:']);
        Route::get('/challenges/{id}/progress', 'progress')->whereUuid('id');
        Route::post('/challenges/{id}/answers', 'answer')->whereUuid('id')->middleware('throttle:90,1,friendship-answers:');
        Route::post('/challenges/{id}/entries', 'submit')->whereUuid('id')->middleware('throttle:10,1');
        Route::get('/challenges/{id}/result', 'result')->whereUuid('id');
        Route::get('/challenges/{id}/manage', 'manage')->whereUuid('id')->middleware(\App\Http\Middleware\FriendshipOwnerAuth::class);
        Route::patch('/challenges/{id}/manage', 'update')->whereUuid('id')->middleware([\App\Http\Middleware\FriendshipOwnerAuth::class, 'throttle:20,1']);
        Route::delete('/challenges/{id}/manage', 'destroy')->whereUuid('id')->middleware([\App\Http\Middleware\FriendshipOwnerAuth::class, 'throttle:10,1']);
    });

    $payProviders = ['stripe', 'billing', 'lemonsqueezy', 'wechatpay', 'wechat_mini_virtual', 'apple_iap', 'alipay', 'waffo'];
    if (app()->environment(['local', 'testing']) && config('payments.allow_stub') === true) {
        $payProviders[] = 'stub';
    }
    if (! app()->environment(['local', 'testing'])) {
        $payProviders = array_values(array_filter(
            $payProviders,
            static fn (string $provider): bool => $provider !== 'stub'
        ));
    }
    $payProviders = array_values(array_unique($payProviders));

    // 微信消息推送首次保存 URL 时会发起 GET 签名校验。
    Route::get(
        '/webhooks/payment/wechat_mini_virtual',
        [PaymentWebhookController::class, 'verifyWechatMiniVirtualEndpoint']
    )->middleware('throttle:api_webhook')
        ->name('api.v0_3.webhooks.payment.wechat_mini_virtual.verify');

    // ✅ 关键修复：payment webhook 必须是“公共入口”，不能依赖 ResolveOrgContext / token
    Route::post(
        '/webhooks/payment/{provider}',
        [PaymentWebhookController::class, 'handle']
    )->whereIn('provider', $payProviders)
        ->middleware([LimitWebhookPayloadSize::class, 'throttle:api_webhook'])
        ->name('api.v0_3.webhooks.payment');

    Route::middleware('throttle:api_auth')->group(function () {
        Route::post('/auth/account/email', [\App\Http\Controllers\API\V0_3\AccountController::class, 'emailLogin']);
        Route::post('/auth/google/challenge', [\App\Http\Controllers\API\V0_3\AccountController::class, 'challenge']);
        Route::post('/auth/google', [\App\Http\Controllers\API\V0_3\AccountController::class, 'google']);
        Route::post('/auth/google/link-email', [\App\Http\Controllers\API\V0_3\AccountController::class, 'sendGoogleLink']);
        Route::post('/auth/account/confirm-email', [\App\Http\Controllers\API\V0_3\AccountController::class, 'confirmEmail']);
        Route::post('/auth/guest', AuthGuestV03Controller::class)
            ->middleware(\App\Http\Middleware\ResolveAnonId::class);

        if (app()->environment(['local', 'testing'])) {
            Route::post('/auth/wx_phone', AuthWxPhoneV03Controller::class);
        } else {
            Route::post('/auth/wx_phone', static function () {
                abort(404);
            });
        }
        Route::post('/auth/phone/send_code', [AuthPhoneV03Controller::class, 'sendCode']);
        Route::post('/auth/phone/verify', [AuthPhoneV03Controller::class, 'verify']);
    });

    Route::get('/claim/report', [ClaimV03Controller::class, 'report'])
        ->name('api.v0_3.claim.report');

    Route::middleware(\App\Http\Middleware\FmTokenAuth::class)->group(function () {
        Route::get('/me/account', [\App\Http\Controllers\API\V0_3\AccountController::class, 'show']);
        Route::patch('/me/account', [\App\Http\Controllers\API\V0_3\AccountController::class, 'update']);
        Route::post('/me/account/logout', [\App\Http\Controllers\API\V0_3\AccountController::class, 'logout']);
        Route::get('/me/account/orders', [\App\Http\Controllers\API\V0_3\AccountController::class, 'orders']);
        Route::post('/me/account/recover-email', [\App\Http\Controllers\API\V0_3\AccountController::class, 'recoverEmail'])->middleware('throttle:api_auth');
        Route::post('/me/attempts/link-anon', [\App\Http\Controllers\API\V0_3\AccountController::class, 'linkAttempts'])->middleware('throttle:api_auth');
        Route::get('/me/attempts', [MeV03Controller::class, 'attempts']);
        Route::get('/me/relationships/mbti', [MbtiCompareInviteController::class, 'indexPrivate']);
        Route::get('/me/relationships/mbti/{inviteId}', [MbtiCompareInviteController::class, 'showPrivate'])
            ->middleware('uuid:inviteId');
        Route::post('/me/relationships/mbti/{inviteId}/consent', [MbtiCompareInviteController::class, 'mutatePrivateConsent'])
            ->middleware('uuid:inviteId');
        Route::post('/me/relationships/mbti/{inviteId}/journey', [MbtiCompareInviteController::class, 'mutatePrivateJourney'])
            ->middleware('uuid:inviteId');
    });

    Route::middleware([
        \App\Http\Middleware\FmTokenAuth::class,
        ResolveOrgContext::class,
        \App\Http\Middleware\RequireTenantContext::class,
    ])->group(function () {
        Route::post('/compliance/dsar/requests', [ComplianceDsarController::class, 'store'])
            ->middleware('throttle:api_auth');
        Route::get('/compliance/dsar/requests/{id}', [ComplianceDsarController::class, 'show'])
            ->middleware(['uuid:id', 'throttle:api_auth']);
        Route::post('/compliance/dsar/requests/{id}/execute', [ComplianceDsarController::class, 'execute'])
            ->middleware(['uuid:id', 'throttle:api_auth']);
    });

    Route::middleware([
        \App\Http\Middleware\ResolveAnonId::class,
        ResolveOrgContext::class,
    ])->group(function () use ($payProviders) {
        // 0) Boot (flags + experiments)
        Route::get('/boot', [BootV0_3Controller::class, 'show']);
        Route::get('/flags', [BootV0_3Controller::class, 'flags']);
        Route::get('/experiments', [BootV0_3Controller::class, 'experiments']);

        // 1) Scale registry
        Route::get('/scales', [ScalesController::class, 'index']);
        Route::get('/scales/catalog', [ScalesLookupController::class, 'catalog']);
        Route::get('/scales/lookup', [ScalesLookupController::class, 'lookup']);
        Route::get('/scales/sitemap-source', [ScalesSitemapSourceController::class, 'index']);
        Route::get('/public-gateways/home', [PublicGatewaySurfaceController::class, 'home']);
        Route::get('/public-gateways/tests', [PublicGatewaySurfaceController::class, 'tests']);
        Route::get('/public-gateways/test-metrics-summary', PublicTestMetricsSummaryController::class);
        Route::get('/public-gateways/help', [PublicGatewaySurfaceController::class, 'help']);
        Route::get('/public-gateways/help/{slug}', [PublicGatewaySurfaceController::class, 'helpDetail']);
        Route::get('/iq-owner-original-30/assets/{path}', [IqOwnerOriginal30AssetController::class, 'show'])
            ->middleware([\App\Http\Middleware\FmTokenAuth::class])
            ->defaults('public_realm', true)
            ->where('path', '.*')
            ->name('api.v0_3.iq_owner_original_30.assets.show');
        Route::get('/scales/{scale_code}/questions', [ScalesController::class, 'questions']);
        Route::get('/scales/{scale_code}/technical-note', [ScalesController::class, 'technicalNote']);
        Route::get('/scales/{scale_code}', [ScalesController::class, 'show']);

        Route::post('/results/lookup-by-email', [ResultEmailLookupController::class, 'store'])
            ->middleware('throttle:api_result_lookup')
            ->defaults('public_realm', true)
            ->name('api.v0_3.results.lookup_by_email');

        // 2) Attempts lifecycle
        Route::middleware([ForcePublicAttemptRealm::class, \App\Http\Middleware\MainstreamReportAccess::class])->group(function () {
            Route::post('/attempts/start', [AttemptWriteController::class, 'start'])
                ->middleware('throttle:api_attempt_start')
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.start');
            Route::post('/attempts/submit', [AttemptWriteController::class, 'submit'])
                ->middleware(['throttle:api_attempt_submit', \App\Http\Middleware\FmTokenAuth::class])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.submit');
            Route::get('/attempts/{attempt_id}/questions', [AttemptQuestionDeliveryController::class, 'show'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:attempt_id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.questions');
            Route::post('/attempts/{id}/email-bind', [AttemptEmailBindingController::class, 'store'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.email_bind');
            Route::put('/attempts/{attempt_id}/progress', [AttemptProgressController::class, 'upsert'])
                ->middleware('uuid:attempt_id');
            Route::get('/attempts/{attempt_id}/progress', [AttemptProgressController::class, 'show'])
                ->middleware('uuid:attempt_id');
            Route::get('/attempts/{attempt_id}/submission', [AttemptReadController::class, 'submission'])
                ->middleware('uuid:attempt_id')
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.submission');
            Route::get('/attempts/{id}', [AttemptReadController::class, 'show'])
                ->middleware('uuid:id')
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.show');
            Route::post('/attempts/{id}/result-observation', [AttemptReadController::class, 'observeResult'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id', 'throttle:api_track'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.result_observation');
            Route::get('/attempts/{id}/result', [AttemptReadController::class, 'result'])
                ->middleware('uuid:id')
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.result');
            Route::get('/attempts/{id}/report', [AttemptReadController::class, 'report'])
                ->middleware('uuid:id')
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.report');
            Route::get('/attempts/{id}/report-access', [AttemptReadController::class, 'reportAccess'])
                ->middleware('uuid:id')
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.report_access');
            Route::get('/attempts/{id}/eq/agent-context', [AttemptReadController::class, 'eqAgentContext'])
                ->middleware('uuid:id')
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.eq.agent_context');
            Route::post('/attempts/{id}/eq/agent-runtime/messages', [AttemptReadController::class, 'eqAgentRuntimeMessage'])
                ->middleware('uuid:id')
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.eq.agent_runtime.messages');
            Route::get('/attempts/{id}/report.pdf', [AttemptReadController::class, 'reportPdf'])
                ->middleware('uuid:id')
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.report_pdf');
            Route::get('/attempts/{id}/result-page.pdf', [AttemptReadController::class, 'resultPagePdf'])
                ->middleware('uuid:id')
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.result_page_pdf');
            Route::get('/attempts/{id}/enneagram/observation', [AttemptReadController::class, 'enneagramObservation'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.enneagram.observation.show');
            Route::post('/attempts/{id}/enneagram/observation/assign', [AttemptReadController::class, 'assignEnneagramObservation'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.enneagram.observation.assign');
            Route::post('/attempts/{id}/enneagram/observation/day3', [AttemptReadController::class, 'submitEnneagramObservationDay3'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.enneagram.observation.day3');
            Route::post('/attempts/{id}/enneagram/observation/day7', [AttemptReadController::class, 'submitEnneagramObservationDay7'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.enneagram.observation.day7');
            Route::get('/attempts/{id}/eq/journey', [AttemptReadController::class, 'eqJourney'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.eq.journey.show');
            Route::post('/attempts/{id}/eq/journey', [AttemptReadController::class, 'submitEqJourney'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.eq.journey.submit');
            Route::post('/attempts/{id}/invite-unlocks', [AttemptInviteUnlockController::class, 'store'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.invite_unlocks.store');
            Route::get('/attempts/{id}/invite-unlocks', [AttemptInviteUnlockController::class, 'show'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.invite_unlocks.show');
            Route::post('/attempts/{id}/rewarded-ad-sessions', [AttemptRewardedAdController::class, 'store'])
                ->middleware(['throttle:api_attempt_submit', \App\Http\Middleware\FmTokenAuth::class, 'uuid:id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.rewarded_ad_sessions.store');
            Route::get('/attempts/{id}/rewarded-ad-sessions/{session_id}', [AttemptRewardedAdController::class, 'show'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id', 'uuid:session_id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.rewarded_ad_sessions.show');
            Route::post('/attempts/{id}/rewarded-ad-sessions/{session_id}/complete', [AttemptRewardedAdController::class, 'complete'])
                ->middleware(['throttle:api_attempt_submit', \App\Http\Middleware\FmTokenAuth::class, 'uuid:id', 'uuid:session_id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.rewarded_ad_sessions.complete');
            Route::post('/attempts/{id}/gift-requests', [ReportGiftController::class, 'store'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.gift_requests.store');
            Route::get('/attempts/{id}/gift-requests/{gift_request_id}', [ReportGiftController::class, 'showOwner'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id', 'uuid:gift_request_id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.gift_requests.show');
            Route::post('/attempts/{id}/gift-requests/{gift_request_id}/cancel', [ReportGiftController::class, 'cancel'])
                ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'uuid:id', 'uuid:gift_request_id'])
                ->defaults('public_realm', true)
                ->name('api.v0_3.attempts.gift_requests.cancel');
        });
        // Share contract routes stay fixed; summary/click semantics are implemented in ShareController/services.
        Route::match(['GET', 'POST'], '/attempts/{id}/share', [ShareV03Controller::class, 'getShare'])
            ->middleware([\App\Http\Middleware\FmTokenAuth::class, \App\Http\Middleware\MainstreamReportAccess::class]);

        Route::post('/disc-assessment/results', [\App\Http\Controllers\API\V0_3\DiscAssessmentController::class, 'store'])
            ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'throttle:api_attempt_submit'])
            ->defaults('public_realm', true)
            ->name('api.v0_3.disc_assessment.store');

        // 3) Commerce v2 (public with org context)
        Route::post('/local-report-sessions', [LocalReportSessionController::class, 'store'])
            ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'throttle:api_attempt_submit'])
            ->name('api.v0_3.local_report_sessions.store');
        Route::get('/membership', [MembershipController::class, 'show'])
            ->middleware(\App\Http\Middleware\FmTokenAuth::class)
            ->name('api.v0_3.membership.show');
        Route::post('/membership-sessions', [MembershipController::class, 'store'])
            ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'throttle:api_attempt_submit'])
            ->name('api.v0_3.membership_sessions.store');
        Route::get('/skus', 'App\\Http\\Controllers\\API\\V0_3\\CommerceController@listSkus')
            ->name('api.v0_3.skus');
        Route::post('/orders/checkout', 'App\\Http\\Controllers\\API\\V0_3\\CommerceController@checkout')
            ->middleware(\App\Http\Middleware\FmTokenOptional::class)
            ->name('api.v0_3.orders.checkout');
        Route::get('/orders/{order_no}/recover/alipay-return', 'App\\Http\\Controllers\\API\\V0_3\\CommerceController@recoverAlipayReturn')
            ->name('api.v0_3.orders.recover_alipay_return');
        Route::post('/orders/lookup', 'App\\Http\\Controllers\\API\\V0_3\\CommerceController@lookup')
            ->middleware([\App\Http\Middleware\FmTokenOptional::class, 'throttle:api_order_lookup'])
            ->name('api.v0_3.orders.lookup');
        Route::post('/orders/payment-observation', [\App\Http\Controllers\API\V0_3\CommerceController::class, 'observePayment'])
            ->middleware([\App\Http\Middleware\FmTokenOptional::class, 'throttle:api_track']);
        Route::post('/orders/{order_no}/resend', 'App\\Http\\Controllers\\API\\V0_3\\CommerceController@resend')
            ->middleware(\App\Http\Middleware\FmTokenOptional::class);
        Route::post('/claim/report', [ClaimV03Controller::class, 'requestReport'])
            ->middleware(\App\Http\Middleware\FmTokenOptional::class)
            ->name('api.v0_3.claim.report.request');
        Route::post('/email/capture', [EmailCaptureController::class, 'store'])
            ->middleware(\App\Http\Middleware\FmTokenOptional::class)
            ->name('api.v0_3.email.capture');
        Route::get('/email/preferences', [EmailPreferenceController::class, 'show'])
            ->name('api.v0_3.email.preferences.show');
        Route::post('/email/preferences', [EmailPreferenceController::class, 'update'])
            ->name('api.v0_3.email.preferences.update');
        Route::post('/email/unsubscribe', [EmailPreferenceController::class, 'unsubscribe'])
            ->name('api.v0_3.email.unsubscribe');
        Route::post('/orders', 'App\\Http\\Controllers\\API\\V0_3\\CommerceController@createOrder')
            ->middleware(\App\Http\Middleware\FmTokenAuth::class);
        Route::post('/orders/stub', static function (
            Request $request,
            \App\Http\Controllers\API\V0_3\CommerceController $controller
        ) {
            $stubEnabled = app()->environment(['local', 'testing']) && config('payments.allow_stub') === true;
            if (! $stubEnabled) {
                abort(404);
            }

            return app(\App\Http\Middleware\FmTokenAuth::class)
                ->handle($request, static fn (Request $authedRequest) => $controller->createOrder($authedRequest, 'stub'));
        });
        Route::post('/orders/{provider}', 'App\\Http\\Controllers\\API\\V0_3\\CommerceController@createOrder')
            ->middleware(\App\Http\Middleware\FmTokenAuth::class)
            ->whereIn('provider', $payProviders);
        Route::get('/report-gifts/{token}', [ReportGiftController::class, 'showPublic'])
            ->where('token', '[A-Za-z0-9_-]{43}')
            ->name('api.v0_3.report_gifts.show');
        Route::post(
            '/report-gifts/{token}/orders/wechat_mini_virtual',
            [ReportGiftController::class, 'purchaseWechatMiniVirtual']
        )->middleware(\App\Http\Middleware\FmTokenAuth::class)
            ->where('token', '[A-Za-z0-9_-]{43}')
            ->name('api.v0_3.report_gifts.orders.wechat_mini_virtual.store');
        Route::post(
            '/orders/{order_no}/wechat-mini-virtual/reconcile',
            'App\\Http\\Controllers\\API\\V0_3\\CommerceController@reconcileWechatMiniVirtual'
        )->middleware(\App\Http\Middleware\FmTokenAuth::class)
            ->name('api.v0_3.orders.wechat_mini_virtual.reconcile');
        Route::post(
            '/orders/{order_no}/apple-iap/reconcile',
            'App\\Http\\Controllers\\API\\V0_3\\CommerceController@reconcileAppleIap'
        )->middleware(\App\Http\Middleware\FmTokenAuth::class)
            ->name('api.v0_3.orders.apple_iap.reconcile');
        Route::get('/orders/{order_no}/pay/alipay', 'App\\Http\\Controllers\\API\\V0_3\\CommerceController@launchAlipay')
            ->middleware(\App\Http\Middleware\FmTokenOptional::class);
        Route::post('/orders/{order_no}/waffo-browser', [\App\Http\Controllers\API\V0_3\CommerceController::class, 'authorizeWaffoBrowser'])
            ->middleware('throttle:api_order_lookup');
        Route::get('/orders/{order_no}/waffo-browser', [\App\Http\Controllers\API\V0_3\CommerceController::class, 'getWaffoBrowserOrder']);
        Route::get('/orders/{order_no}', [ReportGiftController::class, 'getOrder'])
            ->middleware(\App\Http\Middleware\FmTokenOptional::class);
        Route::get('/shares/{id}', [ShareV03Controller::class, 'getShareView']);
        Route::post('/shares/{shareId}/click', [ShareV03Controller::class, 'click'])
            ->middleware([
                \App\Http\Middleware\FmTokenOptional::class,
                \App\Http\Middleware\LimitApiPublicPayloadSize::class,
                'throttle:api_track',
            ])
            ->where('shareId', '[A-Za-z0-9_-]{6,128}');
        Route::post('/shares/{shareId}/compare-invites', [MbtiCompareInviteController::class, 'store'])
            ->middleware([
                \App\Http\Middleware\FmTokenOptional::class,
                \App\Http\Middleware\LimitApiPublicPayloadSize::class,
                'throttle:api_track',
            ])
            ->where('shareId', '[A-Za-z0-9_-]{6,128}');
        Route::post('/analytics/mbti-attribution-events', [MbtiAttributionEventController::class, 'store'])
            ->middleware([
                \App\Http\Middleware\LimitApiPublicPayloadSize::class,
                'throttle:api_track',
            ])
            ->name('api.v0_3.analytics.mbti_attribution_events.store');
        Route::get('/compare/mbti/{inviteId}', [MbtiCompareInviteController::class, 'show'])
            ->middleware([
                \App\Http\Middleware\FmTokenOptional::class,
                'throttle:api_track',
                'uuid:inviteId',
            ]);
    });

    Route::middleware([\App\Http\Middleware\FmTokenAuth::class, ResolveOrgContext::class])
        ->group(function () {
            Route::post('/orgs', [OrgsController::class, 'store']);
            Route::get('/orgs/me', [OrgsController::class, 'me']);
            Route::post('/orgs/invites/accept', [OrgInvitesController::class, 'accept']);

            Route::middleware(\App\Http\Middleware\RequireTenantContext::class)->group(function () {
                Route::post('/orgs/{org_id}/invites', [OrgInvitesController::class, 'store']);
                Route::get('/orgs/{org_id}/big5/releases', [BigFiveOpsController::class, 'releases'])
                    ->middleware(\App\Http\Middleware\RequireOrgRole::class.':owner,admin');
                Route::get('/orgs/{org_id}/big5/audits', [BigFiveOpsController::class, 'audits'])
                    ->middleware(\App\Http\Middleware\RequireOrgRole::class.':owner,admin');
                Route::get('/orgs/{org_id}/big5/audits/{audit_id}', [BigFiveOpsController::class, 'audit'])
                    ->middleware(\App\Http\Middleware\RequireOrgRole::class.':owner,admin');
                Route::get('/orgs/{org_id}/big5/releases/latest', [BigFiveOpsController::class, 'latest'])
                    ->middleware(\App\Http\Middleware\RequireOrgRole::class.':owner,admin');
                Route::get('/orgs/{org_id}/big5/releases/latest/audits', [BigFiveOpsController::class, 'latestAudits'])
                    ->middleware(\App\Http\Middleware\RequireOrgRole::class.':owner,admin');
                Route::get('/orgs/{org_id}/big5/releases/{release_id}', [BigFiveOpsController::class, 'release'])
                    ->middleware(\App\Http\Middleware\RequireOrgRole::class.':owner,admin');
                Route::post('/orgs/{org_id}/big5/releases/publish', [BigFiveOpsController::class, 'publish'])
                    ->middleware(\App\Http\Middleware\RequireOrgRole::class.':owner,admin');
                Route::post('/orgs/{org_id}/big5/releases/rollback', [BigFiveOpsController::class, 'rollback'])
                    ->middleware(\App\Http\Middleware\RequireOrgRole::class.':owner,admin');
                Route::post('/orgs/{org_id}/big5/norms/rebuild', [BigFiveOpsController::class, 'rebuildNorms'])
                    ->middleware(\App\Http\Middleware\RequireOrgRole::class.':owner,admin');
                Route::post('/orgs/{org_id}/big5/norms/drift-check', [BigFiveOpsController::class, 'driftCheckNorms'])
                    ->middleware(\App\Http\Middleware\RequireOrgRole::class.':owner,admin');
                Route::post('/orgs/{org_id}/big5/norms/activate', [BigFiveOpsController::class, 'activateNorms'])
                    ->middleware(\App\Http\Middleware\RequireOrgRole::class.':owner,admin');

                // Org wallets (admin/owner only)
                Route::get('/orgs/{org_id}/wallets', 'App\\Http\\Controllers\\API\\V0_3\\OrgWalletController@wallets');
                Route::get(
                    '/orgs/{org_id}/wallets/{benefit_code}/ledger',
                    'App\\Http\\Controllers\\API\\V0_3\\OrgWalletController@ledger'
                );
            });
        });
});

Route::prefix('v0.4')->middleware(NormalizeApiErrorContract::class)->group(function () {
    Route::get('/boot', [BootController::class, 'show'])
        ->middleware('throttle:api_public');

    Route::prefix('partners')
        ->middleware([
            'throttle:api_public',
            PartnerApiKeyAuth::class,
        ])
        ->group(function () {
            Route::post('/sessions', [PartnerController::class, 'createSession']);
            Route::get('/sessions/{attempt_id}/status', [PartnerController::class, 'status'])
                ->middleware('uuid:attempt_id');
            Route::post('/webhooks/sign', [PartnerController::class, 'signWebhook']);
        });

    Route::middleware([
        \App\Http\Middleware\FmTokenAuth::class,
        \App\Http\Middleware\RequireOrgRole::class.':owner,admin',
    ])->group(function () {
        Route::post('/orgs/{org_id}/experiments/rollouts/{rollout_id}/approve', [
            ExperimentGovernanceController::class,
            'approve',
        ])->middleware('uuid:rollout_id');
        Route::post('/orgs/{org_id}/experiments/rollouts/{rollout_id}/pause', [
            ExperimentGovernanceController::class,
            'pause',
        ])->middleware('uuid:rollout_id');
        Route::post('/orgs/{org_id}/experiments/rollouts/{rollout_id}/rollback', [
            ExperimentGovernanceController::class,
            'rollback',
        ])->middleware('uuid:rollout_id');
        Route::put('/orgs/{org_id}/experiments/rollouts/{rollout_id}/guardrails', [
            ExperimentGovernanceController::class,
            'upsertGuardrail',
        ])->middleware('uuid:rollout_id');
        Route::post('/orgs/{org_id}/experiments/rollouts/{rollout_id}/guardrails/evaluate', [
            ExperimentGovernanceController::class,
            'evaluateGuardrails',
        ])->middleware('uuid:rollout_id');
        Route::get('/orgs/{org_id}/compliance/rotation/audits', [
            RotationAuditController::class,
            'index',
        ]);
        Route::get('/orgs/{org_id}/compliance/rotation/audits/{id}', [
            RotationAuditController::class,
            'show',
        ])->middleware('uuid:id');

        Route::post('/orgs/{org_id}/assessments', [AssessmentController::class, 'store']);
        Route::post('/orgs/{org_id}/assessments/{id}/invite', [AssessmentController::class, 'invite']);
        Route::get('/orgs/{org_id}/assessments/{id}/progress', [AssessmentController::class, 'progress']);
        Route::get('/orgs/{org_id}/assessments/{id}/summary', [AssessmentController::class, 'summary']);
    });
});

Route::prefix('v0.5')->group(function () {
    Route::get('/eq-assessment/sample', [\App\Http\Controllers\API\V0_5\EqSampleController::class, 'show'])->middleware('throttle:api_public');
    Route::get('/riasec-assessment/sample', [\App\Http\Controllers\API\V0_5\Career\RiasecPurchaseController::class, 'sample'])->middleware('throttle:api_public');
    Route::get('/riasec-assessment/results/{id}', [\App\Http\Controllers\API\V0_5\Career\RiasecPurchaseController::class, 'show'])
        ->whereUuid('id')->defaults('public_realm', true)
        ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'throttle:api_public']);
    Route::get('/career-assessment/questions', [CareerAssessmentController::class, 'questions'])
        ->middleware('throttle:api_public');
    Route::post('/career-assessment/score', [CareerAssessmentController::class, 'score'])
        ->middleware([\App\Http\Middleware\LimitApiPublicPayloadSize::class, 'throttle:api_attempt_submit']);
    Route::get('/career-assessment/complimentary-report', [CareerAssessmentController::class, 'complimentaryReport'])
        ->middleware([\App\Http\Middleware\FmTokenAuth::class, 'throttle:api_public']);
    Route::post('/career-assessment/results', [CareerAssessmentController::class, 'store'])
        ->middleware([\App\Http\Middleware\LimitApiPublicPayloadSize::class, \App\Http\Middleware\FmTokenAuth::class, 'throttle:api_attempt_submit']);
    Route::get('/career-assessment/results/{id}', [CareerAssessmentController::class, 'show'])
        ->whereUuid('id')->middleware([\App\Http\Middleware\FmTokenAuth::class, 'throttle:api_public']);

    Route::middleware([\App\Http\Middleware\FmTokenAuth::class, 'throttle:api_public'])->group(function () {
        Route::get('/career-assessment/orders/{orderNo}/refund', [\App\Http\Controllers\API\V0_5\Career\CareerRefundController::class, 'show']);
        Route::post('/career-assessment/orders/{orderNo}/refund', [\App\Http\Controllers\API\V0_5\Career\CareerRefundController::class, 'store'])
            ->middleware(\App\Http\Middleware\LimitApiPublicPayloadSize::class);
        Route::delete('/career-assessment/orders/{orderNo}/refund', [\App\Http\Controllers\API\V0_5\Career\CareerRefundController::class, 'withdraw']);
    });

    Route::post('/career/attribution/events', [CareerAttributionEventController::class, 'store'])
        ->middleware('throttle:api_track');
    Route::middleware([PublicApiCacheHeaders::class, RecordPublicContentRuntime::class])->group(function () {
        Route::get('/career/family/{slug}', [CareerFamilyHubController::class, 'show']);
        Route::get('/career/first-wave/discoverability-manifest', [CareerFirstWaveDiscoverabilityManifestController::class, 'show']);
        Route::get('/career/first-wave/jobs/{slug}/next-step-links', [CareerFirstWaveNextStepLinksController::class, 'show']);
        Route::get('/career/first-wave/jobs/{slug}/companion-links', [CareerFirstWaveOccupationCompanionLinksController::class, 'show']);
        Route::get('/career/first-wave/recommendations/mbti/{type}/companion-links', [CareerFirstWaveRecommendationCompanionLinksController::class, 'show']);
        Route::get('/career/first-wave/launch-tier', [CareerFirstWaveLaunchTierController::class, 'show']);
        Route::get('/career/resolve', [CareerAliasResolutionController::class, 'show']);
        Route::get('/career/first-wave/lifecycle', [CareerFirstWaveLifecycleController::class, 'show']);
        Route::get('/career/launch-governance-closure', [CareerLaunchGovernanceClosureController::class, 'show']);
        Route::get('/career/lifecycle/operational-summary', [CareerLifecycleOperationalSummaryController::class, 'show']);
        Route::get('/career/first-wave/rollout-queue', [CareerFirstWaveRolloutQueueController::class, 'show']);
        Route::get('/career/first-wave/readiness', [CareerFirstWaveReadinessController::class, 'show']);
        Route::get('/career/directory', [CareerDirectoryController::class, 'index']);
        Route::get('/career/industries', [CareerIndustryDirectoryController::class, 'index']);
        Route::get('/career/jobs', [CareerJobListController::class, 'index']);
        Route::get('/career/cn-proxy/{slug}', [CareerCnProxyPublicOwnerController::class, 'show']);
        Route::get('/career/jobs/{slug}/ai-impact-asset', [CareerAiImpactAssetPreviewController::class, 'show']);
        Route::get('/career/jobs/{slug}/page-assembly-asset', [CareerPageAssemblyAssetPreviewController::class, 'show']);
        Route::get('/career/jobs/{slug}/salary-asset', [CareerSalaryAssetPreviewController::class, 'show']);
        Route::get('/career/jobs/{slug}', [CareerJobDetailController::class, 'show']);
        Route::get('/career/jobs/{slug}/explainability', [CareerJobExplainabilityController::class, 'show']);
        Route::get('/career/recommendations/mbti', [CareerRecommendationIndexController::class, 'index']);
        Route::get('/career/recommendations/mbti/{type}', [CareerRecommendationDetailController::class, 'show']);
        Route::get('/career/recommendations/mbti/{type}/explainability', [CareerRecommendationExplainabilityController::class, 'show']);
    });
    Route::post('/career/recommendations/mbti/{type}/feedback', [CareerRecommendationFeedbackController::class, 'store'])
        ->middleware('throttle:api_track');
    Route::post('/career/shortlist', [CareerShortlistController::class, 'store'])
        ->middleware('throttle:api_track');
    Route::get('/career/shortlist/state', [CareerShortlistController::class, 'show']);
    Route::middleware([PublicApiCacheHeaders::class, RecordPublicContentRuntime::class])->group(function () {
        Route::get('/career/runtime-config', [CareerRuntimeConfigController::class, 'show']);
        Route::get('/career/transition-preview', [CareerTransitionPreviewController::class, 'show']);
        Route::get('/career/search', [CareerSearchController::class, 'index']);
        Route::get('/career/datasets/occupations', [CareerDatasetHubController::class, 'show']);
        Route::get('/career/datasets/occupations/method', [CareerDatasetMethodController::class, 'show']);
        Route::get('/seo/sitemap-source', [SitemapSourceController::class, 'index'])
            ->name('seo.sitemap-source');
    });
    Route::post('/seo/attribution/events', [MbtiAttributionEventController::class, 'store'])
        ->middleware([
            \App\Http\Middleware\LimitApiPublicPayloadSize::class,
            'throttle:api_track',
        ])
        ->defaults('seo_privacy_ingest', true)
        ->name('api.v0_5.seo.attribution_events.store');
    Route::get('/foundation/giving-records/months', [DailyGivingRecordController::class, 'months']);
    Route::get('/foundation/giving-records/months/{yearMonth}', [DailyGivingRecordController::class, 'monthRecords']);
    Route::get('/foundation/giving-records', [DailyGivingRecordController::class, 'index']);
    Route::get('/foundation/giving-records/{recordCode}', [DailyGivingRecordController::class, 'show']);
    Route::middleware([PublicApiCacheHeaders::class, RecordPublicContentRuntime::class])->group(function () {
        Route::get('/articles', [ArticleController::class, 'index']);
        Route::get('/articles-feed', [ArticleController::class, 'feed']);
        Route::get('/articles/{slug}', [ArticleController::class, 'show']);
        Route::get('/articles/{slug}/seo', [ArticleController::class, 'seo']);
        Route::get('/research', [ResearchReportController::class, 'index']);
        Route::get('/research/{slug}', [ResearchReportController::class, 'show']);
        Route::get('/support/articles', [SupportArticleController::class, 'index']);
        Route::get('/support/articles/{slug}', [SupportArticleController::class, 'show']);
        Route::get('/support/guides', [InterpretationGuideController::class, 'index']);
        Route::get('/support/guides/{slug}', [InterpretationGuideController::class, 'show']);
        Route::get('/support/interpretation-guides', [InterpretationGuideController::class, 'index']);
        Route::get('/support/interpretation-guides/{slug}', [InterpretationGuideController::class, 'show']);
        Route::get('/content-pages/{slug}', [ContentPageController::class, 'show']);
    });

    $cmsAdminMiddleware = [
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        StartSession::class,
        SetOpsRequestContext::class,
        AdminAuth::class,
        ResolveOrgContext::class,
    ];

    Route::prefix('ops/seo-intel')
        ->middleware([
            ...$cmsAdminMiddleware,
            EnsureAdminTotpVerified::class,
            OpsAccessControl::class,
            EnsureSeoIntelReadAuthorized::class,
        ])
        ->group(function () {
            Route::get('/overview', [SeoIntelDashboardController::class, 'overview'])
                ->name('api.v0_5.ops.seo_intel.overview');
            Route::get('/url-truth', [SeoIntelDashboardController::class, 'urlTruth'])
                ->name('api.v0_5.ops.seo_intel.url_truth');
            Route::get('/issues', [SeoIntelDashboardController::class, 'issues'])
                ->name('api.v0_5.ops.seo_intel.issues');
            Route::get('/trends', [SeoIntelDashboardController::class, 'trends'])
                ->name('api.v0_5.ops.seo_intel.trends');
            Route::get('/page-performance', [SeoIntelDashboardController::class, 'pagePerformance'])
                ->name('api.v0_5.ops.seo_intel.page_performance');
            Route::get('/opportunity-queue', [SeoIntelDashboardController::class, 'opportunityQueue'])
                ->name('api.v0_5.ops.seo_intel.opportunity_queue');
            Route::get('/production-closeout', [SeoIntelDashboardController::class, 'productionCloseout'])
                ->name('api.v0_5.ops.seo_intel.production_closeout');
            Route::get('/content-lifecycle', [SeoIntelDashboardController::class, 'contentLifecycle'])
                ->name('api.v0_5.ops.seo_intel.content_lifecycle');
            Route::get('/technical-health', [SeoIntelDashboardController::class, 'technicalHealth'])
                ->name('api.v0_5.ops.seo_intel.technical_health');
            Route::get('/conversion-funnel', [SeoIntelDashboardController::class, 'conversionFunnel'])
                ->name('api.v0_5.ops.seo_intel.conversion_funnel');
            Route::get('/career-actions', [SeoIntelDashboardController::class, 'careerActions'])
                ->name('api.v0_5.ops.seo_intel.career_actions');
            Route::get('/start-cohort', [SeoIntelDashboardController::class, 'startCohort'])
                ->name('api.v0_5.ops.seo_intel.start_cohort');
            Route::get('/experiment-ledger', [SeoIntelDashboardController::class, 'experimentLedger'])
                ->name('api.v0_5.ops.seo_intel.experiment_ledger');
            Route::get('/weekly-decisions', [SeoIntelDashboardController::class, 'weeklyDecisions'])
                ->name('api.v0_5.ops.seo_intel.weekly_decisions');
            Route::get('/policy-gateway', [SeoIntelDashboardController::class, 'policyGateway'])
                ->name('api.v0_5.ops.seo_intel.policy_gateway');
            Route::post('/council/missions', [SeoCouncilMissionController::class, 'storeApi'])
                ->middleware(EnsureSeoCouncilMissionAuthorized::class)
                ->name('api.v0_5.ops.seo_intel.council.missions.store');
        });

    Route::prefix('ops/public-content-health')
        ->middleware([
            ...$cmsAdminMiddleware,
            EnsureCmsAdminAuthorized::class.':read',
        ])
        ->group(function () {
            Route::get('/runtime', PublicContentRuntimeMetricsController::class)
                ->name('api.v0_5.ops.public_content_health.runtime');
        });

    Route::middleware([
        ...$cmsAdminMiddleware,
        EnsureCmsAdminAuthorized::class.':read',
    ])->group(function () {
        Route::get('/internal/support-articles', [SupportArticleController::class, 'internalIndex']);
        Route::get('/internal/support-articles/{slug}', [SupportArticleController::class, 'internalShow']);
        Route::get('/internal/interpretation-guides', [InterpretationGuideController::class, 'internalIndex']);
        Route::get('/internal/interpretation-guides/{slug}', [InterpretationGuideController::class, 'internalShow']);
        Route::get('/internal/content-pages', [ContentPageController::class, 'internalIndex']);
        Route::get('/internal/landing-surfaces', [LandingSurfaceController::class, 'internalIndex']);
        Route::get('/internal/media-assets', [MediaLibraryController::class, 'internalIndex']);
        Route::get('/internal/research-reports', [ResearchReportController::class, 'internalIndex']);
        Route::get('/internal/research-reports/{slug}', [ResearchReportController::class, 'internalShow']);
    });

    Route::middleware([
        ...$cmsAdminMiddleware,
        EnsureCmsAdminAuthorized::class.':write',
    ])->group(function () {
        Route::put('/internal/support-articles/{slug}', [SupportArticleController::class, 'internalUpdate']);
        Route::put('/internal/interpretation-guides/{slug}', [InterpretationGuideController::class, 'internalUpdate']);
        Route::put('/internal/content-pages/{slug}', [ContentPageController::class, 'internalUpdate']);
        Route::put('/internal/landing-surfaces/{surfaceKey}', [LandingSurfaceController::class, 'internalUpdate']);
        Route::put('/internal/media-assets/{assetKey}', [MediaLibraryController::class, 'internalUpdate']);
        Route::post('/internal/media-assets/{assetKey}/upload', [MediaLibraryController::class, 'internalUpload']);
        Route::put('/internal/research-reports/{slug}', [ResearchReportController::class, 'internalUpdate']);
    });

    Route::middleware([PublicApiCacheHeaders::class, RecordPublicContentRuntime::class])->group(function () {
        Route::get('/public-topic-edges', PublicTopicEdgeController::class)
            ->name('api.v0_5.public_topic_edges.index');
        Route::get('/landing-surfaces/{surfaceKey}', [LandingSurfaceController::class, 'show']);
        Route::get('/media-assets', [MediaLibraryController::class, 'index']);
        Route::get('/media-assets/{assetKey}', [MediaLibraryController::class, 'show']);
        Route::get('/career-guides', [CareerGuideController::class, 'index']);
        Route::get('/career-guides/{slug}/seo', [CareerGuideController::class, 'seo']);
        Route::get('/career-guides/{slug}', [CareerGuideController::class, 'show']);
        Route::get('/career-jobs', [CareerJobController::class, 'index']);
        Route::get('/career-jobs/{slug}/seo', [CareerJobController::class, 'seo']);
        Route::get('/career-jobs/{slug}', [CareerJobController::class, 'show']);
        Route::get('/career-recommendations/mbti', [CareerRecommendationController::class, 'index']);
        Route::get('/career-recommendations/mbti/{type}', [CareerRecommendationController::class, 'show']);
        Route::get('/{family}-encyclopedia/{locale}/{edition}', EncyclopediaEditionController::class)
            ->whereIn('family', ['iq', 'eq', 'disc', 'riasec', 'jung'])
            ->whereIn('locale', ['zh', 'zh-TW', 'en'])
            ->where('edition', '(?:iq|eq|disc|riasec|jung)(?:-[a-z0-9]+)*');
        Route::get('/personality-content-assets', [PersonalityPublicContentAssetController::class, 'index']);
        Route::get('/personality-content-assets/{framework}/{entityType}/{code}', [PersonalityPublicContentAssetController::class, 'showByCode'])
            ->whereIn('framework', PersonalityPublicContentAsset::FRAMEWORKS)
            ->whereIn('entityType', PersonalityPublicContentAsset::ENTITY_TYPES);
        Route::get('/personality-content-assets/{framework}/{slug}', [PersonalityPublicContentAssetController::class, 'show'])
            ->whereIn('framework', PersonalityPublicContentAsset::FRAMEWORKS)
            ->where('slug', '[A-Za-z0-9][A-Za-z0-9/-]{0,159}');
        Route::get('/personality', [PersonalityController::class, 'index']);
        Route::get('/personality/mbti/trait-explanations', \App\Http\Controllers\API\V0_5\Cms\MbtiTraitExplanationsController::class);
        Route::get('/personality/comparisons', [PersonalityController::class, 'comparisonIndex']);
        Route::get('/personality/comparisons/{comparison}', [PersonalityController::class, 'comparison']);
        Route::get('/personality/{type}/result-intro', [PersonalityDesktopCloneController::class, 'intro'])
            ->where('type', '[A-Za-z]{4}-[AaTt]');
        Route::get('/personality/{type}/desktop-clone', [PersonalityDesktopCloneController::class, 'show'])
            ->where('type', '[A-Za-z]{4}(?:-[AaTt])?');
        Route::get('/personality/{type}/seo', [PersonalityController::class, 'seo'])
            ->where('type', '[A-Za-z]{4}(?:-[AaTt])?');
        Route::get('/personality/{type}', [PersonalityController::class, 'show'])
            ->where('type', '[A-Za-z]{4}(?:-[AaTt])?');
        Route::get('/topics', [TopicController::class, 'index']);
        Route::get('/topics/{slug}/seo', [TopicController::class, 'seo']);
        Route::get('/topics/{slug}', [TopicController::class, 'show']);
    });

    Route::middleware([
        ...$cmsAdminMiddleware,
        EnsureCmsAdminAuthorized::class.':write',
    ])->group(function () {
        Route::post('/cms/articles', [ArticleController::class, 'store']);
        Route::put('/cms/articles/{id}', [ArticleController::class, 'update']);
        Route::post('/cms/articles/{id}/seo', [ArticleController::class, 'generateSeo']);
    });

    Route::middleware([
        ...$cmsAdminMiddleware,
        EnsureCmsAdminAuthorized::class.':release',
    ])->group(function () {
        Route::post('/cms/articles/{id}/publish', [ArticleController::class, 'publish']);
        Route::post('/cms/articles/{id}/unpublish', [ArticleController::class, 'unpublish']);
    });

    Route::prefix('internal/career/crosswalk')->group(function () use ($cmsAdminMiddleware) {
        Route::middleware([
            ...$cmsAdminMiddleware,
            EnsureCmsAdminAuthorized::class.':read',
        ])->group(function () {
            Route::get('/review-queue', [CareerCrosswalkReviewQueueController::class, 'index']);
            Route::get('/review-queue/{slug}', [CareerCrosswalkReviewQueueController::class, 'show']);
            Route::get('/patches/{slug}', [CareerCrosswalkPatchController::class, 'history']);
            Route::get('/override/{slug}', [CareerCrosswalkOverrideController::class, 'show']);
        });

        Route::middleware([
            ...$cmsAdminMiddleware,
            EnsureCmsAdminAuthorized::class.':write',
        ])->group(function () {
            Route::post('/patches', [CareerCrosswalkPatchController::class, 'store']);
        });

        Route::middleware([
            ...$cmsAdminMiddleware,
            EnsureCmsAdminAuthorized::class.':release',
        ])->group(function () {
            Route::post('/patches/{patchKey}/approve', [CareerCrosswalkPatchController::class, 'approve']);
            Route::post('/patches/{patchKey}/reject', [CareerCrosswalkPatchController::class, 'reject']);
        });
    });
});
