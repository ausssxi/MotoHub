<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\EbayPartSource;
use App\Models\EbaySyncRun;
use App\Models\EbaySyncState;
use App\Services\Parts\Ebay\BrowseSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * eBayの品番を自動で集め、出品が終わったら自動で消す。
 *
 * ■ なぜ「消す」のが要るか
 *   eBay API License Agreement 8.1(b)(1)：公開されなくなった eBay Content はアプリから削除する。
 *   8.1(c)：出品情報は eBay サイトより6時間以上古くしない。
 *   だから collect（集める）と refresh（見直す）は対で動かす。refresh が止まると、
 *   表示側が「6時間以内に確認した出品」しか出さないので、自然に表示が消える。
 *
 * ■ 書き込みのゲート
 *   config('ebay.apply_enabled') が false のあいだは、--apply を付けても書き込まない（dry-run）。
 *   スケジュールから叩いてもエラーにはせず、dry-run として素通りさせる。
 */
final class EbayPartSync
{
    /** まとめ取り（getItems）で一度に確認する出品の数。eBayの上限が20件 */
    private const ITEMS_PER_CALL = 20;

    public function __construct(
        private readonly EbayPartExtractor $extractor,
        private readonly EbayPartClassifier $classifier,
        private readonly ModelFrameYears $frameYears,
    ) {}

    public function applyEnabled(): bool
    {
        return (bool) config('ebay.apply_enabled', false);
    }

    /**
     * 集める。アクセスの多い順 → 長く見ていない順に、1晩ぶんの車種を回す。
     *
     * @param  array<int, string>  $slugs  指定があればその車種だけ
     * @return array<string, mixed>
     */
    public function collect(BrowseSource $source, bool $apply = false, ?int $modelsLimit = null, array $slugs = []): array
    {
        $apply = $apply && $this->applyEnabled();
        $startedAt = Carbon::now();
        $callsAtStart = $source->callsToday();
        $budget = (int) config('ebay.sync.daily_api_calls', 4000);

        $models = $slugs !== [] ? $this->modelsBySlug($slugs) : $this->modelsForTonight($modelsLimit);

        $perModel = [];
        $newParts = 0;
        $stoppedByBudget = false;

        foreach ($models as $model) {
            if ($source->callsToday() >= $budget) {
                $stoppedByBudget = true;
                break;
            }

            $result = $this->collectModel($model, $source, $apply);
            $perModel[] = $result;
            $newParts += $result['new_parts'];
        }

        $run = [
            'kind' => 'collect',
            'dry_run' => ! $apply,
            'models' => count($perModel),
            'new_parts' => $newParts,
            'removed_parts' => 0,
            'ended_sources' => 0,
            'api_calls' => max(0, $source->callsToday() - $callsAtStart),
            'note' => $stoppedByBudget ? '1日のAPI呼び出し上限に達したため途中で止めました。' : null,
            'started_at' => $startedAt,
            'finished_at' => Carbon::now(),
        ];

        if ($apply) {
            EbaySyncRun::create($run);
        }

        return $run + ['per_model' => $perModel, 'stopped_by_budget' => $stoppedByBudget];
    }

