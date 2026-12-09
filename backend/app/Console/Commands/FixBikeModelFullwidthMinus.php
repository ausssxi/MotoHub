<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BikeModel;
use App\Models\Listing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 車種名に混ざった全角マイナス（− U+2212 / － U+FF0D）を半角ハイフンに直す。
 *
 * 「NS−1」「YZF−R25」のように、取り込み元の表記がそのまま入っている。見た目はほぼ同じだが
 *   ・検索（Meilisearch の bike_model_name は bike_models.name から作る）で「NS-1」と打つと当たらない
 *   ・品番ページや別名表の照合でも別物として扱われる
 * ため、半角に揃える。
 *
 * ★ 既定は dry-run。`--execute` のときだけ書き込む。
 * ★ name を変えると検索インデックスの中身が変わるので、その車種の出品に needs_reindex を立てる
 *   （`scout:sync-flagged` で差分同期される）。
 * ★ 直した結果、同じメーカーに同名の車種が別にできてしまう行はスキップする。
 *   先に統合（model:dedup / model:merge-pairs）が必要で、ここで勝手に名前を重ねない。
 * ★ slug は変えない（URLが変わるため）。slug は元から半角で入っている。
 */
final class FixBikeModelFullwidthMinus extends Command
{
    protected $signature = 'bike-model:fix-fullwidth-minus
        {--models= : 対象を id か slug で絞る（カンマ区切り。既定は全件）}
        {--dry-run : 検出のみ（既定動作。明示用）}
        {--execute : 実際に書き換える}
        {--limit=50 : 画面に出す件数}';

    protected $description = '車種名の全角マイナスを半角ハイフンに直す（既定dry-run。--execute で書き換え）';

    /** 直す対象の文字（全角マイナス・全角ハイフンマイナス） */
    private const TARGETS = ['−', '－'];

    public function handle(): int
    {
        $only = collect(explode(',', (string) $this->option('models')))
            ->map(fn (string $v) => trim($v))->filter()->values()->all();

        $models = BikeModel::query()
            ->whereNull('merged_into_id')
            ->with('manufacturer:id,name,slug')
            ->get(['id', 'manufacturer_id', 'name', 'display_name', 'slug'])
            ->filter(fn (BikeModel $m) => $this->hasTarget((string) $m->name) || $this->hasTarget((string) $m->display_name))
            ->when($only !== [], fn ($c) => $c->filter(
                fn (BikeModel $m) => in_array((string) $m->id, $only, true) || in_array((string) $m->slug, $only, true)
            ))
            ->values();

        if ($models->isEmpty()) {
            $this->warn('全角マイナスを含む車種は見つかりませんでした。');

            return self::SUCCESS;
        }

        $execute = (bool) $this->option('execute');

        // 直した名前が、同じメーカーの別の車種とぶつからないか先に調べる
        $plans = [];
        $conflicts = [];
        foreach ($models as $model) {
            $newName = $this->fix((string) $model->name);
            $newDisplay = $model->display_name === null ? null : $this->fix((string) $model->display_name);

            $clash = BikeModel::query()
                ->whereNull('merged_into_id')
                ->where('manufacturer_id', $model->manufacturer_id)
                ->where('id', '!=', $model->id)
                ->where('name', $newName)
                ->first(['id', 'name']);

            if ($clash !== null) {
                $conflicts[] = ['model' => $model, 'new_name' => $newName, 'clash' => $clash];

                continue;
            }

            $plans[] = [
                'model' => $model,
                'new_name' => $newName,
                'new_display' => $newDisplay,
                'listings' => Listing::where('bike_model_id', $model->id)->count(),
            ];
        }

        $this->newLine();
        $this->line('===== 全角マイナスの修正（'.($execute ? 'このあと書き換えます' : 'DB変更なし').'） =====');
        $this->line(sprintf('  対象の車種: %d件 / 衝突でスキップ: %d件', count($plans), count($conflicts)));
        $this->line(sprintf('  再インデックスが必要な出品: %d件', array_sum(array_column($plans, 'listings'))));

        $this->newLine();
        $this->table(
            ['ID', 'メーカー', 'いまの name', '直した name', 'display_name', '出品'],
            collect($plans)->take((int) $this->option('limit'))->map(fn (array $p) => [
                $p['model']->id,
                $p['model']->manufacturer->name ?? '?',
                $p['model']->name,
                $p['new_name'],
                (string) $p['model']->display_name.($p['new_display'] !== null && $p['new_display'] !== $p['model']->display_name ? ' → '.$p['new_display'] : ''),
                $p['listings'],
            ])->all()
        );

        if ($conflicts !== []) {
            $this->newLine();
            $this->warn('----- 直すと同名になる車種（スキップ。先に統合が必要） -----');
            foreach ($conflicts as $c) {
                $this->line(sprintf('    id=%d 「%s」→「%s」 は id=%d 「%s」とぶつかる',
                    $c['model']->id, $c['model']->name, $c['new_name'], $c['clash']->id, $c['clash']->name));
            }
        }

        if (! $execute) {
            $this->newLine();
            $this->warn('※ ドライランです。書き換えるには --execute を付けてください。');

            return self::SUCCESS;
        }

        $updated = 0;
        $flagged = 0;
        DB::transaction(function () use ($plans, &$updated, &$flagged) {
            foreach ($plans as $p) {
                /** @var BikeModel $model */
                $model = $p['model'];
                $model->name = $p['new_name'];
                if ($p['new_display'] !== null) {
                    $model->display_name = $p['new_display'];
                }
                $model->save();
                $updated++;

                // 検索インデックスの bike_model_name が変わるので差分同期の対象にする
                $flagged += Listing::where('bike_model_id', $model->id)->update(['needs_reindex' => true]);
            }
        });

        $this->newLine();
        $this->info("書き換えました: 車種 {$updated}件 / 再インデックス対象の出品 {$flagged}件");
        $this->line('次の手順（本番コンテナ内）:');
        $this->line('  php artisan scout:sync-flagged        # 検索インデックスの差分同期');
        $this->line('  php artisan cache:warm-models --all   # 車種ページのキャッシュ再生成');

        return self::SUCCESS;
    }

    private function hasTarget(string $value): bool
    {
        foreach (self::TARGETS as $char) {
            if (str_contains($value, $char)) {
                return true;
            }
        }

        return false;
    }

    private function fix(string $value): string
    {
        return str_replace(self::TARGETS, '-', $value);
    }
}
