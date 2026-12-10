<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Models\EbayPart;
use App\Models\EbayPartSource;
use App\Services\Parts\EbayPartClassifier;
use App\Services\Parts\ModelFrameYears;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `parts:ebay-jdm-research` が出したTSVの品番を ebay_parts に取り込む。
 *
 * ★ 既定は dry-run。`--execute` を付けたときだけ書き込む（さらに EBAY_APPLY_ENABLED=true が必要）。
 * ★ 車種との紐付けは**出品タイトルに車種名・型式が書いてあるものだけ**。
 *   調査のときに使った検索語（「CB400SF genuine」の CB400SF）では紐付けない。
 *   検索語に出てきただけの品番は、別車種の部品であることが普通にあるため。
 * ★ 判定は夜間の収集（EbayPartSync）と同じ EbayPartClassifier を使う。規則を二重に持たない。
 *   タイトルが2車種以上に当たる行は捨てる（「少なくても正しい」方針）。
 *
 * TSVは1品番につき「タイトル例」が1件しかないので、取り込めるのはその1件を根拠にした品番だけ。
 * 出品数が26件あっても、ここで作る根拠（ebay_part_sources）は1件になる。
 * 残りは夜間の `parts:ebay-sync --collect` が拾う。
 *
 * ★ 取り込んだ出品は `checked_at` が取り込み時刻になる。画面に出るのは6時間以内に確認した
 *   出品だけ（eBay API License Agreement 8.1(c)）なので、そのあとは
 *   `parts:ebay-sync --refresh --apply`（毎晩）が見直すまで表示から外れる。
 */
final class EbayImportResearchParts extends Command
{
    protected $signature = 'parts:ebay-import-research
        {tsv : parts:ebay-jdm-research が出したTSVのパス}
        {--dry-run : 検出のみ（既定動作。明示用）}
        {--execute : ebay_parts / ebay_part_sources に保存する}
        {--limit= : TSVの先頭N行だけ見る（確認用）}
        {--skip-models= : 紐付けに使わない車種（IDかslugをカンマ区切り。例 55,111）}
        {--out= : 明細TSVの出力先（既定 storage/logs/ebay-research-import-YYYYMMDD.tsv）}';

    protected $description = '調査TSVの品番を ebay_parts に取り込む（既定dry-run。紐付けはタイトルに車種名がある行だけ）';

    /** 明細TSVの列 */
    private const COLUMNS = ['判定', '品番', '車種', '車種ID', '出品数', '理由', 'タイトル例'];

    public function handle(EbayPartClassifier $classifier, ModelFrameYears $frameYears): int
    {
        $path = (string) $this->argument('tsv');
        if (! is_file($path) || ! is_readable($path)) {
            $this->error("TSVを読めません: {$path}");

            return self::FAILURE;
        }

        $execute = (bool) $this->option('execute');
        if ($execute && ! (bool) config('ebay.apply_enabled', false)) {
            $this->error('🚫 EBAY_APPLY_ENABLED=true のときだけ書き込めます（夜間の収集と同じゲート）。');

            return self::FAILURE;
        }

        $rows = $this->readTsv($path);
        if ($rows === []) {
            $this->warn('TSVに品番の行がありません。');

            return self::SUCCESS;
        }

        if ($this->option('limit') !== null) {
            $rows = array_slice($rows, 0, max(1, (int) $this->option('limit')));
        }

        $skip = $this->skipList();
        $models = $this->collectableModels($classifier, $frameYears, $skip);
        $this->line('照合する車種: '.count($models).'件（config/ebay_model_aliases.php にある車種）');

        if ($skip !== []) {
            // ★ 外した車種は候補から消す。こうすると「その車種しか出てこないタイトル」は
            //   『車種名が無い』として除外され、他の車種も書いてあるタイトルはその車種に付く。
            $this->warn('紐付けに使わない車種: '.implode(', ', $skip));
        }

        $results = [];
        foreach ($rows as $row) {
            $results[] = $this->judge($row, $models, $classifier);
        }

        $this->report($results, $rows, $execute);

        $detail = $this->resolvePath((string) ($this->option('out') ?? ''), 'ebay-research-import-'.now()->format('Ymd').'.tsv');
        $this->writeDetail($detail, $results);
        $this->newLine();
        $this->line('明細TSV: '.$detail);

        if (! $execute) {
            $this->newLine();
            $this->warn('※ ドライランです。DBには何も書いていません。保存するには：');
            $this->line("  php artisan parts:ebay-import-research {$path} --execute");

            return self::SUCCESS;
        }

        $saved = $this->save($results);

        $this->newLine();
        $this->info("保存しました: 品番 {$saved['parts']}件（新規 {$saved['new']}件 / 既存の更新 {$saved['updated']}件）/ 根拠の出品 {$saved['sources']}件");
        $this->line('次の手順（本番コンテナ内）:');
        $this->line('  php artisan parts:ebay-recheck                      # いまの規則で見直す（dry-run）');
        $this->line('  php artisan parts:ebay-sync --refresh --apply       # 出品の生死を確認（毎晩のcronでも走る）');

        return self::SUCCESS;
    }

