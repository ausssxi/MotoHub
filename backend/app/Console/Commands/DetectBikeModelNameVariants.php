<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Support\BikeModelNameVariants;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * 同じ車種が「英語名」と「カタカナ名」で別レコードになっているものを検出する。
 *
 * ★ このコマンドは **DBに一切書き込まない**（検出とファイル出力だけ）。
 *   統合は人がTSVを確認したうえで `model:merge-pairs`（1組ずつ承認）に渡して行う。
 *
 * 流れ
 *   1. php artisan model:name-variants
 *        → 候補のTSVを出す。統合先（canonical）は「在庫の多い方」を機械的に入れてある
 *   2. TSVを開いて、統合してよい行の「承認」列に y を入れる
 *        → 統合先を入れ替えたいときは「統合先ID」と「統合元ID」の数字を入れ替える
 *   3. php artisan model:name-variants --from-tsv=<確認したTSV>
 *        → model:merge-pairs に渡すCSV（canonical_id,dupe_id）を書き出す
 *   4. php artisan model:merge-pairs <CSV>                          # ドライラン
 *      php artisan model:merge-pairs <CSV> --execute --i-have-a-backup   # 1組ずつ承認して統合
 *
 * 検出の考え方は App\Support\BikeModelNameVariants（カタカナ語を英語へ置換してから比較）。
 * 対応表に無いカタカナ語は拾えない＝ここで出る件数が「全部」ではない。語を足せば増える。
 */
final class DetectBikeModelNameVariants extends Command
{
    protected $signature = 'model:name-variants
        {--min-stock=0 : 在庫合計がこの数以上の組だけ出す}
        {--limit=50 : 画面に出す組数（TSVには全件書く）}
        {--out= : TSVの出力先（既定 storage/logs/model-name-variants-YYYYMMDD.tsv）}
        {--from-tsv= : 承認済みTSVを読み、model:merge-pairs 用のCSVを書き出す}
        {--to-csv= : --from-tsv の出力先（既定 storage/logs/model-merge-pairs-YYYYMMDD.csv）}';

    protected $description = '英語名/カタカナ名で分かれている車種を検出してTSVに出す（DB書き込みなし。統合は model:merge-pairs）';

    /** TSVの列（--from-tsv で読み戻すときもこの順を前提にする） */
    private const COLUMNS = [
        '承認', '統合先ID', '統合先name', '統合先在庫', '統合元ID', '統合元name', '統合元在庫', 'メーカー', 'キー', '備考',
    ];

    public function handle(): int
    {
        if ($this->option('from-tsv') !== null) {
            return $this->convertToCsv((string) $this->option('from-tsv'));
        }

        return $this->detect();
    }

    // ───────────────────────── 検出（read-only） ─────────────────────────

    private function detect(): int
    {
        $minStock = (int) $this->option('min-stock');

        $models = BikeModel::query()
            ->whereNull('merged_into_id')
            ->with('manufacturer:id,name')
            ->withCount(['listings' => fn ($q) => $q->active()])
            ->get();

        $groups = $models
            ->groupBy(fn (BikeModel $m) => $m->manufacturer_id.'|'.BikeModelNameVariants::key((string) $m->name))
            ->filter(fn (Collection $g, string $key) => $g->count() > 1 && ! str_ends_with($key, '|'))
            // 「かなの名前」と「かなを含まない名前」が混ざっている組だけ＝英語/カタカナで割れているもの
            ->filter(function (Collection $g): bool {
                $kana = $g->filter(fn (BikeModel $m) => BikeModelNameVariants::hasKana((string) $m->name))->count();

                return $kana > 0 && $kana < $g->count();
            })
            ->map(fn (Collection $g, string $key) => $this->buildGroup($g, $key))
            ->filter(fn (array $e) => $e['total_stock'] >= $minStock)
            ->sortByDesc('total_stock')
            ->values();

        if ($groups->isEmpty()) {
            $this->warn('候補はありませんでした（対応表に無いカタカナ語は拾えません）。');
        }

        $rows = $groups->flatMap(fn (array $e) => $this->rowsFor($e))->values();

        // 画面表示（在庫合計の多い順・--limit 組まで）
        $this->newLine();
        $this->line('===== 英語名/カタカナ名で分かれている車種の候補（DB変更なし） =====');
        $this->table(
            ['合計', 'メーカー', '統合先(在庫)', '統合元(在庫)', '備考'],
            $groups->take((int) $this->option('limit'))->map(fn (array $e) => [
                $e['total_stock'],
                $e['manufacturer'],
                sprintf('%s (%d) id=%d', $e['canonical']->name, $e['canonical']->listings_count, $e['canonical']->id),
                $e['dupes']->map(fn (BikeModel $d) => sprintf('%s (%d) id=%d', $d->name, $d->listings_count, $d->id))->implode(' / '),
                implode(' ', $e['notes']),
            ])->all()
        );

        $path = $this->resolvePath((string) ($this->option('out') ?? ''), 'model-name-variants-'.now()->format('Ymd').'.tsv');
        $this->writeTsv($path, $rows->all());

        $this->newLine();
        $this->info(sprintf('候補 %d組 / %d車種（TSVは %d行）', $groups->count(), $groups->sum(fn (array $e) => $e['members']->count()), $rows->count()));
        $this->line('  TSV: '.$path);
        $this->newLine();
        $this->line('次の手順:');
        $this->line('  1) TSVを開いて、統合してよい行の「承認」列に y を入れる');
        $this->line('     （統合先を変えたいときは「統合先ID」と「統合元ID」の数字を入れ替える）');
        $this->line('  2) php artisan model:name-variants --from-tsv='.$path);
        $this->line('  3) php artisan model:merge-pairs <出力されたCSV>                        # ドライラン');
        $this->line('     php artisan model:merge-pairs <出力されたCSV> --execute --i-have-a-backup  # 1組ずつ承認');

        return self::SUCCESS;
    }

