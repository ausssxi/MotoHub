<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\EbayPart;
use App\Models\ModelFitment;
use App\Models\ModelPart;
use App\Models\PartPriceSnapshot;
use App\Services\Parts\EbayPartExtractor;
use App\Services\Parts\PartPriceCompareService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * 品番ページがある品番の価格を、1日1回ぶんだけ取り直してスナップショットに貯める。
 *
 *   php artisan parts:price-snapshots                 … 何を取るか見るだけ（既定 dry-run）
 *   php artisan parts:price-snapshots --apply         … 実際に取って貯める
 *   php artisan parts:price-snapshots --limit=20 --apply
 *
 * ■ なぜ要るか
 *   品番ページの「純正の最安の推移」は part_price_snapshots を日ごとに並べたもの。
 *   スナップショットは /parts/compare を人が開いたときにだけ作られるので、
 *   誰も開かない品番はいつまでも1日分のままでグラフが出ない。
 *
 * ■ 取る相手と上限
 *   ★ **品番ページがある品番だけ**（適合車種がある＝ebay_parts / model_parts / model_fitments に
 *     出てくる品番）。どこにも出てこない品番は取らない。
 *   ★ 1日の件数は config('part_number_page.snapshot.daily_limit')（既定300件）。
 *     1品番で楽天＋Yahoo!の1回ずつなので、300件なら1日600回。
 *     モール側の制限は「1日の総量」ではなく「間隔」（楽天=1.1秒 / Yahoo!=1分30件＝2秒）なので、
 *     300件だと Yahoo! の間隔で約10分かかる。件数より先に**時間**が当たる。
 *   ★ 間隔はゲート（RakutenRateGate / YahooRateGate）が共有キャッシュで守るので、
 *     このコマンド側の sleep は既定0でよい（足すと二重に待つ）。
 *   ★ 公式APIだけを使う（HTMLは取りに行かない）。
 *
 * ■ 順番（グラフが出る品番を増やす順）
 *   1日ぶんを半々に分ける（割合は config の fresh_share）。
 *     未取得の品番  … 候補の順（出品数の多い順）
 *     系列がある品番 … まず3日に届いていないもの。どちらも最後に取った日が古い順
 *   こうしないと、系列がある品番ばかり取り続けて未取得が後回しになり続ける。
 *   「今日の分が既にある品番」は飛ばす（同じ日に2回取っても増えない）。
 */
final class PartsPriceSnapshots extends Command
{
    protected $signature = 'parts:price-snapshots
        {--limit= : 取り直す品番の数（既定は config の daily_limit）}
        {--apply : 実際に取得して貯める（既定は dry-run）}
        {--sleep= : 1品番ごとに空ける秒数（既定は config）}';

    protected $description = '品番ページがある品番の価格を1日1回ぶん取り直す（既定 dry-run・1日の上限つき）';

