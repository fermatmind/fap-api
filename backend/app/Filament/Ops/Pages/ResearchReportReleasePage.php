<?php

declare(strict_types=1);

namespace App\Filament\Ops\Pages;

use App\Filament\Ops\Support\ContentAccess;
use App\Http\Controllers\API\V0_5\Cms\ResearchReportController;
use App\Models\ResearchReport;
use App\Services\Cms\CmsEditorialReviewAttestationService;
use Filament\Pages\Page;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use JsonException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/** @review-surface research_report */
final class ResearchReportReleasePage extends Page
{
    use WithFileUploads;

    private const LOCALES = ['zh-CN' => 'zh', 'en' => 'en', 'zh-TW' => 'zh-TW'];

    protected static ?string $slug = 'research-report-release';

    protected static ?string $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static string $view = 'filament.ops.pages.research-report-release';

    public string $packageJson = '';

    public ?TemporaryUploadedFile $packageFile = null;

    #[Locked]
    public string $draftPackageHash = '';

    /** @var list<array{locale: string, title: string}> */
    #[Locked]
    public array $draftTitles = [];

    #[Locked]
    public bool $published = false;

    public static function getNavigationLabel(): string
    {
        return __('ops.research_release.title');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('ops.group.content_release');
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    public static function canAccess(): bool
    {
        $guard = (string) config('admin.guard', 'admin');
        $actorId = (int) auth($guard)->id();

        return ContentAccess::canRelease() && ContentAccess::canWrite()
            && app(CmsEditorialReviewAttestationService::class)->isConfiguredSoloOwner($actorId);
    }

    public function saveDraft(ResearchReportController $controller): void
    {
        abort_unless(self::canAccess(), 403);
        if ($this->packageFile !== null) {
            $this->validate(['packageFile' => ['file', 'max:250', 'mimetypes:application/json,text/plain']]);
            $this->packageJson = (string) $this->packageFile->get();
            $this->packageFile = null;
        }
        $package = $this->package();
        $titles = DB::transaction(function () use ($package, $controller): array {
            $titles = [];
            foreach ($package['reports'] as $variant) {
                $existing = $this->record($package['slug'], $variant['locale']);
                if ($existing !== null) {
                    $this->checkDraft($existing, $variant);
                } else {
                    $request = Request::create('/', 'PUT', array_merge($variant, [
                        'status' => ResearchReport::STATUS_DRAFT,
                        'review_state' => ResearchReport::REVIEW_DRAFT,
                        'is_public' => false,
                        'is_indexable' => false,
                    ]));
                    $request->attributes->set('fm_org_id', 0);
                    $response = $controller->internalUpdate($request, $package['slug']);
                    if ($response->getStatusCode() !== 200) {
                        throw ValidationException::withMessages(['packageJson' => __('ops.research_release.invalid')]);
                    }
                }
                $titles[] = ['locale' => $variant['locale'], 'title' => $variant['title']];
            }

            return $titles;
        });
        $this->draftTitles = $titles;
        $this->draftPackageHash = hash('sha256', $this->packageJson);
        $this->published = false;
    }

    public function publish(CmsEditorialReviewAttestationService $attestations): void
    {
        abort_unless(self::canAccess(), 403);
        if ($this->draftPackageHash === '' || ! hash_equals($this->draftPackageHash, hash('sha256', $this->packageJson))) {
            throw ValidationException::withMessages(['packageJson' => __('ops.research_release.changed')]);
        }

        $package = $this->package();
        $adminId = (int) auth((string) config('admin.guard', 'admin'))->id();
        DB::transaction(function () use ($package, $adminId, $attestations): void {
            $resources = [];
            foreach ($package['reports'] as $variant) {
                $record = $this->record($package['slug'], $variant['locale']);
                $this->checkDraft($record, $variant);
                $resources[] = ['surface_id' => 'research_report', 'record' => $record];
            }

            $attestations->bindOrCreateApproved(null, 'cms_editorial_review', 'research_report:'.$package['slug'], $resources, $adminId, $this->draftPackageHash);

            $publishedAt = now();
            foreach ($resources as ['record' => $record]) {
                $record->forceFill([
                    'status' => ResearchReport::STATUS_PUBLISHED,
                    'review_state' => ResearchReport::REVIEW_APPROVED,
                    'is_public' => true,
                    'is_indexable' => true,
                    'last_reviewed_at' => $publishedAt,
                    'published_at' => $publishedAt,
                ])->save();
            }
        });
        $this->published = true;
    }

    /**
     * @return array{slug: string, reports: list<array<string, mixed>>}
     */
    private function package(): array
    {
        $this->validate(['packageJson' => ['required', 'string', 'max:250000']]);
        try {
            $value = json_decode($this->packageJson, true, 12, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['packageJson' => __('ops.research_release.invalid')]);
        }

        if (! is_array($value) || array_keys($value) !== ['slug', 'reports'] || ! is_string($value['slug'])
            || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $value['slug']) !== 1
            || strlen($value['slug']) > 128 || ! is_array($value['reports'])
            || ! array_is_list($value['reports']) || count($value['reports']) !== count(self::LOCALES)) {
            throw ValidationException::withMessages(['packageJson' => __('ops.research_release.invalid')]);
        }

        $variants = [];
        $textFields = ['title', 'executive_summary', 'body_md', 'research_type', 'methodology', 'sample_disclaimer',
            'claim_boundary', 'author_name', 'downloadable_asset_placeholder', 'seo_title', 'seo_description', 'canonical_path'];
        foreach ($value['reports'] as $variant) {
            $locale = $variant['locale'] ?? null;
            if (! is_array($variant) || ! is_string($locale) || ! isset(self::LOCALES[$locale]) || isset($variants[$locale])
                || count($variant) !== count($textFields) + 2 || ! is_array($variant['references'] ?? null)) {
                throw ValidationException::withMessages(['packageJson' => __('ops.research_release.invalid')]);
            }
            foreach ($textFields as $field) {
                if (! is_string($variant[$field] ?? null) || trim($variant[$field]) !== $variant[$field] || $variant[$field] === '') {
                    throw ValidationException::withMessages(['packageJson' => __('ops.research_release.invalid')]);
                }
            }
            if ($variant['canonical_path'] !== '/'.self::LOCALES[$locale].'/research/'.$value['slug']) {
                throw ValidationException::withMessages(['packageJson' => __('ops.research_release.invalid')]);
            }
            $variants[$locale] = $variant;
        }
        ksort($variants);

        return ['slug' => $value['slug'], 'reports' => array_values($variants)];
    }

    private function record(string $slug, string $locale): ?ResearchReport
    {
        return ResearchReport::query()->withoutGlobalScopes()
            ->where('org_id', 0)->where('slug', $slug)->where('locale', $locale)->lockForUpdate()->first();
    }

    /** @param array<string, mixed> $variant */
    private function checkDraft(?ResearchReport $record, array $variant): void
    {
        if ($record === null || $record->status !== ResearchReport::STATUS_DRAFT || $record->is_public || $record->is_indexable) {
            throw ValidationException::withMessages(['packageJson' => __('ops.research_release.changed')]);
        }

        foreach ($variant as $field => $value) {
            if ($record->getAttribute($field) !== $value) {
                throw ValidationException::withMessages(['packageJson' => __('ops.research_release.changed')]);
            }
        }
    }
}
