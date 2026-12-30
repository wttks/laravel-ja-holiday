# wttks/laravel-ja-holiday

日本の祝日を判定する Laravel パッケージ。
データは内閣府「国民の祝日について」の CSV（`syukujitsu.csv`）をそのまま使う。DB は使わない。

- 祝日かどうか・祝日名・月／年の祝日一覧
- `ja-holiday:update` で内閣府から最新の CSV を取得して保存（壊れたデータ・おかしな変更は取り込まない）
- 変更があったときだけ「確認役」に判断させる（既定は機械判定。AI などに差し替えられる）
- 取り込んだ・止めた・失敗したをイベントで出し、宛先を設定すればメールでも知らせる

営業日（土日・会社の休業日）の判定は持たない。各システムでこのパッケージの祝日と組み合わせて作る。

## インストール

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/wttks/laravel-csv" },
    { "type": "vcs", "url": "https://github.com/wttks/laravel-ja-holiday" }
]
```

```bash
composer require wttks/laravel-ja-holiday:^1.1
```

対応: Laravel 12（PHP 8.2 以上）／Laravel 13（PHP 8.3 以上）。`wttks/laravel-csv` に依存する。

## 使い方

```php
use Wttks\JaHoliday\Facades\JaHoliday;

JaHoliday::isHoliday('2027-01-01');        // true（振替休日「休日」も含む）
JaHoliday::isHolidayOrFail('2027-01-01');  // true。データの範囲外の年なら HolidayOutOfRangeException
JaHoliday::name('2027-01-01');             // '元日'（祝日でなければ null）
JaHoliday::forMonth(2027, 1);              // ['2027-01-01' => '元日', '2027-01-11' => '成人の日']
JaHoliday::forYear(2027);                  // その年の全部（日付順）
JaHoliday::isCovered('2028-01-01');        // false＝祝日データにまだ無い年
JaHoliday::firstYear();                    // 1955
JaHoliday::lastYear();                     // 2027（データの最後の年）
```

- 「今日」（過去かどうか・データの検証）は日本時間で決める
- 日付は文字列（`Y-m-d` か `Y/m/d`・月日はゼロ埋めなしも可）か `DateTimeInterface`
  - **文字列はこの形だけ受け付け、存在しない日・空文字・それ以外の形は `InvalidArgumentException`**
    （`2027-02-30` を 3/2 に、空文字を今日にして黙って判定しないため）
  - `DateTimeInterface` はタイムゾーンを変換せず、持っている日付のまま判定する。UTC の日時を渡すと UTC の日付で判定する
- 戻り値の一覧は `'Y-m-d' => 祝日名` の配列（日付順）

### ⚠ データの範囲外の年に注意

内閣府の CSV は翌年分までしか載っていない（翌年分は例年2月ごろ公開）。
**範囲外の年は `isHoliday()` が false を返す。** 営業日の判定など、範囲外で止めたいときは
**`isHolidayOrFail()` を使う**（範囲の確認と判定を同じデータで1回に行う。`isCovered()` と `isHoliday()` を
別々に呼ぶと、その間にデータが差し替わることがある）。

## どのデータを使うか

- `ja-holiday:update` で保存した CSV（storage）と、パッケージ同梱の CSV のうち、**最後の年が新しいほう**を使う（同じなら保存済み）
- どちらも読むたびに検証する（下の「データ全体の検証」）。**保存済みが検証に通らない・権限が無くて保存先が見えないときは、同梱に逃げず `InvalidHolidayDataException`**（古いデータで黙って判定しない）
- 保存先のディレクトリがまだ無い（一度も取得していない）ときは同梱を使う
- 取得に失敗しても保存済みはそのまま使われる
- 別のプロセスが保存し直したら、次の呼び出しで読み直す（queue worker でも古いままにならない。直近数秒に変わったファイルは中身のハッシュでも確かめる）

## 祝日データの更新

```bash
php artisan ja-holiday:update            # 取得して、変更があれば確認役に判断させる
php artisan ja-holiday:update --force    # 確認役が止めた「保留データ」を、人が確かめたうえで取り込む
```

1. ロックを取る（取得から保存まで。同時に走っても古いデータに巻き戻らない。実行中なら失敗）
2. 取得（**HTTP 200 だけ**受け付ける）→ 読み込み → データ全体の検証
3. 同梱より古い（最後の年が前）なら保存しない（保存しても使われないため）
4. いまのデータと比べる。**「今日」は日本時間**（アプリのタイムゾーンに左右されない）
   - **いまのデータに入っている年の範囲で、今日より前の日付が変わっていたら壊れたデータとみなし、保存しない**（過去の祝日は変わらない）
   - まだ入っていない年が増えるのは過去扱いしない（年明けに来年分を補う場合も確認役に渡す）
   - 変更が無ければ保存だけ（確認役は呼ばない・成功のイベントも出さない）
   - 今日以降の変更（新しい年・日付の移動・追加・削除・名前の変更）は確認役に渡す
5. 確認役が止めたら、取得したデータを**保留データ**（`<保存先>.pending`）として取っておく
6. 認められたら一時ファイルに書いてから差し替える。取り込めたら古い保留データは消す

**`--force` は取り直さず、保留データをそのまま入れる。** 人が確かめた内容（コマンドの出力・メール）と取り込む内容が必ず一致する。
保留データが無ければ失敗する。過去の日付の変更・データの崩れは `--force` でも通らない。

終了コード: 取得・検証・保存の失敗、確認役が止めた、ロック中 → 1。変更なし・取り込んだ → 0。

使う側でスケジュールに登録する（パッケージは登録しない）。例: 毎月10日

```php
// routes/console.php
Schedule::command('ja-holiday:update')->monthlyOn(10, '04:00');
```

### どうしても取り込めないとき（手で置く）

内閣府が過去の行の表記を直したなど、`--force` でも通らない正しいデータを入れるときは、
内容を確かめた CSV を保存先（`storage_path`）に置く。読み込み時の検証は通す必要がある。

### 読み込み時の検証（取得時・読み込み時の両方）

| 検証 | 止めるもの |
|---|---|
| 見出しが内閣府の形（3列目以降に値が無い） | 別の形式・HTML |
| 日付が `YYYY/M/D` の存在する日・重複なし | 崩れた行 |
| 祝日名が空でない・改行や制御文字・壊れた文字が無い | 引用符の閉じ忘れで後ろの行が吸い込まれた |
| 3列目以降に値が無い | 改行が消えて2行がつながった |
| 全体が `min_rows` 件以上 | 途中で切れた |
| 最初の年〜最後の年のどの年も `min_per_year` 件以上 | 年が丸ごと抜けた・最後の年が途中で切れた |
| 最後の年が「今年＋`max_years_ahead`」以内 | 年の誤記で範囲が未来へ延びた |
| どの年にも `required_dates`（元日 01-01・勤労感謝の日 11-23）がある | 末尾が切れた（11/23 は毎年いちばん最後の祝日）。保存済みの末尾が欠けた |

### 確認役

変更があったときに取り込んでよいかを決める。`Wttks\JaHoliday\Review\HolidayChangeReviewer` を実装し、
`config('ja-holiday.reviewer')` にクラス名を書くと差し替わる。

```php
use Wttks\JaHoliday\HolidayChangeSet;
use Wttks\JaHoliday\Review\HolidayChangeReviewer;
use Wttks\JaHoliday\Review\ReviewResult;

