<?php

namespace App\Services\Assessment;

use App\Models\Attempt;
use App\Models\Result;
use App\Services\Assessment\Jung\CognitiveProfile;
use App\Services\Assessment\Jung\CognitiveReport;

class GenericReportBuilder
{
    public function build(Attempt $attempt, Result $result): array
    {
        $resultJson = $result->result_json;
        if (! is_array($resultJson)) {
            $resultJson = [];
        }

        $rawScore = $resultJson['raw_score'] ?? null;
        $finalScore = $resultJson['final_score'] ?? null;
        $breakdown = $resultJson['breakdown_json'] ?? [];
        if (! is_array($breakdown)) {
            $breakdown = [];
        }

        $severity = null;
        if (is_array($breakdown['severity'] ?? null)) {
            $severity = $breakdown['severity'];
        }

        $typeCode = $resultJson['type_code'] ?? $result->type_code ?? null;
        $typeCode = is_string($typeCode) && $typeCode !== '' ? $typeCode : null;

        $jung = data_get($resultJson, 'axis_scores_json.jung');
        if (is_array($jung)) {
            if ($attempt->scale_code === 'JUNG_COGNITIVE_FUNCTIONS') {
                $jung['profile'] = CognitiveProfile::summary($jung);
                foreach (['en', 'zh-CN', 'zh-TW'] as $locale) {
                    $jung['chapters'][$locale] = CognitiveProfile::chapters($jung, $locale);
                    $jung['document'][$locale] = CognitiveReport::make($jung, $locale);
                }
            }

            return [
                'schema_version' => 'report.v0.3',
                'scale_code' => (string) $attempt->scale_code,
                'jung' => $jung + ['reading' => json_decode(file_get_contents(base_path('content_assets/web_report/jung.json')), true, 512, JSON_THROW_ON_ERROR)],
                'version_snapshot' => $breakdown['version_snapshot'] ?? null,
            ];
        }

        return [
            'schema_version' => 'report.v0.3',
            'scale_code' => (string) ($attempt->scale_code ?? ''),
            'summary' => [
                'title' => (string) ($attempt->scale_code ?? 'Assessment Report'),
                'final_score' => $finalScore,
                'severity' => $severity,
                'type_code' => $typeCode,
            ],
            'scores' => $resultJson['axis_scores_json'] ?? null,
            'generated_at' => now()->toISOString(),
        ];
    }
}