    /**
     * 1車種ぶん集める。
     *
     * @param  string|null  $categoryId  検索に使うカテゴリ（省略時は config('ebay.category_id')）。
     *                                   カテゴリを変えて件数を比べる parts:ebay-category-compare 用。
     * @param  bool  $withOemQueries  純正狙いの検索語（OEM / Genuine）も使うか。
     *                                件数を比べる parts:ebay-query-compare 用に切れるようにしている。
     * @return array<string, mixed>
     */
    public function collectModel(
        BikeModel $model,
        BrowseSource $source,
        bool $apply = false,
        ?string $categoryId = null,
        bool $withOemQueries = true,
    ): array {
        $apply = $apply && $this->applyEnabled();

        // ★ 別名（config/ebay_model_aliases.php）が無い車種は収集しない。
        //   どの出品がその車種のものか判断できず、違う車種の品番を入れてしまうため。
        $aliases = $this->classifier->aliases($model);
        if ($aliases === []) {
            return $this->emptyResult($model, 'この車種は別名表（config/ebay_model_aliases.php）に無いので収集しません。');
        }

        $queries = $this->extractor->queries($model, $withOemQueries);
        $query = $queries[0];
        $categoryId = trim((string) ($categoryId ?? config('ebay.category_id', '10063'))) ?: null;
        $searchLimit = (int) config('ebay.sync.search_limit', 50);
        $detailLimit = (int) config('ebay.sync.detail_limit', 20);

        $compatibility = $this->extractor->compatibility($model);
        $search = $source->search($query, $categoryId, $compatibility, $searchLimit);

        // 適合（Year/Make/Model）は、そもそも使えないカテゴリがある（6028はHTTP 400）。
        // 旧車はeBayのカタログに無く0件にもなりやすい。どちらも適合を外して1回だけ引き直す。
        $retried = false;
        if ($compatibility !== [] && (! $search['ok'] || $search['items'] === [])) {
            $search = $source->search($query, $categoryId, [], $searchLimit);
            $retried = true;
        }

        // ★ 2本目以降（純正狙い）の検索。適合は付けない（1本目で判断済み）。
        //   同じ出品は itemId で重複を除くので、明細を2度取りに行くことはない。
        $items = $search['items'];
        $seen = [];
        foreach ($items as $item) {
            $seen[(string) ($item['itemId'] ?? '')] = true;
        }

        $perQuery = [$query => count($items)];

        foreach (array_slice($queries, 1) as $extraQuery) {
            $extra = $source->search($extraQuery, $categoryId, [], $searchLimit);
            $added = 0;

            foreach ($extra['items'] as $item) {
                $itemId = (string) ($item['itemId'] ?? '');
                if ($itemId === '' || isset($seen[$itemId])) {
                    continue;
                }

                $seen[$itemId] = true;
                $items[] = $item;
                $added++;
            }

            $perQuery[$extraQuery] = $added;
        }

        // 明細を取りに行くぶん（検索カテゴリの中から detailLimit 件）。
        // ★ 上から順ではなく、純正の手がかりがあるタイトルを先に見る（下の pickForDetails）
        $toInspect = $this->pickForDetails($items, $detailLimit);

        // ★ 親カテゴリ（6028）も引く設定のときだけ、そこから数件だけ足して見る。
        //   出品者が車のカテゴリに間違えて出した純正部品を拾うため。
        //   純正品番の形でないものは下の 3b で落ちるので、車の部品が混ざっても入らない。
        //   既定は無効（config/ebay.php の collect_parent_category）。呼び出し数が増えるため。
        $parentCategory = trim((string) config('ebay.collect_parent_category', '')) ?: null;
        $parentDetailLimit = max(0, (int) config('ebay.sync.parent_detail_limit', 0));

        if ($parentCategory !== null && $parentDetailLimit > 0 && $parentCategory !== $categoryId) {
            $parentSearch = $source->search($query, $parentCategory, [], $searchLimit);
            $parentPool = [];

            foreach ($parentSearch['items'] as $item) {
                $itemId = (string) ($item['itemId'] ?? '');
                if ($itemId === '' || isset($seen[$itemId])) {
                    continue;
                }

                $seen[$itemId] = true;
                $parentPool[] = $item;
            }

            $perQuery['（親カテゴリ '.$parentCategory.'）'.$query] = count($parentPool);
            $toInspect = array_merge($toInspect, $this->pickForDetails($parentPool, $parentDetailLimit));
        }

        $makerSlug = $model->manufacturer->slug ?? null;

        $rows = [];
        $inspected = 0;
        $skipped = 0;
        $ownFrameCode = $this->classifier->frameCodeOf($model->model_code);
        // その車種ページの世代として登録された型式（旧世代を捨てない・形違いも型式として拾う）
        $generationCodes = $this->frameYears->generationCodes($model);
        // パーツコード（品番の中央3桁）の照合に使う型式。年式で絞らない全部
        $allFrameCodes = $this->frameYears->allFrameCodes($model);
        $years = $this->classifier->modelYears($model);
        $dropped = [
            'other_category' => 0,
            'no_model_name' => 0,
            'other_displacement' => 0,
            'other_generation' => 0,
            'other_years' => 0,
            'bundle' => 0,
            'too_many_models' => 0,
            'foreign_maker' => 0,
            'other_part_code' => 0,
        ];
        // 見た出品のカテゴリの内訳（名前 => 件数）。検索カテゴリを変えたときに
        // 「何が入ってきているか」を目で見るためのもの。保存はしない
        $categories = [];

        foreach ($toInspect as $summary) {
            $itemId = (string) ($summary['itemId'] ?? '');
            if ($itemId === '') {
                continue;
            }

            $fetched = $source->fetchItem($itemId);
            $item = $fetched['item'] ?? $summary;
            $inspected++;

            $title = (string) ($item['title'] ?? $summary['title'] ?? '');

            $categoryLabel = trim((string) ($item['categoryPath'] ?? ''))
                ?: ('categoryId '.($this->extractor->categoryId($item, $summary) ?? '不明'));
            $categories[$categoryLabel] = ($categories[$categoryLabel] ?? 0) + 1;

            // ★ バイク以外のカテゴリかどうかは、ここでは落とさずに覚えておく。
            //   落とすのは品番ごと（下の 3b）。純正品番の形のものは、出品者が車のカテゴリに
            //   間違えて出していてもバイクの部品なので残す。
            $isOtherCategory = $this->classifier->isOtherCategoryListing($this->extractor->categoryIdPath($item));

            // ★ 1. タイトルにその車種の名前が出てこない出品は入れない
            if (! $this->classifier->titleMentionsModel($title, $aliases)) {
                $dropped['no_model_name']++;

                continue;
            }

            // ★ 1b. 車種名の後ろに違う排気量が付いている出品は別の車種（Vino 125 / PCX150 など）
            if ($this->classifier->titleHasConflictingDisplacement($title, $aliases, $model->displacement)) {
                $dropped['other_displacement']++;

                continue;
            }

            // ★ 1c. この車種ページの型式と違う型式「だけ」が書かれた出品は、別の世代のもの
            if ($this->classifier->titleIsForOtherGeneration($title, $ownFrameCode, $aliases, $generationCodes)) {
                $dropped['other_generation']++;

                continue;
            }

            // ★ 1d. 年式がその車種の販売年とまったく重ならない出品は、旧世代のもの
            if ($this->classifier->titleIsForOtherYears($title, $years['start'], $years['end'], $aliases)) {
                $dropped['other_years']++;

                continue;
            }

            // ★ 2. 別の車種名・型式が並びすぎている出品は、どの車種のものか決められないので入れない
            if ($this->classifier->mentionsTooManyModels($title, $aliases)) {
                $dropped['too_many_models']++;

                continue;
            }

            // 出品タイトルに書かれていた型式（画面に「JA59向け」と出す）
            $frameCodes = $this->classifier->frameCodesInTitle($title, $aliases, $ownFrameCode, $generationCodes);

            // 1つの出品に品番が複数あることがある（mpn欄に「A, B」と並ぶ実例あり）
            $foundList = $this->extractor->extractAll($item);
            if ($foundList === []) {
                $skipped++;   // 品番がない出品は保存しない

                continue;
            }

            // ★ 1e. まとめ売り（LOT / BUNDLE、品番が3つ以上）は、どの品番がいくらか分からないので根拠にしない
            if ($this->classifier->isBundleListing($title, count($foundList))) {
                $dropped['bundle']++;

                continue;
            }

            $sourceRow = $this->extractor->sourceRow($item, $summary);

            foreach ($foundList as $found) {
                // ★ 3. 別のメーカーだけが使う形の品番は入れない（取り違い）
                if ($this->classifier->isForeignMakerNumber($found['part_number'], $makerSlug)) {
                    $dropped['foreign_maker']++;

                    continue;
                }

                // ★ 3c. ホンダのパーツコードが、その車種の型式と明らかに違う品番は入れない。
                //   別名が兄弟車にも当たる取り違い（Monkey ⊂ Monkey 125）を、
                //   タイトルに排気量も型式も書かれていない出品でも落とせる
                if ($this->classifier->partCodeIsForOtherGeneration($found['part_number'], $allFrameCodes)) {
                    $dropped['other_part_code']++;

                    continue;
                }

                // ★ 3b. バイク以外のカテゴリの出品は「社外品の品番」だけ落とす。
                //   出品者が車のカテゴリ（9886 Other Car & Truck Parts など）に間違えて
                //   出していることがあり、カテゴリだけで落とすとバイクの純正品番まで消える
                //   （2026-12-07 に recheck で163件消えた）。
                //   純正品番の形は「どのメーカーの純正か」まで決まっている強い手がかりなので、
                //   ここまでの条件（車種名・排気量・型式・年式）を通っていれば残す。
                if ($isOtherCategory && ! $this->classifier->looksLikeOemNumber($found['part_number'])) {
                    $dropped['other_category']++;

                    continue;
                }

                $key = $found['normalized'];
                $category = $this->classifier->category($found['part_number'], $found['brand'], $title, $makerSlug);

                $rows[$key] ??= [
                    'mpn' => $key,
                    'mpn_raw' => $found['part_number'],
                    'brand' => $found['brand'],
                    'category' => $category,
                    'source' => $found['source_field'],
                    'frame_codes' => [],
                    'sources' => [],
                ];

                // 型式は出品ごとに書かれたり書かれなかったりするので、出てきたものを足していく
                $rows[$key]['frame_codes'] = array_values(array_unique(array_merge($rows[$key]['frame_codes'], $frameCodes)));

                // 品番の出どころは強いほうを残す（mpn > aspects > title）
                if ($this->extractor->rank($found['source_field']) > $this->extractor->rank($rows[$key]['source'])) {
                    $rows[$key]['source'] = $found['source_field'];
                    $rows[$key]['mpn_raw'] = $found['part_number'];
                }
                if ($rows[$key]['brand'] === null && $found['brand'] !== null) {
                    $rows[$key]['brand'] = $found['brand'];
                }
                // 純正と分かったら、そちらを採る（同じ品番が社外の出品にも出てくるため）
                if ($category === EbayPartClassifier::GENUINE) {
                    $rows[$key]['category'] = $category;
                }

                $rows[$key]['sources'][$sourceRow['item_id']] = $sourceRow;
            }
        }

        $parts = array_values(array_map(function (array $row) {
            $row['live_count'] = count($row['sources']);

            return $row;
        }, $rows));

        // 根拠の多い順 → 品番順（見せる順番を安定させる）
        usort($parts, fn (array $a, array $b) => [$b['live_count'], $a['mpn']] <=> [$a['live_count'], $b['mpn']]);

        $newParts = 0;
        if ($apply) {
            $newParts = $this->save($model, $parts);
        }

        return [
            'model' => $model,
            'query' => $query,
            // 検索語ごとに「新しく増えた出品の数」（純正狙いの効き具合を見る）
            'queries' => $perQuery,
            'params' => $search['params'],
            'ok' => $search['ok'],
            'total' => $search['total'],
            'warnings' => $search['warnings'],
            'error' => $search['error'] ?? null,
            'retried_without_compatibility' => $retried,
            'compatibility_skipped' => (bool) ($search['compatibility_skipped'] ?? false),
            'searched' => count($items),
            'inspected' => $inspected,
            'skipped_no_part_number' => $skipped,
            'dropped' => $dropped,
            'categories' => $categories,
            'category_id' => $categoryId,
            'parts' => $parts,
            'new_parts' => $newParts,
            'applied' => $apply,
            'note' => null,
        ];
    }

