<?php

/**
 * Fault injection for LegacyWidgetArtifactSetPublisherTest: a namespaced `file_put_contents` that the publisher's
 * unqualified calls resolve to, so a short or failed Blade write can be simulated without changing production code.
 *
 * Loaded by tests/TestCase.php, before any test runs. PHP binds an unqualified function call the first time it
 * runs; under pest --parallel a worker could run another Widget test that publishes before it loaded the publisher
 * test file, and the publisher then kept calling the global function (2026-12-05). Without the $GLOBALS switches set by
 * that test it only counts Blade writes and writes as usual.
 */

namespace Cms\Core\Services\Widget;

function file_put_contents($filename, $data, $flags = 0, $context = null)
{
    if (!str_contains((string) $filename, '.blade.php')) {
        return \file_put_contents($filename, $data, $flags, $context);
    }

    $GLOBALS['__wasp_write_count'] = ($GLOBALS['__wasp_write_count'] ?? 0) + 1;
    $callIndex = $GLOBALS['__wasp_write_count'];

    if (($GLOBALS['__wasp_fail_write_at'] ?? null) === $callIndex) {
        return false;
    }

    if (($GLOBALS['__wasp_short_write_at'] ?? null) === $callIndex) {
        $truncated = substr((string) $data, 0, max(0, strlen((string) $data) - 1));

        return \file_put_contents($filename, $truncated);
    }

    return \file_put_contents($filename, $data, $flags, $context);
}
