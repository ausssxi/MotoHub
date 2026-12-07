<?php

declare(strict_types=1);

// バイク買取の提携サービス（レントラックス・提携済み）。
//
// ★ リンクURLは .env に置く。未設定のサービスは画面に出さない（空のカードを出さない）。
//     BUYBACK_MUSCLE_URL / BUYBACK_PASSION_URL / BUYBACK_GOODSPEED_URL
//
// ★ 表示計測用の画像（1×1）も .env に置く。設定されていればリンクの近くに出す。
//     BUYBACK_MUSCLE_IMP_URL / BUYBACK_PASSION_IMP_URL / BUYBACK_GOODSPEED_IMP_URL
//   未設定なら出さない。リンクURLだけ・計測URLだけ、どちらでも動く。
//
// ★ note（説明）に書いてよいのは、広告主の公式に書いてある事実だけ。
//   査定額・「高く売れる」などの数字や効果は書かない（こちらで作らない）。
//   公式の記載が確認できていないサービスは空のままにする＝名前とボタンだけ出る。
//
// ★ 成果地点と報酬は社内の情報。画面には出さないのでコメントで持つ：
//     マッスル         … 成約 7,040円
//     バイクパッション … 申込 6,160円
//     グッドスピード   … 成約 6,160円
//
// ★ リンクは rel="nofollow sponsored noopener"、見出しに PR 表記を出す（partials/buyback_services）。

return [

    // 並び順はこの順番どおり（マッスル → バイクパッション → グッドスピード）
    'services' => [

        [
            'key' => 'muscle',
            'name' => 'マッスル',
            'url' => env('BUYBACK_MUSCLE_URL'),
            'imp_url' => env('BUYBACK_MUSCLE_IMP_URL'),
            // 公式の記載を確認できたら書く（未確認のうちは空）
            'note' => '',
        ],

        [
            'key' => 'passion',
            'name' => 'バイクパッション',
            'url' => env('BUYBACK_PASSION_URL'),
            'imp_url' => env('BUYBACK_PASSION_IMP_URL'),
            'note' => '',
        ],

        [
            'key' => 'goodspeed',
            'name' => 'グッドスピード',
            'url' => env('BUYBACK_GOODSPEED_URL'),
            'imp_url' => env('BUYBACK_GOODSPEED_IMP_URL'),
            // 内田が確認した事実
            'note' => '出張買取は東海・兵庫・福岡。他地域はWeb査定。',
        ],

    ],

];
