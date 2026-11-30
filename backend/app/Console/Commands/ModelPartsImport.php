<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Models\BlogPost;
use App\Models\ModelPart;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 車種ごとの「確認済み部品」CSVの取り込み（model_parts）。
 *
 * 取り込み戦略は fitments:import と同じ思想：**車種×系統(system)単位の全置換**。
 * CSVが source of truth なので、同じCSVを何度流しても結果が同じ（冪等）。
 *
 * ★ 既定は dry-run（DBを書き換えない）。書き込むときだけ --apply を付ける。
 * ★ 入れるのは内田が確かめた事実だけ。品番をこちらで補完したり、AIに作らせたりしない。
 * ★ モール由来のデータ（価格・在庫・商品URL・画像）は列として受け取らない。
 *
 * CSVの列（列順には依存しない・列名で見る）:
 *   必須 … bike_model_id, model_slug_check, system, name_ja, maker, kind, part_number
 *   任意 … name_en, quantity, frame_code, year_range, spec, blog_post_slug,
 *          source_1_name, source_1_url, source_2_name, source_2_url,
 *          note_public, note_internal, display_order, verified_at, verified_by
 */
final class ModelPartsImport extends Command
{
    protected $signature = 'parts:import-model-parts {path} {--apply : 実際にDBへ書き込む（既定はdry-run）}';

    protected $description = '車種の確認済み部品CSVを取り込む（車種×系統で全置換・既定はdry-run）';

    private const REQUIRED_COLUMNS = [
        'bike_model_id', 'model_slug_check', 'system', 'name_ja', 'maker', 'kind', 'part_number',
    ];

    private const ALLOWED_KINDS = ['oem', 'aftermarket', 'standard'];

    /** @var array<int,string> */
    private array $warnings = [];

    public function handle(): int
    {
        $path = (string) $this->argument('path');
        $apply = (bool) $this->option('apply');

        if (! is_file($path) || ! is_readable($path)) {
            $this->error("CSVが読めません: {$path}");

            return self::FAILURE;
        }

        $handle = fopen($path, 'r');
        $header = fgetcsv($handle);
        if (! is_array($header)) {
            fclose($handle);
            $this->error('CSVヘッダが読めません。');

            return self::FAILURE;
        }

        $header = array_map(fn ($h) => trim((string) $h), $header);
        $colIndex = array_flip($header);
        $headerCount = count($header);

        $missing = array_diff(self::REQUIRED_COLUMNS, array_keys($colIndex));
        if ($missing !== []) {
            fclose($handle);
            $this->error('必須列が不足しています: '.implode(', ', $missing));

            return self::FAILURE;
        }

        $rows = [];
        $lineNo = 1;
        while (($cols = fgetcsv($handle)) !== false) {
            $lineNo++;
            if (count($cols) === 1 && trim((string) $cols[0]) === '') {
                continue;
            }

            $row = $this->validateRow($cols, $lineNo, $colIndex, $headerCount);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        fclose($handle);

        if ($rows === []) {
            $this->warn('取り込める行がありませんでした。');
            $this->printWarnings();

            return $this->warnings === [] ? self::SUCCESS : 2;
        }

        // 車種×系統でグループ化（全置換の単位）
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['attributes']['bike_model_id'].'|'.$row['attributes']['system']][] = $row;
        }

        $planRows = [];
        $imported = 0;
        $published = 0;

        DB::beginTransaction();
        try {
            foreach ($groups as $key => $groupRows) {
                [$modelId, $system] = explode('|', $key);

                $deleteCount = ModelPart::where('bike_model_id', $modelId)->where('system', $system)->count();
                ModelPart::where('bike_model_id', $modelId)->where('system', $system)->delete();

                foreach ($groupRows as $row) {
                    ModelPart::create($row['attributes']);
                    $imported++;
                    if ($row['attributes']['verified_at'] !== null) {
                        $published++;
                    }
                }

                $planRows[] = [
                    $groupRows[0]['model_name'],
                    $system,
                    $deleteCount,
                    count($groupRows),
                ];
            }

            if ($apply) {
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('取り込み中にエラー: '.$e->getMessage());

            return self::FAILURE;
        }

        if (! $apply) {
            $this->comment('=== DRY-RUN（DBは変更していません。書き込むには --apply）===');
        }
        $this->table(['車種', '系統', 'delete', 'insert'], $planRows);
        $this->info("取込行数: {$imported} / 公開対象(verified): {$published} / skip: ".count($this->warnings));

        if ($published === 0) {
            $this->comment('※ verified_at が空の行は公開されません（ページは404のまま）。');
        }

        $this->printWarnings();

        return $this->warnings === [] ? self::SUCCESS : 2;
    }

