<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Actions;

use ByRcsc\LaravelDataSync\Enums\RunStatus;
use ByRcsc\LaravelDataSync\Enums\SyncFileStatus;
use ByRcsc\LaravelDataSync\Models\SyncFile;
use ByRcsc\LaravelDataSync\Models\SyncRun;
use Illuminate\Database\QueryException;

/**
 * The ledger entry for one payload, keyed on the definition and the checksum of
 * the contents. Discovery and API fetches share it so the identity rule and the
 * race handling have a single home.
 */
final class RecordSyncFile
{
    /**
     * A dry run gets the attributes on the returned model only, so an entry that
     * already exists keeps its status and watermark.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function __invoke(string $definition, string $checksum, array $attributes, bool $dryRun = false): SyncFile
    {
        $file = SyncFile::query()
            ->where('definition', $definition)
            ->where('checksum', $checksum)
            ->first();

        if ($file instanceof SyncFile) {
            $file->forceFill($attributes);

            if (! $dryRun) {
                $file->save();
            }

            return $file;
        }

        try {
            return SyncFile::query()->create([
                'definition' => $definition,
                'checksum' => $checksum,
                ...$attributes,
            ]);
        } catch (QueryException) {
            // The unique index on definition and checksum means a concurrent
            // writer won the race; join its row rather than fail the run.
            /** @var SyncFile $existing */
            $existing = SyncFile::query()
                ->where('definition', $definition)
                ->where('checksum', $checksum)
                ->firstOrFail();

            return $existing;
        }
    }

    public function findCompleted(string $definition, string $checksum): ?SyncFile
    {
        $file = SyncFile::query()
            ->where('definition', $definition)
            ->where('checksum', $checksum)
            ->where('status', SyncFileStatus::Completed->value)
            ->first();

        return $file instanceof SyncFile ? $file : null;
    }

    /**
     * Whether a different payload has run since this one last did. Contents that
     * changed and then changed back have to be processed again, or the models keep
     * the values from in between. A file source passes the path, because a
     * directory holds other files that say nothing about this one.
     */
    public function replacedSince(SyncFile $file, ?string $path = null): bool
    {
        $lastRun = $file->runs()->where('dry_run', false)->max('id');
        $later = SyncRun::query()
            ->where('definition', $file->definition)
            ->where('dry_run', false)
            ->where('sync_file_id', '!=', $file->getKey())
            ->where('id', '>', is_numeric($lastRun) ? (int) $lastRun : 0);

        if ($path !== null) {
            $later->whereRelation('file', 'path', $path);
        }

        return $later->exists();
    }

    /**
     * Whether a different payload of the same definition has written rows since
     * this run.
     */
    public function replacedAfter(SyncRun $run): bool
    {
        return SyncRun::query()
            ->where('definition', $run->definition)
            ->where('dry_run', false)
            ->where('sync_file_id', '!=', $run->sync_file_id)
            ->where('id', '>', $run->getKey())
            ->whereIn('status', [RunStatus::Completed, RunStatus::CompletedWithErrors])
            ->exists();
    }
}