final class AiHolidayReviewer implements HolidayChangeReviewer
{
    public function review(HolidayChangeSet $changes): ReviewResult
    {
        // $changes->added / removed / renamed / lines() / countsInYear($year)
        // 例: Web 検索で官公庁のページを調べ、根拠の URL を付けて返す
        return ReviewResult::approve('改正を確認', 'AI', ['https://www.cao.go.jp/...']);
    }
}
```

- 確認役は**変更があるときだけ作る**。作れない（API キーが無い等）・`review()` が例外を投げた（AI が使えない・時間切れ等）ときは、
  既定の機械判定に戻す（結果に `fallback` の印が付き、理由がメールに載る）。変更が無い更新は確認役の状態に関係なく動く
- 確認役が「止める」と返したら、機械判定には戻さず止める
- **確認役を作るときの決まり**
  - 根拠が見つからない・判断できないときは `ReviewResult::reject()` を返す。**例外を投げてよいのは確認役そのものが使えないときだけ**
    （根拠が無いのに例外を投げると機械判定に戻り、通ってしまう）
  - `review()` は更新のロックを持ったまま呼ばれる。長くかかると、その間の別の更新は「実行中」で失敗する
  - `reason`・`evidence` はそのままログ・メールに載る
- 既定の機械判定（`RuleBasedReviewer`）
  - 変更のあった年で件数が減っていたら止める（天皇の代替わりなど本当に減るときは `--force`）
  - 名前の変更は止める（まれ。末尾が切れて名前が欠けた場合もここで止まる）
  - 変更のあった年が `rule.since_year` 以降なら `rule.min_per_year` 件以上（新しい年が途中で欠けていないか）
  - それ以外（日付の移動・追加）は取り込む

### イベント・メール

| イベント | 出るとき |
|---|---|
| `Events\HolidaysUpdated` | 変更のあるデータを取り込んだ（`changes`・`review`・`forced`） |
| `Events\HolidayUpdateRejected` | 確認役が止めた（`changes`・`review`） |
| `Events\HolidayUpdateFailed` | 取得の失敗・壊れたデータ・保存の失敗（`message`・`exception`） |

`config('ja-holiday.notify.mail')` に宛先があれば、この3つをメールで知らせる（`.env` の `JA_HOLIDAY_NOTIFY_MAIL` にカンマ区切り）。

- 宛先ごとに1通ずつ送る（1件の宛先の誤りで他の宛先に届かなくならない・互いのアドレスも見えない）
- メールが送れなくても更新の結果は変えず、例外は `report()` でログに残す
- 変更が無い月は何も送らない（取得に失敗した月は失敗を送る）
- イベントはロックを外してから出す。**利用側のリスナーが例外を投げても更新の結果（保存・終了コード）は変わらない**（`report()` する）

## 設定

`php artisan vendor:publish --tag=ja-holiday-config` で `config/ja-holiday.php` を出せる。

| キー | 既定 | 説明 |
|---|---|---|
| `source_url` | 内閣府の CSV | 取得元。**画面などの外部入力にしない**（任意の URL を取りに行けると内部探索の踏み台になる） |
| `storage_path` | `storage/app/ja-holiday/syukujitsu.csv` | 取得した CSV の保存先（同じ場所に `.lock` を作る） |
| `timeout` | 30 | 取得のタイムアウト（秒） |
| `min_rows` | 500 | 全体の最低件数 |
| `min_per_year` | 9 | どの年にも必要な件数（1955年の 9件が最少） |
| `max_years_ahead` | 2 | 最後の年は今年＋この年数まで |
| `required_dates` | `['01-01', '11-23']` | どの年にも必ずある月日（法改正で変わったら直す・空なら確かめない） |
| `reviewer` | null | 確認役のクラス名（null なら機械判定） |
| `rule.min_per_year` / `rule.since_year` | 15 / 2000 | 機械判定の基準（実データの最少は 2000・2003・2004・2011年の 15件） |
| `notify.mail` | `JA_HOLIDAY_NOTIFY_MAIL` | 知らせの宛先（空なら送らない） |

保存ファイルは既存ファイルの権限を引き継ぐ（初回は 0644）。ロックファイル（`<保存先>.lock`）は 0664 で作る。cron の実行ユーザーと Web の実行ユーザーが違う環境では、
Web 側から読めることを確かめておく（読めないと判定時に `InvalidHolidayDataException`）。

## 同梱 CSV の更新（パッケージ開発時）

`resources/data/syukujitsu.csv` は内閣府の CSV を SJIS のまま置いている。新しい年が公開されたら差し替えて
`tests/` の年の期待値（`lastYear`・件数・`TODAY` など）を直し、タグを打つ。

## テスト

```bash
vendor/bin/phpunit
```
