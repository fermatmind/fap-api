<?php

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Services\Analytics\AccessTestDailyBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MbtiAttributionEventIngestTest extends TestCase
{
    use RefreshDatabase;

    public function test_mbti_cta_ingest_counts_canonical_paths_separately_and_rejects_mismatches(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');
        $this->withHeaders(['X-Track-Ingest-Token' => 'ingest_test_token']);
        foreach (['zh', 'zh-TW'] as $locale) {
            $path = '/'.$locale.'/tests/mbti-personality-test-16-personality-types';
            $event = [
                'eventName' => 'mbti_landing_cta_click',
                'requestId' => 'mbti-cta-'.$locale,
                'path' => $path,
                'timestamp' => '2026-11-17T10:00:00Z',
                'payload' => ['form_code' => 'mbti_93', 'landing_path' => $path, 'locale' => 'zh'],
            ];
            $this->postJson('/api/v0.5/seo/attribution/events', $event)->assertStatus(202);
            $this->postJson('/api/v0.5/seo/attribution/events', [
                ...$event, 'path' => '/zh/tests/mbti',
            ])->assertStatus(422);
        }

        $this->assertSame(0, Artisan::call('analytics:report-mbti-attribution-daily', [
            '--canonical-landing' => true,
            '--from' => '2026-11-17',
            '--to' => '2026-11-17',
            '--json' => true,
        ]));
        $rows = array_column(json_decode(Artisan::output(), true)['rows'], null, 'landing_path');
        $this->assertCount(2, $rows);
        foreach (['zh', 'zh-TW'] as $locale) {
            $row = $rows['/'.$locale.'/tests/mbti-personality-test-16-personality-types'];
            $this->assertSame('mbti_93', $row['form_code']);
            $this->assertSame(1, $row['cta_clicks']);
            $this->assertSame(0, $row['successful_starts']);
        }
    }

    public function test_empty_envelope_authentication_probe_never_creates_an_event(): void
    {
        $before = DB::table('events')->count();
        config()->set('fap.events.ingest_token', 'public_probe_fixture_0123456789abcdef');
        $this->withHeaders(['X-Track-Ingest-Token' => 'public_probe_fixture_0123456789abcdef'])
            ->postJson('/api/v0.5/seo/attribution/events', [])
            ->assertStatus(422)->assertJsonPath('error_code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['details' => ['eventName']]);
        $this->withHeaders(['X-Track-Ingest-Token' => 'wrong_fixture'])
            ->postJson('/api/v0.5/seo/attribution/events', [])
            ->assertStatus(401)->assertJsonPath('error_code', 'UNAUTHORIZED');
        config()->set('fap.events.ingest_token', '');
        $this->postJson('/api/v0.5/seo/attribution/events', [])
            ->assertStatus(503)->assertJsonPath('error_code', 'INGEST_DISABLED');
        $this->assertSame($before, DB::table('events')->count());
    }

    public function test_browser_page_view_ingest_uses_request_ip_without_a_server_token(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $response = $this->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.42',
            'HTTP_USER_AGENT' => 'Mozilla/5.0',
        ])->withHeaders([
            'Origin' => 'https://fermatmind.com',
            'X-FermatMind-IP-Day' => '2026-09-18',
            'X-FermatMind-IP-Day-Hash' => str_repeat('f', 64),
        ])->postJson('/api/v0.5/seo/attribution/events', [
            'eventName' => 'landing_pv',
            'path' => '/zh/brand',
            'timestamp' => '2026-09-18T10:00:00+08:00',
            'payload' => [
                'url' => '/zh/brand',
                'locale' => 'zh',
                'page_type' => 'company',
            ],
        ]);

        $response->assertStatus(202);
        $this->assertDatabaseHas('events', [
            'event_code' => 'landing_pv',
            'analytics_ip_hash' => hash_hmac(
                'sha256',
                'access_test_statistics.v1|203.0.113.42',
                'ingest_test_token'
            ),
            'analytics_ip_status' => 'direct',
            'analytics_eligible' => 1,
        ]);
        $this->assertDatabaseMissing('events', [
            'analytics_ip_hash' => str_repeat('f', 64),
        ]);
    }

    public function test_browser_request_ids_are_accepted_and_access_totals_increase(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');
        $day = CarbonImmutable::parse('2026-10-23', 'Asia/Shanghai');

        foreach (['203.0.113.42', '203.0.113.43'] as $index => $ip) {
            $requestId = 'browser-page-view-'.$index;
            $this->withServerVariables(['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => 'Mozilla/5.0'])
                ->withHeaders(['Origin' => 'https://fermatmind.com', 'X-Request-Id' => 'transport-'.$index])
                ->postJson('/api/v0.5/seo/attribution/events', [
                    'requestId' => $requestId,
                    'eventName' => 'landing_pv',
                    'path' => '/zh',
                    'timestamp' => '2026-10-23T14:00:00Z',
                    'payload' => ['url' => '/zh', 'locale' => 'zh', 'page_type' => 'home'],
                ])->assertStatus(202);

            $this->assertDatabaseHas('events', ['event_name' => 'landing_pv', 'request_id' => $requestId]);
            app(AccessTestDailyBuilder::class)->refresh($day, $day, [0]);
            $this->assertDatabaseHas('analytics_access_test_daily', [
                'day' => '2026-10-23', 'org_id' => 0, 'scale_code' => '*', 'form_code' => '*', 'locale' => '*',
                'valid_visit_ips' => $index + 1, 'valid_page_views' => $index + 1,
            ]);
        }
    }

    public function test_browser_ingest_rejects_invalid_request_ids_and_unknown_envelope_fields(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');
        $envelope = ['eventName' => 'landing_pv', 'path' => '/zh', 'payload' => ['url' => '/zh', 'locale' => 'zh']];

        foreach (['bad id', 'person@example.com', str_repeat('a', 129), ['not-a-string']] as $requestId) {
            $this->withHeaders(['Origin' => 'https://fermatmind.com'])
                ->postJson('/api/v0.5/seo/attribution/events', ['requestId' => $requestId, ...$envelope])
                ->assertStatus(422)->assertJsonStructure(['details' => ['requestId']]);
        }
        $this->withHeaders(['Origin' => 'https://fermatmind.com'])
            ->postJson('/api/v0.5/seo/attribution/events', ['unexpected' => 'value', ...$envelope])
            ->assertStatus(422)->assertJsonStructure(['details' => ['unexpected']]);
        $this->assertSame(0, DB::table('events')->count());
    }

    public function test_browser_ingest_cannot_submit_other_events_or_omit_the_allowed_origin(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');
        $payload = [
            'path' => '/zh/brand',
            'timestamp' => '2026-09-18T10:00:00+08:00',
            'payload' => ['url' => '/zh/brand', 'locale' => 'zh'],
        ];

        $this->withHeaders(['Origin' => 'https://fermatmind.com'])
            ->postJson('/api/v0.5/seo/attribution/events', ['eventName' => 'start_test', ...$payload])
            ->assertUnauthorized();
        $this->withHeaders(['Origin' => ''])
            ->postJson('/api/v0.5/seo/attribution/events', ['eventName' => 'landing_pv', ...$payload])
            ->assertUnauthorized();

        $this->assertSame(0, DB::table('events')->count());
    }

    public function test_seo_ingest_persists_only_the_authenticated_identity_digest_and_filter_labels(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');
        $digest = str_repeat('d', 64);

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
            'X-Request-Id' => 'page-request-123',
            'X-FermatMind-IP-Day' => '2026-09-18',
            'X-FermatMind-IP-Day-Hash' => $digest,
        ])->postJson('/api/v0.5/seo/attribution/events', [
            'eventName' => 'landing_pv',
            'path' => '/zh/articles/example',
            'timestamp' => '2026-09-18T10:00:00+08:00',
            'payload' => [
                'url' => '/zh/articles/example',
                'locale' => 'zh',
                'environment' => 'production',
                'traffic_quality' => 'human',
                'is_bot' => false,
                'is_qa' => false,
                'is_internal' => false,
            ],
        ]);

        $response->assertStatus(202);
        $this->assertDatabaseHas('events', [
            'request_id' => 'page-request-123',
            'analytics_ip_hash' => $digest,
            'analytics_ip_status' => 'trusted_digest',
            'analytics_eligible' => 1,
            'analytics_rule_version' => 'access_test_statistics.v1',
        ]);

        $encoded = json_encode(DB::table('events')->where('request_id', 'page-request-123')->first(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('203.0.113.', $encoded);
    }

    public function test_public_ingest_rejects_server_authoritative_result_ready(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
        ])->postJson('/api/v0.3/analytics/mbti-attribution-events', [
            'eventName' => 'result_ready',
            'anonymousId' => 'anon_forged_result_ready',
            'path' => '/en/tests/mbti-personality-test-16-personality-types',
            'payload' => [
                'scale_code' => 'MBTI',
                'form_code' => 'mbti_93',
                'locale' => 'en',
            ],
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('error_code', 'INVALID_EVENT_NAME');
        $this->assertSame(0, DB::table('events')->where('event_code', 'result_ready')->count());
    }

    public function test_ingest_endpoint_persists_mbti_attribution_event_with_envelope_payload(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
        ])->postJson('/api/v0.3/analytics/mbti-attribution-events', [
            'eventName' => 'landing_view',
            'anonymousId' => 'anon_pr7_001',
            'path' => '/zh/topics/mbti',
            'timestamp' => '2026-04-06T10:00:00+08:00',
            'payload' => [
                'entry_surface' => 'mbti_topic_detail',
                'source_page_type' => 'topic_detail',
                'target_action' => 'start_mbti_test_primary',
                'test_slug' => 'mbti-personality-test-16-personality-types',
                'form_code' => 'mbti_144',
                'landing_path' => '/zh/topics/mbti',
                'locale' => 'zh',
            ],
        ]);

        $response->assertStatus(202);
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('event_code', 'landing_view');

        $row = DB::table('events')
            ->where('event_code', 'landing_view')
            ->where('anon_id', 'anon_pr7_001')
            ->first();

        $this->assertNotNull($row);
        $this->assertSame(0, (int) ($row->org_id ?? 0));

        $meta = is_array($row->meta_json ?? null)
            ? $row->meta_json
            : (json_decode((string) ($row->meta_json ?? '{}'), true) ?: []);

        $this->assertSame('mbti_topic_detail', $meta['entry_surface'] ?? null);
        $this->assertSame('/zh/topics/mbti', $meta['landing_path'] ?? null);
    }

    public function test_ingest_endpoint_accepts_canonical_submit_attempt_payload(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
        ])->postJson('/api/v0.3/analytics/mbti-attribution-events', [
            'eventName' => 'submit_attempt',
            'anonymousId' => 'anon_submit_001',
            'path' => '/en/tests/big-five-personality-test/take',
            'timestamp' => '2026-05-14T20:00:00Z',
            'payload' => [
                'slug' => 'big-five-personality-test',
                'test_slug' => 'big-five-personality-test',
                'scale_code' => 'BIG5_OCEAN',
                'form_code' => 'big5_90',
                'attempt_id' => 'attempt-big5-123',
                'answered_count' => 90,
                'durationMs' => 121000,
                'duration_ms' => 121000,
                'duration_bucket' => '1_3m',
                'landing_path' => '/en/tests/big-five-personality-test',
                'current_path' => '/en/tests/big-five-personality-test/take',
                'utm_source' => 'google',
                'session_id' => 'anon_submit_001',
                'locale' => 'en',
            ],
        ]);

        $response->assertStatus(202);
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('event_code', 'submit_attempt');

        $row = DB::table('events')
            ->where('event_code', 'submit_attempt')
            ->where('anon_id', 'anon_submit_001')
            ->first();

        $this->assertNotNull($row);
        $this->assertSame('BIG5_OCEAN', (string) ($row->scale_code ?? ''));
        $this->assertSame('attempt-big5-123', (string) ($row->attempt_id ?? ''));

        $meta = is_array($row->meta_json ?? null)
            ? $row->meta_json
            : (json_decode((string) ($row->meta_json ?? '{}'), true) ?: []);

        $this->assertSame('submit_attempt', (string) ($row->event_name ?? ''));
        $this->assertSame('big-five-personality-test', $meta['test_slug'] ?? null);
        $this->assertSame(90, (int) ($meta['raw_payload']['answered_count'] ?? 0));
        $this->assertSame(121000, (int) ($meta['raw_payload']['durationMs'] ?? 0));
        $this->assertSame('/en/tests/big-five-personality-test/take', $meta['raw_payload']['current_path'] ?? null);
    }

    public function test_seo_attribution_endpoint_accepts_canonical_conversion_funnel_and_sanitizes_dimensions(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $events = [
            'landing_pv' => '/en/articles/personality-types?token=secret',
            'article_to_test_click' => '/en/articles/personality-types?email=person@example.com',
            'start_test' => '/en/tests/mbti-personality-test-16-personality-types/take?attempt_id=raw_attempt',
            'complete_test' => '/en/tests/mbti-personality-test-16-personality-types/take?result_id=raw_result',
            'view_result' => '/en/tests/mbti-personality-test-16-personality-types?order_id=raw_order',
            'return_public_content' => '/en/articles/personality-types?from=result',
        ];

        foreach ($events as $eventName => $path) {
            $response = $this->withHeaders([
                'Authorization' => 'Bearer ingest_test_token',
            ])->postJson('/api/v0.5/seo/attribution/events', [
                'eventName' => $eventName,
                'path' => $path,
                'timestamp' => '2026-06-09T02:00:00Z',
                'payload' => [
                    'url' => 'https://fermatmind.com'.$path,
                    'lang' => 'en',
                    'page_type' => in_array($eventName, ['landing_pv', 'return_public_content'], true) ? 'article' : 'test',
                    'source_url' => 'https://fermatmind.com/en/articles/personality-types?token=secret',
                    'source_article' => 'personality-types',
                    'target_test' => '/en/tests/mbti-personality-test-16-personality-types?session=secret',
                    'scale_id' => 'MBTI',
                    'form_id' => 'mbti_144',
                    'session_id' => 'seo_sess_1234567890abcdef',
                    'referrer' => 'https://www.google.com/search?q=mbti&email=person@example.com',
                ],
            ]);

            $response->assertStatus(202);
            $response->assertJsonPath('event_code', $eventName);
        }

        $this->assertSame(1, DB::table('events')->where('event_code', 'article_to_test_click')->count());
        $this->assertSame(1, DB::table('events')->where('event_code', 'start_test')->count());

        $row = DB::table('events')
            ->where('event_code', 'article_to_test_click')
            ->first();

        $this->assertNotNull($row);

        $meta = is_array($row->meta_json ?? null)
            ? $row->meta_json
            : (json_decode((string) ($row->meta_json ?? '{}'), true) ?: []);

        $this->assertSame('article_to_test_click', (string) ($row->event_name ?? ''));
        $this->assertSame('/en/articles/personality-types', $meta['path'] ?? null);
        $this->assertSame('https://fermatmind.com/en/articles/personality-types', $meta['seo_conversion']['url'] ?? null);
        $this->assertSame('https://fermatmind.com/en/articles/personality-types', $meta['seo_conversion']['source_url'] ?? null);
        $this->assertSame('/en/tests/mbti-personality-test-16-personality-types', $meta['seo_conversion']['target_test'] ?? null);
        $this->assertSame('seo_sess_1234567890abcdef', $meta['seo_conversion']['session_id'] ?? null);
        $this->assertStringNotContainsString('secret', json_encode($meta, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('person@example.com', json_encode($meta, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('raw_attempt', json_encode($meta, JSON_THROW_ON_ERROR));
    }

    public function test_history_attribution_persists_bounded_fields_and_traditional_chinese(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $person = '/zh-TW/tests/explore/global-history-quiz/results/wu-zetian';
        $destination = '/zh-TW/tests/career-planning-and-work-style-test';
        foreach (['landing_pv', 'article_to_test_click', 'start_test', 'complete_test'] as $event) {
            $path = in_array($event, ['landing_pv', 'article_to_test_click'], true) ? $person : $destination.'/take';
            $payload = [
                'url' => 'https://fermatmind.com'.$path.'?token=fixture-only',
                'source_url' => $person,
                'referral_source' => 'perplexity',
                'source_path' => $person,
                'destination_path' => $destination,
            ];
            if ($event !== 'landing_pv') {
                $payload['locale'] = 'zh-TW';
                $payload['lang'] = 'zh-TW';
            }
            $this->withToken('ingest_test_token')->postJson('/api/v0.5/seo/attribution/events', [
                'eventName' => $event,
                'path' => $path,
                'payload' => $payload,
            ])->assertStatus(202);

            $row = DB::table('events')->where('event_code', $event)->sole();
            $meta = json_decode($row->meta_json, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('zh-TW', $row->locale);
            $this->assertSame('zh-TW', $meta['seo_conversion']['lang']);
            $this->assertSame('perplexity', $meta['seo_conversion']['referral_source']);
            $this->assertSame($person, $meta['seo_conversion']['source_path']);
            $this->assertSame($destination, $meta['seo_conversion']['destination_path']);
            $this->assertStringNotContainsString('fixture-only', $row->meta_json);
        }
    }

    public function test_history_attribution_rejects_unbounded_fields_and_keeps_private_url_protection(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $endpoint = '/api/v0.5/seo/attribution/events';
        $atlas = '/en/tests/explore/global-history-quiz/personality-atlas';
        $invalid = [
            ['referral_source', 'person@example.com'],
            ['referral_source', 'Perplexity'],
            ['source_path', '/en/tests/play/global-history-quiz/results/napoleon-bonaparte'],
            ['source_path', $atlas.'?token=fixture-only'],
            ['destination_path', '/en/tests/eq-test-emotional-intelligence-assessment'],
            ['destination_path', '/en/tests/iq-test-intelligence-quotient-assessment?email=person@example.com'],
            ['attempt_id', 'raw-attempt'],
        ];
        foreach ($invalid as [$key, $value]) {
            $this->withToken('ingest_test_token')->postJson($endpoint, [
                'eventName' => 'article_to_test_click',
                'path' => $atlas,
                'payload' => [$key => $value],
            ])->assertUnprocessable();
        }

        foreach (['result', 'results', 'order', 'share', 'pay', 'payment', 'history'] as $segment) {
            $this->withToken('ingest_test_token')->postJson($endpoint, [
                'eventName' => 'landing_pv',
                'path' => '/en/'.$segment.'/private-id',
            ])->assertUnprocessable();
        }
        foreach ([
            '/en/tests/play/global-history-quiz/results/napoleon-bonaparte',
            '/en/tests/explore/global-history-quiz/results/napoleon-bonaparte/private',
            'https://example.com/en/tests/explore/global-history-quiz/results/napoleon-bonaparte',
        ] as $path) {
            $this->withToken('ingest_test_token')->postJson($endpoint, [
                'eventName' => 'article_to_test_click',
                'path' => $atlas,
                'payload' => ['source_url' => $path],
            ])->assertUnprocessable();
        }
        $this->assertSame(0, DB::table('events')->count());
    }

    public function test_seo_attribution_endpoint_rejects_private_paths_and_raw_business_identifiers(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $privatePath = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
        ])->postJson('/api/v0.5/seo/attribution/events', [
            'eventName' => 'start_test',
            'path' => '/en/results/private-result-id',
            'payload' => [
                'url' => '/en/results/private-result-id',
                'lang' => 'en',
                'page_type' => 'result',
                'scale_id' => 'MBTI',
                'form_id' => 'mbti_144',
                'session_id' => 'seo_sess_1234567890abcdef',
            ],
        ]);

        $privatePath->assertStatus(422);

        $rawIdentifier = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
        ])->postJson('/api/v0.5/seo/attribution/events', [
            'eventName' => 'complete_test',
            'path' => '/en/tests/mbti-personality-test-16-personality-types/take',
            'payload' => [
                'url' => '/en/tests/mbti-personality-test-16-personality-types/take',
                'lang' => 'en',
                'page_type' => 'test',
                'scale_id' => 'MBTI',
                'form_id' => 'mbti_144',
                'session_id' => 'seo_sess_1234567890abcdef',
                'order_id' => 'ord_raw_123',
            ],
        ]);

        $rawIdentifier->assertStatus(422);

        $privateReturn = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
        ])->postJson('/api/v0.5/seo/attribution/events', [
            'eventName' => 'return_public_content',
            'path' => '/en/tests/mbti-personality-test-16-personality-types/take',
            'payload' => [
                'url' => '/en/tests/mbti-personality-test-16-personality-types/take',
                'lang' => 'en',
                'page_type' => 'test_detail',
            ],
        ]);

        $privateReturn->assertStatus(422);

        $this->assertSame(0, DB::table('events')->count());
    }

    public function test_seo_attribution_route_forces_privacy_sanitization_for_general_event_names(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
        ])->postJson('/api/v0.5/seo/attribution/events', [
            'eventName' => 'landing_view',
            'path' => '/en/tests/mbti?session=private',
            'payload' => [
                'url' => 'https://fermatmind.com/en/tests/mbti?gclid=private',
                'landing_path' => '/en/tests/mbti?utm_term=private',
                'session_id' => 'seo_sess_1234567890abcdef',
            ],
        ]);

        $response->assertStatus(202);
        $row = DB::table('events')->where('event_code', 'landing_view')->first();
        $this->assertNotNull($row);
        $meta = is_array($row->meta_json ?? null)
            ? $row->meta_json
            : (json_decode((string) ($row->meta_json ?? '{}'), true) ?: []);
        $encoded = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->assertSame('/en/tests/mbti', $meta['path'] ?? null);
        $this->assertSame('https://fermatmind.com/en/tests/mbti', data_get($meta, 'raw_payload.url'));
        $this->assertStringNotContainsString('private', $encoded);
        $this->assertStringNotContainsString('?', $encoded);
    }

    public function test_ingest_endpoint_accepts_purchase_payload_with_non_pii_order_identifier(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
        ])->postJson('/api/v0.3/analytics/mbti-attribution-events', [
            'eventName' => 'purchase_success',
            'anonymousId' => 'anon_purchase_001',
            'path' => '/zh/orders/ord_masked_001',
            'payload' => [
                'order_no' => 'ord_12...0001',
                'transaction_id' => 'ord_12...0001',
                'attemptIdMasked' => 'attempt...0001',
                'orderNoMasked' => 'ord_12...0001',
                'amount' => 88,
                'currency' => 'CNY',
                'provider' => 'alipay',
                'scale_code' => 'MBTI',
                'form_code' => 'mbti_144',
                'locale' => 'zh',
            ],
        ]);

        $response->assertStatus(202);

        $row = DB::table('events')
            ->where('event_code', 'purchase_success')
            ->where('anon_id', 'anon_purchase_001')
            ->first();

        $this->assertNotNull($row);

        $meta = is_array($row->meta_json ?? null)
            ? $row->meta_json
            : (json_decode((string) ($row->meta_json ?? '{}'), true) ?: []);

        $this->assertSame('ord_12...0001', $meta['raw_payload']['transaction_id'] ?? null);
        $this->assertSame('CNY', $meta['raw_payload']['currency'] ?? null);
    }

    public function test_ingest_endpoint_rejects_missing_or_invalid_ingest_token(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $response = $this->postJson('/api/v0.3/analytics/mbti-attribution-events', [
            'eventName' => 'landing_view',
            'payload' => [
                'entry_surface' => 'mbti_topic_detail',
            ],
        ]);

        $response->assertStatus(401);
        $response->assertJsonPath('ok', false);
        $response->assertJsonPath('error_code', 'UNAUTHORIZED');
    }

    public function test_ingest_endpoint_rejects_when_ingest_token_is_not_configured(): void
    {
        config()->set('fap.events.ingest_token', '');

        $response = $this->postJson('/api/v0.3/analytics/mbti-attribution-events', [
            'eventName' => 'landing_view',
            'payload' => [
                'entry_surface' => 'mbti_topic_detail',
            ],
        ]);

        $response->assertStatus(503);
        $response->assertJsonPath('ok', false);
        $response->assertJsonPath('error_code', 'INGEST_DISABLED');

        $this->assertSame(0, DB::table('events')->count());
    }

    public function test_ingest_endpoint_rejects_unauthenticated_caller_supplied_org_header(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
            'X-Org-Id' => '42',
        ])->postJson('/api/v0.3/analytics/mbti-attribution-events', [
            'eventName' => 'landing_view',
            'payload' => [
                'entry_surface' => 'mbti_topic_detail',
            ],
        ]);

        $response->assertStatus(404);

        $this->assertSame(0, DB::table('events')->count());
    }

    public function test_ingest_endpoint_rejects_unexpected_payload_shape(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
        ])->postJson('/api/v0.3/analytics/mbti-attribution-events', [
            'eventName' => 'landing_view',
            'payload' => [
                'entry_surface' => 'mbti_topic_detail',
                'org_id' => 42,
            ],
        ]);

        $response->assertStatus(422);

        $this->assertSame(0, DB::table('events')->count());
    }

    public function test_ingest_endpoint_rejects_email_inside_tracking_payload(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
        ])->postJson('/api/v0.3/analytics/mbti-attribution-events', [
            'eventName' => 'purchase_success',
            'payload' => [
                'transaction_id' => 'person@example.com',
            ],
        ]);

        $response->assertStatus(422);

        $this->assertSame(0, DB::table('events')->count());
    }

    public function test_ingest_endpoint_rejects_malformed_identifiers(): void
    {
        config()->set('fap.events.ingest_token', 'ingest_test_token');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ingest_test_token',
        ])->postJson('/api/v0.3/analytics/mbti-attribution-events', [
            'eventName' => 'landing_view',
            'anonymousId' => ['not-scalar'],
            'payload' => [
                'entry_surface' => 'mbti_topic_detail',
            ],
        ]);

        $response->assertStatus(422);

        $this->assertSame(0, DB::table('events')->count());
    }
}
