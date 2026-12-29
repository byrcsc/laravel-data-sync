<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Actions;

use ByRcsc\LaravelDataSync\Definitions\Definition;
use ByRcsc\LaravelDataSync\Definitions\SnapshotSyncDefinition;
use ByRcsc\LaravelDataSync\Enums\RunStatus;
use ByRcsc\LaravelDataSync\Enums\SyncFileStatus;
use ByRcsc\LaravelDataSync\Events\SyncCompleted;
use ByRcsc\LaravelDataSync\Events\SyncFailed;
use ByRcsc\LaravelDataSync\Models\SyncFile;
use ByRcsc\LaravelDataSync\Models\SyncRun;
use ByRcsc\LaravelDataSync\Support\ErrorText;
use Throwable;

final readonly class FinalizeRun
{
    public function __construct(
        private ArchiveFile $archiveFile,
        private DispatchRunEvent $dispatchEvent,
        private TrackWatermark $watermark,
    ) {}

    public function complete(
        Definition $definition,
        SyncFile $file,
        SyncRun $run,
    ): SyncRun {
        $run->refresh();
        $status = $run->rows_failed > 0
            ? RunStatus::CompletedWithErrors
            : RunStatus::Completed;
        $archivePath = null;

        if ($run->dry_run) {
            $this->archiveFile->discardStaged($definition, $file, $run);
        } else {
            $archivePath = ($this->archiveFile)($definition, $file, $run);
        }

        $run->forceFill([
            'status' => $status,
            'archive_path' => $archivePath,
            'error_summary' => $this->failureSummary($run),
            'finished_at' => now(),
        ])->save();

        if (! $run->dry_run) {
            $this->settleFile($definition, $file, $status);
        }

        $completed = $run->fresh() ?? $run;
        ($this->dispatchEvent)(new SyncCompleted($completed));

        return $completed;
    }

    public function fail(
        Definition $definition,
        SyncFile $file,
        SyncRun $run,
        Throwable $exception,
    ): SyncRun {
        $archivePath = null;

        if ($run->dry_run) {
            $this->archiveFile->discardStaged($definition, $file, $run);
        } else {
            $file->forceFill(['status' => SyncFileStatus::Failed])->save();

            try {
                $archivePath = $this->archiveFile->preserveFailed($definition, $file, $run);
            } catch (Throwable $preservationException) {
                $exception = $preservationException;
            }
        }

        $run->forceFill([
            'status' => RunStatus::Failed,
            'archive_path' => $archivePath,
            'error_summary' => ErrorText::for($exception),
            'finished_at' => now(),
        ])->save();
        $failed = $run->fresh() ?? $run;
        ($this->dispatchEvent)(new SyncFailed($failed));

        return $failed;
    }

    public function cancel(
        Definition $definition,
        SyncFile $file,
        SyncRun $run,
    ): SyncRun {
        $archivePath = null;
        $summary = 'Queue batch was cancelled.';
        $file->forceFill(['status' => SyncFileStatus::Failed])->save();

        try {
            $archivePath = $this->archiveFile->preserveFailed($definition, $file, $run);
        } catch (Throwable $exception) {
            $summary = ErrorText::for($exception);
        }

        $run->forceFill([
            'status' => RunStatus::Cancelled,
            'archive_path' => $archivePath,
            'error_summary' => $summary,
            'finished_at' => now(),
        ])->save();
        $cancelled = $run->fresh() ?? $run;
        ($this->dispatchEvent)(new SyncFailed($cancelled));

        return $cancelled;
    }

    public function skip(
        Definition $definition,
        SyncFile $file,
        SyncRun $run,
        string $reason,
    ): SyncRun {
        $this->archiveFile->discardStaged($definition, $file, $run);
        $file->forceFill([
            'status' => SyncFileStatus::Completed,
            'last_processed_at' => now(),
        ])->save();
        $run->forceFill([
            'status' => RunStatus::Completed,
            'rows_total' => 1,
            'rows_skipped' => 1,
            'error_summary' => $reason,
            'finished_at' => now(),
        ])->save();
        $completed = $run->fresh() ?? $run;
        ($this->dispatchEvent)(new SyncCompleted($completed));

        return $completed;
    }

    /**
     * Ends a queued run whose file another run processed while it waited. No
     * event is dispatched, because nothing was processed.
     */
    public function supersede(SyncRun $run, SyncRun $processedBy): void
    {
        $run->forceFill([
            'status' => RunStatus::Completed,
            'error_summary' => "Run [{$processedBy->ulid}] processed this file while this run waited in the queue.",
            'finished_at' => now(),
        ])->save();
    }

    /**
     * Records in the ledger what a run over the whole payload settled. A window a
     * snapshot source returned is only settled once every row in it landed, so a
     * partial run leaves the snapshot eligible and the watermark where it was, and
     * the next fetch reads the same window again. A file sitting on a disk is
     * settled by having been processed at all, which is v1 behaviour.
     */
    public function settleFile(Definition $definition, SyncFile $file, RunStatus $status): void
    {
        $unsettled = $definition instanceof SnapshotSyncDefinition && $status !== RunStatus::Completed;
        $file->forceFill([
            'status' => $unsettled ? SyncFileStatus::Failed : SyncFileStatus::Completed,
            'last_processed_at' => now(),
        ])->save();

        if ($status === RunStatus::Completed) {
            $this->watermark->commitFor($definition, $file);
        }
    }

    private function failureSummary(SyncRun $run): ?string
    {
        if ($run->rows_failed === 0) {
            return null;
        }

        $messages = [];

        foreach ($run->failures()->get(['errors']) as $failure) {
            foreach ($failure->errors as $field => $errors) {
                foreach ($errors as $error) {
                    $key = "{$field}: {$error}";
                    $messages[$key] = ($messages[$key] ?? 0) + 1;
                }
            }
        }

        return $this->encodeSummary($messages);
    }

    /**
     * Keeps the most frequent errors when all of them do not fit the column.
     *
     * @param  array<string, int>  $messages
     */
    private function encodeSummary(array $messages): string
    {
        $summary = json_encode($messages, JSON_THROW_ON_ERROR);

        if (strlen($summary) <= ErrorText::MAX_BYTES) {
            return $summary;
        }

        arsort($messages);
        $kept = array_slice($messages, 0, 500, preserve_keys: true);

        do {
            array_pop($kept);
            $omitted = array_sum($messages) - array_sum($kept);
            $summary = json_encode([...$kept, 'Other errors' => $omitted], JSON_THROW_ON_ERROR);
        } while (strlen($summary) > ErrorText::MAX_BYTES);

        return $summary;
    }
}
