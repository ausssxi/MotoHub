<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 確認待ちリストの車種ごとの状態（「あとで」「対象外」）。 */
final class VerifyQueueState extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'snoozed_until' => 'date',
        'excluded_at' => 'datetime',
    ];

    public function bikeModel(): BelongsTo
    {
        return $this->belongsTo(BikeModel::class);
    }
}
