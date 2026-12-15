<?php

namespace App\Providers;

use App\Models\ModelStagePart;
use App\Models\ModelStagePrintConfig;
use App\Models\ModelStageScanType;
use App\Models\StageValidationRule;
use App\Observers\ModelStageConfigObserver;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        ModelStagePart::observe(ModelStageConfigObserver::class);
        ModelStageScanType::observe(ModelStageConfigObserver::class);
        ModelStagePrintConfig::observe(ModelStageConfigObserver::class);
        StageValidationRule::observe(ModelStageConfigObserver::class);
    }
}
