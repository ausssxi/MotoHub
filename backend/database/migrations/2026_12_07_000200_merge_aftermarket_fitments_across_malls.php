<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 社外品の適合を「品番×型式」で1行にまとめ、ショップ数をモールをまたいで合計する。
 *
 * ★ もとはモールごとに1行（unique に mall が入っていた）で、同じ品番が楽天とYahoo!で
 *   2行に分かれていた。画面では1行にまとめて数を合計していたが、
 *   「複数ショップ記載」の判定も含めてデータの側でまとめるほうが分かりやすい。
 *
 * ★ モール名は列を分けて数で持つ（shop_count_rakuten / shop_count_yahoo）。
 *   こうすると「どのモールに記載があったか」も「合計で何ショップか」も1行で分かり、
 *   モール名の一覧を文字列に詰め込む必要がない。
 *   shop_count はこれまでどおり「合計」。
 *
 * ★ 既に行があるときは、まとめてから unique を張る（数は合計する）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('aftermarket_fitments', function (Blueprint $table) {
            $table->unsignedSmallInteger('shop_count_rakuten')->default(0)->after('shop_count')
                ->comment('楽天で記載していたショップの数');
            $table->unsignedSmallInteger('shop_count_yahoo')->default(0)->after('shop_count_rakuten')
                ->comment('Yahoo!ショッピングで記載していたショップの数');
        });

        // いまある行のモール別の数を、新しい列に移す
        DB::table('aftermarket_fitments')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                DB::table('aftermarket_fitments')->where('id', $row->id)->update([
                    'shop_count_rakuten' => $row->mall === 'rakuten' ? $row->shop_count : 0,
                    'shop_count_yahoo' => $row->mall === 'yahoo' ? $row->shop_count : 0,
                ]);
            }
        });

        $this->mergeDuplicates();

        Schema::table('aftermarket_fitments', function (Blueprint $table) {
            $table->dropUnique('aftermarket_fitments_unique_row');
            $table->dropColumn('mall');
        });

        Schema::table('aftermarket_fitments', function (Blueprint $table) {
            $table->unique(
                ['bike_model_id', 'part_number_normalized', 'frame_code'],
                'aftermarket_fitments_unique_row'
            );
        });
    }

    /**
     * 同じ「車種×品番×型式」の行を1つにまとめる（モール別の数は合計する）。
     * 残すのはいちばん古い行（first_seen_at を保つため）。
     */
    private function mergeDuplicates(): void
    {
        $groups = DB::table('aftermarket_fitments')
            ->select('bike_model_id', 'part_number_normalized', 'frame_code')
            ->selectRaw('COUNT(*) as rows_count')
            ->groupBy('bike_model_id', 'part_number_normalized', 'frame_code')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            $rows = DB::table('aftermarket_fitments')
                ->where('bike_model_id', $group->bike_model_id)
                ->where('part_number_normalized', $group->part_number_normalized)
                ->where('frame_code', $group->frame_code)
                ->orderBy('id')
                ->get();

            $keep = $rows->first();

            DB::table('aftermarket_fitments')->where('id', $keep->id)->update([
                'shop_count_rakuten' => (int) $rows->sum('shop_count_rakuten'),
                'shop_count_yahoo' => (int) $rows->sum('shop_count_yahoo'),
                'shop_count' => (int) $rows->sum('shop_count'),
                'maker' => $rows->pluck('maker')->filter()->first(),
                'jan' => $rows->pluck('jan')->filter()->first(),
                'year_start' => $rows->pluck('year_start')->filter()->min(),
                'year_end' => $rows->pluck('year_end')->filter()->max(),
            ]);

            DB::table('aftermarket_fitments')
                ->whereIn('id', $rows->skip(1)->pluck('id'))
                ->delete();
        }
    }

    public function down(): void
    {
        Schema::table('aftermarket_fitments', function (Blueprint $table) {
            $table->dropUnique('aftermarket_fitments_unique_row');
            $table->string('mall', 8)->default('rakuten')->after('jan')->comment('rakuten / yahoo');
        });

        Schema::table('aftermarket_fitments', function (Blueprint $table) {
            $table->dropColumn(['shop_count_rakuten', 'shop_count_yahoo']);
            $table->unique(
                ['bike_model_id', 'part_number_normalized', 'frame_code', 'mall'],
                'aftermarket_fitments_unique_row'
            );
        });
    }
};
