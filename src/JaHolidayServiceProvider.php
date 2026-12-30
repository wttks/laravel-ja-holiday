<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

use Illuminate\Support\ServiceProvider;
use Wttks\JaHoliday\Console\Commands\UpdateHolidaysCommand;

class JaHolidayServiceProvider extends ServiceProvider
{
    /** パッケージ同梱の祝日 CSV（取得前・取得できないときに使う） */
    public const BUNDLED_CSV = __DIR__.'/../resources/data/syukujitsu.csv';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ja-holiday.php', 'ja-holiday');

        $this->app->singleton(JaHoliday::class, function ($app): JaHoliday {
            $config = $app['config'];

            return new JaHoliday(
                new HolidayCsvParser,
                (string) ($config->get('ja-holiday.storage_path') ?? storage_path('app/ja-holiday/syukujitsu.csv')),
                self::BUNDLED_CSV,
            );
        });

        $this->app->bind(HolidayUpdater::class, function ($app): HolidayUpdater {
            $config = $app['config'];

            return new HolidayUpdater(
                $app->make(JaHoliday::class),
                new HolidayCsvParser,
                (string) $config->get('ja-holiday.source_url'),
                (int) $config->get('ja-holiday.timeout', 30),
                (int) $config->get('ja-holiday.min_rows', 500),
            );
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/ja-holiday.php' => config_path('ja-holiday.php'),
        ], 'ja-holiday-config');

        if ($this->app->runningInConsole()) {
            $this->commands([
                UpdateHolidaysCommand::class,
            ]);
        }
    }
}
