<?php

declare(strict_types=1);

namespace App\Services\Parts\Ebay;

/**
 * キーが無いとき・テストで使うモック。本物と同じ形の応答を返す。
 *
 * 入っているのは、抽出の分かれ道を全部通すための4パターン：
 *   1. mpn がある（いちばん強い）
 *   2. mpn が無く、localizedAspects に Manufacturer Part Number がある
 *   3. どちらも無く、タイトルから正規表現で拾うしかない
 *   4. どこにも品番が無い（＝候補にしない）
 *
 * ★ 価格・出品者・画像の項目も「本物の応答にはある」ことを示すために入れてある。
 *   コレクターがそれらを保存しないことをテストで確かめるため。
 */
final class EbayMockSource implements BrowseSource
{
    /** @var array<int, array<string, mixed>> */
    private array $items;

    /** 叩いた回数（上限のテスト用） */
    private int $calls = 0;

    /** @param array<int, array<string, mixed>>|null $items 差し替え用（テスト） */
    public function __construct(?array $items = null)
    {
        $this->items = $items ?? self::defaultItems();
    }

    public function label(): string
    {
        return 'モック（キー未設定）';
    }

    public function isLive(): bool
    {
        return false;
    }

    public function search(string $query, ?string $categoryId = null, array $compatibility = [], int $limit = 20, int $offset = 0, ?string $filter = null): array
    {
        $this->calls++;

        $summaries = array_map(fn (array $item) => [
            'itemId' => $item['itemId'],
            'title' => $item['title'],
            'price' => $item['price'] ?? null,
            'itemWebUrl' => $item['itemWebUrl'] ?? null,
        ], $this->items);

        $items = array_slice($summaries, $offset, $limit);

        return [
            'items' => $items,
            'total' => count($summaries),
            'warnings' => [],
            'params' => array_filter([
                'q' => $query,
                'category_ids' => $categoryId,
                'limit' => $limit,
                'offset' => $offset,
            ], fn ($v) => $v !== null && $v !== ''),
            'ok' => true,
            'error' => null,
            'compatibility_skipped' => false,
        ];
    }

    public function checkConnection(): array
    {
        return ['ok' => true, 'status' => null, 'message' => 'モックなので確認は不要です。'];
    }

    public function getItem(string $itemId): ?array
    {
        return $this->fetchItem($itemId)['item'];
    }

    public function fetchItem(string $itemId): array
    {
        $this->calls++;

        foreach ($this->items as $item) {
            if ((string) $item['itemId'] === $itemId) {
                return ['ok' => true, 'status' => 200, 'gone' => false, 'item' => $item];
            }
        }

        // モックに無い＝終了した出品の扱い（テストで消える流れを再現できる）
        return ['ok' => false, 'status' => 404, 'gone' => true, 'item' => null];
    }

    /** まとめ取り（本物と同じく1回の呼び出しとして数える）。 */
    public function fetchItems(array $itemIds): array
    {
        $this->calls++;

        $items = [];
        $gone = [];

        foreach (array_slice($itemIds, 0, 20) as $itemId) {
            $found = null;
            foreach ($this->items as $item) {
                if ((string) $item['itemId'] === $itemId) {
                    $found = $item;
                    break;
                }
            }

            if ($found !== null) {
                $items[$itemId] = $found;
            } else {
                $gone[] = $itemId;
            }
        }

        return ['ok' => true, 'items' => $items, 'gone' => $gone, 'unknown' => [], 'denied' => false, 'status' => 200];
    }

    public function callsToday(): int
    {
        return $this->calls;
    }

    /** @return array<int, array<string, mixed>> */
    public static function defaultItems(): array
    {
        return [
            // 1) mpn がある。同じ品番が別の出品3件で出る → multi になる組み合わせ
            [
                'itemId' => 'v1|1001|0',
                'title' => 'Suzuki GT750 Carburetor Float Valve Needle NOS',
                'brand' => 'Suzuki',
                'mpn' => '13370-31010',
                'price' => ['value' => '48.00', 'currency' => 'USD'],
                'itemWebUrl' => 'https://www.ebay.com/itm/1001',
                'seller' => ['username' => 'mock_seller_a'],
                'image' => ['imageUrl' => 'https://example.com/1001.jpg'],
                'shortDescription' => 'NOS part, fits GT750 1972-1977.',
            ],
            [
                'itemId' => 'v1|1002|0',
                'title' => 'GT750 float valve 13370-31010 genuine',
                'brand' => 'Suzuki',
                'mpn' => '13370-31010',
                'price' => ['value' => '52.00', 'currency' => 'USD'],
                'itemWebUrl' => 'https://www.ebay.com/itm/1002',
                'seller' => ['username' => 'mock_seller_b'],
            ],
            // 2) mpn が無く、localizedAspects に入っている（同じ品番の3件目）
            [
                'itemId' => 'v1|1003|0',
                'title' => 'Float valve for Suzuki GT750 two stroke triple',
                'brand' => 'Suzuki',
                'itemWebUrl' => 'https://www.ebay.com/itm/1003',
                'localizedAspects' => [
                    ['type' => 'STRING', 'name' => 'Brand', 'value' => 'Suzuki'],
                    ['type' => 'STRING', 'name' => 'Manufacturer Part Number', 'value' => '13370-31010'],
                ],
                'price' => ['value' => '45.00', 'currency' => 'USD'],
                'seller' => ['username' => 'mock_seller_c'],
            ],
            // 2') aspects だけ・別の品番（1件しか出ない → single）
            [
                'itemId' => 'v1|1004|0',
                'title' => 'Suzuki GT750 points plate assembly',
                'localizedAspects' => [
                    ['type' => 'STRING', 'name' => 'Brand', 'value' => 'Suzuki'],
                    ['type' => 'STRING', 'name' => 'MPN', 'value' => '32110-31000'],
                ],
                'price' => ['value' => '120.00', 'currency' => 'USD'],
                'itemWebUrl' => 'https://www.ebay.com/itm/1004',
            ],
            // 3) タイトルからしか拾えない（社外ブランド → oem 候補にしない）
            [
                'itemId' => 'v1|1005|0',
                'title' => 'NTB brake shoe set 54401-31000 for Suzuki GT750',
                'brand' => 'NTB',
                'price' => ['value' => '29.00', 'currency' => 'USD'],
                'itemWebUrl' => 'https://www.ebay.com/itm/1005',
            ],
            // 4) 品番がどこにも無い（候補にしない）
            [
                'itemId' => 'v1|1006|0',
                'title' => 'Vintage motorcycle manual for classic bikes',
                'brand' => 'Unbranded',
                'price' => ['value' => '15.00', 'currency' => 'USD'],
            ],
        ];
    }
}