    // ───────────────────────── TSVの読み取り ─────────────────────────

    /**
     * 調査TSVを読む。先頭の # 行は注記、その次が見出し。
     *
     * @return array<int, array<string, string>>
     */
    private function readTsv(string $path): array
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
        $header = null;
        $rows = [];

        foreach ($lines as $raw) {
            $line = rtrim((string) $raw, "\r");
            if (trim($line) === '' || str_starts_with($line, '#')) {
                continue;
            }

            $cols = explode("\t", $line);

            if ($header === null) {
                $header = $cols;

                continue;
            }

            $row = [];
            foreach ($header as $i => $name) {
                $row[trim($name)] = trim($cols[$i] ?? '');
            }
            if (($row['品番'] ?? '') !== '') {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * --skip-models の値（IDかslug）をそのまま返す。
     *
     * @return array<int, string>
     */
    private function skipList(): array
    {
        return collect(explode(',', (string) $this->option('skip-models')))
            ->map(fn (string $v) => trim($v))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * 照合に使う車種（別名表にあり、統合されていないもの）。
     *
     * ★ --skip-models で指定された車種は候補から外す。別名が広すぎて別世代・別車種の品番を
     *   引き寄せてしまう車種（例: CB400F は1975年のCB400FOURやCB-1のタイトルにも当たる）を
     *   手で止められるようにするため。
     *
     * @param  array<int, string>  $skip  IDかslug
     * @return array<int, array{model: BikeModel, aliases: array<int, string>, frame_code: ?string, years: array{start: ?int, end: ?int}}>
     */
    private function collectableModels(EbayPartClassifier $classifier, ModelFrameYears $frameYears, array $skip = []): array
    {
        $slugs = array_keys((array) config('ebay_model_aliases', []));

        return BikeModel::query()
            ->whereIn('slug', $slugs)
            ->whereNull('merged_into_id')
            ->with('manufacturer:id,name,slug')
            ->get()
            ->reject(fn (BikeModel $model) => in_array((string) $model->id, $skip, true)
                || in_array((string) $model->slug, $skip, true))
            ->map(fn (BikeModel $model) => [
                'model' => $model,
                'aliases' => $classifier->aliases($model),
                'frame_code' => $classifier->frameCodeOf($model->model_code),
                // その車種ページの世代として登録された型式（旧世代を捨てない・形違いも型式として拾う）
                'generation_codes' => $frameYears->generationCodes($model),
                'years' => $classifier->modelYears($model),
            ])
            ->filter(fn (array $entry) => $entry['aliases'] !== [])
            ->values()
            ->all();
    }

    // ───────────────────────── 判定 ─────────────────────────

    /**
     * 1行の判定。紐付けできるのは「タイトルが1車種だけに当たる」行。
     *
     * @param  array<string, string>  $row
     * @param  array<int, array<string, mixed>>  $models
     * @return array<string, mixed>
     */
    private function judge(array $row, array $models, EbayPartClassifier $classifier): array
    {
        $title = $row['タイトル例'] ?? '';
        $mpnRaw = $row['品番'];
        $mpn = EbayPart::normalize($mpnRaw);

        $base = [
            'mpn' => $mpn,
            'mpn_raw' => $mpnRaw,
            'title' => $title,
            'url' => $row['URL例'] ?? '',
            'listing_count' => (int) ($row['出品数'] ?? 0),
            'price_usd' => $this->toFloat($row['最安($)'] ?? ''),
            'model' => null,
            'frame_codes' => [],
        ];

        if ($title === '') {
            return $base + ['status' => 'skip', 'reason' => 'タイトル例が無い'];
        }

        // タイトルに車種名・型式が出てくる車種を全部拾う
        $matched = [];
        foreach ($models as $entry) {
            if ($classifier->titleMentionsModel($title, $entry['aliases'])) {
                $matched[] = $entry;
            }
        }

        if ($matched === []) {
            return $base + ['status' => 'skip', 'reason' => 'タイトルに車種名・型式が無い'];
        }

        if (count($matched) > 1) {
            $names = implode('／', array_map(fn (array $e) => $e['model']->display_label, array_slice($matched, 0, 3)));

            return $base + ['status' => 'skip', 'reason' => '複数の車種に当たる（'.$names.'）'];
        }

        $entry = $matched[0];
        /** @var BikeModel $model */
        $model = $entry['model'];
        $makerSlug = $model->manufacturer->slug ?? null;

        // ここからは夜間の収集（EbayPartSync::collectModel）と同じ順・同じ判定
        if ($classifier->titleHasConflictingDisplacement($title, $entry['aliases'], $model->displacement)) {
            return $base + ['status' => 'skip', 'reason' => '排気量が違う車種のタイトル', 'model' => $model];
        }
        if ($classifier->titleIsForOtherGeneration($title, $entry['frame_code'], $entry['aliases'], $entry['generation_codes'])) {
            return $base + ['status' => 'skip', 'reason' => '別世代の型式のタイトル', 'model' => $model];
        }
        if ($classifier->titleIsForOtherYears($title, $entry['years']['start'], $entry['years']['end'], $entry['aliases'])) {
            return $base + ['status' => 'skip', 'reason' => '販売年と重ならない年式のタイトル', 'model' => $model];
        }
        if ($classifier->mentionsTooManyModels($title, $entry['aliases'])) {
            return $base + ['status' => 'skip', 'reason' => '車種名を並べすぎているタイトル', 'model' => $model];
        }
        if ($classifier->isBundleListing($title, 1)) {
            return $base + ['status' => 'skip', 'reason' => 'まとめ売りのタイトル', 'model' => $model];
        }
        if ($classifier->isForeignMakerNumber($mpnRaw, $makerSlug)) {
            return $base + ['status' => 'skip', 'reason' => '別メーカーの品番の形', 'model' => $model];
        }

        $base['model'] = $model;
        $base['frame_codes'] = $classifier->frameCodesInTitle($title, $entry['aliases'], $entry['frame_code'], $entry['generation_codes']);
        $base['category'] = $classifier->category($mpnRaw, null, $title, $makerSlug);

        $exists = EbayPart::query()
            ->where('bike_model_id', $model->id)
            ->where('mpn', $mpn)
            ->exists();

        if ($exists) {
            return $base + ['status' => 'existing', 'reason' => 'すでに同じ車種で入っている'];
        }

        // 同じ品番が別の車種に入っている場合も「新規」（車種ごとに1行持つ作りのため）。理由に書いておく
        $otherModel = EbayPart::query()->where('mpn', $mpn)->where('bike_model_id', '!=', $model->id)->exists();

        return $base + [
            'status' => 'new',
            'reason' => $otherModel ? '新規（同じ品番が別の車種にもある）' : '新規',
        ];
    }

    // ───────────────────────── 集計の表示 ─────────────────────────

    /**
     * @param  array<int, array<string, mixed>>  $results
     * @param  array<int, array<string, string>>  $rows
     */
    private function report(array $results, array $rows, bool $execute = false): void
    {
        $new = array_filter($results, fn (array $r) => $r['status'] === 'new');
        $existing = array_filter($results, fn (array $r) => $r['status'] === 'existing');
        $skip = array_filter($results, fn (array $r) => $r['status'] === 'skip');

        $this->newLine();
        // ★ --execute のときに「DB変更なし」と出すと嘘になる（2026-12-10 修正）
        $this->line('===== 調査TSVの取り込み（'.($execute ? 'このあと保存します' : 'DB変更なし').'） =====');
        $this->line(sprintf('  TSVの品番            : %d件', count($rows)));
        $this->line(sprintf('  車種に紐付けできた   : %d件', count($new) + count($existing)));
        $this->line(sprintf('    うち新規           : %d件（車種 %d件）', count($new), count(array_unique(array_map(fn (array $r) => $r['model']->id, $new)))));
        $this->line(sprintf('    うち既存           : %d件', count($existing)));
        $this->line(sprintf('  紐付けできず除外     : %d件', count($skip)));

        // 除外の理由の内訳
        $reasons = [];
        foreach ($skip as $r) {
            $key = preg_replace('/（.*$/u', '', (string) $r['reason']);
            $reasons[$key] = ($reasons[$key] ?? 0) + 1;
        }
        arsort($reasons);
        $this->newLine();
        $this->line('----- 除外の理由 -----');
        foreach ($reasons as $reason => $count) {
            $this->line(sprintf('  %-32s %d件', $reason, $count));
        }

        // 車種ごとの新規件数
        $byModel = [];
        foreach ($new as $r) {
            $label = $r['model']->display_label.' (id='.$r['model']->id.')';
            $byModel[$label] = ($byModel[$label] ?? 0) + 1;
        }
        arsort($byModel);

        if ($byModel !== []) {
            $this->newLine();
            $this->line('----- 新しく紐付く品番（車種ごと） -----');
            foreach (array_slice($byModel, 0, 20, true) as $label => $count) {
                $this->line(sprintf('  %-34s %d件', $label, $count));
            }
        }
    }

    // ───────────────────────── 保存 ─────────────────────────

    /**
     * @param  array<int, array<string, mixed>>  $results
     * @return array{parts: int, new: int, updated: int, sources: int}
     */
    private function save(array $results): array
    {
        $now = Carbon::now();
        $stats = ['parts' => 0, 'new' => 0, 'updated' => 0, 'sources' => 0];

        $targets = array_filter($results, fn (array $r) => in_array($r['status'], ['new', 'existing'], true));

        DB::transaction(function () use ($targets, $now, &$stats) {
            foreach ($targets as $r) {
                /** @var BikeModel $model */
                $model = $r['model'];

                $part = EbayPart::firstOrNew([
                    'bike_model_id' => $model->id,
                    'mpn' => $r['mpn'],
                ]);

                if (! $part->exists) {
                    $stats['new']++;
                    $part->first_seen_at = $now;
                    $part->mpn_raw = $r['mpn_raw'];
                    // ブランドは調査TSVに無い（出品の明細を見ていない）ので入れない
                    $part->brand = null;
                    $part->category = $r['category'];
                    // 品番はタイトルから取ったので 'title'（夜間の収集と同じ値の意味）
                    $part->source = 'title';
                    $part->is_hidden = false;
                } else {
                    $stats['updated']++;
                }

                // 型式は消さずに足す（夜間の収集と同じ）
                $part->frame_codes = array_values(array_unique(array_merge((array) $part->frame_codes, $r['frame_codes'])));
                $part->last_seen_at = $now;
                $part->save();
                $stats['parts']++;

                $itemId = $this->itemIdFromUrl((string) $r['url']);
                if ($itemId !== null) {
                    EbayPartSource::updateOrCreate(
                        ['ebay_part_id' => $part->id, 'item_id' => $itemId],
                        [
                            'title' => $r['title'],
                            'item_web_url' => $r['url'],
                            'price_value' => $r['price_usd'],
                            'price_currency' => $r['price_usd'] !== null ? 'USD' : null,
                            'is_live' => true,
                            'checked_at' => $now,
                        ]
                    );
                    $stats['sources']++;
                }

                $part->live_count = $part->sources()->where('is_live', true)->count();
                $part->save();
            }
        });

        return $stats;
    }

    // ───────────────────────── こまごま ─────────────────────────

    /** eBayのURLから出品ID（/itm/123…）を取り出す。 */
    private function itemIdFromUrl(string $url): ?string
    {
        return preg_match('#/itm/(\d+)#', $url, $m) === 1 ? $m[1] : null;
    }

    private function toFloat(string $value): ?float
    {
        $clean = str_replace(',', '', trim($value));

        return is_numeric($clean) ? (float) $clean : null;
    }

    /** @param  array<int, array<string, mixed>>  $results */
    private function writeDetail(string $path, array $results): void
    {
        $lines = [implode("\t", self::COLUMNS)];

        $label = ['new' => '新規', 'existing' => '既存', 'skip' => '除外'];
        foreach ($results as $r) {
            $lines[] = implode("\t", [
                $label[$r['status']] ?? $r['status'],
                $r['mpn'],
                $r['model']?->display_label ?? '',
                (string) ($r['model']?->id ?? ''),
                (string) $r['listing_count'],
                (string) $r['reason'],
                $this->clean((string) $r['title']),
            ]);
        }

        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($path, implode(PHP_EOL, $lines).PHP_EOL);
    }

    private function resolvePath(string $given, string $default): string
    {
        return $given !== '' ? $given : storage_path('logs/'.$default);
    }

    private function clean(string $value): string
    {
        return trim((string) preg_replace('/[\t\r\n]+/', ' ', $value));
    }
}
