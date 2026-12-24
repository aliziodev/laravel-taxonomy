<?php

namespace Aliziodev\LaravelTaxonomy;

use Aliziodev\LaravelTaxonomy\Concerns\NormalizesTaxonomyType;
use Aliziodev\LaravelTaxonomy\Concerns\ResolvesTaxonomyModel;
use Aliziodev\LaravelTaxonomy\Enums\TaxonomyType;
use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;

/**
 * TaxonomyManager provides a centralized way to manage taxonomies.
 *
 * This class offers methods for creating, retrieving, and manipulating taxonomies,
 * with built-in caching for improved performance.
 */
class TaxonomyManager
{
    use NormalizesTaxonomyType;
    use ResolvesTaxonomyModel;

    /**
     * Runtime resolver used to namespace cache keys per tenant/context.
     *
     * @var (callable(): (string|int|null))|null
     */
    protected static $cacheScopeResolver = null;

    /**
     * Namespace every cache key this package writes with an application supplied
     * scope, so that isolated contexts (tenants, workspaces, locales) never read
     * each other's cached taxonomy trees.
     *
     * Register this from a service provider:
     *
     *     TaxonomyManager::resolveCacheScopeUsing(fn () => tenant()?->getKey());
     *
     * Pass null to restore the unscoped, global behaviour.
     *
     * @param  (callable(): (string|int|null))|null  $resolver
     */
    public static function resolveCacheScopeUsing(?callable $resolver): void
    {
        static::$cacheScopeResolver = $resolver;
    }

    /**
     * Resolve the current cache scope, if any.
     *
     * Falls back to `taxonomy.cache.scope`, which may hold the class name of an
     * invokable resolved through the container. A class name is used rather than
     * a closure so the config stays compatible with `php artisan config:cache`.
     */
    protected function cacheScope(): ?string
    {
        $resolver = static::$cacheScopeResolver;

        if ($resolver === null) {
            /** @var class-string|null $configured */
            $configured = config('taxonomy.cache.scope');

            if ($configured === null) {
                return null;
            }

            $resolver = app($configured);
        }

        $scope = $resolver();

        return ($scope === null || $scope === '') ? null : (string) $scope;
    }

    /**
     * Build a cache key, inserting the current scope only when one is active.
     *
     * When no scope is registered the key is byte-identical to the keys used by
     * previous releases, so upgrading never orphans a warm cache.
     */
    protected function cacheKey(string $key): string
    {
        $scope = $this->cacheScope();

        return $scope === null ? $key : "taxonomy_scope_{$scope}_{$key}";
    }

    /**
     * Resolve the cache store that holds the trees and their version keys.
     *
     * Every cache call goes through here: reads and invalidation only work when
     * they share a store. An unset or empty `taxonomy.cache.store` means the
     * application's default store.
     */
    protected function cacheStore(): Repository
    {
        return Cache::store(config('taxonomy.cache.store') ?: null);
    }

    /**
     * Resolve the cache lifetime for tree lookups.
     *
     * Defaults to the historical 24 hours when `taxonomy.cache.ttl` is unset.
     */
    protected function cacheTtl(): \DateTimeInterface
    {
        $ttl = config('taxonomy.cache.ttl');

        return now()->addSeconds(is_numeric($ttl) ? (int) $ttl : 86400);
    }

    /**
     * Create a new taxonomy.
     *
     * @param  array<string, mixed>  $attributes  The attributes for the new taxonomy
     * @return Taxonomy The created taxonomy
     */
    public function create(array $attributes): Taxonomy
    {
        $modelClass = $this->getModelClass();

        return $modelClass::create($attributes);
    }

    /**
     * Create a new taxonomy or update if it already exists.
     *
     * @param  array<string, mixed>  $attributes  The attributes for the new taxonomy
     */
    public function createOrUpdate(array $attributes): Taxonomy
    {
        $modelClass = $this->getModelClass();

        return $modelClass::createOrUpdate($attributes);
    }

    /**
     * Insert many taxonomies in a single pass.
     *
     * Two orders of magnitude fewer queries than looping over create(), at the
     * cost of not firing model events. See Taxonomy::bulkCreate().
     *
     * @param  iterable<int, array<string, mixed>>  $rows
     * @return int Number of rows inserted
     */
    public function bulkCreate(iterable $rows, int $chunkSize = 1000): int
    {
        $modelClass = $this->getModelClass();

        return $modelClass::bulkCreate($rows, $chunkSize);
    }

    /**
     * Find a taxonomy by its slug.
     */
    public function findBySlug(string $slug, string|\BackedEnum|null $type = null): ?Taxonomy
    {
        $modelClass = $this->getModelClass();

        return $modelClass::findBySlug($slug, $type);
    }

