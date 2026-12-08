<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\RentalGarage;

/**
 * レンタルガレージの送客先の差し替え（config/rental_garage_affiliate.php）。
 *
 * DBの website_url は素の拠点ページURLのまま保つ。差し替えるのは
 * 送客ルート（/go/rental-garage/{id}）の302先と、画面のPR表記だけ。
 *
 * ★ 設定が無い事業者は素の website_url のまま（加瀬倉庫・イナバボックス・ストレージ王）。
 * ★ bot には差し替えを適用しない（成果にならないクリックをASPへ送らない）。
 */
final class RentalGarageAffiliate
{
    /**
     * operator の送客設定。URL（deep_link / url のどちらか）が入っていなければ null。
     *
     * @return array<string, mixed>|null
     */
    public static function forOperator(?string $operator): ?array
    {
        if ($operator === null || $operator === '') {
            return null;
        }

        $config = config('rental_garage_affiliate.operators.'.$operator);
        if (! is_array($config)) {
            return null;
        }

        $hasUrl = trim((string) ($config['deep_link'] ?? '')) !== ''
            || trim((string) ($config['url'] ?? '')) !== '';

        return $hasUrl ? $config : null;
    }

    /**
     * この施設の送客がアフィリエイトに差し替わるか（PR表記・rel の出し分けに使う）。
     * ★ 画面はこれで判定する。bot 判定はリダイレクト時のみの話なので、ここでは見ない。
     */
    public static function isAffiliate(RentalGarage $garage): bool
    {
        return self::forOperator($garage->operator) !== null;
    }

    /**
     * 送客先URL。差し替えが無い場合・bot の場合は素の website_url を返す。
     *
     * @param  bool  $isBot  bot からのクリック（記録と同じ BotDetector の判定結果を渡す）
     */
    public static function redirectUrl(RentalGarage $garage, bool $isBot = false): string
    {
        $raw = (string) $garage->website_url;

        if ($isBot) {
            return $raw;
        }

        $config = self::forOperator($garage->operator);
        if ($config === null) {
            return $raw;
        }

        $deepLink = trim((string) ($config['deep_link'] ?? ''));
        if ($deepLink !== '') {
            // {url} があれば拠点ページURLを入れて着地させる。無ければテンプレートをそのまま使う
            // （ASPによってディープリンクのクエリ形式が違うため、置換なしでも動くようにしておく）。
            return str_contains($deepLink, '{url}')
                ? str_replace('{url}', rawurlencode($raw), $deepLink)
                : $deepLink;
        }

        $url = trim((string) ($config['url'] ?? ''));

        return $url !== '' ? $url : $raw;
    }

    /**
     * 表示計測用の1×1画像URL（詳細ページのみで使う）。未設定なら null。
     */
    public static function impUrl(RentalGarage $garage): ?string
    {
        $config = self::forOperator($garage->operator);
        if ($config === null) {
            return null;
        }

        $imp = trim((string) ($config['imp_url'] ?? ''));

        return $imp !== '' ? $imp : null;
    }
}
