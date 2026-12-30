<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Wttks\JaHoliday\Events\HolidaysUpdated;
use Wttks\JaHoliday\Events\HolidayUpdateFailed;
use Wttks\JaHoliday\Events\HolidayUpdateRejected;
use Wttks\JaHoliday\Facades\JaHoliday;
use Wttks\JaHoliday\HolidayChangeSet;
use Wttks\JaHoliday\HolidayUpdater;
use Wttks\JaHoliday\JaHolidayServiceProvider;
use Wttks\JaHoliday\Notifications\HolidayUpdateNotification;
use Wttks\JaHoliday\Review\HolidayChangeReviewer;
use Wttks\JaHoliday\Review\ReviewResult;
use Wttks\JaHoliday\Tests\Support\UnlinkFailure;

class UpdateHolidaysCommandTest extends TestCase
{
    private const URL = 'https://www8.cao.go.jp/chosei/shukujitsu/syukujitsu.csv';

    private function fakeResponse(string $body, int $status = 200): void
    {
        Http::fake([self::URL => Http::response($body, $status)]);
    }

    private function fakeEvents(): void
    {
        Event::fake([HolidaysUpdated::class, HolidayUpdateRejected::class, HolidayUpdateFailed::class]);
    }

    private function pendingPath(): string
    {
        return $this->storageCsv.'.pending';
    }

    private function assertNoTempFiles(): void
    {
        $this->assertSame([], glob(dirname($this->storageCsv).'/*.tmp.*') ?: []);
    }

    /**
     * 天皇誕生日（2027-02-23）を消したデータ（機械判定は件数が減るので止める）
     *
     * @return array<string, string>
     */
    private function withoutEmperorsBirthday(): array
    {
        $holidays = $this->bundled();
        unset($holidays['2027-02-23']);

        return $holidays;
    }

    // ── 変更なし・初回 ──

    public function test_初回は同梱と同じでも保存し_変更なしと出す(): void
    {
        $this->fakeEvents();
        $raw = (string) file_get_contents(JaHolidayServiceProvider::BUNDLED_CSV);
        $this->fakeResponse($raw);

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('変更はありません: 1067件（1955〜2027年）')
            ->assertExitCode(0);

        $this->assertSame($raw, file_get_contents($this->storageCsv));
        $this->assertSame($this->storageCsv, JaHoliday::sourcePath());
        Http::assertSent(fn (Request $request): bool => $request->url() === self::URL);
        Event::assertNothingDispatched();
        $this->assertNoTempFiles();
    }

    public function test_設定の取得元を使う(): void
    {
        config(['ja-holiday.source_url' => 'https://example.test/holidays.csv']);
        Http::fake(['https://example.test/holidays.csv' => Http::response($this->csvOf($this->bundled()))]);

        $this->artisan('ja-holiday:update')->assertExitCode(0);
    }

    // ── 変更あり：取り込む ──

