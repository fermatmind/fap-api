<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AdminUser;
use App\Models\Article;
use App\Models\ArticleSeoMeta;
use App\Services\Audit\AuditLogger;
use App\Services\Cms\ArticlePublicationRequest;
use App\Support\ArticleSourceTargetSnapshot;
use App\Support\SchemaBaseline;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CorrectIqArticleCta extends Command
{
    protected $signature = 'articles:correct-iq-cta {--dry-run} {--execute} {--rollback} {--expires=} {--signature=}';

    protected $description = 'Plan or sign off the exact primary IQ link label correction on article 837.';

    private const OLD = '看看费马原创 30 题矩阵测试';

    private const NEW = '看看费马 52 题综合推理测试';

    private const SLUG = 'fluid-vs-crystallized-intelligence-everyday-tasks';

    public static function corrected(array $schema, bool $rollback): array
    {
        $p = $schema['editorial_package_v1'] ?? [];
        $slot = $p['cta_slots'][0] ?? [];
        [$old,$new] = $rollback ? [self::NEW, self::OLD] : [self::OLD, self::NEW];
        if (($p['primary_cta'] ?? null) !== $old || ($slot['label'] ?? null) !== $old || ($slot['slot'] ?? null) !== 'primary' || ($slot['type'] ?? null) !== 'test' || ($slot['href'] ?? null) !== '/zh/tests/iq-test-intelligence-quotient-assessment' || ($p['sensitivity_level'] ?? null) !== 'normal' || ($p['publication_hold'] ?? false) || ($p['review_required_before_publish'] ?? false) || ($p['publish_allowed'] ?? true) !== true) {
            throw new DomainException('Unexpected CTA or editorial hold');
        }
        $schema['editorial_package_v1']['primary_cta'] = $new;
        $schema['editorial_package_v1']['cta_slots'][0]['label'] = $new;

        return $schema;
    }

    public function handle(AuditLogger $audit): int
    {
        $execute = $this->option('execute');
        if ($execute === $this->option('dry-run')) {
            return self::INVALID;
        }
        $plan = DB::transaction(function () use ($execute, $audit) {
            $a = Article::withoutGlobalScopes()->where('org_id', 0)->publiclyReadable()->where('slug', self::SLUG)->where('locale', 'zh-CN')->lockForUpdate()->findOrFail(837);
            $state = ArticleSourceTargetSnapshot::publicationHash($a, true);
            $seo = ArticleSeoMeta::withoutGlobalScopes()->where('article_id', 837)->lockForUpdate()->sole();
            if ($a->working_revision_id !== 2477 || $a->published_revision_id !== 2477 || $a->publishedRevision->content_md !== $a->content_md || $seo->locale !== 'zh-CN' || $seo->org_id !== 0 || $seo->canonical_url !== 'https://fermatmind.com/zh/articles/'.self::SLUG) {
                throw new DomainException('Revision or identity changed');
            }
            $schema = self::corrected($seo->schema_json, $this->option('rollback'));
            $actor = (int) config('review_governance.delegated_blog.admin_user_id');
            $expires = (int) ($this->option('expires') ?: time() + 600);
            $plan = ['action' => 'article_837_iq_cta_v1', 'env' => app()->environment(), 'actor' => $actor, 'expires' => $expires, 'revision' => 2477, 'before' => $state, 'after_schema' => hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR)), 'rollback' => $this->option('rollback')];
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
            $seo->schema_json = $schema;
            $seo->saveOrFail();
            if ($seo->refresh()->schema_json != $schema || ! SchemaBaseline::hasTable('audit_logs')) {
                throw new DomainException('Readback or audit unavailable');
            }
            $audit->log(Request::create('/console/articles/correct-iq-cta', 'POST'), $plan['action'], 'article', '837', $plan, 'Align IQ CTA with current assessment');

            return $plan;
        });
        $this->line(json_encode($plan, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
