<?php

namespace DevtimeLtd\LaravelAxiomLog\Tests;

use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** @var list<class-string<\Illuminate\Support\ServiceProvider>> */
    private array $laterProviders = [];

    protected function getPackageProviders($app): array
    {
        return [
            \DevtimeLtd\LaravelAxiomLog\LaravelAxiomLogServiceProvider::class,
            ...$this->laterProviders,
        ];
    }

    /** @param  class-string<\Illuminate\Support\ServiceProvider>  $provider */
    public function rebootWithLaterProvider(string $provider): void
    {
        $this->laterProviders = [$provider];
        $this->refreshApplication();
    }
}
