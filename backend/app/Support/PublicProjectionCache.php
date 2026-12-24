<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Career\PublicProjectionMigration;
use App\Services\Ops\CacheLifecycleAlerts;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/** Routes only declared public projections; queue, locks and unknown keys stay put. */
final class PublicProjectionCache
{
    public static function selected(string $key): bool
    {
        if (preg_match('~^seo:sitemap-source:(?:v2:(?:fresh|stale)|warm-fingerprint:v2):release:[a-f0-9]{64}$~D', $key) === 1) {
            return true;
        }
        if (preg_match('~^career:page:career\.detail\.page\.v1:[a-z0-9-]+:(?:en|zh-CN):[a-f0-9]{64}$~D', $key) === 1) {
            return true;
        }
        if (in_array($key, ['seo:sitemap-source:v1:fresh', 'seo:sitemap-source:v1:stale', 'seo:sitemap-source:warm-fingerprint:v1',
            'seo:sitemap-source:v2:fresh', 'seo:sitemap-source:v2:stale', 'seo:sitemap-source:warm-fingerprint:v2',
            'career:public-authority:dataset-hub:v4', 'career:public-authority:dataset-method:v4',
            'career:public-authority:launch-governance-closure:v1', 'career:public-authority:warm-fingerprint:v1'], true)) {
            return true;
        }

        return preg_match('~^career:public-authority:(?:'
            .'job-detail:v1:[a-z0-9-]+:(?:en|zh-CN)'
            .'|job-detail:v3:[a-z0-9-]+:(?:en|zh-CN):(?:active|lkg|negative|(?:versions|exposure-projections|pins):[^:]+)'
            .'|job-index:v2:(?:en|zh-CN):(?:public|with-non-indexable)'
            .'|job-index:v3:(?:en|zh-CN):(?:public|with-non-indexable):(?:active|lkg|activated-at|(?:versions|pins):[^:]+)'
            .'|directory-read-model:v1:(?:en|zh-CN)'
            .'|directory-read-model:v2:(?:en|zh-CN):(?:active|lkg|activated-at|last-rebuild-ms|(?:versions|pins):[^:]+)'
            .'|first-wave-next-step:v1:[a-z0-9-]+:(?:en|zh-CN):(?:active|lkg|negative)'
            .')$~D', $key) === 1;
    }

    public static function pointerBase(string $key): ?string
    {
        return preg_match('~^(career:public-authority:(?:job-detail:v3:[a-z0-9-]+:(?:en|zh-CN)'
            .'|job-index:v3:(?:en|zh-CN):(?:public|with-non-indexable)'
            .'|directory-read-model:v2:(?:en|zh-CN))):(?:active|lkg)$~D', $key, $match) === 1 ? $match[1] : null;
    }

    public static function statePath(): string
    {
        return storage_path('app/ops/cache-lifecycle/public_projection.json');
    }

    public static function state(): array
    {
        $path = self::statePath();
        if (! is_file($path)) {
            if (config('public_projection_cache.phase') === 'activate') {
                throw new \RuntimeException('Public projection migration state unavailable.');
            }

            return ['version' => 1, 'mode' => 'legacy'];
        }
        $state = json_decode((string) file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($state) || ($state['version'] ?? null) !== 1
            || ! in_array($state['mode'] ?? null, ['legacy', 'mirror', 'primary', 'isolated'], true)) {
            throw new \RuntimeException('Public projection migration state invalid.');
        }

        return $state;
    }

