<?php

declare(strict_types=1);

return [
    /*
     * 祝日 CSV の取得元（内閣府「国民の祝日について」）。
     * 外部入力にしない（画面から変えさせない）こと。任意の URL を取りに行けると内部探索の踏み台になる。
     */
    'source_url' => 'https://www8.cao.go.jp/chosei/shukujitsu/syukujitsu.csv',

    /*
     * ja-holiday:update で取得した CSV の保存先。null なら storage/app/ja-holiday/syukujitsu.csv。
     * 保存済みと同梱（resources/data/syukujitsu.csv）のうち、最後の年が新しいほうを使う。
     */
    'storage_path' => null,

    /*
     * 取得時のタイムアウト（秒）
     */
    'timeout' => 30,

    /*
     * 変更を見つけてから反映するまで待つ日数（0 ならすぐ反映）。settle_excluded_days の日は数えない。
     * - 確認役が認めた変更: 日数が過ぎたら反映する。反映する日（当日も含む）までの日付の変更を含むときは待たない
     * - 確認役が止めた変更: 内閣府のデータが同じまま日数が過ぎたら反映する（内閣府が直さなかった＝正しいとみなす）。
     *   反映する日までの日付の変更を含むときは自動では反映しない（人が --force で判断する）。0 なら自動では反映しない
     * 待つ間に内閣府が直せば、直した内容で数え直す。日数を数えるため、1 以上にするときは ja-holiday:update を毎日動かす
     */
    'settle_days' => (int) env('JA_HOLIDAY_SETTLE_DAYS', 0),

    /*
     * 待つ日数に数えない月日（'MM-DD'・ゼロ埋め）。既定は年末年始（12/29〜1/3・官公庁の休み）。
     * 書式が違う・多すぎて日数を数えられないときは、更新を失敗にする
     */
    'settle_excluded_days' => ['12-29', '12-30', '12-31', '01-01', '01-02', '01-03'],

    /*
     * データ全体の検証（取得時・読み込み時の両方）
     * - min_rows: 全体の最低件数（2027年分までで 1,067件）
     * - min_per_year: どの年にも必要な件数（1955年の 9件が最少）。年の抜け・途中切れを止める
     * - max_years_ahead: 最後の年は「今年＋この年数」まで（誤記で未来の年まで範囲が延びるのを止める・取得時だけ）
     * - required_dates: どの年にも必ずある月日（元日・勤労感謝の日。祝日法で日付が決まっている。
     *   2019年以降は振替休日の年を除き 11/23 が最後の祝日なので、途中で切れたデータはまずここで止まる）。法改正で変わったら直す
     */
    'min_rows' => 500,
    'min_per_year' => 9,
    'max_years_ahead' => 2,
    'required_dates' => ['01-01', '11-23'],

    /*
     * 変更があったときの確認役（HolidayChangeReviewer を実装したクラス名）。
     * null なら機械判定（RuleBasedReviewer）。確認役が例外を投げたときも機械判定に戻す。
     */
    'reviewer' => null,

    /*
     * 機械判定の基準: since_year 以降の年は min_per_year 件以上（実データの最少は 2000・2003・2004・2011年の 15件）
     */
    'rule' => [
        'min_per_year' => 15,
        'since_year' => 2000,
    ],

    /*
     * 更新結果（取り込んだ・止めた・失敗した）の知らせ。宛先が空ならメールは送らない（イベントは常に出る）
     */
    'notify' => [
        'mail' => array_values(array_filter(array_map('trim', explode(',', (string) env('JA_HOLIDAY_NOTIFY_MAIL', ''))))),
    ],
];
