<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Parts\Ebay\BrowseSource;
use App\Services\Parts\Ebay\EbayBrowseClient;
use App\Services\Parts\Ebay\EbayMockSource;
use App\Services\Parts\EbayPartExtractor;
use Illuminate\Console\Command;

/**
 * eBay で「日本の出品者が、日本専用車種の新品純正部品を高値で出している品番」を洗い出す（調査専用）。
 *
 *   php artisan parts:ebay-jdm-research
 *   php artisan parts:ebay-jdm-research --models="CB400SF,XJR400" --limit=50
 *   php artisan parts:ebay-jdm-research --mock            # 通信せず動きだけ見る
 *
 * ★ DBには1行も書かない。読み取りと集計、TSVの書き出しだけ。
 * ★ 検索条件は config/ebay_jdm_research.php（カテゴリ10063・新品・出品場所JP・車種リスト）。
 * ★ APIの呼び出しは --max-calls（既定300）で打ち止め。超えそうなら止めて、
 *   そこまでの集計を書き出してから報告する（途中で落として何も残さないことはしない）。
 * ★ 売れた実績はBrowse APIでは取れない（Terapeakで人が確認する）。ここで出すのは
 *   「出ている値段」と「ライバルの数」だけ。
 */
final class EbayJdmResearch extends Command
{
    /**
     * 品番の形からメーカーが一意に決まるもの。
     *
     * ★ 形で判るものは形を優先する。検索語の出どころ（どの車種で引っかかったか）だけで
     *   メーカーを決めると、他メーカーの部品が混ざったときに間違える
     *   （実例: Zephyr 400 の検索に「Genuine HONDA CB400F ... 17230-377-000」が引っかかり
     *    カワサキ扱いになっていた。武井への見積もりからも落ちていた）。
     * ★ 5桁-数字（13370-31010 / 11060-1234 / 93399-99932）は
     *   スズキ・カワサキ・ヤマハで形が同じなので判別できない。そこだけ検索語のメーカーを使う。
     */
    private const SHAPE_MAKERS = [
        // ホンダ 45107-MA3-006 / 77300-GT0-M00（5桁 + 英数3 + 英数3〜4）
        'ホンダ' => '/^\d{5}-[A-Z0-9]{3}-[A-Z0-9]{3,4}$/i',
        // ヤマハ 5YR-H5540-00 / 2RD-83540-20-00（英数3 始まり）
        'ヤマハ' => '/^[0-9A-Z]{3}-[0-9A-Z]{4,5}(-[0-9A-Z]{2}){1,2}$/i',
    ];

    /** 形から判別できない品番の形（TSVの「品番の形」列に出す） */
    private const SHAPE_AMBIGUOUS = '5桁-数字（スズキ/カワサキ/ヤマハ共通）';

    /** 進捗を出す間隔（カタログ画像の確認） */
    private const PROGRESS_EVERY = 50;

    protected $signature = 'parts:ebay-jdm-research
        {--models= : 車種名をカンマ区切りで絞る（既定は config の全車種）}
        {--limit=200 : 1検索で受け取る件数（eBayの上限は200）}
        {--pages=1 : 1検索語あたり何ページ取るか（1ページ=limit件）}
        {--max-calls=300 : APIの呼び出し上限。超えそうなら止める}
        {--usd-jpy= : 円換算のレート（既定は config の usd_jpy）}
        {--min-listings=1 : TSVに出す最小の出品数}
        {--catalog-checks= : カタログ画像を確かめる品番の上限（既定は呼び出し枠の余り全部・0で確認しない）}
        {--takei-chunk=50 : 武井部品への見積もり依頼テキストを何品番ずつに割るか}
        {--skip-takei : 見積もり依頼テキストを書き出さない}
        {--out= : TSVの出力先（既定 storage/logs/ebay-jdm-research-YYYYMMDD.tsv）}
        {--mock : キーがあってもモックを使う（通信しない）}';

    protected $description = 'eBayで日本専用車種の新品純正部品（日本からの出品）を品番ごとに集計してTSVに出す（調査専用・書き込みなし）';

