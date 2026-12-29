<?php

declare(strict_types=1);

use ByRcsc\LaravelDataSync\Enums\RunStatus;
use ByRcsc\LaravelDataSync\Enums\SyncFileStatus;
use ByRcsc\LaravelDataSync\Jobs\ProcessFileJob;
use ByRcsc\LaravelDataSync\Models\SyncFile;
use ByRcsc\LaravelDataSync\Models\SyncRun;
use ByRcsc\LaravelDataSync\Tests\Stubs\AtomicProductsSync;
use ByRcsc\LaravelDataSync\Tests\Stubs\MaxErrorsProductsSync;
use ByRcsc\LaravelDataSync\Tests\Stubs\Product;
use ByRcsc\LaravelDataSync\Tests\Stubs\RetryProductsSync;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Schema::create('products', function (Blueprint $table): void {
        $table->id();
        $table->string('sku')->unique();
        $table->string('name');
        $table->integer('price')->default(0);
        $table->string('category')->nullable();
        $table->json('meta')->nullable();
    });

    RetryProductsSync::$requireName = true;
    RetryProductsSync::$maximumErrors = null;
    RetryProductsSync::$atomic = false;
    Storage::fake('incoming');
    Storage::fake('staging');
    Storage::fake('archive');
    config()->set('data-sync.staging.disk', 'staging');
    config()->set('data-sync.archive.disk', 'archive');
});

it('dispatches a new whole-file run from the archive under the same ledger file', function (): void {
    config()->set('data-sync.syncs', [AtomicProductsSync::class]);
    Storage::disk('incoming')->put(
        'atomic-products.csv',
        "SKU,NAME,PRICE\nA-1,Alpha,1.00\n",
    );
    $this->artisan('sync:run', ['name' => 'atomic-products', '--now' => true])
        ->assertSuccessful();
    $original = SyncRun::query()->sole();
    $fileId = $original->sync_file_id;
    Product::query()->delete();
    Storage::disk('incoming')->delete('atomic-products.csv');
    Storage::disk('staging')->deleteDirectory('data-sync');
    Queue::fake();

    $this->artisan('sync:retry', ['run' => $original->ulid])
        ->expectsOutputToContain('Retry run')
        ->assertSuccessful();

    $retry = SyncRun::query()->latest('id')->firstOrFail();
    expect($retry->getKey())->not->toBe($original->getKey())
        ->and($retry->sync_file_id)->toBe($fileId)
        ->and($retry->status)->toBe(RunStatus::Pending);

    Queue::assertPushed(ProcessFileJob::class, function (ProcessFileJob $job): bool {
        app()->call([$job, 'handle']);

        return true;
    });

    expect(Product::query()->where('sku', 'A-1')->value('name'))->toBe('Alpha')
        ->and($retry->fresh()->status)->toBe(RunStatus::Completed);
});

it('re-pipelines captured failed rows into a new idempotent run', function (): void {
    config()->set('data-sync.syncs', [RetryProductsSync::class]);
    Storage::disk('incoming')->put(
        'retry-products.csv',
        "SKU,NAME,PRICE\nA-1,,1.00\n",
    );
    $this->artisan('sync:run', ['name' => 'retry-products', '--now' => true])
        ->assertSuccessful();
    $original = SyncRun::query()->sole();
    Storage::disk('archive')->delete((string) $original->archive_path);
    Storage::disk('staging')->deleteDirectory('data-sync');
    RetryProductsSync::$requireName = false;

    $this->artisan('sync:retry', [
        'run' => $original->ulid,
        '--failed-rows' => true,
    ])->assertSuccessful();

    $retry = SyncRun::query()->latest('id')->firstOrFail();
    expect($retry->sync_file_id)->toBe($original->sync_file_id)
        ->and($retry->status)->toBe(RunStatus::Completed)
        ->and($retry->rows_total)->toBe(1)
        ->and($retry->rows_created)->toBe(1)
        ->and($retry->rows_failed)->toBe(0)
        ->and(Product::query()->where('sku', 'A-1')->count())->toBe(1);

    $this->artisan('sync:retry', [
        'run' => $original->ulid,
        '--failed-rows' => true,
    ])->assertSuccessful();

    expect(Product::query()->where('sku', 'A-1')->count())->toBe(1);
});