    /**
     * 明細を取りに行く出品を選ぶ。
     *
     * ★ API の回数は変えない（上限は detail_limit のまま）。変えるのは「どの20件を見るか」。
     *   純正の手がかりがあるタイトル（純正品番の形 → OEM / Genuine）を先に見て、
     *   同じ手がかりの中では検索の並び順（関連度）を保つ。
     *
     *   こうしないと、純正狙いの検索で見つかった出品が後ろに並ぶため、
     *   上から20件では届かない（2026-12-07 の実測：新しい出品が80件以上見つかっても
     *   純正品番が増えなかった）。
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function pickForDetails(array $items, int $limit): array
    {
        if ($limit <= 0 || $items === []) {
            return [];
        }

        $scored = [];
        foreach (array_values($items) as $order => $item) {
            $scored[] = [
                'order' => $order,
                'score' => $this->extractor->oemPriority((string) ($item['title'] ?? '')),
                'item' => $item,
            ];
        }

        // 手がかりの強い順 → 検索の並び順（安定させる）
        usort($scored, fn (array $a, array $b) => [$b['score'], $a['order']] <=> [$a['score'], $b['order']]);

        return array_map(fn (array $row) => $row['item'], array_slice($scored, 0, $limit));
    }

    /**
     * 収集しなかった車種の戻り値（別名表に無い等）。
     *
     * @return array<string, mixed>
     */
    private function emptyResult(BikeModel $model, string $note): array
    {
        return [
            'model' => $model,
            'query' => '',
            'queries' => [],
            'params' => [],
            'ok' => true,
            'total' => null,
            'warnings' => [],
            'error' => null,
            'retried_without_compatibility' => false,
            'compatibility_skipped' => false,
            'searched' => 0,
            'inspected' => 0,
            'skipped_no_part_number' => 0,
            'dropped' => [
                'other_category' => 0,
                'no_model_name' => 0,
                'other_displacement' => 0,
                'other_generation' => 0,
                'other_years' => 0,
                'bundle' => 0,
                'too_many_models' => 0,
                'foreign_maker' => 0,
                'other_part_code' => 0,
            ],
            'categories' => [],
            'category_id' => null,
            'parts' => [],
            'new_parts' => 0,
            'applied' => false,
            'note' => $note,
        ];
    }

