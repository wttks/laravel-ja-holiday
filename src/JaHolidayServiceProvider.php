<?php

declare(strict_types=1);

namespace Wttks\JaHoliday;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Wttks\JaHoliday\Console\Commands\UpdateHolidaysCommand;
use Wttks\JaHoliday\Events\HolidaysUpdated;
use Wttks\JaHoliday\Events\HolidayUpdateFailed;
use Wttks\JaHoliday\Events\HolidayUpdateRejected;
use Wttks\JaHoliday\Listeners\SendHolidayUpdateMail;
use Wttks\JaHoliday\Review\HolidayChangeReviewer;
use Wttks\JaHoliday\Review\RuleBasedReviewer;

class JaHolidayServiceProvider extends ServiceProvider
{
    /** パッケージ同梱の祝日 CSV（取得前・保存済みより新しいときに使う） */
    public const BUNDLED_CSV = __DIR__.'/../resources/data/syukujitsu.csv';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ja-holiday.php', 'ja-holiday');

        $this->app->bind(HolidayDataValidator::class, function ($app): HolidayDataValidator {
            $config = $app['config'];

            return new HolidayDataValidator(
                (int) $config->get('ja-holiday.min_rows', 500),
                (int) $config->get('ja-holiday.min_per_year', 9),
                (int) $config->get('ja-holiday.max_years_ahead', 2),
                array_values((array) $config->get('ja-holiday.required_dates', ['01-01', '11-23'])),
            );
        });

        $this->app->singleton(JaHoliday::class, function ($app): JaHoliday {
            return new JaHoliday(
                new HolidayCsvParser,
                $app->make(HolidayDataValidator::class),
                (string) ($app['config']->get('ja-holiday.storage_path') ?? storage_path('app/ja-holiday/syukujitsu.csv')),
                self::BUNDLED_CSV,
            );
        });

        $this->app->bind(RuleBasedReviewer::class, function ($app): RuleBasedReviewer {
            $config = $app['config'];

            return new RuleBasedReviewer(
                (int) $config->get('ja-holiday.rule.min_per_year', 15),
                (int) $config->get('ja-holiday.rule.since_year', 2000),
            );
        });

        $this->app->bind(HolidayChangeReviewer::class, function ($app): HolidayChangeReviewer {
            $class = $app['config']->get('ja-holiday.reviewer');
            if ($class === null || $class === '') {
                return $app->make(RuleBasedReviewer::class);
            }

            $reviewer = $app->make((string) $class);
            if (! $reviewer instanceof HolidayChangeReviewer) {
                throw new InvalidArgumentException('ja-holiday.reviewer は HolidayChangeReviewer を実装したクラスにしてください: '.$class);
            }

            return $reviewer;
        });

        $this->app->bind(HolidayUpdater::class, function ($app): HolidayUpdater {
            return new HolidayUpdater(
                $app->make(JaHoliday::class),
                new HolidayCsvParser,
                $app->make(HolidayDataValidator::class),
                // 確認役は変更があるときだけ作る（AI の準備に失敗しても、変更なしの更新は止めない）
                static fn (): HolidayChangeReviewer => $app->make(HolidayChangeReviewer::class),
                $app->make(RuleBasedReviewer::class),
                $app->make(Dispatcher::class),
                (string) $app['config']->get('ja-holiday.source_url'),
                (int) $app['config']->get('ja-holiday.timeout', 30),
            );
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/ja-holiday.php' => config_path('ja-holiday.php'),
        ], 'ja-holiday-config');

        // 宛先が無ければリスナーの中で何もしない
        Event::listen(HolidaysUpdated::class, SendHolidayUpdateMail::class);
        Event::listen(HolidayUpdateRejected::class, SendHolidayUpdateMail::class);
        Event::listen(HolidayUpdateFailed::class, SendHolidayUpdateMail::class);

        if ($this->app->runningInConsole()) {
            $this->commands([
                UpdateHolidaysCommand::class,
            ]);
        }
    }
}
