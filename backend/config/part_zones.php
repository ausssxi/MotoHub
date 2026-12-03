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
// ★ 推測で適合を作らない。ここに書くのは「どの部品を並べるか」と「検索語」だけ。
// ★ チェーンサイズとオイル粘度は確認済みデータが無いので、いまは fitment の空（未登録）のまま。

return [

    'front_wheel' => [
        'label' => 'フロントタイヤ・前まわり',
        'items' => [
            // spec_keyword … サイズで検索するときに添える語（「120/80-17 タイヤ」）。
            // 「フロントタイヤ」だと商品名に一致せず0件になりやすいので短くする。
            ['label' => 'フロントタイヤ', 'kind' => 'spec', 'spec' => 'tire_size_front', 'fitment_task' => 'tire_front', 'keyword' => 'フロントタイヤ', 'spec_keyword' => 'タイヤ'],
            ['label' => 'ブレーキパッド（前）', 'kind' => 'search', 'keyword' => 'フロント ブレーキパッド'],
            ['label' => 'ブレーキディスク（前）', 'kind' => 'search', 'keyword' => 'フロント ブレーキディスク'],
            ['label' => 'フロントフォークオイルシール', 'kind' => 'search', 'keyword' => 'フロントフォーク オイルシール'],
        ],
    ],

    'rear_wheel' => [
        'label' => 'リアタイヤ・後まわり',
        'items' => [
            ['label' => 'リアタイヤ', 'kind' => 'spec', 'spec' => 'tire_size_rear', 'fitment_task' => 'tire_rear', 'keyword' => 'リアタイヤ', 'spec_keyword' => 'タイヤ'],
            ['label' => 'ブレーキシュー／パッド（後）', 'kind' => 'search', 'keyword' => 'リア ブレーキパッド'],
            ['label' => 'リアサスペンション', 'kind' => 'search', 'keyword' => 'リアサスペンション'],
        ],
    ],

    'engine' => [
        'label' => 'エンジン',
        'items' => [
            ['label' => 'スパークプラグ', 'kind' => 'fitment', 'fitment_task' => 'plug', 'keyword' => 'プラグ'],
            ['label' => 'エンジンオイル', 'kind' => 'fitment', 'fitment_task' => 'oil', 'keyword' => 'エンジンオイル'],
            ['label' => 'オイルフィルター', 'kind' => 'search', 'keyword' => 'オイルフィルター'],
            ['label' => 'エアフィルター', 'kind' => 'search', 'keyword' => 'エアフィルター'],
            ['label' => 'ガスケット', 'kind' => 'search', 'keyword' => 'ガスケット'],
        ],
    ],

    'electrical' => [
        'label' => '電装',
        'items' => [
            ['label' => 'バッテリー', 'kind' => 'fitment', 'fitment_task' => 'battery', 'keyword' => 'バッテリー'],
            ['label' => 'ヒューズ', 'kind' => 'search', 'keyword' => 'ヒューズ'],
            ['label' => 'レギュレーター', 'kind' => 'search', 'keyword' => 'レギュレーター'],
            ['label' => 'ウインカー', 'kind' => 'search', 'keyword' => 'ウインカー'],
        ],
    ],

    'drive' => [
        'label' => '駆動系',
        'items' => [
            ['label' => 'ドライブチェーン', 'kind' => 'fitment', 'fitment_task' => 'chain', 'keyword' => 'ドライブチェーン'],
            ['label' => 'スプロケット', 'kind' => 'search', 'keyword' => 'スプロケット'],
            ['label' => 'チェーンルブ・清掃用品', 'kind' => 'search', 'keyword' => 'チェーンルブ'],
        ],
    ],

    'exhaust' => [
        'label' => 'マフラー・排気',
        'items' => [
            ['label' => 'マフラー', 'kind' => 'search', 'keyword' => 'マフラー'],
            ['label' => 'エキゾーストガスケット', 'kind' => 'search', 'keyword' => 'エキゾーストガスケット'],
        ],
    ],

    'tank' => [
        'label' => 'タンク・燃料系',
        'items' => [
            ['label' => 'フューエルコック', 'kind' => 'search', 'keyword' => 'フューエルコック'],
            ['label' => 'タンクキャップ', 'kind' => 'search', 'keyword' => 'タンクキャップ'],
            ['label' => 'フューエルホース', 'kind' => 'search', 'keyword' => 'フューエルホース'],
            ['label' => 'キャブレター関連', 'kind' => 'search', 'keyword' => 'キャブレター'],
        ],
    ],

    'seat' => [
        'label' => 'シート・外装',
        'items' => [
            ['label' => 'シート', 'kind' => 'search', 'keyword' => 'シート'],
            ['label' => 'シートカバー', 'kind' => 'search', 'keyword' => 'シートカバー'],
            ['label' => 'グリップ', 'kind' => 'search', 'keyword' => 'グリップ'],
        ],
    ],

    'light' => [
        'label' => 'ライト・ミラー',
        'items' => [
            ['label' => 'ヘッドライトバルブ', 'kind' => 'search', 'keyword' => 'ヘッドライト バルブ'],
            ['label' => 'テールランプ', 'kind' => 'search', 'keyword' => 'テールランプ'],
            ['label' => 'ミラー', 'kind' => 'search', 'keyword' => 'ミラー'],
        ],
    ],
];
