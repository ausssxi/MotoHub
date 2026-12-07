<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\AftermarketFitment;
use App\Models\BikeModel;
use App\Models\MallFitmentState;
use App\Models\ModelFitment;
use App\Models\ModelPart;
use App\Support\MallSearchLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 楽天・Yahoo!の商品説明から社外品の適合を集める（parts:mall-fitments の中身）。
 *
 * ■ 取るもの・取らないもの
 *   取るのは事実だけ：車種・型式・年式の範囲・メーカー名・メーカー品番・JAN・
 *   モール名・記載していたショップの「数」・取得日。
 *   商品名・ショップ名・商品URL・モールの商品IDは保存しない（楽天ウェブサービス規約
 *   第10条1項7号・9号。詳細は docs/mall-fitments-terms.md）。
 *   ★ ショップ名は「数」を出すためにこの中（メモリ）でだけ使い、返り値にも入れない。
 *
 * ■ 新しいスクレイピングはしない
 *   取得は既存の ProductSearchService（楽天 商品検索API / Yahoo! itemSearch）だけ。
 *   レート制御とブレーカーは ProductSearchService 側のゲートが持つ。
 *
 * ■ 型式は「こちらが既に持っている正解」しか探さない
 *   bike_models.model_code / model_fitments.frame_code / model_parts.frame_code。
 *   文章から型式らしき語を発見する方式は採らない（車種名を型式と取り違えるため）。
 *   型式を1つも持っていない車種は、1件も採れない（＝型式を先に埋める必要がある車種）。
 */
final class MallFitmentCollector
{
    /** 型式として扱う形。英字2〜3＋数字2〜3＋任意の英字1（JA44 / MC49 / RN52J / ZR250B） */
    private const FRAME_CODE_SHAPE = '/^[A-Z]{2,3}\d{2,3}[A-Z]?$/';

    public function __construct(
        private readonly ProductSearchService $search,
        private readonly MallFitmentExtractor $extractor,
        private readonly EbayPartClassifier $classifier,
        private readonly ModelFrameYears $frameYears,
    ) {}

