<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Actions;

use ByRcsc\LaravelDataSync\Data\ChunkResult;
use ByRcsc\LaravelDataSync\Data\ChunkRow;
use ByRcsc\LaravelDataSync\Definitions\SyncDefinition;
use ByRcsc\LaravelDataSync\Enums\DuplicatePolicy;
use ByRcsc\LaravelDataSync\Enums\RunStatus;
use ByRcsc\LaravelDataSync\Enums\SyncFileStatus;
use ByRcsc\LaravelDataSync\Enums\WriteStrategy;
use ByRcsc\LaravelDataSync\Events\SyncCompleted;
use ByRcsc\LaravelDataSync\Events\SyncFailed;
use ByRcsc\LaravelDataSync\Exceptions\DuplicateRowException;
use ByRcsc\LaravelDataSync\Models\SyncFile;
use ByRcsc\LaravelDataSync\Models\SyncRun;
use ByRcsc\LaravelDataSync\Support\ErrorText;
use ByRcsc\LaravelDataSync\Support\RowIdentity;
use RuntimeException;
use Throwable;

final readonly class RetryFailedRows
{
    public function __construct(
        private MapRow $mapRow,
        private ProcessChunk $processChunk,
        private StartRun $startRun,
        private FinalizeRun $finalizeRun,
        private RecordSyncFile $recordFile,
        private DispatchRunEvent $dispatchEvent,
    ) {}

    public function __invoke(SyncDefinition $definition, SyncRun $original): SyncRun
    {
        if ($original->dry_run) {
            throw new RuntimeException("Run [{$original->ulid}] was a dry run, so none of its rows were written. Run the sync instead.");
        }

        if ($definition->atomic() && $original->status === RunStatus::Failed) {
            throw new RuntimeException("Run [{$original->ulid}] is atomic and wrote none of its rows. Retry the whole file instead of its failed rows.");
        }

        $failures = $original->failures()->orderBy('row_number')->get();

        if ($failures->isEmpty()) {
            throw new RuntimeException("Run [{$original->ulid}] has no failed rows to retry.");
        }

        if ($failures->contains(fn ($failure): bool => $failure->payload === null)) {
            throw new RuntimeException(
                "Run [{$original->ulid}] has failed rows without a captured payload. Enable [data-sync.capture_failed_payloads] and do not call withoutFailedPayloadCapture() for this sync before the original run, or retry the whole file instead.",
            );
        }

        $file = $original->file()->firstOrFail();
        $previousFileStatus = $file->status;
        $run = $this->startRun->createPending($definition, $file);

        try {
            $this->startRun->start($definition, $file, $run);
            $writeStrategy = $run->write_strategy;

            if (! $writeStrategy instanceof WriteStrategy) {
                throw new RuntimeException("Retry run [{$run->ulid}] has no row-sync write strategy.");
            }

            $replaced = $this->recordFile->replacedAfter($original);
            $rows = [];

            foreach ($failures as $failure) {
                $storedPayload = $failure->payload;

                if ($storedPayload === null) {
                    throw new RuntimeException(
                        "Run [{$original->ulid}] has a failed row without a captured payload. Enable [data-sync.capture_failed_payloads] before the original run.",
                    );
                }

                $payload = [];

                foreach ($storedPayload as $key => $value) {
                    if (! is_string($value) && $value !== null) {
                        throw new RuntimeException(
                            "Run [{$original->ulid}] row [{$failure->row_number}] has a non-text captured value. Retry the whole archived file instead.",
                        );
                    }

                    $payload[$key] = $value;
                }

                try {
                    $unmappedColumns = $this->mapRow->validateHeader($definition, array_keys($payload));
                } catch (Throwable $exception) {
                    $rows[] = new ChunkRow($failure->row_number, $payload, null, $exception);

                    continue;
                }

                $rows[] = $this->mapRow->toChunkRow($definition, $failure->row_number, $payload, $unmappedColumns);
            }

            $rows = $this->markDuplicates($definition, $rows);
            $result = ($this->processChunk)(
                $definition,
                $run,
                $writeStrategy,
                $rows,
            );
            $status = $result->failed > 0
                ? RunStatus::CompletedWithErrors
                : RunStatus::Completed;
            $this->complete($run, $original, $result, $status, $replaced);
            $this->settleFile($definition, $file, $original, $status, $previousFileStatus, $replaced);
            $completed = $run->fresh() ?? $run;
            ($this->dispatchEvent)(new SyncCompleted($completed));

            return $completed;
        } catch (Throwable $exception) {
            $file->forceFill(['status' => $previousFileStatus])->save();
            $run->forceFill([
                'status' => RunStatus::Failed,
                'error_summary' => ErrorText::for($exception),
                'finished_at' => now(),
            ])->save();
            $failed = $run->fresh() ?? $run;
            ($this->dispatchEvent)(new SyncFailed($failed));

            throw $exception;
        }
    }

    private function complete(
        SyncRun $run,
        SyncRun $original,
        ChunkResult $result,
        RunStatus $status,
        bool $replaced,
    ): void {
        $run->forceFill([
            'status' => $status,
            'archive_path' => $this->readWholeFile($original) ? $original->archive_path : null,
            'warnings' => $replaced
                ? ["Newer data has run since run [{$original->ulid}], so a replayed row may have replaced a newer value. Run the newest file again with --force if it did."]
                : null,
            'rows_total' => $result->total,
            'rows_created' => $result->created,
            'rows_updated' => $result->updated,
            'rows_skipped' => $result->skipped,
            'rows_failed' => $result->failed,
            'finished_at' => now(),
        ])->save();
    }

    /**
     * The retry settles the file only when the original run read all of it. A run
     * that stopped part way never read the rows after that point, so the file
     * keeps its status and the next run reads the whole of it.
     */
    private function settleFile(
        SyncDefinition $definition,
        SyncFile $file,
        SyncRun $original,
        RunStatus $status,
        SyncFileStatus $previousStatus,
        bool $replaced,
    ): void {
        if (! $this->readWholeFile($original)) {
            $file->forceFill(['status' => $previousStatus])->save();

            return;
        }

        if ($replaced) {
            // A newer window may have moved the watermark past this one.
            $file->forceFill(['pending_watermark' => null]);
        }

        $this->finalizeRun->settleFile($definition, $file, $status);
    }

    /**
     * Only a run that got to the end of its file archives it. A retry of such a
     * run carries the archive path on, so it can be retried in turn.
     */
    private function readWholeFile(SyncRun $run): bool
    {
        return $run->status === RunStatus::CompletedWithErrors && $run->archive_path !== null;
    }

    /**
     * The original run resolved duplicates across the whole file, but a retry
     * only sees the rows that failed, so it resolves them again among those.
     *
     * @param  list<ChunkRow>  $rows
     * @return list<ChunkRow>
     */
    private function markDuplicates(SyncDefinition $definition, array $rows): array
    {
        $identities = array_map(
            fn (ChunkRow $row): ?string => $row->mapped === null || $row->exception instanceof Throwable
                ? null
                : RowIdentity::key($definition->matchOn(), $row->mapped),
            $rows,
        );
        $marked = [];

        foreach ($rows as $index => $row) {
            $identity = $identities[$index];
            $duplicates = $identity === null
                ? []
                : array_keys($identities, $identity, true);

            if ($definition->onDuplicate() === DuplicatePolicy::Fail
                && count($duplicates) > 1) {
                throw DuplicateRowException::identity(
                    $definition::class,
                    (string) $identity,
                    $rows[$duplicates[0]]->rowNumber,
                    $rows[$duplicates[1]]->rowNumber,
                );
            }

            $duplicate = match ($definition->onDuplicate()) {
                DuplicatePolicy::FirstWins => count($duplicates) > 1
                    && $index !== $duplicates[0],
                DuplicatePolicy::LastWins => count($duplicates) > 1
                    && $index !== $duplicates[array_key_last($duplicates)],
                DuplicatePolicy::Fail => false,
            };
            $marked[] = new ChunkRow($row->rowNumber, $row->raw, $row->mapped, $row->exception, $duplicate);
        }

        return $marked;
    }
}