    public function handle(EbayBrowseClient $client, EbayPartExtractor $extractor): int
    {
        $categoryId = (string) config('ebay_jdm_research.category_id');
        $filter = (string) config('ebay_jdm_research.filter');
        $templates = (array) config('ebay_jdm_research.query_templates', []);
        $rate = $this->option('usd-jpy') !== null
            ? (float) $this->option('usd-jpy')
            : (float) config('ebay_jdm_research.usd_jpy', 155.0);

        $limit = max(1, min(200, (int) $this->option('limit')));
        $pages = max(1, (int) $this->option('pages'));
        $maxCalls = max(1, (int) $this->option('max-calls'));
        $minListings = max(1, (int) $this->option('min-listings'));

        // 車種 => メーカー（検索語から来たメーカーを品番に付けるため）
        $modelMakers = $this->modelMakers();
        if ($modelMakers === []) {
            $this->error('車種が1件もありません（config/ebay_jdm_research.php の models）。');

            return self::FAILURE;
        }

        $source = $this->source($client);
        $plannedCalls = count($modelMakers) * count($templates) * $pages;

        $this->line('取得元: '.$source->label().'  [調査専用・DBへは書き込みません]');
        $this->line('カテゴリ: '.$categoryId.' / フィルタ: '.$filter);
        $this->line('車種: '.count($modelMakers).'件 × 検索語'.count($templates).'通り × '.$pages.'ページ'
            .' = 呼び出し見積り '.$plannedCalls.'回（上限 '.$maxCalls.'回・今日ここまで '.$source->callsToday().'回）');
        $this->line('円換算: 1ドル='.number_format($rate, 2).'円（概算。--usd-jpy で変更）');

        if ($plannedCalls > $maxCalls) {
            $this->warn('見積りが上限を超えています。上限に達したところで打ち切ります（--models や --pages で絞ってください）。');
        }

        $check = $source->checkConnection();
        if (! $check['ok']) {
            $this->error('eBayに接続できません'.($check['status'] ? '（HTTP '.$check['status'].'）' : ''));
            $this->line('  理由: '.$check['message']);

            return self::FAILURE;
        }

        /** @var array<string, array<string, mixed>> 正規化した品番 => 集計 */
        $parts = [];
        $calls = 0;
        $stopped = null;      // 打ち切った理由（あれば）
        $itemsSeen = 0;
        $itemsWithPart = 0;

        foreach ($modelMakers as $model => $maker) {
            foreach ($templates as $template) {
                $query = str_replace('{model}', $model, (string) $template);

                for ($page = 0; $page < $pages; $page++) {
                    if ($calls >= $maxCalls) {
                        $stopped = '呼び出し上限（'.$maxCalls.'回）に達しました';
                        break 3;
                    }

                    $result = $source->search($query, $categoryId, [], $limit, $page * $limit, $filter);
                    $calls++;

                    if (! $result['ok']) {
                        $messages = implode(' / ', $result['error']['errors'] ?? []);
                        $this->warn('  取得できませんでした: '.$query.'（'.$messages.'）');

                        // 429 でゲートが止まったら、以降も通らないので打ち切る
                        if (($result['error']['status'] ?? null) === 429) {
                            $stopped = 'eBayから429が返り、レートゲートが止まりました';
                            break 3;
                        }

                        continue;
                    }

                    $items = $result['items'];
                    $itemsSeen += count($items);

                    foreach ($items as $item) {
                        $this->accumulate($parts, $item, $model, $maker, $extractor, $rate, $itemsWithPart);
                    }

                    // そのページで limit 未満しか返らなければ、次のページは無い
                    if (count($items) < $limit) {
                        break;
                    }
                }
            }
        }

        $this->newLine();
        $this->line('呼び出し: '.$calls.'回 / 見た出品: '.$itemsSeen.'件 / 品番が取れた出品: '.$itemsWithPart.'件');
        if ($stopped !== null) {
            $this->warn('途中で打ち切りました: '.$stopped);
        }

        $rows = $this->rows($parts, $minListings);
        if ($rows === []) {
            $this->warn('品番が1件も取れませんでした（TSVは作りません）。');

            return $stopped === null ? self::SUCCESS : self::FAILURE;
        }

        // カタログ画像の確認（epid を持つ品番だけ・呼び出し枠の余りの範囲で）
        $checked = $this->checkCatalogImages($rows, $source, $calls, $maxCalls);
        if ($checked['checked'] > 0 || $checked['skipped'] > 0) {
            $this->line('カタログ画像の確認: '.$checked['checked'].'品番'
                .($checked['skipped'] > 0 ? '（枠不足で未確認 '.$checked['skipped'].'品番）' : '')
                .' / 呼び出し計 '.$calls.'回');
        }

        $path = $this->write($rows, $rate, $calls, $itemsSeen, $stopped);

        $this->info('TSV: '.$path.'（'.count($rows).'品番・中央値の高い順）');

        // 武井部品への見積もり依頼テキスト（カワサキは除外）
        if (! $this->option('skip-takei')) {
            $quotes = $this->writeTakeiQuotes($rows, $rate);
            if ($quotes === []) {
                $this->warn('見積もり依頼テキストは作りませんでした（対象の品番がありません）。');
            } else {
                $this->info('見積もり依頼（武井部品・カワサキ除外）: '.count($quotes).'ファイル');
                foreach ($quotes as $q) {
                    $this->line('  '.$q['path'].'（'.$q['count'].'品番）');
                }
            }
        }

        $this->table(
            ['品番', 'メーカー', '出品', '出品者', '中央値(円)', '最高(円)', '車種'],
            array_map(fn (array $r) => [
                $r['part_number'], $r['maker'], $r['listings'], $r['sellers'],
                $this->jpy($r['median_usd'], $rate), $this->jpy($r['max_usd'], $rate), $r['models'],
            ], array_slice($rows, 0, 15))
        );
        $this->line('※ 上は中央値の高い順に15品番だけ。全件はTSVを見てください。');
        $this->line('※ 売れた実績はBrowse APIでは取れません。Terapeakでの確認は人が行ってください。');

        return $stopped === null ? self::SUCCESS : self::FAILURE;
    }