    /**
     * 1車種ぶん集める。
     *
     * ★ 検索語は「{車種名} {部品名}」と「{車種名} {メーカー名}」の2本立て。
     *   部品名だけだと、適合を書いているのがプラグ（NGK）にかたよるため
     *   （2026-12-07 の本番 dry-run：625商品で採用19件、ほぼNGKのプラグ）。
     *
     * @param  array<int, string>  $keywords  検索語に足す部品名（既定は config の part_keywords）
     * @param  array<int, string>|null  $makers  検索語に足すメーカー名。
     *                                           null なら config の maker_keywords、空配列ならメーカー名では引かない
     * @return array<string, mixed>
     */
    public function collectModel(
        BikeModel $model,
        bool $apply = false,
        ?int $hits = null,
        array $keywords = [],
        ?array $makers = null,
    ): array {
        $hits = $hits ?? (int) config('mall_fitments.hits', 20);
        $keywords = $keywords !== [] ? $keywords : (array) config('mall_fitments.part_keywords', []);
        $makers = $makers ?? (array) config('mall_fitments.maker_keywords', []);
        $sleep = max(0, (int) config('mall_fitments.request_interval', 2));

        // 部品名とメーカー名を1つの並びにする（どちらも「車種名 + 語」で引くので扱いは同じ）
        $keywords = array_values(array_unique(array_merge(
            array_map('strval', $keywords),
            array_map('strval', $makers),
        )));

        $knownCodes = $this->knownFrameCodes($model);
        $years = $this->classifier->modelYears($model);
        $modelName = trim((string) ($model->display_name ?: $model->name));

        // 型式ごとの販売年（年式の照合に使う）と、画面に出してよい型式（世代）
        $frameYears = $this->frameYears->yearsOf($model);
        $displayCodes = $this->frameYears->displayableCodes($model);

        $dropped = array_fill_keys([
            MallFitmentExtractor::STATUS_NO_DESCRIPTION,
            MallFitmentExtractor::STATUS_NO_HEADING,
            MallFitmentExtractor::STATUS_NO_FRAME_CODE,
            MallFitmentExtractor::STATUS_NEGATED,
            MallFitmentExtractor::STATUS_FITMENT_TABLE,
            MallFitmentExtractor::STATUS_YEAR_MISMATCH,
            MallFitmentExtractor::STATUS_NO_PART_NUMBER,
            MallFitmentExtractor::STATUS_OEM_NUMBER,
        ], 0);

        $result = [
            'model' => $model,
            'model_name' => $modelName,
            'known_codes' => $knownCodes,
            'years' => $years,
            'frame_years' => $frameYears,
            'display_codes' => $displayCodes,
            'queries' => [],
            'products' => 0,
            'dropped' => $dropped,
            'rows' => [],
            'new_rows' => 0,
            'updated_rows' => 0,
            'maker_unknown' => 0,
            'by_maker' => [],
            'errors' => [],
            'applied' => false,
            'note' => null,
        ];

        // ★ 型式を1つも持っていない車種は、その車種の型式が書かれているか確かめられない。
        //   「車種名だけで型式が無いものは採用しない」ので、ここで打ち切る。
        if ($knownCodes === []) {
            $result['note'] = 'この車種は型式を持っていません（bike_models.model_code / model_fitments / model_parts）。'
                .'型式が無いと「その車種の型式が書かれているか」を確かめられないので、集めません。';

            return $result;
        }

        /** @var array<string, array<string, mixed>> $rows キー => 行 */
        $rows = [];
        /** @var array<string, array<string, true>> $shops キー => ショップ名の集合（数を出すためだけに使う） */
        $shops = [];

        foreach (array_values($keywords) as $index => $keyword) {
            $query = trim($modelName.' '.$keyword);
            $result['queries'][] = $query;

            // 説明文つきで引く（楽天 itemCaption / Yahoo! description）
            $products = $this->search->searchProducts($query, $hits, withDescription: true);

            $errors = $this->search->lastErrors();
            if ($errors !== []) {
                foreach ($errors as $mall => $message) {
                    $result['errors'][$mall.' / '.$query] = $message;
                }
            }

            foreach ($products as $product) {
                $result['products']++;

                $verdict = $this->extractor->evaluate(
                    (string) ($product['name'] ?? ''),
                    (string) ($product['description'] ?? ''),
                    (string) ($product['maker'] ?? '') ?: null,
                    $knownCodes,
                    $frameYears,
                );

                if ($verdict['status'] !== MallFitmentExtractor::STATUS_ADOPTED) {
                    $result['dropped'][$verdict['status']] = ($result['dropped'][$verdict['status']] ?? 0) + 1;

                    continue;
                }

                if ($verdict['maker'] === null) {
                    $result['maker_unknown']++;
                }

                $mall = (string) ($product['mall'] ?? '');
                $shop = trim((string) ($product['shop'] ?? ''));
                $normalized = AftermarketFitment::normalize((string) $verdict['part_number']);

                foreach ($verdict['frame_codes'] as $frameCode) {
                    // ★ 行は「品番×型式」で1つ。楽天とYahoo!は分けない（ショップ数は合計する）
                    $key = $normalized.'|'.$frameCode;

                    $rows[$key] ??= [
                        'frame_code' => $frameCode,
                        // モールのジャンル（事実）。パーツマップの部品に対応づけるのに使う
                        'rakuten_genre_id' => null,
                        'yahoo_category_id' => null,
                        'yahoo_category_name' => null,
                        // 画面に出すのはその車種の世代の型式だけ（保存は型式ごとに行う）
                        'displayed' => in_array($frameCode, $displayCodes, true),
                        'maker' => $verdict['maker'],
                        'part_number' => $verdict['part_number'],
                        'part_number_normalized' => $normalized,
                        'jan' => $verdict['jan'],
                        'year_start' => $verdict['year_start'],
                        'year_end' => $verdict['year_end'],
                    ];

                    // 分かったものは足していく（商品によって書いてある・書いていないが混ざる）
                    $rows[$key]['maker'] ??= $verdict['maker'];
                    $rows[$key]['jan'] ??= $verdict['jan'];
                    $rows[$key]['year_start'] ??= $verdict['year_start'];
                    $rows[$key]['year_end'] ??= $verdict['year_end'];

                    // ジャンルはモールごとに持つ（最初に見つかったものを採る）
                    $genreId = trim((string) ($product['genre_id'] ?? ''));
                    if ($genreId !== '' && $mall === 'rakuten') {
                        $rows[$key]['rakuten_genre_id'] ??= $genreId;
                    }
                    if ($genreId !== '' && $mall === 'yahoo') {
                        $rows[$key]['yahoo_category_id'] ??= $genreId;
                        $rows[$key]['yahoo_category_name'] ??= trim((string) ($product['genre_name'] ?? '')) ?: null;
                    }

                    // ショップ名は「数」を出すためだけに使う（保存も返却もしない）。
                    // モールごとに数えてから足す（同じ店名が両モールにあっても別の店として数える）
                    if ($shop !== '' && $mall !== '') {
                        $shops[$key][$mall][$shop] = true;
                    }
                }
            }

            // 外部サイトへの作法として、リクエストのあいだを空ける（最後の1回のあとは待たない）
            if ($sleep > 0 && $index < count($keywords) - 1) {
                sleep($sleep);
            }
        }

        foreach ($rows as $key => $row) {
            $rakuten = count($shops[$key]['rakuten'] ?? []);
            $yahoo = count($shops[$key]['yahoo'] ?? []);

            $rows[$key]['shop_count_rakuten'] = $rakuten;
            $rows[$key]['shop_count_yahoo'] = $yahoo;
            // 「複数ショップ記載」はまとめた後のショップ数で判定するので、合計を持つ
            $rows[$key]['shop_count'] = max(1, $rakuten + $yahoo);
        }

        // メーカー別の採用件数（どのメーカーで歩留まりが出ているかを見る）
        $byMaker = [];
        foreach ($rows as $row) {
            $maker = $row['maker'] ?? '（メーカー名なし）';
            $byMaker[$maker] = ($byMaker[$maker] ?? 0) + 1;
        }
        arsort($byMaker);
        $result['by_maker'] = $byMaker;

        // 根拠のショップ数の多い順 → 品番順（見せる順番を安定させる）
        uasort($rows, fn (array $a, array $b) => [$b['shop_count'], $a['part_number']] <=> [$a['shop_count'], $b['part_number']]);

        $result['rows'] = $rows;
        $result['examples'] = array_slice(array_values($rows), 0, 10);

        if ($apply) {
            $saved = $this->save($model, $rows);
            $result['new_rows'] = $saved['new'];
            $result['updated_rows'] = $saved['updated'];
            $result['applied'] = true;

            // 毎晩N車種ずつ回すための記録（これが無いと同じ車種ばかり見ることになる）
            MallFitmentState::updateOrCreate(
                ['bike_model_id' => $model->id],
                ['last_collected_at' => Carbon::now(), 'last_found_rows' => count($rows)],
            );
        }

        return $result;
    }

