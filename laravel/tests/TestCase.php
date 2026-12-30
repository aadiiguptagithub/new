<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        // Some requests set their own time limit (exports, uploads). On Windows that limit counts
        // real seconds and stays on the whole test run, so a slow queue-worker test later on was
        // killed half way. Every test starts again without a limit.
        set_time_limit(0);

        parent::setUp();
    }
}
