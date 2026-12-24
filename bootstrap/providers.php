<?php

use App\Providers\AppServiceProvider;
use App\Providers\NotAppServiceProvider;
use App\Providers\RuntimeSettingsServiceProvider;

return [
    AppServiceProvider::class,
    NotAppServiceProvider::class,
    RuntimeSettingsServiceProvider::class,
];