it('explains how to enable payload capture instead of crashing', function (): void {
    config()->set('data-sync.syncs', [RetryProductsSync::class]);
    config()->set('data-sync.capture_failed_payloads', false);
    Storage::disk('incoming')->put(
        'retry-products.csv',
        "SKU,NAME,PRICE\nA-1,,1.00\n",
    );
    $this->artisan('sync:run', ['name' => 'retry-products', '--now' => true])
        ->assertSuccessful();
    $original = SyncRun::query()->sole();

    $this->artisan('sync:retry', [
        'run' => $original->ulid,
        '--failed-rows' => true,
    ])
        ->expectsOutputToContain('data-sync.capture_failed_payloads')
        ->assertFailed();

    expect(SyncRun::query()->count())->toBe(1);
});

it('keeps pruned-run recovery scoped to the archived definition when checksums overlap', function (): void {
    config()->set('data-sync.syncs', [
        RetryProductsSync::class,
        AtomicProductsSync::class,
    ]);
    $contents = "SKU,NAME,PRICE\nA-1,Alpha,1.00\n";
    $checksum = hash('sha256', $contents);
    $other = SyncFile::query()->create([
        'definition' => 'retry-products',
        'checksum' => $checksum,
        'path' => 'retry-products.csv',
        'filename' => 'retry-products.csv',
        'size' => strlen($contents),
        'mtime' => now()->timestamp,
        'status' => 'completed',
        'first_seen_at' => now(),
    ]);
    Storage::disk('incoming')->put('atomic-products.csv', $contents);
    $this->artisan('sync:run', ['name' => 'atomic-products', '--now' => true])
        ->assertSuccessful();
    $original = SyncRun::query()->sole();
    $originalFile = $original->file()->firstOrFail();
    $reference = $original->ulid;
    $original->delete();
    Queue::fake();

    $this->artisan('sync:retry', ['run' => $reference])
        ->assertSuccessful();

    $retry = SyncRun::query()->sole();
    expect($retry->sync_file_id)->toBe($originalFile->id)
        ->and($retry->sync_file_id)->not->toBe($other->id)
        ->and($retry->definition)->toBe('atomic-products');
});

it('retries a failed run from its preserved failed-file copy', function (): void {
    config()->set('data-sync.syncs', [RetryProductsSync::class]);
    RetryProductsSync::$maximumErrors = 1;
    RetryProductsSync::$atomic = true;
    Storage::disk('incoming')->put(
        'retry-products.csv',
        "SKU,NAME,PRICE\nA-1,,1.00\n",
    );

    $this->artisan('sync:run', ['name' => 'retry-products', '--now' => true])
        ->assertFailed();
    $original = SyncRun::query()->sole();
    expect($original->status)->toBe(RunStatus::Failed)
        ->and(Storage::disk('staging')->exists($original->archive_path))->toBeTrue();

    RetryProductsSync::$requireName = false;
    RetryProductsSync::$maximumErrors = null;
    Storage::disk('incoming')->delete('retry-products.csv');
    Queue::fake();

    $this->artisan('sync:retry', ['run' => $original->ulid])
        ->assertSuccessful();
    Queue::assertPushed(ProcessFileJob::class, function (ProcessFileJob $job): bool {
        app()->call([$job, 'handle']);

        return true;
    });

    $retry = SyncRun::query()->latest('id')->firstOrFail();
    expect($retry->status)->toBe(RunStatus::Completed)
        ->and($retry->sync_file_id)->toBe($original->sync_file_id)
        ->and(Product::query()->where('sku', 'A-1')->exists())->toBeTrue();
});