    /**
     * 出品1件を品番ごとの集計に足す。
     *
     * @param  array<string, array<string, mixed>>  $parts
     * @param  array<string, mixed>  $item
     */
    private function accumulate(array &$parts, array $item, string $model, string $maker, EbayPartExtractor $extractor, float $rate, int &$itemsWithPart): void
    {
        $title = (string) ($item['title'] ?? '');
        if ($title === '') {
            return;
        }

        // タイトルから純正品番（既存の抽出器。1出品で複数の品番を持つことがある）
        $found = $extractor->extractAll(['title' => $title]);
        if ($found === []) {
            return;
        }

        $itemsWithPart++;

        $totalUsd = $this->totalPriceUsd($item);
        $seller = trim((string) ($item['seller']['username'] ?? ''));

        foreach ($found as $hit) {
            $key = $hit['normalized'] !== '' ? $hit['normalized'] : $hit['part_number'];

            $parts[$key] ??= [
                'part_number' => $hit['part_number'],
                'makers' => [],
                'models' => [],
                'sellers' => [],
                'prices_usd' => [],
                'listings' => 0,
                'title_example' => $title,
                'url_example' => (string) ($item['itemWebUrl'] ?? ''),
                'no_shipping' => 0,
                // eBayカタログ（epid）。検索結果にそのまま入っていることがある＝追加の呼び出しは要らない
                'epids' => [],
                'epid_listings' => 0,
                // カタログ画像を確かめる代表の出品（epidを持つ出品のうち最初の1件）
                'epid_item_id' => null,
            ];

            $parts[$key]['listings']++;
            $parts[$key]['makers'][$maker] = true;
            $parts[$key]['models'][$model] = true;

            $epid = trim((string) ($item['epid'] ?? ''));
            if ($epid !== '') {
                $parts[$key]['epids'][$epid] = true;
                $parts[$key]['epid_listings']++;
                $parts[$key]['epid_item_id'] ??= (string) ($item['itemId'] ?? '');
            }
            if ($seller !== '') {
                $parts[$key]['sellers'][$seller] = true;
            }
            if ($totalUsd === null) {
                // 価格が読めない出品（まれ）。件数だけ数えて価格の集計には入れない
                continue;
            }
            $parts[$key]['prices_usd'][] = $totalUsd['total'];
            if (! $totalUsd['has_shipping']) {
                $parts[$key]['no_shipping']++;
            }
        }
    }

