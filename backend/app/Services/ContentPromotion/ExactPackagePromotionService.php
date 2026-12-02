<?php

declare(strict_types=1);

namespace App\Services\ContentPromotion;

use App\Services\ContentPromotion\Adapters\ArticleCmsPromotionAdapter;
use App\Services\ContentPromotion\Adapters\EqExistingPublicPagePromotionAdapter;
use App\Services\ContentPromotion\Adapters\EqNewSourceArticlePromotionAdapter;
use App\Services\ContentPromotion\Adapters\IqEqTopicPromotionAdapter;
use App\Services\ContentPromotion\Adapters\IqPublicArticlePromotionAdapter;
use App\Services\ContentPromotion\Adapters\IqPublicScalePromotionAdapter;
use App\Services\ContentPromotion\Adapters\PublicContent53PromotionAdapter;
use App\Services\ContentPromotion\Adapters\Top100FrozenCmsBatchPromotionAdapter;
use App\Services\ContentPromotion\Contracts\ExactPackagePromotionAdapter;
use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ExactPackagePromotionService
{
    public function __construct(
        private readonly PromotionAdapterRegistry $registry,
        private readonly PromotionReceiptStore $receipts,
    ) {}

    /** @return array{receipt:array<string,mixed>,receipt_sha256:string,path:string} */
    public function execute(PromotionContext $context, string $phase, string $receiptPath): array
    {
        $adapter = $this->registry->resolve($context->lane, $context->subscope);
        $eqEnglish = $adapter instanceof ArticleCmsPromotionAdapter && $adapter->isEqEnglishContext($context);
        $previous = null;
        if ($phase === 'draft-import' && ($context->lane === 'TOP100' || $eqEnglish || $adapter instanceof EqNewSourceArticlePromotionAdapter || $adapter instanceof EqExistingPublicPagePromotionAdapter || $adapter instanceof IqPublicScalePromotionAdapter || $adapter instanceof IqPublicArticlePromotionAdapter || $adapter instanceof IqEqTopicPromotionAdapter || $adapter instanceof PublicContent53PromotionAdapter)) {
            $previous = $this->receipts->readPrevious('content_promotion_preflight_receipt', $context);
        } elseif ($phase === 'publish') {
            $previous = $this->receipts->readPrevious('cms_draft_import_receipt', $context);
        } elseif ($phase === 'live-qa') {
            $previous = $this->receipts->readPrevious('cms_publication_receipt', $context);
        }

        $result = match ($phase) {
            'preflight' => $adapter->preflight($context),
            'draft-import' => $context->lane === 'TOP100'
                ? $this->executeTop100BoundPhase($adapter, $context, $previous, $phase)
                : $adapter->draftImport($context),
            'publish' => $context->lane === 'TOP100'
                ? $this->executeTop100BoundPhase($adapter, $context, $previous, $phase)
                : $adapter->publish($context),
            'live-qa' => $this->liveQaWithRollback($adapter, $context, $previous),
            default => throw new DomainException('phase_invalid'),
        };

        $receiptKind = match ($phase) {
            'preflight' => 'content_promotion_preflight_receipt',
            'draft-import' => 'cms_draft_import_receipt',
            'publish' => 'cms_publication_receipt',
            'live-qa' => 'cms_live_qa_receipt',
        };
        try {
            $normalized = $this->normalizeResult($context, $adapter, $phase, $receiptKind, $result, $previous);

            return $this->receipts->write($receiptPath, $normalized);
        } catch (Throwable $throwable) {
            if (($adapter instanceof EqExistingPublicPagePromotionAdapter || $adapter instanceof PublicContent53PromotionAdapter) && in_array($phase, ['publish', 'live-qa'], true)) {
                if ($phase === 'publish' && ($result['written_count'] ?? 0) === 0) {
                    throw new DomainException('eq_existing_receipt_failed_without_new_write', previous: $throwable);
                }
                $reference = (string) ($result['rollback_reference'] ?? data_get($previous, 'receipt.rollback_reference', ''));
                if ($reference === '') {
                    throw new DomainException('eq_existing_receipt_failed_without_rollback_reference', previous: $throwable);
                }
                $adapter->rollback($context, $reference);
                throw new DomainException($adapter instanceof PublicContent53PromotionAdapter ? 'public_content_53_receipt_failed_rollback_succeeded' : 'eq_existing_receipt_failed_rollback_succeeded', previous: $throwable);
            }
            if ($eqEnglish && in_array($phase, ['publish', 'live-qa'], true)) {
                $reference = (string) ($result['rollback_reference'] ?? data_get($previous, 'receipt.rollback_reference', ''));
                if ($reference === '') {
                    throw new DomainException('eq_english_receipt_failed_without_rollback_reference', previous: $throwable);
                }
                $adapter->rollback($context, $reference);
                throw new DomainException('eq_english_receipt_failed_rollback_succeeded', previous: $throwable);
            }
            if ($adapter instanceof IqPublicArticlePromotionAdapter && in_array($phase, ['publish', 'live-qa'], true)) {
                if ($phase === 'publish' && ($result['written_count'] ?? 0) === 0) {
                    throw new DomainException('iq_article_receipt_failed_without_new_write', previous: $throwable);
                }
                $reference = (string) ($result['rollback_reference'] ?? data_get($previous, 'receipt.rollback_reference', ''));
                if ($reference === '') {
                    throw new DomainException('iq_article_receipt_failed_without_rollback_reference', previous: $throwable);
                }
                $adapter->rollback($context, $reference);
                throw new DomainException('iq_article_receipt_failed_rollback_succeeded', previous: $throwable);
            }
            if ($adapter instanceof IqEqTopicPromotionAdapter && in_array($phase, ['publish', 'live-qa'], true)) {
                if ($phase === 'publish' && ($result['written_count'] ?? 0) === 0) {
                    throw new DomainException('iq_eq_topic_receipt_failed_without_new_write', previous: $throwable);
                }
                $reference = (string) ($result['rollback_reference'] ?? data_get($previous, 'receipt.rollback_reference', ''));
                if ($reference === '') {
                    throw new DomainException('iq_eq_topic_receipt_failed_without_rollback_reference', previous: $throwable);
                }
                $adapter->rollback($context, $reference);
                throw new DomainException('iq_eq_topic_receipt_failed_rollback_succeeded', previous: $throwable);
            }
            if ($adapter instanceof IqPublicScalePromotionAdapter && in_array($phase, ['publish', 'live-qa'], true)) {
                if ($phase === 'publish' && ($result['written_count'] ?? 0) === 0) {
                    throw new DomainException('iq_public_scale_receipt_failed_without_new_write', previous: $throwable);
                }
                $reference = (string) ($result['rollback_reference'] ?? data_get($previous, 'receipt.rollback_reference', ''));
                if ($reference === '') {
                    throw new DomainException('iq_public_scale_receipt_failed_without_rollback_reference', previous: $throwable);
                }
                $adapter->rollback($context, $reference);
                throw new DomainException('iq_public_scale_receipt_failed_rollback_succeeded', previous: $throwable);
            }
            if ($adapter instanceof EqNewSourceArticlePromotionAdapter && in_array($phase, ['publish', 'live-qa'], true)) {
                $reference = (string) ($result['rollback_reference'] ?? data_get($previous, 'receipt.rollback_reference', ''));
                if ($reference === '') {
                    throw new DomainException('eq_source_receipt_failed_without_rollback_reference', previous: $throwable);
                }
                $adapter->rollback($context, $reference);
                throw new DomainException('eq_source_receipt_failed_rollback_succeeded', previous: $throwable);
            }
            if ($context->lane !== 'TOP100'
                || ! in_array($phase, ['draft-import', 'publish', 'live-qa'], true)
                || ! $adapter instanceof Top100FrozenCmsBatchPromotionAdapter) {
                throw $throwable;
            }
            $rollbackReference = (string) ($result['rollback_reference'] ?? data_get($previous, 'receipt.rollback_reference', ''));
            if ($rollbackReference === '') {
                throw new DomainException('top100_receipt_failed_without_rollback_reference', previous: $throwable);
            }
            $adapter->rollback($context, $rollbackReference);

            throw new DomainException('top100_'.$phase.'_receipt_failed_rollback_succeeded', previous: $throwable);
        }
    }

    /** @param array{receipt:array<string,mixed>,sha256:string,path:string} $previous @return array<string,mixed> */
    private function executeTop100BoundPhase(
        ExactPackagePromotionAdapter $adapter,
        PromotionContext $context,
        array $previous,
        string $phase,
    ): array {
        if (! $adapter instanceof Top100FrozenCmsBatchPromotionAdapter) {
            throw new DomainException('top100_adapter_invalid');
        }
        try {
            return DB::transaction(function () use ($adapter, $context, $previous, $phase): array {
                $locked = $adapter->lockedPreflight($context);
                if ($phase === 'draft-import') {
                    $this->assertTop100PreflightBinding($locked, $previous);

                    return $adapter->draftImport($context);
                }
                $this->assertTop100PublishPrestateBinding($locked, $previous);

                return $adapter->publish($context);
            }, 3);
        } catch (Throwable $throwable) {
            if ($phase !== 'publish') {
                throw $throwable;
            }
            $rollbackReference = (string) data_get($previous, 'receipt.rollback_reference', '');
            if ($rollbackReference === '') {
                throw new DomainException('top100_publish_failed_without_rollback_reference', previous: $throwable);
            }
            $adapter->rollback($context, $rollbackReference);

            throw new DomainException(
                $this->top100PublishRollbackErrorCode($throwable),
                previous: $throwable,
            );
        }
    }

    private function top100PublishRollbackErrorCode(Throwable $throwable): string
    {
        for ($current = $throwable; $current !== null; $current = $current->getPrevious()) {
            $message = $current->getMessage();
            if ($message === 'top100_publish_prestate_drift') {
                return 'top100_publish_prestate_drift_rollback_succeeded';
            }
            if (preg_match('/\Atop100_frozen_[a-z0-9_]{1,58}\z/', $message) === 1) {
                return $message.'_rollback_succeeded';
            }
            if (preg_match('/\Apersonality_promotion_[a-z0-9_]{1,44}\z/', $message) === 1) {
                return 'top100_'.$message.'_rollback_succeeded';
            }
        }

        return 'top100_publish_failed_rollback_succeeded';
    }

    /** @param array{receipt:array<string,mixed>,sha256:string,path:string} $previous */
    private function assertTop100PublishPrestateBinding(
        array $locked,
        array $previous,
    ): void {
        $approved = (string) data_get($previous, 'receipt.approved_prestate_sha256', '');
        $current = (string) ($locked['approved_prestate_sha256'] ?? '');
        if (preg_match('/\A[a-f0-9]{64}\z/', $approved) !== 1
            || preg_match('/\A[a-f0-9]{64}\z/', $current) !== 1
            || ! hash_equals($approved, $current)) {
            throw new DomainException('top100_publish_prestate_drift');
        }
    }

    /** @param array{receipt:array<string,mixed>,sha256:string,path:string} $previous */
    private function assertTop100PreflightBinding(
        array $locked,
        array $previous,
    ): void {
        $approved = (string) data_get($previous, 'receipt.target_state_sha256', '');
        $current = (string) ($locked['target_state_sha256'] ?? '');
        if (preg_match('/\A[a-f0-9]{64}\z/', $approved) !== 1
            || preg_match('/\A[a-f0-9]{64}\z/', $current) !== 1
            || ! hash_equals($approved, $current)) {
            throw new DomainException('top100_preflight_target_state_drift');
        }
    }

    /** @param null|array{receipt:array<string,mixed>,sha256:string,path:string} $previous
     * @return array<string,mixed>
     */
    private function liveQaWithRollback(
        ExactPackagePromotionAdapter $adapter,
        PromotionContext $context,
        ?array $previous,
    ): array {
        try {
            return $adapter->liveQa($context);
        } catch (Throwable $throwable) {
            $rollbackReference = (string) data_get($previous, 'receipt.rollback_reference', '');
            if ($rollbackReference === '') {
                throw new DomainException('live_qa_failed_without_rollback_reference', previous: $throwable);
            }
            $adapter->rollback($context, $rollbackReference);

            throw new DomainException('live_qa_failed_rollback_succeeded', previous: $throwable);
        }
    }

    /** @param array<string,mixed> $result
     * @param  null|array{receipt:array<string,mixed>,sha256:string,path:string}  $previous
     * @return array<string,mixed>
     */
    private function normalizeResult(
        PromotionContext $context,
        ExactPackagePromotionAdapter $adapter,
        string $phase,
        string $receiptKind,
        array $result,
        ?array $previous,
    ): array {
        $expected = $context->expectedRowCount;
        $written = (int) ($result['written_count'] ?? 0);
        $created = (int) ($result['created_count'] ?? 0);
        $updated = (int) ($result['updated_count'] ?? 0);
        $unchanged = (int) ($result['unchanged_count'] ?? 0);
        $readback = (int) ($result['readback_count'] ?? 0);
        $published = (int) ($result['published_count'] ?? 0);
        if (($result['ok'] ?? false) !== true || $readback !== $expected) {
            throw new DomainException('adapter_result_failed_or_count_mismatch');
        }
        if ($created < 0 || $updated < 0 || $unchanged < 0
            || $created + $updated !== $written
            || $created + $updated + $unchanged !== $expected) {
            throw new DomainException('adapter_operation_counts_invalid');
        }
        if ($phase === 'draft-import' && $published !== 0) {
            throw new DomainException('draft_import_public_count_nonzero');
        }
        if (in_array($phase, ['publish', 'live-qa'], true) && $published !== $expected) {
            throw new DomainException('published_count_mismatch');
        }
        $iqArticleLaunch = $adapter instanceof IqPublicArticlePromotionAdapter && $context->lane === 'W3'
            && $context->subscope === IqPublicArticlePromotionAdapter::SUBSCOPE
            && (($context->packageSha256 === IqPublicArticlePackage::MENSA_SHA256 && $expected === 2)
                || (in_array($context->packageSha256, [IqPublicArticlePackage::MATRIX_SHA256, IqPublicArticlePackage::COMPARISON_SHA256], true) && $expected === 4))
            && $phase === 'publish';
        $riasecSamples = $adapter instanceof \App\Services\ContentPromotion\Adapters\PublicContent53PromotionAdapter
            && $phase === 'publish' && RiasecCodeSampleArticles::matchesContext($context);
        $reviewedBlog = $adapter instanceof PublicContent53PromotionAdapter
            && $phase === 'publish' && ReviewedBlogPublication::matchesContext($context);
        if ($reviewedBlog && ! in_array($written, [0, $expected], true)) {
            throw new DomainException('reviewed_blog_partial_publication');
        }
        $traditionalIndex = $adapter instanceof \App\Services\ContentPromotion\Adapters\PublicContent53PromotionAdapter
            && $phase === 'publish' ? TraditionalArticleIndexPackage::mutationCounts($context) : null;
        if ($traditionalIndex !== null && ! in_array($written, [0, $expected], true)) {
            throw new DomainException('traditional_article_index_partial_publication');
        }
        $traditionalCmsIndex = $adapter instanceof PublicContent53PromotionAdapter && $phase === 'publish'
            ? TraditionalCmsIndexRelease::mutationCounts($context) : null;
        if ($traditionalCmsIndex !== null && ! in_array($written, [0, $expected], true)) {
            throw new DomainException('traditional_cms_index_partial_publication');
        }
        $traditionalIndex ??= $traditionalCmsIndex;
        $boundaryCounts = [];
        foreach (['indexability_mutation_count', 'sitemap_mutation_count', 'llms_mutation_count', 'search_mutation_count', 'deploy_mutation_count'] as $boundary) {
            $allowed = $iqArticleLaunch && $written > 0 && in_array($boundary, ['indexability_mutation_count', 'sitemap_mutation_count', 'llms_mutation_count'], true) ? 2 : 0;
            if ($riasecSamples && $written > 0 && in_array($boundary, ['indexability_mutation_count', 'sitemap_mutation_count', 'llms_mutation_count'], true)) {
                if ($written !== 6) {
                    throw new DomainException('riasec_code_sample_partial_publication');
                }
                $allowed = 6;
            }
            if ($reviewedBlog && $written > 0 && in_array($boundary, ['indexability_mutation_count', 'sitemap_mutation_count', 'llms_mutation_count'], true)) {
                $allowed = $expected;
            }
            if ($traditionalIndex !== null && $written > 0) {
                $allowed = $traditionalIndex[$boundary] ?? 0;
            }
            if (! is_int($result[$boundary] ?? null) || $result[$boundary] !== $allowed
                || ($iqArticleLaunch && ! in_array($written, [0, $expected], true))) {
                throw new DomainException('prohibited_mutation_reported');
            }
            $boundaryCounts[$boundary] = $result[$boundary];
        }

        return [
            'schema_version' => 'fermatmind.content_promotion_receipt.v2',
            'receipt_kind' => $receiptKind,
            'result' => 'SUCCEEDED',
            'phase' => $phase,
            'adapter' => $adapter->id(),
            'lane' => $context->lane,
            'subscope' => $context->subscope,
            'source_repository' => 'fermatmind/fap-api',
            'source_commit' => $context->sourceCommit,
            'package_path' => ltrim(substr($context->packageDirectory, strlen(base_path())), DIRECTORY_SEPARATOR),
            'package_sha256' => $context->packageSha256,
            'executor_release_sha256' => $context->executorReleaseSha256,
            'release_policy_sha256' => $context->releasePolicySha256,
            'workflow_run_id' => $context->workflowRunId,
            'workflow_run_attempt' => $context->workflowRunAttempt,
            'idempotency_key' => $context->idempotencyKey,
            'expected_count' => $expected,
            'written_count' => $written,
            'created_count' => $created,
            'updated_count' => $updated,
            'unchanged_count' => $unchanged,
            'readback_count' => $readback,
            'published_count' => $published,
            'previous_receipt_sha256' => $previous['sha256'] ?? null,
            'rollback_reference' => $result['rollback_reference'] ?? null,
            'locale_check' => $result['locale_check'] ?? 'PASS',
            'cjk_leakage_check' => $result['cjk_leakage_check'] ?? 'PASS',
            'identity_check' => $result['identity_check'] ?? 'PASS',
            'privacy_redaction' => true,
            'private_payload_read_count' => 0,
            'server_topology_exposed' => false,
            ...$boundaryCounts,
            ...$this->top100Evidence($context, $result),
            ...$this->scopedPublicEvidence($context, $adapter, $result),
        ];
    }

    private function scopedPublicEvidence(PromotionContext $context, ExactPackagePromotionAdapter $adapter, array $result): array
    {
        $eqEnglish = $adapter instanceof ArticleCmsPromotionAdapter && $adapter->isEqEnglishContext($context);
        if (! $eqEnglish && ! $adapter instanceof EqNewSourceArticlePromotionAdapter && ! $adapter instanceof EqExistingPublicPagePromotionAdapter && ! $adapter instanceof IqPublicScalePromotionAdapter && ! $adapter instanceof IqPublicArticlePromotionAdapter && ! $adapter instanceof IqEqTopicPromotionAdapter && ! $adapter instanceof PublicContent53PromotionAdapter) {
            return [];
        }
        $hash = (string) ($result['target_state_sha256'] ?? '');
        if (preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1) {
            throw new DomainException($eqEnglish ? 'eq_english_receipt_prestate_missing' : ($adapter instanceof IqPublicScalePromotionAdapter ? 'iq_public_scale_receipt_prestate_missing' : ($adapter instanceof IqPublicArticlePromotionAdapter ? 'iq_article_receipt_prestate_missing' : 'eq_source_receipt_prestate_missing')));
        }

        return ['target_state_sha256' => $hash];
    }

    /** @param array<string,mixed> $result @return array<string,int|string> */
    private function top100Evidence(PromotionContext $context, array $result): array
    {
        if ($context->lane !== 'TOP100') {
            return [];
        }
        $fields = [
            'target_count', 'planned_changed_count', 'planned_unchanged_count', 'unknown_count',
            'hold_write_count', 'control_write_count', 'media_mutation_count',
            'canonical_mutation_count', 'hreflang_mutation_count', 'schema_type_mutation_count',
            'deferred_out_of_target_link_source_count',
        ];
        $evidence = ['batch_id' => (string) ($result['batch_id'] ?? '')];
        foreach ($fields as $field) {
            $evidence[$field] = (int) ($result[$field] ?? -1);
        }
        $evidence['target_state_sha256'] = (string) ($result['target_state_sha256'] ?? '');
        $evidence['approved_prestate_sha256'] = (string) ($result['approved_prestate_sha256'] ?? '');
        if ($evidence['batch_id'] !== Top100FrozenPackage::BATCH_ID
            || $evidence['target_count'] !== 30
            || $evidence['planned_changed_count'] + $evidence['planned_unchanged_count'] !== 30
            || $evidence['deferred_out_of_target_link_source_count'] !== 46
            || preg_match('/\A[a-f0-9]{64}\z/', $evidence['target_state_sha256']) !== 1
            || preg_match('/\A[a-f0-9]{64}\z/', $evidence['approved_prestate_sha256']) !== 1) {
            throw new DomainException('top100_evidence_count_invalid');
        }
        foreach (['unknown_count', 'hold_write_count', 'control_write_count', 'media_mutation_count', 'canonical_mutation_count', 'hreflang_mutation_count', 'schema_type_mutation_count'] as $field) {
            if ($evidence[$field] !== 0) {
                throw new DomainException('top100_prohibited_mutation_reported');
            }
        }
        foreach (['public_api_readback_count', 'live_html_readback_count'] as $field) {
            if (array_key_exists($field, $result)) {
                $evidence[$field] = (int) $result[$field];
            }
        }

        return $evidence;
    }
}
