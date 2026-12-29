<?php

declare(strict_types=1);

namespace ByRcsc\LaravelDataSync\Actions;

use ByRcsc\LaravelDataSync\Events\SyncEvent;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Throwable;

/**
 * Tells listeners about a run. Events are synchronous, so a listener that throws
 * is reported to the application's exception handler and the run carries on.
 */
final readonly class DispatchRunEvent
{
    public function __construct(
        private Dispatcher $events,
        private ExceptionHandler $exceptions,
    ) {}

    public function __invoke(SyncEvent $event): void
    {
        try {
            $this->events->dispatch($event);
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);
        }
    }
}
