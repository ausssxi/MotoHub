<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use Illuminate\Console\Command;

/**
 * 車種の別名表（config/ebay_model_aliases.php）を作る。
 *
 *   php artisan parts:ebay-aliases --limit=200          … 中身を見るだけ
 *   php artisan parts:ebay-aliases --limit=200 --write  … configに書き出す
 *
 * ★ 別名はDBにある事実だけから作る（推測で車名を足さない）：
 *     - slug（英字）          super-cub-110 →「Super Cub 110」
 *     - name / display_name   英数字で書けていれば そのまま（YZF-R25 など）
 *     - model_code の型式     ホンダ・8BJ-JA59 → 「JA59」
 *   よく使われる略称（C110 など）は、人が config に手で足す。
 *   ★ 書き出すときは、手で足した行を消さないよう、既存のconfigに無い車種だけを足す。
 */
final class EbayBuildAliases extends Command
{
    protected $signature = 'parts:ebay-aliases
        {--limit=200 : 掲載台数の多い順に何車種ぶん作るか}
        {--write : config/ebay_model_aliases.php に書き出す}
        {--prune : 既存の別名から「別世代の型式」を外す（bike_models.model_code と違う型式）}
        {--show=20 : 画面に出す車種数}';

    protected $description = '車種の別名表を作る（eBayの出品がその車種のものか判断するため）';

    /** 車名として扱わない slug（「その他」など） */
    private const SKIP_SLUGS = ['other', 'others', 'etc', 'unknown'];

    /**
     * 範囲が広すぎて外す略称。
     * 「C110」「C50」はカブ系全体（年式・排気量違い）に当たってしまう。
     */
    private const TOO_BROAD = [
        'super-cub-110' => ['C110'],
        'super-cub-50' => ['C50'],
    ];

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $models = BikeModel::query()
            ->with('manufacturer')
            ->whereNotNull('slug')->where('slug', '<>', '')
            ->whereNotIn('slug', self::SKIP_SLUGS)
            ->whereHas('manufacturer', fn ($q) => $q->whereNotNull('slug')->where('slug', '<>', ''))
            ->withCount(['listings as active_listings_count' => fn ($q) => $q->where('is_sold_out', false)])
            ->orderByDesc('active_listings_count')
            ->limit($limit)
            ->get();

        $existing = (array) config('ebay_model_aliases', []);
        $built = [];
        $kept = 0;

        foreach ($models as $model) {
            if (isset($existing[$model->slug])) {
                // 手で直したものは触らない
                $built[$model->slug] = $existing[$model->slug];
                $kept++;

                continue;
            }

            $aliases = $this->aliasesFor($model);
            if ($aliases !== []) {
                $built[$model->slug] = $aliases;
            }
        }

        // 対象から外れた車種も、configに残っていれば消さない
        foreach ($existing as $slug => $aliases) {
            $built[$slug] ??= $aliases;
        }

        if ($this->option('prune')) {
            $built = $this->pruneOtherGenerations($built);
        }

        $this->info('別名を作った車種: '.count($built).'（うち既存のまま '.$kept.'）');

        $show = max(0, (int) $this->option('show'));
        foreach (array_slice($models->all(), 0, $show) as $model) {
            $entry = $built[$model->slug] ?? [];
            $aliases = $entry['aliases'] ?? $entry;
            $this->line(str_pad((string) $model->slug, 24).' 掲載'.str_pad((string) $model->active_listings_count, 5, ' ', STR_PAD_LEFT)
                .'  '.($aliases === [] ? '（別名なし＝収集しない）' : implode(' / ', $aliases)));
        }

        if (! $this->option('write')) {
            $this->newLine();
            $this->warn('書き出していません。実際に書くには --write を付けてください。');

            return self::SUCCESS;
        }

        file_put_contents(config_path('ebay_model_aliases.php'), $this->render($built));
        $this->info('config/ebay_model_aliases.php に書き出しました。');