    /**
     * 1グループ分の評価。canonical は「在庫の多い方」。同数なら id の小さい方（先にあったレコード）。
     *
     * @param  Collection<int, BikeModel>  $g
     * @return array{members:Collection, canonical:BikeModel, dupes:Collection, total_stock:int, manufacturer:string, key:string, notes:array<int, string>}
     */
    private function buildGroup(Collection $g, string $key): array
    {
        // PHP 8 のソートは安定なので、id昇順 → 在庫降順 の二段で「在庫最多・同数ならid最小」になる
        $canonical = $g->sortBy('id')->sortByDesc('listings_count')->first();

        $dupes = $g->reject(fn (BikeModel $m) => $m->id === $canonical->id)->values();

        $notes = [];
        $disp = $g->pluck('displacement')->reject(fn ($v) => $v === null)->unique();
        if ($disp->count() > 1) {
            // 別車種の疑い。model:dedup では auto から外す条件。ここでは消さずに印をつける
            $notes[] = '⚠️排気量不一致('.$disp->sort()->implode('/').')';
        }
        if ($dupes->contains(fn (BikeModel $d) => $d->listings_count === $canonical->listings_count)) {
            $notes[] = '在庫同数(統合先は要確認)';
        }
        if ($g->count() > 2) {
            $notes[] = '3件以上の組';
        }

        return [
            'members' => $g->values(),
            'canonical' => $canonical,
            'dupes' => $dupes,
            'total_stock' => (int) $g->sum('listings_count'),
            'manufacturer' => $canonical->manufacturer->name ?? '(不明)',
            'key' => explode('|', $key, 2)[1] ?? '',
            'notes' => $notes,
        ];
    }

    /**
     * TSVの行（1 dupe = 1行。3件以上の組は複数行になる）。
     *
     * @param  array<string, mixed>  $e
     * @return array<int, array<int, string>>
     */
    private function rowsFor(array $e): array
    {
        /** @var BikeModel $c */
        $c = $e['canonical'];

        return $e['dupes']->map(fn (BikeModel $d): array => [
            '',                                   // 承認（人が y を入れる）
            (string) $c->id,
            $this->clean((string) $c->name),
            (string) $c->listings_count,
            (string) $d->id,
            $this->clean((string) $d->name),
            (string) $d->listings_count,
            $this->clean((string) $e['manufacturer']),
            $this->clean((string) $e['key']),
            $this->clean(implode(' ', $e['notes'])),
        ])->all();
    }

    // ───────────────────────── TSV → CSV（これも書き込みはファイルだけ） ─────────────────────────

