<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Request;

/**
 * 新UI（4本柱）のナビゲーションの現在地判定。
 *
 * ヘッダー（components/navigation.blade.php）とスマホ下部ナビ（components/bottom-nav.blade.php）
 * の2箇所で同じ判定が必要なため、ここに1本化している。定義元は config/nav.php。
 */
final class Nav
{
    /**
     * 今いる柱のキー（bikes / map / parts / store）。どの柱でもなければ null。
     * トップ（/）はどの柱にも属さないので null を返す。
     */
    public static function activePillarKey(): ?string
    {
        foreach (config('nav.pillars', []) as $pillar) {
            foreach ($pillar['active'] ?? [] as $pattern) {
                if (Request::is($pattern)) {
                    return $pillar['key'];
                }
            }
        }

        return null;
    }

    /**
     * 「その他」に収容しているページにいるか。
     *
     * config/nav.php の other 全件のパスと現在パスを前方一致で突き合わせる。
     * 柱に属している場合は false（柱のピルを優先して光らせる）。
     */
    public static function isOther(): bool
    {
        if (self::activePillarKey() !== null) {
            return false;
        }

        $current = '/'.ltrim(Request::path(), '/');
        if ($current === '/') {
            return false;
        }

        // /more そのものも「その他」扱い（スマホ下部ナビの5タブ目を光らせる）
        if (Request::is('more')) {
            return true;
        }

        foreach (config('nav.other', []) as $group) {
            foreach ($group['items'] as $item) {
                $path = parse_url(route($item['route'], $item['params'] ?? [], false), PHP_URL_PATH);
                if (! is_string($path) || $path === '/') {
                    continue;
                }

                if (str_starts_with($current, rtrim($path, '/'))) {
                    return true;
                }
            }
        }

        return false;
    }
}