    /** Called under the shared mutation lock by the migration command. */
    public static function writeState(array $state): void
    {
        $path = self::statePath();
        File::ensureDirectoryExists(dirname($path), 0770);
        $temporary = $path.'.tmp';
        if (file_put_contents($temporary, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
            throw new \RuntimeException('Public projection state write failed.');
        }
        clearstatcache(true, $temporary);
        if ((fileperms($temporary) & 0777) !== 0660) {
            chmod($temporary, 0660);
        }
        if (! rename($temporary, $path)) {
            throw new \RuntimeException('Public projection state activation failed.');
        }
    }

    public static function store(?string $name = null): Repository
    {
        if ($name !== null) {
            return Cache::store($name);
        }

        return Cache::store(in_array(self::state()['mode'], ['primary', 'isolated'], true) ? 'public_projection' : null);
    }

    /** Immutable release workers must not overwrite another release's sitemap. */
    public static function physicalKey(string $key): string
    {
        if (! in_array($key, ['seo:sitemap-source:v2:fresh', 'seo:sitemap-source:v2:stale',
            'seo:sitemap-source:v2:lock', 'seo:sitemap-source:warm-fingerprint:v2'], true)) {
            return $key;
        }
        $root = realpath(base_path());
        if (! is_string($root) || ! is_dir($root)) {
            throw new \RuntimeException('Sitemap release root is unavailable.');
        }

        return $key.':release:'.hash('sha256', $root);
    }

    /** @param list<string> $keys @return array<string,mixed> */
    public static function many(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        if (array_filter($keys, static fn (string $key): bool => ! self::selected($key)) !== []) {
            throw new \LogicException('Mixed public projection cache batch is unsupported.');
        }

        $physical = array_map(self::physicalKey(...), $keys);
        $values = self::state()['mode'] === 'legacy'
            ? Cache::many($physical)
            : self::store()->many($physical);

        return array_combine($keys, array_map(static fn (string $key): mixed => $values[$key] ?? null, $physical));
    }

    private static int $lockDepth = 0;

    /** Find legacy TTLs in both serving and mirrored Career page stores without changing them.
     * @param  list<string>  $keys
     * @return array<string, true>
     */
    public static function expiringCareerPageKeys(array $keys): array
    {
        foreach ($keys as $key) {
            if (preg_match('~^career:page:career\.detail\.page\.v1:[a-z0-9-]+:(?:en|zh-CN):[a-f0-9]{64}$~D', $key) !== 1) {
                throw new \LogicException('Only content-addressed Career pages may be retained.');
            }
        }
        if ($keys === []) {
            return [];
        }
        $mode = self::state()['mode'];
        $repositories = [self::store()];
        if (in_array($mode, ['mirror', 'primary'], true)) {
            $repositories[] = Cache::store($mode === 'mirror' ? 'public_projection' : null);
        }
        $expiring = [];
        foreach ($repositories as $repository) {
            $store = $repository->getStore();
            if (! $store instanceof RedisStore) {
                continue; // Local array/file stores are not deployed Redis projections.
            }
            $ttls = $store->connection()->pipeline(function ($pipeline) use ($store, $keys): void {
                foreach ($keys as $key) {
                    $pipeline->pttl($store->getPrefix().$key);
                }
            });
            if (! is_array($ttls) || count($ttls) !== count($keys)) {
                throw new \RuntimeException('Career page expiry snapshot incomplete.');
            }
            foreach ($keys as $index => $key) {
                if (! is_int($ttls[$index]) || $ttls[$index] < -2) {
                    throw new \RuntimeException('Career page expiry snapshot invalid.');
                }
                if ($ttls[$index] >= 0) {
                    $expiring[$key] = true;
                }
            }
        }

        return $expiring;
    }

    public static function mutation(callable $operation, bool $force = false): mixed
    {
        if (self::$lockDepth > 0) {
            return $operation();
        }
        $path = dirname(self::statePath()).'/public_projection.lock';
        File::ensureDirectoryExists(dirname($path), 0770);
        $lease = fopen($path, 'c');
        if ($lease === false) {
            throw new \RuntimeException('Public projection mutation lock unavailable.');
        }
        clearstatcache(true, $path);
        if ((fileperms($path) & 0777) !== 0660) {
            chmod($path, 0660);
        }
        $deadline = microtime(true) + 10;
        try {
            while (! flock($lease, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException('Public projection mutation lock timed out.');
                }
                usleep(10000);
            }
            self::$lockDepth++;
            try {
                return $operation();
            } finally {
                self::$lockDepth--;
            }
        } finally {
            flock($lease, LOCK_UN);
            fclose($lease);
        }
    }

    public static function changed(bool $dirty = false): void
    {
        $state = self::state();
        if ($state['mode'] !== 'legacy') {
            self::writeState([...$state, 'epoch' => (int) ($state['epoch'] ?? 0) + 1,
                'mirror_dirty' => $dirty || ($state['mirror_dirty'] ?? false)]);
        }
    }

    public static function __callStatic(string $method, array $arguments): mixed
    {
        $key = $arguments[0] ?? null;
        if (is_string($key)) {
            $arguments[0] = self::physicalKey($key);
        }
        if ($method === 'lock' || ! is_string($key) || ! self::selected($key)) {
            return Cache::$method(...$arguments);
        }
        if (in_array($method, ['get', 'has', 'missing'], true)) {
            if (self::state()['mode'] === 'legacy') {
                return Cache::$method(...$arguments);
            }
            try {
                $store = self::store();
                $value = $store->$method(...$arguments);
                if ($method === 'get' && $value === null && preg_match('/^career:public-authority:job-index:v3:(en|zh-CN):public:active$/D', $key)) {
                    app(CacheLifecycleAlerts::class)->observe('projection_integrity', false, true);
                }
                if ($method === 'get' && $value === null && preg_match('/^(career:public-authority:.*):versions:([^:]+)$/D', $key, $version)
                    && ($store->get($version[1].':active') === $version[2] || $store->get($version[1].':lkg') === $version[2])) {
                    app(CacheLifecycleAlerts::class)->observe('projection_integrity', false, true);
                }

                return $value;
            } catch (\Throwable $error) {
                app(CacheLifecycleAlerts::class)->observe('projection_integrity', false, true);
                throw $error;
            }
        }
        if (! in_array($method, ['put', 'forever', 'forget', 'add'], true)) {
            throw new \LogicException('Unsupported public projection cache operation.');
        }

        return self::mutation(function () use ($method, $arguments): mixed {
            $state = self::state();
            $mode = $state['mode'];
            if ($mode === 'legacy') {
                return Cache::$method(...$arguments);
            }
            if ($method !== 'forget') {
                PublicProjectionMigration::headroom();
            }
            if ($mode === 'isolated') {
                return self::store()->$method(...$arguments);
            }
            $primary = self::store();
            $secondary = Cache::store($mode === 'mirror' ? 'public_projection' : null);
            if ($method === 'add' && $primary->has($arguments[0])) {
                return false;
            }
            $writeMethod = $method === 'add' ? 'put' : $method;
            try {
                // Write the unread secondary first. Its failure must not alter the
                // serving copy. Any partial mirror blocks migration verification.
                if ($method === 'forget') {
                    // Withdrawal affects the serving copy immediately, even if the mirror is down.
                    $result = $primary->forget(...$arguments);
                    $secondary->forget(...$arguments);
                    self::changed();

                    return $result;
                }
                $secondaryResult = $secondary->$writeMethod(...$arguments);
                if ($writeMethod !== 'forget' && $secondaryResult !== true) {
                    throw new \RuntimeException('Public projection mirror write failed.');
                }
                $result = $primary->$method(...$arguments);
                if ($method !== 'forget' && $result !== true) {
                    throw new \RuntimeException('Public projection primary write failed.');
                }

                self::changed();

                return $result;
            } catch (\Throwable $error) {
                self::changed(true);
                app(CacheLifecycleAlerts::class)->observe('redis_capacity', false, true);
                throw $error;
            }
        });
    }
}
