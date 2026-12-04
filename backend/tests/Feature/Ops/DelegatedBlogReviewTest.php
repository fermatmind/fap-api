<?php

declare(strict_types=1);

namespace Tests\Feature\Ops;

use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleSeoMeta;
use App\Models\ArticleTranslationRevision;
use App\Models\AuditLog;
use App\Models\EditorialReview;
use App\Models\ReviewAttestation;
use App\Services\Cms\CmsEditorialReviewAttestationService;
use App\Services\Cms\DelegatedBlogReview;
use App\Services\ReviewGovernance\ReviewAttestationSchema;
use App\Support\ArticleSourceTargetSnapshot;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class DelegatedBlogReviewTest extends TestCase
{
    use RefreshDatabase;

    private int $owner;

    private int $delegate;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->admin('owner');
        $this->delegate = $this->admin('delegate');
        $this->key = sodium_crypto_sign_keypair();
        config([
            'review_governance.mode' => 'solo_owner',
            'review_governance.solo_owner_admin_user_id' => $this->owner,
            'review_governance.delegated_blog.admin_user_id' => $this->delegate,
            'review_governance.delegated_blog.public_key' => base64_encode(sodium_crypto_sign_publickey($this->key)),
        ]);
    }

    public function test_preflight_is_read_only_then_apply_threads_real_actor_and_exact_review_into_native_state(): void
    {
        $article = $this->draft('normal');
        $packet = $this->packet([$this->row($article)]);
        $service = app(DelegatedBlogReview::class);
        $signature = $this->signature($packet);

        $this->assertFalse($service->run($packet, $signature, false)[0]['approved']);
        $this->assertSame(0, ReviewAttestation::query()->count());
        $this->assertSame('human_review', $article->workingRevision->revision_status);

        $this->assertTrue($service->run($packet, $signature, true)[0]['approved']);
        $article->refresh();
        $revision = $article->workingRevision;
        $attestation = ReviewAttestation::query()->sole();
        $audit = AuditLog::withoutGlobalScopes()->where('reason', 'delegated_blog_review')->sole();
        $this->assertSame(ReviewAttestationSchema::DELEGATED_BLOG_MODE, $attestation->review_mode);
        $this->assertSame($this->delegate, $attestation->attested_by_admin_user_id);
        $this->assertSame(hash('sha256', $packet), $attestation->package_sha256);
        $this->assertSame('approved', $revision->revision_status);
        $this->assertSame($this->delegate, $revision->reviewed_by);
        $this->assertSame($this->delegate, $audit->actor_admin_id);
        $this->assertSame($this->owner, $audit->meta_json['granting_admin_id']);
        $this->assertSame((int) $revision->id, $audit->meta_json['revision_id']);
        $this->assertNull($article->published_revision_id);
        $checks = app(CmsEditorialReviewAttestationService::class);
        $this->assertTrue($checks->hasFormalArticleApproval($article, $revision));
        $this->assertTrue($checks->hasApprovedEvidence('article_translation_revision', $revision));

        $revision->updateQuietly(['title' => 'Changed after review']);
        $this->assertTrue($checks->requiresDelegatedArticleApproval($revision));
        $this->assertFalse($checks->hasFormalArticleApproval($article, $revision));
        $this->assertFalse($checks->hasApprovedEvidence('article_translation_revision', $revision));
    }

    public function test_invalid_signature_and_sensitive_content_never_create_approval(): void
    {
        $first = $this->draft('normal');
        $second = $this->draft('ability_sensitive');
        $packet = $this->packet([$this->row($first), $this->row($second)]);
        $this->reject($packet.' ', $this->signature($packet), 'delegated_blog_review_signature_or_grant_invalid');
        $this->reject($packet, $this->signature($packet), 'delegated_blog_review_ineligible');
        $this->assertSame(0, ReviewAttestation::query()->count());
        $this->assertSame('human_review', $first->fresh()->workingRevision->revision_status);
    }

    public function test_revocation_and_snapshot_drift_fail_closed(): void
    {
        $article = $this->draft('normal');
        $packet = $this->packet([$this->row($article)]);
        $article->seoMeta->updateQuietly(['og_title' => 'Unreviewed replacement']);
        $this->reject($packet, $this->signature($packet), 'article_publication_state_changed');

        config(['review_governance.delegated_blog.admin_user_id' => 0]);
        $this->reject($packet, $this->signature($packet), 'delegated_blog_review_signature_or_grant_invalid');
        $this->assertSame(0, ReviewAttestation::query()->count());
    }

    public function test_signed_evidence_can_submit_a_fresh_workflow_but_cannot_replace_a_rejection(): void
    {
        $article = $this->draft('normal');
        $workflow = EditorialReview::withoutGlobalScopes()->where('content_id', $article->id)->sole();
        $workflow->update(['workflow_state' => 'rejected']);
        $packet = $this->packet([$this->row($article)]);
        $this->reject($packet, $this->signature($packet), 'delegated_blog_review_workflow_not_current');
        $workflow->delete();

        app(DelegatedBlogReview::class)->run($packet, $this->signature($packet), true);
        $workflow = EditorialReview::withoutGlobalScopes()->where('content_id', $article->id)->sole();
        $this->assertSame('approved', $workflow->workflow_state);
        $this->assertSame($this->delegate, $workflow->submitted_by_admin_user_id);
        $this->assertSame($this->delegate, $workflow->reviewed_by_admin_user_id);
    }

    private function reject(string $packet, string $signature, string $message): void
    {
        try {
            app(DelegatedBlogReview::class)->run($packet, $signature, true);
            $this->fail('Unexpected approval');
        } catch (DomainException|RuntimeException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    private function admin(string $label): int
    {
        return (int) AdminUser::query()->create([
            'name' => $label,
            'email' => $label.'@example.test',
            'password' => 'editorial-fixture-password',
            'is_active' => 1,
        ])->id;
    }

    private function draft(string $sensitivity): Article
    {
        $article = Article::withoutGlobalScopes()->create([
            'org_id' => 0, 'slug' => 'delegation-'.$sensitivity, 'locale' => 'en', 'source_locale' => 'en',
            'translation_status' => 'source', 'translation_group_id' => 'group-'.$sensitivity,
            'title' => 'Working article', 'excerpt' => 'Article excerpt', 'content_md' => 'Independently reviewed article.',
            'status' => 'draft', 'is_public' => false,
        ]);
        $revision = ArticleTranslationRevision::withoutGlobalScopes()->create([
            'org_id' => 0, 'article_id' => $article->id, 'source_article_id' => $article->id,
            'translation_group_id' => $article->translation_group_id, 'locale' => 'en', 'source_locale' => 'en',
            'revision_number' => 1, 'revision_status' => 'human_review', 'source_version_hash' => $article->source_version_hash,
            'title' => $article->title, 'excerpt' => $article->excerpt, 'content_md' => $article->content_md,
        ]);
        $article->updateQuietly(['working_revision_id' => $revision->id]);
        ArticleSeoMeta::withoutGlobalScopes()->create([
            'org_id' => 0, 'article_id' => $article->id, 'locale' => 'en', 'seo_title' => 'Title',
            'seo_description' => 'Description', 'canonical_url' => 'https://fermatmind.com/en/articles/'.$article->slug,
            'robots' => 'noindex,follow', 'og_title' => 'Title', 'og_description' => 'Description',
            'og_image_url' => 'https://fermatmind.com/cover.webp',
            'schema_json' => ['editorial_package_v1' => ['content_track' => 'editorial_journal', 'sensitivity_level' => $sensitivity]],
        ]);
        EditorialReview::withoutGlobalScopes()->create([
            'org_id' => 0, 'content_type' => 'article', 'content_id' => $article->id,
            'workflow_state' => 'in_review', 'owner_admin_user_id' => $this->owner,
            'reviewer_admin_user_id' => $this->owner, 'submitted_by_admin_user_id' => $this->owner,
            'submitted_at' => now(), 'last_transition_at' => now(),
        ]);

        return $article->fresh();
    }

    private function row(Article $article): array
    {
        return [
            'article_id' => (int) $article->id,
            'revision_id' => (int) $article->working_revision_id,
            'source_revision_id' => 0,
            'locale' => $article->locale, 'slug' => $article->slug,
            'frozen_sha256' => str_repeat('a', 64), 'independent_evidence_sha256' => str_repeat('b', 64),
            'body_sha256' => hash('sha256', $article->workingRevision->content_md),
            'publication_state_sha256' => ArticleSourceTargetSnapshot::publicationHash($article),
            'independent_verdict' => 'GO',
        ];
    }

    private function packet(array $rows): string
    {
        return json_encode([
            'schema' => 'fermatmind.cms_delegated_blog_review.v1', 'environment' => 'testing',
            'granting_admin_id' => $this->owner, 'delegated_admin_id' => $this->delegate, 'pages' => $rows,
        ], JSON_THROW_ON_ERROR);
    }

    private function signature(string $packet): string
    {
        return base64_encode(sodium_crypto_sign_detached($packet, sodium_crypto_sign_secretkey($this->key)));
    }
}
