<?php

declare(strict_types=1);

namespace Unwahas\Tool;

use Illuminate\Support\ServiceProvider;
use Unwahas\Tool\Console\Commands\{
    FindBladeClass,
    FindDataDoc,
    FindDto,
    FindDtoTs,
    FindEnumFilter,
    FindEnumSort,
    FindFileLines,
    FindFun,
    FindHelper,
    FindInertiaProps,
    FindLayout,
    FindLog,
    FindLogging,
    FindModelOptimize,
    FindOptimize,
    FindResponse,
    FindSort,
    FindTable,
    FindTestCommand,
    FindText,
    FindTryCatch
};

final class ToolServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/unwahas-tool-config.php', 'unwahas-tool-config');

        $this->app->singleton(Example::class, function (): Example {
            return new Example();
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/unwahas-tool-config.php' => config_path('unwahas-tool-config.php'),
            ], 'unwahas-tool-config');

            $this->commands([
                FindBladeClass::class,
                FindDataDoc::class,
                FindDto::class,
                FindDtoTs::class,
                FindEnumFilter::class,
                FindEnumSort::class,
                FindFileLines::class,
                FindFun::class,
                FindHelper::class,
                FindInertiaProps::class,
                FindLayout::class,
                FindLog::class,
                FindLogging::class,
                FindModelOptimize::class,
                FindOptimize::class,
                FindResponse::class,
                FindSort::class,
                FindTable::class,
                FindTestCommand::class,
                FindText::class,
                FindTryCatch::class,
            ]);
        }
    }
}
