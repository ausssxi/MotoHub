<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * bike_models.display_name（表示用の表記）が空の車種を埋める。
 *
 *   php artisan bike-model:fill-display-names --dry-run --min-listings=100
 *   php artisan bike-model:fill-display-names --execute --min-listings=100
 *
 * ★ name は正規化・検索・slug生成に使う列で小文字（例「cb400スーパーフォア」）。
 *   表示は display_name を使う（BikeModel::display_label）。display_name が空だと
 *   小文字のまま画面に出る（2026-12-09 時点で1,386件）。
 * ★ 直すのは display_name だけ。name・slug には一切触らない
 *   → 車種ページのURLも検索インデックス（Meilisearch の bike_model_name）も変わらない。
 * ★ --dry-run / --execute のどちらかが必須（GenerateBikeModelSlugs と同じ作法）。
 *   dry-run は1行も書かず、一覧をTSVに出す。
 * ★ AIの答えは「同じ車種名の表記ゆれか」を機械で検査してから採用する（下の sameName）。
 *   別の車種名に書き換えられていたら採用しない（勝手な改名を防ぐ）。
 */
final class FillBikeModelDisplayNames extends Command
{
    protected $signature = 'bike-model:fill-display-names
        {--min-listings=0 : 掲載台数がこの数以上の車種だけを対象にする}
        {--limit= : 対象件数の上限（確認用）}
        {--dry-run : DBに書かず、生成案の一覧を出す}
        {--execute : DBの display_name を更新する}
        {--from-tsv= : dry-run で出したTSVの内容をそのまま適用する（AIを呼ばない）}
        {--out= : 一覧のTSVの出力先（既定 storage/logs/display-names-YYYYMMDD.tsv）}';

    protected $description = 'display_name が空の車種に、表示用の表記をAIで作る（name・slugは変えない）';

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
            $this->line('  --dry-run  : 生成案の一覧を出す（DB変更なし）');
            $this->line('  --execute  : display_name を更新する');

