<?php

declare(strict_types=1);

namespace DevtimeLtd\LaravelAxiomLog;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\ServiceProvider;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\TaskTerminated;
use Laravel\Octane\Events\TickTerminated;

/**
 * Flushes any AxiomHandler buffers on long-lived process boundaries (queue
 * jobs, worker loops and shutdown, Octane request/task/tick termination) so low-volume
 * records are not retained indefinitely waiting on the batch threshold.
 */
class LaravelAxiomLogServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Console\ShipCommand::class, Console\DaemonCommand::class]);
        }

        $events = $this->app['events'];

        $flush = static function (): void {
            foreach (AxiomHandler::instances() as $handler) {
                $handler->flush();
            }
        };

        // Looping stops at the first listener to return a value, so this one is not deferred.
        $events->listen(Looping::class, $flush);

        $this->app->booted(static function () use ($events, $flush): void {
            $events->listen(JobProcessed::class, $flush);
            $events->listen(JobExceptionOccurred::class, $flush);
            $events->listen(WorkerStopping::class, $flush);

            foreach ([RequestTerminated::class, TaskTerminated::class, TickTerminated::class] as $octaneEvent) {
                if (class_exists($octaneEvent)) {
                    $events->listen($octaneEvent, $flush);
                }
            }
        });
    }
}