    /**
     * 送料込みの合計（ドル）。読めなければ null。
     *
     * ★ 送料が応答に無い出品（送料は購入時に計算 等）は商品価格だけで数え、
     *   「送料不明」の件数をTSVに出す（送料を0と断定しない）。
     *
     * @param  array<string, mixed>  $item
     * @return array{total: float, has_shipping: bool}|null
     */
    private function totalPriceUsd(array $item): ?array
    {
        $value = $item['price']['value'] ?? null;
        if (! is_numeric($value)) {
            return null;
        }

        $total = (float) $value;
        $hasShipping = false;

        $shipping = $item['shippingOptions'][0]['shippingCost']['value'] ?? null;
        if (is_numeric($shipping)) {
            $total += (float) $shipping;
            $hasShipping = true;
        }

        return ['total' => $total, 'has_shipping' => $hasShipping];
    }

    /**
     * 集計を行の配列に整える（中央値の高い順）。
     *
     * @param  array<string, array<string, mixed>>  $parts
     * @return array<int, array<string, mixed>>
     */
    private function rows(array $parts, int $minListings): array
    {
        // 円換算は write() でまとめて行う（ここではドルのまま集計する）
        $notes = (array) config('ebay_jdm_research.supplier_notes', []);
        $rows = [];

        foreach ($parts as $part) {
            if ($part['listings'] < $minListings) {
                continue;
            }

            $prices = $part['prices_usd'];
            sort($prices);

            // メーカーは「品番の形」を優先し、形で判らないものだけ検索語の出どころを使う。
            $shape = $this->shapeOf($part['part_number']);
            $searchMakers = array_keys($part['makers']);
            $makers = $shape['maker'] !== null ? [$shape['maker']] : $searchMakers;

            $rows[] = [
                'part_number' => $part['part_number'],
                'maker' => implode('/', $makers),
                'makers' => $makers,
                'shape' => $shape['label'],
                'listings' => $part['listings'],
                'sellers' => count($part['sellers']),
                'epid' => implode('/', array_keys($part['epids'])),
                'epid_listings' => $part['epid_listings'],
                'epid_item_id' => $part['epid_item_id'],
                // カタログ画像は後から（呼び出し枠の余りで）確かめる
                'catalog_image' => '',
                'min_usd' => $prices === [] ? null : $prices[0],
                'median_usd' => $this->median($prices),
                'max_usd' => $prices === [] ? null : $prices[count($prices) - 1],
                'models' => implode('/', array_keys($part['models'])),
                'supplier_note' => implode(' / ', array_values(array_filter(
                    array_map(fn (string $m) => (string) ($notes[$m] ?? ''), $makers)
                ))),
                'no_shipping' => $part['no_shipping'],
                'title_example' => $part['title_example'],
                'url_example' => $part['url_example'],
            ];
        }

        // 中央値の高い順。値が無い品番（価格が読めなかった）は最後に回す
        usort($rows, fn (array $a, array $b) => ($b['median_usd'] ?? -1) <=> ($a['median_usd'] ?? -1));

        return $rows;
    }

    /**
     * 品番の形からメーカーを判定する。形で判らなければ maker=null（呼び出し側が検索語の出どころを使う）。
     *
     * @return array{maker: ?string, label: string}
     */
    private function shapeOf(string $partNumber): array
    {
        foreach (self::SHAPE_MAKERS as $maker => $pattern) {
            if (preg_match($pattern, $partNumber) === 1) {
                return ['maker' => (string) $maker, 'label' => $maker.'型'];
            }
        }

        if (preg_match('/^\d{5}-\d{3,5}$/', $partNumber) === 1) {
            return ['maker' => null, 'label' => self::SHAPE_AMBIGUOUS];
        }

        return ['maker' => null, 'label' => 'その他'];
    }