    /**
     * Get a nested tree representation of the taxonomy hierarchy.
     *
     * This method returns a hierarchical tree of taxonomies with parent-child relationships.
     * Results are cached for 24 hours for improved performance.
     *
     * @param  string|\BackedEnum|null  $type  The taxonomy type to filter by (optional)
     * @param  int|null  $parentId  The parent ID to start the tree from (null for root level)
     * @return Collection<int, Taxonomy> The hierarchical collection of taxonomies
     */
    public function tree(string|\BackedEnum|null $type = null, ?int $parentId = null): Collection
    {
        $typeValue = static::normalizeTaxonomyType($type);
        $normalizedType = $typeValue ?? 'all';
        $versionKey = $this->getCacheVersionKey($normalizedType);
        $version = (int) $this->cacheStore()->get($versionKey, 1);
        $cacheKey = $this->cacheKey("taxonomy_tree_{$normalizedType}_{$parentId}_v{$version}");

        return $this->cacheStore()->remember($cacheKey, $this->cacheTtl(), function () use ($type, $parentId) {
            $modelClass = $this->getModelClass();

            return $modelClass::tree($type, $parentId);
        });
    }

    /**
     * Get a flat tree representation of the taxonomy hierarchy.
     *
     * This method returns a flat list of taxonomies with depth information.
     * Results are cached for 24 hours for improved performance.
     *
     * @param  string|\BackedEnum|null  $type  The taxonomy type to filter by (optional)
     * @param  int|null  $parentId  The parent ID to start the tree from (null for root level)
     * @param  int  $depth  The current depth level (used internally for recursion)
     * @return Collection<int, Taxonomy> The flat collection of taxonomies with depth information
     */
    public function flatTree(string|\BackedEnum|null $type = null, ?int $parentId = null, int $depth = 0): Collection
    {
        $typeValue = static::normalizeTaxonomyType($type);
        $normalizedType = $typeValue ?? 'all';
        $versionKey = $this->getCacheVersionKey($normalizedType);
        $version = (int) $this->cacheStore()->get($versionKey, 1);
        $cacheKey = $this->cacheKey("taxonomy_flat_tree_{$normalizedType}_{$parentId}_{$depth}_v{$version}");

        return $this->cacheStore()->remember($cacheKey, $this->cacheTtl(), function () use ($type, $parentId, $depth) {
            $modelClass = $this->getModelClass();

            return $modelClass::flatTree($type, $parentId, $depth);
        });
    }

    /**
     * Get all available taxonomy types.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public function getTypes(): \Illuminate\Support\Collection
    {
        /** @var array<int, string> $typesArray */
        $typesArray = config('taxonomy.types', TaxonomyType::values());