    /**
     * その車種の型式（照合に使う、裸の型式）。
     *
     * ★ 出どころは「こちらが既に持っている正解」だけ。
     *   別名表（config/ebay_model_aliases.php）は車種名と型式が混ざっているので使わない
     *   （「CB250R」のような車種名を型式として扱ってしまう）。
     *
     * @return array<int, string>
     */
    public function knownFrameCodes(BikeModel $model): array
    {
        return $this->frameCodesFrom(array_merge(
            [(string) MallSearchLink::normalizeModelCode($model->model_code)],
            ModelFitment::where('bike_model_id', $model->id)->pluck('frame_code')->all(),
            ModelPart::where('bike_model_id', $model->id)->pluck('frame_code')->all(),
        ));
    }

    /**
     * 型式らしき値の並びから、照合に使える裸の型式だけを取り出す。
     *
     * @param  array<int, mixed>  $values
     * @return array<int, string>
     */
    private function frameCodesFrom(array $values): array
    {
        $out = [];

        foreach ($values as $value) {
            // 「2BK-DN11A/8BK-DN12B」→ [DN11A, DN12B]（規制記号を落として分割）
            foreach (FitmentTextExtractor::normalizeFrameCodesForMatching((string) $value) as $code) {
                if (preg_match(self::FRAME_CODE_SHAPE, $code) === 1) {
                    $out[$code] = true;
                }
            }
        }

        return array_keys($out);
    }

    /**
     * 別名表にあるのに型式を1つも持っていない車種（＝集めても確かめられない車種）。
     *
     * ★ 毎晩のスケジュールはこの車種を飛ばす。飛ばしたことが分かるよう、
     *   コマンドが一覧をログに出す（型式を先に埋めるべき車種が見える）。
     *
     * @return Collection<int, BikeModel>
     */
    public function modelsWithoutFrameCode(): Collection
    {
        $slugs = array_keys((array) config('ebay_model_aliases', []));
        if ($slugs === []) {
            return collect();
        }

        $models = BikeModel::with('manufacturer')->whereIn('slug', $slugs)->get();
        $ids = $models->pluck('id');

        // 201車種ぶんを2クエリで読む（1車種ずつ引くと400クエリになる）
        $byModel = [];
        foreach (ModelFitment::whereIn('bike_model_id', $ids)->get(['bike_model_id', 'frame_code']) as $row) {
            $byModel[$row->bike_model_id][] = $row->frame_code;
        }
        foreach (ModelPart::whereIn('bike_model_id', $ids)->get(['bike_model_id', 'frame_code']) as $row) {
            $byModel[$row->bike_model_id][] = $row->frame_code;
        }

        return $models->filter(function (BikeModel $model) use ($byModel): bool {
            $values = array_merge(
                [(string) MallSearchLink::normalizeModelCode($model->model_code)],
                $byModel[$model->id] ?? [],
            );

            return $this->frameCodesFrom($values) === [];
        })->values();
    }

