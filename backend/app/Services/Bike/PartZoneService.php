<?php

declare(strict_types=1);

namespace App\Services\Bike;

use App\Models\BikeModel;
use App\Models\ModelFitment;
use App\Support\MallSearchLink;
use App\Support\TireSize;
use Illuminate\Support\Collection;

/**
 * パーツマップ（部位 → その部位の部品）の表示データを組み立てる。
 *
 * ★ 「適合」と出せるのは model_fitments の verified_at がある行だけ。
 *   推測で適合を作らない。無ければ「未登録」として検索リンクに切り替える。
 * ★ タイヤのスペック列（bike_models.tire_size_front / rear）はスクレイパー由来なので
 *   「適合」にはせず「スペック表記（要確認）」として出す。
 *   同じ部品に verified な fitment（tire_front / tire_rear）があれば、そちらを優先する。
 *
 * 定義元：config/part_zones.php（部位と部品）、config/bike_silhouettes.php（絵と座標）。
 */
final class PartZoneService
{
    public const STATUS_FITMENT = 'fitment';          // 適合（MotoHub確認済み）

    public const STATUS_SPEC = 'spec';                // スペック表記（要確認）

    public const STATUS_UNREGISTERED = 'unregistered'; // 未登録（確認済みデータが無い）

    public const STATUS_SEARCH = 'search';            // 要確認（そもそも確認済みデータを持たない部品）

    /**
     * 車種1台ぶんの部位データ。
     *
     * @return array{
     *     body_type: string,
     *     zones: array<int, array<string, mixed>>,
     *     verified_count: int,
     *     model_code: ?string
     * }
     */
    public function forModel(BikeModel $model): array
    {
        $fitments = $this->verifiedFitments($model);
        $modelName = (string) $model->display_label;
        $modelCode = MallSearchLink::normalizeModelCode($model->model_code);
        // 検索語に使うのはメーカー名（カタカナ）と車種名まで。型式は表示だけに使う
        $maker = (string) ($model->manufacturer->name ?? '');

        $zones = [];
        $verifiedCount = 0;

        foreach (config('part_zones', []) as $key => $zone) {
            $items = [];

            foreach (array_values($zone['items'] ?? []) as $index => $definition) {
                $item = $this->buildItem($definition, $model, $modelName, $maker, $fitments);
                if ($item['status'] === self::STATUS_FITMENT) {
                    $verifiedCount++;
                }
                // 商品リストを取りにいくエンドポイントの引数（部位キー＋並び順）。
                // 検索語をURLに載せないのは、外からの任意語でモールAPIを叩かせないため。
                $item['zone'] = (string) $key;
                $item['index'] = $index;
                // クリック記録・確認待ちリストで使う安定キー（並び順が変わっても同じ部品を指す）
                $item['key'] = (string) ($definition['key'] ?? ($key.'_'.$index));
                $items[] = $item;
            }

            $zones[] = [
                'key' => $key,
                'label' => $zone['label'] ?? $key,
                'items' => $items,
                'verified' => collect($items)->contains(fn (array $i) => $i['status'] === self::STATUS_FITMENT),
            ];
        }

        return [
            'body_type' => $this->bodyType($model),
            'zones' => $zones,
            'verified_count' => $verifiedCount,
            'model_code' => $modelCode,
        ];
    }

    /**
     * 部品1件ぶんのデータ（部位キー＋並び順で指す）。無ければ null。
     * 商品リストのエンドポイントから使う。検索語を作るロジックを1か所に保つため、
     * 表示と同じ経路（forModel）を通している。
     *
     * @return array<string, mixed>|null
     */
    public function item(BikeModel $model, string $zoneKey, int $index): ?array
    {
        foreach ($this->forModel($model)['zones'] as $zone) {
            if ($zone['key'] === $zoneKey) {
                return $zone['items'][$index] ?? null;
            }
        }

        return null;
    }

    /** 側面図のタイプ。未設定・絵が無いタイプは generic。 */
    public function bodyType(BikeModel $model): string
    {
        $type = (string) ($model->body_type ?? '');
        $drawn = config('bike_silhouettes.types', ['generic']);

        return in_array($type, $drawn, true) ? $type : 'generic';
    }

