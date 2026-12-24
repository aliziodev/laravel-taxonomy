<?php

use Aliziodev\LaravelTaxonomy\Enums\TaxonomyType;
use Aliziodev\LaravelTaxonomy\Models\Taxonomy;
use Aliziodev\LaravelTaxonomy\TaxonomyManager;
use Aliziodev\LaravelTaxonomy\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config()->set('cache.stores.default_store', ['driver' => 'array']);
    config()->set('cache.stores.taxonomy_store', ['driver' => 'array']);
    config()->set('cache.default', 'default_store');
});

it('keeps trees and version keys in the configured store only', function () {
    config()->set('taxonomy.cache.store', 'taxonomy_store');

    Taxonomy::create(['name' => 'Books', 'type' => TaxonomyType::Category->value]);

    $manager = app(TaxonomyManager::class);
    $manager->tree(TaxonomyType::Category);
    $manager->flatTree(TaxonomyType::Category);
    $manager->getNestedTree(TaxonomyType::Category);

    $keys = [
        'taxonomy_cache_version_category',
        'taxonomy_tree_category__v2',
        'taxonomy_flat_tree_category__0_v2',
        'taxonomy_nested_tree_category',
    ];

    foreach ($keys as $key) {
        expect(Cache::store('taxonomy_store')->has($key))->toBeTrue()
            ->and(Cache::store('default_store')->has($key))->toBeFalse();
    }
});

it('invalidates trees held in the configured store', function (string $method) {
    config()->set('taxonomy.cache.store', 'taxonomy_store');

    $taxonomy = Taxonomy::create(['name' => 'Old', 'type' => TaxonomyType::Category->value]);
    $manager = app(TaxonomyManager::class);

    expect($manager->{$method}(TaxonomyType::Category)->pluck('name')->all())->toBe(['Old']);

    $taxonomy->update(['name' => 'New']);

    expect($manager->{$method}(TaxonomyType::Category)->pluck('name')->all())->toBe(['New']);
})->with(['tree', 'flatTree', 'getNestedTree']);

it('uses the default store when none is configured', function (?string $store) {
    config()->set('taxonomy.cache.store', $store);

    Taxonomy::create(['name' => 'Books', 'type' => TaxonomyType::Category->value]);
    app(TaxonomyManager::class)->getNestedTree(TaxonomyType::Category);

    expect(Cache::store('default_store')->has('taxonomy_nested_tree_category'))->toBeTrue();
})->with(['unset' => null, 'empty' => '']);

it('uses the default store when a published config predates the option', function () {
    config()->set('taxonomy.cache', ['ttl' => 86400, 'scope' => null]);

    Taxonomy::create(['name' => 'Books', 'type' => TaxonomyType::Category->value]);
    app(TaxonomyManager::class)->getNestedTree(TaxonomyType::Category);

    expect(Cache::store('default_store')->has('taxonomy_nested_tree_category'))->toBeTrue();
});
