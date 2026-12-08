<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * レンタルスペース（レンタルボックス・トランクルーム）の提携サービス
 * （config/rental_space.php）の取り出し口。
 *
 * ★ URLが入っているサービスだけを返す。未設定のサービスは画面に出さないため。
 * ★ ライダーズマップと、レンタルガレージのエリア別一覧の両方がここを通る。
 *   URLの正を1か所（config/rental_space.php ＝ .env の RENTAL_*）に保つため。
 * ★ BuybackServices と同じ作法。流儀を揃える。
 */
final class RentalSpaceServices
{
    /**
     * 画面に出せるサービス（URLが入っているものだけ）。並び順は config のまま。
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function all(): Collection
    {
        return collect(config('rental_space.services', []))
            ->filter(fn (array $service) => trim((string) ($service['url'] ?? '')) !== '')
            ->values();
    }
}
