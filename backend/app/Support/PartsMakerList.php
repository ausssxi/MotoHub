<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Manufacturer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * /parts の「車種から探す」に出すメーカー一覧。
 *
 * 並び：国産4メーカー → 人気の輸入車 → その他（車種数の多い順）。
 * 車種が少ない（しきい値以下）メーカーは「その他のメーカー」へまとめて折りたたむ。
 *
 * ★ manufacturers.name は 'bmw' のように小文字で入っているものがあるので、
 *   表示名だけ DISPLAY_NAMES で上書きする（DBは変更しない）。
 * ★ slug が無いメーカーはURLを作れないので出さない。
 */
final class PartsMakerList
{
    /** 先頭に出す国産4メーカー（この順） */
    private const DOMESTIC = ['honda', 'yamaha', 'suzuki', 'kawasaki'];

    /** 次に出す輸入車（この順） */
    private const POPULAR_IMPORTS = ['bmw', 'harley-davidson', 'ducati', 'ktm', 'triumph'];

    /** この台数以下は「その他のメーカー」へ畳む */
    private const MINOR_THRESHOLD = 2;

    /**
     * 表示名の上書き（DBの name が小文字・表記ゆれのもの）。DBは変更しない。
     * 日本語表記が一般的なメーカーはカタカナにし、ロゴが英字のものは大文字で揃える。
     */
    private const DISPLAY_NAMES = [
        'bmw' => 'BMW',
        'ktm' => 'KTM',
        'sym' => 'SYM',
        'kymco' => 'KYMCO',
        'mv-agusta' => 'MVアグスタ',
        'gasgas' => 'GASGAS',
        'cfmoto' => 'CFMOTO',
        'can-am' => 'Can-Am',
        'ssr' => 'SSR',
        'ur' => 'UR',
        'brp' => 'BRP',
        'gpx' => 'GPX',
        'pgo' => 'PGO',
        'ajs' => 'AJS',
        'swm' => 'SWM',
        'trrs' => 'TRRS',
        'tm-racing' => 'TMレーシング',
        'rich-bit' => 'RICHBIT',
        'glafit' => 'glafit',
        'coswheel' => 'COSWHEEL',
        'yadea' => 'YADEA',
        'daelim' => 'デーリム',
        'hyosung' => 'ヒョースン',
        'hyosung-2' => 'ヒョースン（別登録）',
    ];

    private const CACHE_KEY = 'parts:maker_list:v1';

    private const CACHE_TTL = 3600;

    /**
     * @return array{main: Collection<int, array{name: string, slug: string, models: int}>, minor: Collection<int, array{name: string, slug: string, models: int}>}
     */
    public static function grouped(): array
    {
        $makers = Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn () => Manufacturer::query()
            ->whereNotNull('slug')->where('slug', '<>', '')
            ->withCount('bikeModels')
            ->get()
            ->filter(fn (Manufacturer $m) => $m->bike_models_count > 0)
            ->map(fn (Manufacturer $m) => [
                'name' => self::displayName($m),
                'slug' => (string) $m->slug,
                'models' => (int) $m->bike_models_count,
            ])
            ->values()
            ->all()
        );

        $makers = collect($makers);

        $pick = function (array $slugs) use (&$makers): Collection {
            $picked = collect($slugs)
                ->map(fn (string $slug) => $makers->firstWhere('slug', $slug))
                ->filter()
                ->values();

            $makers = $makers->reject(fn (array $m) => in_array($m['slug'], $slugs, true))->values();

            return $picked;
        };

        $domestic = $pick(self::DOMESTIC);
        $imports = $pick(self::POPULAR_IMPORTS);

        $rest = $makers->sortByDesc('models')->values();
        $main = $rest->filter(fn (array $m) => $m['models'] > self::MINOR_THRESHOLD)->values();
        $minor = $rest->filter(fn (array $m) => $m['models'] <= self::MINOR_THRESHOLD)->values();

        return [
            'main' => $domestic->concat($imports)->concat($main)->values(),
            'minor' => $minor,
        ];
    }

    /** 表示名。上書きが無ければDBの name をそのまま使う。 */
    private static function displayName(Manufacturer $manufacturer): string
    {
        $slug = (string) $manufacturer->slug;
        if (isset(self::DISPLAY_NAMES[$slug])) {
            return self::DISPLAY_NAMES[$slug];
        }

        $name = trim((string) $manufacturer->name);

        // 'bmw' のような全部ASCIIの小文字名は見栄えが悪いので大文字始まりにする
        if ($name !== '' && preg_match('/^[a-z0-9 .\-]+$/', $name)) {
            return ucwords($name);
        }

        return $name;
    }
}
