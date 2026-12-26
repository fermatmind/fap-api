<?php

// file: backend/config/content_packs.php

$defaultPacksRoot = realpath(dirname(base_path()).'/content_packages');
if ($defaultPacksRoot === false || $defaultPacksRoot === '') {
    $defaultPacksRoot = dirname(base_path()).'/content_packages';
}

return [
    // content_packages 根目录（本机/服务器/CI 都建议通过 env 固定）
    // - 本机默认：base_path('../content_packages')
    // - CI 建议：FAP_PACKS_ROOT=../content_packages（相对 backend/ 目录）
    'root' => env('FAP_PACKS_ROOT', $defaultPacksRoot),

    // 内容源驱动：local|s3
    // - local：root 指向 content_packages 根目录
    // - s3：disk + prefix 组合定位内容包根
    'driver' => env('FAP_PACKS_DRIVER', 'local'),
    's3_disk' => env('FAP_S3_DISK', 's3'),
    's3_prefix' => env('FAP_S3_PREFIX', ''),

    // 缓存策略：
    // - driver=local：读取 root
    // - driver=s3：源来自 disk/prefix；实际读取落到 cache_dir（由 PackCache 保证目录存在/更新）
    // - cache_ttl_seconds：到期触发一次 etag 校验与刷新
    'cache_dir' => env('FAP_PACKS_CACHE_DIR', storage_path('app/private/content_packs_cache')),
    'cache_ttl_seconds' => (int) env('FAP_PACKS_CACHE_TTL_SECONDS', 3600),
    'loader_cache_store' => env('CONTENT_LOADER_CACHE_STORE', 'array'),
    'loader_cache_ttl_seconds' => (int) env('CONTENT_LOADER_CACHE_TTL_SECONDS', 300),
    'mbti_response_cache_store' => env('MBTI_RESPONSE_CACHE_STORE', 'hot_redis'),
    'mbti_lookup_cache_ttl_seconds' => (int) env('MBTI_LOOKUP_CACHE_TTL_SECONDS', 600),
    'public_scale_cache_store' => env('PUBLIC_SCALE_CACHE_STORE'),
    'public_scale_lookup_schema_version' => env('PUBLIC_SCALE_LOOKUP_CACHE_SCHEMA_VERSION', 'v2'),
    'public_scale_lookup_cache_ttl_seconds' => (int) env('PUBLIC_SCALE_LOOKUP_CACHE_TTL_SECONDS', env('MBTI_LOOKUP_CACHE_TTL_SECONDS', 600)),
    'public_scale_catalog_schema_version' => env('PUBLIC_SCALE_CATALOG_CACHE_SCHEMA_VERSION', 'v2'),
    'public_scale_catalog_fresh_ttl_seconds' => (int) env('PUBLIC_SCALE_CATALOG_FRESH_TTL_SECONDS', 300),
    'public_scale_catalog_stale_ttl_seconds' => (int) env('PUBLIC_SCALE_CATALOG_STALE_TTL_SECONDS', 3600),
    'public_scale_catalog_ttl_jitter_seconds' => (int) env('PUBLIC_SCALE_CATALOG_TTL_JITTER_SECONDS', 30),
    'public_scale_catalog_lock_ttl_seconds' => (int) env('PUBLIC_SCALE_CATALOG_LOCK_TTL_SECONDS', 30),
    'public_scale_catalog_wait_budget_ms' => (int) env('PUBLIC_SCALE_CATALOG_WAIT_BUDGET_MS', 250),
    'public_scale_catalog_wait_interval_ms' => (int) env('PUBLIC_SCALE_CATALOG_WAIT_INTERVAL_MS', 25),
    'mbti_questions_cache_ttl_seconds' => (int) env('MBTI_QUESTIONS_CACHE_TTL_SECONDS', 600),
    'questions_response_cache_store' => env('QUESTIONS_RESPONSE_CACHE_STORE', env('MBTI_RESPONSE_CACHE_STORE', 'hot_redis')),
    'questions_response_cache_ttl_seconds' => (int) env('QUESTIONS_RESPONSE_CACHE_TTL_SECONDS', env('MBTI_QUESTIONS_CACHE_TTL_SECONDS', 600)),
    'questions_public_cache_max_age_seconds' => (int) env('QUESTIONS_PUBLIC_CACHE_MAX_AGE_SECONDS', 300),
    'questions_public_cache_stale_while_revalidate_seconds' => (int) env('QUESTIONS_PUBLIC_CACHE_STALE_WHILE_REVALIDATE_SECONDS', 600),
    'index_artifact_enabled' => (bool) env('CONTENT_PACKS_INDEX_ARTIFACT_ENABLED', false),
    'index_artifact_path' => env('CONTENT_PACKS_INDEX_ARTIFACT_PATH', storage_path('app/private/content_packs_index/content-packs-index.json')),
    'debug_log' => (bool) env('FAP_PACKS_DEBUG_LOG', false),

    // ✅ CI/服务器建议强约束：默认 pack_id 明确指向你的主包，避免回退到 GLOBAL/en
    // default_pack_id 对应 manifest.json.pack_id（MBTI.cn-mainland.zh-CN.v0.3）
    'default_pack_id' => env('FAP_DEFAULT_PACK_ID', 'MBTI.cn-mainland.zh-CN.v0.3'),
    // demo_pack_id 对应 demo manifest.json.pack_id（default）
    'demo_pack_id' => env('FAP_DEMO_PACK_ID', 'default'),
    // default_dir_version 对应目录名（MBTI-CN-v0.3）
    'default_dir_version' => env('FAP_DEFAULT_DIR_VERSION', 'MBTI-CN-v0.3'),

    // MBTI content source-of-truth:
    // - canonical_dir_versions: current runtime canonical dirs
    // - compat_alias_dir_versions: compat-only aliases that may still be resolved explicitly
    // Canonical truth is defined here, not by scale_identity dir_version v1/v2 naming.
    'canonical_dir_versions' => [
        'MBTI' => env('FAP_DEFAULT_DIR_VERSION', 'MBTI-CN-v0.3'),
    ],
    'compat_alias_dir_versions' => [
        'MBTI' => [
            'MBTI_PERSONALITY_TEST_16_TYPES-CN-v0.3',
        ],
    ],
    'mbti_forms' => [
        'default_form_code' => 'mbti_144',
        'forms' => [
            'mbti_144' => [
                'dir_version' => 'MBTI-CN-v0.3',
                'question_count' => 144,
                'aliases' => [
                    '144',
                    'standard_144',
                    'pro_144',
                ],
                'public' => [
                    'label' => [
                        'zh' => '144题完整版',
                        'en' => '144-question full version',
                    ],
                    'short_label' => [
                        'zh' => '144题',
                        'en' => '144 questions',
                    ],
                    'estimated_minutes' => 15,
                ],
            ],
            'mbti_36' => [
                // Resolve by explicit code only until the localized public entries switch.
                'accepts_new_attempts' => false,
                'dir_version' => 'MBTI-CN-v0.3-form-36',
                'question_count' => 36,
                'aliases' => ['36', 'standard_36'],
                'public' => [
                    'label' => ['zh' => '36题快速版', 'en' => '36-question quick version'],
                    'short_label' => ['zh' => '36题', 'en' => '36 questions'],
                ],
            ],
            'mbti_93' => [
                'dir_version' => 'MBTI-CN-v0.3-form-93',
                'question_count' => 93,
                'aliases' => [
                    '93',
                    'standard_93',
                ],
                'public' => [
                    'label' => [
                        'zh' => '93题标准版',
                        'en' => '93-question standard version',
                    ],
                    'short_label' => [
                        'zh' => '93题',
                        'en' => '93 questions',
                    ],
                    'estimated_minutes' => 10,
                ],
            ],
        ],
    ],
    'big5_forms' => [
        'default_form_code' => 'big5_90',
        'forms' => [
            'big5_120' => [
                'accepts_new_attempts' => false,
                'dir_version' => 'v1',
                'question_count' => 120,
                'aliases' => [
                    '120',
                    'standard_120',
                    'big5-120',
                ],
                'public' => [
                    'label' => [
                        'zh' => '120题完整版',
                        'en' => '120-question full version',
                    ],
                    'short_label' => [
                        'zh' => '120题',
                        'en' => '120 questions',
                    ],
                    'estimated_minutes' => 15,
                ],
            ],
            'big5_90' => [
                'dir_version' => 'v1-form-90',
                'question_count' => 90,
                'aliases' => [
                    '90',
                    'standard_90',
                ],
                'public' => [
                    'label' => [
                        'zh' => '90题标准版',
                        'en' => '90-question standard version',
                    ],
                    'short_label' => [
                        'zh' => '90题',
                        'en' => '90 questions',
                    ],
                    'estimated_minutes' => 11,
                ],
            ],
        ],
    ],
    'enneagram_forms' => [
        'default_form_code' => 'enneagram_likert_105',
        'forms' => [
            'enneagram_likert_105' => [
                'dir_version' => 'v1-likert-105',
                'question_count' => 105,
                'form_kind' => 'likert',
                'aliases' => [
                    '105',
                    'likert_105',
                    'standard_105',
                ],
                'public' => [
                    'label' => [
                        'zh' => '105题李克特版',
                        'en' => '105-question Likert version',
                    ],
                    'short_label' => [
                        'zh' => '105题',
                        'en' => '105 questions',
                    ],
                    'estimated_minutes' => 12,
                ],
            ],
            'enneagram_forced_choice_144' => [
                'dir_version' => 'v1-forced-choice-144',
                'accepts_new_attempts' => false,
                'question_count' => 144,
                'form_kind' => 'forced_choice',
                'aliases' => [
                    '144',
                    'forced_choice_144',
                    'rheti_style_144',
                ],
                'public' => [
                    'label' => [
                        'zh' => '144题迫选版',
                        'en' => '144-question forced-choice version',
                    ],
                    'short_label' => [
                        'zh' => '144题',
                        'en' => '144 questions',
                    ],
                    'estimated_minutes' => 18,
                ],
            ],
        ],
    ],
    'riasec_forms' => [
        'default_form_code' => 'riasec_60',
        'forms' => [
            'riasec_60' => [
                'dir_version' => 'v1-standard-60',
                'question_count' => 60,
                'form_kind' => 'standard',
                'aliases' => [
                    '60',
                    'standard_60',
                    'public_60',
                    'holland_60',
                ],
                'public' => [
                    'label' => [
                        'zh' => '60题标准版',
                        'en' => '60-question standard version',
                    ],
                    'short_label' => [
                        'zh' => '60题',
                        'en' => '60 questions',
                    ],
                    'estimated_minutes' => 8,
                ],
            ],
            'riasec_140' => [
                'accepts_new_attempts' => false,
                'dir_version' => 'v1-enhanced-140',
                'question_count' => 140,
                'form_kind' => 'enhanced',
                'aliases' => [
                    '140',
                    'enhanced_140',
                    'expert_140',
                    'holland_140',
                ],
                'public' => [
                    'label' => [
                        'zh' => '140题增强版',
                        'en' => '140-question enhanced version',
                    ],
                    'short_label' => [
                        'zh' => '140题',
                        'en' => '140 questions',
                    ],
                    'estimated_minutes' => 18,
                ],
            ],
        ],
    ],
    'eq60_forms' => [
        'default_form_code' => 'eq_60',
        'forms' => [
            'eq_60' => [
                'dir_version' => 'v1',
                'question_count' => 60,
                'form_kind' => 'standard',
                'aliases' => [],
                'public' => [
                    'label' => [
                        'zh' => '60题标准版',
                        'en' => '60-question standard version',
                    ],
                    'short_label' => [
                        'zh' => '60题',
                        'en' => '60 questions',
                    ],
                    'estimated_minutes' => 10,
                ],
            ],
        ],
    ],
    'iq_forms' => [
        'default_form_code' => 'IQ_MIXED_52',
        'forms' => [
            'IQ_MIXED_52' => [
                'dir_version' => 'IQ_INTELLIGENCE_QUOTIENT-CN-v0.3.0-DEMO',
                'question_count' => 52,
                'form_kind' => 'mixed_reasoning',
                'aliases' => [],
                'public' => [
                    'label' => [
                        'zh' => '52题综合推理',
                        'en' => '52-question mixed reasoning',
                    ],
                    'short_label' => [
                        'zh' => '52题',
                        'en' => '52 questions',
                    ],
                    'catalog_description' => [
                        'zh' => '完成 52 题综合推理和认知任务，查看本次答对题数与正确率。',
                        'en' => 'Try 52 mixed reasoning questions and related tasks. See how many you get right and your accuracy.',
                    ],
                    'estimated_minutes' => 30,
                ],
            ],
        ],
    ],

    // ✅ 默认 region/locale 也钉死到 CN_MAINLAND/zh-CN（仍保留 fallback 机制）
    'default_region' => env('FAP_DEFAULT_REGION', 'CN_MAINLAND'),
    'default_locale' => env('FAP_DEFAULT_LOCALE', 'zh-CN'),

    // region 降级链（按顺序尝试）
    'region_fallbacks' => [
        'US' => ['CN_MAINLAND', 'GLOBAL'],
        // 例子：港澳台先落 CN_MAINLAND，再落 GLOBAL
        'HK' => ['CN_MAINLAND', 'GLOBAL'],
        'MO' => ['CN_MAINLAND', 'GLOBAL'],
        'TW' => ['CN_MAINLAND', 'GLOBAL'],
        // 未知 region 默认兜底（最后仍会走 default_region）
        '*' => ['GLOBAL'],
    ],

    // locale 降级（baseLocale）
    // zh-HK -> zh；en-US -> en
    'locale_fallback' => true,

    // ✅ CI 严格模式：用于“缺配置就直接 fail”，避免 CI 静默回退
    // 在 CI 里设置：FAP_CI_STRICT=1
    'ci_strict' => (bool) env('FAP_CI_STRICT', false),
];