    /**
     * 見直す（規約対応の要）。
     * 6時間以上確認していない出品をeBayで確かめ、終わっていたら表示から外し、
     * 根拠が0件になった品番は消す。
     *
     * @return array<string, mixed>
     */
    public function refresh(BrowseSource $source, bool $apply = false, ?int $limit = null): array
    {
        $apply = $apply && $this->applyEnabled();
        $startedAt = Carbon::now();
        $callsAtStart = $source->callsToday();
        $budget = (int) config('ebay.sync.daily_api_calls', 4000);
        $limit ??= (int) config('ebay.sync.refresh_limit', 500);

        $stale = EbayPartSource::query()
            ->where('is_live', true)
            ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<', EbayPart::freshSince()))
            ->orderBy('checked_at')
            ->limit(max(1, $limit))
            ->get();

        $ended = 0;
        $checked = 0;
        $stoppedByBudget = false;

        // ★ 20件ずつまとめて確認する（getItems）。1件ずつ取るより呼び出し数が1/20で済むので、
        //   同じ枠でより多くの出品を「6時間以内に確認した」状態に保てる。
        foreach ($stale->chunk(self::ITEMS_PER_CALL) as $chunk) {
            if ($source->callsToday() >= $budget) {
                $stoppedByBudget = true;
                break;
            }

            $result = $source->fetchItems($chunk->pluck('item_id')->all());

            // ★ まとめ取りが使えないキーセット（403）なら、1件ずつに落として続ける。
            //   eBayの承認が下りれば、何も変えずにまとめ取りへ戻る。
            if (! $result['ok'] && ($result['denied'] ?? false)) {
                foreach ($chunk as $row) {
                    if ($source->callsToday() >= $budget) {
                        $stoppedByBudget = true;
                        break 2;
                    }

                    $checked++;
                    $ended += $this->refreshOne($row, $source, $apply);
                }

                continue;
            }

            // 呼び出しそのものが失敗（429・通信エラー）。何も判断せず次回に回す
            if (! $result['ok']) {
                continue;
            }

            $gone = array_flip($result['gone']);
            $unknown = array_flip($result['unknown']);

            foreach ($chunk as $row) {
                $checked++;

                if (isset($result['items'][$row->item_id])) {
                    $this->touchSource($row, $result['items'][$row->item_id], $apply);

                    continue;
                }

                if (isset($gone[$row->item_id])) {
                    $ended++;
                    if ($apply) {
                        $row->update(['is_live' => false, 'checked_at' => Carbon::now()]);
                    }

                    continue;
                }

                // まとめ取りで判断がつかなかったものだけ、1件ずつ確かめ直す
                if (isset($unknown[$row->item_id])) {
                    $ended += $this->refreshOne($row, $source, $apply);
                }
            }
        }

        $removed = $apply ? $this->removeDeadParts() : $this->countDeadParts();

        $run = [
            'kind' => 'refresh',
            'dry_run' => ! $apply,
            'models' => 0,
            'new_parts' => 0,
            'removed_parts' => $removed,
            'ended_sources' => $ended,
            'api_calls' => max(0, $source->callsToday() - $callsAtStart),
            'note' => $stoppedByBudget ? '1日のAPI呼び出し上限に達したため途中で止めました。' : null,
            'started_at' => $startedAt,
            'finished_at' => Carbon::now(),
        ];

        if ($apply) {
            EbaySyncRun::create($run);
        }

        return $run + ['checked' => $checked, 'stale' => $stale->count(), 'stopped_by_budget' => $stoppedByBudget];
    }

