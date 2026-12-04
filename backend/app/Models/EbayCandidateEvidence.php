<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 「どの出品で見たか」を数えるためだけの行。持つのは item_id と見た日時だけ。
 * 既定24時間（config/ebay.php の evidence_ttl_hours）で消す。
 */
final class EbayCandidateEvidence extends Model
{
    protected $table = 'ebay_candidate_evidence';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'seen_at' => 'datetime',
    ];

    public function candidate(): BelongsTo
    {
        return $this->belongsTo(EbayPartCandidate::class, 'ebay_part_candidate_id');
    }
}
