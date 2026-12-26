<?php

declare(strict_types=1);

namespace App\Filament\Ops\Resources\ArticleResource\Pages;

use App\Filament\Ops\Pages\SeoOperationsPage;
use App\Filament\Ops\Resources\ArticleResource;
use App\Filament\Ops\Resources\ArticleResource\Support\ArticleSeoMetaWorkspace;
use App\Filament\Ops\Resources\ArticleResource\Support\ArticleWorkspace;
use App\Filament\Ops\Support\ArticleControlledPublicationWorkspace;
use App\Filament\Ops\Support\ArticleEditorialPackageWorkspace;
use App\Filament\Ops\Support\ArticleEquivalentWorkingRevisionWorkspace;
use App\Filament\Ops\Support\ArticleExistingPackageWorkspace;
use App\Filament\Ops\Support\ArticleHreflangWorkspace;
use App\Filament\Ops\Support\ArticleManualSourceReviewWorkspace;
use App\Filament\Ops\Support\ArticlePublishedFaqWorkspace;
use App\Filament\Ops\Support\ContentAccess;
use App\Models\Article;
use App\Models\ArticleTranslationRevision;
use App\Services\Cms\ArticlePublishedSourceReviewService;
use App\Services\Cms\ArticleTranslationRevisionWorkspace;
use App\Services\Cms\PublishedArticleRecheck;
use App\Support\ArticleSourceTargetSnapshot;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;

class EditArticle extends EditRecord
{
    protected static string $resource = ArticleResource::class;

    /**
     * @var array<string, mixed>
     */
    private array $workingRevisionPayload = [];

    /**
     * @var array<string, mixed>
     */
    private array $seoCompatibilityPayload = [];

    public function getTitle(): string|Htmlable
    {
        $record = $this->getRecord();
        $title = $record instanceof Article ? $record->workingRevision?->title ?? $record->title : null;

        return filled($title) ? (string) $title : __('ops.resources.articles.edit_title');
    }

    public function getSubheading(): ?string
    {
        return __('ops.resources.articles.edit_subheading');
    }

