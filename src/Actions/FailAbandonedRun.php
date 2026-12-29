<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Actions;

use ByRcsc\LaravelDataSync\Models\SyncRun;
use ByRcsc\LaravelDataSync\SyncManager;
use Illuminate\Support\Facades\Bus;
use RuntimeException;
use Throwable;

/**
 * Ends a run whose queued file job failed without ending it, such as when its
 * worker was killed, so `sync:retry` accepts the run.
 */
final readonly class FailAbandonedRun
{
    public function __construct(
        private SyncManager $manager,
        private FinalizeRun $finalizeRun,
    ) {}

    public function __invoke(int $runId, ?Throwable $exception): void
    {
        $run = SyncRun::query()->find($runId);

        if (! $run instanceof SyncRun || $run->status->isTerminal() || $this->hasChunkJobs($run)) {
            return;
        }

        $this->finalizeRun->fail(
            $this->manager->definition((string) $run->definition),
            $run->file()->firstOrFail(),
            $run,
            $exception ?? new RuntimeException('The queued job failed before the run finished.'),
        );
    }

    /**
     * Once the batch holds chunk jobs, its callbacks end the run.
     */
    private function hasChunkJobs(SyncRun $run): bool
    {
        return $run->batch_id !== null
            && (Bus::findBatch($run->batch_id)->totalJobs ?? 0) > 0;
    }
}
