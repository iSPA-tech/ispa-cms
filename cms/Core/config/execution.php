<?php

/*
 * Durable execution (Core execution standard). Read as `core.execution.*` (merged by the module service provider).
 */
return [
    // Days a failed outbox message waits for a person. After that its payload is deleted, because it can hold personal data;
    // the row stays as proof that the message was not delivered.
    'failed_message_days' => max(1, (int) env('CORE_FAILED_MESSAGE_DAYS', 90)),
];
