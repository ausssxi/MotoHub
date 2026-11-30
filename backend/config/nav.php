<?php

declare(strict_types=1);

// 新UI（4本柱）のナビゲーション定義。
//
// ここが「柱」と「その他」の唯一の正。参照している場所が複数あるため、
// リンクを足す/消すときは必ずこのファイルだけを直すこと：
//   - PCヘッダー            components/navigation.blade.php
//   - スマホ下部ナビ(5タブ)  components/bottom-nav.blade.php
//   - その他（PC▾ / /more） components/other-menu.blade.php
//   - トップ「MotoHubでできること」「その他のコンテンツ」 bikes/index.blade.php
//
// ★ config:cache は本番で運用していない（CLAUDE.md）。このファイルの変更は次リクエストで反映される。
//
// 'active' は request()->is() に渡すパターン。今いる柱をオレンジのピルで出すために使う。
// 'route'  はルート名。存在しないルート名を書くと route() が例外を投げるので、
//          追加時は tests/Feature/NewUi/NavigationLinksTest.php が全件 200 を確認する。

return [

    // ------------------------------------------------------------------
    // 4本柱
    // ------------------------------------------------------------------
    'pillars' => [
        [
            'key' => 'bikes',
            'label' => 'バイクを探す',
            'short' => '探す',          // スマホ下部ナビ用の短いラベル
            'icon' => 'search',
            'route' => 'bikes.search',
            'active' => ['bikes/*'],
            'lead' => '全国の販売店の在庫をまとめて検索。相場と値下げもひと目で。',
            'lead_short' => '全国の在庫を横断検索',
            'links' => [
                ['label' => '横断検索', 'route' => 'bikes.search'],
                ['label' => 'AIで探す', 'route' => 'ai-search'],
                ['label' => 'バイク相性診断', 'route' => 'shindan.index'],
                ['label' => '相場・値下げ', 'route' => 'market'],
            ],
        ],
        [
            'key' => 'map',
            'label' => 'マップ',
            'short' => 'マップ',
            'icon' => 'map-pin',
            'route' => 'riders.map',
            // 既存のショップ・駐車場・POI・レンタル系はすべてマップの柱に属する
            'active' => [
                'riders-map*', 'parking*', 'shops*',
                'michinoeki*', 'gs*', 'konbini*', 'senshajo*',
                'rental-garage*', 'rental-bike*',
            ],
            'lead' => '駐車場、ショップ、修理を受けてくれるお店。走るための地図。',
            'lead_short' => '駐車場・ショップ・修理',
            'links' => [
                ['label' => 'ライダーズマップ', 'route' => 'riders.map'],
                ['label' => 'バイク駐車場', 'route' => 'parking.index'],
                ['label' => 'ショップを探す', 'route' => 'shops.area.index'],
                ['label' => '整備・修理のお店', 'route' => 'shops.repair.index'],
            ],
        ],
        [
            'key' => 'parts',
            'label' => 'パーツ',
            'short' => 'パーツ',
            'icon' => 'wrench',
            'route' => 'parts.index',
            'active' => ['parts*', 'maintenance/*'],
            'badge' => 'NEW',
            'lead' => '車種から部品と品番を探す。純正・社外・互換品まで。',
            'lead_short' => '車種から部品と品番',
            // 適合表（fitments.show）は /maintenance/{車種}/{作業} で車種スラグが必須のため、
            // 柱カードからの汎用リンクは張れない。車種ページ側からの導線に任せる。
            'links' => [
                ['label' => 'パーツを探す', 'route' => 'parts.index'],
                ['label' => 'タイヤ', 'route' => 'parts.category', 'params' => ['slug' => 'tire']],
                ['label' => 'エンジンオイル', 'route' => 'parts.category', 'params' => ['slug' => 'oil']],
                ['label' => 'バッテリー', 'route' => 'parts.category', 'params' => ['slug' => 'battery']],
            ],
        ],
        [
            'key' => 'store',
            'label' => 'ストア',
            'short' => 'ストア',
            'icon' => 'shopping-bag',
            'route' => 'store.index',
            'active' => ['store*'],
            'badge' => 'COMING SOON',
            'badge_short' => '準備中',
            'coming_soon' => true,
            'lead' => 'OH済みキャブ、リユースパーツ。手を入れて、よみがえらせた部品を。',
            'lead_short' => 'OH済みキャブ・リユース',
            'links' => [
                ['label' => '準備中のお知らせ', 'route' => 'store.index'],
            ],
        ],
    ],

    // ------------------------------------------------------------------
    // その他（PCドロップダウン＝スマホ /more ＝トップ最下部。すべて同じ中身）
    //
    // ステップ0で洗い出した既存ナビ・フッターのリンクを漏れなく収容している。
    // 柱（上の pillars）に入ったもの、フッター専売のもの（運営者情報・規約・POI各種）は除く。
    // ------------------------------------------------------------------
    'other' => [
        [
            'title' => '探す（もっと）',
            'items' => [
                ['label' => '車種カタログ', 'route' => 'bikes.models', 'icon' => 'book-open'],
                ['label' => '都道府県から探す', 'route' => 'bikes.prefectures', 'icon' => 'map'],
                ['label' => 'お買い得バイク', 'route' => 'bikes.bargains', 'icon' => 'tag'],
                ['label' => '輸入バイク中古車', 'route' => 'bikes.overseas', 'icon' => 'globe'],
                ['label' => '絶版バイク・生産終了モデル', 'route' => 'bikes.discontinued', 'icon' => 'clock'],
                ['label' => 'タイヤサイズから探す', 'route' => 'bikes.tire_size.index', 'icon' => 'circle-dot'],
                ['label' => '車種を比較する', 'route' => 'bikes.model_compare_hub', 'icon' => 'scale'],
                // ★ 旧トップにしか無かった導線（店名でのショップ検索）。柱の「ショップを探す」は
                //   エリア一覧（shops.area.index）なので、店名検索はここに残して拾えるようにする。
                ['label' => 'ショップを店名で探す', 'route' => 'shops.search', 'icon' => 'store'],
            ],
        ],
        [
            'title' => '相場とデータ',
            'items' => [
                ['label' => '相場', 'route' => 'market', 'icon' => 'line-chart'],
                ['label' => '相場ランキング', 'route' => 'bikes.trends', 'icon' => 'trending-up'],
                ['label' => '地域別価格', 'route' => 'bikes.region_price_index', 'icon' => 'map-pinned'],
                ['label' => '売れ筋ランキング', 'route' => 'ranking.index', 'icon' => 'trophy'],
                ['label' => 'バイクを売る', 'route' => 'sell.index', 'icon' => 'coins'],
                ['label' => 'データ提供', 'route' => 'data', 'icon' => 'database'],
            ],
        ],
        [
            'title' => '保険・盗難・愛車',
            'items' => [
                ['label' => 'バイク保険・維持費', 'route' => 'hoken', 'icon' => 'shield'],
                ['label' => '盗難対策', 'route' => 'theft', 'icon' => 'shield-alert'],
                ['label' => 'オーナーレビュー', 'route' => 'bikes.reviews_index', 'icon' => 'star'],
                ['label' => 'みんなの愛車ガレージ', 'route' => 'garage.public.index', 'icon' => 'bike'],
                ['label' => '愛車ガレージ（マイバイク）', 'route' => 'mybikes.index', 'icon' => 'wrench'],
                ['label' => 'お気に入り', 'route' => 'wishlist', 'icon' => 'heart'],
            ],
        ],
        [
            'title' => '読む・学ぶ',
            'items' => [
                ['label' => 'ニュース', 'route' => 'news.index', 'icon' => 'newspaper'],
                ['label' => 'ブログ', 'route' => 'blog.index', 'icon' => 'pen-line'],
                ['label' => '免許・教習所', 'route' => 'license.index', 'icon' => 'book-open'],
                ['label' => '教習所を探す', 'route' => 'license.schools.index', 'icon' => 'map-pin'],
                ['label' => 'ツーリング', 'route' => 'touring.index', 'icon' => 'mountain'],
                ['label' => '特集・おすすめ', 'route' => 'features.index', 'icon' => 'layout-grid'],
            ],
        ],
        [
            'title' => 'ツール',
            'items' => [
                ['label' => 'AIで探す', 'route' => 'ai-search', 'icon' => 'bot'],
                ['label' => 'バイク相性診断', 'route' => 'shindan.index', 'icon' => 'sparkles'],
                ['label' => '車種判定AI', 'route' => 'bikes.identify', 'icon' => 'scan-eye'],
                ['label' => '症状から診断', 'route' => 'trouble.index', 'icon' => 'stethoscope'],
                ['label' => 'AR駐車場ファインダー', 'route' => 'ar.index', 'icon' => 'camera'],
                ['label' => '相場ウィジェット', 'route' => 'pages.widget', 'icon' => 'code-2'],
            ],
        ],
        // ★「遊ぶ」グループはここに書かない。
        //   ゲームは config/games.php が唯一の正で、components/other-menu.blade.php が
        //   そこから各ゲームの「紹介ページ」へのリンクを組み立てて末尾に足す。
        //   （ゲーム本体 /play はナビに出さない）
    ],
];