    /**
     * epid を持つ品番について、eBayカタログ側の画像があるかを確かめる。
     *
     * ★ 検索結果（item_summary）には epid は入るがカタログ画像は入らないため、
     *   代表の出品1件だけ明細（getItem）を取って product.imageUrls を見る。
     *   1品番につき1回。呼び出し枠（--max-calls）の余りの範囲でだけ行い、
     *   足りなければ「未確認」と書く（0件と断定しない）。
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{checked: int, skipped: int}
     */
    private function checkCatalogImages(array &$rows, BrowseSource $source, int &$calls, int $maxCalls): array
    {
        $budget = $this->option('catalog-checks') !== null
            ? max(0, (int) $this->option('catalog-checks'))
            : max(0, $maxCalls - $calls);

        $checked = 0;
        $skipped = 0;

        // 進捗を出すために、確認対象（epidを持つ品番）の数を先に数える
        $targets = count(array_filter($rows, fn (array $r) => $r['epid'] !== '' && ($r['epid_item_id'] ?? '') !== ''));
        if ($targets > 0 && $budget > 0) {
            $this->line('カタログ画像を確認します: 対象 '.$targets.'品番（枠 '.min($budget, max(0, $maxCalls - $calls)).'件ぶん）');
        }

        foreach ($rows as &$row) {
            if ($row['epid'] === '' || $row['epid_item_id'] === null || $row['epid_item_id'] === '') {
                $row['catalog_image'] = '';   // カタログ（epid）が無いので確認対象にしない

                continue;
            }

            if ($checked >= $budget || $calls >= $maxCalls) {
                $row['catalog_image'] = '未確認';
                $skipped++;

                continue;
            }

            $result = $source->fetchItem((string) $row['epid_item_id']);
            $calls++;
            $checked++;

            // 長く黙らないよう、途中の進み具合を出す（検索フェーズと同じ流儀）
            if ($checked % self::PROGRESS_EVERY === 0) {
                $this->line('  カタログ画像 '.$checked.'/'.$targets.'品番（呼び出し計 '.$calls.'回）');
            }

            if (! $result['ok'] || ! is_array($result['item'])) {
                $row['catalog_image'] = '未確認';

                continue;
            }

            $product = $result['item']['product'] ?? [];
            $images = is_array($product) ? ($product['imageUrls'] ?? []) : [];
            $single = is_array($product) ? ($product['image']['imageUrl'] ?? null) : null;

            $row['catalog_image'] = (is_array($images) && $images !== []) || is_string($single)
                ? 'あり'
                : 'なし';
        }
        unset($row);

        return ['checked' => $checked, 'skipped' => $skipped];
    }

    /**
     * 武井部品への見積もり依頼テキストを書き出す（50品番ずつ）。
     *
     *   storage/logs/takei-quote-YYYYMMDD-1.txt
     *
     * ★ カワサキは除外する（武井は定価なので値段を聞く意味がない。config の supplier_notes 参照）。
     *   1つの品番が複数メーカーの検索に跨っていてカワサキを含む場合も、安全側で除外する。
     * ★ 並び順: 最安が 5,000〜30,000円 の品番を先に、それ以外を後に。
     *   どちらの中でも中央値の高い順（rows の並びのまま）。
     *   仕入れとして現実的な価格帯を先に聞けるようにするため。
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array{path: string, count: int}>
     */
    private function writeTakeiQuotes(array $rows, float $rate): array
    {
        $chunkSize = max(1, (int) $this->option('takei-chunk'));

        $band = [];
        $rest = [];

        foreach ($rows as $row) {
            if (in_array('カワサキ', (array) $row['makers'], true)) {
                continue;
            }

            $minJpy = $row['min_usd'] === null ? null : $row['min_usd'] * $rate;
            if ($minJpy !== null && $minJpy >= 5000 && $minJpy <= 30000) {
                $band[] = $row['part_number'];
            } else {
                $rest[] = $row['part_number'];
            }
        }

        $partNumbers = array_values(array_unique(array_merge($band, $rest)));
        if ($partNumbers === []) {
            return [];
        }

        $written = [];
        foreach (array_chunk($partNumbers, $chunkSize) as $i => $chunk) {
            $path = storage_path('logs/takei-quote-'.now()->format('Ymd').'-'.($i + 1).'.txt');
            $lines = array_map(fn (string $pn) => $pn.' × 1', $chunk);
            file_put_contents($path, implode("\n", $lines)."\n");
            $written[] = ['path' => $path, 'count' => count($chunk)];
        }

        return $written;
    }

