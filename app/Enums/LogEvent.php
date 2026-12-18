<?php

namespace App\Enums;

/**
 * Message of every refresh log line; one grep per event follows a profile, job or account.
 */
enum LogEvent: string
{
    case Requested = 'refresh.requested';
    case DispatchDue = 'refresh.dispatch.due';
    case AttemptStarted = 'refresh.attempt.started';
    case AttemptFinished = 'refresh.attempt.finished';
    case AccountCooldown = 'refresh.account.cooldown';
    case JobDeferred = 'refresh.job.deferred';
    case JobSuperseded = 'refresh.job.superseded';
    case JobExpired = 'refresh.job.expired';
    case JobFailed = 'refresh.job.failed';
}
