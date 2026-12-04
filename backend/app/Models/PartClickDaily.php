<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 90日より古いクリックを日次でまとめたもの（parts:rollup-clicks が作る）。 */
final class PartClickDaily extends Model
{
    protected $table = 'part_click_daily';

    protected $guarded = ['id'];

    protected $casts = [
        'date' => 'date',
        'clicks' => 'integer',
    ];

    public function bikeModel(): BelongsTo
    {
        return $this->belongsTo(BikeModel::class);
    }
}
