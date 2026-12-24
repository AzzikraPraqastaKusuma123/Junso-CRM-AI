<?php

namespace App\Providers;

use App\Support\RuntimeSettings;
use Illuminate\Support\ServiceProvider;

class RuntimeSettingsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RuntimeSettings::apply();
    }
}
