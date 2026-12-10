<?php

declare(strict_types=1);

namespace App\Domain\Career\Display;

use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class CareerContentV3AuthorityPackage
{
    public const CONTRACT_VERSION = 'career.content_v3_current.manifest.v1';

    public const SCHEMA_VERSION = 'career.detail.content.v3';

    public const COMPILER_VERSION = 'career.content_v3.per_page.compiler.v1';

    public const CANONICAL_SLUG_SET_SHA256 = '19a7e22cd0c854276efb3f9d15927bd034e7b2ecd6917fbe841e9dd0632fc988';

    public function __construct(
        private readonly int $expectedCareers = CareerCurrentAuthorityPackage::EXPECTED_CAREERS,
        private readonly int $expectedLocalePages = CareerCurrentAuthorityPackage::EXPECTED_LOCALE_PAGES,
        private readonly ?int $expectedEnhancedLocalePages = null,
        private readonly string $expectedSlugSetSha256 = self::CANONICAL_SLUG_SET_SHA256,
    ) {}

    /**
     * @return array{
     *   manifest:array<string,mixed>,
     *   pages:array<string,array<string,array<string,mixed>>>,
     *   slugs:list<string>,
     *   summary:array<string,mixed>
     * }
     */
    public function load(string $backendRoot): array
    {
        $root = rtrim($backendRoot, '/').'/'.CareerCurrentAuthorityPackage::RELATIVE_PATH;

        return $this->loadRoot($root);
    }

    /**
     * Validate the complete root contract and declared inventory without retaining all page bodies.
     *
     * @return array{root:string,manifest:array<string,mixed>,entries:array<string,array<string,array<string,mixed>>>,slugs:list<string>}
     */
    public function manifestIndex(string $backendRoot): array
    {
        return $this->buildManifestIndex($backendRoot, true);
    }

    /** Keep the manifest binding and validate only the file read by the request. */
    public function pageRequestIndex(string $backendRoot): array
    {
        return $this->buildManifestIndex($backendRoot, false);
    }

    private function buildManifestIndex(string $backendRoot, bool $inspectInventory): array
    {
        $root = rtrim($backendRoot, '/').'/'.CareerCurrentAuthorityPackage::RELATIVE_PATH;
        $resolvedRoot = realpath($root);
        if (! is_string($resolvedRoot) || ! is_dir($resolvedRoot) || is_link($root)) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_ROOT_INVALID');
        }
        $manifest = $this->readObject($resolvedRoot.'/manifest.json', 'CURRENT_CONTENT_V3_MANIFEST_INVALID');
        $this->assertManifest($manifest);
        $declaredPaths = ['manifest.json' => true];
        $entries = [];
        $localePages = [];
        $semanticHashes = [];
        foreach ($manifest['files'] as $entry) {
            $this->assertFileEntry($entry);
            $slug = $entry['canonical_slug'];
            $locale = $entry['locale'];
            $path = $entry['path'];
            $identity = $slug.'|'.$locale;
            if (isset($declaredPaths[$path]) || isset($localePages[$identity])) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_DUPLICATE_BINDING');
            }
            if ($inspectInventory) {
                $this->checkedPagePath($resolvedRoot, $path);
            }
            $declaredPaths[$path] = true;
            $localePages[$identity] = true;
            $entries[$slug][$locale] = $entry;
            $semanticHashes[] = $entry['source_content_sha256'];
        }
        if ($inspectInventory) {
            $this->assertInventory($resolvedRoot, $declaredPaths);
        }
        ksort($entries, SORT_STRING);
        $slugs = array_keys($entries);
        foreach ($entries as $localized) {
            if (array_keys($localized) !== $manifest['locales']) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_LOCALE_PAIR_INVALID');
            }
        }
        $localePageSet = array_keys($localePages);
        sort($localePageSet, SORT_STRING);
        if (count($slugs) !== $this->expectedCareers
            || count($localePageSet) !== $manifest['coverage']['locale_pages']
            || ! hash_equals($manifest['set_hashes']['slug_set_sha256'], CareerCurrentAuthorityPackage::hashValue($slugs))
            || ! hash_equals($this->expectedSlugSetSha256, $manifest['set_hashes']['slug_set_sha256'])
            || ! hash_equals($manifest['set_hashes']['locale_page_set_sha256'], CareerCurrentAuthorityPackage::hashValue($localePageSet))
            || ! hash_equals($manifest['set_hashes']['source_semantic_aggregate_sha256'], CareerCurrentAuthorityPackage::hashValue($semanticHashes))) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_COVERAGE_INVALID');
        }
        $aggregateProjection = array_intersect_key($manifest, array_flip([
            'authority_path', 'compiler_version', 'contract_version', 'coverage', 'files', 'locales',
            'schema_version', 'set_hashes', 'source_registry_sha256', 'identity_aliases', 'identity_scopes',
        ]));
        if (! hash_equals($manifest['aggregate_sha256'], CareerCurrentAuthorityPackage::hashValue($aggregateProjection))) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_AGGREGATE_MISMATCH');
        }

        $this->assertIdentityAliases($manifest, $entries, $resolvedRoot);
        $this->validateIdentityScopes($manifest);

        return ['root' => $resolvedRoot, 'manifest' => $manifest, 'entries' => $entries, 'slugs' => $slugs];
    }

    public function checkedPagePath(string $root, string $relativePath): string
    {
        $absolute = $root.'/'.$relativePath;
        $real = realpath($absolute);
        if (! is_file($absolute) || is_link($absolute)) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_FILE_MISSING');
        }
        if (! is_string($real) || $real !== $absolute || ! str_starts_with($real, $root.'/')) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_PATH_TRAVERSAL');
        }

        return $absolute;
    }

    /** @param array{root:string,entries:array<string,array<string,array<string,mixed>>>} $index @return array<string,mixed> */
    public function pageFromIndex(array $index, string $slug, string $locale): array
    {
        $page = $this->readBoundPage($index, $slug, $locale, true);
        CareerContentV3Contract::assert($page);
        $this->assertBodyQualification($index['entries'][$slug][$locale], $page);
        (new CareerContentV3FactResolver)->resolve($page);

        return $page;
    }

    /**
     * Validate the immutable file envelope while leaving block isolation to the canonical reader.
     *
     * @param  array{root:string,entries:array<string,array<string,array<string,mixed>>>}  $index
     * @return array<string,mixed>
     */
    public function pageFromIndexForRuntime(array $index, string $slug, string $locale): array
    {
        return $this->readBoundPage($index, $slug, $locale, false);
    }

    private function readBoundPage(array $index, string $slug, string $locale, bool $requireCanonicalFormatting): array
    {
        $entry = $index['entries'][$slug][$locale] ?? null;
        if (! is_array($entry)) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_PAGE_MISSING');
        }
        $absolute = $this->checkedPagePath($index['root'], $entry['path']);
        $bytes = file_get_contents($absolute);
        if (! is_string($bytes)
            || strlen($bytes) !== $entry['bytes']
            || ! hash_equals($entry['sha256'], hash('sha256', $bytes))) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_FILE_HASH_MISMATCH');
        }
        // Runtime already matched the exact bytes to the validated manifest.
        // Publication still verifies the deterministic source formatting.
        $page = $requireCanonicalFormatting
            ? $this->decodeCanonicalPretty($bytes)
            : $this->decodePageObject($bytes);
        if (($page['locale'] ?? null) !== $locale
            || data_get($page, 'subject.canonical_slug') !== $slug
            || ! hash_equals((string) $entry['source_content_sha256'], (string) $page['source_content_sha256'])) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_FILE_IDENTITY_MISMATCH');
        }

        return $page;
    }

    /**
     * @return array{
     *   manifest:array<string,mixed>,
     *   pages:array<string,array<string,array<string,mixed>>>,
     *   slugs:list<string>,
     *   summary:array<string,mixed>
     * }
     */
    public function loadRoot(string $root): array
    {
        $resolvedRoot = realpath($root);
        if (! is_string($resolvedRoot) || ! is_dir($resolvedRoot) || is_link($root)) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_ROOT_INVALID');
        }
        $root = $resolvedRoot;
        $manifest = $this->readObject($root.'/manifest.json', 'CURRENT_CONTENT_V3_MANIFEST_INVALID');
        $this->assertManifest($manifest);

        $declaredPaths = ['manifest.json' => true];
        $pages = [];
        $slugs = [];
        $localePages = [];
        $fileProjection = [];
        $semanticHashes = [];
        $enhanced = 0;
        $legacy = 0;
        $blockCount = 0;
        $itemCount = 0;

        foreach ($manifest['files'] as $entry) {
            $this->assertFileEntry($entry);
            $slug = $entry['canonical_slug'];
            $locale = $entry['locale'];
            $path = $entry['path'];
            $identity = $slug.'|'.$locale;
            if (isset($declaredPaths[$path]) || isset($localePages[$identity])) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_DUPLICATE_BINDING');
            }
            $declaredPaths[$path] = true;
            $localePages[$identity] = true;
            $absolute = $root.'/'.$path;
            if (! is_file($absolute) || is_link($absolute)) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_FILE_MISSING');
            }
            $real = realpath($absolute);
            $realRoot = realpath($root);
            if (! is_string($real) || ! is_string($realRoot) || ! str_starts_with($real, $realRoot.'/')) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_PATH_TRAVERSAL');
            }
            $bytes = file_get_contents($real);
            if (! is_string($bytes)
                || strlen($bytes) !== $entry['bytes']
                || ! hash_equals($entry['sha256'], hash('sha256', $bytes))) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_FILE_HASH_MISMATCH');
            }
            $page = $this->decodeCanonicalPretty($bytes);
            CareerContentV3Contract::assert($page);
            $this->assertBodyQualification($entry, $page);
            (new CareerContentV3FactResolver)->resolve($page);
            if (($page['locale'] ?? null) !== $locale
                || data_get($page, 'subject.canonical_slug') !== $slug
                || ! hash_equals((string) $entry['source_content_sha256'], (string) $page['source_content_sha256'])) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_FILE_IDENTITY_MISMATCH');
            }
            if (isset($pages[$slug][$locale])) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_DUPLICATE_BINDING');
            }
            $pages[$slug][$locale] = CareerAuthoringStructure::publicContent($page);
            $slugs[$slug] = true;
            $semanticHashes[] = $page['source_content_sha256'];
            $page['content_state'] === 'enhanced' ? $enhanced++ : $legacy++;
            $blockCount += count($page['blocks']);
            foreach ($page['blocks'] as $block) {
                $itemCount += count($block['items']);
            }
            $fileProjection[] = $entry;
        }

        $this->assertInventory($root, $declaredPaths);
        ksort($pages, SORT_STRING);
        $sortedSlugs = array_keys($pages);
        foreach ($pages as $slug => $localized) {
            if (array_keys($localized) !== $manifest['locales']) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_LOCALE_PAIR_INVALID');
            }
            if (! isset($slugs[$slug])) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_SLUG_SET_INVALID');
            }
        }
        $localePageSet = array_keys($localePages);
        sort($localePageSet, SORT_STRING);
        if ($enhanced !== $manifest['coverage']['enhanced_locale_pages']
            || $legacy !== $manifest['coverage']['legacy_locale_pages']
            || count($sortedSlugs) !== $this->expectedCareers
            || count($localePageSet) !== $manifest['coverage']['locale_pages']
            || ! hash_equals($manifest['set_hashes']['slug_set_sha256'], CareerCurrentAuthorityPackage::hashValue($sortedSlugs))
            || ! hash_equals($this->expectedSlugSetSha256, $manifest['set_hashes']['slug_set_sha256'])
            || ! hash_equals($manifest['set_hashes']['locale_page_set_sha256'], CareerCurrentAuthorityPackage::hashValue($localePageSet))
            || ! hash_equals($manifest['set_hashes']['source_semantic_aggregate_sha256'], CareerCurrentAuthorityPackage::hashValue($semanticHashes))) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_COVERAGE_INVALID');
        }

        $aggregateProjection = array_intersect_key($manifest, array_flip([
            'authority_path', 'compiler_version', 'contract_version', 'coverage', 'files', 'locales',
            'schema_version', 'set_hashes', 'source_registry_sha256', 'identity_aliases', 'identity_scopes',
        ]));
        if (! hash_equals($manifest['aggregate_sha256'], CareerCurrentAuthorityPackage::hashValue($aggregateProjection))) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_AGGREGATE_MISMATCH');
        }

        $this->assertIdentityAliases($manifest, $this->aliasEntries($manifest), $root);
        $this->validateIdentityScopes($manifest);

        return [
            'manifest' => $manifest,
            'pages' => $pages,
            'slugs' => $sortedSlugs,
            'summary' => [
                'aggregate_sha256' => $manifest['aggregate_sha256'],
                'assets_sha256' => $manifest['aggregate_sha256'],
                'career_count' => count($sortedSlugs),
                'stored_identity_count' => count($sortedSlugs),
                'alias_count' => count($manifest['identity_aliases'] ?? []),
                'independent_identity_count' => count($sortedSlugs),
                'file_count' => count($localePageSet),
                'locale_page_count' => count($localePageSet),
                'enhanced_locale_page_count' => $enhanced,
                'legacy_locale_page_count' => $legacy,
                'block_count' => $blockCount,
                'item_count' => $itemCount,
                'manifest_sha256' => hash_file('sha256', $root.'/manifest.json'),
                'source_format' => 'content_v3_per_page',
                'slug_set_sha256' => $manifest['set_hashes']['slug_set_sha256'],
                'locale_page_set_sha256' => $manifest['set_hashes']['locale_page_set_sha256'],
                'versionless_projection_sha256' => $manifest['set_hashes']['source_semantic_aggregate_sha256'],
            ],
        ];
    }

    /** @param array<string,mixed> $manifest */
    private function assertManifest(array $manifest): void
    {
        $locales = $manifest['locales'] ?? null;
        if ($locales !== CareerCurrentAuthorityPackage::LOCALES && $locales !== CareerContentV3Contract::LOCALES) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_MANIFEST_INVALID');
        }
        $localePageCount = $this->expectedLocalePages + ($locales === CareerContentV3Contract::LOCALES ? $this->expectedCareers : 0);
        $enhanced = $manifest['coverage']['enhanced_locale_pages'] ?? null;
        $legacy = $manifest['coverage']['legacy_locale_pages'] ?? null;
        if (! is_int($legacy) || $legacy < 0
            || ! is_int($enhanced) || $enhanced < 0 || $enhanced > $localePageCount
            || ($this->expectedEnhancedLocalePages !== null && $enhanced !== $this->expectedEnhancedLocalePages)) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_MANIFEST_INVALID');
        }
        $keys = array_keys(array_diff_key($manifest, ['identity_aliases' => true, 'identity_scopes' => true]));
        sort($keys, SORT_STRING);
        if ($keys !== [
            'aggregate_sha256', 'authority_path', 'compiler_version', 'contract_version', 'coverage',
            'files', 'locales', 'schema_version', 'set_hashes', 'source_registry_sha256',
        ]
            || ($manifest['contract_version'] ?? null) !== self::CONTRACT_VERSION
            || ($manifest['authority_path'] ?? null) !== 'backend/content_assets/career/current'
            || ($manifest['schema_version'] ?? null) !== self::SCHEMA_VERSION
            || ($manifest['compiler_version'] ?? null) !== self::COMPILER_VERSION
            || ($manifest['coverage'] ?? null) != [
                'slugs' => $this->expectedCareers,
                'locales' => count($locales),
                'locale_pages' => $localePageCount,
                'files' => $localePageCount,
                'enhanced_locale_pages' => $enhanced,
                'legacy_locale_pages' => $localePageCount - $enhanced,
            ]
            || ! is_array($manifest['files'] ?? null)
            || count($manifest['files']) !== $localePageCount
            || ! $this->hash((string) ($manifest['aggregate_sha256'] ?? ''))
            || ! $this->hash((string) ($manifest['source_registry_sha256'] ?? ''))
            || ! is_array($manifest['set_hashes'] ?? null)) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_MANIFEST_INVALID');
        }
        $setKeys = array_keys(array_diff_key($manifest['set_hashes'], array_flip(['legacy_projection_aggregate_sha256', 'legacy_versionless_projection_sha256'])));
        sort($setKeys, SORT_STRING);
        if ($setKeys !== [
            'locale_page_set_sha256', 'slug_set_sha256', 'source_semantic_aggregate_sha256',
        ]) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_MANIFEST_INVALID');
        }
        foreach (array_intersect_key($manifest['set_hashes'], array_flip($setKeys)) as $hash) {
            if (! is_string($hash) || ! $this->hash($hash)) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_MANIFEST_INVALID');
            }
        }
    }

    /** @return array<string,array<string,array<string,mixed>>> */
    private function aliasEntries(array $manifest): array
    {
        $entries = [];
        foreach ($manifest['files'] as $entry) {
            $entries[$entry['canonical_slug']][$entry['locale']] = $entry;
        }

        return $entries;
    }

    /** Validate a candidate mapping before even a dry-run reports success. */
    public function validateIdentityAliases(array $manifest, string $root): void
    {
        $this->assertIdentityAliases($manifest, $this->aliasEntries($manifest), $root);
        $this->validateIdentityScopes($manifest);
    }

    public function validateIdentityScopes(array $manifest): void
    {
        $scopes = array_key_exists('identity_scopes', $manifest) ? $manifest['identity_scopes'] : [];
        if (! is_array($scopes) || ($scopes !== [] && array_is_list($scopes))) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_IDENTITY_SCOPES_INVALID');
        }
        $entries = $this->aliasEntries($manifest);
        foreach ($scopes as $slug => $definition) {
            if (! isset($entries[$slug]) || isset($manifest['identity_aliases'][$slug]) || ! is_array($definition)
                || ! in_array($definition['scope_type'] ?? null, ['exact_official_occupation', 'bounded_official_combination'], true)
                || ! is_array($definition['occupations'] ?? null) || ! array_is_list($definition['occupations'])
                || $definition['occupations'] === [] || count($definition) !== 3
                || preg_match('/\A[0-9a-f]{64}\z/', (string) ($definition['source_route_sha256'] ?? '')) !== 1) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_IDENTITY_SCOPES_INVALID');
            }
            $codes = [];
            foreach ($definition['occupations'] as $occupation) {
                if (! is_array($occupation) || count($occupation) !== 2
                    || ! is_string($occupation['title'] ?? null) || trim($occupation['title']) === ''
                    || preg_match('/\A[0-9]{2}-[0-9]{4}\.[0-9]{2}\z/', (string) ($occupation['code'] ?? '')) !== 1
                    || isset($codes[$occupation['code']])) {
                    throw new CareerCurrentAuthorityPackageFailure('CURRENT_IDENTITY_SCOPES_INVALID');
                }
                $codes[$occupation['code']] = true;
            }
            if (($definition['scope_type'] === 'exact_official_occupation') !== (count($codes) === 1)) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_IDENTITY_SCOPES_INVALID');
            }
        }
    }

    private function assertIdentityAliases(array $manifest, array $entries, string $root): void
    {
        $aliases = array_key_exists('identity_aliases', $manifest) ? $manifest['identity_aliases'] : [];
        if (! is_array($aliases) || ($aliases !== [] && array_is_list($aliases))) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_IDENTITY_ALIASES_INVALID');
        }
        foreach ($aliases as $alias => $target) {
            // Fixed Current slugs are independent careers. Only historical URLs outside
            // the manifest inventory can redirect to one validated Current identity.
            if (! is_string($alias) || ! is_string($target)
                || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $alias) !== 1
                || isset($entries[$alias]) || ! isset($entries[$target]) || isset($aliases[$target])) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_IDENTITY_ALIASES_INVALID');
            }
        }
    }

    private function assertBodyQualification(array $entry, array $page): void
    {
        if (isset($entry['body_qualification'])
            && $entry['body_qualification']['has_public_body'] !== CareerContentV3CanonicalReader::sourceHasPublicBody($page)) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_BODY_QUALIFICATION_MISMATCH');
        }
    }

    private function assertFileEntry(mixed $entry): void
    {
        if (! is_array($entry) || array_is_list($entry)) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_FILE_DECLARATION_INVALID');
        }
        $keys = array_keys(array_diff_key($entry, array_flip(['legacy_projection_sha256', 'legacy_row_sha256', 'body_qualification'])));
        sort($keys, SORT_STRING);
        if ($keys !== [
            'bytes', 'canonical_slug', 'locale',
            'path', 'sha256', 'source_content_sha256',
        ]) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_FILE_DECLARATION_INVALID');
        }
        if (array_key_exists('body_qualification', $entry)) {
            $qualification = $entry['body_qualification'];
            if (! is_array($qualification) || count($qualification) !== 3
                || ($qualification['version'] ?? null) !== CareerContentV3CanonicalReader::BODY_QUALIFICATION_VERSION
                || ($qualification['source_content_sha256'] ?? null) !== ($entry['source_content_sha256'] ?? null)
                || ! is_bool($qualification['has_public_body'] ?? null)) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_BODY_QUALIFICATION_INVALID');
            }
        }
        $slug = $entry['canonical_slug'] ?? null;
        $locale = $entry['locale'] ?? null;
        $path = $entry['path'] ?? null;
        if (! is_string($slug) || preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) !== 1
            || ! in_array($locale, CareerContentV3Contract::LOCALES, true)
            || $path !== 'careers/'.$slug.'/'.$locale.'.json'
            || ! is_int($entry['bytes'] ?? null) || $entry['bytes'] <= 0) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_FILE_DECLARATION_INVALID');
        }
        foreach (['sha256', 'source_content_sha256'] as $key) {
            if (! is_string($entry[$key] ?? null) || ! $this->hash($entry[$key])) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_FILE_DECLARATION_INVALID');
            }
        }
    }

    /** @param array<string,true> $declaredPaths */
    private function assertInventory(string $root, array $declaredPaths): void
    {
        $actual = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $entry) {
            if ($entry->isLink() || ! $entry->isFile()) {
                throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_UNDECLARED_FILE');
            }
            $relative = substr($entry->getPathname(), strlen($root) + 1);
            $actual[$relative] = true;
        }
        ksort($actual, SORT_STRING);
        ksort($declaredPaths, SORT_STRING);
        if ($actual !== $declaredPaths) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_UNDECLARED_FILE');
        }
    }

    /** @return array<string,mixed> */
    private function readObject(string $path, string $safeCode): array
    {
        if (! is_file($path) || is_link($path)) {
            throw new CareerCurrentAuthorityPackageFailure($safeCode);
        }
        try {
            $value = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new CareerCurrentAuthorityPackageFailure($safeCode);
        }
        if (! is_array($value) || array_is_list($value)) {
            throw new CareerCurrentAuthorityPackageFailure($safeCode);
        }

        return $value;
    }

    /** @return array<string,mixed> */
    private function decodeCanonicalPretty(string $bytes): array
    {
        $value = $this->decodePageObject($bytes);
        if (CareerCurrentAuthorityPackage::encodePrettyCanonical($value) !== $bytes) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_JSON_INVALID');
        }

        return $value;
    }

    /** @return array<string,mixed> */
    private function decodePageObject(string $bytes): array
    {
        try {
            $value = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_JSON_INVALID');
        }
        if (! is_array($value) || array_is_list($value)) {
            throw new CareerCurrentAuthorityPackageFailure('CURRENT_CONTENT_V3_JSON_INVALID');
        }

        return $value;
    }

    private function hash(string $value): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }
}
