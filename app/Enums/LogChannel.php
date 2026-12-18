<?php

namespace App\Enums;

enum LogChannel: string
{
    /** JSON lines for every refresh request, attempt, deferral and failure (config/logging.php). */
    case Refresh = 'refresh';
}