    /**
     * 出品1件を確かめる。終了していたら表示から外して 1 を返す。
     *
     * ★ 404/410（eBayに無い）だけを「終了」と見なす。
     *   429や通信エラーで消すと、生きている出品まで消えてしまう。
     */
    private function refreshOne(EbayPartSource $row, BrowseSource $source, bool $apply): int
    {
        $fetched = $source->fetchItem($row->item_id);

        if ($fetched['gone']) {
            if ($apply) {
                $row->update(['is_live' => false, 'checked_at' => Carbon::now()]);
            }

            return 1;
        }

        if ($fetched['ok']) {
            $this->touchSource($row, $fetched['item'], $apply);
        }

        return 0;
    }

    /** 出品が生きていた。表示用の項目と確認時刻を更新する。 */
    private function touchSource(EbayPartSource $row, array $item, bool $apply): void
    {
        if (! $apply) {
            return;
        }

        $fresh = $this->extractor->sourceRow($item);

        $row->update([
            'title' => $fresh['title'] ?? $row->title,
            // ★ カテゴリは、保存する前に集めた行が空のまま残っている。
            //   取れたときだけ入れる（取れなかったときに消さない）
            'category_id' => $fresh['category_id'] ?? $row->category_id,
            'category_path' => $fresh['category_path'] ?? $row->category_path,
            'category_name_path' => $fresh['category_name_path'] ?? $row->category_name_path,
            'image_url' => $fresh['image_url'] ?? $row->image_url,
            'item_web_url' => $fresh['item_web_url'] ?? $row->item_web_url,
            'item_affiliate_web_url' => $fresh['item_affiliate_web_url'] ?? $row->item_affiliate_web_url,
            'price_value' => $fresh['price_value'],
            'price_currency' => $fresh['price_currency'],
            'item_end_date' => $fresh['item_end_date'],
            'checked_at' => Carbon::now(),
        ]);
    }

