<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * ストア（/store）の商品。定義元は config/store.php だけで、DBも外部APIも使わない。
 *
 * 参照している場所：
 *   - 一覧・詳細   app/Http/Controllers/Store/StoreController.php
 *   - ナビの「準備中」バッジ  App\Support\Nav::pillars()
 *
 * ★ 価格・在庫をモールから取りに行かない。出すのは config に手で書いた文字列だけ。
 */
final class Store
{
    public const STATUS_ON_SALE = 'on_sale';

    public const STATUS_SOLD = 'sold';

    public const STATUS_ENDED = 'ended';

    /**
     * config の全商品。slug が無い行は壊れた定義なので落とす。
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function items(): Collection
    {
        return collect(config('store.items', []))
            ->filter(fn ($item) => is_array($item) && ! empty($item['slug']))
            ->map(fn (array $item) => self::normalize($item))
            ->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    public static function onSale(): Collection
    {
        return self::items()->where('status', self::STATUS_ON_SALE)->values();
    }

    /**
     * 販売が終わったもの（SOLD・終了）。実績として一覧の後ろに新しい順で並べる。
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function closed(): Collection
    {
        return self::items()
            ->whereIn('status', [self::STATUS_SOLD, self::STATUS_ENDED])
            ->sortByDesc(fn (array $i) => $i['sold_at'] ?? $i['listed_at'] ?? '')
            ->values();
    }

    /**
     * 一覧の並び：販売中（新しい順）→ 終わったもの（新しい順）。
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function forIndex(): Collection
    {
        $onSale = self::onSale()->sortByDesc(fn (array $i) => $i['listed_at'] ?? '')->values();

        return $onSale->concat(self::closed())->values();
    }

    /** @return array<string, mixed>|null */
    public static function find(string $slug): ?array
    {
        return self::items()->firstWhere('slug', $slug);
    }

    /**
     * 「準備中」か。販売中が1件も無ければ準備中のまま（ナビのバッジ判定）。
     */
    public static function isComingSoon(): bool
    {
        return self::onSale()->isEmpty();
    }

    /**
     * 1行を表示に使える形へ。存在しない画像は落とす（config に書いただけで未アップのものを出さない）。
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private static function normalize(array $item): array
    {
        // 画像は backend/public/ からの相対パス（例 images/store/gt750-carb-01/01.jpg）。
        // git管理＝deploy.sh の git pull でそのまま本番へ届く。
        // config に書いただけで実ファイルが無いものは落とす（存在しない画像を出さない）。
        $images = collect($item['images'] ?? [])
            ->filter(fn ($path) => is_string($path) && $path !== '')
            ->map(fn (string $path) => ltrim($path, '/'))
            ->filter(fn (string $path) => is_file(public_path($path)))
            ->map(fn (string $path) => asset($path))
            ->values()
            ->all();

        // malls に定義があり、URLが入っているモールだけボタンを出す
        $links = [];
        foreach (config('store.malls', []) as $key => $mall) {
            $url = $item['links'][$key] ?? null;
            if (is_string($url) && $url !== '') {
                $links[] = [
                    'key' => $key,
                    'label' => $mall['label'] ?? $key,
                    'icon' => $mall['icon'] ?? 'external-link',
                    'url' => $url,
                ];
            }
        }

        $status = in_array($item['status'] ?? '', [self::STATUS_ON_SALE, self::STATUS_SOLD, self::STATUS_ENDED], true)
            ? $item['status']
            : self::STATUS_ENDED;

        return [
            'slug' => (string) $item['slug'],
            'title' => (string) ($item['title'] ?? ''),
            'subtitle' => (string) ($item['subtitle'] ?? ''),
            'status' => $status,
            'status_label' => match ($status) {
                self::STATUS_ON_SALE => '販売中',
                self::STATUS_SOLD => 'SOLD',
                default => '終了',
            },
            'is_on_sale' => $status === self::STATUS_ON_SALE,
            'price_label' => (string) ($item['price_label'] ?? ''),
            'images' => $images,
            'summary' => (string) ($item['summary'] ?? ''),
            'work_done' => array_values(array_filter((array) ($item['work_done'] ?? []))),
            'notes' => array_values(array_filter((array) ($item['notes'] ?? []))),
            'bike_model_slug' => $item['bike_model_slug'] ?? null,
            'blog_slugs' => array_values(array_filter((array) ($item['blog_slugs'] ?? []))),
            'links' => $links,
            'listed_at' => $item['listed_at'] ?? null,
            'sold_at' => $item['sold_at'] ?? null,
        ];
    }
}
