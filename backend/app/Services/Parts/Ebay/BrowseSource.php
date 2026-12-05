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
     * キーワード＋カテゴリ＋適合（Year/Make/Model）で検索する。
     *
     * ★ 0件のとき「APIに届いていない」のか「本当に0件」なのかを切り分けられるよう、
     *   送ったパラメータと eBay が返した total / warnings も一緒に返す。
     *
     * @param  array{year?: string, make?: string, model?: string}  $compatibility  空なら適合で絞らない
     * @return array{
     *     items: array<int, array<string, mixed>>,
     *     total: ?int,
     *     warnings: array<int, array<string, mixed>>,
     *     params: array<string, mixed>,
     *     ok: bool,
     *     error: array{status: int, errors: array<int, string>, ids: array<int, int>}|null
     * }
     */
    public function search(string $query, ?string $categoryId = null, array $compatibility = [], int $limit = 20, int $offset = 0): array;

    /**
     * 認証と疎通が取れるか。取れなければ理由を返す（モックは常に ok）。
     *
     * @return array{ok: bool, status: ?int, message: string}
     */
    public function checkConnection(): array;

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
