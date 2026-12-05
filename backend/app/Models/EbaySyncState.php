<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 車種ごとの収集状況。毎晩N車種ずつ、順に回すために持つ。 */
final class EbaySyncState extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'last_collected_at' => 'datetime',
        'last_found_parts' => 'integer',
    ];

    public function bikeModel(): BelongsTo
    {
        return $this->belongsTo(BikeModel::class);
    }
}
