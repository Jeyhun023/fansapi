<?php

namespace App\Providers;

use App\Workload\KillWorkerAfterSave;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (config('workload.enabled')) {
            Event::listen(MessageLogged::class, KillWorkerAfterSave::class);
        }
    }
}
