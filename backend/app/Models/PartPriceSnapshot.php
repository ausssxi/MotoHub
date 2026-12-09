<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * 品番（またはJAN）ごと・1日1行の価格取得結果。
 *
 * 同じ品番のページを何度開いてもモールAPIを叩かないための保存場所。
 * 当日の行があればそれを返し、無いときだけ取得して書く（PartPriceCompareService）。
 *
 * ★ 保存するのは「公式APIが返した商品の正規化結果」だけ。HTMLは取りに行かない。
 * ★ version はキャッシュ／取得条件の世代。条件を変えたら config/part_price_compare.php の
 *   version を上げる＝新しい行として取り直す（cache:clear は打てないため）。
 */
final class PartPriceSnapshot extends Model
{
    protected $fillable = [
        'code',
        'version',
        'snapshot_date',
        'payload',
        'rakuten_count',
        'yahoo_count',
        'cheapest_price',
        'fetched_at',
    ];

    protected $casts = [
        'snapshot_date' => 'date',
        'payload' => 'array',
        'rakuten_count' => 'integer',
        'yahoo_count' => 'integer',
        'cheapest_price' => 'integer',
        'fetched_at' => 'datetime',
    ];
}
