<?php

declare(strict_types=1);

// パーツマップの「部位 → その部位の部品」定義。
//
// kind:
//   'fitment' … model_fitments の該当 task を見る。verified_at がある行だけ「適合」として出す。
//               無ければ「未登録」として、keyword での検索リンクに切り替える。
//   'spec'    … bike_models のスペック列（タイヤサイズ）。MotoHubが確認した適合ではないので
//               「スペック表記（要確認）」として出す。同じ部品に verified な fitment があれば
//               そちらを優先して「適合」で出す。
//   'search'  … 確認済みデータを持たない部品。「要確認」として検索リンクだけ出す。
//
// query（検索語の組み立て方）:
//   'bike'   … 「メーカー名（カタカナ） 車種名 keyword」。型式は入れない（0件になりやすい）
//   'number' … 規格の型番だけ（プラグ・バッテリー）。型番が無ければ 'bike' に落ちる
//   'size'   … 「サイズ keyword」（タイヤ）。サイズが取れなければ 'bike' に落ちる
//   'oil'    … 「粘度 JASO規格 エンジンオイル 4サイクル」。粘度が取れなければ「JASO 規格 …」
//
// exclude … 商品名に含まれていたら外す語。require … どれも入っていなければ外す語。
// prefer  … 商品名に含まれていたら上に並べる語（前後の区別など）。
//
// ★ 推測で適合を作らない。ここに書くのは「どの部品を並べるか」と「探し方」だけ。
// ★ 除外語は部分一致で効く。その部品の名前の一部になっている語は入れないこと
//   （例：フォークオイルシールに「フォークオイル」を入れると全部落ちる）。
// ★ チェーンサイズとオイル粘度のデータは未整備。無いときは 'bike' / JASO で探す。