it('applies duplicate policy when failed payloads converge on one identity', function (): void {
    config()->set('data-sync.syncs', [RetryProductsSync::class]);
    $file = SyncFile::query()->create([
        'definition' => 'retry-products',
        'checksum' => str_repeat('c', 64),
        'path' => 'retry-products.csv',
        'filename' => 'retry-products.csv',
        'size' => 1,
        'mtime' => now()->timestamp,
        'status' => 'failed',
        'first_seen_at' => now(),
    ]);
    $original = SyncRun::query()->create([
        'sync_file_id' => $file->id,
        'definition' => 'retry-products',
        'status' => RunStatus::CompletedWithErrors,
        'write_strategy' => 'bulk',
        'rows_total' => 2,
        'rows_failed' => 2,
        'finished_at' => now(),
    ]);
    $original->failures()->createMany([
        [
            'row_number' => 2,
            'payload' => ['SKU' => 'A-1', 'NAME' => 'First', 'PRICE' => '1.00'],
            'errors' => ['row' => ['Old mapping error.']],
        ],
        [
            'row_number' => 3,
            'payload' => ['SKU' => 'A-1', 'NAME' => 'Second', 'PRICE' => '2.00'],
            'errors' => ['row' => ['Old mapping error.']],
        ],
    ]);

    $this->artisan('sync:retry', [
        'run' => $original->ulid,
        '--failed-rows' => true,
    ])->assertSuccessful();

    $retry = SyncRun::query()->latest('id')->firstOrFail();
    expect($retry->rows_created)->toBe(1)
        ->and($retry->rows_skipped)->toBe(1)
        ->and(Product::query()->sole()->name)->toBe('Second');
});

it('leaves the ledger file as it was when a failed-row retry crashes', function (SyncFileStatus $status): void {
    config()->set('data-sync.syncs', [RetryProductsSync::class]);
    Storage::disk('incoming')->put(
        'retry-products.csv',
        "SKU,NAME,PRICE\nA-1,,1.00\n",
    );
    $this->artisan('sync:run', ['name' => 'retry-products', '--now' => true])
        ->assertSuccessful();
    $original = SyncRun::query()->sole();
    $original->file()->update(['status' => $status]);
    RetryProductsSync::$requireName = false;
    Schema::drop('products');

    $this->artisan('sync:retry', [
        'run' => $original->ulid,
        '--failed-rows' => true,
    ])->assertFailed();

    expect(SyncRun::query()->latest('id')->firstOrFail()->status)->toBe(RunStatus::Failed)
        ->and($original->file()->firstOrFail()->status)->toBe($status);
})->with([SyncFileStatus::Completed, SyncFileStatus::Failed]);

it('leaves a file eligible when the retried run never read all of it', function (): void {
    config()->set('data-sync.syncs', [MaxErrorsProductsSync::class]);
    Storage::disk('incoming')->put(
        'max-errors-products.csv',
        "SKU,NAME,PRICE\nA-1,,1.00\nB-2,Beta,2.00\nC-3,Gamma,3.00\n",
    );
    $this->artisan('sync:run', ['name' => 'max-errors-products', '--now' => true])->assertFailed();
    $stopped = SyncRun::query()->sole();
    $stopped->failures()->sole()->forceFill(['payload' => ['SKU' => 'A-1', 'NAME' => 'Alpha', 'PRICE' => '1.00']])->save();

    $this->artisan('sync:retry', ['run' => $stopped->ulid, '--failed-rows' => true])->assertSuccessful();

    expect(Product::query()->pluck('sku')->all())->toBe(['A-1'])
        ->and($stopped->file()->sole()->status)->toBe(SyncFileStatus::Failed);

    // A retry of that retry says no more about the unread rows.
    $retry = SyncRun::query()->latest('id')->firstOrFail();
    $retry->failures()->create(['row_number' => 2, 'payload' => ['SKU' => 'A-1', 'NAME' => 'Alpha', 'PRICE' => '1.00'], 'errors' => []]);
    $retry->forceFill(['status' => RunStatus::CompletedWithErrors])->save();
    $this->artisan('sync:retry', ['run' => $retry->ulid, '--failed-rows' => true])->assertSuccessful();

    expect($stopped->file()->sole()->status)->toBe(SyncFileStatus::Failed);
});

