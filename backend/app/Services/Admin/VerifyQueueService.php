<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\BikeModel;
use App\Models\ModelFitment;
use App\Models\PartClick;
use App\Models\VerifyQueueState;
use App\Support\TireSize;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 確認待ちリスト（管理画面）。
 *
 * スペック表記はあるが、まだ確認していない車種を、確認すると効く順に並べる。
 *   1. 直近30日の部品クリック数
 *   2. 販売中の掲載台数
 *   3. 車種名
 *
 * ★ 「適合」になるのは、この画面で確認ボタンを押したものだけ。推測では作らない。
 * ★ 確認には出典を2つと確認日を必ず残す（既存の model_fitments の方針どおり）。
 * ★ スクレイプ元（bike_models.tire_size_*）は書き換えない。直したサイズは適合行に入れる。
 */
final class VerifyQueueService
{
    /** 「あとで」で下に回す日数 */
    public const SNOOZE_DAYS = 7;

    /** 確認待ちリストから作った行の目印（今日の件数を数えるのに使う） */
    public const NOTE_MARK = '確認待ちリストで確認';

    private const CLICK_DAYS = 30;

    /**
     * 画面1枚ぶん（並べた候補＋進み具合）。
     *
     * $search を渡すと車種名・型式で絞り込む。絞り込んでも「残り」「対象」は
     * 全体の数のまま（進み具合が検索語で動かないように）。
     *
     * @return array{rows: array<int, array<string, mixed>>, matched: int, remaining: int, done: int, total: int, today: int}
     */
    public function build(string $partType, int $limit = 30, string $search = '', bool $onlyMakerSpec = false): array
    {
        $rows = $this->sortedRows($partType, $search, $onlyMakerSpec);
        $total = $this->targetCount($partType);
        // ★ 残り件数は「画面に出す数」ではなく、確認待ちの全件。
        //   取ってきた行を数えるだけだと、表示件数や検索語で頭打ちになって
        //   「確認済み」が実際より多く見える（確認していないものを確認済みに見せない）。
        $remaining = $this->remainingCount($partType);

        return [
            'rows' => array_slice($rows, 0, $limit),
            'matched' => count($rows),
            'remaining' => $remaining,
            'done' => max(0, $total - $remaining),
            'total' => $total,
            'today' => $this->todayCount($partType),
        ];
    }

    /**
     * 確認待ちの車種を並び順に、上から $limit 件。
     *
     * @return array<int, array<string, mixed>>
     */
    public function candidates(string $partType, int $limit = 30, string $search = '', bool $onlyMakerSpec = false): array
    {
        return array_slice($this->sortedRows($partType, $search, $onlyMakerSpec), 0, $limit);
    }

    /** 確認待ちの車種数（検索語では動かない）。 */
    public function remainingCount(string $partType): int
    {
        return $this->pendingQuery($partType)->count();
    }

    /**
     * 確認待ちの車種を並び順にすべて返す。
     *
     * @return array<int, array<string, mixed>>
     */
    private function sortedRows(string $partType, string $search = '', bool $onlyMakerSpec = false): array
    {
        $config = $this->config($partType);
        $targets = $config['targets'];
        $today = Carbon::today();

        $tasks = collect($targets)->pluck('task')->all();

        $models = $this->pendingQuery($partType)
            // 適合はまとめて読む（車種ごとに引くとN+1になる）
            ->with(['manufacturer', 'fitments' => fn ($q) => $q->whereNotNull('verified_at')->whereIn('task', $tasks)])
            ->when(trim($search) !== '', fn ($q) => $this->applySearch($q, trim($search)))
            ->when($onlyMakerSpec, fn ($q) => $this->applyMakerSpecOnly($q))
            ->withCount([
                'listings as active_listings_count' => fn ($q) => $q->where('is_sold_out', false),
            ])
            ->get();

        if ($models->isEmpty()) {
            return [];
        }

        $clicks = $this->clickCounts($config['click_part_keys'] ?? [], $models->pluck('id')->all());
        $states = VerifyQueueState::query()
            ->where('part_type', $partType)
            ->whereIn('bike_model_id', $models->pluck('id'))
            ->get()
            ->keyBy('bike_model_id');

        $rows = $models->map(function (BikeModel $model) use ($targets, $clicks, $states, $today, $config) {
            $state = $states->get($model->id);
            $snoozed = $state?->snoozed_until !== null && $state->snoozed_until->greaterThan($today);

            // ★ 返すのは素の配列だけ（Livewire の画面に持たせるのでモデルは入れない）
            return [
                'id' => (int) $model->id,
                'name' => trim(($model->manufacturer->name ?? '').' '.($model->display_name ?: $model->name)),
                'year' => $model->release_year ? (string) $model->release_year : '',
                'model_code' => (string) ($model->model_code ?? ''),
                'url' => route('bikes.model_parts', [$model->manufacturer->slug, $model->slug]),
                'search_url' => $this->searchUrl($model, $config['search_suffix'] ?? ''),
                'maker_spec' => $this->makerSpecLink($model),
                'listings' => (int) $model->active_listings_count,
                'clicks' => (int) ($clicks[$model->id] ?? 0),
                'snoozed_until' => $snoozed ? $state->snoozed_until->format('Y/m/d') : null,
                'targets' => $this->targetRows($model, $targets),
            ];
        })
            // 確認するところが1つも無い行（スペックが空など）は出さない
            ->filter(fn (array $row) => collect($row['targets'])->contains(fn (array $t) => $t['needed']))
            ->sortBy([
                // 「あとで」は下へ
                fn (array $a, array $b) => ($a['snoozed_until'] !== null ? 1 : 0) <=> ($b['snoozed_until'] !== null ? 1 : 0),
                fn (array $a, array $b) => $b['clicks'] <=> $a['clicks'],
                fn (array $a, array $b) => $b['listings'] <=> $a['listings'],
                fn (array $a, array $b) => strcmp($a['name'], $b['name']),
            ])
            ->values()
            ->all();

        return $rows;
    }

