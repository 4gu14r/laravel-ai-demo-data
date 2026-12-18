<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests;

use Aguiar\LaravelAiDemoData\LaravelAiDemoDataServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            LaravelAiDemoDataServiceProvider::class,
        ];
    }
}