it('refuses to replay failed rows on their own when nothing else was written', function (bool $dryRun, string $message): void {
    RetryProductsSync::$atomic = ! $dryRun;
    config()->set('data-sync.syncs', [RetryProductsSync::class]);
    Storage::disk('incoming')->put(
        'retry-products.csv',
        "SKU,NAME,PRICE\nA-1,,1.00\nB-2,Beta,2.00\n",
    );
    $this->artisan('sync:run', ['name' => 'retry-products', '--now' => true, '--dry-run' => $dryRun]);
    $original = SyncRun::query()->sole();
    $status = $original->file()->sole()->status;
    RetryProductsSync::$requireName = false;

    $this->artisan('sync:retry', ['run' => $original->ulid, '--failed-rows' => true])
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(Product::query()->count())->toBe(0)
        ->and(SyncRun::query()->count())->toBe(1)
        ->and($original->file()->sole()->status)->toBe($status);
})->with([
    'a dry run' => [true, 'was a dry run'],
    'an atomic run' => [false, 'is atomic'],
]);

it('warns when a replayed row may have replaced a newer value', function (): void {
    config()->set('data-sync.syncs', [RetryProductsSync::class]);
    Storage::disk('incoming')->put('retry-products.csv', "SKU,NAME,PRICE\nA-1,,1.00\n");
    $this->artisan('sync:run', ['name' => 'retry-products', '--now' => true])->assertSuccessful();
    $original = SyncRun::query()->sole();
    Storage::disk('incoming')->put('retry-products.csv', "SKU,NAME,PRICE\nA-1,Newer,20.00\n");
    $this->artisan('sync:run', ['name' => 'retry-products', '--now' => true])->assertSuccessful();
    RetryProductsSync::$requireName = false;

    $this->artisan('sync:retry', ['run' => $original->ulid, '--failed-rows' => true])
        ->expectsOutputToContain('Newer data has run since')
        ->assertSuccessful();
});

it('does not read the newest file again after a retry of the file it replaced', function (): void {
    config()->set('data-sync.syncs', [RetryProductsSync::class]);
    $run = function (string $contents): void {
        $this->travel(1)->minutes();
        Storage::disk('incoming')->put('retry-products.csv', $contents);
        $this->artisan('sync:run', ['name' => 'retry-products', '--now' => true])->assertSuccessful();
    };
    $run("SKU,NAME,PRICE\nA-1,,1.00\n");
    $original = SyncRun::query()->sole();
    $newest = "SKU,NAME,PRICE\nA-2,Beta,2.00\nA-3,Gamma,3.00\n";
    $run($newest);

    $this->artisan('sync:retry', ['run' => $original->ulid, '--failed-rows' => true])->assertSuccessful();
    $run($newest);

    expect(SyncRun::query()->count())->toBe(3);
});

it('does not call a retry of an older file newer data', function (): void {
    config()->set('data-sync.syncs', [RetryProductsSync::class]);

    foreach (["A-1,,1.00\n", "A-2,,2.00\nA-3,Gamma,3.00\n"] as $rows) {
        $this->travel(1)->minutes();
        Storage::disk('incoming')->put('retry-products.csv', "SKU,NAME,PRICE\n{$rows}");
        $this->artisan('sync:run', ['name' => 'retry-products', '--now' => true])->assertSuccessful();
    }

    foreach (SyncRun::query()->orderBy('id')->get() as $run) {
        $this->artisan('sync:retry', ['run' => $run->ulid, '--failed-rows' => true])->assertSuccessful();
    }

    [, , $olderRetry, $newerRetry] = SyncRun::query()->orderBy('id')->get()->all();
    expect($olderRetry->warnings)->not->toBeNull()
        ->and($newerRetry->warnings)->toBeNull();
});
