<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Actions;

use ByRcsc\LaravelDataSync\Data\ChunkResult;
use ByRcsc\LaravelDataSync\Data\ChunkRow;
use ByRcsc\LaravelDataSync\Data\RunResult;
use ByRcsc\LaravelDataSync\Definitions\SyncDefinition;
use ByRcsc\LaravelDataSync\Enums\WriteStrategy;
use ByRcsc\LaravelDataSync\Exceptions\AtomicRunRejectedException;
use ByRcsc\LaravelDataSync\Exceptions\MaxErrorsExceededException;
use ByRcsc\LaravelDataSync\Models\SyncFile;
use ByRcsc\LaravelDataSync\Models\SyncRowFailure;
use ByRcsc\LaravelDataSync\Models\SyncRun;
use ByRcsc\LaravelDataSync\Support\ChunkSize;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;
use Throwable;

/**
 * Runs a row sync over one staged payload in the current process. The queued
 * path splits the same work across ProcessFileJob and ProcessChunkJob.
 */
final readonly class ProcessFile
{
    public function __construct(
        private PlanFile $planFile,
        private ReadStagedFile $readStagedFile,
        private MapRow $mapRow,
        private ProcessChunk $processChunk,
        private StartRun $startRun,
        private FinalizeRun $finalizeRun,
    ) {}

    public function __invoke(
        SyncDefinition $definition,
        SyncFile $file,
        ?SyncRun $existingRun = null,
        bool $dryRun = false,
    ): RunResult {
        $run = $existingRun ?? $this->startRun->createPending($definition, $file, $dryRun);

        try {
            $this->startRun->start($definition, $file, $run, $dryRun);
            $writeStrategy = $run->write_strategy;

            if (! $writeStrategy instanceof WriteStrategy) {
                throw new RuntimeException("Run [{$run->ulid}] has no row-sync write strategy.");
            }

            $totals = $definition->atomic()
                ? $this->processAtomically($definition, $file, $run, $writeStrategy, $dryRun)
                : $this->processInChunks($definition, $file, $run, $writeStrategy, dryRun: $dryRun);
            $completed = $this->finalizeRun->complete($definition, $file, $run);

            return new RunResult(
                run: $completed,
                status: $completed->status,
                writeStrategy: $writeStrategy,
                total: $totals->total,
                created: $totals->created,
                updated: $totals->updated,
                skipped: $totals->skipped,
                failed: $totals->failed,
            );
        } catch (Throwable $exception) {
            $this->finalizeRun->fail($definition, $file, $run, $exception);

            throw $exception;
        }
    }

    private function processAtomically(
        SyncDefinition $definition,
        SyncFile $file,
        SyncRun $run,
        WriteStrategy $writeStrategy,
        bool $dryRun,
    ): ChunkResult {
        $modelClass = $definition->model();
        $connection = (new $modelClass)->getConnection();
        $connection->beginTransaction();

        try {
            $totals = $this->processInChunks(
                $definition,
                $file,
                $run,
                $writeStrategy,
                saveProgress: false,
                dryRun: $dryRun,
            );

            if ($totals->failed > 0 && ! $dryRun) {
                throw AtomicRunRejectedException::for($definition::class, $totals->failed);
            }

            $connection->commit();

            return $totals;
        } catch (AtomicRunRejectedException|MaxErrorsExceededException $exception) {
            $failures = $run->failures()->get();
            $connection->rollBack();
            $this->keepFailures($run, $failures);

            throw $exception;
        } catch (Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    /**
     * The rollback also removes the row failures when the models share a
     * connection with the package tables, so they are written again.
     *
     * @param  Collection<int, SyncRowFailure>  $failures
     */
    private function keepFailures(SyncRun $run, Collection $failures): void
    {
        $run->refresh();

        if (! $run->failures()->exists()) {
            foreach ($failures as $failure) {
                $failure->replicate()->save();
            }
        }

        $this->saveTotals($run, new ChunkResult(
            total: $failures->count(),
            failed: $failures->count(),
        ));
    }

    private function processInChunks(
        SyncDefinition $definition,
        SyncFile $file,
        SyncRun $run,
        WriteStrategy $writeStrategy,
        bool $saveProgress = true,
        bool $dryRun = false,
    ): ChunkResult {
        $plan = ($this->planFile)($definition, $file, prepare: ! $dryRun);
        $run->forceFill(['unmapped_columns' => $plan->unmappedColumns])->save();
        $totals = new ChunkResult;
        $chunk = [];
        $chunkSize = ChunkSize::for($definition);

        foreach ($this->readStagedFile->rows($definition, $file) as $rowNumber => $raw) {
            $chunk[] = $this->mapRow->toChunkRow(
                $definition,
                $rowNumber,
                $raw,
                $plan->unmappedColumns,
                duplicate: ! isset($plan->keptRows[$rowNumber]),
                prepare: ! $dryRun,
            );

            if (count($chunk) < $chunkSize) {
                continue;
            }

            $totals = $this->consumeChunk($definition, $run, $writeStrategy, $chunk, $totals, $saveProgress, $dryRun);
            $chunk = [];
        }

        if ($chunk !== []) {
            $totals = $this->consumeChunk($definition, $run, $writeStrategy, $chunk, $totals, $saveProgress, $dryRun);
        }

        $this->saveTotals($run, $totals);

        return $totals;
    }

    /**
     * @param  list<ChunkRow>  $chunk
     */
    private function consumeChunk(
        SyncDefinition $definition,
        SyncRun $run,
        WriteStrategy $writeStrategy,
        array $chunk,
        ChunkResult $totals,
        bool $saveProgress,
        bool $dryRun,
    ): ChunkResult {
        $result = ($this->processChunk)($definition, $run, $writeStrategy, $chunk, $dryRun);
        $combined = new ChunkResult(
            total: $totals->total + $result->total,
            created: $totals->created + $result->created,
            updated: $totals->updated + $result->updated,
            skipped: $totals->skipped + $result->skipped,
            failed: $totals->failed + $result->failed,
        );

        if ($saveProgress) {
            $this->saveTotals($run, $combined);
        }

        $maximum = $definition->maxErrors();

        if ($maximum !== null && $combined->failed >= $maximum && $combined->failed > 0) {
            throw MaxErrorsExceededException::for($definition::class, $maximum);
        }

        return $combined;
    }

    private function saveTotals(SyncRun $run, ChunkResult $totals): void
    {
        $run->forceFill([
            'rows_total' => $totals->total,
            'rows_created' => $totals->created,
            'rows_updated' => $totals->updated,
            'rows_skipped' => $totals->skipped,
            'rows_failed' => $totals->failed,
        ])->save();
    }
}
