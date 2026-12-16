<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleSeoMeta;
use App\Services\Audit\AuditLogger;
use App\Services\Cms\ArticlePublicationRequest;
use App\Services\Cms\ArticleReviewedCounterpartService;
use App\Services\Cms\ComparisonArticlePeers as Peers;
use App\Support\ArticleSourceTargetSnapshot;
use App\Support\SchemaBaseline;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class BindComparisonArticlePeers extends Command
{
    protected $signature = 'articles:bind-comparison-peers {--dry-run} {--execute} {--rollback} {--expires=} {--signature=}';

    protected $description = 'Bind two reviewed sets of public reading peers without changing translation history.';

    public function handle(AuditLogger $audit): int
    {
        $execute = $this->option('execute');
        if ($execute === $this->option('dry-run')) {
            return self::INVALID;
        }
        $plan = DB::transaction(function () use ($execute, $audit) {
            $rows = Article::withoutGlobalScopes()->where('org_id', 0)->publiclyReadable()->whereIn('id', Peers::IDS)->orderBy('id')->lockForUpdate()->get();
            if ($rows->modelKeys() !== Peers::IDS) {
                throw new DomainException('Comparison articles unavailable');
            }
            $rollback = $this->option('rollback');
            $pages = Peers::pages();
            $states = $changes = [];
            $service = app(ArticleReviewedCounterpartService::class);
            foreach ($rows as $a) {
                $states[$a->id] = ArticleSourceTargetSnapshot::publicationHash($a, true);
                $seo = ArticleSeoMeta::withoutGlobalScopes()->where('article_id', $a->id)->lockForUpdate()->sole();
                $a->setRelation('seoMeta', $seo);
                $page = $pages[$a->id];
                $anchor = in_array($a->id, [411, 422], true);
                $revision = $a->publishedRevision;
                if (! Peers::matches($a, $page) || $a->working_revision_id !== $a->published_revision_id
                    || ($anchor ? ($revision->supersedes_revision_id !== $page['revision'] || $revision->authority_package_sha256 !== 'c7d9c984ca417507641a096104b685800004f94fe53ba4922ebc95e130760779') : $a->published_revision_id !== $page['revision'])
                    || $a->is_indexable !== $page['index'] || $seo->is_indexable !== $page['index'] || $a->sitemap_eligible !== $page['sitemap']
                    || $seo->canonical_url !== $service->canonical($a) || $service->binding($a) !== null
                    || data_get($seo->schema_json, 'editorial_package_v1.publication_hold')
                    || ($seo->schema_json['editorial_package_v1'][Peers::FIELD] ?? null) !== ($rollback ? Peers::MANIFEST : null)) {
                    throw new DomainException('Comparison drift '.$a->id);
                }
                $schema = $seo->schema_json ?? [];
                if ($rollback) {
                    unset($schema['editorial_package_v1'][Peers::FIELD]);
                    if ($schema === ['editorial_package_v1' => []] && in_array($a->id, [422, 425], true)) {
                        $schema = null;
                    }
                } else {
                    $schema['editorial_package_v1'][Peers::FIELD] = Peers::MANIFEST;
                }
                $changes[$a->id] = $schema;
            }
            $actor = (int) config('review_governance.delegated_blog.admin_user_id');
            $expires = (int) ($this->option('expires') ?: time() + 600);

            $plan = ['action' => 'article_comparison_peers_v1', 'env' => app()->environment(), 'actor' => $actor, 'expires' => $expires, 'manifest' => Peers::MANIFEST, 'before' => $states, 'rollback' => $rollback];
            if (! $execute) {
                return $plan;
            }
            $user = AdminUser::where('is_active', 1)->findOrFail($actor);
            $key = base64_decode((string) config('review_governance.delegated_blog.public_key'), true);
            $sig = base64_decode(trim((string) file_get_contents((string) $this->option('signature'))), true);
            if ($actor <= 0 || $actor === (int) config('review_governance.solo_owner_admin_user_id') || ! $user->hasPermission(ArticlePublicationRequest::PERMISSION) || $expires < time() || $expires > time() + 900 || ! $key || ! $sig || strlen($sig) !== 64 || strlen($key) !== 32 || ! sodium_crypto_sign_verify_detached($sig, json_encode($plan, JSON_THROW_ON_ERROR), $key)) {
                throw new DomainException('Signed plan missing, expired or changed');
            }
            auth(config('admin.guard', 'admin'))->setUser($user);
            foreach ($rows as $a) {
                $a->seoMeta->schema_json = $changes[$a->id];
                $a->seoMeta->saveOrFail();
            }
            foreach ($rows as $a) {
                $a->refresh();
                if ($a->seoMeta->schema_json != $changes[$a->id]) {
                    throw new DomainException('Peer metadata mismatch');
                }
                if ($rollback) {
                    continue;
                }
                $expected = $pages[$a->id]['public_peer_ids'];
                $members = array_column($service->resolveForSearch($a) ?? [], 'id');
                $links = $service->readerLanguageSlugs($a);
                if ($members !== (in_array(283, $expected, true) ? [283, 297, 410] : []) || count($links) !== 3) {
                    throw new DomainException('Peer readback failed '.$a->id);
                }
                foreach ($expected as $id) {
                    if (($links[$pages[$id]['locale']] ?? null) !== $pages[$id]['slug']) {
                        throw new DomainException('Peer destination mismatch');
                    }
                }
            }
            if (! SchemaBaseline::hasTable('audit_logs')) {
                throw new DomainException('Audit unavailable');
            }
            $audit->log(Request::create('/console/articles/bind-comparison-peers', 'POST'), $plan['action'], 'article_group', 'M122-M123', $plan, 'Reviewed comparison reader and search correspondence');

            return $plan;
        });
        $this->line(json_encode($plan, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
