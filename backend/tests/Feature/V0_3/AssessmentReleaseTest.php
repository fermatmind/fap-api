<?php

declare(strict_types=1);

namespace Tests\Feature\V0_3;

use App\Exceptions\Api\ApiProblemException;
use App\Models\Attempt;
use App\Services\Assessment\Jung\JungBank;
use App\Services\Assessment\Scorers\Eq60ScorerV1NormedValidity;
use App\Services\Attempts\AttemptReleaseService;
use App\Services\Psychometrics\Eq60\NormGroupResolver;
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
        return [
            ['BIG5_OCEAN', 'big5_90'], ['RIASEC', 'riasec_60'], ['RIASEC', 'riasec_60', true], ['ENNEAGRAM', 'enneagram_likert_105'], ['EQ_60', 'eq_60'], ['EQ_60', 'eq_60', true],
            ['JUNG_ARCHETYPES', 'jung_archetypes_48'], ['JUNG_COGNITIVE_FUNCTIONS', 'jung_cognitive_functions_64'], ['MBTI', 'mbti_144'], ['MBTI', 'mbti_36'], ['MBTI', 'mbti_93'], ['IQ_INTELLIGENCE_QUOTIENT', 'IQ_MIXED_52']];
    }

    #[DataProvider('forms')]
    public function test_release_is_bound_across_rotation(string $scale, string $form, bool $localized = false): void
    {
        if ($scale === 'EQ_60' && $localized) {
            $this->app->instance(Eq60ScorerV1NormedValidity::class,
                new Eq60ScorerV1NormedValidity(app(NormGroupResolver::class)));
        }
        $this->seedScales();
        $anon = 'anon-release-test';
        $this->withHeaders(['X-Anon-Id' => $anon, 'Authorization' => 'Bearer '.$this->issueAnonToken($anon)]);
        $start = fn (string $lang, ?string $release = null) => $this->postJson('/api/v0.3/attempts/start', [
            'scale_code' => $scale,
            'form_code' => $form,
            ...($form === 'mbti_93' ? ['meta' => ['mbti_legacy_answered_count' => 1]] : []),
            'locale' => $lang,
            'anon_id' => $anon,
            ...($scale === 'BIG5_OCEAN' && $release ? ['consent' => ['accepted' => true, 'locale' => $lang, 'version' => 'v1', 'hash' => hash('sha256', 'v1|Aviso')]] : []),
            ...($release === null ? [] : ['release' => $release]),
        ]);
        $start('es')->assertStatus(str_starts_with($scale, 'JUNG_') ? 422 : 409);
        $start('es', 'R1')->assertStatus(409);
        $legacy = $start('en')->assertOk()->json();
        $binding = ['scale_code' => $scale, 'locale' => 'es', 'form_code' => $form];
        foreach (['pack_id', 'dir_version', 'content_package_version', 'scoring_spec_version', 'norm_version'] as $key) {
            $binding[$key] = $legacy[$key] ?: null;
        }
        if ($form === 'IQ_MIXED_52') {
            $binding['scoring_spec_version'] = 'iq_mixed_52_runtime_scoring_v1';
        }
        if ($scale === 'EQ_60') {
            $binding['region'] = $legacy['region'];
            $binding['norm_version'] = 'bootstrap_v1';
            if ($localized) {
                $groupId = 'es_all_18-60';
                $version = 'fixture_v1';
                $binding['norm_version'] = $version;
                $versionId = (string) Str::uuid();

                DB::table('scale_norms_versions')->insert([
                    'id' => $versionId,
                    'scale_code' => 'EQ_60',
                    'norm_id' => $groupId,
                    'region' => $binding['region'],
                    'locale' => 'es',
                    'version' => $version,
                    'group_id' => $groupId,
                    'gender' => 'ALL',
                    'age_min' => 18,
                    'age_max' => 60,
                    'source_id' => 'LOCAL_FIXTURE',
                    'source_type' => 'internal_prod',
                    'status' => 'CALIBRATED',
                    'is_active' => 1,
                    'published_at' => now(),
                    'checksum' => hash('sha256', $version.'|'.$groupId),
                    'meta_json' => json_encode(['seed' => true], JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('scale_norm_stats')->insert([
                    'id' => (string) Str::uuid(),
                    'norm_version_id' => $versionId,
                    'metric_level' => 'global',
                    'metric_code' => 'INDEX_SCORE',
                    'mean' => 53.5,
                    'sd' => 7.5,
                    'sample_n' => 2000,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
        if (str_starts_with($scale, 'JUNG_')) {
            $binding['content_package_version'] = $binding['dir_version'];
        }
        $path = "content_packs.assessment_releases.$scale.es.$form";
        $version = ['binding' => $binding, 'newAttempt' => true, 'oldRead' => true];
        if (str_starts_with($scale, 'JUNG_')) {
            $items = (new JungBank($scale))->questions('en');
        } elseif (! in_array($scale, ['MBTI', 'IQ_INTELLIGENCE_QUOTIENT'], true)) {
            $dir = base_path('content_packs/'.$scale.'/'.$binding['dir_version'].'/compiled/');
            $items = json_decode(file_get_contents($dir.'questions.compiled.json'), true)['questions_doc_by_locale']['en']['items'];
            if ($scale === 'EQ_60') {
                $options = json_decode(file_get_contents($dir.'options.compiled.json'), true)['option_anchors_by_locale']['en'];
                $items = array_map(fn ($item) => $item + ['options' => $options], $items);
            }
        } else {
            $source = $scale === 'MBTI'
                ? base_path('../content_packages/default/CN_MAINLAND/zh-CN/'.$binding['dir_version'].'/questions.json')
                : resource_path('iq_mixed52/banks/IQ_MIXED_52/items.json');
            $items = json_decode(file_get_contents($source), true, flags: JSON_THROW_ON_ERROR)['items'];
        }
        if ($scale !== 'RIASEC' || $localized) {
            $version['free_result'] = ['locale' => 'es', 'revision' => 'free-v1'];
        }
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
        if ($scale === 'RIASEC' && ! $localized) {
            foreach ([null, ['locale' => 'en', 'revision' => 'other'], ['locale' => 'es', 'revision' => ' ']] as $missing) {
                config(["$path.versions.R1.free_result" => $missing]);
                $start('es', 'R1')->assertStatus(409);
            }

            return;
        }
        if ($form === 'mbti_93') {
            // An old catalog entry must never reactivate the retired form in a new language.
            $start('es', 'R1')->assertStatus(409);

            return;
        }
        if ($scale === 'EQ_60' || str_starts_with($scale, 'JUNG_')) {
            $root = base_path();
            try {
                $this->app->setBasePath($root.'/missing-test-pack');
                $start('es', 'R1')->assertStatus(409);
                try {
                    app(AttemptReleaseService::class)->resolve($binding, 'R1');
                    self::fail('Missing release source accepted');
                } catch (ApiProblemException $exception) {
                    self::assertSame(409, $exception->getStatusCode());
                }
            } finally {
                $this->app->setBasePath($root);
            }
        }
        if ($scale === 'BIG5_OCEAN') {
            $start('es', 'R1')->assertStatus(409);
            foreach (['R1', 'R2'] as $rev) {
                config(["$path.versions.$rev.disclaimer" => ['locale' => 'es', 'version' => 'v1', 'text' => 'Aviso']]);
            }
        }
        $original = config("$path.versions.R1.items.0.options");
        config(["$path.versions.R1.items.0.options" => [...$original, ['label' => 'extra']]]);
        $start('es', 'R1')->assertStatus(409);
        config(["$path.versions.R1.items.0.options" => $original]);
        $first = $start('es', 'R1')->assertOk()->assertJsonPath('locale', 'es')->assertJsonPath('release', 'R1');
        $first->assertJsonPath('form_code', $form);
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
        if ($scale === 'BIG5_OCEAN') {
            $this->assertSame('es', data_get($attempt->answers_summary_json, 'meta.disclaimer_locale'));
            $this->assertSame(hash('sha256', 'v1|Aviso'), data_get($attempt->answers_summary_json, 'meta.disclaimer_hash'));
        }
        $resolver = app(AttemptReleaseService::class);
        $this->assertSame('primera', $resolver->pinned($attempt)['copy']);
        $url = "/api/v0.3/attempts/$one/questions?index=0";
        $this->getJson($url.'&locale=en')->assertStatus(409);
        $this->getJson($url.'&release=R2')->assertStatus(409);
        $this->getJson($url.'&locale=es&release=R1')->assertOk()
            ->assertJsonPath('attempt_id', $one)->assertJsonPath('release', 'R1')->assertJsonPath('form_code', $form)->assertJsonPath('question_count', count($items))
            ->assertJsonPath('locale', 'es')
            ->assertJsonPath('questions.items.0.title', $version['items'][0]['title']);
        $this->assertNull(data_get($attempt->answers_summary_json, 'meta.web_report_commerce'));
        $answers = array_map(static fn ($item) => [
            'question_id' => $item['question_id'], 'code' => $item['options'][0]['code'],
        ], $items);
        if ($scale === 'EQ_60') {
            foreach ($answers as $index => &$answer) {
                $answer['code'] = $items[$index]['options'][1 + $index % 3]['code'];
            }
            unset($answer);
            $this->travel(7)->minutes();
        }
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
        $attemptUrl = "/api/v0.3/attempts/$one";
        $response = $this->getJson($attemptUrl.'/result', $proof);
        $response->assertOk()->assertJsonPath('locale', 'es')->assertJsonPath('release', 'R1')
            ->assertJsonPath('scale_code', $scale)->assertJsonPath('form_code', $form)->assertJsonPath('access_level', 'free')
            ->assertJsonPath('result_revision', 'free-v1')->assertJsonMissingPath('report_purchase')
            ->assertJsonMissingPath('riasec_purchase')->assertJsonMissingPath('report');
        if ($scale === 'RIASEC') {
            $response->assertJsonCount(6, 'result.scores_pct');
        }
        if ($scale === 'EQ_60') {
            $response->assertJsonPath('result.low_confidence', false)->assertJsonCount(4, 'result.scores_pct');
        }
        $this->getJson($attemptUrl.'/result?locale=en', $proof)->assertStatus(409);
        $this->getJson($attemptUrl.'/report', $proof)->assertNotFound();
        $this->getJson($attemptUrl.'/report-access', $proof)->assertNotFound();
        config(["$path.versions.R1.oldRead" => false]);
        $this->getJson($attemptUrl.'/result', $proof)->assertStatus(409);
        config(["$path.versions.R1.oldRead" => true]);
        $this->assertSame('es', $attempt->locale);
        $this->assertSame('primera', $resolver->pinned($attempt)['copy']);
        if ($scale === 'EQ_60' && $localized) {
            DB::table('scale_norm_stats')->where('norm_version_id', $versionId)->update(['mean' => 54.5]);
            $this->getJson($url, $proof)->assertStatus(409);
            DB::table('scale_norm_stats')->where('norm_version_id', $versionId)->update(['mean' => 53.5]);
            $this->getJson($url, $proof)->assertOk();
            DB::table('scale_norms_versions')->where('id', $versionId)->update(['version' => 'fixture_v2']);
            $this->getJson($url, $proof)->assertStatus(409);
        }
        if ($scale === 'BIG5_OCEAN') {
            $pathRoot = sys_get_temp_dir().'/fm-'.bin2hex(random_bytes(10));
            $dependencies = ['policy.compiled.json', 'norms.compiled.json', 'questions.min.compiled.json'];
            mkdir($pathRoot, 0700);
            try {
                config(['storage_rollout.resolver_materialization_enabled' => false]);
                $id = (string) Str::uuid();
                DB::table('content_pack_releases')->insert(['id' => $id, 'action' => 'publish', 'region' => 'CN', 'locale' => 'en', 'dir_alias' => 'local-test', 'status' => 'active', 'to_pack_id' => $scale, 'storage_path' => $pathRoot]);
                DB::table('content_pack_activations')->updateOrInsert(['pack_id' => $scale, 'pack_version' => $binding['dir_version']], ['activated_at' => now(), 'release_id' => $id]);
                $this->getJson($url, $proof)->assertStatus(409);
                copy($dir.'questions.compiled.json', $pathRoot.'/questions.compiled.json');
                $this->getJson($url, $proof)->assertStatus(409);
                copy($dir.'manifest.json', $pathRoot.'/manifest.json');
                foreach ($dependencies as $name) {
                    $this->getJson($url, $proof)->assertStatus(409);
                    copy($dir.$name, $pathRoot.'/'.$name);
                }
                foreach ($dependencies as $name) {
                    file_put_contents($pathRoot.'/'.$name, "\n", FILE_APPEND);
                    $this->getJson($url, $proof)->assertStatus(409);
                    copy($dir.$name, $pathRoot.'/'.$name);
                }
                $this->getJson($url, $proof)->assertOk();
            } finally {
                foreach (['manifest.json', 'questions.compiled.json', ...$dependencies] as $file) {
                    if (is_file($pathRoot.'/'.$file)) {
                        unlink($pathRoot.'/'.$file);
                    }
                }
                rmdir($pathRoot);
                DB::table('content_pack_activations')->where('release_id', $id)->delete();
            }
        }
        config(["$path.versions.R1.copy" => 'changed']);
        $this->expectException(ApiProblemException::class);
        $resolver->pinned($attempt);
    }
}
