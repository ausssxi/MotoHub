<?php

declare(strict_types=1);

// ゲームの定義。紹介ページ（既存URL）とゲーム本体（/play）の唯一の正。
//
// 参照している場所：
//   - 紹介ページ        resources/views/games/intro/*.blade.php（components/game-intro.blade.php 経由）
//   - その他の「遊ぶ」   components/other-menu.blade.php
//   - sitemap           app/Console/Commands/GenerateSitemap.php（紹介ページのみ登録）
//
// ★ 文言は既存ページ・既存コンポーネントから拾えた範囲だけを入れている。
//   拾えなかった所は '[TODO: 遊び方]' のまま残し、創作していない（内田が後で差し替え）。
//   出典：
//     quiz        … resources/views/quiz/index.blade.php の metaDescription
//     warashibe   … resources/views/warashibe/index.blade.php の metaDescription
//     puzzle      … resources/js/components/BikePuzzle.jsx の「遊び方」708-711行
//     subaracity  … resources/js/components/SubaraCity.jsx の HowToModal 1271-1295行
//     riders-tower… resources/views/games/riders-tower.blade.php の og:description
//
// ★ screenshot は public/ 配下の既存画像。無いものは null にしてあり、
//   紹介ページ側は枠だけを出す（内田が後で差し替え）。

return [

    'quiz' => [
        'label' => 'バイク4択クイズ',
        'intro_route' => 'quiz',
        'play_route' => 'quiz.play',
        'icon' => 'gamepad-2',
        'lead' => 'MotoHubの実データを使ったバイク4択クイズ。中古価格、売れ筋ランキング、売却スピード、地域別人気をクイズで学べます。',
        'steps' => ['[TODO: 遊び方]'],
        'screenshot' => 'images/quiz/main-normal.png',
        'og_image' => null,
    ],

    'warashibe' => [
        'label' => 'バイクわらしべ長者',
        'intro_route' => 'warashibe',
        'play_route' => 'warashibe.play',
        'icon' => 'gamepad-2',
        'lead' => '蕎麦屋のゲンさんからカブ50をもらい、21人のライダーとバイクを交換してハヤブサを目指す交換パズルゲームです。',
        'steps' => ['[TODO: 遊び方]'],
        'screenshot' => 'images/warashibe/ogp.png',
        'og_image' => 'images/warashibe/ogp.png',
    ],

    'puzzle' => [
        'label' => 'バイク2048',
        'intro_route' => 'puzzle',
        'play_route' => 'puzzle.play',
        'icon' => 'puzzle',
        'lead' => 'カブ50からスタート。同じバイクを合わせてグレードアップし、ゴールドウイングを目指す2048パズルゲームです。',
        'steps' => [
            '上下左右にスワイプ（PCは矢印キー）でタイルを移動',
            '同じバイクがぶつかると合体してグレードアップ',
            'カブ50 → モンキー125 → PCX → … → ゴールドウイングを目指す',
            '動かせなくなったらゲームオーバー',
        ],
        'screenshot' => 'images/puzzle/title_screen.png',
        'og_image' => null,
    ],

    'subaracity' => [
        'label' => 'バイクガレージパズル',
        'intro_route' => 'games.subaracity',
        'play_route' => 'games.subaracity.play',
        'icon' => 'gamepad-2',
        'lead' => '同じメーカー色のブロックを合体させてバイクをレベルアップ。カブ50からゴールドウイングを目指すパズルゲームです。',
        'steps' => [
            '同じ色（メーカー）のバイクをタップして選択、もう一度タップで合体',
            '合体するとレベルアップして上位バイクに変化',
            'Lv10以上は全メーカー共通の世界的名車に進化',
            'メカニックポイントで邪魔なブロックを1つ消せる（100ターンごとに+1）',
            'ガレージ総額を増やして「スバラシガレージ」ランクを目指す',
        ],
        'screenshot' => 'images/subaracity/ogp.png',
        'og_image' => 'images/subaracity/ogp.png',
    ],

    'riders-tower' => [
        'label' => 'バイク日本縦断（ライダーの塔）',
        'intro_route' => 'games.riders-tower',
        'play_route' => 'games.riders-tower.play',
        'icon' => 'tower-control',
        'lead' => 'タップでライダーを召喚し、バイクを強化して日本縦断ツーリングに挑む放置系RPGです。無料・登録不要。',
        'steps' => ['[TODO: 遊び方]'],
        'screenshot' => null,
        'og_image' => null,
    ],
];