    /** 対象の車種数（スペック表記があり、対象外にしていない車種）。 */
    public function targetCount(string $partType): int
    {
        $targets = $this->config($partType)['targets'];

        // ★ 分母も「リストに出せる車種」で数える（残りと同じ母数にしないと進み具合がずれる）
        return $this->linkable()
            ->where(function ($q) use ($targets) {
                foreach ($targets as $target) {
                    $q->orWhere(fn ($sub) => $sub->whereNotNull($target['spec'])->where($target['spec'], '<>', ''));
                }
            })
            ->whereDoesntHave('verifyQueueStates', fn ($q) => $q->where('part_type', $partType)->whereNotNull('excluded_at'))
            ->count();
    }

    /** 部位ごとの対象数（前・後それぞれ何車種が未確認か）。 */
    public function targetBreakdown(string $partType): array
    {
        $out = [];
        foreach ($this->config($partType)['targets'] as $key => $target) {
            $out[$key] = [
                'label' => $target['label'],
                'total' => $this->linkable()->whereNotNull($target['spec'])->where($target['spec'], '<>', '')->count(),
                'remaining' => $this->linkable()->whereNotNull($target['spec'])->where($target['spec'], '<>', '')
                    ->whereDoesntHave('fitments', fn ($f) => $f->where('task', $target['task'])->whereNotNull('verified_at'))
                    ->whereDoesntHave('verifyQueueStates', fn ($q) => $q->where('part_type', $partType)->whereNotNull('excluded_at'))
                    ->count(),
            ];
        }

        return $out;
    }

    /** 今日この画面で確認した車種数。 */
    public function todayCount(string $partType): int
    {
        $tasks = collect($this->config($partType)['targets'])->pluck('task')->all();

        return ModelFitment::query()
            ->whereIn('task', $tasks)
            ->whereDate('verified_at', Carbon::today())
            ->where('note_internal', 'like', '%'.self::NOTE_MARK.'%')
            ->distinct()
            ->count('bike_model_id');
    }

