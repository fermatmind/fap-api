<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use App\Exceptions\Api\ApiProblemException;
use App\Services\Commerce\OrderManager;
use Database\Seeders\Pr19CommerceSeeder;
use Database\Seeders\ScaleRegistrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class LocalizedOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_attempt_locale_blocks_new_orders_without_changing_existing_orders(): void
    {
        (new ScaleRegistrySeeder)->run();
        (new Pr19CommerceSeeder)->run();
        $orders = app(OrderManager::class);
        $create = fn ($id, $key) => $orders->createOrder(0, null, 'owner', 'MBTI_CREDIT', 1, $id, 'billing', $key);
        foreach (['en', 'zh-CN', 'zh-TW'] as $locale) {
            $id = (string) Str::uuid();
            $this->insertAttempt($id, 'owner', $locale);
            $existing = $create($id, $id);
            $this->assertTrue($existing['ok'], json_encode($existing));
            DB::table('attempts')->where('id', $id)->update(['locale' => 'es']);
            $this->assertSame($existing['order_no'], $create($id, $id)['order_no']);
        }
        $count = DB::table('orders')->count();
        foreach (['es', 'es-MX', 'pt_BR', 'fr', 'de', 'ja', 'ko', 'it', 'nl', 'pl', 'tr', 'id', 'ar', 'fa', 'ur', 'hi', 'bn', 'mr', 'ta', 'ru', 'vi', 'th', 'tl', 'fil-PH', 'tl_PH'] as $locale) {
            $id = (string) Str::uuid();
            $this->insertAttempt($id, 'owner', $locale);
            foreach ([null, $id] as $key) {
                try {
                    $create($id, $key);
                    $this->fail('A free-only attempt reached order creation.');
                } catch (ApiProblemException $exception) {
                    $this->assertSame(403, $exception->getStatusCode());
                }
            }
        }
        foreach (['RIASEC', 'CAREER94', 'EQ_60', 'DISC_BEHAVIOR', 'IQ_INTELLIGENCE_QUOTIENT',
            'JUNG_COGNITIVE_FUNCTIONS', 'JUNG_ARCHETYPES', 'BIG5_OCEAN', 'ENNEAGRAM'] as $scale) {
            $id = (string) Str::uuid();
            $this->insertAttempt($id, 'owner', 'es');
            DB::table('attempts')->where('id', $id)->update(['scale_code' => $scale]);
            try {
                $response = $create($id, $id);
                $this->assertFalse($response['ok']);
                $this->assertSame('SKU_NOT_ELIGIBLE', $response['error']);
            } catch (ApiProblemException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertSame($count, DB::table('orders')->count());
    }

    public function test_career94_eligible_sku_cannot_create_a_localized_order(): void
    {
        config(['payments.career94.enabled' => true, 'payments.providers.alipay.enabled' => true,
            'pay.alipay.default.app_id' => 'fixture', 'pay.alipay.default.seller_id' => 'fixture']);
        (new ScaleRegistrySeeder)->run();
        (new Pr19CommerceSeeder)->run();
        $id = (string) Str::uuid();
        $this->insertAttempt($id, 'owner', 'es');
        DB::table('attempts')->where('id', $id)->update(['scale_code' => 'CAREER94', 'scale_version' => 'career_v1',
            'user_id' => 123, 'question_count' => 94, 'submitted_at' => now(),
            'result_json' => json_encode(['interest_shape' => ['state' => 'differentiated']])]);
        try {
            $response = app(OrderManager::class)->createOrder(0, '123', null, 'CAREER94_REPORT_CNY_299', 1, $id, 'alipay');
            $this->fail('Expected language refusal: '.json_encode($response));
        } catch (ApiProblemException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $this->assertDatabaseMissing('orders', ['target_attempt_id' => $id]);
    }

    private function insertAttempt(string $attemptId, string $anonId, string $locale = 'zh-CN'): void
    {
        DB::table('attempts')->insert([
            'id' => $attemptId,
            'ticket_code' => 'FMT-'.strtoupper(substr(str_replace('-', '', $attemptId), 0, 8)),
            'org_id' => 0,
            'user_id' => null,
            'anon_id' => $anonId,
            'scale_code' => 'MBTI',
            'scale_version' => 'v0.3',
            'region' => 'CN_MAINLAND',
            'locale' => $locale,
            'question_count' => 93,
            'answers_summary_json' => json_encode(['stage' => 'seed'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'client_platform' => 'test',
            'client_version' => '1.0.0',
            'channel' => 'test',
            'started_at' => now()->subMinute(),
            'submitted_at' => now(),
            'pack_id' => 'MBTI',
            'dir_version' => 'v1',
            'content_package_version' => 'v1',
            'scoring_spec_version' => 'mbti_spec_2026Q1_v1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
