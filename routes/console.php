<?php

use App\Models\RefreshAttempt;
use Illuminate\Support\Facades\Schedule;

Schedule::command('profiles:refresh-due')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('model:prune', ['--model' => RefreshAttempt::class])->daily()->onOneServer();
Schedule::command('horizon:snapshot')->everyFiveMinutes();
