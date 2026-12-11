<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 既にある品番の写真の並び（sort）を 1 から詰め直す。
 *
 * 以前は sort を max(sort)+1 で付けていたため、途中を消すと番号が空き、
 * 画面の「N枚目」が実態と合わなくなっていた
 * （本番で最初の2枚が「2枚目・3枚目」と出た。2026-12-11）。
 * 保存・削除のときに詰め直す処理（PartPhotoStore::renumber）は入れたが、
 * 既にあるデータは触られないので、ここで1回だけ直す。
 *
 * ★ 条件つきの UPDATE なので何度流しても同じ結果になる（既に詰まっていれば0行）。
 * ★ 並びの順番は変えない（いまの sort → id の順をそのまま 1,2,3… に振り直すだけ）。
 */
return new class extends Migration
{
    public function up(): void
    {
        $codes = DB::table('part_photos')->distinct()->pluck('code_normalized');

        foreach ($codes as $code) {
            $rows = DB::table('part_photos')
                ->where('code_normalized', $code)
                ->orderBy('sort')
                ->orderBy('id')
                ->get(['id', 'sort']);

            $sort = 1;
            foreach ($rows as $row) {
                if ((int) $row->sort !== $sort) {
                    DB::table('part_photos')->where('id', $row->id)->update(['sort' => $sort]);
                }
                $sort++;
            }
        }
    }

    public function down(): void
    {
        // 並びを詰めただけなので、戻す意味のある状態が無い（何もしない）
    }
};