            return self::FAILURE;
        }

        // 確認済みのTSVをそのまま適用する道（AIは呼ばない）。
        // ★ AIの答えは実行ごとに少し揺れる（空白の有無・大文字の付き方）。
        //   「見て確認した一覧」と「実際に入る値」を一致させるために用意する。
        $fromTsv = trim((string) ($this->option('from-tsv') ?? ''));
        if ($fromTsv !== '') {
            return $this->applyFromTsv($fromTsv, $isExecute);
        }

        $apiKey = (string) config('services.anthropic.api_key');
        if ($apiKey === '') {
            $this->error('ANTHROPIC_API_KEY が設定されていません。');

            return self::FAILURE;
        }

        $minListings = max(0, (int) $this->option('min-listings'));
        $limit = $this->option('limit') !== null ? max(1, (int) $this->option('limit')) : null;

        $models = $this->targets($minListings, $limit);
        if ($models->isEmpty()) {
            $this->info('対象の車種はありません（display_name が空で英字を含む車種）。');

            return self::SUCCESS;
        }

        $this->info('対象: '.$models->count().'件'
            .($minListings > 0 ? '（掲載'.$minListings.'台以上）' : '')
            .($isDryRun ? '  [dry-run・DBへは書き込みません]' : '  [本実行]'));
        $this->line('モデル: '.config('services.anthropic.model'));
        $this->newLine();

        $rows = [];        // TSV・表示用
        $updated = 0;
        $skipped = 0;
        $apiFailed = 0;

        foreach ($models->chunk(self::BATCH_SIZE)->values() as $index => $batch) {
            $batchNo = $index + 1;
            $this->line('── バッチ '.$batchNo.'（'.$batch->count().'件）');

            $map = $this->callClaudeApi($apiKey, $batch->map(fn (BikeModel $m): array => [
                'id' => $m->id,
                'name' => $m->name,
                'manufacturer' => $m->manufacturer->name ?? '不明',
            ])->values()->all());

            if ($map === null) {
                $apiFailed += $batch->count();
                foreach ($batch as $model) {
                    $rows[] = $this->row($model, '', 'API失敗');
                }

                continue;
            }

            foreach ($batch as $model) {
                $proposal = trim((string) ($map[(string) $model->id] ?? ''));
                $reason = $this->rejectReason($model->name, $proposal);

                if ($reason !== null) {
                    $skipped++;
                    $rows[] = $this->row($model, $proposal, $reason);

                    continue;
                }

                $rows[] = $this->row($model, $proposal, 'OK');

                if ($isExecute) {
                    // ★ display_name だけを更新する（name / slug は触らない）
                    $model->display_name = $proposal;
                    $model->save();
                    $updated++;
                }
            }

            if ($batchNo < (int) ceil($models->count() / self::BATCH_SIZE)) {
                sleep(self::SLEEP_SECONDS);
            }
        }

        $path = $this->writeTsv($rows, $isDryRun);

        $this->newLine();
        $this->info('===== 結果 =====');
        $this->info('生成できた（OK）: '.count(array_filter($rows, fn (array $r) => $r['判定'] === 'OK')).'件');
        $this->info('採用しなかった: '.$skipped.'件（理由はTSVの判定列）');
        if ($apiFailed > 0) {
            $this->warn('API失敗: '.$apiFailed.'件（もう一度流せば埋まります）');
        }
        if ($isExecute) {
            $this->info('display_name を更新: '.$updated.'件');
        } else {
            $this->warn('dry-run のため1件も更新していません。一覧を確認してから --execute してください。');
        }
        $this->line('一覧: '.$path);

        // 先頭20件だけ画面にも出す
        $this->newLine();
        $this->table(
            ['ID', 'メーカー', 'いまの name', '生成案', '掲載', '判定'],
            array_map(fn (array $r) => [$r['id'], $r['メーカー'], $r['name'], $r['生成案'], $r['掲載台数'], $r['判定']],
                array_slice($rows, 0, 20))
        );

        return self::SUCCESS;
    }

    /**
     * dry-run で出したTSVの「判定=OK」の行だけを適用する。AIは呼ばない。
     *
     * ★ 適用前にもう一度 rejectReason を通す（TSVを手で直したときの事故を防ぐ）。
     * ★ display_name が既に入っている車種は飛ばす（あとから人が入れた値を上書きしない）。
     */
    private function applyFromTsv(string $path, bool $isExecute): int
    {
        if (! is_file($path)) {
            $this->error('TSVが見つかりません: '.$path);

            return self::FAILURE;
        }

        $applied = 0;
        $skipped = 0;
        $rows = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (str_starts_with($line, '#') || str_starts_with($line, 'ID')) {
                continue;
            }

            $cols = explode("\t", $line);
            if (count($cols) < 6) {
                continue;
            }

            [$id, $maker, $name, $proposal, $listings, $verdict] = $cols;

            if (trim($verdict) !== 'OK') {
                $skipped++;

                continue;
            }

            $model = BikeModel::with('manufacturer')->find((int) $id);
            if ($model === null) {
                $this->warn('  車種が見つかりません（ID '.$id.'）');
                $skipped++;

                continue;
            }

            // TSVの行が今のDBと食い違っていたら触らない
            if ($model->name !== $name) {
                $this->warn('  name が変わっています（ID '.$id.'）: TSV「'.$name.'」/ DB「'.$model->name.'」');
                $skipped++;

                continue;
            }
            if (trim((string) $model->display_name) !== '') {
                $skipped++;

                continue;
            }

            $reason = $this->rejectReason($model->name, trim($proposal));
            if ($reason !== null) {
                $this->warn('  採用しません（ID '.$id.'・'.$reason.'）');
                $skipped++;

                continue;
            }

            $rows[] = $this->row($model, trim($proposal), 'OK');

            if ($isExecute) {
                $model->display_name = trim($proposal);
                $model->save();
                $applied++;
            }
        }

        $this->info('TSVから適用: '.($isExecute ? $applied.'件を更新' : count($rows).'件が対象（dry-run）'));
        if ($skipped > 0) {
            $this->warn('飛ばした行: '.$skipped.'件');
        }

        return self::SUCCESS;
    }

    /**
     * 対象: display_name が空（null・空文字・空白のみ）で、name に英字を含む車種。
     *
     * ★ 英字を含まない車種（例「ゼファー」）は小文字問題が起きないので対象にしない。
     * ★ 並びは掲載台数の多い順（直す価値の大きい順）。
     *
     * @return \Illuminate\Support\Collection<int, BikeModel>
     */
    private function targets(int $minListings, ?int $limit): \Illuminate\Support\Collection
    {
        $rows = BikeModel::query()
            ->with('manufacturer')
            ->withCount('listings')
            ->where(function ($q): void {
                $q->whereNull('display_name')->orWhereRaw("TRIM(display_name) = ''");
            })
            // ★ HAVING は使わない（SQLite が「集約でない HAVING」を拒む＝テストが動かない）。
            //   件数の条件は whereHas の件数指定で WHERE 側に出す。
            ->when($minListings > 0, fn ($q) => $q->whereHas('listings', null, '>=', $minListings))
            ->orderByDesc('listings_count')
            ->orderBy('id')
            ->get()
            // ★ 「英字を含む」の判定はPHP側で行う。REGEXP はMySQL専用で、
            //   SQLite（テスト）には無い。対象は多くないので取ってから絞る。
            ->filter(fn (BikeModel $m): bool => preg_match('/[A-Za-z]/', (string) $m->name) === 1)
            ->values();

        return $limit !== null ? $rows->take($limit)->values() : $rows;
    }

    /**
     * 採用しない理由。採用してよければ null。
     *
     * ★ AIが別の車種名に書き換えていないかを機械で確かめる。
     *   大文字小文字・空白・区切り（・/-）を無視して同じ文字列なら「表記ゆれ」とみなして採用。
     *   それ以外は採用しない（勝手な改名・翻訳・余計な付け足しを入れないため）。
     */
    private function rejectReason(string $name, string $proposal): ?string
    {
        if ($proposal === '' || strtolower($proposal) === 'null') {
            return 'AIが判断できず';
        }

        if ($proposal === $name) {
            return '今と同じ（直す必要なし）';
        }

        if (mb_strlen($proposal) > 100) {
            return '長すぎる';
        }

        if (! $this->sameName($name, $proposal)) {
            return '別の名前になっている（採用しない）';
        }

        return null;
    }

    /** 大文字小文字・空白・区切り記号を無視して同じ名前か。 */
    private function sameName(string $a, string $b): bool
    {
        $normalize = static function (string $s): string {
            $s = mb_strtolower($s);
            $s = str_replace(['　', ' ', '-', '−', 'ー', '・', '/', '('.')'], '', $s);

            return preg_replace('/[\s\-・（）()]/u', '', $s) ?? $s;
        };

        return $normalize($a) === $normalize($b);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(BikeModel $model, string $proposal, string $verdict): array
    {
        return [
            'id' => $model->id,
            'メーカー' => $model->manufacturer->name ?? '不明',
            'name' => $model->name,
            '生成案' => $proposal,
            '掲載台数' => (int) ($model->listings_count ?? 0),
            '判定' => $verdict,
        ];
    }

    /**
     * Claude APIに表記を作らせる。id => 表記 のマップ。失敗は null。
     *
     * @param  array<int, array{id: int, name: string, manufacturer: string}>  $items
     * @return array<string, string>|null
     */
    private function callClaudeApi(string $apiKey, array $items): ?array
    {
        $itemList = collect($items)
            ->map(fn (array $item): string => "{$item['id']}: [{$item['manufacturer']}] {$item['name']}")
            ->implode("\n");

        $systemPrompt = <<<'PROMPT'
あなたは日本のバイク（オートバイ）の車種名に精通した編集者です。
与えられた車種名は、データベースに小文字で保存された「正規化された名前」です。
これを「画面に表示するための正しい表記」に直してください。

ルール：
1. 車種名そのものは変えない。大文字小文字・空白・区切りの表記だけを直す。
   例: cb400スーパーフォア → CB400スーパーフォア
       xl1200x フォーティエイト → XL1200X フォーティエイト
       v−ストローム250sx → V−ストローム250SX
2. メーカーの公式表記が分かるものは、それに合わせる。
   例: e-clutch → E-Clutch, dio110 → Dio110, ninja h2 → Ninja H2
3. 日本語（カタカナ・漢字）の部分はそのまま残す。英訳しない。
   例: ct125ハンターカブ → CT125ハンターカブ（× CT125 Hunter Cub）
4. 単語を足さない・消さない。メーカー名を頭に付けない。
   例: レブル250 sエディション → レブル250 Sエディション（× Honda レブル250 Sエディション）
5. 表記に確信が持てない場合は "null" と答える（無理に大文字化しない）。

JSON形式で返答してください。キーはID（文字列）、値は表示用の表記です。
例: {"123": "CB400スーパーフォア", "456": "E-Clutch", "789": "null"}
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
                'messages' => [
                    ['role' => 'user', 'content' => "以下の車種名を表示用の表記に直してください:\n\n{$itemList}"],
                ],
            ]);

            if (! $response->successful()) {
                Log::error('FillBikeModelDisplayNames: API error', [
                    'status' => $response->status(),
                    'body' => mb_substr($response->body(), 0, 500),
                ]);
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

            Log::error('FillBikeModelDisplayNames: JSON parse failed', ['text' => mb_substr($text, 0, 500)]);
            $this->error('  JSONパースに失敗しました');

            return null;
        } catch (\Throwable $e) {
            Log::error('FillBikeModelDisplayNames: Exception', ['error' => $e->getMessage()]);
            $this->error('  例外: '.$e->getMessage());

            return null;
        }
    }

    /**
     * 一覧をTSVに書き出してパスを返す。
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function writeTsv(array $rows, bool $isDryRun): string
    {
        $path = trim((string) ($this->option('out') ?? '')) !== ''
            ? (string) $this->option('out')
            : storage_path('logs/display-names-'.now()->format('Ymd').($isDryRun ? '-dryrun' : '-applied').'.tsv');

        $lines = [
            '# bike_models.display_name の生成案'.($isDryRun ? '（dry-run・DBは変更していない）' : '（本実行）'),
            '# name / slug は変更していない（URLと検索インデックスは不変）',
            implode("\t", ['ID', 'メーカー', 'いまのname', '生成案', '掲載台数', '判定']),
        ];

        foreach ($rows as $r) {
            $lines[] = implode("\t", [
                (string) $r['id'],
                (string) $r['メーカー'],
                (string) $r['name'],
                (string) $r['生成案'],
                (string) $r['掲載台数'],
                (string) $r['判定'],
            ]);
        }

        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }
}
