<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Models\BikeModelSlugRedirect;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 車種名が落ちている slug を直す（例「レブル250 sエディション」の slug が `250-s`）。
 *
 *   php artisan bike-model:fix-slugs --dry-run --min-listings=100
 *   php artisan bike-model:fix-slugs --execute --from-tsv=<確認済みのTSV>
 *
 * ★ URLが変わる作業。直した車種は旧slugを bike_model_slug_redirects に残し、
 *   旧URLは 301 で新URLへ転送する（BikeController::modelDetailBySlug）。
 * ★ --dry-run / --execute のどちらかが必須。dry-run は1行も書かない。
 * ★ 数字が本当の車名のものは直さない（`250tr` `400x` `1098` など）。
 *   判定は「車種名から英字の語が取れるか」。取れないものは対象外にする。
 * ★ 生成はClaude API（display_name の穴埋めと同じ作法）。機械の検査を通してから採用する。
 */
final class FixBikeModelSlugs extends Command
{
    protected $signature = 'bike-model:fix-slugs
        {--min-listings=100 : 掲載台数がこの数以上の車種だけを対象にする}
        {--limit= : 対象件数の上限（確認用）}
        {--dry-run : 変更せず、新slugの案を一覧にする}
        {--execute : slug を更新し、旧slugのリダイレクトを登録する}
        {--from-tsv= : dry-run で出したTSVをそのまま適用する（AIを呼ばない）}
        {--out= : 一覧のTSVの出力先（既定 storage/logs/slug-fix-YYYYMMDD.tsv）}';

    protected $description = '車種名が落ちている slug を直し、旧URLから301で転送する（name/display_nameは変えない）';

    private const API_ENDPOINT = 'https://api.anthropic.com/v1/messages';

    private const BATCH_SIZE = 50;

    private const SLEEP_SECONDS = 2;

    private const MAX_TOKENS = 4096;

    public function handle(): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $isExecute = (bool) $this->option('execute');

        if (! $isDryRun && ! $isExecute) {
            $this->error('--dry-run または --execute を指定してください。');

            return self::FAILURE;
        }

        $fromTsv = trim((string) ($this->option('from-tsv') ?? ''));
        if ($fromTsv !== '') {
            return $this->applyFromTsv($fromTsv, $isExecute);
        }

        $apiKey = (string) config('services.anthropic.api_key');
        if ($apiKey === '') {
            $this->error('ANTHROPIC_API_KEY が設定されていません。');

            return self::FAILURE;
        }

        $models = $this->targets();
        if ($models->isEmpty()) {
            $this->info('対象の車種はありません。');

            return self::SUCCESS;
        }

        $this->info('対象: '.$models->count().'件（掲載'.(int) $this->option('min-listings').'台以上・車種名が落ちている slug）'
            .($isDryRun ? '  [dry-run・DBへは書き込みません]' : '  [本実行]'));
        $this->newLine();

        $rows = [];
        $applied = 0;

        foreach ($models->chunk(self::BATCH_SIZE)->values() as $index => $batch) {
            $this->line('── バッチ '.($index + 1).'（'.$batch->count().'件）');

            $map = $this->callClaudeApi($apiKey, $batch->map(fn (BikeModel $m): array => [
                'id' => $m->id,
                'name' => $m->display_label,
                'manufacturer' => $m->manufacturer->name ?? '不明',
                'current_slug' => (string) $m->slug,
            ])->values()->all());

            if ($map === null) {
                foreach ($batch as $model) {
                    $rows[] = $this->row($model, '', 'API失敗');
                }

                continue;
            }

            foreach ($batch as $model) {
                $proposal = Str::slug(trim((string) ($map[(string) $model->id] ?? '')));
                $reason = $this->rejectReason($model, $proposal);

                $rows[] = $this->row($model, $proposal, $reason ?? 'OK');

                if ($reason === null && $isExecute) {
                    $this->applyOne($model, $proposal);
                    $applied++;
                }
            }

            if ($index + 1 < (int) ceil($models->count() / self::BATCH_SIZE)) {
                sleep(self::SLEEP_SECONDS);
            }
        }