    /**
     * 今晩回す車種。アクセスの多い順 → 掲載台数の多い順 → 長く見ていない順。
     *
     * @return Collection<int, BikeModel>
     */
    public function modelsForTonight(?int $limit = null): Collection
    {
        $limit ??= (int) config('ebay.sync.models_per_night', 200);
        $clickSince = Carbon::now()->subDays(30);

        // ★ 別名表に載っている車種だけを回す（載っていない車種は収集できないので、枠を使わない）
        $collectable = array_keys((array) config('ebay_model_aliases', []));
        if ($collectable === []) {
            return collect();
        }

        return BikeModel::query()
            ->with('manufacturer')
            ->whereIn('bike_models.slug', $collectable)
            ->whereNotNull('bike_models.slug')->where('bike_models.slug', '<>', '')
            ->whereHas('manufacturer', fn ($q) => $q->whereNotNull('slug')->where('slug', '<>', ''))
            ->leftJoin('ebay_sync_states', 'ebay_sync_states.bike_model_id', '=', 'bike_models.id')
            // ★ select は withCount より先に。あとから select すると withCount の列が消える
            ->select('bike_models.*')
            ->withCount([
                'partClicks as recent_click_count' => fn ($q) => $q->where('created_at', '>=', $clickSince),
                'listings as active_listings_count' => fn ($q) => $q->where('is_sold_out', false),
            ])
            // 一度も見ていない車種が先。そのあとは長く見ていない順
            ->orderByRaw('ebay_sync_states.last_collected_at IS NULL DESC')
            ->orderByDesc('recent_click_count')
            ->orderByDesc('active_listings_count')
            ->orderByRaw('ebay_sync_states.last_collected_at ASC')
            ->limit(max(1, $limit))
            ->get();
    }

