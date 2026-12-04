<?php

declare(strict_types=1);

// 確認待ちリスト（管理画面）で扱う部品の定義。
//
// ★ ここに並ぶのは「スペック表記があるのに、まだ確認していない車種」。
//   確認ボタンを押したものだけが model_fitments の verified 行になる（推測で作らない）。
// ★ あとでチェーン・プラグ・バッテリーに広げるときは、ここに足す。
//   targets の spec はスペック列、task は model_fitments.task。
//
// search_suffix … 調べるためのGoogle検索リンクに添える語（リンクを出すだけで中身は取りに行かない）。

return [

    'tire' => [
        'label' => 'タイヤ（前・後）',
        'search_suffix' => '主要諸元',
        // 並び順に使うクリックの部品キー（config/part_zones.php の key）
        'click_part_keys' => ['tire_front', 'tire_rear'],
        'targets' => [
            'front' => [
                'label' => 'フロント',
                'spec' => 'tire_size_front',
                'task' => 'tire_front',
            ],
            'rear' => [
                'label' => 'リア',
                'spec' => 'tire_size_rear',
                'task' => 'tire_rear',
            ],
        ],
    ],

];
