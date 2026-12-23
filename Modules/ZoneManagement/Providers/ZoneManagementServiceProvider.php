<?php

namespace Modules\ZoneManagement\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Database\Eloquent\Factory;
use Modules\ZoneManagement\Entities\Zone;
use Modules\ZoneManagement\Observers\ZoneObserver;

class ZoneManagementServiceProvider extends ServiceProvider
{
    /**
     * @var string $moduleName
     */
    protected $moduleName = 'ZoneManagement';

    /**
     * @var string $moduleNameLower
     */
    protected $moduleNameLower = 'zonemanagement';

    /**
     * Boot the application events.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerTranslations();
        $this->registerConfig();
        $this->registerViews();
        $this->loadMigrationsFrom(module_path($this->moduleName, 'Database/Migrations'));
        Zone::observe(ZoneObserver::class);
        // A driver arrives in another city: told what E-Ride does there, once the answer has left.
        \Illuminate\Support\Facades\Event::listen(\Modules\ZoneManagement\Events\DriverChangedCity::class, fn($e) => \App\Lib\AfterAnswer::run(
            fn() => app(\Modules\UserManagement\Service\DriverPresence::class)->arrived($e->driverId, $e->cityId)));
        if ($this->app->runningInConsole()) {
            $this->commands([
                \Modules\ZoneManagement\Console\SafetyTick::class,
                \Modules\ZoneManagement\Console\CitiesSeed::class,
                \Modules\ZoneManagement\Console\CitiesRetag::class,
                \Modules\ZoneManagement\Console\CitiesLearn::class,
                \Modules\ZoneManagement\Console\CityRehearse::class,
            ]);
        }
    }

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {
        $this->app->register(RouteServiceProvider::class);
    }

    /**
     * Register config.
     *
     * @return void
     */
    protected function registerConfig()
    {
        $this->publishes([
            module_path($this->moduleName, 'Config/config.php') => config_path($this->moduleNameLower . '.php'),
        ], 'config');
        $this->mergeConfigFrom(
            module_path($this->moduleName, 'Config/config.php'), $this->moduleNameLower
        );
    }

    /**
     * Register views.
     *
     * @return void
     */
    public function registerViews()
    {
        $viewPath = resource_path('views/modules/' . $this->moduleNameLower);

        $sourcePath = module_path($this->moduleName, 'Resources/views');

        $this->publishes([
            $sourcePath => $viewPath
        ], ['views', $this->moduleNameLower . '-module-views']);

        $this->loadViewsFrom(array_merge($this->getPublishableViewPaths(), [$sourcePath]), $this->moduleNameLower);
    }

    /**
     * Register translations.
     *
     * @return void
     */
    public function registerTranslations()
    {
        $langPath = resource_path('lang/modules/' . $this->moduleNameLower);

        if (is_dir($langPath)) {
            $this->loadTranslationsFrom($langPath, $this->moduleNameLower);
        } else {
            $this->loadTranslationsFrom(module_path($this->moduleName, 'Resources/lang'), $this->moduleNameLower);
        }
    }

    /**
     * Get the services provided by the provider.
     *
     * @return array
     */
    public function provides()
    {
        return [];
    }

    private function getPublishableViewPaths(): array
    {
        $paths = [];
        foreach (\Config::get('view.paths') as $path) {
            if (is_dir($path . '/modules/' . $this->moduleNameLower)) {
                $paths[] = $path . '/modules/' . $this->moduleNameLower;
            }
        }
        return $paths;
    }
}
