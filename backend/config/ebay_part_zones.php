<?php

declare(strict_types=1);

// eBayの出品カテゴリ（末端）→ パーツマップの部品（config/part_zones.php の key）の対応表。
//
// ■ 何に使うか
//   パーツマップの部品の行を開いたときに、その部品の「純正品番（eBay出品）」を出す。
//   ここに対応が無いカテゴリの品番は、今までどおりページ下の
//   「eBayで出品中の品番」にまとめて出す（どこにも出なくなることはない）。
//
// ■ キーは eBay の末端カテゴリID（文字列）
//   出品のカテゴリは ebay_part_sources.category_id に入っている。
//   IDだけでは何のカテゴリか分からないので、カテゴリ名をコメントで併記すること。
//   いま本番にどのカテゴリが何件あるかは、これで分かる：
//
//       php artisan parts:ebay-zone-coverage
//
//   「対応表にない」と出たカテゴリを、名前を見てここに足していく。
//
// ■ 値は part_zones の key の配列（複数の部品に出してよい）
//   eBayのカテゴリは前後を分けていない（Brake Pads は前後どちらも入る）。
//   前後それぞれの行に出し、どちら用かは出品ページで確かめてもらう
//   （「MotoHubは確認していません」の注意書きは出したまま）。
//   空配列 [] を書くと「対応する部品が無い」＝下のまとめ枠に残す、という意思表示になる。
//
// ■ 出すのは純正品番だけ
//   行に出るのは分類が genuine / genuine_format（純正品番の形）の品番だけ。
//   社外パーツの品番は、今までどおり下のまとめ枠に出る（枠のラベルと中身を合わせるため）。

return [

    // eBay Motors|Parts & Accessories|Motorcycle & Scooter Parts|Brakes & Brake Parts|Brake Pads
    //   ★ eBay側は前後を分けていないので、前後どちらの行にも出す
    '177925' => ['brake_pad_front', 'brake_pad_rear'],

    // 以下は 2026-12-06 の調査で存在を確認したカテゴリ（docs/ebay-check-compatibility-survey.md）。
    // part_zones に対応する部品が無いので、下のまとめ枠に残す。
    //   177926 … Brakes & Brake Parts|Brake Shoes（ドラムブレーキの靴。パッドとは別の部品）
    //   177927 … Brakes & Brake Parts|Brake Calipers & Brackets
    '177926' => [],
    '177927' => [],

];
