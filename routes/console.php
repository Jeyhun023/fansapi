<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('profiles:refresh-due')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
