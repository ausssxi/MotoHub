<?php

declare(strict_types=1);

namespace App\Support;

/**
 * 特P（運営: 株式会社アース・カー）アフィリCTAのリンク解決（純関数）。
 *
 * ・判定は「notes（無ければ description）から特Pの個別URLが抽出できるか」の一本。
 *   ★ akippa は management_company の完全一致を条件にしているが、特Pは会社名が揺れる
 *     （実データ: 10,408件が '株式会社アース・カー'、1件は '株式会社KAKKA' 管理だが特Pで予約可）。
 *     「予約ページのURLが書いてある＝特Pで予約できる」が唯一の確かな事実なので、これだけを見る。
 *     会社名で絞ると取りこぼし、name の「特P」で絞るとURLの無い物件に偽ボタンが出る。
 * ・飛び先は config/affiliate.php の設定で決まる：
 *     deep_url 設定あり … {url} にその駐車場の個別URLを入れて飛ばす（着地が個別ページ）
 *     url 設定のみ      … 特Pのトップへ（レントラックスのディープリンク可否が未確認のため既定）
 *     どちらも未設定    … null（CTAを出さない。素の特P URLへの送客もしない）
 * ・notes 内の生URLは表示側で取り除く（akippa と同じ作法。DBは書き換えない）。
 */
final class TokuPLink
{
    /**
     * notes/description 内の特P予約URL抽出パターン。
     * 実データの形: https://toku-p.earth-car.com/parking-detail/310026318
     * 末尾の空白・全角空白・日本語括弧は含めない（「」等を巻き込まない）。
     */
    private const TOKUP_URL_PATTERN = '#https://toku-p\.earth-car\.com/[^\s　「」『』【】（）]+#u';

    /**
     * CTA用のリンク解決。出せない場合は null。
     *
     * @return array{url:string, deeplink:bool, imp_url:string|null}|null
     */
    public static function ctaFor(?string $notes, ?string $description = null): ?array
    {
        // 個別の予約ページURLが無ければ、その駐車場は特Pで予約できない（＝CTAを出さない）。
        $parkingUrl = self::extractTokuPUrl($notes, $description);
        if ($parkingUrl === null) {
            return null;
        }

        $deepUrl = trim((string) config('affiliate.tokup.deep_url', ''));
        $topUrl = trim((string) config('affiliate.tokup.url', ''));
        $impUrl = trim((string) config('affiliate.tokup.imp_url', ''));

        // ディープリンクが使えるなら、その駐車場のページへ着地させる。
        if ($deepUrl !== '') {
            return [
                'url' => str_contains($deepUrl, '{url}')
                    ? str_replace('{url}', rawurlencode($parkingUrl), $deepUrl)
                    : $deepUrl,
                'deeplink' => str_contains($deepUrl, '{url}'),
                'imp_url' => $impUrl !== '' ? $impUrl : null,
            ];
        }

        // ディープリンク未設定なら特Pのトップへ（ASP側の可否が未確認のあいだの既定）。
        if ($topUrl !== '') {
            return [
                'url' => $topUrl,
                'deeplink' => false,
                'imp_url' => $impUrl !== '' ? $impUrl : null,
            ];
        }

        // URLが1つも設定されていなければ、偽ボタンも素のURLへの送客も置かない。
        return null;
    }

    /** notes（無ければ description）から特PのURLを1つ抽出。無ければ null。 */
    public static function extractTokuPUrl(?string $notes, ?string $description = null): ?string
    {
        foreach ([$notes, $description] as $text) {
            if (is_string($text) && preg_match(self::TOKUP_URL_PATTERN, $text, $m)) {
                return $m[0];
            }
        }

        return null;
    }

    /**
     * 特Pで予約できる駐車場か（URLが抽出できるか）。
     * ★ CTAを出せるかどうか（＝env設定の有無）とは別。表示テキストの整形はこちらで判定する。
     */
    public static function isTokuPParking(?string $notes, ?string $description = null): bool
    {
        return self::extractTokuPUrl($notes, $description) !== null;
    }

    /**
     * テキスト中の特P URL を除去して表示用に整える（akippa と同じ作法。DBは不変）。
     * URL除去後、連続空白（全半角）を1つに圧縮し前後をtrim（過剰整形はしない）。
     */
    public static function stripTokuPUrl(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $stripped = preg_replace(self::TOKUP_URL_PATTERN, '', $text) ?? $text;
        $stripped = preg_replace('/[ \t　]{2,}/u', ' ', $stripped) ?? $stripped;

        return trim($stripped);
    }
}
