<?php

namespace App\Enums;

/**
 * Laravel Context keys shared between the code that sets them and the code that reads them.
 */
enum ContextKey: string
{
    case WorkloadRun = 'workload_run';
    case AttemptId = 'attempt_id';
}