    private function convertToCsv(string $tsvPath): int
    {
        if (! is_file($tsvPath) || ! is_readable($tsvPath)) {
            $this->error("TSVを読めません: {$tsvPath}");

            return self::FAILURE;
        }

        $pairs = [];
        $skips = [];
        $lines = file($tsvPath, FILE_IGNORE_NEW_LINES) ?: [];

        foreach ($lines as $i => $raw) {
            $lineNo = $i + 1;
            $line = rtrim((string) $raw, "\r");
            if (trim($line) === '' || str_starts_with(trim($line), '#')) {
                continue;
            }
            $cols = explode("\t", $line);
            if (($cols[0] ?? '') === self::COLUMNS[0]) {
                continue; // ヘッダー
            }
            if (count($cols) < 5) {
                $skips[] = "L{$lineNo}: 列が足りません（タブ区切りのまま保存してください）";

                continue;
            }

            $approved = mb_strtolower(trim($cols[0]));
            if ($approved === '') {
                continue; // 未承認は黙って飛ばす（TSVには候補が全部入っているため）
            }
            if ($approved !== 'y') {
                $skips[] = "L{$lineNo}: 承認列が「{$cols[0]}」（統合するなら y）";

                continue;
            }

            $canonicalId = trim($cols[1]);
            $dupeId = trim($cols[4]);
            if (! ctype_digit($canonicalId) || ! ctype_digit($dupeId)) {
                $skips[] = "L{$lineNo}: IDが数字ではありません（統合先={$canonicalId} 統合元={$dupeId}）";

                continue;
            }

            $pairs[] = ['canonical' => (int) $canonicalId, 'dupe' => (int) $dupeId, 'line' => $lineNo];
        }

        // DBと突き合わせ（存在・統合済み・同一IDをここで弾く。merge-pairs 側でも再確認される）
        $ids = collect($pairs)->flatMap(fn (array $p) => [$p['canonical'], $p['dupe']])->unique()->all();
        $models = BikeModel::query()->whereIn('id', $ids)->get(['id', 'name', 'merged_into_id'])->keyBy('id');

        $valid = [];
        foreach ($pairs as $p) {
            $c = $models->get($p['canonical']);
            $d = $models->get($p['dupe']);
            if ($c === null || $d === null) {
                $skips[] = "L{$p['line']}: 存在しないid（".($c === null ? "統合先={$p['canonical']} " : '').($d === null ? "統合元={$p['dupe']}" : '').'）';

                continue;
            }
            if ($c->id === $d->id) {
                $skips[] = "L{$p['line']}: 統合先と統合元が同じid（{$c->id}）";

                continue;
            }
            if ($c->merged_into_id !== null) {
                $skips[] = "L{$p['line']}: 統合先(id={$c->id})は既に統合済み（merged_into_id={$c->merged_into_id}）";

                continue;
            }
            if ($d->merged_into_id !== null) {
                $skips[] = "L{$p['line']}: 統合元(id={$d->id})は既に統合済み（merged_into_id={$d->merged_into_id}）";

                continue;
            }
            $valid[] = ['canonical' => $c, 'dupe' => $d];
        }

        if ($skips !== []) {
            $this->newLine();
            $this->warn('----- スキップ ('.count($skips).'件) -----');
            foreach ($skips as $s) {
                $this->line('    '.$s);
            }
        }

        if ($valid === []) {
            $this->newLine();
            $this->warn('承認された有効な行がありません（承認列に y を入れてください）。CSVは作りません。');

            return self::SUCCESS;
        }

        $csvPath = $this->resolvePath((string) ($this->option('to-csv') ?? ''), 'model-merge-pairs-'.now()->format('Ymd').'.csv');
        $out = ['# canonical_id,dupe_id （model:merge-pairs 用）', '# 元: '.$tsvPath];
        foreach ($valid as $v) {
            // ★ 名前は「前の行のコメント」として置く。model:merge-pairs のパーサは
            //   行頭 # を無視する一方、行末コメントは形式不正として弾くため。
            $out[] = sprintf('# %s(id=%d) ← %s(id=%d)', $v['canonical']->name, $v['canonical']->id, $v['dupe']->name, $v['dupe']->id);
            $out[] = sprintf('%d,%d', $v['canonical']->id, $v['dupe']->id);
        }
        $this->put($csvPath, implode(PHP_EOL, $out).PHP_EOL);

        $this->newLine();
        $this->info(count($valid).'組を書き出しました: '.$csvPath);
        $this->line('次の手順:');
        $this->line('  php artisan model:merge-pairs '.$csvPath.'                        # ドライラン');
        $this->line('  php artisan model:merge-pairs '.$csvPath.' --execute --i-have-a-backup  # 1組ずつ承認');

        return self::SUCCESS;
    }

    // ───────────────────────── ファイル ─────────────────────────

    /** @param  array<int, array<int, string>>  $rows */
    private function writeTsv(string $path, array $rows): void
    {
        $lines = [implode("\t", self::COLUMNS)];
        foreach ($rows as $row) {
            $lines[] = implode("\t", $row);
        }
        $this->put($path, implode(PHP_EOL, $lines).PHP_EOL);
    }

    private function put(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($path, $contents);
    }

    /** --out / --to-csv が未指定なら storage/logs に既定名で置く。 */
    private function resolvePath(string $given, string $default): string
    {
        return $given !== '' ? $given : storage_path('logs/'.$default);
    }

    /** TSV/CSVを壊さないようタブと改行を落とす。 */
    private function clean(string $value): string
    {
        return trim((string) preg_replace('/[\t\r\n]+/', ' ', $value));
    }
}
