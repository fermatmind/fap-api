<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Career\Display;

use App\Domain\Career\Display\CareerContentV3AuthorityPackage;
use App\Domain\Career\Display\CareerContentV3CanonicalReader;
use App\Domain\Career\Display\CareerContentV3FactResolver;
use App\Domain\Career\Display\CareerCurrentAuthorityPackage;
use App\Domain\Career\Display\CareerCurrentAuthorityPackageFailure;
use App\Domain\Career\Display\CareerPageProjector;
use PHPUnit\Framework\TestCase;

final class CareerPageProjectorTest extends TestCase
{
    private function projector(): CareerPageProjector
    {
        $package = new CareerContentV3AuthorityPackage;

        return new CareerPageProjector(new CareerContentV3CanonicalReader($package, dirname(__DIR__, 5)), $package, new CareerContentV3FactResolver);
    }

    public function test_every_locale_file_projects_without_database_display_data(): void
    {
        $root = dirname(__DIR__, 5).'/content_assets/career/current';
        $manifest = json_decode(file_get_contents($root.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $projector = $this->projector();
        foreach ($manifest['files'] as $entry) {
            $source = json_decode(file_get_contents($root.'/'.$entry['path']), true, 512, JSON_THROW_ON_ERROR);
            $page = $projector->project($source);
            self::assertSame($entry['source_content_sha256'], $page['source_content_sha256'], $entry['path']);
            self::assertSame(array_column($source['blocks'], 'id'), array_column($page['content']['blocks'], 'id'));
            self::assertCount(5, $page['hero']['metrics']);
            self::assertArrayNotHasKey('presentation_v2', $page);
            self::assertArrayNotHasKey('page', $page);
            self::assertSame($page, $projector->normalizeLinks($page));
            $prefix = match ($page['locale']) {
                'zh-CN' => '/zh/',
                'zh-TW' => '/zh-TW/',
                default => '/en/',
            };
            foreach ($page['display']['components']['personality_fit_block']['assessments'] ?? [] as $assessment) {
                $explicit = preg_match('/英文|英语|中文|English|Chinese|\((?:EN|ZH)\)/iu', $assessment['cta_label']);
                if (! $explicit) {
                    self::assertStringStartsWith($prefix.'tests/', $assessment['cta_href'], $entry['path']);
                }
            }
            foreach ($page['display']['components']['market_signal_card']['transitions'] ?? [] as $transition) {
                self::assertSame($prefix.'career/jobs/'.$transition['target_slug'], $transition['target_href'], $entry['path']);
            }
            foreach ($page['display']['components']['personality_fit_block']['directions'] ?? [] as $direction) {
                if (isset($direction['target'])) {
                    self::assertSame($prefix.'career/jobs/'.$direction['target']['slug'], $direction['target']['href'], $entry['path']);
                }
            }

        }
    }

    public function test_explicit_language_and_unrelated_bilingual_navigation_are_preserved(): void
    {
        $projector = $this->projector();
        $page = $projector->read('architectural-and-civil-drafters', 'zh-CN');
        $assessment = $page['display']['components']['personality_fit_block']['assessments'][1];
        self::assertSame('查看大五人格', $assessment['cta_label']);
        self::assertSame('/zh/tests/big-five-personality-test-ocean-model', $assessment['cta_href']);

        // An expressly requested English destination must still survive projection.
        $explicit = $page;
        $explicit['display']['components']['personality_fit_block']['assessments'][1]['cta_label'] = '查看大五人格（英文）';
        $explicit['display']['components']['personality_fit_block']['assessments'][1]['cta_href'] = '/en/tests/big-five-personality-test-ocean-model';
        $preserved = $projector->normalizeLinks($explicit)['display']['components']['personality_fit_block']['assessments'][1];
        self::assertSame('查看大五人格（英文）', $preserved['cta_label']);
        self::assertSame('/en/tests/big-five-personality-test-ocean-model', $preserved['cta_href']);

        $actors = $projector->read('actors', 'en');
        $legacy = $actors;
        $legacy['display']['components']['personality_fit_block']['assessments'][0]['cta_href'] = '/zh/tests/holland-career-interest-test-riasec';
        self::assertSame($actors, $projector->normalizeLinks($legacy));
        self::assertSame($actors['display']['components']['source_card'], $projector->normalizeLinks($legacy)['display']['components']['source_card']);
    }

    public function test_actor_pay_keeps_hourly_and_historical_project_units(): void
    {
        $page = $this->projector()->read('actors', 'zh-CN');
        self::assertSame('美国时薪中位数', $page['hero']['metrics'][0]['label']);
        self::assertSame('29.05美元/小时', $page['hero']['metrics'][0]['fact']['display_value']);
        self::assertSame('available', $page['hero']['metrics'][4]['availability']);
        self::assertSame('中国历史单项目特约演员日价', $page['hero']['metrics'][4]['label']);
        self::assertSame('300–600元/天', $page['hero']['metrics'][4]['fact']['display_value']);
        self::assertStringContainsString('不代表群众演员或全国职业收入', $page['hero']['metrics'][4]['fact']['occupation_scope']);
        self::assertStringContainsString('不换算月薪', $page['hero']['metrics'][4]['fact']['derivation']);
        self::assertSame(['r2-pay-1'], $page['hero']['metrics'][4]['fact']['source_refs']);
        self::assertStringNotContainsString('这行就稳', CareerCurrentAuthorityPackage::encodeCanonical($page));
    }

    public function test_reviewed_occupation_labels_preserve_own_and_related_code_roles(): void
    {
        $projector = $this->projector();
        foreach ([
            'actuaries' => ['15-2011.00'],
            'administrative-law-judges-adjudicators-and-hearing-officers' => ['23-1021.00'],
            'advanced-practice-psychiatric-nurses' => ['29-1141.02'],
            'aerospace-engineers' => ['17-2011.00'],
            'agricultural-and-food-scientists' => ['19-1011.00', '19-1012.00', '19-1013.00'],
            'administrative-services-managers' => ['11-3012.00'],
        ] as $slug => $codes) {
            $page = $projector->read($slug, 'zh-CN');
            self::assertSame($slug, $page['subject']['canonical_slug']);
            foreach ($codes as $code) {
                self::assertStringContainsString($code, $page['display']['components']['onet_structured_fields_block']['rows'][0]['label']);
            }
        }
        self::assertStringContainsString('11-3012.00', CareerCurrentAuthorityPackage::encodeCanonical($projector->read('document-management-specialists', 'zh-CN')));
    }

    public function test_actuary_positive_and_caution_conditions_reach_the_correct_fields(): void
    {
        $checklist = $this->projector()->read('actuaries', 'zh-CN')['display']['components']['fit_decision_checklist'];
        self::assertStringContainsString('记录模型、数据日期以及复核后的变动', $checklist['suit']);
        self::assertStringContainsString('解释结果对假设的敏感性', $checklist['boundary']);
        self::assertStringNotContainsString('解释结果对假设的敏感性', $checklist['suit']);
        self::assertStringContainsString('准备金差异桥', $checklist['how']);
    }

    public function test_actuary_outlook_and_adjacent_rows_keep_field_semantics_and_source_binding(): void
    {
        $display = $this->projector()->read('actuaries', 'zh-CN')['display']['components'];
        $market = $display['market_signal_card'];
        foreach ([['就业人数', '约 31,200 人', '2025 年'], ['预测就业增长率', '9.2%', '2025—2035 年'], ['年均职位空缺', '约 1,500 个/年', '2025—2035 年']] as $i => [$metric, $value, $period]) {
            self::assertSame($metric, $market['outlook_evidence'][$i]['metric']);
            self::assertSame($value, $market['outlook_evidence'][$i]['value']);
            self::assertSame($period, $market['outlook_evidence'][$i]['horizon']);
            self::assertSame('美国', $market['outlook_evidence'][$i]['geography']);
            self::assertSame('ep', $market['outlook_evidence'][$i]['source_id']);
        }
        $links = array_column($market['source_links'], 'href', 'id');
        self::assertSame('https://www.bls.gov/emp/tables/occupational-projections-and-characteristics.htm', $links['ep']);
        self::assertStringContainsString('不等于净新增就业', $market['outlook_evidence'][2]['interpretation']);
        self::assertStringContainsString('78%', $market['direct_answer']);
        $names = ['financial-risk-specialists' => '金融风险专员', 'statisticians' => '统计师', 'insurance-underwriters' => '保险承保人', 'bioinformatics-technicians' => '生物信息技术员'];
        $transitionNames = $names + ['financial-quantitative-analysts' => '金融量化分析师', 'financial-and-investment-analysts' => '金融与投资分析师', 'data-scientists' => '数据科学家', 'compensation-benefits-and-job-analysis-specialists' => '薪酬、福利与岗位分析专员'];
        self::assertCount(count($transitionNames), $market['transitions']);
        foreach ($market['transitions'] as $row) {
            self::assertSame($transitionNames[$row['target_slug']], $row['target_title']);
            self::assertSame('/zh/career/jobs/'.$row['target_slug'], $row['target_href']);
            self::assertDoesNotMatchRegularExpression('/31,200|1,500|78%|就业增长/', $row['shared_capabilities'].' '.$row['capability_gaps']);
        }
        self::assertSame(array_values($names), array_column($display['adjacent_career_comparison_table']['rows'], '职业方向'));
        self::assertStringContainsString('逐笔', $display['adjacent_career_comparison_table']['rows'][2]['更适合什么选择']);
        self::assertSame(['Big Five', 'MBTI（中文）', '九型人格（中文）', '智力与推理（中文）'], array_column($display['source_card']['secondary_links'], 'label'));
    }

    public function test_editor_comparison_tasks_and_sources_match_each_named_role(): void
    {
        $page = $this->projector()->read('editors', 'zh-CN');
        $table = $page['display']['components']['adjacent_career_comparison_table'];
        foreach ([
            ['management-analysts', '管理咨询分析师：研究组织', '13-1111.00'],
            ['web-and-digital-interface-designers', '网页与数字界面设计师：设计并测试界面', '15-1255.00'],
            ['web-administrators', '网站管理员：管理网站环境', '15-1299.01'],
            ['document-management-specialists', '文档管理专员：实施和管理企业文档系统', '15-1299.03'],
            ['library-science-teachers-postsecondary', '高校图书馆学教师：讲授图书馆学课程', '25-1082.00'],
            ['writers-and-authors', '作家与作者：原创并准备', '27-3043.00'],
        ] as $index => [$slug, $task, $code]) {
            self::assertStringContainsString($slug, $table['rows'][$index]['职业方向']);
            self::assertStringStartsWith($task, $table['rows'][$index]['核心工作与产出']);
            self::assertSame('https://www.onetonline.org/link/summary/'.$code, $table['evidence_links'][$index]['href']);
        }
        self::assertStringContainsString('编辑：规划、审阅、修订和协调待发布内容', $table['intro']);
        self::assertStringContainsString('技术写作者：把复杂技术信息写成手册', $table['intro']);
    }

    public function test_reviewed_wage_and_openings_explanations_preserve_statistics_and_periods(): void
    {
        $projector = $this->projector();
        $designer = CareerCurrentAuthorityPackage::encodeCanonical($projector->read('commercial-and-industrial-designers', 'zh-CN'));
        self::assertStringContainsString('83,910', $designer);
        self::assertStringContainsString('40.34', $designer);
        self::assertStringContainsString('不能推断均值与中位数相同', $designer);
        self::assertStringNotContainsString('即平均值与中位数在该页面上相同', $designer);
        $aerospace = $projector->read('aerospace-engineers', 'zh-CN')['display']['components']['market_signal_card']['outlook_evidence'];
        self::assertSame('3,800 个/年', $aerospace[2]['value']);
        self::assertStringContainsString('包含增长和退休、转岗等替代需求，不是每年净增。', $aerospace[2]['interpretation']);
        self::assertStringContainsString('预计净增5,700人，由68,700增至74,400。', $aerospace[1]['interpretation']);
        $aircraft = CareerCurrentAuthorityPackage::encodeCanonical($projector->read('aircraft-and-avionics-equipment-mechanics-and-technicians', 'zh-CN'));
        self::assertStringContainsString('2025—2035', $aircraft);
        self::assertStringContainsString('年均约 13,100', $aircraft);
        self::assertStringNotContainsString('十年约 11,300', $aircraft);
        $baker = $projector->read('bakers', 'zh-CN');
        $metrics = array_column($baker['hero']['metrics'], null, 'key');
        self::assertSame('missing', $metrics['us_pay']['availability']);
        self::assertNull($metrics['us_pay']['fact']);
        self::assertSame('36,500', $metrics['us_openings']['fact']['display_value']);
        self::assertSame('2025–2035', $metrics['us_openings']['fact']['period']);
        self::assertStringNotContainsString('第10分位（P10）', CareerCurrentAuthorityPackage::encodeCanonical($baker));
    }

    public function test_reviewed_hero_metrics_use_their_own_statistic_and_keep_china_missing(): void
    {
        $projector = $this->projector();
        foreach ([
            'middle-school-teachers' => ['us_pay' => '64,370', 'us_growth' => '0%', 'us_employment' => '630,100', 'us_openings' => '38,800'],
            'aerospace-engineers' => ['us_pay' => '134,960', 'us_growth' => '8.3%', 'us_employment' => '68,700', 'us_openings' => '3,800'],
        ] as $slug => $expected) {
            $source = json_decode(file_get_contents(dirname(__DIR__, 5).'/content_assets/career/current/careers/'.$slug.'/zh-CN.json'), true, 512, JSON_THROW_ON_ERROR);
            $facts = array_column($source['fact_register']['facts'], null, 'fact_id');
            $page = $projector->read($slug, 'zh-CN');
            $metrics = array_column($page['hero']['metrics'], null, 'key');
            foreach ($expected as $key => $value) {
                self::assertSame('available', $metrics[$key]['availability']);
                self::assertStringContainsString($value, $metrics[$key]['fact']['display_value']);
            }
            self::assertSame('missing', $metrics['china_pay']['availability']);
            self::assertNull($metrics['china_pay']['fact']);
            self::assertSame($source['hero']['ai']['availability'], $page['hero']['ai']['availability']);
            self::assertSame([
                ...$source['hero']['ai'],
                'fact' => $source['hero']['ai']['availability'] === 'available'
                    ? $facts[$source['hero']['ai']['fact_ref']]
                    : null,
            ], $page['hero']['ai']);
        }
        $aerospace = array_column($projector->read('aerospace-engineers', 'zh-CN')['hero']['metrics'], null, 'key');
        self::assertSame('2025', $aerospace['us_employment']['fact']['period']);
        self::assertSame('2025–2035', $aerospace['us_openings']['fact']['period']);
        self::assertSame('年均职位空缺', $aerospace['us_openings']['fact']['measure']);
    }

    public function test_reviewed_shared_fit_bindings_keep_positive_caution_and_definition_distinct(): void
    {
        $slugs = [
            'astronomers',
            'biomass-power-plant-managers',
            'bill-and-account-collectors',
            'barbers-hairstylists-and-cosmetologists',
            'automotive-engineers',
            'barbers',
            'athletic-trainers',
            'biofuels-production-managers',
            'automotive-service-technicians-and-mechanics',
            'audiovisual-equipment-installers-and-repairers',
            'automotive-body-and-glass-repairers',
            'biofuels-biodiesel-technology-and-product-development-managers',
            'automotive-and-watercraft-service-attendants',
            'automotive-engineering-technicians',
            'biochemists-and-biophysicists',
            'biofuels-processing-technicians',
            'atmospheric-scientists-including-meteorologists',
            'atmospheric-and-space-scientists',
            'audiologists',
            'athletes-and-sports-competitors',
            'biological-science-teachers-postsecondary',
            'audio-and-video-technicians',
            'avionics-technicians',
            'baristas',
            'bakers',
            'biomedical-engineers',
            'bailiffs',
            'bioinformatics-scientists',
            'biologists',
            'bartenders',
            'bicycle-repairers',
            'billing-and-posting-clerks',
            'baggage-porters-and-bellhops',
            'biological-technicians',
            'assemblers-and-fabricators',
            'aviation-inspectors',
            'automotive-glass-installers-and-repairers',
            'biomass-plant-technicians',
            'bioinformatics-technicians',
        ];
        foreach ($slugs as $slug) {
            $source = json_decode((string) file_get_contents(dirname(__DIR__, 5).'/content_assets/career/current/careers/'.$slug.'/zh-CN.json'), true, 512, JSON_THROW_ON_ERROR);
            $page = $this->projector()->project($source);
            $fit = $page['display']['components']['fit_decision_checklist'];
            self::assertNotSame($fit['suit'], $fit['boundary'], $slug);
            self::assertNotSame($fit['how'], $fit['boundary'], $slug);
            self::assertNotSame($fit['suit'], $fit['how'], $slug);
            self::assertNotSame('', trim($fit['suit']), $slug);
            self::assertNotSame('', trim($fit['how']), $slug);
            self::assertNotSame('', trim($fit['boundary']), $slug);
            self::assertNotSame('', trim($page['display']['interface']['interface.quick_decision.experiment_heading']), $slug);
            $boundaryUsesRetainedItem = in_array($slug, [
                'barbers-hairstylists-and-cosmetologists',
                'audiologists',
                'athletes-and-sports-competitors',
            ], true);
            $hasWave2AuthoringReferences = in_array($slug, [
                'audio-and-video-technicians',
                'bioinformatics-scientists',
                'billing-and-posting-clerks',
            ], true);
            foreach (['suit' => '2', 'boundary' => '3', 'how' => '1'] as $key => $suffix) {
                $slot = $source['authoring_structure']['slots']['fit_decision_checklist.'.$key];
                $binding = $source['display']['components']['fit_decision_checklist'][$key];
                $prefix = $slug.'.quick-decision.fit-decision-checklist.';
                if (is_string($binding)) {
                    self::assertSame($binding, $fit[$key], $slug);
                    if ($hasWave2AuthoringReferences || ($key === 'suit' && $boundaryUsesRetainedItem)) {
                        self::assertSame('mapped', $slot['status'], $slug);
                        self::assertSame($prefix.$suffix, $slot['ref']['id'], $slug);
                    } else {
                        self::assertSame(['ref' => null, 'status' => 'unfilled'], $slot, $slug);
                    }

                    continue;
                }
                if ($key === 'boundary' && $boundaryUsesRetainedItem) {
                    self::assertSame($prefix.'2', $binding['$item'], $slug);
                    self::assertSame(['ref' => null, 'status' => 'unfilled'], $slot, $slug);

                    continue;
                }
                self::assertSame($prefix.$suffix, $binding['$item'], $slug);
                self::assertSame('mapped', $slot['status'], $slug);
                self::assertSame($prefix.$suffix, $slot['ref']['id'], $slug);
            }
        }
    }

    public function test_missing_file_and_wrong_locale_fail_closed(): void
    {
        $this->expectException(CareerCurrentAuthorityPackageFailure::class);
        $this->projector()->read('actors', 'fr');
    }

    public function test_metric_cannot_reference_an_unknown_fact(): void
    {
        $source = json_decode(file_get_contents(dirname(__DIR__, 5).'/content_assets/career/current/careers/actors/zh-CN.json'), true, 512, JSON_THROW_ON_ERROR);
        $source['hero']['metrics'][0]['fact_ref'] = 'absent';
        $this->expectException(CareerCurrentAuthorityPackageFailure::class);
        $this->projector()->project($source);
    }

    public function test_internal_import_markers_remain_in_the_file_but_never_become_public_body(): void
    {
        $source = json_decode(file_get_contents(dirname(__DIR__, 5).'/content_assets/career/current/careers/accountants-and-auditors/zh-CN.json'), true, 512, JSON_THROW_ON_ERROR);
        $page = $this->projector()->project($source);
        $publicIds = array_column(array_merge(...array_column($page['content']['blocks'], 'items')), 'id');
        $internalCount = 0;
        foreach ($source['blocks'] as $block) {
            foreach ($block['items'] as $item) {
                if (($item['visibility'] ?? 'public') === 'internal') {
                    $internalCount++;
                    self::assertNotContains($item['id'], $publicIds);
                } else {
                    self::assertContains($item['id'], $publicIds);
                }
            }
        }
        self::assertGreaterThan(0, $internalCount);
        self::assertStringNotContainsString('"paragraphs":["published"]', CareerCurrentAuthorityPackage::encodeCanonical($page));
    }
}
