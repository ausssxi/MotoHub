<?php

declare(strict_types=1);

// パーツマップの側面図（SVG）とホットスポットの定義。
//
// ★ 絵は自作の線画のみ（resources/views/components/bike-silhouette/{type}.blade.php）。
//   メーカーのパーツリストの分解図・写真のトレース・ロゴは使わない。
// ★ 座標は各SVGの viewBox「0 0 360 200」基準。ホットスポットの丸は半径22（=直径44px相当）で描く。
// ★ ここに無いタイプ、bike_models.body_type が null の車種は 'generic' を使う。
//
// 部位のキーは config/part_zones.php と対応していること（ビュー側で突き合わせる）。

return [

    // 側面図を用意しているタイプ。ここに無い body_type は generic にフォールバックする
    'types' => ['classic', 'generic', 'naked', 'scooter', 'american', 'offroad', 'sport'],

    // タイプ別のホットスポット座標 [x, y]（各SVGの描画に合わせてある）
    'zones' => [
        'classic' => [
            'front_wheel' => [272, 140],
            'rear_wheel' => [100, 140],
            'engine' => [176, 132],
            'electrical' => [130, 118],
            'drive' => [146, 141],
            'exhaust' => [124, 158],
            'tank' => [200, 96],
            'seat' => [156, 98],
            'light' => [254, 86],
        ],

        'naked' => [
            'front_wheel' => [280, 142],
            'rear_wheel' => [90, 142],
            'engine' => [174, 134],
            'electrical' => [206, 114],
            'drive' => [124, 142],
            'exhaust' => [160, 160],
            'tank' => [202, 94],
            'seat' => [134, 90],
            'light' => [252, 86],
        ],

        'scooter' => [
            'front_wheel' => [276, 146],
            'rear_wheel' => [96, 146],
            'engine' => [120, 144],
            'electrical' => [196, 122],
            'drive' => [136, 150],
            'exhaust' => [130, 156],
            'tank' => [166, 118],
            'seat' => [144, 100],
            'light' => [248, 100],
        ],

        'american' => [
            'front_wheel' => [288, 140],
            'rear_wheel' => [84, 142],
            'engine' => [170, 142],
            'electrical' => [112, 132],
            'drive' => [136, 143],
            'exhaust' => [108, 158],
            'tank' => [204, 100],
            'seat' => [122, 116],
            'light' => [258, 96],
        ],

        'offroad' => [
            'front_wheel' => [278, 144],
            'rear_wheel' => [96, 144],
            'engine' => [174, 134],
            'electrical' => [126, 116],
            'drive' => [146, 146],
            'exhaust' => [140, 162],
            'tank' => [204, 96],
            'seat' => [160, 100],
            'light' => [254, 84],
        ],

        'sport' => [
            'front_wheel' => [272, 144],
            'rear_wheel' => [100, 144],
            'engine' => [178, 130],
            'electrical' => [138, 112],
            'drive' => [148, 146],
            'exhaust' => [186, 150],
            'tank' => [192, 104],
            'seat' => [120, 110],
            'light' => [244, 106],
        ],

        'generic' => [
            'front_wheel' => [272, 140],
            'rear_wheel' => [100, 140],
            'engine' => [176, 132],
            'electrical' => [136, 116],
            'drive' => [140, 144],
            'exhaust' => [132, 164],
            'tank' => [210, 96],
            'seat' => [162, 98],
            'light' => [254, 86],
        ],
    ],

    // 自動割り当て（bikes:assign-body-type）で使う categories.name → body_type の対応。
    // ここに無い分類はすべて generic。
    'category_map' => [
        'ネイキッド' => 'naked',
        'スポーツ/レプリカ' => 'sport',
        '原付スクーター' => 'scooter',
        'スクーター(50cc以上)' => 'scooter',
        'オフロード' => 'offroad',
        'アドベンチャー' => 'offroad',
        'アメリカン' => 'american',
        'クラシック' => 'classic',

        // 2026-12-03 追加（generic に落ちていた分で、骨格が既存の絵と同じもの）
        // ★ ツアラーは暫定で naked。sport の絵ができたら見直す。
        'ツアラー' => 'naked',
        'ミニバイク' => 'naked',
        'ストリートファイター' => 'naked',
        'ストリート' => 'naked',
        'オールドルック' => 'scooter',       // ビーノ・ジョルノ等のレトロ調スクーター
        'スクーター/126cc以上' => 'scooter',
        'スクーター/51～125cc' => 'scooter', // 「～」は全角。bike_models.category の表記に合わせる
        'スクランブラー' => 'offroad',
        'コンペティション' => 'offroad',

        // ★ 据え置き（generic のまま）：電動バイク(EV)・トライクは側面図の骨格が別物。
        //   その他／不明／輸入車／未設定は判定不能。
    ],
];