        return collect($typesArray);
    }

    /**
     * Get nested tree using nested set (more efficient).
     *
     * @return Collection<int, Taxonomy>
     */
    public function getNestedTree(string|\BackedEnum|null $type = null): Collection
    {
        $typeValue = static::normalizeTaxonomyType($type);
        $cacheKey = $this->cacheKey($this->nestedTreeKey($typeValue));

        return $this->cacheStore()->remember($cacheKey, $this->cacheTtl(), function () use ($type) {
            $modelClass = $this->getModelClass();

            return $modelClass::getNestedTree($type);
        });
    }

    /**
     * Rebuild nested set for a specific type.
     */
    public function rebuildNestedSet(string|\BackedEnum $type): void
    {
        $typeValue = static::normalizeTaxonomyType($type);
        $modelClass = $this->getModelClass();
        $modelClass::rebuildNestedSet($typeValue);

        // Clear related caches
        $this->clearCacheForTypeInternal($typeValue);
    }

    /**
     * Move taxonomy to a new parent.
     */
    public function moveToParent(int $taxonomyId, ?int $parentId): bool
    {
        $modelClass = $this->getModelClass();
        $taxonomy = $modelClass::find($taxonomyId);
        if (! $taxonomy) {
            return false;
        }

        // Validate parent exists if parentId is provided
        if ($parentId !== null && ! $modelClass::find($parentId)) {
            return false;
        }

        $taxonomy->moveToParent($parentId);

        // Clear related caches
        $this->clearCacheForTypeInternal($taxonomy->type);

        return true;
    }

    /**
     * Get all descendants of a taxonomy.
     *
     * @return Collection<int, Taxonomy>
     */
    public function getDescendants(int $taxonomyId): Collection
    {
        $modelClass = $this->getModelClass();
        $taxonomy = $modelClass::find($taxonomyId);
        if (! $taxonomy) {
            return new Collection;
        }

        return $taxonomy->getDescendants();
    }

    /**
     * Get all ancestors of a taxonomy.
     *
     * @return Collection<int, Taxonomy>
     */
    public function getAncestors(int $taxonomyId): Collection
    {
        $modelClass = $this->getModelClass();
        $taxonomy = $modelClass::find($taxonomyId);
        if (! $taxonomy) {
            return new Collection;
        }

        return $taxonomy->getAncestors();
    }

    /**
     * Clear cache for a specific type (public method).
     */
    public function clearCacheForType(string|\BackedEnum $type): void
    {
        $typeValue = static::normalizeTaxonomyType($type);
        $this->clearCacheForTypeInternal($typeValue);
    }

    /**
     * Clear cache for a specific type (internal method).
     */
    protected function clearCacheForTypeInternal(string $type): void
    {
        $this->bumpCacheVersion($this->getCacheVersionKey($type));
        $this->bumpCacheVersion($this->getCacheVersionKey('all'));

        $this->cacheStore()->forget($this->cacheKey($this->nestedTreeKey($type)));

        // getNestedTree(null) caches every type under a single key. Without this
        // it survived any single-type invalidation and served a stale tree for
        // the full TTL.
        $this->cacheStore()->forget($this->cacheKey($this->nestedTreeKey(null)));
    }

    /**
     * Build the nested-tree cache key for a type (null means "all types").
     */
    protected function nestedTreeKey(?string $type): string
    {
        return "taxonomy_nested_tree_{$type}";
    }

    /**
     * Get cache version key for a type or global.
     */
    protected function getCacheVersionKey(string $normalizedType): string
    {
        // Scoped as well, otherwise one tenant's write would invalidate every
        // other tenant's warm cache.
        return $this->cacheKey("taxonomy_cache_version_{$normalizedType}");
    }

    /**
     * Increment cache version stored forever to invalidate prior entries.
     *
     * A missing key counts as version 1, exactly as the readers treat it, so the
     * first write after the store is emptied moves on to version 2.
     */
    protected function bumpCacheVersion(string $versionKey): void
    {
        $this->cacheStore()->forever($versionKey, (int) $this->cacheStore()->get($versionKey, 1) + 1);
    }

    /**
     * Check if a taxonomy with the given slug exists.
     */
    public function exists(string $slug, string|\BackedEnum|null $type = null): bool
    {
        $modelClass = $this->getModelClass();

        return $modelClass::where('slug', $slug)
            ->when($type, function ($query) use ($type) {
                $typeValue = static::normalizeTaxonomyType($type);

                return $query->where('type', $typeValue);
            })
            ->exists();
    }

    /**
     * Find a taxonomy by its ID.
     */
    public function find(int $id): ?Taxonomy
    {
        $modelClass = $this->getModelClass();

        return $modelClass::find($id);
    }

    /**
     * Find multiple taxonomies by their IDs.
     *
     * @param  array<int, int>  $ids  The taxonomy IDs
     * @param  int|null  $perPage  Number of items per page (null for no pagination)
     * @param  int  $page  The page number
     * @return Collection<int, Taxonomy>|LengthAwarePaginator<int, Taxonomy> Collection of taxonomies or paginator
     */
    public function findMany(array $ids, ?int $perPage = null, int $page = 1): Collection|LengthAwarePaginator
    {
        $modelClass = $this->getModelClass();
        $query = $modelClass::whereIn('id', $ids);

        if ($perPage) {
            return $query->paginate($perPage, ['*'], 'page', $page);
        }

        return $query->get();
    }

    /**
     * Find taxonomies by type.
     *
     * @param  string|\BackedEnum  $type  The taxonomy type
     * @param  int|null  $perPage  Number of items per page (null for no pagination)
     * @param  int  $page  The page number
     * @return Collection<int, Taxonomy>|LengthAwarePaginator<int, Taxonomy> Collection of taxonomies or paginator
     */
    public function findByType(string|\BackedEnum $type, ?int $perPage = null, int $page = 1): Collection|LengthAwarePaginator
    {
        $modelClass = $this->getModelClass();
        $query = $modelClass::type($type)->ordered();

        if ($perPage) {
            return $query->paginate($perPage, ['*'], 'page', $page);
        }

        return $query->get();
    }

    /**
     * Find taxonomies by parent ID.
     *
     * @param  int|null  $parentId  The parent ID (null for root level)
     * @param  int|null  $perPage  Number of items per page (null for no pagination)
     * @param  int  $page  The page number
     * @return Collection<int, Taxonomy>|LengthAwarePaginator<int, Taxonomy> Collection of taxonomies or paginator
     */
    public function findByParent(?int $parentId = null, ?int $perPage = null, int $page = 1): Collection|LengthAwarePaginator
    {
        $modelClass = $this->getModelClass();
        $query = $modelClass::where('parent_id', $parentId)->ordered();

        if ($perPage) {
            return $query->paginate($perPage, ['*'], 'page', $page);
        }

        return $query->get();
    }

    /**
     * Search for taxonomies by name or description.
     *
     * @param  string  $term  The search term
     * @param  string|\BackedEnum|null  $type  The taxonomy type to filter by (optional)
     * @param  int|null  $perPage  Number of items per page (null for no pagination)
     * @param  int  $page  The page number
     * @return Collection<int, Taxonomy>|LengthAwarePaginator<int, Taxonomy> Collection of taxonomies or paginator
     */
    public function search(string $term, string|\BackedEnum|null $type = null, ?int $perPage = null, int $page = 1): Collection|LengthAwarePaginator
    {
        $modelClass = $this->getModelClass();
        $query = $modelClass::query()
            ->where(function ($query) use ($term) {
                $query->where('name', 'like', "%{$term}%")
                    ->orWhere('description', 'like', "%{$term}%");
            })
            ->when($type, function ($query) use ($type) {
                $typeValue = static::normalizeTaxonomyType($type);

                return $query->where('type', $typeValue);
            })
            ->ordered();

        if ($perPage) {
            return $query->paginate($perPage, ['*'], 'page', $page);
        }

        return $query->get();
    }
}