        $path = $this->writeTsv($rows, $isDryRun);
        $okCount = count(array_filter($rows, fn (array $r) => $r['判定'] === 'OK'));

        $this->newLine();
        $this->info('===== 結果 =====');
        $this->info('直せる（OK）: '.$okCount.'件 / 採用しなかった: '.(count($rows) - $okCount).'件');
        if ($isExecute) {
            $this->info('slug を更新: '.$applied.'件（旧slugのリダイレクトも登録）');
        } else {
            $this->warn('dry-run のため1件も更新していません。一覧を確認してから --execute してください。');
        }
        $this->line('一覧: '.$path);

        $this->newLine();
        $this->table(
            ['ID', 'メーカー', '車種名', '今のslug', '新しいslug', '在庫', '判定'],
            array_map(fn (array $r) => [$r['id'], $r['メーカー'], $r['車種名'], $r['今のslug'], $r['新しいslug'], $r['在庫'], $r['判定']],
                array_slice($rows, 0, 25))
        );

        return self::SUCCESS;
    }

    /**
     * 対象: 掲載が一定数以上あり、slug から車種名が落ちている車種。
     *
     * ★ 「落ちている」の判定: slug が数字で始まる（`250-s` `110-lite`）か、数字とハイフンだけ。
     *   例えば `rebel-250` のように英字の語が頭にあるものは対象外。
     * ★ ただし「数字が本当の車名」の車種（`250tr` `400x` `1098`）は直さない。
     *   車種名から英字の語が取れないものは、そもそも英字slugを作れないため。
     *
     * @return \Illuminate\Support\Collection<int, BikeModel>
     */
    private function targets(): \Illuminate\Support\Collection
    {
        $minListings = max(0, (int) $this->option('min-listings'));
        $limit = $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null;

        $rows = BikeModel::query()
            ->with('manufacturer')
            ->withCount(['listings' => fn ($q) => $q->active()])
            ->whereNull('merged_into_id')
            ->whereNotNull('slug')
            ->when($minListings > 0, fn ($q) => $q->whereHas('listings', fn ($l) => $l->active(), '>=', $minListings))
            ->orderByDesc('listings_count')
            ->orderBy('id')
            ->get()
            // 数字始まり / 数字とハイフンだけ（REGEXP はMySQL専用なのでPHP側で絞る）
            ->filter(fn (BikeModel $m): bool => preg_match('/^[0-9]/', (string) $m->slug) === 1)
            // 車種名から英字の語が取れないもの（＝数字が本当の車名）は対象外
            ->filter(fn (BikeModel $m): bool => $this->hasLatinWord($m->display_label))
            ->values();

        return $limit !== null ? $rows->take($limit)->values() : $rows;
    }

    /**
     * 車種名に「英字の語」があるか。
     *
     * ★ 数字にくっついた英字（`250tr` の `tr`、`400x` の `x`）は語として数えない。
     *   それしか無い車種は、英字slugを作ってもただの言い換えになるので直さない。
     * ★ カタカナだけの名前（レブル・ハンターカブ）は、AIが英語名に直せるので対象にする
     *   （slug は英字で作る方針。display_name は変えない）。
     */
    private function hasLatinWord(string $name): bool
    {
        // 数字と直結していない2文字以上の英字（例「lite」「super」「e-clutch」）
        if (preg_match('/(?<![0-9A-Za-z])[A-Za-z]{2,}/', $name) === 1) {
            return true;
        }

        // カタカナ・ひらがな・漢字が含まれていればAIが英語名にできる
        return preg_match('/[ぁ-んァ-ヶ一-龠]/u', $name) === 1;
    }

    /** 採用しない理由。問題なければ null。 */
    private function rejectReason(BikeModel $model, string $proposal): ?string
    {
        if ($proposal === '' || $proposal === 'null') {
            return 'AIが判断できず';
        }
        if ($proposal === $model->slug) {
            return '今と同じ';
        }
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $proposal) !== 1) {
            return 'slugの形でない';
        }
        if (preg_match('/^[0-9]/', $proposal) === 1) {
            return '新slugも数字始まり（直っていない）';
        }
        if (mb_strlen($proposal) < 3 || mb_strlen($proposal) > 80) {
            return '短すぎる／長すぎる';
        }

        // 同じメーカーで既に使われている slug は使えない
        $taken = BikeModel::where('manufacturer_id', $model->manufacturer_id)
            ->where('slug', $proposal)
            ->where('id', '!=', $model->id)
            ->exists();
        if ($taken) {
            return '同じメーカーで使用中';
        }

        // 旧URLの対応表とぶつかる slug も使えない（転送先が二重になる）
        $conflict = BikeModelSlugRedirect::where('manufacturer_id', $model->manufacturer_id)
            ->where('old_slug', $proposal)
            ->exists();
        if ($conflict) {
            return '旧URLとして登録済み';
        }

        return null;
    }

    /** slug を付け替えて、旧slugのリダイレクトを登録する（1車種ぶん・トランザクション）。 */
    private function applyOne(BikeModel $model, string $newSlug): void
    {
        $oldSlug = (string) $model->slug;

        DB::transaction(function () use ($model, $newSlug, $oldSlug): void {
            $model->slug = $newSlug;
            $model->save();

            // 旧URL → 今の車種。同じ旧slugが既にあれば上書きしない（最初の転送先を保つ）
            BikeModelSlugRedirect::firstOrCreate(
                ['manufacturer_id' => $model->manufacturer_id, 'old_slug' => $oldSlug],
                ['bike_model_id' => $model->id, 'source' => 'bike-model:fix-slugs']
            );
        });

        Log::info('車種slugを付け替えました', [
            'bike_model_id' => $model->id,
            'old_slug' => $oldSlug,
            'new_slug' => $newSlug,
        ]);
    }

    /**
     * 確認済みのTSVを適用する（AIは呼ばない）。
     */
    private function applyFromTsv(string $path, bool $isExecute): int
    {
        if (! is_file($path)) {
            $this->error('TSVが見つかりません: '.$path);

            return self::FAILURE;
        }

        $applied = 0;
        $skipped = 0;

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (str_starts_with($line, '#') || str_starts_with($line, 'ID')) {
                continue;
            }

            $cols = explode("\t", $line);
            if (count($cols) < 7) {
                continue;
            }

            [$id, $maker, $name, $currentSlug, $newSlug, $listings, $verdict] = $cols;

            if (trim($verdict) !== 'OK') {
                $skipped++;

                continue;
            }

            $model = BikeModel::with('manufacturer')->find((int) $id);
            if ($model === null || (string) $model->slug !== $currentSlug) {
                $this->warn('  slug が変わっています（ID '.$id.'）。飛ばします');
                $skipped++;

                continue;
            }

            $reason = $this->rejectReason($model, trim($newSlug));
            if ($reason !== null) {
                $this->warn('  採用しません（ID '.$id.'・'.$reason.'）');
                $skipped++;

                continue;
            }

            if ($isExecute) {
                $this->applyOne($model, trim($newSlug));
                $applied++;
            } else {
                $applied++;
            }
        }

        $this->info('TSVから適用: '.($isExecute ? $applied.'件を更新' : $applied.'件が対象（dry-run）'));
        if ($skipped > 0) {
            $this->warn('飛ばした行: '.$skipped.'件');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(BikeModel $model, string $proposal, string $verdict): array
    {
        return [
            'id' => $model->id,
            'メーカー' => $model->manufacturer->name ?? '不明',
            '車種名' => $model->display_label,
            '今のslug' => (string) $model->slug,
            '新しいslug' => $proposal,
            '在庫' => (int) ($model->listings_count ?? 0),
            '判定' => $verdict,
        ];
    }

    /**
     * Claude API に新しい slug を作らせる。
     *
     * @param  array<int, array{id: int, name: string, manufacturer: string, current_slug: string}>  $items
     * @return array<string, string>|null
     */
    private function callClaudeApi(string $apiKey, array $items): ?array
    {
        $itemList = collect($items)
            ->map(fn (array $i): string => "{$i['id']}: [{$i['manufacturer']}] {$i['name']}（今のslug: {$i['current_slug']}）")
            ->implode("\n");

        $systemPrompt = <<<'PROMPT'
あなたはバイク（オートバイ）の車種名に精通したエキスパートです。
車種ページのURLに使う slug を作ってください。今の slug は車種名の頭が抜けていて不適切です。

ルール：
1. slug は小文字の英数字とハイフンだけ。日本語・記号・空白は使わない。
2. カタカナの車種名は正式な英語名にする（音訳ではなく正式名称）。
   例: レブル250 Sエディション → rebel-250-s-edition
       クロスカブ110 Lite → cross-cub-110-lite
       ハンターカブ → hunter-cub
       バーグマンストリート125EX → burgman-street-125ex
3. 数字はそのまま残す。排気量や型番は落とさない。
4. 必ず英字で始める（数字で始めない）。車名の部分を先、数字やグレードを後にする。
5. 正式な英語名が分からない場合は "null" と答える（当て推量で作らない）。

JSON形式で返答してください。キーはID（文字列）、値は slug です。
例: {"592": "rebel-250-s-edition", "409": "cross-cub-110-lite", "821": "null"}
PROMPT;

        try {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => '2023-06-01',
                'content-type' => 'application/json',
            ])->timeout(60)->post(self::API_ENDPOINT, [
                'model' => config('services.anthropic.model'),
                'max_tokens' => self::MAX_TOKENS,
                'system' => $systemPrompt,
                'messages' => [['role' => 'user', 'content' => "以下の車種の slug を作ってください:\n\n{$itemList}"]],
            ]);

            if (! $response->successful()) {
                Log::error('FixBikeModelSlugs: API error', ['status' => $response->status()]);
                $this->error('  API HTTP '.$response->status());

                return null;
            }

            $text = (string) ($response->json('content.0.text') ?? '');
            if (preg_match('/\{[\s\S]*\}/u', $text, $m)) {
                $json = json_decode($m[0], true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($json)) {
                    return array_map(static fn ($v): string => is_string($v) ? $v : '', $json);
                }
            }

            $this->error('  JSONパースに失敗しました');

            return null;
        } catch (\Throwable $e) {
            Log::error('FixBikeModelSlugs: Exception', ['error' => $e->getMessage()]);
            $this->error('  例外: '.$e->getMessage());

            return null;
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function writeTsv(array $rows, bool $isDryRun): string
    {
        $path = trim((string) ($this->option('out') ?? '')) !== ''
            ? (string) $this->option('out')
            : storage_path('logs/slug-fix-'.now()->format('Ymd').($isDryRun ? '-dryrun' : '-applied').'.tsv');

        $lines = [
            '# 車種slugの付け替え案'.($isDryRun ? '（dry-run・DBは変更していない）' : '（本実行）'),
            '# 適用すると旧URLは301で新URLへ転送される（bike_model_slug_redirects に登録）',
            '# name / display_name は変更しない',
            implode("\t", ['ID', 'メーカー', '車種名', '今のslug', '新しいslug', '在庫', '判定']),
        ];

        foreach ($rows as $r) {
            $lines[] = implode("\t", [
                (string) $r['id'], (string) $r['メーカー'], (string) $r['車種名'],
                (string) $r['今のslug'], (string) $r['新しいslug'], (string) $r['在庫'], (string) $r['判定'],
            ]);
        }

        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }
}
