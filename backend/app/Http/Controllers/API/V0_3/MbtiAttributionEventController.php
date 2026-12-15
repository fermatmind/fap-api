<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V0_3;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\Analytics\AccessTestIdentity;
use App\Services\Analytics\EntertainmentActivity;
use App\Services\Analytics\MbtiLandingAttribution;
use App\Services\Analytics\MeasurementFailureEventContract;
use App\Support\SchemaBaseline;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class MbtiAttributionEventController extends Controller
{
    /**
     * @var list<string>
     */
    private const TOP_LEVEL_KEYS = [
        'requestId',
        'eventName',
        'payload',
        'anonymousId',
        'path',
        'timestamp',
    ];

    /**
     * @var list<string>
     */
    private const PAYLOAD_KEYS = [
        'entry_surface',
        'source_page_type',
        'target_action',
        'slug',
        'test_slug',
        'scaleCode',
        'scale_code',
        'form_code',
        'landing_path',
        'current_path',
        'locale',
        'attempt_id',
        'attemptIdMasked',
        'target_attempt_id',
        'answered_count',
        'durationMs',
        'duration_ms',
        'duration_bucket',
        'order_no',
        'orderNo',
        'orderNoMasked',
        'order_id',
        'transaction_id',
        'amount',
        'value',
        'price',
        'currency',
        'provider',
        'pack_version',
        'manifest_hash',
        'norms_version',
        'quality_level',
        'locked',
        'variant',
        'sku_id',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_term',
        'utm_content',
        'gclid',
        'msclkid',
        'fbclid',
        'referrer',
        'session_id',
        'url',
        'lang',
        'page_type',
        'source_url',
        'source_article',
        'target_test',
        'scale_id',
        'form_id',
        'stage',
        'stage_detail',
        'status_group',
        'status_code',
        'error_code',
        'error_class',
        'request_id',
        'route',
        'device_class',
        'browser_class',
        'endpoint_class',
        'retry_bucket',
        'source_engine',
        'referral_source',
        'source_path',
        'destination_path',
        'consent_state',
        'is_internal',
        'is_qa',
        'is_bot',
        'environment',
        'traffic_quality',
    ];

    /**
     * @var list<string>
     */
    private const ALLOWED_EVENT_NAMES = [
        'landing_view',
        'start_click',
        MbtiLandingAttribution::CLICK_EVENT,
        'start_attempt',
        'submit_attempt',
        'view_result',
        'click_unlock',
        'create_order',
        'payment_confirmed',
        'purchase_success',
        'unlock_success',
        'invite_create_start',
        'invite_create_success',
        'invite_create_failed',
        'invite_share_or_copy',
        'invite_progress_advanced',
        'landing_pv',
        'article_to_test_click',
        'start_test',
        'complete_test',
        'return_public_content',
        'questions_load_failure',
        'submit_failure',
    ];

    /**
     * @var list<string>
     */
    private const SEO_CONVERSION_EVENT_NAMES = [
        'landing_pv',
        'article_to_test_click',
        'start_test',
        'complete_test',
        'view_result',
        'return_public_content',
    ];

    private const HISTORY_REFERRAL_SOURCE_RULE = 'in:doubao,perplexity,chatgpt,gemini,deepseek,yuanbao,zenodo,github,kaggle,huggingface,tianchi,openaire,other_external,direct,unknown';

    private const HISTORY_PUBLIC_ROOT = '/(?:zh|zh-TW|en)/tests/explore/global-history-quiz';

    private const HISTORY_SOURCE_PATH = '#\A'.self::HISTORY_PUBLIC_ROOT.'(?:/(?:personality-atlas|cox-1926|results/[a-z0-9-]+))?\z#';

    private const HISTORY_PERSON_PATH = '#\A'.self::HISTORY_PUBLIC_ROOT.'/results/[a-z0-9-]+\z#';

    private const HISTORY_DESTINATIONS = [
        'entertainment_result_history_mbti' => 'mbti-personality-test-16-personality-types',
        'entertainment_result_history_iq' => 'iq-test-intelligence-quotient-assessment',
        'entertainment_result_history_holland' => 'holland-career-interest-test-riasec',
        'entertainment_result_history_career' => 'career-planning-and-work-style-test',
    ];

    /**
     * @var list<string>
     */
    private const SEO_FORBIDDEN_IDENTIFIER_KEYS = [
        'attempt_id',
        'attemptIdMasked',
        'target_attempt_id',
        'order_no',
        'orderNo',
        'orderNoMasked',
        'order_id',
        'transaction_id',
    ];

    public function store(Request $request): JsonResponse
    {
        $authenticatedServer = $this->authorizeIngest($request);
        $this->rejectUnexpectedKeys($request->all(), self::TOP_LEVEL_KEYS, 'request');
        if (in_array($request->input('eventName'), EntertainmentActivity::EVENTS, true)) {
            abort_unless($authenticatedServer, 401);
            app(EntertainmentActivity::class)->record($request, $this->resolveOrgId($request));

            return response()->json(['ok' => true], 202);
        }
        $payloadInput = $request->input('payload');
        if ($payloadInput !== null && ! is_array($payloadInput)) {
            throw ValidationException::withMessages([
                'payload' => 'The payload field must be an array.',
            ]);
        }
        if (is_array($payloadInput)) {
            $this->rejectUnexpectedKeys($payloadInput, self::PAYLOAD_KEYS, 'payload');
        }

        $localeRule = in_array($request->input('eventName'), self::SEO_CONVERSION_EVENT_NAMES, true)
            ? 'in:en,zh,zh-cn,zh-CN,zh-TW'
            : 'in:en,zh,zh-cn,zh-CN';

        $data = $request->validate([
            'requestId' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'eventName' => ['required', 'string', 'max:64'],
            'payload' => ['nullable', 'array'],
            'payload.entry_surface' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.source_page_type' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.target_action' => ['nullable', 'string', 'max:128', 'regex:/\A[a-z0-9]+(?:_[a-z0-9]+)*\z/'],
            'payload.slug' => ['nullable', 'string', 'max:128', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'payload.test_slug' => ['nullable', 'string', 'max:128', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'payload.scaleCode' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.scale_code' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.form_code' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.landing_path' => ['nullable', 'string', 'max:512', 'regex:/\A\/[^\r\n]*\z/'],
            'payload.current_path' => ['nullable', 'string', 'max:512', 'regex:/\A\/[^\r\n]*\z/'],
            'payload.locale' => ['nullable', 'string', 'max:16', $localeRule],
            'payload.attempt_id' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.attemptIdMasked' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.target_attempt_id' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.answered_count' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'payload.durationMs' => ['nullable', 'integer', 'min:0', 'max:86400000'],
            'payload.duration_ms' => ['nullable', 'integer', 'min:0', 'max:86400000'],
            'payload.duration_bucket' => ['nullable', 'string', 'max:32', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.order_no' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.orderNo' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.orderNoMasked' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.order_id' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.transaction_id' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.amount' => ['nullable', 'numeric', 'min:0'],
            'payload.value' => ['nullable', 'numeric', 'min:0'],
            'payload.price' => ['nullable', 'numeric', 'min:0'],
            'payload.currency' => ['nullable', 'string', 'size:3', 'regex:/\A[A-Z]{3}\z/'],
            'payload.provider' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.pack_version' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.manifest_hash' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.norms_version' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.quality_level' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.locked' => ['nullable', 'boolean'],
            'payload.variant' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.sku_id' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.utm_source' => ['nullable', 'string', 'max:128', 'regex:/\A[^\r\n]*\z/'],
            'payload.utm_medium' => ['nullable', 'string', 'max:128', 'regex:/\A[^\r\n]*\z/'],
            'payload.utm_campaign' => ['nullable', 'string', 'max:128', 'regex:/\A[^\r\n]*\z/'],
            'payload.utm_term' => ['nullable', 'string', 'max:128', 'regex:/\A[^\r\n]*\z/'],
            'payload.utm_content' => ['nullable', 'string', 'max:128', 'regex:/\A[^\r\n]*\z/'],
            'payload.gclid' => ['nullable', 'string', 'max:256', 'regex:/\A[^\r\n]*\z/'],
            'payload.msclkid' => ['nullable', 'string', 'max:256', 'regex:/\A[^\r\n]*\z/'],
            'payload.fbclid' => ['nullable', 'string', 'max:256', 'regex:/\A[^\r\n]*\z/'],
            'payload.referrer' => ['nullable', 'string', 'max:512', 'regex:/\A[^\r\n]*\z/'],
            'payload.session_id' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.url' => ['nullable', 'string', 'max:512', 'regex:/\A[^\r\n]*\z/'],
            'payload.lang' => ['nullable', 'string', 'max:16', $localeRule],
            'payload.page_type' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.source_url' => ['nullable', 'string', 'max:512', 'regex:/\A[^\r\n]*\z/'],
            'payload.source_article' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:\/-]+\z/'],
            'payload.target_test' => ['nullable', 'string', 'max:512', 'regex:/\A[^\r\n]*\z/'],
            'payload.scale_id' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.form_id' => ['nullable', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.stage' => ['nullable', 'string', 'max:64'],
            'payload.stage_detail' => ['nullable', 'string', 'max:64'],
            'payload.status_group' => ['nullable', 'string', 'max:32'],
            'payload.status_code' => ['nullable', 'integer', 'min:0', 'max:599'],
            'payload.error_code' => ['nullable', 'string', 'max:64'],
            'payload.error_class' => ['nullable', 'string', 'max:64'],
            'payload.request_id' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'payload.route' => ['nullable', 'string', 'max:512', 'regex:/\A\/[^\r\n]*\z/'],
            'payload.device_class' => ['nullable', 'string', 'max:32'],
            'payload.browser_class' => ['nullable', 'string', 'max:32'],
            'payload.endpoint_class' => ['nullable', 'string', 'max:32'],
            'payload.retry_bucket' => ['nullable', 'string', 'max:32'],
            'payload.source_engine' => ['nullable', 'string', 'max:32'],
            'payload.referral_source' => ['nullable', 'string', self::HISTORY_REFERRAL_SOURCE_RULE],
            'payload.source_path' => ['nullable', 'string', 'max:512', 'regex:'.self::HISTORY_SOURCE_PATH],
            'payload.destination_path' => ['nullable', 'string', 'max:512', 'regex:#\A/(?:zh|zh-TW|en)/tests/(?:'.implode('|', self::HISTORY_DESTINATIONS).')\z#'],
            'payload.consent_state' => ['nullable', 'string', 'max:32'],
            'payload.is_internal' => ['nullable', 'boolean'],
            'payload.is_qa' => ['nullable', 'boolean'],
            'payload.is_bot' => ['nullable', 'boolean'],
            'payload.environment' => ['nullable', 'string', 'max:32'],
            'payload.traffic_quality' => ['nullable', 'string', 'max:32'],
            'anonymousId' => ['nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'path' => ['nullable', 'string', 'max:512', 'regex:/\A\/[^\r\n]*\z/'],
            'timestamp' => ['nullable', 'date'],
        ]);

        $eventName = strtolower(trim((string) ($data['eventName'] ?? '')));
        if (! in_array($eventName, self::ALLOWED_EVENT_NAMES, true)) {
            return response()->json([
                'ok' => false,
                'error_code' => 'INVALID_EVENT_NAME',
                'message' => 'eventName is not supported by mbti attribution ingest.',
            ], 422);
        }

        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
        if ($eventName !== 'article_to_test_click'
            && preg_match('/\A(?:entertainment|questionnaire)_result_[a-z0-9_]+\z/', $payload['target_action'] ?? '')
            && ! ($eventName === 'start_test' && $this->isHistoryDestinationStart($data['path'] ?? '', $payload))) {
            throw ValidationException::withMessages(['payload.target_action' => 'Result CTA action does not match this event.']);
        }
        if ($eventName === MbtiLandingAttribution::CLICK_EVENT) {
            abort_unless($authenticatedServer, 401);
            $landingPath = MbtiLandingAttribution::path($payload['landing_path'] ?? null);
            if ($landingPath === null || $landingPath !== ($data['path'] ?? null)
                || MbtiLandingAttribution::form($payload['form_code'] ?? null) === null) {
                throw ValidationException::withMessages(['payload' => 'Expected a canonical MBTI landing and supported form.']);
            }
            $payload = array_intersect_key($payload, array_flip([
                'landing_path', 'form_code', 'target_action', 'locale', 'traffic_quality',
            ]));
            $payload['entry_surface'] = 'mbti_test_landing';
            $payload['source_page_type'] = 'test_landing';
            $payload['scale_code'] = 'MBTI';
        }
        $isFailureMeasurementEvent = MeasurementFailureEventContract::isFailureEvent($eventName);
        $path = $this->normalizeOptionalString($data['path'] ?? null, 2048) ?? '/';
        $isSeoConversionEvent = $this->isSeoPrivacyIngest($request)
            || $this->isSeoConversionEvent($eventName, $payload);
        if ($isSeoConversionEvent) {
            $path = $this->sanitizeSeoPublicUrl($path, 'path') ?? '/';
            $payload = $this->sanitizeSeoConversionPayload($payload);
            if ($eventName === 'return_public_content') {
                $this->assertPublicReturnSurface($payload['page_type'] ?? null, $path);
            }
        }
        $anonymousId = $this->normalizeOptionalString($data['anonymousId'] ?? null, 128);
        $occurredAt = Carbon::parse((string) ($data['timestamp'] ?? now()->toISOString()));
        $accessTestIdentity = app(AccessTestIdentity::class);
        if ($authenticatedServer) {
            $accessTestIdentity->rememberAuthenticatedProxyChain($request);
            $identity = $accessTestIdentity->snapshotTrustedDigest(
                $request->header('X-FermatMind-IP-Day-Hash'),
                $request->header('X-FermatMind-IP-Day'),
                $payload,
                $occurredAt
            );
        } else {
            $identity = $accessTestIdentity->snapshotRequest($request, $occurredAt);
        }

        $attemptId = $this->normalizeOptionalString(
            $payload['attempt_id']
                ?? $payload['target_attempt_id']
                ?? null,
            64
        );

        $meta = $isFailureMeasurementEvent ? MeasurementFailureEventContract::sanitizeProperties($payload) : [
            'entry_surface' => $this->normalizeOptionalString($payload['entry_surface'] ?? null, 128) ?? 'unknown',
            'source_page_type' => $this->normalizeOptionalString($payload['source_page_type'] ?? null, 64) ?? 'unknown',
            'target_action' => $this->normalizeOptionalString($payload['target_action'] ?? null, 128),
            'test_slug' => $this->normalizeOptionalString($payload['test_slug'] ?? null, 128),
            'form_code' => $this->normalizeOptionalString($payload['form_code'] ?? $payload['form_id'] ?? null, 64),
            'landing_path' => $this->normalizeOptionalString($payload['landing_path'] ?? $payload['url'] ?? null, 512) ?? $path,
            'path' => $path,
            'anonymous_id' => $anonymousId,
            'target_attempt_id' => $this->normalizeOptionalString($payload['target_attempt_id'] ?? null, 64),
            'attempt_id' => $attemptId,
            'raw_payload' => $payload,
        ];
        if ($eventName === MbtiLandingAttribution::CLICK_EVENT) {
            $meta['traffic_quality'] = $payload['traffic_quality'] ?? null;
        }
        if ($isSeoConversionEvent) {
            $meta['seo_conversion'] = [
                'event_name' => $eventName,
                'url' => $this->normalizeOptionalString($payload['url'] ?? null, 512) ?? $path,
                'lang' => $this->normalizeOptionalString($payload['lang'] ?? $payload['locale'] ?? null, 16)
                    ?? $this->localeFromPath($path),
                'page_type' => $this->normalizeOptionalString($payload['page_type'] ?? $payload['source_page_type'] ?? null, 64) ?? 'unknown',
                'source_url' => $this->normalizeOptionalString($payload['source_url'] ?? null, 512),
                'source_article' => $this->normalizeOptionalString($payload['source_article'] ?? null, 128),
                'target_test' => $this->normalizeOptionalString($payload['target_test'] ?? null, 512),
                'scale_id' => $this->normalizeOptionalString($payload['scale_id'] ?? $payload['scale_code'] ?? $payload['scaleCode'] ?? null, 64),
                'form_id' => $this->normalizeOptionalString($payload['form_id'] ?? $payload['form_code'] ?? null, 64),
                'session_id' => $this->normalizeOptionalString($payload['session_id'] ?? null, 128),
                'referrer' => $this->normalizeOptionalString($payload['referrer'] ?? null, 512),
            ] + array_intersect_key($payload, array_flip(['referral_source', 'source_path', 'destination_path']));
        }

        $locale = $isFailureMeasurementEvent
            ? (string) ($meta['locale'] ?? 'unknown')
            : ($this->normalizeOptionalString($payload['locale'] ?? $payload['lang'] ?? null, 16)
                ?? $this->localeFromPath($path));

        $orgId = $this->resolveOrgId($request);
        $scaleCode = $isFailureMeasurementEvent
            ? (string) ($meta['scale_code'] ?? 'unknown')
            : ($this->normalizeOptionalString(
                $payload['scale_code']
                    ?? $payload['scaleCode']
                    ?? $payload['scale_id']
                    ?? null,
                64
            ) ?? 'MBTI');

        $attributes = [
            'id' => (string) Str::uuid(),
            'event_code' => $eventName,
            'event_name' => $eventName,
            'org_id' => $orgId,
            'anon_id' => $anonymousId,
            'attempt_id' => $attemptId,
            'meta_json' => $meta,
            'occurred_at' => $occurredAt,
            'scale_code' => $scaleCode,
            'channel' => 'web',
            'locale' => $locale,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if ($isFailureMeasurementEvent && SchemaBaseline::hasColumn('events', 'request_id')) {
            $attributes['request_id'] = $this->normalizeOptionalString($payload['request_id'] ?? null, 128);
        }

        if (SchemaBaseline::hasColumn('events', 'request_id') && empty($attributes['request_id'])) {
            $attributes['request_id'] = $this->normalizeOptionalString($data['requestId'] ?? null, 128)
                ?? $this->normalizeOptionalString($request->header('X-Request-Id'), 128);
        }

        if (SchemaBaseline::hasColumn('events', 'analytics_rule_version')) {
            $attributes['analytics_ip_hash'] = $identity['ip_hash'];
            $attributes['analytics_ip_status'] = $identity['ip_status'];
            $attributes['analytics_eligible'] = $identity['eligible'];
            $attributes['analytics_exclusion_reason'] = $identity['exclusion_reason'];
            $attributes['analytics_rule_version'] = $identity['rule_version'];
        }

        if (SchemaBaseline::hasColumn('events', 'scale_code_v2')) {
            $attributes['scale_code_v2'] = $scaleCode;
        }

        Event::query()->create($attributes);

        return response()->json([
            'ok' => true,
            'event_code' => $eventName,
            'org_id' => $orgId,
        ], 202);
    }

    private function authorizeIngest(Request $request): bool
    {
        $configuredToken = trim((string) config('fap.events.ingest_token', ''));
        $provided = trim((string) ($request->bearerToken() ?? ''));
        if ($provided === '') {
            $provided = trim((string) $request->header('X-Track-Ingest-Token', ''));
        }

        if ($configuredToken !== '' && $provided !== '' && hash_equals($configuredToken, $provided)) {
            return true;
        }

        $eventName = strtolower(trim((string) $request->input('eventName', '')));
        $origin = rtrim(trim((string) $request->header('Origin', '')), '/');
        $allowedOrigins = array_map(
            static fn (mixed $value): string => rtrim(trim((string) $value), '/'),
            (array) config('cors.allowed_origins', [])
        );
        if ($eventName === 'landing_pv'
            && $this->isSeoPrivacyIngest($request)
            && $origin !== ''
            && in_array($origin, $allowedOrigins, true)) {
            return false;
        }

        $status = $configuredToken === '' ? 503 : 401;
        abort(response()->json([
            'ok' => false,
            'error_code' => $status === 503 ? 'INGEST_DISABLED' : 'UNAUTHORIZED',
            'message' => $status === 503
                ? 'MBTI attribution ingest is not configured.'
                : 'Invalid ingest token.',
        ], $status));
    }

    private function resolveOrgId(Request $request): int
    {
        if (trim((string) ($request->header('X-Org-Id') ?? '')) !== '') {
            throw ValidationException::withMessages([
                'X-Org-Id' => 'Public MBTI attribution ingest does not accept caller-supplied tenant identifiers.',
            ]);
        }

        $attr = $request->attributes->get('org_id');
        if (is_numeric($attr)) {
            return max(0, (int) $attr);
        }

        return 0;
    }

    private function normalizeOptionalString(mixed $value, int $maxLength): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);
        if ($normalized === '') {
            return null;
        }

        if (mb_strlen($normalized, 'UTF-8') > $maxLength) {
            $normalized = mb_substr($normalized, 0, $maxLength, 'UTF-8');
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isSeoConversionEvent(string $eventName, array $payload): bool
    {
        if (! in_array($eventName, self::SEO_CONVERSION_EVENT_NAMES, true)) {
            return false;
        }

        if ($eventName !== 'view_result') {
            return true;
        }

        foreach (['url', 'lang', 'page_type', 'source_url', 'source_article', 'target_test', 'scale_id', 'form_id', 'session_id'] as $key) {
            if (array_key_exists($key, $payload)) {
                return true;
            }
        }

        return false;
    }

    // The history quiz carries its CTA attribution onto the destination's real start event.
    private function isHistoryDestinationStart(string $path, array $payload): bool
    {
        $source = $payload['source_path'] ?? '';
        $destination = $payload['destination_path'] ?? '';
        if ($source === '' || $destination === '') {
            return false;
        }

        // Both paths have already passed the history allowlists.
        $locale = explode('/', $source)[1];
        $slug = self::HISTORY_DESTINATIONS[$payload['target_action']] ?? null;
        if ($slug === null || $destination !== "/{$locale}/tests/{$slug}") {
            return false;
        }

        $take = $payload['target_action'] === 'entertainment_result_history_career'
            ? ($locale === 'en' ? '/en' : '/zh').'/career/assessment/take'
            : $destination.'/take';

        return $path === $take;
    }

    private function isSeoPrivacyIngest(Request $request): bool
    {
        $route = $request->route();

        return is_object($route) && ($route->defaults['seo_privacy_ingest'] ?? null) === true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizeSeoConversionPayload(array $payload): array
    {
        foreach (self::SEO_FORBIDDEN_IDENTIFIER_KEYS as $key) {
            if ($this->normalizeOptionalString($payload[$key] ?? null, 256) !== null) {
                throw ValidationException::withMessages([
                    'payload.'.$key => 'Canonical SEO conversion ingest does not accept raw attempt, order, or result identifiers.',
                ]);
            }
        }

        $sessionId = $this->normalizeOptionalString($payload['session_id'] ?? null, 128);
        if ($sessionId !== null && ! preg_match('/\Aseo_sess_[A-Za-z0-9_-]{16,96}\z/', $sessionId)) {
            throw ValidationException::withMessages([
                'payload.session_id' => 'Canonical SEO conversion session_id must use the seo_sess_ public session format.',
            ]);
        }

        foreach (['url', 'source_url', 'referrer', 'landing_path', 'current_path'] as $key) {
            if (array_key_exists($key, $payload)) {
                $payload[$key] = $this->sanitizeSeoPublicUrl($payload[$key], 'payload.'.$key);
            }
        }

        if (array_key_exists('target_test', $payload)) {
            $targetTest = $this->normalizeOptionalString($payload['target_test'], 512);
            if ($targetTest !== null && (str_starts_with($targetTest, '/') || preg_match('/\Ahttps?:\/\//i', $targetTest) === 1)) {
                $payload['target_test'] = $this->sanitizeSeoPublicUrl($targetTest, 'payload.target_test');
            }
        }

        $url = $this->normalizeOptionalString($payload['url'] ?? null, 512);
        if ($url !== null) {
            $payload['landing_path'] = $payload['landing_path'] ?? $url;
            $payload['current_path'] = $payload['current_path'] ?? $url;
        }

        if (isset($payload['lang']) && ! isset($payload['locale'])) {
            $payload['locale'] = $payload['lang'];
        }
        if (isset($payload['page_type']) && ! isset($payload['source_page_type'])) {
            $payload['source_page_type'] = $payload['page_type'];
        }
        if (isset($payload['form_id']) && ! isset($payload['form_code'])) {
            $payload['form_code'] = $payload['form_id'];
        }
        if (isset($payload['scale_id']) && ! isset($payload['scale_code'])) {
            $payload['scale_code'] = $payload['scale_id'];
        }

        return $payload;
    }

    private function sanitizeSeoPublicUrl(mixed $value, string $field): ?string
    {
        $normalized = $this->normalizeOptionalString($value, 512);
        if ($normalized === null) {
            return null;
        }

        $parts = parse_url($normalized);
        if ($parts === false) {
            throw ValidationException::withMessages([
                $field => 'Canonical SEO conversion URL is malformed.',
            ]);
        }

        $path = (string) ($parts['path'] ?? ($normalized[0] === '/' ? $normalized : '/'));
        if ($path === '') {
            $path = '/';
        }
        if (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        if ($this->isPrivateAnalyticsPath($path, strtolower((string) ($parts['host'] ?? '')))) {
            throw ValidationException::withMessages([
                $field => 'Canonical SEO conversion ingest does not accept private result, order, share, pay, or history paths.',
            ]);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== '' && ! in_array($scheme, ['http', 'https'], true)) {
            throw ValidationException::withMessages([
                $field => 'Canonical SEO conversion URL must use http, https, or a root-relative path.',
            ]);
        }

        if ($host !== '') {
            return ($scheme !== '' ? $scheme : 'https').'://'.$host.$path;
        }

        return $path;
    }

    private function isPrivateAnalyticsPath(string $path, string $host): bool
    {
        if (in_array($host, ['', 'fermatmind.com'], true) && preg_match(self::HISTORY_PERSON_PATH, $path) === 1) {
            return false;
        }

        return preg_match('#(^|/)(result|results|order|orders|share|shares|pay|payment|history)(/|$)#i', $this->decodePath($path)) === 1;
    }

    private function localeFromPath(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return match (explode('/', $path)[1] ?? '') {
            'zh-TW' => 'zh-TW',
            'zh' => 'zh',
            default => 'en',
        };
    }

    private function assertPublicReturnSurface(mixed $pageType, string $path): void
    {
        $family = strtolower(trim((string) $pageType));
        $publicFamily = in_array($family, [
            'tests', 'test', 'test_detail', 'test_hub',
            'articles_topics', 'article', 'article_hub', 'topic', 'topic_hub',
            'career', 'career_job', 'career_guide', 'career_hub',
            'personality', 'personality_hub', 'personality_profile',
            'trust_method_help', 'methodology', 'support_article', 'support_hub',
            'other_public', 'home', 'landing_page',
        ], true);
        $privatePath = preg_match('#(^|/)(take|attempt|attempts|result|results|report|reports|order|orders|share|shares|pay|payment|payments|history|account|recovery)(/|$)#i', $this->decodePath($path)) === 1;
        if (! $publicFamily || $privatePath) {
            throw ValidationException::withMessages([
                'payload.page_type' => 'Return attribution requires a registered public Page Family Policy surface.',
            ]);
        }
    }

    private function decodePath(string $path): string
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $decoded = rawurldecode($path);
            if ($decoded === $path) {
                break;
            }
            $path = $decoded;
        }

        return $path;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowedKeys
     */
    private function rejectUnexpectedKeys(array $input, array $allowedKeys, string $scope): void
    {
        $unexpected = array_values(array_diff(array_keys($input), $allowedKeys));
        if ($unexpected === []) {
            return;
        }

        throw ValidationException::withMessages([
            $unexpected[0] => "Unexpected MBTI attribution $scope field.",
        ]);
    }
}
