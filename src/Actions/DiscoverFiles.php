<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Actions;

use ByRcsc\LaravelDataSync\Data\DiscoveryResult;
use ByRcsc\LaravelDataSync\Definitions\Definition;
use ByRcsc\LaravelDataSync\Enums\SyncFileStatus;
use ByRcsc\LaravelDataSync\Models\SyncFile;
use ByRcsc\LaravelDataSync\Support\SourceDisk;
use ByRcsc\LaravelDataSync\Support\StagingArea;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Carbon;
use Throwable;

final class DiscoverFiles
{
    public function __construct(
        private readonly CacheManager $cache,
        private readonly FilesystemManager $filesystems,
        private readonly SourceDisk $sourceDisks,
        private readonly StageFile $stageFile,
        private readonly RecordSyncFile $recordFile,
        private readonly ArchiveFile $archiveFile,
    ) {}

    public function __invoke(Definition $definition, bool $force = false, bool $dryRun = false): DiscoveryResult
    {
        $lock = $this->cache->lock("data-sync:discover:{$definition->name()}", 300);
        $result = $lock->get(fn (): DiscoveryResult => $this->discover($definition, $force, $dryRun));

        if (! $result instanceof DiscoveryResult) {
            return new DiscoveryResult([], 0, 0, true);
        }

        return $result;
    }

    private function discover(Definition $definition, bool $force, bool $dryRun): DiscoveryResult
    {
        $source = $definition->source();
        $sourceDisk = $this->sourceDisks->for($source);
        $staging = $this->stagingDisk();
        $files = [];
        $skipped = 0;
        $deferred = 0;

        foreach ($this->candidatePaths($sourceDisk, $source->pathName()) as $path) {
            $size = $sourceDisk->size($path);
            $mtime = $sourceDisk->lastModified($path);

            if ($this->isTooYoung($mtime, $source->minimumAgeSeconds())) {
                $deferred++;

                continue;
            }

            if (! $force && $this->matchesSuccessfulStat($definition->name(), $path, $size, $mtime)) {
                $skipped++;

                continue;
            }

            $filename = basename($path);
            $checksum = ($this->stageFile)(
                $sourceDisk,
                $staging,
                $path,
                $definition->name(),
                $filename,
            );

            $completed = $this->recordFile->findCompleted($definition->name(), $checksum);

            if (! $force && $completed instanceof SyncFile && ! $this->recordFile->replacedSince($completed, $path)) {
                $this->archiveFile->discardStaged($definition, $completed->forceFill(['filename' => $filename]));
                $skipped++;

                continue;
            }

            $files[] = $this->record(
                $definition->name(),
                $checksum,
                $path,
                $filename,
                $size,
                $mtime,
                $dryRun,
            );
        }

        return new DiscoveryResult($files, $skipped, $deferred);
    }

    private function stagingDisk(): Filesystem
    {
        return $this->filesystems->disk(StagingArea::disk());
    }

    /**
     * @return list<string>
     */
    private function candidatePaths(Filesystem $sourceDisk, string $path): array
    {
        try {
            $files = $sourceDisk->allFiles($path);
        } catch (Throwable $exception) {
            // Some disks refuse to list a path that names a single file.
            if ($path !== '' && $this->isFile($sourceDisk, $path)) {
                return [$path];
            }

            throw $exception;
        }

        if ($files === [] && $path !== '' && $this->isFile($sourceDisk, $path)) {
            return [$path];
        }

        return $files;
    }

    /**
     * exists() is also true for a directory, which an empty source is.
     */
    private function isFile(Filesystem $disk, string $path): bool
    {
        return $disk instanceof FilesystemAdapter
            ? $disk->fileExists($path)
            : $disk->exists($path);
    }

    private function isTooYoung(int $mtime, int $minimumAgeSeconds): bool
    {
        if ($minimumAgeSeconds === 0) {
            return false;
        }

        return Carbon::createFromTimestamp($mtime)->addSeconds($minimumAgeSeconds)->isFuture();
    }

    private function matchesSuccessfulStat(
        string $definition,
        string $path,
        int $size,
        int $mtime,
    ): bool {
        $file = SyncFile::query()
            ->where('definition', $definition)
            ->where('path', $path)
            ->where('size', $size)
            ->where('mtime', $mtime)
            ->where('status', SyncFileStatus::Completed->value)
            ->latest('id')
            ->first();

        return $file instanceof SyncFile && ! $this->recordFile->replacedSince($file, $path);
    }

    private function record(
        string $definition,
        string $checksum,
        string $path,
        string $filename,
        int $size,
        int $mtime,
        bool $dryRun,
    ): SyncFile {
        return ($this->recordFile)($definition, $checksum, [
            'path' => $path,
            'filename' => $filename,
            'size' => $size,
            'mtime' => $mtime,
            'status' => SyncFileStatus::Pending,
            'first_seen_at' => now(),
            'last_processed_at' => null,
        ], $dryRun);
    }
}