    /**
     * 1行を検証して属性配列にする。異常な行は警告を残して null（＝skip）。
     *
     * @return array{model_name: string, attributes: array<string, mixed>}|null
     */
    private function validateRow(array $cols, int $lineNo, array $colIndex, int $headerCount): ?array
    {
        if (count($cols) !== $headerCount) {
            $this->warnings[] = "行{$lineNo}: 列数不一致（".count($cols)."/{$headerCount}）→ skip";

            return null;
        }

        $get = fn (string $name): string => isset($colIndex[$name], $cols[$colIndex[$name]])
            ? trim((string) $cols[$colIndex[$name]])
            : '';

        $modelId = $get('bike_model_id');
        if (! ctype_digit($modelId)) {
            $this->warnings[] = "行{$lineNo}: bike_model_id が数値ではない（{$modelId}）→ skip";

            return null;
        }

        $model = BikeModel::find((int) $modelId);
        if (! $model) {
            $this->warnings[] = "行{$lineNo}: bike_model_id={$modelId} の車種が無い → skip";

            return null;
        }

        // 取り違え防止。CSVに書いた slug と実データが食い違ったら入れない
        $slugCheck = $get('model_slug_check');
        if ($slugCheck !== '' && $slugCheck !== (string) $model->slug) {
            $this->warnings[] = "行{$lineNo}: model_slug_check 不一致（CSV: {$slugCheck} / DB: {$model->slug}）→ skip";

            return null;
        }

        $system = $get('system');
        if (! array_key_exists($system, config('parts_systems', []))) {
            $this->warnings[] = "行{$lineNo}: 未定義の system（{$system}）→ skip。config/parts_systems.php に足すこと";

            return null;
        }

        $kind = $get('kind');
        if (! in_array($kind, self::ALLOWED_KINDS, true)) {
            $this->warnings[] = "行{$lineNo}: kind は ".implode('/', self::ALLOWED_KINDS)." のいずれか（{$kind}）→ skip";

            return null;
        }

        $partNumber = $get('part_number');
        if ($partNumber === '') {
            $this->warnings[] = "行{$lineNo}: part_number が空 → skip";

            return null;
        }

        $nameJa = $get('name_ja');
        if ($nameJa === '') {
            $this->warnings[] = "行{$lineNo}: name_ja が空 → skip";

            return null;
        }

        // 作業記録の紐付け。slug で指定し、公開記事が無ければ警告のうえ null で取り込む
        $blogPostId = null;
        $blogSlug = $get('blog_post_slug');
        if ($blogSlug !== '') {
            $post = BlogPost::where('slug', $blogSlug)->first();
            if ($post) {
                $blogPostId = $post->id;
            } else {
                $this->warnings[] = "行{$lineNo}: blog_post_slug={$blogSlug} の記事が無い → 紐付けなしで取り込み";
            }
        }

        $spec = $get('spec');
        $specValue = null;
        if ($spec !== '') {
            $decoded = json_decode($spec, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $specValue = $decoded;
            } else {
                $this->warnings[] = "行{$lineNo}: spec がJSONとして読めない → spec なしで取り込み";
            }
        }

        $verifiedAt = $get('verified_at');
        if ($verifiedAt !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $verifiedAt)) {
            $this->warnings[] = "行{$lineNo}: verified_at の形式が YYYY-MM-DD ではない（{$verifiedAt}）→ 未検証として取り込み";
            $verifiedAt = '';
        }

        $quantity = $get('quantity');

        return [
            'model_name' => (string) ($model->display_name ?: $model->name),
            'attributes' => [
                'bike_model_id' => (int) $modelId,
                'system' => $system,
                'name_ja' => $nameJa,
                'name_en' => $get('name_en') ?: null,
                'maker' => $get('maker'),
                'kind' => $kind,
                'part_number' => $partNumber,
                'part_number_normalized' => ModelPart::normalizePartNumber($partNumber),
                'quantity' => ctype_digit($quantity) && (int) $quantity > 0 ? (int) $quantity : 1,
                'frame_code' => $get('frame_code'),
                'year_range' => $get('year_range'),
                'spec' => $specValue,
                'source_1_name' => $get('source_1_name') ?: null,
                'source_1_url' => $get('source_1_url') ?: null,
                'source_2_name' => $get('source_2_name') ?: null,
                'source_2_url' => $get('source_2_url') ?: null,
                'blog_post_id' => $blogPostId,
                'note_public' => $get('note_public') ?: null,
                'note_internal' => $get('note_internal') ?: null,
                'display_order' => ctype_digit($get('display_order')) ? (int) $get('display_order') : 0,
                'verified_at' => $verifiedAt !== '' ? $verifiedAt : null,
                'verified_by' => $get('verified_by') ?: null,
            ],
        ];
    }

    private function printWarnings(): void
    {
        if ($this->warnings === []) {
            return;
        }

        $this->comment('--- 警告 ---');
        foreach ($this->warnings as $w) {
            $this->line('  '.$w);
        }
    }
}
