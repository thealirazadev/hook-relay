<?php

namespace Tests;

use App\Security\HostResolver;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeHostResolver;

abstract class TestCase extends BaseTestCase
{
    protected FakeHostResolver $hosts;

    protected function setUp(): void
    {
        parent::setUp();

        // Destination vetting resolves hostnames; never hit real DNS in tests.
        $this->hosts = new FakeHostResolver;
        $this->app->instance(HostResolver::class, $this->hosts);
    }
}
