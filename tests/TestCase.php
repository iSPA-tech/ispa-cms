<?php

namespace Tests;

// Test doubles that must exist before any test runs in a process: PHP binds an unqualified function call the first time
// it runs, so a namespaced override loaded later (with its test file, under pest --parallel) would never be used.
// Every Laravel test extends this class, so this file loads first in every process.
require_once dirname(__DIR__) . '/cms/Core/tests/Support/WidgetPublisherWriteFaults.php';

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;
}
