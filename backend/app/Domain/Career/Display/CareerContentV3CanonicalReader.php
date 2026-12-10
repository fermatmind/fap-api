<?php

declare(strict_types=1);

namespace App\Domain\Career\Display;

use Throwable;

class CareerContentV3CanonicalReader
{
    public const BODY_QUALIFICATION_VERSION = 'career.public_body.v1';

    /** @var array<string,array<string,mixed>> */
    private array $indexes = [];

    private bool $pageRequest = false;

    /** @var array<string,array<string,mixed>> */
    private array $pages = [];

    /** @var array<string,bool> Request-local, source-bound eligibility; never a publication pointer. */
    private array $publicBodies = [];

    /** @var array<string,string> Request-local names from hash-verified source envelopes. */
    private array $subjectNames = [];

    public function __construct(
        private readonly CareerContentV3AuthorityPackage $package,
        private readonly ?string $backendRoot = null,
        private readonly ?CareerContentV3FactResolver $factResolver = null,
    ) {}

    /** @return array<string,mixed> */
    public function authority(?string $backendRoot = null): array
    {
        $root = $backendRoot ?? $this->backendRoot ?? base_path();
        $resolved = realpath($root);
        if (! is_string($resolved)) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_BACKEND_ROOT_INVALID');
        }

        $key = $this->pageRequest ? $resolved.'|page-request' : $resolved;

