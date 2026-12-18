<?php

namespace App\Enums;

enum QueueName: string
{
    /** Profile refreshes, so other work can never sit in front of them (or behind them). */
    case Refresh = 'refresh';

    case Default = 'default';
}
