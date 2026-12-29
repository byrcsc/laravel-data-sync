<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Jobs;

use ByRcsc\LaravelDataSync\Actions\FailAbandonedRun;
use ByRcsc\LaravelDataSync\Actions\FinalizeRun;
use ByRcsc\LaravelDataSync\Actions\PlanFile;
use ByRcsc\LaravelDataSync\Actions\ProcessFile;
use ByRcsc\LaravelDataSync\Actions\StartRun;
use ByRcsc\LaravelDataSync\Definitions\SyncDefinition;
use ByRcsc\LaravelDataSync\Enums\RunStatus;
use ByRcsc\LaravelDataSync\Enums\SyncFileStatus;
use ByRcsc\LaravelDataSync\Models\SyncFile;
use ByRcsc\LaravelDataSync\Models\SyncRun;
use ByRcsc\LaravelDataSync\Support\QueueOptions;
use ByRcsc\LaravelDataSync\SyncManager;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use RuntimeException;
use Throwable;

final class ProcessFileJob implements ShouldQueue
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

    public function handle(
        SyncManager $manager,
        StartRun $startRun,
        PlanFile $planFile,
        ProcessFile $processFile,
        FinalizeRun $finalizeRun,
        QueueOptions $queueOptions,
    ): void {
        $run = SyncRun::query()->findOrFail($this->runId);
        $file = $run->file()->firstOrFail();
        $definition = $manager->definition((string) $run->definition);

        if (! $definition instanceof SyncDefinition) {
            throw new RuntimeException("Run [{$run->ulid}] is not a row sync.");
        }

        $processedBy = $this->processedWhileQueued($run, $file);

        if ($processedBy instanceof SyncRun) {
            $finalizeRun->supersede($run, $processedBy);

            return;
        }

        if ($definition->atomic()) {
            $processFile($definition, $file, $run);

            return;
        }

        try {
            $startRun->start($definition, $file, $run);
            $plan = $planFile($definition, $file);
            $run->forceFill(['unmapped_columns' => $plan->unmappedColumns])->save();

            if ($plan->chunks === []) {
                $finalizeRun->complete($definition, $file, $run);

                return;
            }

            $jobs = [];

            foreach ($plan->chunks as $chunk) {
                $job = new ProcessChunkJob(
                    runId: $run->id,
                    unmappedColumns: $plan->unmappedColumns,
                    keptRows: $chunk['keptRows'],
                    offset: $chunk['offset'],
                    limit: $chunk['limit'],
                );
                $job->onConnection($queueOptions->connection($definition));
                $job->onQueue($queueOptions->queue($definition));
                $jobs[] = $job;
            }

            $runId = $run->id;
            $pending = Bus::batch($jobs)
                ->name("data-sync:{$definition->name()}:{$run->ulid}")
                ->before(static function (Batch $batch) use ($runId): void {
                    SyncRun::query()
                        ->whereKey($runId)
                        ->update(['batch_id' => $batch->id]);
                })
                ->then(static function (Batch $batch) use ($runId): void {
                    $freshRun = SyncRun::query()->whereKey($runId)->firstOrFail();
                    $freshFile = $freshRun->file()->firstOrFail();
                    $freshDefinition = app(SyncManager::class)
                        ->definition((string) $freshRun->definition);

                    // Laravel reports an exception from this callback and drops
                    // it, so the run has to be ended here.
                    try {
                        app(FinalizeRun::class)->complete($freshDefinition, $freshFile, $freshRun);
                    } catch (Throwable $exception) {
                        app(FinalizeRun::class)->fail($freshDefinition, $freshFile, $freshRun, $exception);

                        throw $exception;
                    }
                })
                ->catch(static function (Batch $batch, Throwable $exception) use ($runId): void {
                    $freshRun = SyncRun::query()->whereKey($runId)->firstOrFail();
                    $freshFile = $freshRun->file()->firstOrFail();
                    $freshDefinition = app(SyncManager::class)
                        ->definition((string) $freshRun->definition);

                    app(FinalizeRun::class)->fail(
                        $freshDefinition,
                        $freshFile,
                        $freshRun,
                        $exception,
                    );
                })
                ->finally(static function (Batch $batch) use ($runId): void {
                    if (! $batch->cancelled()) {
                        return;
                    }

                    $freshRun = SyncRun::query()->whereKey($runId)->firstOrFail();

                    if ($freshRun->status->isTerminal()) {
                        return;
                    }

                    $freshFile = $freshRun->file()->firstOrFail();
                    $freshDefinition = app(SyncManager::class)
                        ->definition((string) $freshRun->definition);

                    app(FinalizeRun::class)->cancel($freshDefinition, $freshFile, $freshRun);
                });

            $connection = $queueOptions->connection($definition);
            $queue = $queueOptions->queue($definition);

            if ($connection !== null) {
                $pending->onConnection($connection);
            }

            if ($queue !== null) {
                $pending->onQueue($queue);
            }

            $pending->dispatch();
        } catch (Throwable $exception) {
            $run->refresh();

            if ($run->status->isTerminal()) {
                throw $exception;
            }

            $finalizeRun->fail($definition, $file, $run, $exception);

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(FailAbandonedRun::class)($this->runId, $exception);
    }

    /**
     * Discovery queues a file again when it runs before the worker does. The run
     * that finished first has already done this one's work.
     */
    private function processedWhileQueued(SyncRun $run, SyncFile $file): ?SyncRun
    {
        if ($file->status !== SyncFileStatus::Completed) {
            return null;
        }

        return $file->runs()
            ->whereKeyNot($run->getKey())
            ->where('dry_run', false)
            ->where('status', RunStatus::Completed)
            ->where('finished_at', '>', $run->created_at)
            ->latest('id')
            ->first();
    }
}
