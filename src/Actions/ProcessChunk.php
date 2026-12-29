<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Actions;

use ByRcsc\LaravelDataSync\Data\ChunkResult;
use ByRcsc\LaravelDataSync\Data\ChunkRow;
use ByRcsc\LaravelDataSync\Definitions\SyncDefinition;
use ByRcsc\LaravelDataSync\Enums\RowOutcome;
use ByRcsc\LaravelDataSync\Enums\WriteMode;
use ByRcsc\LaravelDataSync\Enums\WriteStrategy;
use ByRcsc\LaravelDataSync\Models\SyncRowFailure;
use ByRcsc\LaravelDataSync\Models\SyncRun;
use ByRcsc\LaravelDataSync\Support\BulkWriteAttributes;
use ByRcsc\LaravelDataSync\Support\ErrorText;
use ByRcsc\LaravelDataSync\Support\RowIdentity;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Validates and writes one chunk of rows in a single transaction, recording a
 * row failure for each row that does not map or does not validate.
 */
final readonly class ProcessChunk
{
    public function __construct(
        private Factory $validation,
    ) {}

    /**
     * @param  list<ChunkRow>  $rows
     */
    public function __invoke(
        SyncDefinition $definition,
        SyncRun $run,
        WriteStrategy $writeStrategy,
        array $rows,
        bool $dryRun = false,
    ): ChunkResult {
        $modelClass = $definition->model();
        $connection = (new $modelClass)->getConnection();

        return $connection->transaction(
            fn (): ChunkResult => $this->process(
                $definition,
                $run,
                $writeStrategy,
                $rows,
                $dryRun,
            ),
        );
    }

    /**
     * @param  list<ChunkRow>  $rows
     */
    private function process(
        SyncDefinition $definition,
        SyncRun $run,
        WriteStrategy $writeStrategy,
        array $rows,
        bool $dryRun,
    ): ChunkResult {
        $outcomes = [];
        $failed = 0;
        $bulkRows = [];
        $bulkOutcomes = [];

        foreach ($rows as $row) {
            if ($row->duplicate) {
                $outcomes[] = RowOutcome::Skipped;

                continue;
            }

            if ($row->exception instanceof Throwable || $row->mapped === null) {
                $this->recordFailure(
                    $definition,
                    $run,
                    $row,
                    ['row' => [$row->exception instanceof Throwable
                        ? ErrorText::for($row->exception)
                        : 'The row could not be mapped.']],
                    $row->exception,
                );
                $failed++;

                continue;
            }

            $validator = $this->validation->make($row->mapped, $definition->rules());
            $definition->withValidator($validator);

            if ($validator->fails()) {
                $errors = array_map(
                    fn (array $messages): array => array_values($messages),
                    $validator->errors()->toArray(),
                );
                $this->recordFailure($definition, $run, $row, $errors);
                $failed++;

                continue;
            }

            if ($dryRun) {
                $outcomes[] = $this->predictOutcome(
                    $definition,
                    $row->mapped,
                    bulk: $writeStrategy === WriteStrategy::Bulk,
                );

                continue;
            }

            if ($writeStrategy === WriteStrategy::Eloquent) {
                $outcome = $this->saveRow($definition, $run, $row, $row->mapped, $writeStrategy);

                if ($outcome instanceof RowOutcome) {
                    $outcomes[] = $outcome;
                } else {
                    $failed++;
                }

                continue;
            }

            $outcome = $this->predictOutcome($definition, $row->mapped, bulk: true);

            if ($outcome === RowOutcome::Skipped) {
                $outcomes[] = $outcome;

                continue;
            }

            $bulkRows[] = $row;
            $bulkOutcomes[] = $outcome;
        }

        if ($bulkRows !== [] && ! $this->saveBulk($definition, $bulkRows)) {
            $bulkOutcomes = [];

            foreach ($bulkRows as $row) {
                $outcome = $this->saveRow($definition, $run, $row, $row->mapped ?? [], $writeStrategy);

                if ($outcome instanceof RowOutcome) {
                    $bulkOutcomes[] = $outcome;
                } else {
                    $failed++;
                }
            }
        }

        $outcomes = [...$outcomes, ...$bulkOutcomes];

        return new ChunkResult(
            total: count($rows),
            created: $this->count($outcomes, RowOutcome::Created),
            updated: $this->count($outcomes, RowOutcome::Updated),
            skipped: $this->count($outcomes, RowOutcome::Skipped),
            failed: $failed,
        );
    }

    /**
     * Writes every row in one statement. Returns false, with nothing written,
     * when the database rejects a row, so the caller can find which one.
     *
     * @param  non-empty-list<ChunkRow>  $rows
     */
    private function saveBulk(SyncDefinition $definition, array $rows): bool
    {
        $modelClass = $definition->model();
        $mapped = array_map(fn (ChunkRow $row): array => $row->mapped ?? [], $rows);

        try {
            (new $modelClass)->getConnection()->transaction(fn () => $this->writeBulk($definition, $mapped));
        } catch (QueryException $exception) {
            if (! $this->rejectsRow($exception)) {
                throw $exception;
            }

            return false;
        }

        return true;
    }

    /**
     * Writes one row in its own savepoint. A row the database rejects is recorded
     * as a row failure and returns null, and the rest of the chunk stays written.
     *
     * @param  array<string, mixed>  $mapped
     */
    private function saveRow(
        SyncDefinition $definition,
        SyncRun $run,
        ChunkRow $row,
        array $mapped,
        WriteStrategy $writeStrategy,
    ): ?RowOutcome {
        $modelClass = $definition->model();
        $connection = (new $modelClass)->getConnection();

        try {
            if ($writeStrategy === WriteStrategy::Eloquent) {
                return $connection->transaction(fn (): RowOutcome => $this->writeWithEloquent($definition, $mapped));
            }

            $outcome = $this->predictOutcome($definition, $mapped, bulk: true);

            if ($outcome !== RowOutcome::Skipped) {
                $connection->transaction(fn () => $this->writeBulk($definition, [$mapped]));
            }

            return $outcome;
        } catch (QueryException $exception) {
            if (! $this->rejectsRow($exception)) {
                throw $exception;
            }

            $this->recordFailure($definition, $run, $row, ['row' => [ErrorText::for($exception)]], $exception);

            return null;
        }
    }

    /**
     * Whether the database refused the row's own values. Any other error, such as
     * a deadlock or a lost connection, says nothing about the row and has to fail
     * the run.
     */
    private function rejectsRow(QueryException $exception): bool
    {
        $class = substr((string) $exception->getCode(), 0, 2);
        $driverCode = $exception->errorInfo[1] ?? null;

        // Class 22 is a data exception and 23 a constraint violation. MySQL
        // reports a wrong value for the column type (1366) and a failed CHECK
        // (3819) under its general error state instead.
        return in_array($class, ['22', '23'], true)
            || ($class === 'HY' && in_array($driverCode, [1366, 3819], true));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function writeWithEloquent(SyncDefinition $definition, array $row): RowOutcome
    {
        $modelClass = $definition->model();
        /** @var Model $model */
        $model = $modelClass::query()
            ->where(RowIdentity::attributes($definition->matchOn(), $row))
            ->first() ?? new $modelClass;

        if ($model->exists && $definition->writeMode() === WriteMode::CreateOnly) {
            return RowOutcome::Skipped;
        }

        if (! $model->exists && $definition->writeMode() === WriteMode::UpdateOnly) {
            return RowOutcome::Skipped;
        }

        $outcome = $model->exists ? RowOutcome::Updated : RowOutcome::Created;
        $model->forceFill($row);

        if ($definition->beforeSave($model, $row) === false) {
            return RowOutcome::Skipped;
        }

        $model->save();
        $definition->afterSave($model, $row);

        return $outcome;
    }

    /**
     * What a write would do to this row, from whether its identity already
     * exists and the definition's WriteMode. The bulk strategy and dry runs use
     * it, since neither saves through Eloquent.
     *
     * @param  array<string, mixed>  $row
     */
    private function predictOutcome(SyncDefinition $definition, array $row, bool $bulk): RowOutcome
    {
        $modelClass = $definition->model();
        $identity = RowIdentity::attributes($definition->matchOn(), $row);
        $exists = $modelClass::query()->where($identity)->exists();

        // A soft-deleted record still holds the unique key a bulk write conflicts
        // on, so the write updates that record rather than creating one.
        if (! $exists && $bulk && in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)) {
            $trashed = $modelClass::query()
                ->withoutGlobalScope(SoftDeletingScope::class)
                ->where($identity)
                ->exists();

            if ($trashed) {
                return $definition->writeMode() === WriteMode::Upsert
                    ? RowOutcome::Updated
                    : RowOutcome::Skipped;
            }
        }

        if ($exists && $definition->writeMode() === WriteMode::CreateOnly) {
            return RowOutcome::Skipped;
        }

        if (! $exists && $definition->writeMode() === WriteMode::UpdateOnly) {
            return RowOutcome::Skipped;
        }

        return $exists ? RowOutcome::Updated : RowOutcome::Created;
    }

    /**
     * @param  non-empty-list<array<string, mixed>>  $rows
     */
    private function writeBulk(SyncDefinition $definition, array $rows): void
    {
        $modelClass = $definition->model();
        $written = array_map(
            fn (array $row): array => BulkWriteAttributes::for($modelClass, $row),
            $rows,
        );

        if ($definition->writeMode() === WriteMode::CreateOnly) {
            $modelClass::query()->insert($written);

            return;
        }

        $modelClass::query()->upsert(
            $written,
            $definition->matchOn(),
            BulkWriteAttributes::updated($modelClass, $rows, $written, $definition->matchOn()),
        );
    }

    /**
     * @param  list<RowOutcome>  $outcomes
     */
    private function count(array $outcomes, RowOutcome $outcome): int
    {
        return count(array_filter($outcomes, fn (RowOutcome $each): bool => $each === $outcome));
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function recordFailure(
        SyncDefinition $definition,
        SyncRun $run,
        ChunkRow $row,
        array $errors,
        ?Throwable $exception = null,
    ): void {
        $payload = $definition->captureFailedPayloads() ? $row->raw : null;

        if ($payload !== null && json_encode($payload) === false) {
            $payload = null;
            $errors['payload'] = ['The row is not valid UTF-8, so its payload was not captured.'];
        }

        foreach ($errors as $field => $messages) {
            $errors[$field] = array_map(ErrorText::fit(...), $messages);
        }

        SyncRowFailure::query()->create([
            'sync_run_id' => $run->getKey(),
            'row_number' => $row->rowNumber,
            'payload' => $payload,
            'errors' => $errors,
            'exception' => $exception instanceof Throwable ? ErrorText::for($exception) : null,
        ]);
    }
}
