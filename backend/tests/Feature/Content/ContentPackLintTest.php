<?php

declare(strict_types=1);

namespace Tests\Feature\Content;

use App\Services\Content\ContentCompileService;
use App\Services\Content\ContentLintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ContentPackLintTest extends TestCase
{
    use RefreshDatabase;

    public function test_content_pack_lint_and_compile_commands_pass(): void
    {
        $this->artisan('content:lint --pack=MBTI.cn-mainland.zh-CN.v0.3')->assertExitCode(0);
        $this->artisan('content:compile --pack=MBTI.cn-mainland.zh-CN.v0.3')->assertExitCode(0);

        $compiledDir = dirname(base_path()).'/content_packages/default/CN_MAINLAND/zh-CN/MBTI-CN-v0.3/compiled';
        $this->assertFileExists($compiledDir.'/cards.normalized.json');
        $this->assertFileExists($compiledDir.'/cards.tag_index.json');
        $this->assertFileExists($compiledDir.'/rules.normalized.json');
        $this->assertFileExists($compiledDir.'/sections.spec.json');
        $this->assertFileExists($compiledDir.'/variables.used.json');
        $this->assertFileExists($compiledDir.'/inventory.spec.json');
        $this->assertFileExists($compiledDir.'/governance.spec.json');
        $this->assertFileExists($compiledDir.'/manifest.json');
    }

    #[DataProvider('packRootForms')]
    public function test_pack_scoped_lint_targets_only_the_canonical_governed_mbti_forms(bool $relativeRoot): void
    {
        config(['content_packs.root' => $relativeRoot ? '../content_packages' : dirname(base_path()).'/content_packages']);
        $result = $this->app->make(ContentLintService::class)->lintAll('MBTI.cn-mainland.zh-CN.v0.3');

        $packs = is_array($result['packs'] ?? null) ? $result['packs'] : [];
        $this->assertCount(2, $packs);
        $baseDirs = array_map(static fn (array $pack): string => (string) ($pack['base_dir'] ?? ''), $packs);
        $this->assertEqualsCanonicalizing([
            dirname(base_path()).'/content_packages/default/CN_MAINLAND/zh-CN/MBTI-CN-v0.3',
            dirname(base_path()).'/content_packages/default/CN_MAINLAND/zh-CN/MBTI-CN-v0.3-form-93',
        ], array_map('realpath', $baseDirs));
    }

    #[DataProvider('packRootForms')]
    public function test_pack_scoped_compile_targets_only_the_canonical_governed_mbti_forms(bool $relativeRoot): void
    {
        config(['content_packs.root' => $relativeRoot ? '../content_packages' : dirname(base_path()).'/content_packages']);
        $result = $this->app->make(ContentCompileService::class)->compileAll('MBTI.cn-mainland.zh-CN.v0.3');

        $packs = is_array($result['packs'] ?? null) ? $result['packs'] : [];
        $this->assertCount(2, $packs);
        $compiledDirs = array_map(static fn (array $pack): string => (string) ($pack['compiled_dir'] ?? ''), $packs);
        $this->assertEqualsCanonicalizing([
            dirname(base_path()).'/content_packages/default/CN_MAINLAND/zh-CN/MBTI-CN-v0.3/compiled',
            dirname(base_path()).'/content_packages/default/CN_MAINLAND/zh-CN/MBTI-CN-v0.3-form-93/compiled',
        ], array_map('realpath', $compiledDirs));
    }

    public function test_quick_form_owns_only_questions_and_scoring_and_reuses_the_governed_report(): void
    {
        $root = dirname(base_path()).'/content_packages/default/CN_MAINLAND/zh-CN/MBTI-CN-v0.3';
        $dir = $root.'-form-36';
        $manifest = json_decode(file_get_contents($dir.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $authority = json_decode(file_get_contents($root.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame($authority['pack_id'], $manifest['pack_id']);
        self::assertSame($authority['pack_id'], $manifest['fallback'][0]);
        self::assertSame('v0.3-form-36', $manifest['content_package_version']);
        self::assertSame(['questions' => true, 'rules' => true], $manifest['capabilities']);
        self::assertSame(['questions', 'rules'], array_keys($manifest['assets']));
        $files = array_merge(...array_values($manifest['assets']));
        self::assertEqualsCanonicalizing([
            'questions.json', 'questions_i18n.en.json', 'norms.json', 'quality_checks.json', 'scoring_spec.json', 'version.json',
        ], $files);
        foreach ($files as $file) {
            self::assertFileExists($dir.'/'.$file);
            self::assertJson(file_get_contents($dir.'/'.$file));
        }
        $pack = [
            'base_dir' => $dir,
            'pack_id' => $manifest['pack_id'],
            'version' => $manifest['content_package_version'],
            'manifest' => $manifest,
        ];
        $lint = $this->app->make(ContentLintService::class)->lintPack($pack);
        self::assertTrue($lint['ok'], json_encode($lint['errors'], JSON_THROW_ON_ERROR));
    }

    public static function packRootForms(): array
    {
        return ['relative root' => [true], 'absolute root' => [false]];
    }
}
