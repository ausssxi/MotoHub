<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 社外品の適合を、車種ごとに「最後にいつ見たか」（毎晩N車種ずつ回すため）。
 */
final class MallFitmentState extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'last_collected_at' => 'datetime',
        'last_found_rows' => 'integer',
    ];

    public function bikeModel(): BelongsTo
    {
        return $this->belongsTo(BikeModel::class);
    }
}
