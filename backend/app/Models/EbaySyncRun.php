<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** collect / refresh の実行結果（管理画面に出す）。 */
final class EbaySyncRun extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'dry_run' => 'boolean',
        'models' => 'integer',
        'new_parts' => 'integer',
        'removed_parts' => 'integer',
        'ended_sources' => 'integer',
        'api_calls' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
