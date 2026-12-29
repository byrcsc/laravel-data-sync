<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync;

use ByRcsc\LaravelDataSync\Actions\DiscoverFiles;
use ByRcsc\LaravelDataSync\Actions\FetchApiSnapshot;
use ByRcsc\LaravelDataSync\Actions\FetchDatabaseSnapshot;
use ByRcsc\LaravelDataSync\Actions\ProcessFile;
use ByRcsc\LaravelDataSync\Actions\StartRun;
use ByRcsc\LaravelDataSync\Actions\TransferFile;
use ByRcsc\LaravelDataSync\Data\DiscoveryResult;
use ByRcsc\LaravelDataSync\Data\RunReport;
use ByRcsc\LaravelDataSync\Data\RunResult;
use ByRcsc\LaravelDataSync\Definitions\ApiSyncDefinition;
use ByRcsc\LaravelDataSync\Definitions\DatabaseSyncDefinition;
use ByRcsc\LaravelDataSync\Definitions\Definition;
use ByRcsc\LaravelDataSync\Definitions\DefinitionValidator;
use ByRcsc\LaravelDataSync\Definitions\SyncDefinition;
use ByRcsc\LaravelDataSync\Definitions\TransferDefinition;
use ByRcsc\LaravelDataSync\Definitions\TransferDefinitionValidator;
use ByRcsc\LaravelDataSync\Exceptions\InvalidDefinitionException;
use ByRcsc\LaravelDataSync\Jobs\ProcessFileJob;
use ByRcsc\LaravelDataSync\Jobs\TransferFileJob;
use ByRcsc\LaravelDataSync\Models\SyncFile;
use ByRcsc\LaravelDataSync\Support\ConfigurationValidator;
use ByRcsc\LaravelDataSync\Support\QueueOptions;
use Throwable;

final class SyncManager
{
    public function __construct(
        private readonly ConfigurationValidator $configuration,
        private readonly DefinitionValidator $definitions,
        private readonly TransferDefinitionValidator $transferDefinitions,
        private readonly DiscoverFiles $discoverFiles,
        private readonly FetchApiSnapshot $fetchApiSnapshot,
        private readonly FetchDatabaseSnapshot $fetchDatabaseSnapshot,
        private readonly ProcessFile $processFile,
        private readonly TransferFile $transferFile,
        private readonly StartRun $startRun,
        private readonly QueueOptions $queueOptions,
    ) {}

    /**
     * @return array<string, Definition>
     */
    public function registered(): array
    {
        $definitions = $this->configuration->resolve();

        foreach ($definitions as $definition) {
            if ($definition instanceof SyncDefinition) {
                $this->definitions->validate($definition);
            } elseif ($definition instanceof TransferDefinition) {
                $this->transferDefinitions->validate($definition);
            }
        }

        return $definitions;
    }

    public function definition(string $name): Definition
    {
        $definition = $this->registered()[$name] ?? null;

        if (! $definition instanceof Definition) {
            throw InvalidDefinitionException::unknownName($name);
        }

        return $definition;
    }

    /**
     * @return array<string, Definition>
     */
    public function enabled(): array
    {
        return array_filter(
            $this->registered(),
            function (Definition $definition): bool {
                $override = config("data-sync.overrides.{$definition->name()}.enabled", true);

                return $override !== false;
            },
        );
    }

    public function run(
        string $name,
        bool $force = false,
        bool $dryRun = false,
    ): RunReport {
        $definition = $this->definition($name);
        $discovery = $this->collect($definition, $force, $dryRun);
        $runs = [];
        $failure = null;

        foreach ($discovery->files as $file) {
            try {
                $runs[] = $this->process($definition, $file, $dryRun);
            } catch (Throwable $exception) {
                // The file's own run records its failure, so the files after it
                // still get their turn.
                $failure ??= $exception;
            }
        }

        if ($failure instanceof Throwable) {
            throw $failure;
        }

        return new RunReport(
            definition: $name,
            runs: $runs,
            discovered: count($discovery->files),
            skipped: $discovery->skipped,
            deferred: $discovery->deferred,
            locked: $discovery->locked,
        );
    }

    public function queue(string $name, bool $force = false): RunReport
    {
        $definition = $this->definition($name);
        $discovery = $this->collect($definition, $force);
        $runs = [];

        foreach ($discovery->files as $file) {
            $run = $this->startRun->createPending($definition, $file);
            $job = $definition instanceof TransferDefinition
                ? new TransferFileJob($run->id)
                : new ProcessFileJob($run->id);
            $job->onConnection($this->queueOptions->connection($definition));
            $job->onQueue($this->queueOptions->queue($definition));
            dispatch($job);
            $current = $run->fresh() ?? $run;
            $runs[] = new RunResult(
                run: $current,
                status: $current->status,
                writeStrategy: $current->write_strategy,
                total: $current->rows_total,
                created: $current->rows_created,
                updated: $current->rows_updated,
                skipped: $current->rows_skipped,
                failed: $current->rows_failed,
            );
        }

        return new RunReport(
            definition: $name,
            runs: $runs,
            discovered: count($discovery->files),
            skipped: $discovery->skipped,
            deferred: $discovery->deferred,
            locked: $discovery->locked,
        );
    }

    private function process(Definition $definition, SyncFile $file, bool $dryRun): RunResult
    {
        return match (true) {
            $definition instanceof TransferDefinition => ($this->transferFile)($definition, $file, dryRun: $dryRun),
            $definition instanceof SyncDefinition => ($this->processFile)($definition, $file, dryRun: $dryRun),
            default => throw InvalidDefinitionException::unknownName($definition->name()),
        };
    }

    /**
     * An API or database definition produces its own payload by fetching it;
     * every other definition finds one already sitting on a disk.
     */
    private function collect(Definition $definition, bool $force, bool $dryRun = false): DiscoveryResult
    {
        return match (true) {
            $definition instanceof ApiSyncDefinition => ($this->fetchApiSnapshot)($definition, $force, $dryRun),
            $definition instanceof DatabaseSyncDefinition => ($this->fetchDatabaseSnapshot)($definition, $force, $dryRun),
            default => ($this->discoverFiles)($definition, $force, $dryRun),
        };
    }
}