    /** 側面図のホットスポット座標（body_type に対応するもの）。 */
    public function hotspots(string $bodyType): array
    {
        $zones = config('bike_silhouettes.zones', []);

        return $zones[$bodyType] ?? $zones['generic'] ?? [];
    }

    /**
     * 確認済み（verified_at あり）の適合行を task ごとに1件ずつ。
     *
     * @return Collection<string, ModelFitment>
     */
    private function verifiedFitments(BikeModel $model): Collection
    {
        return ModelFitment::verified()
            ->where('bike_model_id', $model->id)
            ->orderBy('id')
            ->get()
            ->groupBy('task')
            ->map(fn (Collection $rows) => $rows->first());
    }

    /**
     * 部品1件ぶんの表示データ。
     *
     * @param  array<string, mixed>  $definition
     * @param  Collection<string, ModelFitment>  $fitments
     * @return array<string, mixed>
     */
    private function buildItem(array $definition, BikeModel $model, string $modelName, string $maker, Collection $fitments): array
    {
        $label = (string) ($definition['label'] ?? '');
        $keyword = (string) ($definition['keyword'] ?? $label);
        $kind = (string) ($definition['kind'] ?? 'search');
        $task = $definition['fitment_task'] ?? null;
        $bikeQuery = MallSearchLink::query($maker, $modelName, $keyword);

        // 0件だったとき用の逃げ道（部品名だけで探す）。検索語が部品名そのものなら出さない。
        // タイヤは spec_keyword（「タイヤ」）のほうが当たるので、あればそちらを使う。
        $fallbackQuery = MallSearchLink::keywordOnly((string) ($definition['spec_keyword'] ?? $keyword));
        $fallback = fn (string $query) => $query === $fallbackQuery
            ? null
            : ['query' => $fallbackQuery, 'links' => MallSearchLink::all($fallbackQuery)];

        // 規格（型番・サイズ・粘度）と、そこから決まる検索語。
        // $spec: ['value' => 画面に出す規格, 'query' => 検索語, 'name_query' => 製品名での検索, 'require' => 追加の必須語]
        $spec = $this->specFor($definition, $model, $fitments, $bikeQuery);
        $query = $spec['query'];

        $base = [
            'label' => $label,
            'value' => $spec['value'],
            // ★ value のうち「品番として扱えるもの」だけ。品番ページ（/parts/number/{品番}）への
            //   リンクに使う。オイルの粘度（10W-30）やタイヤサイズ（100/90-10）は品番ではないので
            //   ここには入らない（入れると品番ページが404になる）。
            'value_code' => $spec['code'] ?? null,
            'query' => $query,
            // 推奨品の製品名があれば、その名前での検索を先頭に出す
            'name_query' => $spec['name_query'],
            'links' => MallSearchLink::all($query),
            'fallback' => $fallback($query),
            'highlights' => $this->highlights($spec['value']),
            // 商品リストの見出しは「規格があるか」で決める
            'list_label' => $spec['value'] !== '' ? 'この規格の商品' : '検索結果',
            'exclude' => array_values(array_merge(
                config('part_search.common_exclude', []),
                $definition['exclude'] ?? [],
            )),
            // require はどれか1つ、require_all はすべて含むこと（型番・タイヤサイズ）
            'require' => array_values($definition['require'] ?? []),
            'require_all' => $spec['require'],
            'prefer' => array_values($definition['prefer'] ?? []),
        ];

        // 1) 確認済みの適合（規格の行）。「適合（MotoHub確認済み）」はここだけ。
        if ($spec['source'] === 'fitment') {
            return [
                ...$base,
                'status' => self::STATUS_FITMENT,
                'badge' => '適合（MotoHub確認済み）',
                'note' => $spec['note'],
            ];
        }

        // 2) スペック列（タイヤサイズ）。MotoHubが確認した適合ではないので「要確認」扱い。
        if ($spec['source'] === 'spec') {
            return [
                ...$base,
                'status' => self::STATUS_SPEC,
                'badge' => 'スペック表記（要確認）',
                'note' => 'メーカー公表スペックの表記です。実車のサイズをご確認ください。',
            ];
        }

        // 3) 適合データを持つはずだが未登録／4) そもそも確認済みデータを持たない部品。
        return [
            ...$base,
            'status' => $task !== null ? self::STATUS_UNREGISTERED : self::STATUS_SEARCH,
            'badge' => $task !== null ? '未登録' : '要確認',
            'note' => null,
        ];
    }

