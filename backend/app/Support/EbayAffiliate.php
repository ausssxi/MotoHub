<?php

declare(strict_types=1);

namespace App\Support;

/**
 * eBay Partner Network（EPN）のリンクの扱いを1か所で決める。
 *
 * ・キャンペーンID（.env の EBAY_CAMPAIGN_ID）が入っているあいだは、
 *   Browse API の呼び出しに X-EBAY-C-ENDUSERCTX が付き（EbayBrowseClient）、
 *   応答の itemAffiliateWebUrl を保存して表示に使う（EbayPartSource::url）。
 * ・空のあいだは普通の商品リンク（itemWebUrl）のまま。成果は発生しないので PR表記も出さない。
 *
 * ★ キャンペーンIDそのものは画面にもログにも出さない（ここでも返さない）。
 */
final class EbayAffiliate
{
    /**
     * eBayへの外部リンクに付ける rel。
     *
     * ・sponsored / nofollow … 広告リンクであることを示す（検索エンジン向け）
     * ・noopener             … target="_blank" の安全策。外してはいけない
     */
    public const REL = 'noopener nofollow sponsored';

    /** キャンペーンIDが入っているか（＝リンクがアフィリエイトになるか）。 */
    public static function enabled(): bool
    {
        return trim((string) config('services.ebay.epn_campaign_id')) !== '';
    }
}
