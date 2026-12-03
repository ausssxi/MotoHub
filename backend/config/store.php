<?php

declare(strict_types=1);

// ストア（/store）で紹介する商品。DBは使わず、ここに手で書いたものだけを出す。
//
// ★ 外部モール（ヤフオク／メルカリ）の価格・在庫をAPIやスクレイピングで取りに行かない。
//   price_label は「表示用の文字列」で、モールごとに違う値を1行で書く。
// ★ links が null のモールはボタンを出さない。
// ★ status=sold / ended はボタンを出さず、実績として残す（詳細は noindex）。
// ★ config:cache は本番で運用していないので、ここの変更は次リクエストで反映される。
//
// 画像：backend/public/ からの相対パスで書く（表示は asset()）。
//   例 'images/store/gt750-carb-01/01.jpg' → backend/public/images/store/gt750-carb-01/01.jpg
//   ★ git管理なので、コミットすれば deploy.sh（git pull）でそのまま本番へ届く。
//   ★ 長辺1200px・JPEG品質80程度に縮小したものを置くこと。
//   ★ 拡張子は .jpg にすること。.gitignore がリポジトリ全体で *.png を無視しており、
//     PNGを置くとコミットされず本番に出ない（store配下だけ例外指定してあるが、
//     容量の点でも写真はJPEGが前提）。
//   ファイルが無いものは自動的に飛ばし、1枚も無ければグレーのプレースホルダを出す。

return [

    'items' => [
        [
            'slug' => 'gt750-mikuni-triple-carb-01',
            'title' => 'スズキ GT750 純正ミクニ 3連キャブ',
            'subtitle' => '分解清掃・ガスケット新品・フロート修理済',
            'status' => 'on_sale',          // on_sale | sold | ended
            'price_label' => '29,800円〜',   // 表示用の文字列（モールごとに違うため）
            // backend/public/images/store/gt750-carb-01/ に 01〜05.jpg を置く。
            // 未配置のあいだは自動的に飛ばされ、プレースホルダが出る（置いた時点で表示される）。
            'images' => [
                'images/store/gt750-carb-01/01.jpg',
                'images/store/gt750-carb-01/02.jpg',
                'images/store/gt750-carb-01/03.jpg',
                'images/store/gt750-carb-01/04.jpg',
                'images/store/gt750-carb-01/05.jpg',
            ],
            'summary' => '3連のまま分解し、つけ置き洗浄。フロートチャンバーガスケットを新品に交換し、フロートのピンホールをはんだで修理しました。',
            'work_done' => [
                '3連のまま分解し、つけ置き洗浄',
                'フロートチャンバーガスケット新品交換（CIX製）',
                'フロートのピンホールをはんだで修理',
                'パイロットスクリュー 3/4回転戻し',
                'ダイヤフラム目視確認（穴・裂けなし）',
            ],
            'notes' => [
                '車体への取り付け・エンジン始動での確認はしていません',
                '同調は取っていません',
                'ホース類は交換をおすすめします',
            ],
            'bike_model_slug' => 'gt750',    // 車種ページへのリンク用（無ければ null）
            'blog_slugs' => ['jrsevyrqdscxuv', 'qmrje6okftstqw', '84n346v2veris3'],
            'links' => [
                'yahoo' => 'https://auctions.yahoo.co.jp/jp/auction/t1254752615',
                'mercari' => 'https://jp.mercari.com/item/m31029486090',
            ],
            'listed_at' => '2026-12-03',
            'sold_at' => null,
        ],
    ],

    // 購入ボタンの表示名。ここに無いキーは links に書いても出さない（表記ゆれ防止）
    'malls' => [
        'yahoo' => ['label' => 'ヤフオクで見る', 'icon' => 'gavel'],
        'mercari' => ['label' => 'メルカリで見る', 'icon' => 'shopping-bag'],
    ],
];
