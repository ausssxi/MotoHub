<?php

declare(strict_types=1);

// model_parts.system の定義。CSV取り込みのホワイトリストであり、表示の並び順でもある。
//
// ★ ここに無い system は取り込み時に警告＋skip（辞書に無い値を黙って入れない）。
// ★ config:cache は本番で運用していないので、追加は次リクエストで反映される。

return [
    'carburetor' => ['label' => 'キャブレター', 'order' => 10],
    'engine' => ['label' => 'エンジン', 'order' => 20],
    'electrical' => ['label' => '電装', 'order' => 30],
    'brake' => ['label' => 'ブレーキ', 'order' => 40],
    'drivetrain' => ['label' => '駆動（チェーン・スプロケット）', 'order' => 50],
    'suspension' => ['label' => 'サスペンション', 'order' => 60],
    'fuel' => ['label' => '燃料系', 'order' => 70],
    'gasket' => ['label' => 'ガスケット・シール', 'order' => 80],
    'rubber' => ['label' => 'ゴム部品', 'order' => 90],
    // ★ 2026-12-11 追加。品番からの分類（config/part_categories.php）の行き先として使う。
    //   model_parts の取り込みでもこのキーが使えるようになる（ホワイトリストを兼ねているため）。
    'exhaust' => ['label' => '排気（マフラー）', 'order' => 100],
    'wheel' => ['label' => 'ホイール・タイヤまわり', 'order' => 110],
    'exterior' => ['label' => '外装（カウル・フェンダー・シート）', 'order' => 120],
    'steering' => ['label' => 'ハンドル・ステアリング', 'order' => 130],
    'standard' => ['label' => 'ボルト・ナット・ベアリング', 'order' => 140],
    'other' => ['label' => 'その他', 'order' => 999],
];