    public function test_新しい年が増えたら機械判定で取り込み_イベントを1回出す(): void
    {
        $this->fakeEvents();
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('更新しました: 1084件（1955〜2028年）')
            ->expectsOutputToContain('追加 2028-01-01 元日')
            ->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
        Event::assertDispatchedTimes(HolidaysUpdated::class, 1);
        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => count($e->changes->added) === 17 && ! $e->forced && $e->review->approved);
        Event::assertNotDispatched(HolidayUpdateFailed::class);
    }

    public function test_年明けに来年分を補う取得も取り込む(): void
    {
        CarbonImmutable::setTestNow('2028-01-10 10:00:00 Asia/Tokyo');
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('追加 2028-01-01 元日')->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
    }

    public function test_今日以降の日付の移動は件数が同じなら取り込む(): void
    {
        $this->fakeResponse($this->csvOf($this->movedUmiNoHi()));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('削除 2027-07-19 海の日')
            ->expectsOutputToContain('追加 2027-07-20 海の日')
            ->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHoliday('2027-07-20'));
    }

    // ── 変更あり：止める・--force ──

    public function test_止めたデータを保留し_forceは取り直さずその保留データを入れる(): void
    {
        $this->fakeEvents();
        $this->putStorage($this->csvOf($this->bundled()));
        $before = file_get_contents($this->storageCsv);
        $stopped = $this->csvOf($this->withoutEmperorsBirthday());
        // 2回目に取得すれば「元日を消したデータ」が返る＝--force が取り直したら元日が消える
        $other = $this->bundled();
        unset($other['2027-01-01']);
        Http::fake([self::URL => Http::sequence()->push($stopped)->push($this->csvOf($other))]);

        $id = HolidayUpdater::pendingId($stopped, $this->bundled());
        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('17件 → 16件に減って')
            ->expectsOutputToContain('削除 2027-02-23 天皇誕生日')
            ->expectsOutputToContain("--force={$id}")
            ->assertExitCode(1);
        $this->assertSame($before, file_get_contents($this->storageCsv));
        $this->assertSame($stopped, file_get_contents($this->pendingPath()));
        Event::assertDispatchedTimes(HolidayUpdateRejected::class, 1);
        Event::assertDispatched(HolidayUpdateRejected::class, fn (HolidayUpdateRejected $e): bool => $e->pendingId === $id);
        Event::assertNotDispatched(HolidaysUpdated::class);
        Event::assertNotDispatched(HolidayUpdateFailed::class);

        $this->artisan('ja-holiday:update', ['--force' => $id])
            ->expectsOutputToContain('削除 2027-02-23 天皇誕生日')
            ->assertExitCode(0);

        Http::assertSentCount(1);
        $this->assertSame($stopped, file_get_contents($this->storageCsv));
        $this->assertNull(JaHoliday::name('2027-02-23'));
        $this->assertSame('元日', JaHoliday::name('2027-01-01'));
        $this->assertFileDoesNotExist($this->pendingPath());
        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => $e->forced);
    }

    public function test_値なしのforceは取得せず失敗し_保留データを残す(): void
    {
        $this->putStorage($this->csvOf($this->bundled()));
        file_put_contents($this->pendingPath(), $this->csvOf($this->withoutEmperorsBirthday()));
        $this->fakeResponse($this->csvOf($this->bundled()));

        foreach ([null, '', ' '] as $value) {
            $this->artisan('ja-holiday:update', ['--force' => $value])
                ->expectsOutputToContain('識別子を付けてください')
                ->assertExitCode(1);
        }

        Http::assertNothingSent();
        $this->assertFileExists($this->pendingPath());
    }

    public function test_保留データが無いforceは失敗(): void
    {
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update', ['--force' => 'abcd1234'])
            ->expectsOutputToContain('保留データがありません')
            ->assertExitCode(1);

        Http::assertNothingSent();
        $this->assertFileDoesNotExist($this->storageCsv);
    }

    public function test_続けて止まって保留データが入れ替わったら_前の識別子では入らない(): void
    {
        $this->putStorage($this->csvOf($this->bundled()));
        $a = $this->csvOf($this->withoutEmperorsBirthday());
        $other = $this->bundled();
        unset($other['2027-07-19']);
        $b = $this->csvOf($other);
        Http::fake([self::URL => Http::sequence()->push($a)->push($b)]);

        $this->artisan('ja-holiday:update')->assertExitCode(1);   // A を確認してもらう
        $this->artisan('ja-holiday:update')->assertExitCode(1);   // その間に B で止まる

        $this->artisan('ja-holiday:update', ['--force' => HolidayUpdater::pendingId($a, $this->bundled())])
            ->expectsOutputToContain('指定した識別子のときから変わっています')
            ->assertExitCode(1);

        $this->assertTrue(JaHoliday::isHoliday('2027-02-23'));
        $this->assertTrue(JaHoliday::isHoliday('2027-07-19'));

        // B の識別子なら B が入る（大文字・前後の空白も受け付ける）
        $this->artisan('ja-holiday:update', ['--force' => ' '.strtoupper(HolidayUpdater::pendingId($b, $this->bundled())).' '])->assertExitCode(0);
        $this->assertFalse(JaHoliday::isHoliday('2027-07-19'));
    }

    /**
     * --force でも通さないもの（保留データを直接置いて確かめる）
     *
     * @return array<string, array{0: callable(self): string, 1: string}>
     */
    public static function forceでも通さない保留データ(): array
    {
        return [
            '今日より前の変更' => [
                function (self $t): string {
                    $h = $t->bundled();
                    $name = $h['2026-07-20'];
                    unset($h['2026-07-20']);
                    $h['2026-07-21'] = $name;
                    ksort($h);

                    return $t->csvOf($h);
                },
                '今日より前の祝日が変わっています',
            ],
            '同梱より古い' => [fn (self $t): string => $t->csvOf($t->bundledUntil(2026)), '同梱のデータ（2027年まで）より古い'],
            'データの崩れ（年の抜け）' => [
                fn (self $t): string => $t->csvOf(array_filter($t->bundled(), static fn (string $d): bool => ! str_starts_with($d, '2026-'), ARRAY_FILTER_USE_KEY)),
                '2026年が 0件',
            ],
        ];
    }

    /**
     * @param  callable(self): string  $body
     */
    #[DataProvider('forceでも通さない保留データ')]
    public function test_forceでも通さない(callable $body, string $message): void
    {
        $this->putStorage($this->csvOf($this->bundled()));
        $before = file_get_contents($this->storageCsv);
        $raw = $body($this);
        file_put_contents($this->pendingPath(), $raw);
        Http::fake();

        $this->artisan('ja-holiday:update', ['--force' => HolidayUpdater::pendingId($raw, $this->bundled())])
            ->expectsOutputToContain($message)
            ->assertExitCode(1);

        $this->assertSame($before, file_get_contents($this->storageCsv));
        Http::assertNothingSent();
    }

    public function test_止めた変更の日付を過ぎるとforceでも入らない(): void
    {
        $this->putStorage($this->csvOf($this->bundled()));
        $raw = $this->csvOf($this->withoutEmperorsBirthday());
        $this->fakeResponse($raw);
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        CarbonImmutable::setTestNow('2027-03-01 10:00:00 Asia/Tokyo');
        $this->artisan('ja-holiday:update', ['--force' => HolidayUpdater::pendingId($raw, $this->bundled())])
            ->expectsOutputToContain('今日より前の祝日が変わっています（2027-02-23）')
            ->assertExitCode(1);
    }

    public function test_普通に取り込めたら古い保留データを消す(): void
    {
        $this->putStorage($this->csvOf($this->bundled()));
        file_put_contents($this->pendingPath(), $this->csvOf($this->withoutEmperorsBirthday()));
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->assertFileDoesNotExist($this->pendingPath());
    }

    public function test_新しい年の末尾が欠けていたら止める(): void
    {
        // 2028年の末尾2件（11/3・11/23）が欠けた＝15件あるが 11/23 が無い
        $this->fakeResponse($this->csvOf($this->withYear2028Except(['11-03', '11-23'])));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('2028年に 11-23 がありません')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_新しい年の件数が機械判定の基準に足りなければ止める(): void
    {
        // 11/23 はあるが途中が欠けて 14件
        $this->fakeResponse($this->csvOf($this->withYear2028Except(['01-11', '02-11', '03-21'])));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('2028年の祝日が 14件しか')
            ->assertExitCode(1);
    }

    public function test_機械判定の件数の基準は設定を使う(): void
    {
        config(['ja-holiday.rule.min_per_year' => 18]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('2028年の祝日が 17件しか')->assertExitCode(1);
    }

    public function test_今日以降の名前の変更は機械判定では止める(): void
    {
        $next = $this->bundled();
        $next['2027-11-23'] = '勤労感';
        $this->fakeResponse($this->csvOf($next));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('「勤労感謝の日」→「勤労感」')->assertExitCode(1);
    }

    public function test_今日より前の日付が変わっていたら保存せず失敗イベントを1回出す(): void
    {
        $this->fakeEvents();
        $next = $this->bundled();
        $next['2026-12-29'] = '架空の日';
        $this->fakeResponse($this->csvOf($next));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('今日より前の祝日が変わっています（2026-12-29）')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
        $this->assertFileDoesNotExist($this->pendingPath());
        Event::assertDispatchedTimes(HolidayUpdateFailed::class, 1);
        Event::assertNotDispatched(HolidayUpdateRejected::class);
    }

    public function test_今日より前の名前の変更も止める(): void
    {
        $next = $this->bundled();
        $next['2026-01-01'] = '元旦';
        $this->fakeResponse($this->csvOf($next));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています（2026-01-01）')->assertExitCode(1);
    }

    public function test_今日の日付の変更は過去扱いしない(): void
    {
        $next = $this->bundled();
        $next['2026-12-30'] = '今日の祝日';
        $this->fakeResponse($this->csvOf($next));

        $this->artisan('ja-holiday:update')->assertExitCode(0);
    }

    public function test_今日は日本時間で決める(): void
    {
        // UTC では 2027-01-11 16:00＝日本時間 2027-01-12 01:00。成人の日（1/11）は日本時間ではもう過去
        CarbonImmutable::setTestNow('2027-01-11 16:00:00 UTC');
        $next = $this->bundled();
        unset($next['2027-01-11']);
        $this->fakeResponse($this->csvOf($next));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています（2027-01-11）')->assertExitCode(1);
    }

    public function test_取得の間に日付が変われば_変わった後の今日で比べる(): void
    {
        // 取得前は 1/11、取得後は 1/12。1/11（成人の日）の削除は、取得後の今日で比べると過去
        CarbonImmutable::setTestNow('2027-01-11 23:59:59 Asia/Tokyo');
        $next = $this->bundled();
        unset($next['2027-01-11']);
        Http::fake(function () use ($next) {
            CarbonImmutable::setTestNow('2027-01-12 00:00:01 Asia/Tokyo');

            return Http::response($this->csvOf($next));
        });

        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています（2027-01-11）')->assertExitCode(1);
    }

    public function test_確認役の間に日付が変わり過去になった変更は保存しない(): void
    {
        CarbonImmutable::setTestNow('2027-07-19 23:59:59 Asia/Tokyo');
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('ok', 'AI'), '2027-07-20 00:01:00 Asia/Tokyo'));
        config(['ja-holiday.reviewer' => FakeReviewer::class]);
        $this->fakeResponse($this->csvOf($this->movedUmiNoHi()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています（2027-07-19）')->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
    }

    public function test_確認役の間に日付が変わっても_未来の変更なら保存する(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('ok', 'AI'), '2026-12-31 00:01:00 Asia/Tokyo'));
        config(['ja-holiday.reviewer' => FakeReviewer::class]);
        $this->fakeResponse($this->csvOf($this->movedUmiNoHi()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHoliday('2027-07-20'));
    }

    // ── 壊れたデータ（再現した壊れ方） ──

    /**
     * @return array<string, array{0: callable(self): string, 1: string}>
     */
    public static function 壊れた取得結果(): array
    {
        return [
            '2027年が元日だけ（末尾が切れた）' => [
                fn (self $t): string => $t->csvOf(array_filter($t->bundled(), static fn (string $d): bool => $d < '2027-01-02', ARRAY_FILTER_USE_KEY)),
                '2027年が 1件',
            ],
            '2027年の末尾1行が欠けた' => [
                function (self $t): string {
                    $h = $t->bundled();
                    unset($h['2027-11-23']);

                    return $t->csvOf($h);
                },
                '2027年に 11-23 がありません',
            ],
            '2026年が丸ごと抜けた' => [
                fn (self $t): string => $t->csvOf(array_filter($t->bundled(), static fn (string $d): bool => ! str_starts_with($d, '2026-'), ARRAY_FILTER_USE_KEY)),
                '2026年が 0件',
            ],
            '年の誤記（2097年）' => [
                function (self $t): string {
                    $h = $t->bundled();
                    unset($h['2027-10-11']);
                    $h['2097-10-11'] = 'スポーツの日';

                    return $t->csvOf($h);
                },
                '先すぎ',
            ],
            '引用符の閉じ忘れ' => [
                fn (self $t): string => str_replace(
                    mb_convert_encoding("2027/1/1,元日\r\n", 'SJIS-win', 'UTF-8'),
                    mb_convert_encoding("2027/1/1,\"元日\r\n", 'SJIS-win', 'UTF-8'),
                    $t->csvOf($t->bundled()),
                ),
                '祝日名',
            ],
            '1955年が丸ごと抜けた（最初の年が縮む＝過去の変更）' => [
                fn (self $t): string => $t->csvOf(array_filter($t->bundled(), static fn (string $d): bool => ! str_starts_with($d, '1955-'), ARRAY_FILTER_USE_KEY)),
                '今日より前の祝日が変わっています',
            ],
            '見出しに余分な列' => [
                fn (self $t): string => str_replace(
                    mb_convert_encoding('国民の祝日・休日名称', 'SJIS-win', 'UTF-8'),
                    mb_convert_encoding('国民の祝日・休日名称,extra', 'SJIS-win', 'UTF-8'),
                    $t->csvOf($t->bundled()),
                ),
                '見出し',
            ],
            'HTML' => [fn (self $t): string => "<html>メンテナンス中</html>\n", '見出し'],
            '最後の行の祝日名が途中で切れた（改行で終わらない）' => [fn (self $t): string => substr($t->csvOf($t->bundled()), 0, -8), '改行で終わっていません'],
            '件数が少なすぎる' => [fn (self $t): string => $t->rawCsv(['2027/1/1,元日']), '少なすぎ'],
        ];
    }

    /**
     * @param  callable(self): string  $body
     */
    #[DataProvider('壊れた取得結果')]
    public function test_壊れた取得結果は保存せず既存のファイルを残す(callable $body, string $message): void
    {
        $this->putStorage($this->csvOf($this->bundled()));
        $before = file_get_contents($this->storageCsv);
        $this->fakeResponse($body($this));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain($message)
            ->assertExitCode(1);

        $this->assertSame($before, file_get_contents($this->storageCsv));
        $this->assertFileDoesNotExist($this->pendingPath());
        $this->assertNoTempFiles();
    }

    public function test_設定の最低件数ちょうどなら通る(): void
    {
        config(['ja-holiday.min_rows' => 1067]);
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);
    }

    public function test_設定の最低件数に1件足りなければ失敗(): void
    {
        config(['ja-holiday.min_rows' => 1068]);
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('少なすぎ')->assertExitCode(1);
    }

    // ── 取得の失敗 ──

    public function test_HTTPエラーなら失敗し何も書かない(): void
    {
        $this->fakeEvents();
        $this->fakeResponse('error', 500);

        $this->artisan('ja-holiday:update')->expectsOutputToContain('HTTP 500')->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
        Event::assertDispatchedTimes(HolidayUpdateFailed::class, 1);
        Event::assertDispatched(HolidayUpdateFailed::class, fn (HolidayUpdateFailed $e): bool => str_contains($e->message, 'HTTP 500'));
    }

    public function test_部分応答206は受け付けない(): void
    {
        $this->fakeResponse($this->csvOf($this->bundled()), 206);

        $this->artisan('ja-holiday:update')->expectsOutputToContain('HTTP 206')->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
    }

    public function test_接続できなければ失敗(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
    }

    // ── 保存済みの状態 ──

    public function test_比べる基準は保存済み_保存済みより短い取得は止める(): void
    {
        $this->putStorage($this->csvOf($this->withYear2028()));
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('2028年の祝日が 17件 → 0件')->assertExitCode(1);

        $this->assertSame(2028, JaHoliday::lastYear());
    }

    public function test_保存済みが壊れていても同梱と比べて直す(): void
    {
        $this->putStorage('broken');
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('変更はありません')->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHoliday('2027-01-01'));
    }

    public function test_保存済みが同梱より古ければ_変更なしでも書き直す(): void
    {
        $this->putStorage($this->csvOf($this->bundledUntil(2026)));
        $raw = $this->csvOf($this->bundled());
        $this->fakeResponse($raw);

        $this->artisan('ja-holiday:update')->expectsOutputToContain('変更はありません')->assertExitCode(0);

        $this->assertSame($raw, file_get_contents($this->storageCsv));
    }

    public function test_同梱より古い取得は保存しない(): void
    {
        $this->fakeResponse($this->csvOf($this->bundledUntil(2026)));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('同梱のデータ（2027年まで）より古い')->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
        $this->assertFileDoesNotExist($this->pendingPath());
    }

    public function test_別の更新が実行中なら失敗(): void
    {
        $this->fakeResponse($this->csvOf($this->bundled()));
        @mkdir(dirname($this->storageCsv), 0775, true);
        $lock = fopen($this->storageCsv.'.lock', 'c');
        $this->assertNotFalse($lock);
        flock($lock, LOCK_EX);

        try {
            $this->artisan('ja-holiday:update')->expectsOutputToContain('実行中')->assertExitCode(1);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->assertFileDoesNotExist($this->storageCsv);
        Http::assertNothingSent();
    }

    public function test_取得している間もロックを持っている(): void
    {
        $lockedDuringDownload = null;
        Http::fake(function () use (&$lockedDuringDownload) {
            $other = fopen($this->storageCsv.'.lock', 'c');
            $lockedDuringDownload = ! flock($other, LOCK_EX | LOCK_NB);
            fclose($other);

            return Http::response($this->csvOf($this->bundled()));
        });

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->assertTrue($lockedDuringDownload);
    }

    public function test_保存に失敗したら一時ファイルを残さず失敗イベントを出す(): void
    {
        $this->fakeEvents();
        // 保留データの置き場所がディレクトリ（止めたときの rename が失敗する）
        mkdir($this->pendingPath(), 0775, true);
        $this->fakeResponse($this->csvOf($this->withoutEmperorsBirthday()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('保存できませんでした')->assertExitCode(1);

        $this->assertNoTempFiles();
        Event::assertDispatchedTimes(HolidayUpdateFailed::class, 1);
        Event::assertNotDispatched(HolidaysUpdated::class);
        Event::assertNotDispatched(HolidayUpdateRejected::class);
    }

    public function test_保存先がディレクトリなら同梱で上書きせず失敗する(): void
    {
        mkdir($this->storageCsv, 0775, true);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('ファイルとして読めません')->assertExitCode(1);

        $this->assertDirectoryExists($this->storageCsv);
    }

    public function test_保存済みが権限で読めなければ同梱で上書きしない(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root は権限に関係なく読めるため、一般ユーザー（www-data など）で実行して確かめる');
        }
        CarbonImmutable::setTestNow('2027-07-21 10:00:00 Asia/Tokyo');
        $this->putStorage($this->csvOf($this->movedUmiNoHi()));
        chmod($this->storageCsv, 0);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        try {
            $this->artisan('ja-holiday:update')->expectsOutputToContain('読めませんでした')->assertExitCode(1);
        } finally {
            chmod($this->storageCsv, 0664);
        }

        $this->assertSame($this->csvOf($this->movedUmiNoHi()), file_get_contents($this->storageCsv));
    }

    public function test_保存の後に保留データを消せなくても成功のまま(): void
    {
        $this->fakeEvents();
        $this->putStorage($this->csvOf($this->bundled()));
        file_put_contents($this->pendingPath(), $this->csvOf($this->withoutEmperorsBirthday()));
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        UnlinkFailure::$pending = true;

        try {
            $this->artisan('ja-holiday:update')->expectsOutputToContain('更新しました')->assertExitCode(0);
        } finally {
            UnlinkFailure::$pending = false;
        }

        $this->assertSame(2028, JaHoliday::lastYear());
        $this->assertFileExists($this->pendingPath());
        Event::assertDispatchedTimes(HolidaysUpdated::class, 1);
        Event::assertNotDispatched(HolidayUpdateFailed::class);
    }

    public function test_既存ファイルの権限を引き継ぐ(): void
    {
        $this->putStorage($this->csvOf($this->bundled()));
        chmod($this->storageCsv, 0660);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $old = umask(0077);
        try {
            $this->artisan('ja-holiday:update')->assertExitCode(0);
        } finally {
            umask($old);
        }

        clearstatcache();
        $this->assertSame(0660, fileperms($this->storageCsv) & 0777);
        $this->assertSame(0664, fileperms($this->storageCsv.'.lock') & 0777);
    }

    // ── イベントの受け手の例外 ──

    public function test_受け手の例外は更新の結果を変えない(): void
    {
        Exceptions::fake();
        $failed = 0;
        Event::listen(HolidaysUpdated::class, fn () => throw new RuntimeException('listener boom'));
        Event::listen(HolidayUpdateFailed::class, function () use (&$failed): void {
            $failed++;
        });
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->assertSame(2028, JaHoliday::lastYear());
        $this->assertSame(0, $failed);
        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'listener boom');
    }

    public function test_先に登録された受け手が例外を投げてもメールは届く(): void
    {
        Exceptions::fake();
        Notification::fake();
        config(['ja-holiday.notify.mail' => ['admin@example.test']]);
        Event::listen(HolidayUpdateFailed::class, fn () => throw new RuntimeException('listener boom'));
        $this->fakeResponse('error', 500);

        $this->artisan('ja-holiday:update')->assertExitCode(1);

        Notification::assertSentOnDemandTimes(HolidayUpdateNotification::class, 1);
    }

    public function test_例外の報告そのものが失敗しても更新の結果は変わらない(): void
    {
        $this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class)->reportable(function (RuntimeException $e): void {
            throw new \LogicException('report failed');
        });
        Event::listen(HolidaysUpdated::class, fn () => throw new RuntimeException('listener boom'));
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->assertSame(2028, JaHoliday::lastYear());
    }

    public function test_ログが書けなくても更新できる(): void
    {
        \Illuminate\Support\Facades\Log::swap(new class
        {
            /**
             * @param  array<mixed>  $args
             */
            public function __call(string $name, array $args): never
            {
                throw new RuntimeException('log unwritable');
            }
        });
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->assertSame(2028, JaHoliday::lastYear());
    }

    public function test_止めたときの受け手の例外でもforceの案内を出す(): void
    {
        Exceptions::fake();
        Event::listen(HolidayUpdateRejected::class, fn () => throw new RuntimeException('listener boom'));
        $this->fakeResponse($this->csvOf($this->withoutEmperorsBirthday()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('--force')->assertExitCode(1);
    }

    // ── 確認役 ──

    public function test_設定した確認役が認めたら取り込み_根拠を残す(): void
    {
        $this->fakeEvents();
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('改正を確認', 'AI', ['https://www.cao.go.jp/x'])));
        config(['ja-holiday.reviewer' => FakeReviewer::class]);
        $this->fakeResponse($this->csvOf($this->withoutEmperorsBirthday()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('確認役: AI — 改正を確認')->assertExitCode(0);

        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => $e->review->evidence === ['https://www.cao.go.jp/x'] && ! $e->forced);
    }

    public function test_設定した確認役が止めたら機械判定に戻さず止める(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('改正が見つからない', 'AI')));
        config(['ja-holiday.reviewer' => FakeReviewer::class]);
        // 機械判定なら通る変更（新しい年）
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('改正が見つからない')->assertExitCode(1);
    }

    public function test_確認役が使えなければ機械判定に戻す(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(null));
        config(['ja-holiday.reviewer' => FakeReviewer::class]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('機械判定に戻した')->assertExitCode(0);
    }

    public function test_確認役を作れなくても機械判定に戻す(): void
    {
        config(['ja-holiday.reviewer' => BrokenReviewer::class]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('API キーがない')->assertExitCode(0);
    }

    public function test_確認役の設定が誤っていても機械判定に戻す(): void
    {
        config(['ja-holiday.reviewer' => \stdClass::class]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('機械判定に戻した')->assertExitCode(0);
    }

    public function test_確認役を作れなくても変更が無ければ更新できる(): void
    {
        config(['ja-holiday.reviewer' => BrokenReviewer::class]);
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);
    }

    public function test_確認役が使えず機械判定でも止まるものは止める(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(null));
        config(['ja-holiday.reviewer' => FakeReviewer::class]);
        $this->fakeResponse($this->csvOf($this->withoutEmperorsBirthday()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('減って')->assertExitCode(1);
    }

    public function test_変更が無ければ確認役を呼ばない(): void
    {
        $reviewer = new FakeReviewer(ReviewResult::reject('呼ばれてはいけない', 'AI'));
        $this->app->instance(FakeReviewer::class, $reviewer);
        config(['ja-holiday.reviewer' => FakeReviewer::class]);
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->assertSame(0, $reviewer->calls);
    }

    // ── メール ──

    public function test_宛先があれば取り込み_止めた_失敗をメールで知らせる(): void
    {
        Notification::fake();
        config(['ja-holiday.notify.mail' => ['admin@example.test']]);
        Http::fake([self::URL => Http::sequence()
            ->push($this->csvOf($this->withYear2028()))
            ->push($this->csvOf(array_filter($this->withYear2028(), static fn (string $d): bool => $d !== '2028-02-23', ARRAY_FILTER_USE_KEY)))
            ->push('error', 500)]);

        $this->artisan('ja-holiday:update')->assertExitCode(0);   // 取り込み
        $this->artisan('ja-holiday:update')->assertExitCode(1);   // 止めた（件数が減った）
        $this->artisan('ja-holiday:update')->assertExitCode(1);   // 失敗

        Notification::assertSentOnDemandTimes(HolidayUpdateNotification::class, 3);
        Notification::assertSentOnDemand(
            HolidayUpdateNotification::class,
            fn (HolidayUpdateNotification $n, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'admin@example.test'
                && str_contains((string) $n->toMail($notifiable)->subject, '取り込みませんでした'),
        );
    }

    public function test_宛先ごとに送り_1件の誤りで他の宛先に届かなくならない(): void
    {
        Exceptions::fake();
        config(['mail.default' => 'array', 'ja-holiday.notify.mail' => ['ok@example.test', 'bad', ' ok2@example.test ', 'ok@example.test']]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertCount(2, $messages);
        $to = array_map(static fn ($m): string => $m->getOriginalMessage()->getTo()[0]->getAddress(), iterator_to_array($messages));
        $this->assertSame(['ok@example.test', 'ok2@example.test'], array_values($to));
        Exceptions::assertReportedCount(1);
        $this->assertSame(2028, JaHoliday::lastYear());
    }

    public function test_メールは日本語の挨拶で_取り込みと失敗の件名が分かる(): void
    {
        $changes = new HolidayChangeSet([], ['2028-01-01' => '元日'], self::TODAY);
        $updated = (new HolidayUpdateNotification(new \Wttks\JaHoliday\Events\HolidaysUpdated($changes, ReviewResult::approve('ok', '機械判定'))))->toMail(new AnonymousNotifiable);
        $failed = (new HolidayUpdateNotification(new HolidayUpdateFailed('HTTP 500')))->toMail(new AnonymousNotifiable);

        $this->assertSame('祝日データのお知らせ', $updated->greeting);
        $this->assertNotSame('', (string) $updated->salutation);
        $this->assertStringContainsString('更新しました', (string) $updated->subject);
        $this->assertStringContainsString('追加 2028-01-01 元日', implode("\n", $updated->introLines));
        $this->assertStringContainsString('失敗しました', (string) $failed->subject);
        $this->assertStringContainsString('HTTP 500', implode("\n", $failed->introLines));
        $this->assertStringContainsString('書き換えていません', implode("\n", $failed->introLines));
    }

    public function test_止めたときのメールにforceの識別子と変更が載る(): void
    {
        $changes = new HolidayChangeSet(['2027-02-23' => '天皇誕生日'], [], self::TODAY);
        $mail = (new HolidayUpdateNotification(new HolidayUpdateRejected($changes, ReviewResult::reject('減った', '機械判定'), 'ab12cd34')))
            ->toMail(new AnonymousNotifiable);

        $text = implode("\n", $mail->introLines);
        $this->assertStringContainsString('取り込みませんでした', (string) $mail->subject);
        $this->assertStringContainsString('--force=ab12cd34', $text);
        $this->assertStringContainsString('削除 2027-02-23 天皇誕生日', $text);
    }

    public function test_forceで取り込んだメールはそう書く(): void
    {
        $changes = new HolidayChangeSet(['2027-02-23' => '天皇誕生日'], [], self::TODAY);
        $forced = (new HolidayUpdateNotification(new HolidaysUpdated($changes, ReviewResult::approve('ok', 'force'), true)))->toMail(new AnonymousNotifiable);
        $normal = (new HolidayUpdateNotification(new HolidaysUpdated($changes, ReviewResult::approve('ok', '機械判定'), false)))->toMail(new AnonymousNotifiable);

        $this->assertStringContainsString('--force で取り込みました', implode("\n", $forced->introLines));
        $this->assertStringNotContainsString('--force', implode("\n", $normal->introLines));
    }

    public function test_メールでは祝日名や理由をマークダウンとして解釈しない(): void
    {
        $changes = new HolidayChangeSet([], ['2028-01-01' => '[確認はこちら](https://evil.example/x)'], self::TODAY);
        $review = ReviewResult::approve('**強調**', 'AI', ['[x](https://evil.example/y)']);
        $html = (string) (new HolidayUpdateNotification(new HolidaysUpdated($changes, $review)))->toMail(new AnonymousNotifiable)->render();

        $this->assertStringNotContainsString('href="https://evil.example', $html);
        $this->assertStringNotContainsString('<strong>強調', $html);
        $this->assertStringContainsString('[確認はこちら]', $html);
    }

    public function test_根拠に文字列以外が入ってもメールが送れる(): void
    {
        $review = ReviewResult::approve('ok', 'AI', [['url' => 'https://www.cao.go.jp/x'], 123]);

        $this->assertSame(['{"url":"https://www.cao.go.jp/x"}', '123'], $review->evidence);

        $changes = new HolidayChangeSet([], ['2028-01-01' => '元日'], self::TODAY);
        $mail = (new HolidayUpdateNotification(new HolidaysUpdated($changes, $review)))->toMail(new AnonymousNotifiable);
        $this->assertStringContainsString('cao.go.jp', implode("\n", $mail->introLines));
    }

    public function test_宛先が無ければメールを送らない(): void
    {
        Notification::fake();
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        Notification::assertNothingSent();
    }

    public function test_変更が無ければメールを送らない(): void
    {
        Notification::fake();
        config(['ja-holiday.notify.mail' => ['admin@example.test']]);
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);

        Notification::assertNothingSent();
    }
}

/**
 * 作るときに失敗する確認役（API キーが無い想定）
 */
final class BrokenReviewer implements HolidayChangeReviewer
{
    public function __construct()
    {
        throw new RuntimeException('API キーがない');
    }

    public function review(HolidayChangeSet $changes): ReviewResult
    {
        return ReviewResult::approve('', '');
    }
}
