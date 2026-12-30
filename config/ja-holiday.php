<?php

declare(strict_types=1);

return [
    /*
     * 祝日 CSV の取得元（内閣府「国民の祝日について」）。
     * 外部入力にしない（画面から変えさせない）こと。任意の URL を取りに行けると内部探索の踏み台になる。
     */
    'source_url' => 'https://www8.cao.go.jp/chosei/shukujitsu/syukujitsu.csv',

    /*
     * ja-holiday:update で取得した CSV の保存先。
     * ここに無いときはパッケージ同梱の CSV（resources/data/syukujitsu.csv）を使う。
     * null なら storage/app/ja-holiday/syukujitsu.csv。
     */
    'storage_path' => null,

    /*
     * 取得時のタイムアウト（秒）
     */
    'timeout' => 30,

    /*
     * 取得した CSV を正しいとみなす最低件数。
     * 途中で切れたデータで祝日を消さないための下限（2027年分までで約1,070件）。
     */
    'min_rows' => 500,
];
