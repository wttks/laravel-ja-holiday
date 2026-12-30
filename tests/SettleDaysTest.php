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
use Wttks\JaHoliday\Facades\JaHoliday;
use Wttks\JaHoliday\HolidayChangeSet;
use Wttks\JaHoliday\HolidayUpdater;
use Wttks\JaHoliday\Notifications\HolidayUpdateNotification;
use Wttks\JaHoliday\Review\ReviewResult;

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
        $this->reviewer = new FakeReviewer(ReviewResult::approve('改正を確認', 'AI', ['https://www.cao.go.jp/x']));
        $this->app->instance(FakeReviewer::class, $this->reviewer);
        config(['ja-holiday.reviewer' => FakeReviewer::class]);
        $this->putStorage($this->csvOf($this->bundled()));
        Event::fake([HolidaysUpdated::class, HolidayUpdateRejected::class, HolidayUpdateFailed::class, HolidayUpdateStaged::class]);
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
            ->expectsOutputToContain('反映する日（2027-01-06）より前の日付の変更を含むため、待たずに反映しました')
            ->assertExitCode(0);

        $this->assertTrue(JaHoliday::isHoliday('2027-01-05'));
        $this->assertFileDoesNotExist($this->stagedPath());
        Event::assertDispatched(HolidaysUpdated::class, fn (HolidaysUpdated $e): bool => str_contains($e->note, '待たずに'));
        Event::assertNotDispatched(HolidayUpdateStaged::class);
    }

    public function test_反映日ちょうどの日付の変更は待つ(): void
    {
        $this->fakeResponse($this->csvOf($this->bundledWith(['2027-01-06' => '臨時の休日'])));

        $this->artisan('ja-holiday:update')->expectsOutputToContain('反映待ち')->assertExitCode(0);

        $this->assertFalse(JaHoliday::isHoliday('2027-01-06'));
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

        $this->assertFileDoesNotExist($this->stagedPath());
        $this->assertFileExists($this->storageCsv.'.pending');
    }

    public function test_forceは待たずに反映する(): void
    {
        $this->app->instance(FakeReviewer::class, new FakeReviewer(ReviewResult::reject('根拠が無い', 'AI')));
        $raw = $this->csvOf($this->withYear2028());
        $this->fakeResponse($raw);
        $this->artisan('ja-holiday:update')->assertExitCode(1);

        $this->artisan('ja-holiday:update', ['--force' => HolidayUpdater::pendingId($raw)])->assertExitCode(0);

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