    /**
     * 確認OK。選んだ部位ぶんの適合行を作る。
     *
     * @param  array<string, string>  $sizes  ['front' => '90/100-18', ...] 空なら作らない
     * @param  array{0: array{name: string, url: ?string}, 1: array{name: string, url: ?string}}  $sources
     * @return int 作った行数
     *
     * @throws \InvalidArgumentException 出典が2つ無い／1つも選んでいないとき
     */
    public function confirm(BikeModel $model, string $partType, array $sizes, array $sources): int
    {
        $config = $this->config($partType);

        $sizes = array_filter($sizes, fn ($v) => trim((string) $v) !== '');
        if ($sizes === []) {
            throw new \InvalidArgumentException('確認する部位を1つ以上選んでください。');
        }

        $sources = array_values(array_filter($sources, function ($s) {
            return trim((string) ($s['name'] ?? '')) !== '' || trim((string) ($s['url'] ?? '')) !== '';
        }));
        if (count($sources) < 2) {
            throw new \InvalidArgumentException('出典を2つ入力してください（URL か「取扱説明書 p.xx」など）。');
        }

        $today = Carbon::today();

        return DB::transaction(function () use ($model, $config, $sizes, $sources, $today) {
            $created = 0;

            foreach ($config['targets'] as $key => $target) {
                if (! isset($sizes[$key])) {
                    continue;
                }

                ModelFitment::updateOrCreate(
                    ['bike_model_id' => $model->id, 'task' => $target['task'], 'frame_code' => '', 'year_range' => ''],
                    [
                        'recommended_part_no' => trim((string) $sizes[$key]),
                        'source_1_name' => trim((string) ($sources[0]['name'] ?? '')) ?: '出典1',
                        'source_1_url' => trim((string) ($sources[0]['url'] ?? '')) ?: null,
                        'source_2_name' => trim((string) ($sources[1]['name'] ?? '')) ?: '出典2',
                        'source_2_url' => trim((string) ($sources[1]['url'] ?? '')) ?: null,
                        'verified_at' => $today,
                        'note_internal' => self::NOTE_MARK.'（'.$today->format('Y/m/d').'）',
                    ]
                );
                $created++;
            }

            // 確認が済んだら「あとで」は消す
            VerifyQueueState::where('bike_model_id', $model->id)->where('part_type', $config['key'])->delete();

            return $created;
        });
    }

    /** 「あとで」。7日間リストの下に回す。 */
    public function snooze(BikeModel $model, string $partType): void
    {
        $this->config($partType);

        VerifyQueueState::updateOrCreate(
            ['bike_model_id' => $model->id, 'part_type' => $partType],
            ['snoozed_until' => Carbon::today()->addDays(self::SNOOZE_DAYS), 'excluded_at' => null, 'exclude_reason' => null],
        );
    }

    /** 「対象外」。年式違いが混ざっている等で確認できない車種をリストから外す。 */
    public function exclude(BikeModel $model, string $partType, string $reason): void
    {
        $this->config($partType);

        VerifyQueueState::updateOrCreate(
            ['bike_model_id' => $model->id, 'part_type' => $partType],
            ['excluded_at' => now(), 'exclude_reason' => trim($reason), 'snoozed_until' => null],
        );
    }

    /**
     * 確認待ちの車種（＝リストに出す母集団）。一覧と件数で同じ条件を使うために1か所に置く。
     */
    private function pendingQuery(string $partType): \Illuminate\Database\Eloquent\Builder
    {
        $targets = $this->config($partType)['targets'];

        return $this->linkable()
            // スペック表記がどれか1つでもある
            ->where(function ($q) use ($targets) {
                foreach ($targets as $target) {
                    $q->orWhere(fn ($sub) => $sub->whereNotNull($target['spec'])->where($target['spec'], '<>', ''));
                }
            })
            // 全部のスペックに確認済みの適合が付いている車種は出さない
            ->where(function ($q) use ($targets) {
                foreach ($targets as $target) {
                    $q->orWhere(function ($sub) use ($target) {
                        $sub->whereNotNull($target['spec'])->where($target['spec'], '<>', '')
                            ->whereDoesntHave('fitments', fn ($f) => $f->where('task', $target['task'])->whereNotNull('verified_at'));
                    });
                }
            })
            // 「対象外」は出さない
            ->whereDoesntHave('verifyQueueStates', fn ($q) => $q->where('part_type', $partType)->whereNotNull('excluded_at'));
    }

    /**
     * 車種名・型式での絞り込み。メーカー名でも引ける（「ホンダ カブ」のように空白区切りでAND）。
     */
    private function applySearch(\Illuminate\Database\Eloquent\Builder $query, string $search): \Illuminate\Database\Eloquent\Builder
    {
        $words = preg_split('/[\s\x{3000}]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach (array_slice($words, 0, 5) as $word) {
            // LIKE のワイルドカードは打ち消す（検索語に % を入れても全件にならないように）
            $like = '%'.addcslashes($word, '%_\\').'%';

            $query->where(function ($q) use ($like) {
                $q->where('display_name', 'like', $like)
                    ->orWhere('name', 'like', $like)
                    ->orWhere('model_code', 'like', $like)
                    ->orWhere('slug', 'like', $like)
                    ->orWhereHas('manufacturer', fn ($m) => $m->where('name', 'like', $like));
            });
        }

        return $query;
    }

