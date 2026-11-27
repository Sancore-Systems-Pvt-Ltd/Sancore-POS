<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        if ($app->configurationIsCached() || ! $app->environment('testing')) {
            throw new RuntimeException('Clear the configuration cache and run tests in the testing environment.');
        }

        return $app;
    }
}