    /**
     * 保存する。
     *
     * ★ shop_count は「取得日時点で何ショップが書いていたか」。ショップ名は持っていないので、
     *   前回の数との合算はできない。最後に数えた値で置き換える（取得日と対で読む）。
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return array{new: int, updated: int}
     */
    private function save(BikeModel $model, array $rows): array
    {
        $now = Carbon::now();
        $new = 0;
        $updated = 0;

        DB::transaction(function () use ($model, $rows, $now, &$new, &$updated) {
            foreach ($rows as $row) {
                $fitment = AftermarketFitment::firstOrNew([
                    'bike_model_id' => $model->id,
                    'part_number_normalized' => $row['part_number_normalized'],
                    'frame_code' => $row['frame_code'],
                ]);

                if ($fitment->exists) {
                    $updated++;
                } else {
                    $new++;
                    $fitment->first_seen_at = $now;
                }

                $fitment->part_number = $row['part_number'];
                $fitment->maker = $row['maker'];
                $fitment->jan = $row['jan'];
                $fitment->year_start = $row['year_start'];
                $fitment->year_end = $row['year_end'];
                $fitment->shop_count = $row['shop_count'];
                $fitment->shop_count_rakuten = $row['shop_count_rakuten'];
                $fitment->shop_count_yahoo = $row['shop_count_yahoo'];
                // ジャンルは取れたときだけ入れる（取れなかったときに消さない）
                $fitment->rakuten_genre_id = $row['rakuten_genre_id'] ?? $fitment->rakuten_genre_id;
                $fitment->yahoo_category_id = $row['yahoo_category_id'] ?? $fitment->yahoo_category_id;
                $fitment->yahoo_category_name = $row['yahoo_category_name'] ?? $fitment->yahoo_category_name;
                $fitment->last_seen_at = $now;
                $fitment->save();
            }
        });

        return ['new' => $new, 'updated' => $updated];
    }

    /**
     * --models を付けないときに回す車種。
     *
     * 別名表（config/ebay_model_aliases.php）にある車種だけを、
     * 一度も見ていない車種が先 → パーツのクリックが多い順 → 掲載台数の多い順 →
     * 長く見ていない順に回す。毎晩N車種ずつで一周する。
     *
     * ★ 型式を1つも持っていない車種は飛ばす（集めても確かめられないので、枠を使わない）。
     *   飛ばした車種は modelsWithoutFrameCode() で一覧にしてログに出す。
     *
     * @return Collection<int, BikeModel>
     */
    public function modelsForRun(?int $limit = null): Collection
    {
        $limit = max(1, $limit ?? (int) config('mall_fitments.models_per_run', 5));

        $slugs = array_keys((array) config('ebay_model_aliases', []));
        if ($slugs === []) {
            return collect();
        }

        $clickSince = Carbon::now()->subDays(30);

        $candidates = BikeModel::query()
            ->with('manufacturer')
            ->whereIn('bike_models.slug', $slugs)
            ->leftJoin('mall_fitment_states', 'mall_fitment_states.bike_model_id', '=', 'bike_models.id')
            // ★ select は withCount より先に（あとから select すると withCount の列が消える）
            ->select('bike_models.*')
            ->withCount([
                'partClicks as recent_click_count' => fn ($q) => $q->where('created_at', '>=', $clickSince),
                'listings as active_listings_count' => fn ($q) => $q->where('is_sold_out', false),
            ])
            ->orderByRaw('mall_fitment_states.last_collected_at IS NULL DESC')
            ->orderByDesc('recent_click_count')
            ->orderByDesc('active_listings_count')
            ->orderByRaw('mall_fitment_states.last_collected_at ASC')
            ->get();

        // 型式を持っている車種だけを、必要な数まで取る
        // （201車種ぜんぶに型式の問い合わせをしないよう、揃ったところで止める）
        $out = collect();
        foreach ($candidates as $model) {
            if ($out->count() >= $limit) {
                break;
            }
            if ($this->knownFrameCodes($model) !== []) {
                $out->push($model);
            }
        }

        return $out;
    }
}
