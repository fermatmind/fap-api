<?php

declare(strict_types=1);

namespace Tests\Feature\V0_3;

use App\Exceptions\Api\ApiProblemException;
use App\Models\Attempt;
use App\Services\Attempts\AttemptReleaseService;
use Database\Seeders\ScaleRegistrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AssessmentReleaseTest extends TestCase
{
    use RefreshDatabase;

    private function seedScales(): void
    {
        (new ScaleRegistrySeeder)->run();
    }

    private function issueAnonToken(string $anonId): string
    {
        $token = 'fm_'.(string) Str::uuid();
        DB::table('fm_tokens')->insert([
            'token' => $token,
            'token_hash' => hash('sha256', $token),
            'user_id' => null,
            'anon_id' => $anonId,
            'org_id' => 0,
            'role' => 'public',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $token;
    }

    public static function forms(): array
    {
        return [['MBTI', 'mbti_144'], ['MBTI', 'mbti_36'], ['MBTI', 'mbti_93'], ['IQ_INTELLIGENCE_QUOTIENT', 'IQ_MIXED_52']];
    }

    #[DataProvider('forms')]
    public function test_release_is_bound_across_rotation(string $scale, string $form): void
    {
        $this->seedScales();
        $anon = 'anon-release-test';
        $this->withHeaders(['X-Anon-Id' => $anon, 'Authorization' => 'Bearer '.$this->issueAnonToken($anon)]);
        $start = fn (string $lang, ?string $release = null) => $this->postJson('/api/v0.3/attempts/start', [
            'scale_code' => $scale,
            'form_code' => $form,
            ...($form === 'mbti_93' ? ['meta' => ['mbti_legacy_answered_count' => 1]] : []),
            'locale' => $lang,
            'anon_id' => $anon,
            ...($release === null ? [] : ['release' => $release]),
        ]);
        $start('es')->assertStatus(409);
        $start('es', 'R1')->assertStatus(409);
        $legacy = $start('en')->assertOk()->json();
        $binding = ['scale_code' => $scale, 'locale' => 'es', 'form_code' => $form];
        foreach (['pack_id', 'dir_version', 'content_package_version', 'scoring_spec_version', 'norm_version'] as $key) {
            $binding[$key] = $legacy[$key] ?: null;
        }
        if ($form === 'IQ_MIXED_52') {
            $binding['scoring_spec_version'] = 'iq_mixed_52_runtime_scoring_v1';
        }
        $path = "content_packs.assessment_releases.$scale.es.$form";
        $version = ['binding' => $binding, 'newAttempt' => true, 'oldRead' => true];
        $source = $scale === 'MBTI'
            ? base_path('../content_packages/default/CN_MAINLAND/zh-CN/'.$binding['dir_version'].'/questions.json')
            : resource_path('iq_mixed52/banks/IQ_MIXED_52/items.json');
        $items = json_decode(file_get_contents($source), true, flags: JSON_THROW_ON_ERROR)['items'];
        $version['items'] = array_map(static fn ($item) => [
            'question_id' => $item['question_id'],
            'title' => 'Pregunta '.$item['question_id'],
            'options' => array_map(static fn ($option) => [
                'code' => $option['code'], 'label' => 'Opción '.$option['code'],
            ], $item['options']),
        ], $items);
        config([$path => ['current' => 'R1', 'versions' => [
            'R1' => $version + ['copy' => 'primera'],
            'R2' => array_replace_recursive($version, ['copy' => 'segunda', 'items' => [['title' => 'Pregunta revisada']]]),
        ]]]);
        if ($form === 'mbti_93') {
            // Keep existing original-language clients, never publish a new legacy release.
            $start('es', 'R1')->assertStatus(409)->assertJsonPath('error_code', 'ASSESSMENT_RELEASE_UNAVAILABLE');

            return;
        }
        $first = $start('es', 'R1')->assertOk()->assertJsonPath('locale', 'es')->assertJsonPath('release', 'R1');
        $one = $first->json('attempt_id');
        $proof = ['X-Resume-Token' => $first->json('resume_token')];
        $draft = ['question_id' => $items[0]['question_id'], 'code' => $items[0]['options'][0]['code']];
        $this->putJson("/api/v0.3/attempts/$one/progress", [
            'seq' => 1, 'duration_ms' => 3000, 'answers' => [$draft],
        ], $proof)->assertOk();
        config(["$path.current" => 'R2', "$path.versions.R1.newAttempt" => false]);
        $start('es', 'R1')->assertStatus(409);
        $start('en', 'R2')->assertStatus(409);
        $two = $start('es', 'R2')->assertOk()->assertJsonPath('release', 'R2')->json('attempt_id');
        $this->assertNotSame($one, $two);
        $this->getJson("/api/v0.3/attempts/$two/questions?index=0")->assertOk()
            ->assertJsonPath('questions.items.0.title', 'Pregunta revisada');
        $start('zh-CN')->assertOk();
        $this->getJson("/api/v0.3/attempts/$one/progress", $proof)
            ->assertOk()->assertJsonPath('answered_count', 1)
            ->assertJsonPath('answers.0.question_id', $draft['question_id']);
        $attempt = Attempt::findOrFail($one);
        $resolver = app(AttemptReleaseService::class);
        $this->assertSame('primera', $resolver->pinned($attempt)['copy']);
        $url = "/api/v0.3/attempts/$one/questions?index=0";
        $this->getJson($url.'&locale=en')->assertStatus(409);
        $this->getJson($url.'&release=R2')->assertStatus(409);
        $this->getJson($url.'&locale=es&release=R1')->assertOk()
            ->assertJsonPath('locale', 'es')
            ->assertJsonPath('questions.items.0.title', $version['items'][0]['title']);
        $this->assertNull(data_get($attempt->answers_summary_json, 'meta.web_report_commerce'));
        $answers = array_map(static fn ($item) => [
            'question_id' => $item['question_id'], 'code' => $item['options'][0]['code'],
        ], $items);
        foreach (['pack_id', 'dir_version', 'content_package_version', 'scoring_spec_version', 'norm_version'] as $field) {
            DB::table('attempts')->where('id', $one)->update([$field => 'mismatch']);
            $this->getJson($url, $proof)->assertStatus(409);
            $this->getJson("/api/v0.3/attempts/$one/progress", $proof)->assertStatus(409);
            $this->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', [
                'attempt_id' => $one, 'answers' => $answers, 'duration_ms' => 252000,
            ])->assertStatus(409);
            DB::table('attempts')->where('id', $one)->update([$field => $binding[$field]]);
        }
        $this->postJson('/api/v0.3/attempts/submit?mode=sync_legacy', [
            'attempt_id' => $one, 'answers' => $answers, 'duration_ms' => 252000,
        ])->assertOk()->assertJsonPath('ok', true);
        $attempt->refresh();
        $this->assertSame('es', $attempt->locale);
        $this->assertSame('primera', $resolver->pinned($attempt)['copy']);
        config(["$path.versions.R1.copy" => 'changed']);
        $this->expectException(ApiProblemException::class);
        $resolver->pinned($attempt);
    }
}