        return self::SUCCESS;
    }

    /**
     * 1車種ぶんの別名。DBにある事実だけから作る。
     *
     * @return array<int, string>
     */
    public function aliasesFor(BikeModel $model): array
    {
        $aliases = [];

        // ★ 英数字で書けている車種名を先に見る（YZF−R25 → YZF-R25）。
        //   slug から起こすと「Yzf R25」のような表記になるので、正しい綴りを優先する
        foreach ([(string) $model->display_name, (string) $model->name] as $name) {
            $name = $this->ascii($name);
            if ($this->usable($name)) {
                $aliases[] = $name;
            }
        }

        // slug（super-cub-110 → Super Cub 110）
        $fromSlug = $this->titleCase(str_replace('-', ' ', (string) $model->slug));
        if ($this->usable($fromSlug)) {
            $aliases[] = $fromSlug;
        }

        // 型式（ホンダ・8BJ-JA59 → JA59）
        $frame = $this->frameCode((string) $model->model_code);
        if ($frame !== null) {
            $aliases[] = $frame;
        }

        // 同じ意味の重複を落とす（大文字小文字・記号の違いは同じ扱い）
        $unique = [];
        foreach ($aliases as $alias) {
            $key = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $alias));
            $unique[$key] ??= $alias;
        }

        return array_values($unique);
    }

    /**
     * 別名から「別世代の型式」を外す。
     *
     * ★ MotoHubの車種ページは bike_models.model_code の世代を指している。
     *   別世代の型式（PCXの JF81 / JOGの SA36J など）を別名に入れると、
     *   違う世代の出品の品番を取り込んでしまうので外す。
     * ★ 外すのは「型式らしい形（英字2〜3＋数字2〜3＋英字0〜1）」のものだけ。
     *   車名（Hunter Cub / NMAX125 / R25）はそのまま残す。
     *
     * @param  array<string, array<int, string>>  $aliases
     * @return array<string, array<int, string>>
     */
    private function pruneOtherGenerations(array $aliases): array
    {
        // ★ 同じ slug の行が複数あることがある（ct125 など）。型式が入っている行を優先する
        $models = BikeModel::whereIn('slug', array_keys($aliases))
            ->get(['slug', 'name', 'display_name', 'model_code'])
            ->sortBy(fn (BikeModel $m) => trim((string) $m->model_code) === '' ? 0 : 1)
            ->keyBy('slug');

        $removed = [];

        foreach ($aliases as $slug => $entry) {
            // 別名だけの行と、start_year などを持つ行の両方に対応する
            $list = $entry['aliases'] ?? $entry;
            $model = $models[$slug] ?? null;
            $own = $this->frameCode((string) ($model->model_code ?? ''));

            // 車種名（slug・name・display_name）を英数字だけにしたもの。
            // 別名がこの中に出てくるなら、それは型式ではなく車名（SR400 / GB350 など）
            $names = $this->squash((string) $slug.' '.(string) ($model->name ?? '').' '.(string) ($model->display_name ?? ''));

            $kept = [];
            foreach ($list as $alias) {
                $norm = $this->squash($alias);

                // 範囲が広すぎる略称（他の車種にも当たる）
                if (in_array($norm, array_map([$this, 'squash'], self::TOO_BROAD[$slug] ?? []), true)) {
                    $removed[] = $slug.' → '.$alias.'（範囲が広すぎる略称）';

                    continue;
                }

                // その車種の型式が分からないときは、何も外さない（判断できない）
                if ($own === null) {
                    $kept[] = $alias;

                    continue;
                }

                $isFrameCode = preg_match('/^[A-Z]{2,3}\d{2,3}[A-Z]?$/', strtoupper(trim($alias))) === 1;

                if ($isFrameCode && ! str_contains($names, $norm) && $norm !== $this->squash($own)) {
                    $removed[] = $slug.' → '.$alias.'（この車種の型式は '.$own.'）';

                    continue;
                }

                $kept[] = $alias;
            }

            $aliases[$slug] = isset($entry['aliases']) ? ['aliases' => $kept] + $entry : $kept;
        }

        $this->warn('別世代の型式として外した別名: '.count($removed).'件');
        foreach (array_slice($removed, 0, 40) as $line) {
            $this->line('  '.$line);
        }

        return array_filter($aliases, fn (array $entry) => ($entry['aliases'] ?? $entry) !== []);
    }

    /** 比較用に英数字だけの大文字にする（Super Cub 110 → SUPERCUB110）。 */
    private function squash(string $value): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $value));
    }

    /** 型式から車体記号だけを取り出す（8BJ-JA59 → JA59、2BL-RH16J → RH16J）。 */
    private function frameCode(string $modelCode): ?string
    {
        // 「ホンダ・8BJ-JA59」→「8BJ-JA59」
        $value = trim((string) preg_replace('/^.*・/u', '', $modelCode));
        if ($value === '' || $value === '-') {
            return null;
        }

        $parts = preg_split('/[-\s]+/', $value) ?: [];
        $last = strtoupper(trim((string) end($parts)));

        // 英字と数字が混ざった3文字以上（JA59 / RH16J / ZR902A）だけを型式として扱う
        if (preg_match('/^[A-Z]{1,3}\d{2,3}[A-Z]?$/', $last) !== 1) {
            return null;
        }

        return $last;
    }

    /** 英数字と記号だけで書けていれば、その文字列（全角は半角へ寄せる）。 */
    private function ascii(string $value): string
    {
        $value = trim(mb_convert_kana($value, 'as'));
        // 全角マイナス等を半角ハイフンへ
        $value = (string) preg_replace('/[−–—ー]/u', '-', $value);

        return preg_match('/^[\x20-\x7E]+$/', $value) === 1 ? $value : '';
    }

    private function titleCase(string $value): string
    {
        return trim((string) preg_replace_callback('/\b[a-z]/', fn ($m) => strtoupper($m[0]), strtolower(trim($value))));
    }

    /** 別名として使えるか（短すぎる・一般的すぎる語は使わない）。 */
    private function usable(string $value): bool
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) < 3) {
            return false;
        }

        // 数字を含むもの（SR400 / Super Cub 110）
        if (preg_match('/\d/', $value) === 1) {
            return true;
        }

        // 英字だけなら、1語3文字以上（JOG / PCX / NMAX）か、2語以上
        return preg_match('/^[A-Za-z][A-Za-z\-]{2,}$/', $value) === 1
            || preg_match('/^[A-Za-z][A-Za-z\s\-]{3,}$/', $value) === 1;
    }

    /**
     * 型式ごとの販売年を、configに書き戻せる形にする。
     * ['MC49' => [2017, null]] → "'MC49' => [2017, null]"
     *
     * @param  array<string, mixed>  $frameYears
     */
    private function renderFrameYears(array $frameYears): string
    {
        $parts = [];

        foreach ($frameYears as $code => $years) {
            if (! is_array($years)) {
                continue;
            }

            $start = isset($years[0]) ? (string) (int) $years[0] : 'null';
            $end = isset($years[1]) && $years[1] !== null ? (string) (int) $years[1] : 'null';

            $parts[] = "'".strtoupper(trim((string) $code))."' => [".$start.', '.$end.']';
        }

        return implode(', ', $parts);
    }

    /** @param array<string, array<int, string>> $aliases */
    private function render(array $aliases): string
    {
        ksort($aliases);

        $lines = [];
        foreach ($aliases as $slug => $entry) {
            // 別名だけの行と、start_year などを持つ行の両方を書ける
            $list = $entry['aliases'] ?? $entry;
            $values = implode(', ', array_map(fn (string $a) => "'".str_replace("'", "\\'", $a)."'", $list));

            if (isset($entry['aliases'])) {
                $extra = '';
                foreach (['start_year', 'end_year'] as $key) {
                    if (isset($entry[$key])) {
                        $extra .= ", '".$key."' => ".(int) $entry[$key];
                    }
                }
                // ★ 型式ごとの販売年（手で足すもの）も書き戻す。
                //   書き戻さないと --write のたびに消えてしまう
                if (! empty($entry['frame_years']) && is_array($entry['frame_years'])) {
                    $extra .= ", 'frame_years' => [".$this->renderFrameYears($entry['frame_years']).']';
                }
                $lines[] = "    '".$slug."' => ['aliases' => [".$values.']'.$extra.'],';

                continue;
            }

            $lines[] = "    '".$slug."' => [".$values.'],';
        }

        return <<<'PHP'
<?php

declare(strict_types=1);

// eBayの出品が「その車種のものか」を判断するための別名表。
//
// ★ ここに無い車種は収集しない（どの出品がその車種のものか判断できないため）。
// ★ タイトルにこのどれかが出てこない出品は、取り込まない。
//   照合は大文字小文字・空白・ハイフンの違いを無視する（Super Cub 110 = SUPERCUB-110）。
//   語の切れ目は見るので「C110」が「NC110」に当たることはない。
//
// ★ 自動で作る分（slug・英字の車種名・型式）は parts:ebay-aliases が作る。
//   よく使われる略称（C110 / JA44 など）は、ここに手で足す。手で足した行は
//   parts:ebay-aliases --write でも消えない。
//
// ★ frame_years … 型式ごとの販売年 ['型式' => [開始年, 終了年（現行なら null）]]。
//   1つの車種ページには世代の違う型式がぶら下がる（レブル250 のページに
//   旧CMX250 の MC13 が混ざる）。社外品の適合（parts:mall-fitments）は
//     ・取り込み時 … 説明文の年式がその型式の販売年と重なるかを見る
//     ・表示時     … ここに書いた型式のうち、車種の販売年と重なるものだけを出す
//   に使う（App\Services\Parts\ModelFrameYears）。
//   ここに書いていない型式は、その車種自身の型式（bike_models.model_code）以外は画面に出ない。
//   model_fitments / model_parts の year_range も読むが、終わりが開いている行が多く
//   旧世代が現行と重なって見えるため、表示の許可には使わない（取り込み時の判定にだけ使う）。

return [

PHP
            .implode("\n", $lines)
            ."\n\n];\n";
    }
}