        return $this->indexes[$key] ??= $this->pageRequest
            ? $this->package->pageRequestIndex($resolved)
            : $this->package->manifestIndex($resolved);
    }

    /** Scope the targeted manifest lookup to the HTTP detail/presence read. */
    public function forPageRequest(callable $read): mixed
    {
        $previous = $this->pageRequest;
        $this->pageRequest = true;
        try {
            return $read();
        } finally {
            $this->pageRequest = $previous;
        }
    }

    public function checkedFilePath(string $slug, string $locale): string
    {
        return $this->package->checkedPagePath($this->authority()['root'], $this->fileEntry($slug, $locale)['path']);
    }

    /** @return array<string,mixed> */
    public function page(string $slug, string $locale, ?string $backendRoot = null): array
    {
        $slug = strtolower(trim($slug));
        $locale = $this->locale($locale);
        $index = $this->authority($backendRoot);
        $key = $index['root'].'|'.$slug.'|'.$locale;

        if (! isset($this->pages[$key])) {
            $raw = $this->package->pageFromIndexForRuntime($index, $slug, $locale);
            // The fact resolver validates this exact isolated input and its
            // resolved output. Avoid repeating the same full input validation.
            $isolated = $this->isolateBlocks($raw)['content'];
            $this->pages[$key] = CareerAuthoringStructure::publicContent(($this->factResolver ?? new CareerContentV3FactResolver)->resolve($isolated));
        }

        return CareerAuthoringStructure::publicContent($this->pages[$key]);
    }

    /** Identity transport does not need body/display resolution. The file hash still binds the subject. */
    public function subjectName(string $slug, string $locale, ?string $backendRoot = null): string
    {
        $slug = strtolower(trim($slug));
        $locale = $this->locale($locale);
        $index = $this->authority($backendRoot);
        $key = $index['root'].'|'.$slug.'|'.$locale;
        if (! isset($this->subjectNames[$key])) {
            $source = $this->package->pageFromIndexForRuntime($index, $slug, $locale);
            CareerContentV3Contract::assertEnvelope($source);
            $this->subjectNames[$key] = $source['subject']['name'];
        }

        return $this->subjectNames[$key];
    }

    /** @return array<string,mixed> */
    public function fileEntry(string $slug, string $locale, ?string $backendRoot = null): array
    {
        $slug = strtolower(trim($slug));
        $locale = $this->locale($locale);
        $entry = data_get($this->authority($backendRoot), 'entries.'.$slug.'.'.$locale);
        if (is_array($entry)) {
            return $entry;
        }

        throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_PAGE_MISSING');
    }

    /** Identity publication is checked by callers; this only qualifies its installed locale body. */
    public function hasPublicBody(string $slug, string $locale, ?string $backendRoot = null): bool
    {
        $slug = strtolower(trim($slug));
        $locale = $this->locale($locale);
        $index = $this->authority($backendRoot);
        if (! isset($index['entries'][$slug][$locale])) {
            return false;
        }
        $entry = $this->fileEntry($slug, $locale, $backendRoot);
        $key = $index['root'].'|'.$slug.'|'.$locale.'|'.$entry['source_content_sha256'];
        if (array_key_exists($key, $this->publicBodies)) {
            return $this->publicBodies[$key];
        }
        // This qualification is compiled and checked by the existing package gate,
        // covered by the manifest aggregate and bound to this exact source version.
        $qualification = $entry['body_qualification'] ?? null;
        if (is_array($qualification)) {
            return $this->publicBodies[$key] = $qualification['has_public_body'];
        }
        $source = $this->package->pageFromIndexForRuntime($index, $slug, $locale);

        return $this->publicBodies[$key] = self::sourceHasPublicBody($source);
    }

    /** Valid body primitives are independent of derived display success. */
    public static function sourceHasPublicBody(array $source): bool
    {
        // Invalid content remains an error, not a claimed empty page. Missing hero facts or
        // a failing display projection cannot revoke otherwise valid authored body content.
        // Full authoring, evidence and display validation belongs to package publication.
        // Directory qualification must not resolve every display or interpret a broken
        // display binding as absence of the separately validated body primitives.
        CareerContentV3Contract::assertEnvelope($source);
        $seenBlocks = [];
        $seenItems = [];
        foreach ($source['blocks'] as $block) {
            CareerContentV3Contract::assertBlock($block, $seenBlocks, $seenItems);
        }
        if (($source['content_state'] ?? null) === 'enhanced') {
            foreach ($source['blocks'] as $block) {
                if ($block['availability'] !== 'available') {
                    continue;
                }
                foreach ($block['items'] as $item) {
                    if ($item['availability'] === 'available'
                        && ($item['visibility'] ?? 'public') === 'public'
                        && ! in_array($item['type'], ['links', 'sources'], true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Replace any cached/DB-derived v3 body with the installed per-page authority.
     * The legacy v1/v2 surface is a compatibility transport, not Current body
     * authority. Publisher parity binds that transport to the frozen projection
     * hashes before writes; runtime hydration validates only its shape and
     * identity so an already-published compatibility envelope cannot shadow or
     * invalidate the manifest-bound v3 page.
     *
     * @param  array<string,mixed>  $surface
     * @return array<string,mixed>|null
     */
    public function hydrate(array $surface, string $slug, string $locale, ?string $backendRoot = null): ?array
    {
        try {
            $page = $this->page($slug, $locale, $backendRoot);
            $legacy = $surface;
            unset($legacy['content_v3']);
            $projection = $this->compatibilityProjection($legacy);
            $requestedLocale = $this->locale($locale);
            $surfaceLocale = $this->locale((string) data_get($projection, 'page.locale', ''));
            $surfaceSlug = strtolower(trim((string) data_get($surface, 'subject.canonical_slug', '')));
            if ($surfaceLocale !== $requestedLocale || ($surfaceSlug !== '' && $surfaceSlug !== strtolower(trim($slug)))) {
                return null;
            }
            if ($this->isPlaceholder($page)) {
                $surface = $this->blankCompatibilityBody($surface, $requestedLocale);
            }
            $surface['content_v3'] = $page;

            return $surface;
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string,mixed> $surface @return array<string,mixed> */
    public function compatibilityProjection(array $surface): array
    {
        $required = [
            'surface_version', 'asset_type', 'asset_role', 'status', 'available_locales', 'page',
            'component_order', 'sources', 'structured_data_from_visible_content', 'implementation_contract',
        ];
        $projection = [];
        foreach ($required as $field) {
            if (! array_key_exists($field, $surface)) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_COMPATIBILITY_INVALID');
            }
            $projection[$field] = $surface[$field];
        }
        foreach (['presentation_v1', 'presentation_v2'] as $field) {
            if (array_key_exists($field, $surface)) {
                $projection[$field] = $surface[$field];
            }
        }

        return $projection;
    }

    /**
     * Runtime defense for untrusted hydrated copies. Invalid blocks are isolated and never become
     * metadata, FAQ JSON-LD, summaries, or quotable answers. Installed authority still validates strictly.
     *
     * @param  array<string,mixed>  $content
     * @return array{content:array<string,mixed>,isolated_block_ids:list<string>}
     */
    public function isolateInvalidBlocks(array $content): array
    {
        $result = $this->isolateBlocks($content);
        CareerContentV3Contract::assert($result['content']);

        return $result;
    }

    /** @return array{content:array<string,mixed>,isolated_block_ids:list<string>} */
    private function isolateBlocks(array $content): array
    {
        if (! is_array($content['blocks'] ?? null) || ! array_is_list($content['blocks'])) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_INVALID');
        }
        $blocks = $content['blocks'];
        $content['blocks'] = [];
        CareerContentV3Contract::assertEnvelope($content);
        $seenBlocks = [];
        $seenItems = [];
        $isolated = [];
        foreach ($blocks as $index => $block) {
            try {
                $candidateBlocks = $seenBlocks;
                $candidateItems = $seenItems;
                CareerContentV3Contract::assertBlock($block, $candidateBlocks, $candidateItems);
                $seenBlocks = $candidateBlocks;
                $seenItems = $candidateItems;
                $content['blocks'][] = $block;
            } catch (Throwable) {
                $id = is_array($block) && is_string($block['id'] ?? null)
                    ? $block['id'] : 'block-'.($index + 1);
                $isolated[] = $id;
            }
        }

        return ['content' => $content, 'isolated_block_ids' => $isolated];
    }

    public function forgetLoadedAuthority(): void
    {
        $this->indexes = [];
        $this->pages = [];
        $this->subjectNames = [];
        $this->publicBodies = [];
    }

    public function forgetLoadedPages(): void
    {
        $this->pages = [];
        $this->subjectNames = [];
    }

    private function locale(string $locale): string
    {
        $normalized = strtolower(trim($locale));
        if ($normalized === 'en') {
            return 'en';
        }
        if (in_array($normalized, ['zh', 'zh-cn'], true)) {
            return 'zh-CN';
        }
        if ($normalized === 'zh-tw') {
            return 'zh-TW';
        }

        throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_LOCALE_INVALID');
    }

    /** @param array<string,mixed> $page */
    private function isPlaceholder(array $page): bool
    {
        return ($page['content_state'] ?? null) === 'legacy'
            && ($page['blocks'] ?? null) === [];
    }

    /** @param array<string,mixed> $surface @return array<string,mixed> */
    private function blankCompatibilityBody(array $surface, string $locale): array
    {
        $surface['page'] = ['locale' => $locale, 'content' => []];
        $surface['component_order'] = [];
        $surface['sources'] = [];
        $surface['structured_data_from_visible_content'] = [];
        $surface['implementation_contract'] = [];
        unset($surface['presentation_v1'], $surface['presentation_v2']);

        return $surface;
    }
}