    /**
     * 規格（型番・サイズ・粘度）と検索語を決める。
     *
     * 検索語の作り方は config/part_zones.php の 'query'：
     *   number … 型番だけ（プラグ・バッテリー）
     *   size   … 「サイズ タイヤ」
     *   oil    … 「粘度 JASO規格 エンジンオイル 4サイクル」
     *   bike   … 「メーカー名 車種名 部品名」
     * 規格のデータが無ければ bike に落ちる。
     *
     * @param  array<string, mixed>  $definition
     * @param  Collection<string, ModelFitment>  $fitments
     * @return array{source: string, value: string, query: string, name_query: ?string, note: ?string, require: array<int, string>}
     */
    private function specFor(array $definition, BikeModel $model, Collection $fitments, string $bikeQuery): array
    {
        $none = ['source' => 'search', 'value' => '', 'query' => $bikeQuery, 'name_query' => null, 'note' => null, 'require' => []];

        $queryKind = (string) ($definition['query'] ?? 'bike');
        $task = $definition['fitment_task'] ?? null;

        // 確認済みの適合があれば最優先（spec 指定の部品でも fitment を優先する）
        if ($task !== null && $fitments->has($task)) {
            $fitment = $fitments->get($task);
            $value = $this->fitmentValue($fitment);
            $note = $this->fitmentNote($fitment);

            if ($value !== '') {
                return match ($queryKind) {
                    // 型番そのもので探す。型番は必須語にもする
                    // ★ この行の値だけが「品番」。code に入れて品番ページへのリンクに使う
                    'number' => [
                        'source' => 'fitment', 'value' => $value, 'query' => $value,
                        'name_query' => null, 'note' => $note, 'require' => [$value],
                        'code' => $value,
                    ],
                    // オイルは粘度・JASO で探し、推奨品の製品名での検索を先頭に出す
                    'oil' => [
                        'source' => 'fitment', 'value' => $value, 'query' => $this->oilQuery($fitment, $value),
                        'name_query' => $this->productName($value), 'note' => $note, 'require' => [],
                    ],
                    // タイヤの適合（製品名＋サイズ）は、そのまま探すのがいちばん当たる
                    default => [
                        'source' => 'fitment', 'value' => $value, 'query' => $value,
                        'name_query' => null, 'note' => $note, 'require' => [],
                    ],
                };
            }

            // 値が無い適合は「規格」として扱わない（バッジも付けない）
            return $none;
        }

        // スペック列（タイヤサイズ）。検索は「サイズ＋タイヤ」だけ（車種名を入れると0件になりやすい）
        if ($queryKind === 'size' && ! empty($definition['spec'])) {
            $raw = $model->{$definition['spec']} ?? null;
            $size = $this->searchableTireSize(is_string($raw) ? $raw : null);

            if ($size !== null) {
                return [
                    'source' => 'spec',
                    'value' => $size,
                    'query' => trim($size.' '.($definition['spec_keyword'] ?? 'タイヤ')),
                    'name_query' => null,
                    'note' => null,
                    // 「90/100」のようにサイズの数字が入っていない商品は落とす
                    'require' => [$this->tireSizeHead($size)],
                ];
            }
        }

        return $none;
    }

    /**
     * エンジンオイルの検索語。「10W-40 MA エンジンオイル 4サイクル」。
     * 粘度が分からなければ「JASO MA エンジンオイル 4サイクル」。
     */
    private function oilQuery(ModelFitment $fitment, string $value): string
    {
        $spec = is_array($fitment->spec) ? $fitment->spec : [];
        $jaso = trim((string) ($spec['jaso'] ?? ''));

        // 粘度は推奨品の表記から拾う（例「ECSTAR R9000 (10W-40 MA2)」→ 10W-40）
        $viscosity = preg_match('/(\d{1,2}w-?\d{2})/i', $value, $m) === 1 ? strtoupper($m[1]) : '';

        $head = $viscosity !== ''
            ? trim($viscosity.' '.$jaso)
            : ($jaso !== '' ? 'JASO '.$jaso : '');

        return trim($head.' エンジンオイル 4サイクル');
    }

