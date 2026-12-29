<?php

declare(strict_types=1);

use ByRcsc\LaravelDataSync\Tests\Stubs\DirectoryProductsSync;
use ByRcsc\LaravelDataSync\Tests\Stubs\ProductsSync;
use Illuminate\Support\Facades\Storage;

it('warns and succeeds when no definitions are enabled', function (): void {
    $this->artisan('sync:run')
        ->expectsOutputToContain('No enabled sync definitions')
        ->assertSuccessful();
});

it('runs the definitions after one that fails and exits with a failure', function (): void {
    Storage::fake('incoming');
    Storage::fake('staging');
    Storage::fake('archive');
    config()->set('data-sync.staging.disk', 'staging');
    config()->set('data-sync.archive.disk', 'archive');
    config()->set('data-sync.syncs', [ProductsSync::class, DirectoryProductsSync::class]);
    Storage::disk('incoming')->put('products.csv', "SKU,PRICE\nA-1,1.00\n");

    $this->artisan('sync:run', ['--now' => true])
        ->expectsOutputToContain('[directory-products] finished')
        ->assertFailed();
});
