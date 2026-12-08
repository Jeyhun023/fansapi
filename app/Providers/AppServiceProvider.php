<?php

namespace App\Providers;

use App\Workload\KillWorkerAfterSave;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Lazy loading, unknown attributes and discarded values throw an
        // exception during development instead of going unnoticed.
        Model::shouldBeStrict(! $this->app->isProduction());

        if (config('workload.enabled')) {
            Event::listen(MessageLogged::class, KillWorkerAfterSave::class);
        }
    }
}