return [

    'front_wheel' => [
        'label' => 'フロントタイヤ・前まわり',
        'items' => [
            // spec_keyword … サイズで検索するときに添える語（「120/80-17 タイヤ」）。
            // 「フロントタイヤ」だと商品名に一致せず0件になりやすいので短くする。
            [
                'label' => 'フロントタイヤ',
                'key' => 'tire_front',
                'kind' => 'spec',
                'spec' => 'tire_size_front',
                'fitment_task' => 'tire_front',
                'keyword' => 'フロントタイヤ',
                'spec_keyword' => 'タイヤ',
                'query' => 'size',
                // 必須語はサイズの数字（「90/100」など）をコード側で足す
                'require' => ['タイヤ'],
                'exclude' => ['チューブ', 'ゲージ', 'レバー', 'ホイール', 'エアバルブ', 'パンク', 'ビード'],
                'prefer' => ['フロント'],
            ],
            [
                'label' => 'ブレーキパッド（前）',
                'key' => 'brake_pad_front',
                'kind' => 'search',
                'keyword' => 'ブレーキパッド',
                'query' => 'bike',
                'require' => ['パッド'],
                'exclude' => ['フルード', 'キャリパー', 'ディスク', 'グリス', 'ピン'],
                // 前後は検索語に入れず、商品名が一致する側を上に並べる
                'prefer' => ['フロント', '前'],
            ],
            [
                'label' => 'ブレーキディスク（前）',
                'key' => 'brake_disc_front',
                'kind' => 'search',
                'keyword' => 'ブレーキディスク',
                'query' => 'bike',
                // 「ディスクブレーキ仕様のフロントスプリング」のような別部品が混ざるので複合語で縛る
                'require' => ['ブレーキディスク', 'ディスクローター', 'ブレーキローター', 'ディスクプレート'],
                'exclude' => ['パッド', 'カバー'],
                'prefer' => ['フロント', '前'],
            ],
            [
                'label' => 'フロントフォークオイルシール',
                'key' => 'fork_oil_seal',
                'kind' => 'search',
                'keyword' => 'フォークオイルシール',
                'query' => 'bike',
                'require' => ['シール'],
                // 「フォークオイル」は部品名の一部なので除外語にできない（入れると全部落ちる）
                'exclude' => ['工具', 'ジョッキ', 'プッシャー'],
            ],
        ],
    ],

    'rear_wheel' => [
        'label' => 'リアタイヤ・後まわり',
        'items' => [
            [
                'label' => 'リアタイヤ',
                'key' => 'tire_rear',
                'kind' => 'spec',
                'spec' => 'tire_size_rear',
                'fitment_task' => 'tire_rear',
                'keyword' => 'リアタイヤ',
                'spec_keyword' => 'タイヤ',
                'query' => 'size',
                'require' => ['タイヤ'],
                'exclude' => ['チューブ', 'ゲージ', 'レバー', 'ホイール', 'エアバルブ', 'パンク', 'ビード'],
                'prefer' => ['リア'],
            ],
            [
                // ドラムの車種はシュー、ディスクの車種はパッド。どちらも拾う
                'label' => 'ブレーキシュー／パッド（後）',
                'key' => 'brake_pad_rear',
                'kind' => 'search',
                'keyword' => 'ブレーキパッド',
                'query' => 'bike',
                'require' => ['パッド', 'シュー'],
                'exclude' => ['フルード', 'キャリパー', 'ディスク', 'グリス', 'ピン'],
                'prefer' => ['リア', '後'],
            ],
            [
                'label' => 'リアサスペンション',
                'key' => 'rear_suspension',
                'kind' => 'search',
                'keyword' => 'リアサスペンション',
                'query' => 'bike',
                'require' => ['サス', 'ショック'],
                'exclude' => ['ステッカー', 'カバー'],
            ],
        ],
    ],

    'engine' => [
        'label' => 'エンジン',
        'items' => [
            [
                'label' => 'スパークプラグ',
                'key' => 'plug',
                'kind' => 'fitment',
                'fitment_task' => 'plug',
                'keyword' => 'プラグ',
                'query' => 'number',
                // 必須語は型番そのもの（コード側で足す）
                'require' => [],
                'exclude' => ['キャップ', 'レンチ', 'コード', 'ホルダー', 'ゲージ'],
            ],
            [
                'label' => 'エンジンオイル',
                'key' => 'engine_oil',
                'kind' => 'fitment',
                'fitment_task' => 'oil',
                'keyword' => 'エンジンオイル',
                'query' => 'oil',
                'require' => ['オイル'],
                'exclude' => ['フィルター', 'エレメント', 'oリング', 'ジョッキ', 'ポンプ', 'オイルシール', '添加剤', '2サイクル', '2スト'],
            ],
            [
                'label' => 'オイルフィルター',
                'key' => 'oil_filter',
                'kind' => 'search',
                'keyword' => 'オイルフィルター',
                'query' => 'bike',
                'require' => ['フィルター', 'エレメント'],
                // 「エンジンオイル」は部品名の一部（エンジンオイルフィルター）なので入れない
                // 「オイルフィルターカバー」はドレスアップ品なので外す
                'exclude' => ['オイル1l', 'オイル4l', 'オイル20l', 'レンチ', 'カバー'],
            ],
            [
                'label' => 'エアフィルター',
                'key' => 'air_filter',
                'kind' => 'search',
                'keyword' => 'エアフィルター',
                'query' => 'bike',
                'require' => ['エア'],
                'exclude' => ['オイルフィルター', 'ケース', 'クリーナー液'],
            ],
            [
                'label' => 'ガスケット',
                'key' => 'gasket',
                'kind' => 'search',
                'keyword' => 'ガスケット',
                'query' => 'bike',
                'require' => ['ガスケット'],
                'exclude' => [],
            ],
        ],
    ],

    'electrical' => [
        'label' => '電装',
        'items' => [
            [
                'label' => 'バッテリー',
                'key' => 'battery',
                'kind' => 'fitment',
                'fitment_task' => 'battery',
                'keyword' => 'バッテリー',
                'query' => 'number',
                // 必須語は型番そのもの（コード側で足す）
                'require' => [],
                'exclude' => ['充電器', 'テスター', 'ケーブル', '端子', 'ターミナル'],
            ],
            [
                'label' => 'ヒューズ',
                'key' => 'fuse',
                'kind' => 'search',
                'keyword' => 'ヒューズ',
                'query' => 'bike',
                'require' => ['ヒューズ'],
                'exclude' => [],
            ],
            [
                'label' => 'レギュレーター',
                'key' => 'regulator',
                'kind' => 'search',
                'keyword' => 'レギュレーター',
                'query' => 'bike',
                'require' => ['レギュレーター', 'レギュレター', 'レギュレータ'],
                'exclude' => [],
            ],
            [
                'label' => 'ウインカー',
                'key' => 'winker',
                'kind' => 'search',
                'keyword' => 'ウインカー',
                'query' => 'bike',
                'require' => ['ウインカー', 'ウィンカー'],
                'exclude' => ['リレーのみ'],
            ],
        ],
    ],

    'drive' => [
        'label' => '駆動系',
        'items' => [
            [
                'label' => 'ドライブチェーン',
                'key' => 'drive_chain',
                'kind' => 'fitment',
                'fitment_task' => 'chain',
                'keyword' => 'ドライブチェーン',
                'query' => 'bike',
                'require' => ['チェーン'],
                'exclude' => ['給油', 'ルブ', 'クリーナー', 'カッター', '工具'],
            ],
            [
                'label' => 'スプロケット',
                'key' => 'sprocket',
                'kind' => 'search',
                'keyword' => 'スプロケット',
                'query' => 'bike',
                'require' => ['スプロケット'],
                'exclude' => ['カバー', 'ガード'],
            ],
            [
                'label' => 'チェーンルブ・清掃用品',
                'key' => 'chain_lube',
                'kind' => 'search',
                'keyword' => 'チェーンルブ',
                'query' => 'bike',
                'require' => ['ルブ', 'クリーナー', 'オイル'],
                'exclude' => [],
            ],
        ],
    ],

    'exhaust' => [
        'label' => 'マフラー・排気',
        'items' => [
            [
                'label' => 'マフラー',
                'key' => 'muffler',
                'kind' => 'search',
                'keyword' => 'マフラー',
                'query' => 'bike',
                'require' => ['マフラー'],
                // 「サイレンサー」はマフラー本体の商品名にも入るので除外しない
                'exclude' => ['ガスケット', 'バンド', '耐熱塗料'],
            ],
            [
                'label' => 'エキゾーストガスケット',
                'key' => 'exhaust_gasket',
                'kind' => 'search',
                'keyword' => 'マフラーガスケット',
                'query' => 'bike',
                'require' => ['ガスケット'],
                'exclude' => [],
            ],
        ],
    ],

    'tank' => [
        'label' => 'タンク・燃料系',
        'items' => [
            [
                'label' => 'フューエルコック',
                'key' => 'fuel_cock',
                'kind' => 'search',
                'keyword' => 'フューエルコック',
                'query' => 'bike',
                'require' => ['コック'],
                'exclude' => ['カバー', 'パッド'],
            ],
            [
                'label' => 'タンクキャップ',
                'key' => 'tank_cap',
                'kind' => 'search',
                'keyword' => 'タンクキャップ',
                'query' => 'bike',
                'require' => ['キャップ'],
                // キャップ用のネジ・ボルトだけの商品は外す
                'exclude' => ['カバー', 'パッド', 'スクリュー', 'ボルト'],
            ],
            [
                'label' => 'フューエルホース',
                'key' => 'fuel_hose',
                'kind' => 'search',
                'keyword' => 'フューエルホース',
                'query' => 'bike',
                'require' => ['ホース'],
                'exclude' => ['カバー'],
            ],
            [
                'label' => 'キャブレター関連',
                'key' => 'carburetor',
                'kind' => 'search',
                'keyword' => 'キャブレター',
                'query' => 'bike',
                'require' => ['キャブ'],
                'exclude' => ['カバー'],
            ],
        ],
    ],

    'seat' => [
        'label' => 'シート・外装',
        'items' => [
            [
                'label' => 'シート',
                'key' => 'seat',
                'kind' => 'search',
                'keyword' => 'シート',
                'query' => 'bike',
                'require' => ['シート'],
                // 車体用の防水カバーが混ざるので外す
                'exclude' => ['バイクカバー', '車体カバー', 'ボディカバー', 'シートカバー', 'カウル'],
            ],
            [
                'label' => 'シートカバー',
                'key' => 'seat_cover',
                'kind' => 'search',
                'keyword' => 'シートカバー',
                'query' => 'bike',
                'require' => ['シート'],
                'exclude' => ['バイクカバー', '車体カバー', 'ボディカバー'],
            ],
            [
                'label' => 'グリップ',
                'key' => 'grip',
                'kind' => 'search',
                'keyword' => 'グリップ',
                'query' => 'bike',
                'require' => ['グリップ'],
                // 「タンデムグリップ付きキャリア」のような別部品が混ざる
                'exclude' => ['タンクパッド', 'キャリア'],
            ],
        ],
    ],

    'light' => [
        'label' => 'ライト・ミラー',
        'items' => [
            [
                'label' => 'ヘッドライトバルブ',
                'key' => 'headlight_bulb',
                'kind' => 'search',
                'keyword' => 'ヘッドライトバルブ',
                'query' => 'bike',
                'require' => ['バルブ', 'led'],
                'exclude' => ['ウインカー', 'テール', 'ナンバー', 'ケース'],
            ],
            [
                'label' => 'テールランプ',
                'key' => 'tail_lamp',
                'kind' => 'search',
                'keyword' => 'テールランプ',
                'query' => 'bike',
                'require' => ['テール'],
                'exclude' => [],
            ],
            [
                'label' => 'ミラー',
                'key' => 'mirror',
                'kind' => 'search',
                'keyword' => 'ミラー',
                'query' => 'bike',
                'require' => ['ミラー'],
                // 「ミラーブラックのマフラー」「バッグミラー付きの風防」が混ざる
                'exclude' => ['マフラー', 'ウインドシールド', '風防', 'ヘルメット'],
            ],
        ],
    ],
];
