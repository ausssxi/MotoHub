<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * バイク買取の提携サービス（config/buyback.php）の取り出し口。
 *
 * ★ URLが入っているサービスだけを返す。未設定のサービスは画面に出さないため。
 * ★ /sell のまとめ枠と、車種ページの買取CTA（パッション）の両方がここを通る。
 *   URLの正を1か所（config/buyback.php ＝ .env の BUYBACK_*）に保つため。
 */
final class BuybackServices
{
    /**
     * 画面に出せるサービス（URLが入っているものだけ）。並び順は config のまま。
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function all(): Collection
    {
        return collect(config('buyback.services', []))
            ->filter(fn (array $service) => trim((string) ($service['url'] ?? '')) !== '')
            ->values();
    }

    /**
     * キーで1つ取り出す。URLが無ければ null（呼び出し側は枠ごと出さない）。
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $key): ?array
    {
        return self::all()->firstWhere('key', $key);
    }
}