    /**
     * メーカー公式の諸元ページへのリンクを出せる車種だけ
     * （config/maker_spec_links.php の対応表に載っている車種。今はホンダだけ）。
     */
    private function applyMakerSpecOnly(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        $pairs = [];
        foreach (config('maker_spec_links', []) as $makerSlug => $maker) {
            $slugs = array_keys($maker['codes'] ?? []);
            if ($slugs !== []) {
                $pairs[(string) $makerSlug] = $slugs;
            }
        }

        // 対応表が空なら0件にする（条件なしで全件が通ってしまわないように）
        if ($pairs === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($q) use ($pairs) {
            foreach ($pairs as $makerSlug => $slugs) {
                $q->orWhere(fn ($sub) => $sub->whereIn('slug', $slugs)
                    ->whereHas('manufacturer', fn ($m) => $m->where('slug', $makerSlug)));
            }
        });
    }

    /**
     * リストに出せる車種だけ（パーツマップのURLを作れる＝slug がある）。
     * 残り・対象・部位ごとの件数を、同じ母数で数えるために1か所に置く。
     */
    private function linkable(): \Illuminate\Database\Eloquent\Builder
    {
        return BikeModel::query()
            ->whereNotNull('slug')->where('slug', '<>', '')
            ->whereHas('manufacturer', fn ($q) => $q->whereNotNull('slug')->where('slug', '<>', ''));
    }

    /**
     * 部位ごとの行（スペック表記・正規化後・確認が要るか）。
     *
     * @param  array<string, array<string, string>>  $targets
     * @return array<string, array<string, mixed>>
     */
    private function targetRows(BikeModel $model, array $targets): array
    {
        // 読み込み済みの適合（確認済みのみ）から引く。追加のクエリは出さない
        $verified = $model->relationLoaded('fitments')
            ? $model->fitments->pluck('recommended_part_no', 'task')
            : ModelFitment::verified()->where('bike_model_id', $model->id)->pluck('recommended_part_no', 'task');

        $rows = [];
        foreach ($targets as $key => $target) {
            $raw = trim((string) ($model->{$target['spec']} ?? ''));
            $rows[$key] = [
                'label' => $target['label'],
                'task' => $target['task'],
                'raw' => $raw,
                'normalized' => TireSize::normalize($raw),
                'verified' => $verified[$target['task']] ?? null,
                'needed' => $raw !== '' && ! isset($verified[$target['task']]),
            ];
        }

        return $rows;
    }

    /**
     * 直近30日のクリック数（車種ごと）。
     *
     * @param  array<int, string>  $partKeys
     * @param  array<int, int>  $modelIds
     * @return array<int, int>
     */
    private function clickCounts(array $partKeys, array $modelIds): array
    {
        if ($partKeys === [] || $modelIds === []) {
            return [];
        }

        return PartClick::query()
            ->whereIn('bike_model_id', $modelIds)
            ->whereIn('part_key', $partKeys)
            ->where('created_at', '>=', Carbon::now()->subDays(self::CLICK_DAYS))
            ->selectRaw('bike_model_id, COUNT(*) as c')
            ->groupBy('bike_model_id')
            ->pluck('c', 'bike_model_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * メーカー公式の諸元ページへの候補リンク（config/maker_spec_links.php に載っている車種だけ）。
     *
     * ★ リンクを出すだけで、中身は取りに行かない（HTTPアクセスはしない）。
     * ★ 対応表に無い車種は null。画面は今までどおり検索リンクだけになる。
     * ★ PDFは置き場所が車種ごとに違ってリンク切れになるので、諸元ページ（/{code}/spec/）を出す。
     *
     * @return array{label: string, url: string}|null
     */
    private function makerSpecLink(BikeModel $model): ?array
    {
        $maker = config('maker_spec_links.'.($model->manufacturer->slug ?? ''));
        if (! is_array($maker)) {
            return null;
        }

        $code = $maker['codes'][(string) $model->slug] ?? null;
        if ($code === null) {
            return null;
        }

        return [
            'label' => (string) ($maker['label'] ?? 'メーカー公式の諸元'),
            'url' => str_replace('{code}', rawurlencode((string) $code), (string) $maker['url']),
        ];
    }

    /** メーカー公式の諸元表を探すGoogle検索リンク（リンクを出すだけ。中身は取りに行かない）。 */
    private function searchUrl(BikeModel $model, string $suffix): string
    {
        $query = trim(implode(' ', array_filter([
            $model->manufacturer->name ?? '',
            $model->display_name ?: $model->name,
            $suffix,
        ])));

        return 'https://www.google.com/search?q='.urlencode($query);
    }

    /**
     * @return array<string, mixed>
     */
    private function config(string $partType): array
    {
        $config = config('verify_queue.'.$partType);
        if (! is_array($config)) {
            throw new \InvalidArgumentException('確認待ちリストに無い部品です: '.$partType);
        }

        return $config + ['key' => $partType];
    }
}
