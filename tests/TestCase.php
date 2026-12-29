<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Livewire\Livewire;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        // Livewire remembers in a static that a page showed a component, and would add its scripts to the next test's page.
        Livewire::flushState();

        parent::tearDown();
    }
}
