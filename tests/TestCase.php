<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Any HTTP call a test has not faked fails, instead of reaching Zoom, Microsoft Graph or Converge.
        Http::preventStrayRequests();
    }
}
