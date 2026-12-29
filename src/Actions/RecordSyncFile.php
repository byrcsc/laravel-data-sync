<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Actions;

use ByRcsc\LaravelDataSync\Enums\RunStatus;
use ByRcsc\LaravelDataSync\Enums\SyncFileStatus;
use ByRcsc\LaravelDataSync\Models\SyncFile;
use ByRcsc\LaravelDataSync\Models\SyncRun;
use Illuminate\Database\Eloquent\Builder;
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
     * Whether a newer payload has run since this one last did. Contents that
     * changed and then changed back have to be processed again, or the models keep
     * the values from in between. A file source passes the path, because a
     * directory holds other files that say nothing about this one.
     */
    public function replacedSince(SyncFile $file, ?string $path = null): bool
    {
        $lastRun = $file->runs()->where('dry_run', false)->max('id');
        $later = $this->newerPayloadRuns($file, is_numeric($lastRun) ? (int) $lastRun : 0);

        if ($path !== null) {
            $later->whereRelation('file', 'path', $path);
        }

        return $later->exists();
    }

    /**
     * Whether a newer payload of the same definition has written rows since this
     * run.
     */
    public function replacedAfter(SyncRun $run): bool
    {
        return $this->newerPayloadRuns($run->file()->firstOrFail(), $run->id)
            ->whereIn('status', [RunStatus::Completed, RunStatus::CompletedWithErrors])
            ->exists();
    }

    /**
     * The runs after $runId of payloads the source had after this one. A retry of
     * an older payload also makes a later run, but leaves first_seen_at alone.
     *
     * @return Builder<SyncRun>
     */
    private function newerPayloadRuns(SyncFile $file, int $runId): Builder
    {
        return SyncRun::query()
            ->where('definition', $file->definition)
            ->where('dry_run', false)
            ->where('id', '>', $runId)
            ->whereHas('file', fn (Builder $newer): Builder => $newer
                ->whereKeyNot($file->getKey())
                ->where('first_seen_at', '>=', $file->first_seen_at));
    }
}
