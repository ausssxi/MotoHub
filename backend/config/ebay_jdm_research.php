<?php

declare(strict_types=1);

// eBay「日本専用車種の新品純正部品」調査（parts:ebay-jdm-research）の設定。
//
// ★ このコマンドは読み取りと集計だけ。DBには1行も書かない。
// ★ 車種を足す／外すときはこのファイルだけを直す（コマンドに車種名を直書きしない）。
// ★ メーカーごとに分けて持つ理由:
//     ・TSVの「メーカー」列をどの検索語から来たかで埋められる
//       （品番の形だけではスズキ・カワサキ・ヤマハの5桁始まりを見分けられない）
//     ・カワサキだけに仕入れメモ（下の kawasaki_note）を付けられる

return [

    // 検索するカテゴリ（Motorcycle Parts）。
    'category_id' => '10063',

    /*
     * Browse API の filter。
     *   conditions:{NEW}          … 新品だけ
     *   itemLocationCountry:JP    … 出品場所が日本だけ
     * ★ 「日本の出品者」をAPIで直接絞る項目は無いため、出品場所（itemLocationCountry）で代用する。
     */
    'filter' => 'conditions:{NEW},itemLocationCountry:JP',

    /*
     * 検索語のテンプレート。{model} に車種名が入る。
     * 1車種あたりこの数だけAPIを叩く（既定は2通り＝genuine / OEM）。
     */
    'query_templates' => [
        '{model} genuine',
        '{model} OEM',
    ],

    /*
     * 日本専用車種（メーカー => 車種名の配列）。初期値は内田の指定どおり。
     * ★ 車種名はそのまま検索語になる。英語表記で書く（eBayのタイトルは英語）。
     */
    'models' => [
        'ホンダ' => [
            'CB400SF', 'CB400SB', 'VTR250', 'CB1300SF', 'CB1300SB',
            'CBR250RR', 'Hornet 250', 'Jade', 'CB750 RC42',
        ],
        'カワサキ' => [
            'Zephyr 400', 'Zephyr χ', 'ZRX400', 'Balius',
        ],
        'ヤマハ' => [
            'XJR400', 'SR400', 'FZ400',
        ],
        'スズキ' => [
            'GSX400 Impulse', 'Bandit 400', 'GSR400',
        ],
    ],

    /*
     * メーカーごとの仕入れメモ（TSVの「仕入れメモ」列に出す）。
     * ★ 社内の確認結果なので、画面には出さない（このTSVは内田が見るだけ）。
     */
    'supplier_notes' => [
        'カワサキ' => '武井=定価・北島=扱いなし',
    ],

    /*
     * 円換算に使うレート（1ドル=何円）。
     * ★ eBay US の出品なので価格はドルで返る。TSVにはドルと円の両方を出し、
     *   円は「このレートでの概算」とヘッダーに明記する。
     *   --usd-jpy= で実行時に上書きできる。為替を外部APIから取りには行かない。
     */
    'usd_jpy' => 155.0,

];
