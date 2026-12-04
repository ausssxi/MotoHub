<?php

declare(strict_types=1);

namespace App\Services\Parts\Ebay;

/**
 * eBay Browse API の取得口。
 *
 * 本物（EbayBrowseClient）と、キーが無いとき・テストで使うモック（EbayMockSource）が
 * これを実装する。コレクター側はどちらが来ても同じ扱いにする。
 *
 * ★ 取得は Browse API だけ。HTMLのスクレイピングはしない。
 */
interface BrowseSource
{
    /**
     * キーワード＋カテゴリ＋適合（Year/Make/Model）で検索し、出品の要約を返す。
     *
     * @param  array{year?: string, make?: string, model?: string}  $compatibility  空なら適合で絞らない
     * @return array<int, array<string, mixed>> itemSummaries（取れなければ空）
     */
    public function search(string $query, ?string $categoryId = null, array $compatibility = [], int $limit = 20, int $offset = 0): array;

    /**
     * 出品1件の明細（mpn / brand / localizedAspects）。取れなければ null。
     *
     * @return array<string, mixed>|null
     */
    public function getItem(string $itemId): ?array;

    /** 画面・ログに出す取得元の名前（「eBay Browse API（production）」「モック」）。 */
    public function label(): string;

    /** 本物のAPIを叩くか（モックなら false）。 */
    public function isLive(): bool;
}
