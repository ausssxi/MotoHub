<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 車種ページの旧URL（旧slug）→ 今の車種。
 *
 * slug を直したときに1行足し、/bikes/{メーカーslug}/{旧slug} を 301 で今のURLへ転送する
 * （BikeController::modelDetailBySlug が引く）。
 */
final class BikeModelSlugRedirect extends Model
{
    protected $table = 'bike_model_slug_redirects';

    protected $fillable = [
        'manufacturer_id',
        'old_slug',
        'bike_model_id',
        'source',
    ];

    public function bikeModel(): BelongsTo
    {
        return $this->belongsTo(BikeModel::class);
    }

    public function manufacturer(): BelongsTo
    {
        return $this->belongsTo(Manufacturer::class);
    }
}
