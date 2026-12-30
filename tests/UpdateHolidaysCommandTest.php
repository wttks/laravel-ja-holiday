<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Wttks\JaHoliday\Events\HolidaysUpdated;
use Wttks\JaHoliday\Events\HolidayUpdateFailed;
use Wttks\JaHoliday\Events\HolidayUpdateRejected;
use Wttks\JaHoliday\Facades\JaHoliday;
use Wttks\JaHoliday\HolidayChangeSet;
use Wttks\JaHoliday\JaHolidayServiceProvider;
use Wttks\JaHoliday\Notifications\HolidayUpdateNotification;
use Wttks\JaHoliday\Review\HolidayChangeReviewer;
use Wttks\JaHoliday\Review\ReviewResult;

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

    private function assertNoTempFiles(): void
    {
        $this->assertSame([], glob(dirname($this->storageCsv).'/*.tmp.*') ?: []);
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

    public function test_新しい年が増えたら機械判定で取り込み_イベントを出す(): void
    {
        $this->fakeEvents();
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('更新しました: 1084件（1955〜2028年）')
            ->expectsOutputToContain('追加 2028-01-01 元日')
            ->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => count($e->changes->added) === 17 && ! $e->forced && $e->review->approved);
    }

    public function test_今日以降の日付の移動は件数が同じなら取り込む(): void
    {
        $next = $this->bundled();
        unset($next['2027-11-23']);
        $next['2027-11-24'] = '勤労感謝の日';
        $this->fakeResponse($this->csvOf($next));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('削除 2027-11-23 勤労感謝の日')
            ->expectsOutputToContain('追加 2027-11-24 勤労感謝の日')
            ->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHoliday('2027-11-24'));
    }

    // ── 変更あり：止める ──

    public function test_今日以降の祝日が減ったら止め_forceなら取り込む(): void
    {
        $this->fakeEvents();
        $this->putStorage($this->csvOf($this->bundled()));
        $before = file_get_contents($this->storageCsv);
        $next = $this->bundled();
        unset($next['2027-02-23']);
        $this->fakeResponse($this->csvOf($next));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('17件 → 16件に減って')
            ->expectsOutputToContain('削除 2027-02-23 天皇誕生日')
            ->expectsOutputToContain('--force')
            ->assertExitCode(1);
        $this->assertSame($before, file_get_contents($this->storageCsv));
        Event::assertDispatched(HolidayUpdateRejected::class);
        Event::assertNotDispatched(HolidaysUpdated::class);

        $this->artisan('ja-holiday:update', ['--force' => true])->assertExitCode(0);
        $this->assertNull(JaHoliday::name('2027-02-23'));
        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => $e->forced);
    }

    public function test_新しい年が途中で切れていたら止める(): void
    {
        // 2028年が 10件（年ごとの下限 9件は越えるが、機械判定の 15件に足りない）
        $this->fakeResponse($this->csvOf($this->withYear2028(10)));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('2028年の祝日が 10件しか')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_今日より前の日付が変わっていたらforceでも保存しない(): void
    {
        $this->fakeEvents();
        $next = $this->bundled();
        $next['2026-12-29'] = '架空の日';
        $this->fakeResponse($this->csvOf($next));

        $this->artisan('ja-holiday:update', ['--force' => true])
            ->expectsOutputToContain('今日より前の祝日が変わっています（2026-12-29）')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
        Event::assertDispatched(HolidayUpdateFailed::class);
    }

    public function test_今日の日付の変更は過去扱いしない(): void
    {
        $next = $this->bundled();
        $next['2026-12-30'] = '今日の祝日';
        $this->fakeResponse($this->csvOf($next));

        $this->artisan('ja-holiday:update')->assertExitCode(0);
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
            '2026年が丸ごと抜けた' => [
                fn (self $t): string => $t->csvOf(array_filter($t->bundled(), static fn (string $d): bool => ! str_starts_with($d, '2026-'), ARRAY_FILTER_USE_KEY)),
                '2026年が 0件',
            ],
            '年の誤記（2097年）' => [
                function (self $t): string {
                    $h = $t->bundled();
                    unset($h['2027-11-23']);
                    $h['2097-11-23'] = '勤労感謝の日';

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
            'HTML' => [fn (self $t): string => '<html>メンテナンス中</html>', '見出し'],
            '件数が少なすぎる' => [fn (self $t): string => $t->rawCsv(['2027/1/1,元日']), '少なすぎ'],
        ];
    }

    /**
     * @param  callable(self): string  $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('壊れた取得結果')]
    public function test_壊れた取得結果は保存せず既存のファイルを残す(callable $body, string $message): void
    {
        $this->putStorage($this->csvOf($this->bundled()));
        $before = file_get_contents($this->storageCsv);
        $this->fakeResponse($body($this));

        $this->artisan('ja-holiday:update', ['--force' => true])
            ->expectsOutputToContain($message)
            ->assertExitCode(1);

        $this->assertSame($before, file_get_contents($this->storageCsv));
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

    public function test_保存済みが壊れていても同梱と比べて直す(): void
    {
        $this->putStorage('broken');
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);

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

    public function test_保存済みが壊れていても同梱より短い取得は止める(): void
    {
        $this->putStorage('broken');
        $this->fakeResponse($this->csvOf($this->bundledUntil(2026)));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('減って')->assertExitCode(1);
    }

    public function test_保存済みが無くても同梱より短い取得は止める(): void
    {
        $this->fakeResponse($this->csvOf($this->bundledUntil(2026)));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027年の祝日が 17件 → 0件')->assertExitCode(1);

        $this->assertFileDoesNotExist($this->storageCsv);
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
    }

    public function test_保存に失敗したら一時ファイルを残さない(): void
    {
        // 保存先がディレクトリ（rename が失敗する）
        mkdir($this->storageCsv, 0775, true);
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('保存できませんでした')->assertExitCode(1);

        $this->assertNoTempFiles();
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
    }

    // ── 確認役 ──

    public function test_設定した確認役が認めたら取り込み_根拠を残す(): void
    {
        $this->fakeEvents();
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('改正を確認', 'AI', ['https://www.cao.go.jp/x'])));
        config(['ja-holiday.reviewer' => FakeReviewer::class]);
        $next = $this->bundled();
        unset($next['2027-02-23']);
        $this->fakeResponse($this->csvOf($next));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('確認役: AI — 改正を確認')->assertExitCode(0);

        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => $e->review->evidence === ['https://www.cao.go.jp/x']);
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

    public function test_確認役が使えず機械判定でも止まるものは止める(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(null));
        config(['ja-holiday.reviewer' => FakeReviewer::class]);
        $next = $this->bundled();
        unset($next['2027-02-23']);
        $this->fakeResponse($this->csvOf($next));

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
            ->push('error', 500)]);
        $this->artisan('ja-holiday:update')->assertExitCode(0);
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        Notification::assertSentOnDemandTimes(HolidayUpdateNotification::class, 2);
        Notification::assertSentOnDemand(
            HolidayUpdateNotification::class,
            function (HolidayUpdateNotification $n, array $channels, AnonymousNotifiable $notifiable): bool {
                return $notifiable->routes['mail'] === ['admin@example.test'];
            },
        );
    }

    public function test_止めたときのメールにforceの案内と変更が載る(): void
    {
        $changes = new HolidayChangeSet(['2027-02-23' => '天皇誕生日'], [], self::TODAY);
        $mail = (new HolidayUpdateNotification(new HolidayUpdateRejected($changes, ReviewResult::reject('減った', '機械判定'))))
            ->toMail(new AnonymousNotifiable);

        $text = implode("\n", $mail->introLines);
        $this->assertStringContainsString('取り込みませんでした', (string) $mail->subject);
        $this->assertStringContainsString('--force', $text);
        $this->assertStringContainsString('削除 2027-02-23 天皇誕生日', $text);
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
 * テスト用の確認役（null なら使えない＝例外）
 */
final class FakeReviewer implements HolidayChangeReviewer
{
    public int $calls = 0;

    public function __construct(private readonly ?ReviewResult $result) {}

    public function review(HolidayChangeSet $changes): ReviewResult
    {
        $this->calls++;

        return $this->result ?? throw new RuntimeException('AI が使えない');
    }
}
