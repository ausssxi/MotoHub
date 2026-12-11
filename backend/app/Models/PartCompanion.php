<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\PartNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * 「一緒に交換することが多い部品」の組（手入力だけ）。
 *
 * ★ 1組につき1行で、**双方向**に使う。正規化キーの小さい側を code_normalized に
 *   そろえて持ち、読むときは「どちらかが自分」で引く（forCode）。
 * ★ 自動推定はしない。人が管理画面で紐付けたものだけが入る。
 */
final class PartCompanion extends Model
{
    protected $guarded = ['id'];

    /** その品番が入っている組（どちら側でも引く）。 */
    public function scopeForCode(Builder $query, string $normalizedCode): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('code_normalized', $normalizedCode)
            ->orWhere('companion_code_normalized', $normalizedCode));
    }

    /**
     * 組のもう片方（表示用の形）。
     */
    public function otherCode(string $normalizedCode): string
    {
        return (string) ($this->code_normalized === $normalizedCode ? $this->companion_code : $this->code);
    }

    /**
     * 組を作る（正規化キーの小さい側を code に置く）。同じ組が既にあればそれを返す。
     *
     * @return array{0: self|null, 1: ?string} 作った（または既にあった）組と、作れない理由
     */
    public static function pair(string $rawA, string $rawB, ?string $note = null): array
    {
        $codeA = PartNumber::sanitize($rawA);
        $codeB = PartNumber::sanitize($rawB);

        $keyA = ModelPart::normalizePartNumber($codeA);
        $keyB = ModelPart::normalizePartNumber($codeB);

        if ($keyA === '' || $keyB === '') {
            return [null, '品番として読めません'];
        }

        if ($keyA === $keyB) {
            return [null, '同じ品番どうしは紐付けられません'];
        }

        // 正規化キーの小さい側を code に置く（組を1行で持つため）
        if (strcmp($keyA, $keyB) > 0) {
            [$codeA, $codeB] = [$codeB, $codeA];
            [$keyA, $keyB] = [$keyB, $keyA];
        }

        $pair = self::query()
            ->where('code_normalized', $keyA)
            ->where('companion_code_normalized', $keyB)
            ->first();

        $note = trim((string) $note);

        if ($pair !== null) {
            // メモだけ入れ直す（空なら消す）
            $pair->update(['note' => $note !== '' ? mb_substr($note, 0, 255) : null]);

            return [$pair, null];
        }

        return [self::create([
            'code_normalized' => $keyA,
            'code' => $codeA,
            'companion_code_normalized' => $keyB,
            'companion_code' => $codeB,
            'note' => $note !== '' ? mb_substr($note, 0, 255) : null,
        ]), null];
    }
}