    /**
     * 推奨品の製品名（この名前での検索を先頭に出す）。
     * 「要確認(…)」のような注記や、括弧の中身は検索語にしない。製品名が取れなければ null。
     */
    private function productName(string $value): ?string
    {
        if (str_starts_with($value, '要確認')) {
            return null;
        }

        // 「ECSTAR R9000 (10W-40 MA2)」→「ECSTAR R9000」
        $name = trim((string) preg_replace('/[（(][^）)]*[）)]/u', '', $value));

        return mb_strlen($name) >= 3 ? $name : null;
    }

    /**
     * 検索に使えるタイヤサイズ。TireSize::normalize の結果から
     * サイズ本体だけを取り出す（「2.75-21 4PR」→「2.75-21」）。
     * 解釈できない表記は null（でたらめな語で検索しない）。
     */
    private function searchableTireSize(?string $raw): ?string
    {
        $normalized = TireSize::normalize($raw);
        if ($normalized === null) {
            return null;
        }

        // メトリック（90/100-18 / 120/60ZR17）
        if (preg_match('#^(\d{2,3}/\d{2,3}(?:[A-Z]{1,2}|-)\d{1,2})#', $normalized, $m) === 1) {
            return $m[1];
        }

        // インチ（2.75-21）
        if (preg_match('/^(\d\.\d{2}-\d{1,2})/', $normalized, $m) === 1) {
            return $m[1];
        }

        // アルファニューメリック（MT90B16）
        if (preg_match('/^(M[A-Z]\d{2}-?B?\d{1,2})/', $normalized, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * サイズの頭（「90/100-18」→「90/100」、「120/60ZR17」→「120/60」、「2.75-21」→「2.75」）。必須語に使う。
     * 頭だけでは短すぎる表記（MT90B16 等）はサイズ全体を必須語にする。
     */
    private function tireSizeHead(string $size): string
    {
        $head = (string) preg_split('#[A-Z-]#', $size, 2)[0];

        return mb_strlen($head) >= 3 ? $head : $size;
    }

    /**
     * 商品名の中で目立たせる語（品番・タイヤサイズ）。
     * 「TT100GP 90/100-18」のように複数の語を持つ値は語ごとに分ける。
     * 2文字以下は誤爆するので対象にしない。
     *
     * @return array<int, string>
     */
    private function highlights(string $value): array
    {
        $tokens = preg_split('/[\s\x{3000}]+/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // 「(10W-40」のような括弧つきの断片は、そのままでは商品名に一致しないので括弧を落とす
        $tokens = array_map(fn (string $t) => trim((string) preg_replace('/[（）()]/u', '', $t)), $tokens);

        return array_values(array_filter($tokens, fn (string $t) => mb_strlen($t) >= 3));
    }

    /** 表示する値。task ごとに意味が違う（型番・規格型番・製品名）。 */
    private function fitmentValue(ModelFitment $fitment): string
    {
        return trim((string) ($fitment->recommended_part_no ?? ''));
    }

    /** 値だけでは足りない補足（オイルの交換量など）。無ければ null。 */
    private function fitmentNote(ModelFitment $fitment): ?string
    {
        $spec = is_array($fitment->spec) ? $fitment->spec : [];

        $parts = array_filter([
            $spec['capacity_change'] ?? null ? '交換量 '.$spec['capacity_change'] : null,
            $spec['jaso'] ?? null ? 'JASO '.$spec['jaso'] : null,
            $spec['capacity'] ?? null ? '容量 '.$spec['capacity'] : null,
            $spec['voltage'] ?? null ? $spec['voltage'] : null,
            $spec['heat'] ?? null ? '熱価 '.$spec['heat'] : null,
        ]);

        return $parts === [] ? null : implode('／', $parts);
    }
}
