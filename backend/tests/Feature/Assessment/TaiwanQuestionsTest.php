<?php

declare(strict_types=1);

namespace Tests\Feature\Assessment;

use App\Exceptions\Api\ApiProblemException;
use App\Services\Content\TaiwanQuestionBank;
use Database\Seeders\JungAssessmentIndexabilitySeeder;
use Database\Seeders\ScaleRegistrySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class TaiwanQuestionsTest extends TestCase
{
    use RefreshDatabase;

    public static function forms(): iterable
    {
        yield ['MBTI', 'mbti_93', 93];
        yield ['MBTI', 'mbti_144', 144];
        yield ['EQ_60', 'eq_60', 60];
        yield ['RIASEC', 'riasec_60', 60];
        yield ['BIG5_OCEAN', 'big5_90', 90];
        yield ['ENNEAGRAM', 'enneagram_likert_105', 105];
        yield ['JUNG_ARCHETYPES', 'jung_archetypes_48', 48];
    }

    #[DataProvider('forms')]
    public function test_display_keeps_source_identity_and_does_not_pollute_cache(string $scale, string $form, int $count): void
    {
        $this->seed($scale === 'JUNG_ARCHETYPES' ? JungAssessmentIndexabilitySeeder::class : ScaleRegistrySeeder::class);
        $url = "/api/v0.3/scales/{$scale}/questions?locale=zh-CN&form_code={$form}";
        $source = $this->getJson($url)->assertOk()->json();
        $tw = $this->getJson($url.'&display_locale=zh-TW')->assertOk()->assertJsonPath('display_locale', 'zh-TW')->json();
        self::assertSame($source, $this->getJson($url)->assertOk()->json());
        self::assertCount($count, $tw['questions']['items']);
        $bank = json_decode(file_get_contents(resource_path("i18n/questions/zh-TW/{$form}.json")), true);
        foreach ($tw['questions']['items'] as $item) {
            self::assertSame($bank['items'][$item['question_id']], $item['text_zh'] ?? $item['text']);
        }
        unset($tw['display_locale']);
        self::assertSame($this->withoutCopy($source), $this->withoutCopy($tw));

        $source['questions']['items'][0]['text_zh'] = 'changed source';
        $this->expectException(ApiProblemException::class);
        TaiwanQuestionBank::display($source, 'zh-TW');
    }

    private function withoutCopy(array $data): array
    {
        array_walk_recursive($data, static function (&$value, $key) {
            if (in_array($key, ['text', 'text_zh', 'label', 'title', 'subtitle', 'disclaimer_text'], true)) {
                $value = null;
            }
        });

        return $data;
    }
}
