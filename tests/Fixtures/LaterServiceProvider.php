<?php

declare(strict_types=1);

namespace DevtimeLtd\LaravelAxiomLog\Tests\Fixtures;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class LaterServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen([JobProcessed::class, JobExceptionOccurred::class], function (): void {
            Log::channel('axiom')->info('attempt ended');
        });

        Event::listen(Looping::class, fn (): bool => false);
    }
}
