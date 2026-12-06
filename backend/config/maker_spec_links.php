<?php

declare(strict_types=1);

// 確認待ちリスト（管理画面）に出す「メーカー公式の諸元」への候補リンク。
//
// ★ リンクを出すだけ。中身は取りに行かない（HTTPアクセスを一切しない）。
// ★ ここに載っている車種だけリンクを出す。載っていない車種は今までの検索リンクのまま。
//   URLが当たっているかは機械では確かめられないので、推測でまとめて増やさないこと。
//   開いて404だったら、その行を消す（または正しいコードに直す）。
//
// codes は bike_models.slug → メーカーのサイトの車種コード。
// 廃盤の車種は公式サイトに諸元ページが無いので、基本は現行ラインナップだけを載せる。
//
// ★ 以前はPDFのURLを組み立てていたが、PDFの置き場所が車種ごとに違い
//   （CT125 は /CT125/assets/files/CT125_SPEC_SP.pdf、年が入るものもある）、
//   推測で組むとリンク切れになった。諸元ページのURLは /{code}/spec/ で揃っているので、
//   ページのほうを出す。PDFはそのページの中の「主要諸元（PDF）」から辿れる。

return [

    'honda' => [
        'label' => 'ホンダ公式の諸元ページ',
        // {code} に車種コードが入る（例：GROM → https://www.honda.co.jp/GROM/spec/）
        'url' => 'https://www.honda.co.jp/{code}/spec/',

        'codes' => [
            // カブ系（50/110/lite は同じ車種ページ）
            'super-cub-50' => 'SUPERCUB',
            'super-cub-110' => 'SUPERCUB',
            '110-lite-2' => 'SUPERCUB',        // スーパーカブ110 lite
            'super-cub-c125' => 'SUPERCUBC125',
            'cross-cub-50' => 'CROSSCUB50',
            'cross-cub-110' => 'CROSSCUB110',
            '110-lite' => 'CROSSCUB110',       // クロスカブ110 lite
            'ct125' => 'CT125',

            // レブル（S・E-Clutch も同じ車種ページ）
            'rebel-250' => 'REBEL250',
            '250-s' => 'REBEL250',
            '250-e-clutch' => 'REBEL250',
            '250-s-e-clutch' => 'REBEL250',
            'rebel-1100' => 'REBEL1100',

            // ネイキッド・スポーツ
            'cb125r' => 'CB125R',
            'cb250r' => 'CB250R',
            'cl250' => 'CL250',
            'cl250-e-clutch' => 'CL250',
            'gb350' => 'GB350',
            'gb350s' => 'GB350S',
            'cbr250rr' => 'CBR250RR',
            'cbr400r' => 'CBR400R',
            'cbr600rr' => 'CBR600RR',
            'crf250l' => 'CRF250L',

            // レジャー
            'monkey-125' => 'MONKEY125',
            'dax-125' => 'DAX125',
            'dax125' => 'DAX125',
            'grom' => 'GROM',

            // スクーター
            'pcx' => 'PCX',
            'pcx-125' => 'PCX',
            'pcx-160' => 'PCX160',
            'adv-160' => 'ADV160',
            'forza' => 'FORZA',
            'lead-125' => 'LEAD125',
            'dio110' => 'DIO110',
            'dio110-2' => 'DIO110',
            'dio110-3' => 'DIO110',
            'dio110-lite' => 'DIO110',
            'giorno' => 'GIORNO',
            'dunk' => 'DUNK',
            'gyro-canopy' => 'GYROCANOPY',
        ],
    ],

];
