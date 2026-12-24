<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // PHP tests must not depend on a frontend build; CI builds the frontend in its own job.
        $this->withoutVite();
    }
}
