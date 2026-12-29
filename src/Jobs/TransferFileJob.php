<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Jobs;

use ByRcsc\LaravelDataSync\Actions\FailAbandonedRun;
use ByRcsc\LaravelDataSync\Actions\TransferFile;
use ByRcsc\LaravelDataSync\Definitions\TransferDefinition;
use ByRcsc\LaravelDataSync\Models\SyncRun;
use ByRcsc\LaravelDataSync\SyncManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

final class TransferFileJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * A failed run is retried with `sync:retry`, which restores the staged file.
     * A second attempt by the worker would find that file already moved.
     */
    public int $tries = 1;

    public function __construct(
        public readonly int $runId,
    ) {}

    public function handle(SyncManager $manager, TransferFile $transferFile): void
    {
        $run = SyncRun::query()->findOrFail($this->runId);
        $file = $run->file()->firstOrFail();
        $definition = $manager->definition((string) $run->definition);

        if (! $definition instanceof TransferDefinition) {
            throw new RuntimeException("Run [{$run->ulid}] is not a file transfer.");
        }

        $transferFile($definition, $file, $run);
    }

    public function failed(?Throwable $exception): void
    {
        app(FailAbandonedRun::class)($this->runId, $exception);
    }
}