    /** @param  array<int, float>  $sorted  昇順に並んだ値 */
    private function median(array $sorted): ?float
    {
        $n = count($sorted);
        if ($n === 0) {
            return null;
        }
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? $sorted[$mid] : ($sorted[$mid - 1] + $sorted[$mid]) / 2;
    }

    /**
     * TSVを書き出してパスを返す。
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function write(array $rows, float $rate, int $calls, int $itemsSeen, ?string $stopped): string
    {
        $path = trim((string) ($this->option('out') ?? '')) !== ''
            ? (string) $this->option('out')
            : storage_path('logs/ebay-jdm-research-'.now()->format('Ymd').'.tsv');

        $header = [
            '# eBay 日本専用車種の新品純正部品 調査',
            '# 条件: カテゴリ'.config('ebay_jdm_research.category_id').' / '.config('ebay_jdm_research.filter'),
            '# 円は 1ドル='.number_format($rate, 2).'円 での概算（価格は送料込み・送料が応答に無い出品は商品価格のみ）',
            '# API呼び出し '.$calls.'回 / 見た出品 '.$itemsSeen.'件'.($stopped !== null ? ' / 途中打ち切り: '.$stopped : ''),
            '# 売れた実績はBrowse APIでは取れない（Terapeakで確認）',
        ];

        // ★ 列を足すときは末尾寄りに足す（既存のテストが列の位置を見ている）。
        $columns = [
            '品番', 'メーカー', '出品数', '出品者数',
            '最安(円)', '中央値(円)', '最高(円)',
            '最安($)', '中央値($)', '最高($)',
            '車種', '仕入れメモ', '送料不明の出品数',
            'epid', 'epid付き出品数', 'カタログ画像',
            '品番の形',
            'タイトル例', 'URL例',
        ];

        $lines = array_merge($header, [implode("\t", $columns)]);

        foreach ($rows as $r) {
            $lines[] = implode("\t", [
                $r['part_number'],
                $r['maker'],
                (string) $r['listings'],
                (string) $r['sellers'],
                $this->jpy($r['min_usd'], $rate),
                $this->jpy($r['median_usd'], $rate),
                $this->jpy($r['max_usd'], $rate),
                $this->usd($r['min_usd']),
                $this->usd($r['median_usd']),
                $this->usd($r['max_usd']),
                $r['models'],
                $r['supplier_note'],
                (string) $r['no_shipping'],
                (string) $r['epid'],
                (string) $r['epid_listings'],
                (string) $r['catalog_image'],
                (string) $r['shape'],
                // TSVなのでタブ・改行は潰す
                $this->flat((string) $r['title_example']),
                $this->flat((string) $r['url_example']),
            ]);
        }

        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    private function jpy(?float $usd, float $rate): string
    {
        return $usd === null ? '' : (string) (int) round($usd * $rate);
    }

    private function usd(?float $usd): string
    {
        return $usd === null ? '' : number_format($usd, 2, '.', '');
    }

    private function flat(string $text): string
    {
        return trim(preg_replace('/[\t\r\n]+/u', ' ', $text) ?? $text);
    }

    /**
     * 車種名 => メーカー名。--models が指定されていればその車種だけに絞る。
     *
     * @return array<string, string>
     */
    private function modelMakers(): array
    {
        $only = collect(explode(',', (string) $this->option('models')))
            ->map(fn (string $s) => trim($s))->filter()->values()->all();

        $out = [];
        foreach ((array) config('ebay_jdm_research.models', []) as $maker => $models) {
            foreach ((array) $models as $model) {
                $model = trim((string) $model);
                if ($model === '') {
                    continue;
                }
                if ($only !== [] && ! in_array($model, $only, true)) {
                    continue;
                }
                $out[$model] = (string) $maker;
            }
        }

        return $out;
    }

    private function source(EbayBrowseClient $client): BrowseSource
    {
        if ($this->option('mock')) {
            return new EbayMockSource;
        }

        // ★ テストで取得元を差し替えるための口。
        //   EbayBrowseClient は final でモックにできないため、コンテナに BrowseSource が
        //   束ねられていればそれを使う（本番では束ねていないのでここは通らない）。
        if (app()->bound(BrowseSource::class)) {
            return app(BrowseSource::class);
        }

        if (! $client->hasCredentials()) {
            return new EbayMockSource;
        }

        return $client;
    }
}
