<?php

declare(strict_types=1);

namespace Wttks\JaHoliday\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Wttks\JaHoliday\Events\HolidaysUpdated;
use Wttks\JaHoliday\Events\HolidayUpdateFailed;
use Wttks\JaHoliday\Events\HolidayUpdateRejected;
use Wttks\JaHoliday\Events\HolidayUpdateStaged;
use Wttks\JaHoliday\Events\HolidayUpdateStagedCancelled;
use Wttks\JaHoliday\Facades\JaHoliday;
use Wttks\JaHoliday\HolidayChangeSet;
use Wttks\JaHoliday\HolidayUpdater;
use Wttks\JaHoliday\Notifications\HolidayUpdateNotification;
use Wttks\JaHoliday\Review\ReviewResult;
use Wttks\JaHoliday\Tests\Support\UnlinkFailure;
use Wttks\JaHoliday\Review\HolidayChangeReviewer;

/**
 * 待ってから反映するモード（settle_days）。今日は 2026-12-30、7日待つ＝2027-01-06 に反映
 */
class SettleDaysTest extends TestCase
{
    private const URL = 'https://www8.cao.go.jp/chosei/shukujitsu/syukujitsu.csv';

    private FakeReviewer $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ja-holiday.settle_days' => 7]);
        // 日付の計算を単純にするため年末年始も数える（年末年始を除く数え方は別のテストで確かめる）
        config(['ja-holiday.settle_excluded_days' => []]);
        $this->reviewer = new FakeReviewer(ReviewResult::approve('改正を確認', 'AI', ['https://www.cao.go.jp/x']));
        $this->app->instance(FakeReviewer::class, $this->reviewer);
        config(['ja-holiday.reviewer' => FakeReviewer::class]);
        $this->putStorage($this->csvOf($this->bundled()));
        Event::fake([HolidaysUpdated::class, HolidayUpdateRejected::class, HolidayUpdateFailed::class, HolidayUpdateStaged::class, HolidayUpdateStagedCancelled::class]);
    }

    private function fakeResponse(string $body): void
    {
        Http::fake([self::URL => Http::response($body)]);
    }

    private function at(string $date): void
    {
        CarbonImmutable::setTestNow($date.' 04:00:00 Asia/Tokyo');
    }

    private function stagedPath(): string
    {
        return $this->storageCsv.'.staged.json';
    }

    /**
     * @param  array<string, string>  $add
     * @return array<string, string>
     */
    private function bundledWith(array $add): array
    {
        $h = $this->bundled() + $add;
        ksort($h);

        return $h;
    }

    public function test_変更は反映待ちにし_保存しない(): void
    {
        $before = file_get_contents($this->storageCsv);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('反映待ちにしました: 2027-01-06 以降')
            ->expectsOutputToContain('追加 2028-01-01 元日')
            ->assertExitCode(0);

        $this->assertSame($before, file_get_contents($this->storageCsv));
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
        $this->assertFileExists($this->stagedPath());
        Event::assertDispatchedTimes(HolidayUpdateStaged::class, 1);
        Event::assertDispatched(HolidayUpdateStaged::class, fn (HolidayUpdateStaged $e): bool => $e->applyOn === '2027-01-06');
        Event::assertNotDispatched(HolidaysUpdated::class);
    }

    public function test_待つ間は同じ中身なら確認役を呼ばず知らせも出さない_反映日の前日までは待つ(): void
    {
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->at('2027-01-05');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);

        $this->assertSame(1, $this->reviewer->calls);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
        Event::assertDispatchedTimes(HolidayUpdateStaged::class, 1);
        Event::assertNotDispatched(HolidaysUpdated::class);
    }

    public function test_反映日ちょうどに同じ中身なら反映し_反映待ちを消す(): void
    {
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('更新しました')
            ->expectsOutputToContain('2026-12-30 に見つけた変更を、7日待って反映しました')
            ->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
        $this->assertFileDoesNotExist($this->stagedPath());
        $this->assertSame(1, $this->reviewer->calls);
        Event::assertDispatchedTimes(HolidaysUpdated::class, 1);
        Event::assertNotDispatched(HolidayUpdateStagedCancelled::class);
        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => $e->review->reviewer === 'AI'
            && $e->review->evidence === ['https://www.cao.go.jp/x']
            && str_contains($e->note, '7日待って'));
    }

    public function test_待つ間に中身が変われば確認役に渡し直し_数え直す(): void
    {
        $fixed = $this->movedInYear2028();
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($this->withYear2028()))->push($this->csvOf($fixed))->push($this->csvOf($fixed))]);

        $this->artisan('ja-holiday:update')->assertExitCode(0);
        $this->at('2027-01-03');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-10 以降')->assertExitCode(0);

        $this->assertSame(2, $this->reviewer->calls);
        Event::assertDispatchedTimes(HolidayUpdateStaged::class, 2);

        $this->at('2027-01-06');   // 最初の反映日。数え直したのでまだ
        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_待つ間に変更が無くなれば反映待ちを捨てる(): void
    {
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($this->withYear2028()))->push($this->csvOf($this->bundled()))]);

        $this->artisan('ja-holiday:update')->assertExitCode(0);
        $this->at('2027-01-02');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('変更はありません')->assertExitCode(0);

        $this->assertFileDoesNotExist($this->stagedPath());
        Event::assertNotDispatched(HolidaysUpdated::class);
    }

    public function test_反映日より前の日付の変更を含むなら待たない(): void
    {
        $this->fakeResponse($this->csvOf($this->bundledWith(['2027-01-05' => '臨時の休日'])));

        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('反映する日（2027-01-06）までの日付の変更を含むため、待たずに反映しました')
            ->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHoliday('2027-01-05'));
        $this->assertFileDoesNotExist($this->stagedPath());
        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => str_contains($e->note, '待たずに'));
        Event::assertNotDispatched(HolidayUpdateStaged::class);
    }

    public function test_反映日当日の日付の変更も待たない_翌日の変更は待つ(): void
    {
        Http::fake([self::URL => Http::sequence()
            ->push($this->csvOf($this->bundledWith(['2027-01-07' => '臨時の休日'])))
            ->push($this->csvOf($this->bundledWith(['2027-01-06' => '臨時の休日'])))]);

        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);
        $this->assertFalse(JaHoliday::isHoliday('2027-01-07'));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('待たずに反映しました')->assertExitCode(0);
        $this->assertTrue(JaHoliday::isHoliday('2027-01-06'));
    }

    public function test_削除や名前の変更の日付も待つかどうかの判定に入る(): void
    {
        // 成人の日（2027-01-11）を 01-20 へ動かす：削除日 01-11 は反映日（01-13）より前
        $this->at('2027-01-06');
        $moved = $this->bundled();
        unset($moved['2027-01-11']);
        $moved['2027-01-20'] = '成人の日';
        ksort($moved);
        // 2027-02-11 の名前を変えて 03-01 に追加：名前の変更日 02-11 は反映日（01-13）より後＝待つ
        $renamed = $this->bundledWith(['2027-03-01' => '臨時の休日']);
        $renamed['2027-02-11'] = '建国記念日';
        $early = $this->bundledWith(['2027-03-01' => '臨時の休日']);
        $early['2027-01-01'] = '元旦';
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($moved))->push($this->csvOf($renamed))->push($this->csvOf($early))]);

        $this->artisan('ja-holiday:update')->expectsOutputToContain('待たずに反映しました')->assertExitCode(0);
        $this->assertSame('成人の日', JaHoliday::name('2027-01-20'));

        // 名前の変更を含む変更（機械判定なら止まるので確認役が認める前提）。いちばん前の日 02-11 が反映日より後なので待つ
        $this->putStorage($this->csvOf($this->bundled()));
        $this->at('2026-12-30');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);

        $this->artisan('ja-holiday:update')->expectsOutputToContain('待たずに反映しました')->assertExitCode(0);
        $this->assertSame('元旦', JaHoliday::name('2027-01-01'));
    }

    public function test_反映日に動かなくても翌日以降の最初の更新で反映する(): void
    {
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->at('2027-01-09');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('7日待って反映しました')->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
    }

    public function test_反映日の取得が失敗しても_翌日に過去の変更扱いにせず反映する(): void
    {
        $raw = $this->csvOf($this->bundledWith(['2027-01-08' => '臨時の休日']));
        Http::fake([self::URL => Http::sequence()->push($raw)->push('error', 500)->push($raw)]);

        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);
        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->assertExitCode(1);
        $this->assertFileExists($this->stagedPath());

        // 01-09：01-08 の追加はもう過去だが、見つけた日（12-30）には未来だった同じ中身なので入れる
        $this->at('2027-01-09');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('7日待って反映しました')->assertExitCode(0);
        $this->assertTrue(JaHoliday::isHoliday('2027-01-08'));
    }

    public function test_反映待ちと違う中身でも過去の変更なら止まる(): void
    {
        $past = $this->withYear2028();
        $past['2026-12-29'] = '架空の日';
        ksort($past);
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($this->withYear2028()))->push($this->csvOf($past))->push($this->csvOf($this->withYear2028()))]);
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->at('2027-01-05');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています')->assertExitCode(1);

        // 違う中身が届いたので前の反映待ちは捨て、元の中身に戻ったら数え直す
        $this->assertFileDoesNotExist($this->stagedPath());
        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降')->assertExitCode(0);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_待つ日数は設定どおり_1日なら翌日に反映(): void
    {
        config(['ja-holiday.settle_days' => 1]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('2026-12-31 以降')->assertExitCode(0);
        $this->at('2026-12-31');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('1日待って反映しました')->assertExitCode(0);
    }

    public function test_待つ間に日数の設定を変えたら_確認役に聞き直して数え直す(): void
    {
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        config(['ja-holiday.settle_days' => 0]);
        $reviewer = new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI'));
        $this->app->instance(FakeReviewer::class, $reviewer);
        $this->artisan('ja-holiday:update')->expectsOutputToContain('根拠が無い')->assertExitCode(1);

        $this->assertSame(1, $reviewer->calls);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_日数0で止めた変更は_日数を1以上に変えても_その日から数え直す(): void
    {
        config(['ja-holiday.settle_days' => 0]);
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->expectsOutputToContain('自動では反映しません')->assertExitCode(1);

        config(['ja-holiday.settle_days' => 7]);
        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降の更新で反映します')->assertExitCode(1);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_保存済みが壊れていたら待たずに直す(): void
    {
        $this->putStorage('broken');
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('保存済みの祝日データが壊れていたため、待たずに反映しました')->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-01-01'));
    }

    public function test_反映待ちにしたら前に止めた保留データを捨てる(): void
    {
        $x = $this->bundled();
        unset($x['2027-02-23']);
        $rawX = $this->csvOf($x);
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        Http::fake([self::URL => Http::sequence()->push($rawX)->push($this->csvOf($this->withYear2028()))]);
        $this->artisan('ja-holiday:update')->assertExitCode(1);
        $this->assertFileExists($this->storageCsv.'.pending');

        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('ok', 'AI')));
        $this->at('2026-12-31');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);

        $this->assertFileDoesNotExist($this->storageCsv.'.pending');
        $this->artisan('ja-holiday:update', ['--force' => HolidayUpdater::pendingId($rawX, $this->bundled())])->expectsOutputToContain('保留データがありません')->assertExitCode(1);
        $this->assertTrue(JaHoliday::isHoliday('2027-02-23'));
    }

    public function test_機械判定に戻した判断で待っていたら_翌日に本来の確認役へ聞き直す(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(null));   // AI が使えない
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);
        $this->assertTrue((bool) json_decode((string) file_get_contents($this->stagedPath()), true)['review']['fallback']);

        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('改正が見つからない', 'AI')));
        $this->at('2026-12-31');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('改正が見つからない')->assertExitCode(1);

        // 止めた判断に置き換わる。初めて止めた日から数え直す（止めた知らせを出す前に日数が過ぎないように）
        $record = json_decode((string) file_get_contents($this->stagedPath()), true);
        $this->assertFalse($record['review']['approved']);
        $this->assertSame('2026-12-31', $record['since']);
        $this->assertFileExists($this->storageCsv.'.pending');
    }

    public function test_機械判定に戻した判断のまま反映したら_その印を残す(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(null));
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('機械判定に戻した')->assertExitCode(0);

        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => $e->review->fallback);
    }

    public function test_本来の確認役に聞き直して認められたら_見つけた日はそのまま(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(null));
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('改正を確認', 'AI')));
        $this->at('2027-01-02');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-06 以降')->assertExitCode(0);
        $data = json_decode((string) file_get_contents($this->stagedPath()), true);
        $this->assertSame('2026-12-30', $data['since']);
        $this->assertFalse($data['review']['fallback']);
        Event::assertDispatchedTimes(HolidayUpdateStaged::class, 1);
    }

    public function test_確認役の例外に壊れた文字があっても反映待ちにできる(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(null, null, "timeout\xff"));
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);

        $this->assertIsArray(json_decode((string) file_get_contents($this->stagedPath()), true));
    }

    public function test_止めている間は毎回確認役に聞き直して知らせ_識別子と見つけた日は変えない(): void
    {
        $reviewer = new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI'));
        $this->app->instance(FakeReviewer::class, $reviewer);
        $raw = $this->csvOf($this->withYear2028());
        Http::fake([self::URL => Http::sequence()->push($raw)->push($raw."\r\n")->push($this->csvOf($this->movedInYear2028()))]);

        $this->artisan('ja-holiday:update')->assertExitCode(1);
        $this->at('2026-12-31');
        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('--force='.HolidayUpdater::pendingId($raw, $this->bundled()))
            ->expectsOutputToContain('2027-01-06 以降の更新で反映します')
            ->assertExitCode(1);

        $this->assertSame(2, $reviewer->calls);
        Event::assertDispatchedTimes(HolidayUpdateRejected::class, 2);
        $this->assertSame($raw, file_get_contents($this->storageCsv.'.pending'));

        // 中身が変われば数え直す
        $this->at('2027-01-01');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-08 以降の更新で反映します')->assertExitCode(1);
        $this->assertSame(3, $reviewer->calls);
        Event::assertDispatchedTimes(HolidayUpdateRejected::class, 3);
    }

    public function test_待つ間に変更が無くなれば取り下げを知らせる(): void
    {
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($this->withYear2028()))->push($this->csvOf($this->bundled()))->push($this->csvOf($this->bundled()))]);
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->at('2027-01-02');
        $this->artisan('ja-holiday:update')->assertExitCode(0);
        $this->at('2027-01-03');
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        Event::assertDispatchedTimes(HolidayUpdateStagedCancelled::class, 1);
    }

    public function test_改行だけ違う同じ中身は数え直さない(): void
    {
        $raw = $this->csvOf($this->withYear2028());
        Http::fake([self::URL => Http::sequence()->push($raw)->push($raw."\r\n")]);
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('7日待って反映しました')->assertExitCode(0);
        $this->assertSame(1, $this->reviewer->calls);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function おかしな見つけた日(): array
    {
        return [
            'ゼロ埋めなし' => ['2026-1-1'],
            '実在しない日' => ['2026-02-30'],
            '月日が範囲外' => ['2026-99-99'],
            '今日より後' => ['2028-12-30'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('おかしな見つけた日')]
    public function test_反映待ちの記録の見つけた日がおかしければ数え直す(string $since): void
    {
        $this->fakeResponse($this->csvOf($this->movedUmiNoHi()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);
        $data = json_decode((string) file_get_contents($this->stagedPath()), true);
        $data['since'] = $since;
        file_put_contents($this->stagedPath(), json_encode($data));

        $this->at('2026-12-31');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-07 以降')->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHoliday('2027-07-19'));
        $this->assertSame(2, $this->reviewer->calls);
    }

    public function test_反映待ちの記録の理由が文字列でなければ数え直す(): void
    {
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);
        $data = json_decode((string) file_get_contents($this->stagedPath()), true);
        $data['review']['reason'] = ['x'];
        file_put_contents($this->stagedPath(), json_encode($data));

        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降')->assertExitCode(0);
    }

    public function test_反映待ち_待って反映のコマンド出力とメールに確認役と理由が載る(): void
    {
        Notification::fake();
        config(['ja-holiday.notify.mail' => ['admin@example.test']]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('確認役: AI — 改正を確認')->assertExitCode(0);
        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        Notification::assertSentOnDemand(HolidayUpdateNotification::class, function (HolidayUpdateNotification $n, array $c, AnonymousNotifiable $to): bool {
            $mail = $n->toMail($to);

            return str_contains((string) $mail->subject, '更新しました') && str_contains(implode("\n", $mail->introLines), '7日待って反映しました');
        });
    }

    public function test_確認役の結果の壊れた文字は置き換える(): void
    {
        $review = new ReviewResult(true, "timeout\xff", "AI\xfe", ["https://x\xff"]);

        $this->assertTrue(mb_check_encoding($review->reason, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($review->reviewer, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($review->evidence[0], 'UTF-8'));
        $this->assertStringStartsWith('timeout', $review->reason);
    }

    public function test_取り下げのメール(): void
    {
        $mail = (new HolidayUpdateNotification(new HolidayUpdateStagedCancelled))->toMail(new AnonymousNotifiable);

        $this->assertStringContainsString('取り下げました', (string) $mail->subject);
    }

    public function test_年明けに今年の分を補うときは待たない(): void
    {
        $this->at('2028-01-10');
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('待たずに反映しました')->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
    }

    public function test_待つ間に確認役が止めたら反映待ちを捨て_保留にする(): void
    {
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($this->withYear2028()))->push($this->csvOf($this->movedInYear2028()))]);
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $this->at('2027-01-02');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('根拠が無い')->assertExitCode(1);

        // 中身が変わったので、止めた判断として見つけた日から数え直す
        $record = json_decode((string) file_get_contents($this->stagedPath()), true);
        $this->assertFalse($record['review']['approved']);
        $this->assertSame('2027-01-02', $record['since']);
        $this->assertFileExists($this->storageCsv.'.pending');
    }

    public function test_forceは待たずに反映する(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $raw = $this->csvOf($this->withYear2028());
        $this->fakeResponse($raw);
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $this->artisan('ja-holiday:update', ['--force' => HolidayUpdater::pendingId($raw, $this->bundled())])->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => $e->forced && $e->note === '');
    }

    public function test_反映待ちの記録が壊れていたら数え直す(): void
    {
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);
        file_put_contents($this->stagedPath(), '{broken');

        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降')->assertExitCode(0);

        $this->assertSame(2, $this->reviewer->calls);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_止めた判断が記録されていたら使わず数え直す(): void
    {
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);
        $data = json_decode((string) file_get_contents($this->stagedPath()), true);
        $data['review']['approved'] = false;
        file_put_contents($this->stagedPath(), json_encode($data));

        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);

        $this->assertSame(2, $this->reviewer->calls);
    }

    public function test_比べた元のデータが変わっていたら数え直す(): void
    {
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        // 待つ間に別の変更が保存された（--force など）
        $this->putStorage($this->csvOf($this->movedUmiNoHi()));
        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降')->assertExitCode(0);

        $this->assertSame(2, $this->reviewer->calls);
    }

    public function test_待つ日数が0なら今までどおりすぐ反映(): void
    {
        config(['ja-holiday.settle_days' => 0]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('更新しました')->doesntExpectOutputToContain('待って')->assertExitCode(0);

        $this->assertFileDoesNotExist($this->stagedPath());
    }

    public function test_待つ日数がマイナスなら0として扱う(): void
    {
        config(['ja-holiday.settle_days' => -3]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('更新しました')->assertExitCode(0);
    }

    public function test_変更が無ければ待たずに保存だけ(): void
    {
        unlink($this->storageCsv);
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('変更はありません')->assertExitCode(0);

        $this->assertFileExists($this->storageCsv);
        $this->assertSame(0, $this->reviewer->calls);
    }

    public function test_反映待ちのメールに反映予定日と変更が載る(): void
    {
        Notification::fake();
        config(['ja-holiday.notify.mail' => ['admin@example.test']]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->assertExitCode(0);
        $this->at('2027-01-02');
        $this->artisan('ja-holiday:update')->assertExitCode(0);   // 2回目は知らせない

        Notification::assertSentOnDemandTimes(HolidayUpdateNotification::class, 1);
        Notification::assertSentOnDemand(HolidayUpdateNotification::class, function (HolidayUpdateNotification $n, array $c, AnonymousNotifiable $to): bool {
            $mail = $n->toMail($to);
            $text = implode("\n", $mail->introLines);

            return str_contains((string) $mail->subject, '2027-01-06 に反映予定')
                && str_contains($text, '追加 2028-01-01 元日')
                && str_contains($text, '数え直します');
        });
    }

    public function test_止めた変更でも_内閣府のデータが同じまま日数が過ぎたら反映する(): void
    {
        Notification::fake();
        config(['ja-holiday.notify.mail' => ['a***@example.test']]);
        $reviewer = new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI'));
        $this->app->instance(FakeReviewer::class, $reviewer);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-06 以降の更新で反映します')->assertExitCode(1);
        Event::assertDispatched(HolidayUpdateRejected::class, fn (HolidayUpdateRejected $e): bool => $e->autoApplyOn === '2027-01-06');
        Notification::assertSentOnDemand(HolidayUpdateNotification::class, function (HolidayUpdateNotification $n, array $c, AnonymousNotifiable $to): bool {
            return str_contains(implode("\n", $n->toMail($to)->introLines), '2027-01-06 以降の更新で反映します');
        });

        // 反映日の前日はまだ止める
        $this->at('2027-01-05');
        $this->artisan('ja-holiday:update')->assertExitCode(1);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));

        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')
            ->expectsOutputToContain('確認役は止めましたが、内閣府のデータが 2026-12-30 から7日変わらなかったため反映しました')
            ->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
        $this->assertSame(3, $reviewer->calls);
        $this->assertFileDoesNotExist($this->stagedPath());
        $this->assertFileDoesNotExist($this->storageCsv.'.pending');
        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => ! $e->review->approved && ! $e->forced);
    }

    public function test_止めた変更で待つ間に日付が来るものは_自動では反映しない(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $h = $this->bundled() + ['2027-01-05' => '臨時の休日'];
        ksort($h);
        $this->fakeResponse($this->csvOf($h));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('自動では反映しません')->assertExitCode(1);
        Event::assertDispatched(HolidayUpdateRejected::class, fn (HolidayUpdateRejected $e): bool => $e->autoApplyOn === null);

        // 日付を過ぎたら、過去の変更として止める（--force と同じ）
        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています')->assertExitCode(1);
        $this->assertFalse(JaHoliday::isHolidayOrFail('2027-01-05'));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>, 2: string}>
     */
    public static function 年末年始を除く数え方(): array
    {
        $yearEnd = ['12-29', '12-30', '12-31', '01-01', '01-02', '01-03'];

        return [
            '年末年始の前々日に見つけた' => ['2026-12-27', $yearEnd, '2027-01-09'],
            '年末年始の前日に見つけた' => ['2026-12-28', $yearEnd, '2027-01-10'],
            '年末年始の中で見つけた' => ['2026-12-30', $yearEnd, '2027-01-10'],
            '年末年始の最終日に見つけた' => ['2027-01-03', $yearEnd, '2027-01-10'],
            '年末年始の翌日に見つけた' => ['2027-01-04', $yearEnd, '2027-01-11'],
            'ふだんの日' => ['2027-06-01', $yearEnd, '2027-06-08'],
            '数えない日を設定しない' => ['2026-12-30', [], '2027-01-06'],
        ];
    }

    /**
     * @param  list<string>  $excluded
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('年末年始を除く数え方')]
    public function test_待つ日数は年末年始を除いて数える(string $since, array $excluded, string $expected): void
    {
        config(['ja-holiday.settle_excluded_days' => $excluded]);

        $this->assertSame($expected, $this->app->make(HolidayUpdater::class)->applyOn($since));
    }

    public function test_既定では年末年始を除いて数え_その旨を知らせる(): void
    {
        config(['ja-holiday.settle_excluded_days' => ['12-29', '12-30', '12-31', '01-01', '01-02', '01-03']]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-10 以降')->assertExitCode(0);

        $this->at('2027-01-09');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);
        $this->at('2027-01-10');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('7日（年末年始を除く）待って反映しました')->assertExitCode(0);
        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
    }

    public function test_止めたあとにいまのデータが変わったら_古い識別子のforceで取り込まない(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $x = $this->bundled();
        unset($x['2027-02-23']);
        $raw = $this->csvOf($x);
        $this->fakeResponse($raw);
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        // 止めたあとに臨時の休日を手で置いた（人が確かめた差分に「臨時の休日の削除」は入っていない）
        $h = $this->bundled() + ['2027-01-07' => '臨時の休日'];
        ksort($h);
        $this->putStorage($this->csvOf($h));

        $this->artisan('ja-holiday:update', ['--force' => HolidayUpdater::pendingId($raw, $this->bundled())])
            ->expectsOutputToContain('指定した識別子のときから変わっています')
            ->assertExitCode(1);
        JaHoliday::flush();
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-01-07'));
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-02-23'));
    }

    public function test_保留データが記録と食い違えば_forceで取り込まず_次の取得で書き直す(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $rawA = $this->csvOf($this->withYear2028());
        $b = $this->bundled();
        unset($b['2027-02-23']);
        $rawB = $this->csvOf($b);
        $this->fakeResponse($rawA);
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        // 保留データだけが別の中身に入れ替わった（書き込みの途中で止まった等）
        file_put_contents($this->storageCsv.'.pending', $rawB);
        $this->artisan('ja-holiday:update', ['--force' => HolidayUpdater::pendingId($rawB, $this->bundled())])
            ->expectsOutputToContain('止めたときの記録と保留データが合いません')
            ->assertExitCode(1);
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-02-23'));

        // 次の取得で、表示する差分（A）の保留データに書き直す
        $this->artisan('ja-holiday:update')->expectsOutputToContain('--force='.HolidayUpdater::pendingId($rawA, $this->bundled()))->assertExitCode(1);
        $this->assertSame($rawA, file_get_contents($this->storageCsv.'.pending'));
        $this->artisan('ja-holiday:update', ['--force' => HolidayUpdater::pendingId($rawA, $this->bundled())])->assertExitCode(0);
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-02-23'));
        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
    }

    public function test_確認役の間に日付が変わって止まったら_前の反映待ちを捨てる(): void
    {
        $a = $this->csvOf($this->withYear2028());
        $h = $this->withYear2028() + ['2027-01-02' => '臨時の休日'];
        ksort($h);
        Http::fake([self::URL => Http::sequence()->push($a)->push($this->csvOf($h))->push($a)]);
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('改正を確認', 'AI'), '2027-01-03 00:00:01 Asia/Tokyo'));
        CarbonImmutable::setTestNow('2027-01-02 23:59:59 Asia/Tokyo');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています')->assertExitCode(1);
        $this->assertFileDoesNotExist($this->stagedPath());

        // 最初の中身に戻っても、見つけた日から数え直す（確認役にも聞き直す）
        $reviewer = new FakeReviewer(ReviewResult::approve('改正を確認', 'AI'));
        $this->app->instance(FakeReviewer::class, $reviewer);
        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降')->assertExitCode(0);
        $this->assertSame(1, $reviewer->calls);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_別の中身を止めて保留データの保存に失敗しても_前の反映待ちは残さない(): void
    {
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($this->withYear2028()))->push($this->csvOf($this->movedInYear2028()))->push($this->csvOf($this->withYear2028()))]);
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        mkdir($this->storageCsv.'.pending');
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $this->at('2027-01-02');
        $this->artisan('ja-holiday:update')->assertExitCode(1);
        rmdir($this->storageCsv.'.pending');

        $reviewer = new FakeReviewer(ReviewResult::approve('改正を確認', 'AI'));
        $this->app->instance(FakeReviewer::class, $reviewer);
        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降')->assertExitCode(0);
        $this->assertSame(1, $reviewer->calls);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_反映待ちと同じ中身を手で置いたら_取り下げを知らせない(): void
    {
        $raw = $this->csvOf($this->withYear2028());
        $this->fakeResponse($raw);
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->putStorage($raw);
        $this->at('2026-12-31');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('変更はありません')->assertExitCode(0);

        Event::assertNotDispatched(HolidayUpdateStagedCancelled::class);
        $this->assertFileDoesNotExist($this->stagedPath());
    }

    public function test_取り下げのメールが更新処理から送られる(): void
    {
        Notification::fake();
        config(['ja-holiday.notify.mail' => ['a***@example.test']]);
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($this->withYear2028()))->push($this->csvOf($this->bundled()))]);
        $this->artisan('ja-holiday:update')->assertExitCode(0);
        $this->at('2027-01-02');
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        Notification::assertSentOnDemandTimes(HolidayUpdateNotification::class, 2);
        Notification::assertSentOnDemand(HolidayUpdateNotification::class, function (HolidayUpdateNotification $n, array $c, AnonymousNotifiable $to): bool {
            $mail = $n->toMail($to);

            return str_contains((string) $mail->subject, '取り下げました') && str_contains(implode("\n", $mail->introLines), '差が無くなったため取り下げました');
        });
    }

    public function test_機械判定で止めた変更は_AIが戻れば聞き直して反映待ちにする(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(null));
        $h = $this->bundled();
        $h['2027-02-11'] = '建国の日';
        $this->fakeResponse($this->csvOf($h));
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $reviewer = new FakeReviewer(ReviewResult::approve('改称を確認', 'AI'));
        $this->app->instance(FakeReviewer::class, $reviewer);
        $this->at('2026-12-31');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-06 以降')->assertExitCode(0);
        $this->assertSame(1, $reviewer->calls);
        $this->assertFileDoesNotExist($this->storageCsv.'.pending');
    }

    public function test_止めたあとに手で置いてから同じ中身でまた止まっても_古い識別子のforceで取り込まない(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $x = $this->bundled();
        unset($x['2027-02-23']);
        $raw = $this->csvOf($x);
        $this->fakeResponse($raw);
        $this->artisan('ja-holiday:update')->assertExitCode(1);
        $old = HolidayUpdater::pendingId($raw, $this->bundled());

        // 別の人が臨時の休日を手で置き、翌日の更新で同じ中身がまた止まる（差分は「臨時の休日の削除」も含むものに変わる）
        $h = $this->bundled() + ['2027-01-07' => '臨時の休日'];
        ksort($h);
        $this->putStorage($this->csvOf($h));
        $this->at('2026-12-31');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('--force='.HolidayUpdater::pendingId($raw, $h))->assertExitCode(1);
        $this->assertNotSame($old, HolidayUpdater::pendingId($raw, $h));

        $this->artisan('ja-holiday:update', ['--force' => $old])->expectsOutputToContain('指定した識別子のときから変わっています')->assertExitCode(1);
        JaHoliday::flush();
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-01-07'));
    }

    public function test_保留データを保存できないまま日数が過ぎても_止めた変更は反映しない(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $x = $this->bundled();
        unset($x['2027-02-23']);
        $this->fakeResponse($this->csvOf($x));
        mkdir($this->storageCsv.'.pending');

        foreach (['2026-12-30', '2027-01-03', '2027-01-06', '2027-01-07'] as $day) {
            $this->at($day);
            $this->artisan('ja-holiday:update')->assertExitCode(1);
        }
        rmdir($this->storageCsv.'.pending');

        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-02-23'));
        $this->assertFileDoesNotExist($this->stagedPath());
        Event::assertNotDispatched(HolidaysUpdated::class);
    }

    public function test_取り下げで記録を消せなくても_同じ中身がまた届いたら数え直す(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $x = $this->bundled();
        unset($x['2027-02-23']);
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($x))->push($this->csvOf($this->bundled()))->push($this->csvOf($x))]);
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        UnlinkFailure::$staged = true;
        try {
            $this->at('2027-01-05');
            $this->artisan('ja-holiday:update')->assertExitCode(0);
        } finally {
            UnlinkFailure::$staged = false;
        }

        $this->at('2027-01-09');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-16 以降の更新で反映します')->assertExitCode(1);
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-02-23'));
    }

    public function test_日数0では_前に止めた変更でも過去の日付を通常の更新で入れない(): void
    {
        config(['ja-holiday.settle_days' => 0]);
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $h = $this->bundled();
        unset($h['2027-01-11']);
        $this->fakeResponse($this->csvOf($h));
        $this->at('2027-01-10');
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('改正を確認', 'AI')));
        $this->at('2027-01-12');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています')->assertExitCode(1);
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-01-11'));
    }

    public function test_いまのデータが読めない間に別の中身が届いたら_古い記録で数えない(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root は権限に関係なく読めてしまう');
        }
        $b = $this->withYear2028();
        unset($b['2028-02-23']);
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($this->withYear2028()))->push($this->csvOf($b))->push($this->csvOf($this->withYear2028()))]);
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        chmod($this->storageCsv, 0);
        try {
            $this->at('2027-01-05');
            $this->artisan('ja-holiday:update')->assertExitCode(1);
        } finally {
            chmod($this->storageCsv, 0644);
        }

        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降')->assertExitCode(0);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_確認役の間に保存済みが変わったら_上書きしない(): void
    {
        config(['ja-holiday.settle_days' => 0]);
        $h = $this->bundled() + ['2027-01-07' => '臨時の休日'];
        ksort($h);
        $manual = $this->csvOf($h);
        $path = $this->storageCsv;
        $this->app->instance(FakeReviewer::class, new class($path, $manual) implements HolidayChangeReviewer
        {
            public function __construct(private readonly string $path, private readonly string $manual) {}

            public function review(HolidayChangeSet $changes): ReviewResult
            {
                file_put_contents($this->path, $this->manual);   // 確認役の間に人が手で置いた

                return ReviewResult::approve('改正を確認', 'AI');
            }
        });
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('更新の途中で、保存済みの祝日データが変わりました')->assertExitCode(1);
        JaHoliday::flush();
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-01-07'));
    }

    public function test_認めて待っていた変更を初めて止めたら_その日から数え直して知らせる(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(null));   // AI が使えず機械判定が認める
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('改正が見つからない', 'AI')));
        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降の更新で反映します')->assertExitCode(1);

        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
        Event::assertDispatchedTimes(HolidayUpdateRejected::class, 1);
        Event::assertNotDispatched(HolidaysUpdated::class);
    }

    public function test_止めた後に認められたら_反映待ちを知らせる(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('改正を確認', 'AI')));
        $this->at('2026-12-31');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-06 以降')->assertExitCode(0);

        Event::assertDispatchedTimes(HolidayUpdateStaged::class, 1);
        $this->assertFileDoesNotExist($this->storageCsv.'.pending');
    }

    public function test_初めて見つけた回は_確認役の間に日付が変わっても反映しない(): void
    {
        config(['ja-holiday.settle_days' => 1]);
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI'), '2026-12-31 00:00:10 Asia/Tokyo'));
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        CarbonImmutable::setTestNow('2026-12-30 23:59:50 Asia/Tokyo');

        $this->artisan('ja-holiday:update')->assertExitCode(1);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
        Event::assertDispatchedTimes(HolidayUpdateRejected::class, 1);
    }

    public function test_記録の見つけた日が古すぎれば数え直す(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $record = json_decode((string) file_get_contents($this->stagedPath()), true);
        $record['since'] = '2000-01-01';
        file_put_contents($this->stagedPath(), (string) json_encode($record));

        $this->at('2026-12-31');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-07 以降の更新で反映します')->assertExitCode(1);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_止めた変更は_反映が遅れて日付を過ぎたら過去の変更として止める(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $h = $this->bundled() + ['2027-01-08' => '臨時の休日'];
        ksort($h);
        $this->fakeResponse($this->csvOf($h));
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-06 以降の更新で反映します')->assertExitCode(1);

        // 反映日（1/6）を過ぎ、変更の日付（1/8）も過ぎてから更新が動いた
        $this->at('2027-01-09');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています（2027-01-08）')->assertExitCode(1);
        $this->assertFalse(JaHoliday::isHolidayOrFail('2027-01-08'));

        // 確認役が認めに変わっても入れない
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('改正を確認', 'AI')));
        $this->at('2027-01-10');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています')->assertExitCode(1);
        $this->assertFalse(JaHoliday::isHolidayOrFail('2027-01-08'));
    }

    public function test_失敗したforceは記録を残す(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(1);
        $record = file_get_contents($this->stagedPath());

        $this->artisan('ja-holiday:update', ['--force' => '00000000'])->assertExitCode(1);

        $this->assertSame($record, file_get_contents($this->stagedPath()));
    }

    /**
     * @return array<string, array{0: list<string>}>
     */
    public static function 数えない日の書式違い(): array
    {
        return [
            'ゼロ埋めなし' => [['1-1']],
            '区切りが違う' => [['01/02']],
            '実在しない日' => [['02-30']],
            '一年中' => [array_map(static fn (int $i): string => CarbonImmutable::parse('2028-01-01')->addDays($i)->format('m-d'), range(0, 365))],
        ];
    }

    /**
     * @param  list<string>  $excluded
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('数えない日の書式違い')]
    public function test_数えない日の設定がおかしければ更新を止める(array $excluded): void
    {
        config(['ja-holiday.settle_excluded_days' => $excluded]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('settle_excluded_days')->assertExitCode(1);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_年末年始以外の数えない日なら_その旨の文言にする(): void
    {
        config(['ja-holiday.settle_excluded_days' => ['01-02']]);
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        $this->at('2027-01-07');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('7日（数えない日を除く）待って反映しました')->assertExitCode(0);
    }

    public function test_保存済みが壊れていても_確認役の間に直されたデータは上書きしない(): void
    {
        $this->putStorage('broken');
        $h = $this->bundled() + ['2027-01-07' => '臨時の休日'];
        ksort($h);
        $manual = $this->csvOf($h);
        $path = $this->storageCsv;
        $this->app->instance(FakeReviewer::class, new class($path, $manual) implements HolidayChangeReviewer
        {
            public function __construct(private readonly string $path, private readonly string $manual) {}

            public function review(HolidayChangeSet $changes): ReviewResult
            {
                file_put_contents($this->path, $this->manual);   // 確認役の間に人が直した

                return ReviewResult::approve('改正を確認', 'AI');
            }
        });
        $this->fakeResponse($this->csvOf($this->withYear2028()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('更新の途中で、保存済みの祝日データが変わりました')->assertExitCode(1);
        JaHoliday::flush();
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-01-07'));
    }

    public function test_止めた変更は_日付を過ぎてから確認役が認めても入れない(): void
    {
        $h = $this->bundled();
        unset($h['2027-01-11']);
        $this->fakeResponse($this->csvOf($h));
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $this->at('2027-01-10');
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('改正を確認', 'AI')));
        $this->at('2027-01-12');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています（2027-01-11）')->assertExitCode(1);
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-01-11'));
    }

    public function test_止めた変更は_日付を過ぎてから機械判定に戻っても入れない(): void
    {
        $h = $this->bundled();
        $name = $h['2027-01-11'];
        unset($h['2027-01-11']);
        $h['2027-01-12'] = $name;
        ksort($h);
        $this->fakeResponse($this->csvOf($h));
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $this->at('2027-01-05');
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $this->app->instance(FakeReviewer::class, new FakeReviewer(null));   // AI が使えず、機械判定は移動を認める
        $this->at('2027-01-12');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています')->assertExitCode(1);
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-01-11'));
    }

    public function test_日数0で止めた記録があっても_確認役の間に日付が変わったら過去の変更を確かめる(): void
    {
        config(['ja-holiday.settle_days' => 0]);
        $h = $this->bundled();
        $name = $h['2027-07-19'];
        unset($h['2027-07-19']);
        $h['2027-07-20'] = $name;
        ksort($h);
        $this->fakeResponse($this->csvOf($h));
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $this->at('2027-07-19');
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('改正を確認', 'AI'), '2027-07-20 00:01:00 Asia/Tokyo'));
        CarbonImmutable::setTestNow('2027-07-19 23:59:59 Asia/Tokyo');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています')->assertExitCode(1);
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-07-19'));
    }

    public function test_止めた記録がある回に確認役が日付をまたいでも_過去の変更を確かめる(): void
    {
        $h = $this->bundled() + ['2027-01-04' => '臨時の休日'];
        ksort($h);
        $this->fakeResponse($this->csvOf($h));
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $this->artisan('ja-holiday:update')->assertExitCode(1);   // 確認役が止める（記録あり）

        // 待つ間に日付が来る変更なので、認められればすぐ反映。ただし確認役の間に 1/4 を過ぎた
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::approve('改正を確認', 'AI'), '2027-01-05 00:00:10 Asia/Tokyo'));
        CarbonImmutable::setTestNow('2027-01-04 23:59:59 Asia/Tokyo');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('今日より前の祝日が変わっています')->assertExitCode(1);
        $this->assertFalse(JaHoliday::isHolidayOrFail('2027-01-04'));
    }

    public function test_記録が読めず_いまのデータも読めない間に別の中身が届いたら_古い記録で数えない(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root は権限に関係なく読めてしまう');
        }
        $b = $this->withYear2028();
        unset($b['2028-02-23']);
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($this->withYear2028()))->push($this->csvOf($b))->push($this->csvOf($this->withYear2028()))]);
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        chmod($this->storageCsv, 0);
        chmod($this->stagedPath(), 0);
        try {
            $this->at('2027-01-05');
            $this->artisan('ja-holiday:update')->assertExitCode(1);
        } finally {
            chmod($this->storageCsv, 0644);
            if (is_file($this->stagedPath())) {
                chmod($this->stagedPath(), 0644);
            }
        }

        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降')->assertExitCode(0);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    public function test_数えない日の設定を変えたら数え直す(): void
    {
        config(['ja-holiday.settle_excluded_days' => HolidayUpdater::YEAR_END]);
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $x = $this->bundled();
        unset($x['2027-02-23']);
        $this->fakeResponse($this->csvOf($x));
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-10 以降の更新で反映します')->assertExitCode(1);

        // 案内した 1/10 より前に、設定を変えただけで反映されない
        config(['ja-holiday.settle_excluded_days' => []]);
        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降の更新で反映します')->assertExitCode(1);
        $this->assertTrue(JaHoliday::isHolidayOrFail('2027-02-23'));
    }

    public function test_数えない日が長くても_反映日まで記録を使い続ける(): void
    {
        // 1/1〜3/15 を数えない
        $excluded = array_map(static fn (int $i): string => CarbonImmutable::parse('2027-01-01')->addDays($i)->format('m-d'), range(0, 73));
        config(['ja-holiday.settle_excluded_days' => $excluded]);
        $reviewer = new FakeReviewer(ReviewResult::approve('改正を確認', 'AI'));
        $this->app->instance(FakeReviewer::class, $reviewer);
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->at('2026-12-31');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-03-22 以降')->assertExitCode(0);

        $this->at('2027-03-21');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);
        $this->at('2027-03-22');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('待って反映しました')->assertExitCode(0);
        $this->assertSame(1, $reviewer->calls);
    }

    /**
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function 記録の古さの境目(): array
    {
        // 12/30 に見つけて 7日（数えない日なし）＝反映日 1/6。反映日から 60日後＝3/7
        return [
            '反映日から60日後は使う' => ['2027-03-07', true],
            '反映日から61日後は数え直す' => ['2027-03-08', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('記録の古さの境目')]
    public function test_記録は反映日から60日まで使う(string $day, bool $used): void
    {
        $reviewer = new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI'));
        $this->app->instance(FakeReviewer::class, $reviewer);
        $h = $this->withYear2028();
        unset($h['2028-12-23']);
        $raw = $this->csvOf($this->withYear2028());
        $this->fakeResponse($raw);
        $this->artisan('ja-holiday:update')->assertExitCode(1);
        $record = json_decode((string) file_get_contents($this->stagedPath()), true);
        $record['review']['approved'] = true;   // 認めて待っている記録にする（確認役を呼ばずに使われるか見る）
        $record['pending_id'] = null;
        file_put_contents($this->stagedPath(), (string) json_encode($record, JSON_UNESCAPED_UNICODE));

        $this->at($day);
        $this->artisan('ja-holiday:update')->assertExitCode($used ? 0 : 1);
        $this->assertSame($used ? 1 : 2, $reviewer->calls);
    }

    public function test_止めた変更の日付が反映日ちょうどなら自動では反映しない(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $h = $this->bundled() + ['2027-01-06' => '臨時の休日'];
        ksort($h);
        $this->fakeResponse($this->csvOf($h));
        $this->artisan('ja-holiday:update')->expectsOutputToContain('自動では反映しません')->assertExitCode(1);

        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('自動では反映しません')->assertExitCode(1);
        $this->assertFalse(JaHoliday::isHolidayOrFail('2027-01-06'));
    }

    public function test_待つ間に崩れた取得があれば数え直す(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $raw = $this->csvOf($this->withYear2028());
        Http::fake([self::URL => Http::sequence()->push($raw)->push('<html>メンテナンス中</html>')->push($raw)]);
        $this->artisan('ja-holiday:update')->assertExitCode(1);
        $this->at('2027-01-05');
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $this->at('2027-01-06');
        $this->artisan('ja-holiday:update')->expectsOutputToContain('2027-01-13 以降の更新で反映します')->assertExitCode(1);
        $this->assertFalse(JaHoliday::isCovered('2028-01-01'));
    }

    /**
     * @return array<string, array{0: callable(self): void, 1: string}>
     */
    public static function 失敗するforce(): array
    {
        return [
            '識別子違い' => [static function (self $t): void {}, '00000000'],
            '保留データの食い違い' => [static function (self $t): void {
                $b = $t->bundled();
                unset($b['2027-02-23']);
                file_put_contents($t->storageCsv.'.pending', $t->csvOf($b));
            }, 'B'],
        ];
    }

    /**
     * @param  callable(self): void  $prepare
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('失敗するforce')]
    public function test_失敗したforceは記録を残す_理由ごと(callable $prepare, string $id): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $this->fakeResponse($this->csvOf($this->withYear2028()));
        $this->artisan('ja-holiday:update')->assertExitCode(1);
        $record = file_get_contents($this->stagedPath());

        $prepare($this);
        if ($id === 'B') {
            $id = HolidayUpdater::pendingId((string) file_get_contents($this->storageCsv.'.pending'), $this->bundled());
        }
        $this->artisan('ja-holiday:update', ['--force' => $id])->assertExitCode(1);

        $this->assertSame($record, file_get_contents($this->stagedPath()));
    }

    public function test_止めた日から日が経っても_設定を変えても_forceは通る(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $raw = $this->csvOf($this->withYear2028());
        $this->fakeResponse($raw);
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        config(['ja-holiday.settle_days' => 3, 'ja-holiday.settle_excluded_days' => ['05-05']]);
        $this->at('2027-06-01');
        $this->artisan('ja-holiday:update', ['--force' => HolidayUpdater::pendingId($raw, $this->bundled())])->assertExitCode(0);
        $this->assertTrue(JaHoliday::isHolidayOrFail('2028-01-01'));
    }

    public function test_取り下げが決まったあと保存に失敗しても_取り下げを知らせる(): void
    {
        Http::fake([self::URL => Http::sequence()->push($this->csvOf($this->withYear2028()))->push($this->csvOf($this->bundled())."\r\n")->push($this->csvOf($this->bundled())."\r\n")]);
        $this->artisan('ja-holiday:update')->assertExitCode(0);

        UnlinkFailure::$storage = true;
        try {
            $this->at('2027-01-02');
            $this->artisan('ja-holiday:update')->assertExitCode(1);
        } finally {
            UnlinkFailure::$storage = false;
        }
        Event::assertDispatchedTimes(HolidayUpdateStagedCancelled::class, 1);
        Event::assertDispatchedTimes(HolidayUpdateFailed::class, 1);

        // 次の更新で二重に知らせない
        $this->at('2027-01-03');
        $this->artisan('ja-holiday:update')->assertExitCode(0);
        Event::assertDispatchedTimes(HolidayUpdateStagedCancelled::class, 1);
    }

    public function test_数えない日の書式違いは_変更が無い更新でも気付ける(): void
    {
        config(['ja-holiday.settle_excluded_days' => ['1-1']]);
        $this->fakeResponse($this->csvOf($this->bundled()));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('settle_excluded_days')->assertExitCode(1);
    }

    /**
     * 2028年分のうち海の日（テスト用データでは 7/19）を 7/20 に動かしたもの
     *
     * @return array<string, string>
     */
    private function movedInYear2028(): array
    {
        $h = $this->withYear2028();
        $name = $h['2028-07-19'] ?? null;
        $this->assertNotNull($name, '2028年の海の日がテスト用データに無い');
        unset($h['2028-07-19']);
        $h['2028-07-20'] = $name;
        ksort($h);

        return $h;
    }
}
