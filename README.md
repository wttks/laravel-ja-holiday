# wttks/laravel-ja-holiday

日本の祝日を判定する Laravel パッケージ。
データは内閣府「国民の祝日について」の CSV（`syukujitsu.csv`）をそのまま使う。DB は使わない。

- 祝日かどうか・祝日名・月／年の祝日一覧
- `ja-holiday:update` で内閣府から最新の CSV を取得して保存
- 取得前・取得できないときはパッケージ同梱の CSV を使う

営業日（土日・会社の休業日）の判定は持たない。各システムでこのパッケージの祝日と組み合わせて作る。

## インストール

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/wttks/laravel-csv" },
    { "type": "vcs", "url": "https://github.com/wttks/laravel-ja-holiday" }
]
```

```bash
composer require wttks/laravel-ja-holiday:^1.0
```

対応: PHP 8.2 以上・Laravel 12 / 13。`wttks/laravel-csv` に依存する。

## 使い方

```php
use Wttks\JaHoliday\Facades\JaHoliday;

JaHoliday::isHoliday('2027-01-01');   // true（振替休日「休日」も含む）
JaHoliday::name('2027-01-01');        // '元日'（祝日でなければ null）
JaHoliday::forMonth(2027, 1);         // ['2027-01-01' => '元日', '2027-01-11' => '成人の日']
JaHoliday::forYear(2027);             // その年の全部（日付順）
JaHoliday::isCovered('2028-01-01');   // false＝祝日データにまだ無い年
JaHoliday::firstYear();               // 1955
JaHoliday::lastYear();                // 2027（データの最後の年）
```

- 日付は `'Y-m-d'` などの文字列か `DateTimeInterface`。`DateTimeInterface` はタイムゾーンを変換せず、持っている日付のまま判定する
- 戻り値の一覧は `'Y-m-d' => 祝日名` の配列（日付順）

### ⚠ データの範囲外の年に注意

内閣府の CSV は翌年分までしか載っていない（翌年分は例年2月ごろ公開）。
**範囲外の年は `isHoliday()` が false を返す**ので、営業日の判定などで使うときは先に `isCovered()` で確かめ、
範囲外なら処理を止めて知らせること（例: 年末に翌年の元日を平日扱いしない）。

## 祝日データの更新

```bash
php artisan ja-holiday:update
```

- 取得して検証に通ったときだけ保存する（一時ファイルに書いてから差し替える）
- 次のときは保存せず終了コード 1 を返す: 取得失敗（接続・HTTP エラー）／見出しが違う／日付が読めない・重複／件数が `min_rows` 未満／**最後の年がいまのデータより短い**
- 保存済みの CSV が壊れていたら、判定時に同梱へ逃げず例外（`InvalidHolidayDataException`）にする

使う側でスケジュールに登録する（パッケージは登録しない）。例: 毎月10日

```php
// routes/console.php
Schedule::command('ja-holiday:update')->monthlyOn(10, '04:00');
```

失敗は終了コードで分かるので、スケジューラの失敗通知（`onFailure` など）で拾う。

## 設定

`php artisan vendor:publish --tag=ja-holiday-config` で `config/ja-holiday.php` を出せる。

| キー | 既定 | 説明 |
|---|---|---|
| `source_url` | 内閣府の CSV | 取得元。**画面などの外部入力にしない**（任意の URL を取りに行けると内部探索の踏み台になる） |
| `storage_path` | `storage/app/ja-holiday/syukujitsu.csv` | 取得した CSV の保存先 |
| `timeout` | 30 | 取得のタイムアウト（秒） |
| `min_rows` | 500 | これより少ない CSV は途中で切れたとみなして保存しない |

## 同梱 CSV の更新（パッケージ開発時）

`resources/data/syukujitsu.csv` は内閣府の CSV を SJIS のまま置いている。新しい年が公開されたら差し替えて
`tests/` の年の期待値（`lastYear` など）を直し、タグを打つ。

## テスト

```bash
vendor/bin/phpunit
```