    public function handle(PartPriceCompareService $compare): int
    {
        $apply = (bool) $this->option('apply');
        $limit = max(1, (int) ($this->option('limit') ?: config('part_number_page.snapshot.daily_limit', 300)));
        $sleep = max(0, (int) ($this->option('sleep') ?? config('part_number_page.snapshot.sleep_seconds', 0)));

        $today = Carbon::today()->toDateString();
        $version = (string) config('part_price_compare.version', 'v1');

        // 今日の分が既にある品番（飛ばす）
        $done = PartPriceSnapshot::query()
            ->where('version', $version)
            // ★ whereDate で見る。snapshot_date は date のキャストが付いていて、
            //   SQLite では「2026-12-11 00:00:00」の形で入るため、文字列の一致では当たらない
            ->whereDate('snapshot_date', $today)
            ->pluck('code')
            ->map(fn ($code) => ModelPart::normalizePartNumber((string) $code))
            ->filter()
            ->unique()
            ->all();

        // 既にある系列（品番 => 日数・最後に取った日）
        $series = PartPriceSnapshot::query()
            ->where('version', $version)
            ->selectRaw('code, COUNT(*) as days, MAX(snapshot_date) as last_date')
            ->groupBy('code')
            ->get()
            ->keyBy(fn ($row) => ModelPart::normalizePartNumber((string) $row->code));

        $candidates = $this->candidates();

        $this->line('品番ページがある品番: '.count($candidates).'件'
            .' / 今日ぶんを取り終えている: '.count($done).'件'
            .' / 1日の上限: '.$limit.'件'
            .($apply ? '  [実行]' : '  [dry-run]'));

        // ■ 並べ方（全品番に順番が回るようにする）
        //   ★ 「系列がある品番」だけを日数の少ない順に取ると、同じ品番ばかり取り続けて
        //     未取得の品番がいつまでも後回しになる（2026-12-11 本番で指摘）。
        //   そこで1日ぶんを半々に分ける（割合は config の fresh_share）。
        //     未取得 … 候補の順（人気＝出品数の多い順）
        //     系列あり … まず「3日に届いていない品番」、どちらも**最後に取った日が古い順**
        //   片方が足りなければ、もう片方で埋める。
        $minDays = max(2, (int) config('part_number_page.history_min_days', 3));
        $freshShare = (float) config('part_number_page.snapshot.fresh_share', 0.5);
        $freshShare = min(1.0, max(0.0, $freshShare));

        $needMore = [];   // 系列があり、まだ3日に届いていない
        $mature = [];     // 系列があり、3日以上ある
        $fresh = [];      // まだ1件も無い

        foreach ($candidates as $key => $code) {
            if (in_array($key, $done, true)) {
                continue;
            }

            $row = $series->get($key);

            if ($row === null) {
                $fresh[] = ['code' => $code, 'days' => 0, 'last' => '-'];

                continue;
            }

            $entry = ['code' => $code, 'days' => (int) $row->days, 'last' => (string) $row->last_date];

            if ((int) $row->days < $minDays) {
                $needMore[] = $entry;
            } else {
                $mature[] = $entry;
            }
        }

        // 最後に取った日が古い順（同じ日なら日数の少ない順）
        $byOldest = fn (array $a, array $b) => [$a['last'], $a['days']] <=> [$b['last'], $b['days']];
        usort($needMore, $byOldest);
        usort($mature, $byOldest);

        $existing = array_merge($needMore, $mature);

        $freshQuota = (int) floor($limit * $freshShare);
        $takeFresh = array_slice($fresh, 0, $freshQuota);
        $takeExisting = array_slice($existing, 0, $limit - count($takeFresh));

        // 片方が足りなければもう片方で埋める
        if (count($takeFresh) + count($takeExisting) < $limit) {
            $takeFresh = array_slice($fresh, 0, $limit - count($takeExisting));
        }

        $targets = array_slice(array_merge($takeExisting, $takeFresh), 0, $limit);

        $this->line('  内訳: 未取得 '.count($fresh).'件（今日は'.count($takeFresh).'件）'
            .' / 系列あり '.count($existing).'件（今日は'.count($takeExisting).'件。'
            .'うち'.$minDays.'日未満 '.count($needMore).'件）');

        if ($targets === []) {
            $this->info('取る品番がありません（今日ぶんは取り終えています）。');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->table(
            ['品番', 'たまっている日数', '最後に取った日'],
            array_map(fn (array $t) => [$t['code'], $t['days'].'日', $t['last']], array_slice($targets, 0, 30)),
        );

        if (count($targets) > 30) {
            $this->line('  …ほか '.(count($targets) - 30).'件');
        }

        if (! $apply) {
            $this->newLine();
            $this->warn('dry-run です。取得していません（実行するには --apply）。');
            $this->line('見積り: API '.(count($targets) * 2).'回（1品番あたり楽天＋Yahoo!の1回ずつ）'
                .' / かかる時間の目安 約'.max(1, (int) ceil(count($targets) * 2 / 60)).'分（Yahoo!の1分30件が効く）');

            return self::SUCCESS;
        }

        $saved = 0;
        $failed = 0;

        foreach ($targets as $index => $target) {
            try {
                // snapshot: true で当日ぶんを貯める（モール側のレート制御はサービスの中）
                $compare->compare($target['code'], snapshot: true);
                $saved++;
            } catch (Throwable $e) {
                $failed++;
                $this->warn('  失敗: '.$target['code'].'（'.class_basename($e).'）');
            }

            if ($sleep > 0 && $index < count($targets) - 1) {
                sleep($sleep);
            }
        }

        $this->newLine();
        $this->info('取りました: '.$saved.'件'.($failed > 0 ? ' / 失敗 '.$failed.'件' : ''));

        return self::SUCCESS;
    }

    /**
     * 品番ページがある品番（正規化キー => 画面に出す形）。
     *
     * ★ 判定の出どころは PartNumberPageService::keysWithModels と同じ3つ
     *   （ebay_parts / model_parts / model_fitments）。
     *
     * @return array<string, string>
     */
    private function candidates(): array
    {
        $out = [];
        $extractor = app(EbayPartExtractor::class);

        $add = function (?string $raw) use (&$out, $extractor): void {
            $raw = trim((string) $raw);
            if ($raw === '') {
                return;
            }

            // ★ 品番の形をしていないものはモールに問い合わせない。
            //   取り込みが崩れた行（「2MP1147$29」など）が残っていても、
            //   ここで止めて無駄なAPI呼び出しをしない（2026-12-11 本番で発見）。
            //   判定は取り込みと同じ EbayPartExtractor::isSinglePartNumber を使う。
            if (! $extractor->isSinglePartNumber($raw)) {
                return;
            }

            $key = ModelPart::normalizePartNumber($raw);
            if ($key !== '' && ! isset($out[$key])) {
                $out[$key] = $raw;
            }
        };

        EbayPart::query()
            ->where('is_hidden', false)
            ->whereHas('bikeModel', fn ($q) => $q->whereNull('merged_into_id')->whereNotNull('slug'))
            ->orderByDesc('live_count')
            ->pluck('mpn_raw')
            ->each($add);

        ModelPart::query()
            ->whereNotNull('verified_at')
            ->pluck('part_number')
            ->each($add);

        ModelFitment::query()
            ->whereNotNull('verified_at')
            ->get(['recommended_part_no', 'oem_part_no'])
            ->each(function (ModelFitment $fitment) use ($add): void {
                $add($fitment->recommended_part_no);
                $add($fitment->oem_part_no);
            });

        return $out;
    }
}
