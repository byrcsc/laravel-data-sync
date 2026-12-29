<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Exceptions;

final class AtomicRunRejectedException extends DataSyncException
{
    public static function for(string $definition, int $failed): self
    {
        return new self("[{$definition}] is atomic() and [{$failed}] of its rows failed, so none of the file was written.");
    }
}