    /** @param array<int, string> $slugs */
    private function modelsBySlug(array $slugs): Collection
    {
        return BikeModel::with('manufacturer')->whereIn('slug', $slugs)->get();
    }

    /**
     * 品番と根拠を保存する。新しく増えた品番の数を返す。
     *
     * @param  array<int, array<string, mixed>>  $parts
     */
    private function save(BikeModel $model, array $parts): int
    {
        $now = Carbon::now();
        $new = 0;

        DB::transaction(function () use ($model, $parts, $now, &$new) {
            foreach ($parts as $part) {
                $row = EbayPart::firstOrNew([
                    'bike_model_id' => $model->id,
                    'mpn' => $part['mpn'],
                ]);

                if (! $row->exists) {
                    $new++;
                    $row->first_seen_at = $now;
                }

                $row->mpn_raw = $part['mpn_raw'];
                $row->brand = $part['brand'];
                $row->category = $part['category'];
                $row->source = $part['source'];
                // 型式は消さずに足していく（書いてある出品・書いていない出品が混ざるため）
                $row->frame_codes = array_values(array_unique(array_merge((array) $row->frame_codes, $part['frame_codes'])));
                $row->last_seen_at = $now;
                $row->save();

                foreach ($part['sources'] as $source) {
                    EbayPartSource::updateOrCreate(
                        ['ebay_part_id' => $row->id, 'item_id' => $source['item_id']],
                        $source + ['is_live' => true, 'checked_at' => $now],
                    );
                }

                $row->live_count = $row->sources()->where('is_live', true)->count();
                $row->save();
            }

            EbaySyncState::updateOrCreate(
                ['bike_model_id' => $model->id],
                ['last_collected_at' => $now, 'last_found_parts' => count($parts)],
            );
        });

        return $new;
    }

    /**
     * 根拠の出品が1件も出品中でない品番を消す（規約 8.1(b)(1)）。
     * 消した品番の数を返す。
     */
    public function removeDeadParts(): int
    {
        $dead = EbayPart::query()
            ->whereDoesntHave('sources', fn ($q) => $q->where('is_live', true))
            ->pluck('id');

        if ($dead->isEmpty()) {
            return 0;
        }

        // 根拠（ebay_part_sources）は外部キーのcascadeで一緒に消える
        EbayPart::whereIn('id', $dead)->delete();

        return $dead->count();
    }

    /** dry-run 用。消される予定の品番の数。 */
    public function countDeadParts(): int
    {
        return EbayPart::query()
            ->whereDoesntHave('sources', fn ($q) => $q->where('is_live', true))
            ->count();
    }
}
