<?php

declare(strict_types=1);

// ゲームの定義。紹介ページ（既存URL）とゲーム本体（/play）の唯一の正。
//
// 参照している場所：
//   - 紹介ページ        resources/views/games/intro/*.blade.php（components/game-intro.blade.php 経由）
//   - その他の「遊ぶ」   components/other-menu.blade.php
//   - sitemap           app/Console/Commands/GenerateSitemap.php（紹介ページのみ登録）
//
// ★ 文言は既存ページ・既存コンポーネント・ゲーム本体のコードから読み取れた範囲だけ。
//   読み取れなかった所は '[TODO: 遊び方]' のまま残し、創作していない（内田が後で差し替え）。
//   出典：
//     quiz        … lead は resources/views/quiz/index.blade.php の metaDescription。
//                   steps は resources/js/components/BikeQuiz.jsx
//                   （カテゴリ56-61行／Q_COUNT・POINTS_CORRECT 150-151行／
//                     タイム表示631行／お助け useHalfHelp・useStopHelp 316-331行）
//     warashibe   … lead は resources/views/warashibe/index.blade.php の metaDescription。
//                   steps は resources/js/warashibe/App.jsx と data.js
//                   （ゲンさんのカブ50 data.js 56行／見せる・交換 App.jsx 601-607・208-230行／
//                     合成 data.js SYNTHESIS 44-50行／エリア開放 App.jsx 115-121行／
//                     クリア 826行）
//     puzzle      … resources/js/components/BikePuzzle.jsx の「遊び方」708-711行
//     subaracity  … resources/js/components/SubaraCity.jsx の HowToModal 1271-1295行
//     riders-tower… resources/views/games/riders-tower.blade.php の og:description
//
// ★ 'card' は1行の説明（30字以内）。トップ「その他のコンテンツ」と /more の遊ぶカードに出る。
//   こちらもゲーム本体のコードから読み取れた内容だけで書いている
//   （puzzle=BikePuzzle.jsx 708-711・15行／subaracity=SubaraCity.jsx 1283-1294・97行／
//     riders-tower=games/riders-tower.blade.php の og:description と区間データ「佐多岬→鹿児島」）。
//   未設定にした場合はラベルだけを出す（読み取れていない説明を作らないため）。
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
        // カード1行の説明（トップ「その他のコンテンツ」と /more の遊ぶカード）
        'card' => '中古相場や売れ筋がテーマの4択クイズ。全10問',
        'steps' => [
            'ジャンルを選ぶ（中古価格・売れ筋・売却スピード・地域別人気）',
            '4択から正解を選ぶ。1プレイ10問',
            '正解で+10点。クリアタイムも記録',
            'お助けは2種類：2択に絞る／タイマーを止める',
        ],
        'screenshot' => 'images/quiz/main-normal.png',
        'og_image' => null,
    ],

    'warashibe' => [
        'label' => 'バイクわらしべ長者',
        'intro_route' => 'warashibe',
        'play_route' => 'warashibe.play',
        'icon' => 'gamepad-2',
        'lead' => '蕎麦屋のゲンさんからカブ50をもらい、21人のライダーとバイクを交換してハヤブサを目指す交換パズルゲームです。',
        'card' => 'カブ50から交換を重ねて、隼を目指す',
        'steps' => [
            '蕎麦屋のゲンさんからカブ50をもらってスタート',
            'ライダーに話しかけて、バイクを見せる',
            '相手が欲しい1台なら交換成立。パーツももらえる',
            'パーツで合成、新エリアも開放。目指すは隼',
        ],
        'screenshot' => 'images/warashibe/ogp.png',
        'og_image' => 'images/warashibe/ogp.png',
    ],

    'puzzle' => [
        'label' => 'バイク2048',
        'intro_route' => 'puzzle',
        'play_route' => 'puzzle.play',
        'icon' => 'puzzle',
        'lead' => 'カブ50からスタート。同じバイクを合わせてグレードアップし、ゴールドウイングを目指す2048パズルゲームです。',
        'card' => '同じバイクを合体、ゴールドウイングを目指す2048',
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
        'card' => '同じメーカー色を合体。目指せスバラシガレージ',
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
        'card' => 'タップでライダーを召喚し、佐多岬から日本縦断',
        'steps' => ['[TODO: 遊び方]'],
        'screenshot' => null,
        'og_image' => null,
    ],
];
