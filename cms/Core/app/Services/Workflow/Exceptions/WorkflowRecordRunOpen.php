<?php

namespace Cms\Core\Services\Workflow\Exceptions;

/**
 * Raised by WorkflowProjectRunService::start(): the record the run is started on already has a run of this workflow
 * that has not ended (running, or waiting for a person).
 *
 * It is a kind of "already running", so every caller that skips an already running project skips this one too.
 *
 * @package Cms\Core\Services\Workflow\Exceptions
 * @since   2026.12 (2026-12-07)
 */
class WorkflowRecordRunOpen extends WorkflowAlreadyRunning
{
    /**
     * Machine-readable reason returned to the admin API.
     */
    public const CODE = 'workflow_record_run_open';

    public function __construct(string $message = 'This record already has a run of this workflow that has not ended.')
    {
        parent::__construct($message);
    }
}
