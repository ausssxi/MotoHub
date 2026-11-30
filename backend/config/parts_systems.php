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
    'other' => ['label' => 'その他', 'order' => 999],
];