    public function getHeader(): ?View
    {
        /** @var Article|null $record */
        $record = $this->getRecord();
        $status = $record instanceof Article ? (string) $record->status : 'draft';
        $isPublic = $record instanceof Article ? (bool) $record->is_public : false;
        $scheduledAt = $record instanceof Article ? $record->scheduled_at : null;

        $steps = [
            'draft' => __('ops.status.draft'),
            'review' => __('ops.status.review'),
            'scheduled' => __('ops.status.scheduled'),
            'published' => __('ops.status.published'),
        ];

        $currentStep = match (true) {
            $status === 'published' && $isPublic => 'published',
            $status === 'published' && $scheduledAt !== null => 'scheduled',
            $status === 'published' => 'published',
            $isPublic => 'review',
            $scheduledAt !== null => 'scheduled',
            default => 'draft',
        };

        $order = array_keys($steps);
        $activeIndex = array_search($currentStep, $order, true);

        return view('filament.ops.articles.partials.editor-status-bar', [
            'actions' => $this->getCachedHeaderActions(),
            'breadcrumbs' => filament()->hasBreadcrumbs() ? $this->getBreadcrumbs() : [],
            'heading' => $this->getHeading(),
            'subheading' => $this->getSubheading(),
            'steps' => $steps,
            'currentStep' => $currentStep,
            'activeIndex' => $activeIndex,
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('backToArticles')
                ->label(__('ops.resources.articles.actions.all'))
                ->url(ArticleResource::getUrl())
                ->icon('heroicon-o-arrow-left')
                ->color('gray'),
            Action::make('seoContentWorkspace')
                ->label(__('ops.custom_pages.seo_operations.article_workspace.title'))
                ->url(fn (): string => SeoOperationsPage::getUrl(['workspace' => 'content', 'article' => $this->getRecord()->id]))
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray'),
            Action::make('previewDraft')
                ->label('Preview draft')
                ->url(fn (): ?string => ArticleWorkspace::previewUrl($this->getRecord(), $this->getRecord()->working_revision_id), shouldOpenInNewTab: true)
                ->icon('heroicon-o-eye')
                ->color('info')
                ->visible(fn (): bool => filled(ArticleWorkspace::previewUrl($this->getRecord(), $this->getRecord()->working_revision_id))),
            Action::make('importEditorialPackage')
                ->label(__('ops.resources.articles.editorial_import.action'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => ContentAccess::canWrite() && ArticleEditorialPackageWorkspace::isPrivateDraft($this->getRecord()) && $this->getRecord()->working_revision_id !== null)
                ->modalDescription(__('ops.resources.articles.editorial_import.description'))
                ->modalSubmitActionLabel(__('ops.resources.articles.editorial_import.action'))
                ->form([
                    Textarea::make('target_snapshot')
                        ->label(__('ops.resources.articles.editorial_import.baseline'))
                        ->default(fn (): string => json_encode(app(ArticleEditorialPackageWorkspace::class)->baseline($this->getRecord()), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
                        ->helperText(__('ops.resources.articles.editorial_import.baseline_helper'))
                        ->readOnly()
                        ->dehydrated(false)
                        ->rows(8),
                    Textarea::make('package_json')
                        ->label(__('ops.resources.articles.editorial_import.input'))
                        ->helperText(__('ops.resources.articles.editorial_import.helper'))
                        ->required()
                        ->maxLength(ArticleEditorialPackageWorkspace::MAX_INPUT_BYTES)
                        ->rows(12),
                ])
                ->action(function (array $data): void {
                    try {
                        $result = app(ArticleEditorialPackageWorkspace::class)->import($this->getRecord(), (string) $data['package_json']);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.package_json' => $exception->errors()['package_json'] ?? [$exception->getMessage()],
                        ]);
                    }
                    Notification::make()
                        ->title(__('ops.resources.articles.editorial_import.success'))
                        ->body(__('ops.resources.articles.editorial_import.result', ['revision' => $result['working_revision_id'], 'status' => $result['working_revision_status']]))
                        ->success()->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            Action::make('importExistingPackage')
                ->label(__('ops.resources.articles.package_import.action'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => ContentAccess::canWrite()
                    && (int) $this->getRecord()->org_id === 0
                    && $this->getRecord()->published_revision_id !== null)
                ->modalDescription(__('ops.resources.articles.package_import.description'))
                ->modalSubmitActionLabel(__('ops.resources.articles.package_import.action'))
                ->form([
                    Textarea::make('target_snapshot')
                        ->label(__('ops.resources.articles.controlled_publish.snapshot'))
                        ->default(fn (): string => ArticleSourceTargetSnapshot::publicationHash($this->getRecord()))
                        ->helperText(__('ops.resources.articles.package_import.baseline_helper'))
                        ->readOnly()->dehydrated(false)->rows(2),
                    Textarea::make('package_json')
                        ->label(__('ops.resources.articles.package_import.input'))
                        ->helperText(__('ops.resources.articles.package_import.helper'))
                        ->required()
                        ->maxLength(ArticleExistingPackageWorkspace::MAX_INPUT_BYTES)
                        ->rows(12),
                ])
                ->action(function (array $data): void {
                    try {
                        $result = app(ArticleExistingPackageWorkspace::class)->import($this->getRecord(), (string) $data['package_json']);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.package_json' => $exception->errors()['package_json'] ?? [$exception->getMessage()],
                        ]);
                    }
                    Notification::make()
                        ->title(__('ops.resources.articles.package_import.success'))
                        ->body(__('ops.resources.articles.package_import.result', [
                            'revision' => $result['working_revision_id'],
                            'published' => $result['published_revision_id'],
                        ]))
                        ->success()
                        ->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            // @review-surface article_translation_revision
            Action::make('archiveEquivalentWorkingRevision')
                ->label('归档等价工作版本')
                ->icon('heroicon-o-archive-box')
                ->visible(fn (): bool => app(ArticleEquivalentWorkingRevisionWorkspace::class)->available($this->getRecord()))
                ->modalDescription('仅归档与当前公开版本逐字段相同、从未发布的工作稿。保留全部版本与审核历史，公开正文和发布版本不变；不执行发布、索引释放或源文复核。')
                ->fillForm(fn (): array => app(ArticleEquivalentWorkingRevisionWorkspace::class)->prepare($this->getRecord()))
                ->form([
                    Textarea::make('target_hash')->label('当前文章状态')->readOnly()->required()->rows(2),
                    Textarea::make('published_sha256')->label('公开版本状态')->readOnly()->required()->rows(2),
                    Textarea::make('revision_context')->label('等价版本核对')->readOnly()->dehydrated(false)->rows(8),
                    Checkbox::make('archive_equivalent')->label('已核对这两个等价版本，保留当前公开版本并归档工作稿')->accepted(),
                ])
                ->action(function (array $data): void {
                    try {
                        app(ArticleEquivalentWorkingRevisionWorkspace::class)->archive($this->getRecord(), $data);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.archive_equivalent' => $exception->errors()['archive_equivalent'] ?? [$exception->getMessage()],
                        ]);
                    }
                    Notification::make()->title('等价工作版本已归档；公开版本保持不变')->success()->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            // @review-surface article_translation_revision
            Action::make('publishedRecheck')
                ->label('复核已发布正文与来源')
                ->visible(fn (): bool => app(PublishedArticleRecheck::class)->available($this->getRecord()))
                ->modalDescription('先核对当前公开修订的完整预览及下列逐条引文。此操作只登记本次复核，不补签历史或重新发布。')
                ->fillForm(fn (): array => app(PublishedArticleRecheck::class)->prepare($this->getRecord()))
                ->form([
                    Textarea::make('version')->label('当前版本指纹')->readOnly()->required()->rows(2),
                    Textarea::make('evidence')->label('公开修订与来源')->readOnly()->dehydrated(false)->rows(16),
                    Checkbox::make('accepted')->label('我已核对完整预览和每条引文，代表编辑部承担当前版本内容责任，确认复核通过')->accepted(),
                ])
                ->action(function (array $data): void {
                    try {
                        app(PublishedArticleRecheck::class)->confirm($this->getRecord(), $data);
                    } catch (ValidationException $e) {
                        throw ValidationException::withMessages([$this->getMountedActionForm()->getStatePath().'.accepted' => [$e->getMessage()]]);
                    }
                    Notification::make()->title('已记录当前修订的发布后复核')->success()->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            // @review-surface article_translation_revision
            Action::make('confirmPublishedSourceReview')
                ->label('复核已发布译文与当前源文')
                ->icon('heroicon-o-language')
                ->visible(fn (): bool => ContentAccess::canWrite() && ! $this->getRecord()->isSourceArticle()
                    && $this->getRecord()->published_revision_id !== null
                    && $this->getRecord()->working_revision_id === $this->getRecord()->published_revision_id
                    && app(ArticlePublishedSourceReviewService::class)->needsCurrentReview($this->getRecord()))
                ->modalDescription('实读两份完整认证预览后记录当前双语版本的正式复核证据。原正文、发布revision、历史来源hash、SEO和缓存均保持；任一版本或元数据变化后证据失效。')
                ->fillForm(fn (): array => app(ArticlePublishedSourceReviewService::class)->prepare($this->getRecord()))
                ->form([
                    Textarea::make('pair_hash')->label('双语版本状态')->readOnly()->required()->rows(2),
                    Textarea::make('review_context')->label('待核对版本与预览')->readOnly()->dehydrated(false)->rows(10),
                    Checkbox::make('source_reviewed')->label('已核对这两份完整预览，已发布译文与当前源文相符')->accepted(),
                ])
                ->action(function (array $data): void {
                    try {
                        app(ArticlePublishedSourceReviewService::class)->confirm($this->getRecord(), $data);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.source_reviewed' => $exception->errors()['source_reviewed'] ?? [$exception->getMessage()],
                        ]);
                    }
                    Notification::make()->title('已发布译文源文复核已记录；原正文与历史来源保持不变')->success()->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            // @review-surface article_translation_revision
            Action::make('forkPrivateWorkingRevision')
                ->label('保留旧草稿并创建工作副本')
                ->visible(fn (): bool => ContentAccess::canWrite() && ! $this->getRecord()->isSourceArticle()
                    && $this->getRecord()->status === 'draft' && $this->getRecord()->published_revision_id === null)
                ->requiresConfirmation()
                ->modalDescription('创建一个未批准工作副本，完整保留原草稿和历史来源；不发布任何内容。')
                ->fillForm(fn (): array => ['target_hash' => ArticleSourceTargetSnapshot::publicationHash($this->getRecord())])
                ->form([Textarea::make('target_hash')->label('当前草稿快照')->readOnly()->required()->rows(2)])
                ->action(function (array $data): void {
                    app(ArticleTranslationRevisionWorkspace::class)->forkPrivateWorkingRevision($this->getRecord(),
                        (string) $data['target_hash'], (int) auth((string) config('admin.guard', 'admin'))->id());
                    Notification::make()->title('旧草稿已保留；新工作副本仍未批准')->success()->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            // @review-surface article_translation_revision
            Action::make('confirmIndependentSourceReview')
                ->label('审核独立扩写与已公开源版本')
                ->visible(fn (): bool => ContentAccess::canWrite() && ! $this->getRecord()->isSourceArticle()
                    && $this->getRecord()->published_revision_id === null
                    && $this->getRecord()->workingRevision?->revision_status === ArticleTranslationRevision::STATUS_HUMAN_REVIEW)
                ->modalDescription('完整阅读明确的已公开源版本及英文候选，记录独立研究差量与来源。此操作不审核源文未发工作稿、不重写历史来源，之后仍需编辑审核和原生发布。')
                ->fillForm(fn (): array => app(ArticlePublishedSourceReviewService::class)->prepareIndependent($this->getRecord()))
                ->form([
                    Textarea::make('pair_hash')->label('源与候选快照')->readOnly()->required()->rows(2),
                    Textarea::make('review_context')->label('已公开源版本与候选预览')->readOnly()->dehydrated(false)->rows(12),
                    Textarea::make('review_notes')->label('实读来源、独立研究差量与保留边界')->required()->minLength(20)->maxLength(6000)->rows(6),
                    Checkbox::make('source_reviewed')->label('已完整核对这两份预览及研究差量；仅批准此候选使用该已公开源版本')->accepted()->required(),
                ])
                ->action(function (array $data): void {
                    try {
                        app(ArticlePublishedSourceReviewService::class)->confirmIndependent($this->getRecord(), $data);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.source_reviewed' => $exception->errors()['source_reviewed'] ?? [$exception->getMessage()],
                        ]);
                    }
                    Notification::make()->title('已记录独立扩写的公开源版本审阅；仍需编辑审核')->success()->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            // @review-surface article_translation_revision
            Action::make('confirmManualSourceReview')
                ->label('核对现有译文的公开源版本')
                ->icon('heroicon-o-language')
                ->visible(fn (): bool => ContentAccess::canWrite() && ! $this->getRecord()->isSourceArticle()
                    && $this->getRecord()->workingRevision?->revision_status === ArticleTranslationRevision::STATUS_HUMAN_REVIEW)
                ->modalDescription('逐份核对完整认证预览后，将当前待审修订绑定到同组已公开的源版本。此处记录的是源版本复核，后续仍须编辑审核和原生发布校验。')
                ->fillForm(fn (): array => app(ArticleManualSourceReviewWorkspace::class)->prepare($this->getRecord()))
                ->form([
                    Textarea::make('source_hash')->label('源文状态')->readOnly()->required()->rows(2),
                    Textarea::make('target_hash')->label('译文状态')->readOnly()->required()->rows(2),
                    Textarea::make('review_context')->label('待核对版本与预览')->readOnly()->dehydrated(false)->rows(8),
                    Checkbox::make('source_reviewed')->label('我已逐份核对认证预览，确认这份工作修订的事实、引用和解释边界与当前公开源版本相符')->accepted(),
                ])
                ->action(function (array $data): void {
                    try {
                        app(ArticleManualSourceReviewWorkspace::class)->confirm($this->getRecord(), $data);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.source_reviewed' => $exception->errors()['source_reviewed'] ?? [$exception->getMessage()],
                        ]);
                    }
                    Notification::make()->title('工作修订的公开源版本已确认；仍需编辑审核')->success()->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            // @review-surface article
            Action::make('publishControlled')
                ->label(__('ops.resources.articles.controlled_publish.action'))
                ->icon('heroicon-o-check-badge')
                ->visible(fn (): bool => ContentAccess::canRelease() && (int) $this->getRecord()->org_id === 0)
                ->modalDescription(__('ops.resources.articles.controlled_publish.description'))
                ->fillForm(fn (): array => app(ArticleControlledPublicationWorkspace::class)->prepare($this->getRecord()))
                ->form([
                    Textarea::make('target_hash')->label(__('ops.resources.articles.controlled_publish.snapshot'))->readOnly()->required()->rows(2),
                    Textarea::make('preflight')->label(__('ops.resources.articles.controlled_publish.preflight'))->readOnly()->dehydrated(false)->rows(12),
                    Checkbox::make('preview_approved')->label(__('ops.resources.articles.controlled_publish.preview'))->accepted(),
                    Checkbox::make('acknowledge_claims')->label(__('ops.resources.articles.controlled_publish.claims')),
                    Checkbox::make('make_indexable')->label(__('ops.resources.articles.controlled_publish.indexable'))
                        ->visible(fn (): bool => $this->getRecord()->published_revision_id === null),
                ])
                ->action(function (array $data): void {
                    try {
                        $result = app(ArticleControlledPublicationWorkspace::class)->publish($this->getRecord(), $data);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.preview_approved' => $exception->errors()['preview_approved'] ?? [$exception->getMessage()],
                        ]);
                    }
                    $notification = Notification::make();
                    if ($result['ok'] ?? false) {
                        $notification->title(__('ops.resources.articles.controlled_publish.success'))->success();
                    } else {
                        $notification->title(__('ops.resources.articles.controlled_publish.cache_failed'))->warning()->persistent();
                    }
                    $notification->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            // @review-surface article
            Action::make('fillPublishedCanonical')
                ->label('补齐当前自指 canonical')
                ->icon('heroicon-o-link')
                ->visible(fn (): bool => ContentAccess::canRelease() && (int) $this->getRecord()->org_id === 0
                    && $this->getRecord()->published_revision_id !== null
                    && $this->getRecord()->working_revision_id === $this->getRecord()->published_revision_id
                    && $this->getRecord()->seoMeta !== null && blank($this->getRecord()->seoMeta->canonical_url))
                ->modalDescription('仅将缺失的 canonical 补为当前文章自指 URL。保留正文、全部版本与历史来源指纹；不执行发布或索引提交。')
                ->fillForm(fn (): array => app(ArticleControlledPublicationWorkspace::class)->prepareCanonical($this->getRecord()))
                ->form([
                    Textarea::make('target_hash')->label('当前文章状态')->readOnly()->required()->rows(2),
                    Textarea::make('canonical_url')->label('当前自指 URL')->readOnly()->required()->rows(2),
                    Checkbox::make('canonical_reviewed')->label('已核对当前公开页和自指 URL')->accepted(),
                ])
                ->action(function (array $data): void {
                    try {
                        $result = app(ArticleControlledPublicationWorkspace::class)->fillCanonical($this->getRecord(), $data);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.canonical_reviewed' => [$exception->getMessage()],
                        ]);
                    }
                    $notification = Notification::make();
                    if ($result['ok'] ?? false) {
                        $notification->title('自指 canonical 已补齐')->success();
                    } else {
                        $notification->title('canonical 已提交，缓存收尾失败，请勿重复提交')->warning()->persistent();
                    }
                    $notification->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            // @review-surface article
            Action::make('releasePublishedSeo')
                ->label(__('ops.resources.articles.seo_release.action'))
                ->icon('heroicon-o-globe-alt')
                ->visible(fn (): bool => ContentAccess::canRelease() && (int) $this->getRecord()->org_id === 0
                    && $this->getRecord()->published_revision_id !== null
                    && (! $this->getRecord()->sitemap_eligible || ! $this->getRecord()->llms_eligible))
                ->modalDescription(__('ops.resources.articles.seo_release.description'))
                ->fillForm(fn (): array => app(ArticleControlledPublicationWorkspace::class)->prepareSeoRelease($this->getRecord()))
                ->form([
                    Textarea::make('target_hash')->label(__('ops.resources.articles.controlled_publish.snapshot'))->readOnly()->required()->rows(2),
                    Textarea::make('preflight')->label(__('ops.resources.articles.seo_release.preflight'))->readOnly()->dehydrated(false)->rows(14),
                    Checkbox::make('public_page_reviewed')->label(__('ops.resources.articles.seo_release.reviewed'))->accepted(),
                ])
                ->action(function (array $data): void {
                    try {
                        $result = app(ArticleControlledPublicationWorkspace::class)->releaseSeo($this->getRecord(), $data);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.public_page_reviewed' => $exception->errors()['preview_approved'] ?? [$exception->getMessage()],
                        ]);
                    }
                    $notification = Notification::make();
                    if ($result['ok']) {
                        $notification->title(__('ops.resources.articles.seo_release.success'))->success();
                    } else {
                        $notification->title(__('ops.resources.articles.seo_release.cache_failed'))->warning()->persistent();
                    }
                    $notification->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            Action::make('updatePublishedCoverAlt')
                ->label(__('ops.resources.articles.cover_alt.action'))
                ->icon('heroicon-o-photo')
                ->color('gray')
                ->visible(fn (): bool => ContentAccess::canRelease() && (int) $this->getRecord()->org_id === 0 && $this->getRecord()->published_revision_id !== null)
                ->modalDescription(__('ops.resources.articles.cover_alt.description'))
                ->fillForm(fn (): array => app(ArticleControlledPublicationWorkspace::class)->prepareCoverAlt($this->getRecord()))
                ->form([
                    Textarea::make('target_hash')->label(__('ops.resources.articles.controlled_publish.snapshot'))->readOnly()->required()->rows(2),
                    Textarea::make('cover_image_alt')->label(__('ops.resources.articles.fields.cover_image_alt'))->required()->maxLength(255)->rows(3),
                ])
                ->action(function (array $data): void {
                    try {
                        $result = app(ArticleControlledPublicationWorkspace::class)->updateCoverAlt($this->getRecord(), $data);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.cover_image_alt' => $exception->errors()['cover_image_alt'] ?? [$exception->getMessage()],
                        ]);
                    }
                    $notification = Notification::make();
                    if ($result['ok']) {
                        $notification->title(__('ops.resources.articles.cover_alt.success'))->success();
                    } else {
                        $notification->title(__('ops.resources.articles.cover_alt.cache_failed'))->warning()->persistent();
                    }
                    $notification->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            // @review-surface article
            Action::make('linkReviewedCounterpart')
                ->label('关联已审双语页面')
                ->icon('heroicon-o-language')->color('gray')
                ->visible(fn (): bool => app(ArticleHreflangWorkspace::class)->independentAvailable($this->getRecord()))
                ->modalDescription('两篇文章保留独立来源、翻译组、原URL与全部历史。实读双方当前发布版本并确认实质等价后，仅记录版本绑定的语言互返；后续公开版本变化将使旧对应失效。')
                ->form([
                    Select::make('counterpart_id')->label('对应文章')->required()->searchable()->live()
                        ->options(fn (): array => app(ArticleHreflangWorkspace::class)->independentOptions($this->getRecord()))
                        ->afterStateUpdated(function (mixed $state, Set $set): void {
                            $set('pair_reviewed', false);
                            $set('target_hash', '');
                            $set('preflight', '');
                            if (! $state) {
                                return;
                            }
                            try {
                                $prepared = app(ArticleHreflangWorkspace::class)->prepare($this->getRecord(), (int) $state);
                                $set('target_hash', $prepared['target_hash']);
                                $set('preflight', $prepared['preflight']);
                            } catch (ValidationException $exception) {
                                $set('preflight', $exception->getMessage());
                            }
                        }),
                    Textarea::make('target_hash')->label('双方当前版本状态')->readOnly()->required()->rows(2),
                    Textarea::make('preflight')->label('当前发布版本与认证预览')->readOnly()->dehydrated(false)->rows(12),
                    Checkbox::make('pair_reviewed')->label('已完整核对双方预览，正文实质等价且适合作语言互返')->accepted()->required(),
                ])
                ->action(function (array $data): void {
                    try {
                        $result = app(ArticleHreflangWorkspace::class)->release($this->getRecord(), $data);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.pair_reviewed' => $exception->errors()['pair_reviewed'] ?? [$exception->getMessage()],
                        ]);
                    }
                    $notification = Notification::make();
                    if ($result['ok']) {
                        $notification->title('双语对应已关联；独立来源与公开版本保持不变')->success();
                    } else {
                        $notification->title('双语对应已提交；定点缓存收尾失败，请仅续办缓存')->warning()->persistent();
                    }
                    $notification->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            Action::make('releaseHreflangPair')
                ->label(__('ops.resources.articles.hreflang_release.action'))
                ->icon('heroicon-o-language')
                ->color('gray')
                ->visible(fn (): bool => app(ArticleHreflangWorkspace::class)->available($this->getRecord()))
                ->modalDescription(__('ops.resources.articles.hreflang_release.description'))
                ->fillForm(fn (): array => app(ArticleHreflangWorkspace::class)->prepare($this->getRecord()))
                ->form([
                    Textarea::make('target_hash')->label(__('ops.resources.articles.controlled_publish.snapshot'))->readOnly()->required()->rows(2),
                    Textarea::make('preflight')->label(__('ops.resources.articles.controlled_publish.preflight'))->readOnly()->rows(12),
                    Checkbox::make('pair_reviewed')->label(__('ops.resources.articles.hreflang_release.reviewed'))->accepted()->required(),
                ])
                ->action(function (array $data): void {
                    try {
                        $result = app(ArticleHreflangWorkspace::class)->release($this->getRecord(), $data);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.pair_reviewed' => $exception->errors()['pair_reviewed'] ?? [$exception->getMessage()],
                        ]);
                    }
                    $notification = Notification::make();
                    if ($result['ok']) {
                        $notification->title(__('ops.resources.articles.hreflang_release.success'))->success();
                    } else {
                        $notification->title(__('ops.resources.articles.hreflang_release.cache_failed'))->warning()->persistent();
                    }
                    $notification->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            Action::make('updatePublishedFaq')
                ->label(__('ops.resources.articles.published_faq.action'))
                ->icon('heroicon-o-chat-bubble-left-right')
                ->color('gray')
                ->visible(fn (): bool => ArticlePublishedFaqWorkspace::canUpdate() && (int) $this->getRecord()->org_id === 0
                    && $this->getRecord()->published_revision_id !== null
                    && $this->getRecord()->working_revision_id === $this->getRecord()->published_revision_id)
                ->modalDescription(__('ops.resources.articles.published_faq.description'))
                ->fillForm(fn (): array => app(ArticlePublishedFaqWorkspace::class)->prepare($this->getRecord()))
                ->form([
                    Textarea::make('target_hash')->label(__('ops.resources.articles.controlled_publish.snapshot'))->readOnly()->required()->rows(2),
                    Repeater::make('faq_items')->label(__('ops.resources.articles.published_faq.items'))
                        ->schema([
                            Textarea::make('question')->label(__('ops.resources.articles.published_faq.question'))->readOnly()->required()->rows(2),
                            Textarea::make('answer')->label(__('ops.resources.articles.published_faq.answer'))->required()->maxLength(10000)->rows(5),
                        ])->addable(false)->deletable(false)->reorderable(false)->minItems(1)->maxItems(9),
                ])
                ->action(function (array $data): void {
                    try {
                        $result = app(ArticlePublishedFaqWorkspace::class)->update($this->getRecord(), $data);
                    } catch (ValidationException $exception) {
                        throw ValidationException::withMessages([
                            $this->getMountedActionForm()->getStatePath().'.faq_items' => $exception->errors()['faq_items'] ?? [$exception->getMessage()],
                        ]);
                    }
                    $notification = Notification::make();
                    if ($result['ok']) {
                        $notification->title(__('ops.resources.articles.published_faq.success'))->success();
                    } else {
                        $notification->title(__('ops.resources.articles.published_faq.cache_failed'))->warning()->persistent();
                    }
                    $notification->send();
                    $this->redirect(ArticleResource::getUrl('edit', ['record' => $this->getRecord()]));
                }),
            Action::make('openPublicUrl')
                ->label(__('ops.resources.articles.actions.open_public_url'))
                ->url(fn (): ?string => ArticleWorkspace::publicUrl(
                    (string) $this->getRecord()->slug,
                    (string) $this->getRecord()->locale
                ), shouldOpenInNewTab: true)
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->color('gray')
                ->visible(fn (): bool => (bool) $this->getRecord()->is_public && filled(ArticleWorkspace::publicUrl(
                    (string) $this->getRecord()->slug,
                    (string) $this->getRecord()->locale
                ))),
        ];
    }

    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()
            ->label(__('ops.resources.articles.actions.save'))
            ->icon('heroicon-o-check-circle');
    }

    protected function getCancelFormAction(): Action
    {
        return parent::getCancelFormAction()
            ->label(__('ops.resources.articles.actions.back_to_list'))
            ->icon('heroicon-o-arrow-left');
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return __('ops.resources.articles.notifications.updated');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Article $record */
        $record = $this->getRecord();
        $record->loadMissing(['workingRevision', 'publishedRevision', 'seoMeta', 'sourceCanonical.workingRevision']);

        $revisionState = app(ArticleTranslationRevisionWorkspace::class)->revisionFormState($record);

        return array_merge($data, $revisionState, [
            'seo_title' => $record->seoMeta?->seo_title ?? $revisionState['seo_title'] ?? null,
            'seo_description' => $record->seoMeta?->seo_description ?? $revisionState['seo_description'] ?? null,
            'canonical_url' => $record->seoMeta?->canonical_url,
            'robots' => $record->seoMeta?->robots,
            'og_title' => $record->seoMeta?->og_title,
            'og_description' => $record->seoMeta?->og_description,
            'og_image_url' => $record->seoMeta?->og_image_url,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var Article $record */
        $record = $this->getRecord();
        $data['org_id'] = (int) $record->org_id;
        if ($record->getRawOriginal('cover_image_variants') === null
            && array_key_exists('cover_image_variants', $data)
            && $data['cover_image_variants'] === []) {
            unset($data['cover_image_variants']);
        }
        $this->workingRevisionPayload = [
            'title' => $data['title'] ?? null,
            'excerpt' => $data['excerpt'] ?? null,
            'content_md' => $data['content_md'] ?? null,
            'seo_title' => $data['seo_title'] ?? null,
            'seo_description' => $data['seo_description'] ?? null,
            'working_revision_status' => $data['working_revision_status'] ?? null,
        ];
        $this->seoCompatibilityPayload = [
            'seo_title' => $data['seo_title'] ?? null,
            'seo_description' => $data['seo_description'] ?? null,
            'canonical_url' => $data['canonical_url'] ?? null,
            ...array_intersect_key($data, ['robots' => true]),
            'og_title' => $data['og_title'] ?? null,
            'og_description' => $data['og_description'] ?? null,
            'og_image_url' => $data['og_image_url'] ?? null,
        ];

        unset(
            $data['status'],
            $data['is_public'],
            $data['published_at'],
            $data['scheduled_at'],
            $data['published_revision_id'],
            $data['title'],
            $data['excerpt'],
            $data['content_md'],
            $data['seo_title'],
            $data['seo_description'],
            $data['working_revision_status'],
            $data['canonical_url'],
            $data['robots'],
            $data['og_title'],
            $data['og_description'],
            $data['og_image_url']
        );

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var Article $record */
        $record = $this->getRecord();

        app(ArticleTranslationRevisionWorkspace::class)->saveWorkingRevision(
            $record,
            $this->workingRevisionPayload,
            (int) (auth((string) config('admin.guard', 'admin'))->id() ?: 0) ?: null
        );
        $this->saveSeoCompatibilityFields($record);

        $record->refresh()->loadMissing(['workingRevision', 'publishedRevision', 'sourceCanonical.workingRevision']);
    }

    private function saveSeoCompatibilityFields(Article $record): void
    {
        app(ArticleSeoMetaWorkspace::class)->save($record, $this->seoCompatibilityPayload);
    }

    protected function getRedirectUrl(): string
    {
        return ArticleResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
