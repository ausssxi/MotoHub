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
        $modelName = (string) ($model->display_name ?: $model->name);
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

        // 0件だったとき用の逃げ道（部品名だけで探す）。検索語が部品名そのものなら出さない。
        // タイヤは spec_keyword（「タイヤ」）のほうが当たるので、あればそちらを使う。
        $fallbackQuery = MallSearchLink::keywordOnly((string) ($definition['spec_keyword'] ?? $keyword));
        $fallback = fn (string $query) => $query === $fallbackQuery
            ? null
            : ['query' => $fallbackQuery, 'links' => MallSearchLink::all($fallbackQuery)];

        // 1) 確認済みの適合があれば最優先（spec 指定の部品でも fitment を優先する）。
        //    バッテリー・プラグなどは「型番だけ」で検索するのがいちばん当たる。
        if ($task !== null && $fitments->has($task)) {
            $fitment = $fitments->get($task);
            $value = $this->fitmentValue($fitment);
            $query = $value !== '' ? $value : MallSearchLink::query($maker, $modelName, $keyword);

            return [
                'label' => $label,
                'status' => self::STATUS_FITMENT,
                'badge' => '適合',
                'list_label' => '適合（MotoHub確認済み）',
                'value' => $value,
                'note' => $this->fitmentNote($fitment),
                'query' => $query,
                'links' => MallSearchLink::all($query),
                'fallback' => $fallback($query),
                'highlights' => $this->highlights($value),
            ];
        }

        // 2) スペック列（タイヤサイズ）。MotoHubが確認した適合ではないので「要確認」扱い。
        //    検索は「サイズ＋タイヤ」だけ（車種名を入れると0件になりやすい）。
        if ($kind === 'spec' && ! empty($definition['spec'])) {
            $raw = $model->{$definition['spec']} ?? null;
            $normalized = TireSize::normalize(is_string($raw) ? $raw : null);

            if ($normalized !== null) {
                $query = trim($normalized.' '.($definition['spec_keyword'] ?? $keyword));

                return [
                    'label' => $label,
                    'status' => self::STATUS_SPEC,
                    'badge' => 'スペック表記（要確認）',
                    'list_label' => 'スペック表記のサイズで検索',
                    'value' => $normalized,
                    'note' => 'メーカー公表スペックの表記です。実車のサイズをご確認ください。',
                    'query' => $query,
                    'links' => MallSearchLink::all($query),
                    'fallback' => $fallback($query),
                    'highlights' => $this->highlights($normalized),
                ];
            }
        }

        // 3) 適合データを持つはずだが未登録／4) そもそも確認済みデータを持たない部品。
        //    どちらも「メーカー名 車種名 部品名」で探す（型式は入れない）。
        $query = MallSearchLink::query($maker, $modelName, $keyword);

        return [
            'label' => $label,
            'status' => $task !== null ? self::STATUS_UNREGISTERED : self::STATUS_SEARCH,
            'badge' => $task !== null ? '未登録' : '要確認',
            'list_label' => '検索結果（適合は商品ページで確認してください）',
            'value' => '',
            'note' => null,
            'query' => $query,
            'links' => MallSearchLink::all($query),
            'fallback' => $fallback($query),
            'highlights' => [],
        ];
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
