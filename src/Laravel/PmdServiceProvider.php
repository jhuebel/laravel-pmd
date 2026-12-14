<?php

declare(strict_types=1);

namespace Jhuebel\Pmd\Laravel;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Jhuebel\Pmd\Laravel\Console\CheckCommand;
use Jhuebel\Pmd\Pmd;

final class PmdServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/pmd.php', 'pmd');

        $this->app->singleton(Pmd::class, fn ($app) => new Pmd($app['config']->get('pmd.html', [])));
        $this->app->alias(Pmd::class, 'pmd');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../../config/pmd.php' => config_path('pmd.php')], 'pmd-config');
            $this->commands([CheckCommand::class]);
        }

        // @pmd($document) prints a PmdDocument, or PMD source, as HTML.
        Blade::directive('pmd', fn (string $expression) => "<?php echo app(\\Jhuebel\\Pmd\\Pmd::class)->html($expression); ?>");
    }
}
