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
     * @param  string|null  $filter  Browse API の filter をそのまま渡す（例 'conditions:{NEW},itemLocationCountry:JP'）。
     *                               null なら付けない＝既存の呼び出しの挙動は変わらない。
     * @return array{
     *     items: array<int, array<string, mixed>>,
     *     total: ?int,
     *     warnings: array<int, array<string, mixed>>,
     *     params: array<string, mixed>,
     *     ok: bool,
     *     error: array{status: int, errors: array<int, string>, ids: array<int, int>}|null
     * }
     */
    public function search(string $query, ?string $categoryId = null, array $compatibility = [], int $limit = 20, int $offset = 0, ?string $filter = null): array;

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

    /**
     * 出品1件を取りに行き、結果の種類まで返す。
     *
     * ★ gone=true は「eBayに無い（終了・削除）」＝表示をやめる合図。
     *   こちらの都合（429・通信エラー）で取れなかっただけのときは gone=false にして、
     *   出品を消さずに次回に回す。
     *
     * @return array{ok: bool, status: ?int, gone: bool, item: array<string, mixed>|null}
     */
    public function fetchItem(string $itemId): array;

    /**
     * 出品を最大20件まとめて取りに行く（Browse API の getItems）。
     *
     * ★ 見直し（refresh）はこれを使う。1件ずつ取るより呼び出し数が1/20で済むので、
     *   同じ枠でより多くの出品を「6時間以内に確認した」状態に保てる。
     *
     * 返り値:
     *   ok      … 呼び出し自体が成功したか（false なら何も判断しない＝消さない）
     *   items   … item_id => 出品の明細
     *   gone    … eBayが「無い」と言った item_id（終了・削除）
     *   unknown … items にも gone にも入らなかった item_id（1件ずつ確かめ直す）
     *   denied  … このキーセットではまとめ取りが使えない（403）。1件ずつに切り替える合図
     *
     * @param  array<int, string>  $itemIds
     * @return array{ok: bool, items: array<string, array<string, mixed>>, gone: array<int, string>, unknown: array<int, string>, denied: bool, status: ?int}
     */
    public function fetchItems(array $itemIds): array;

    /** 今日叩いたAPIの回数（日次枠の目安）。 */
    public function callsToday(): int;

    /** 画面・ログに出す取得元の名前（「eBay Browse API（production）」「モック」）。 */
    public function label(): string;

    /** 本物のAPIを叩くか（モックなら false）。 */
    public function isLive(): bool;
}
