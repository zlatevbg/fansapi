<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('profiles:dispatch-due')->everyMinute()->withoutOverlapping()->onOneServer();
