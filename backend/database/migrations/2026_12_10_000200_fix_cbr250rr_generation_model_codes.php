<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CBR250RR の世代別ページ（id=3503 MC22 / id=3504 MC51）の型式を直す。
 *
 * どちらも `ホンダ・JBK-MC41` が入っていた（MC41 は CBR250R の型式で、別の車種）。
 * このままだと EbayPartClassifier の世代判定（frameCodeOf → titleIsForOtherGeneration）が
 * 誤った型式で動くため、eBayの品番をこの2車種に振り分けられない。
 *
 * ★ データの修正を移行で行う理由: 対象が「分かっている2行」だけで、手順を残したいから。
 *   条件つき UPDATE なので何度流しても同じ結果になる（すでに直っていれば0行）。
 * ★ 名前・slug・統合関係は触らない。型式（model_code）だけ。
 * ★ id=3504「cbr250rr (mc51)」は id=111「cbr250rr」（8BK-MC51）と実質同じ車種で、
 *   統合の候補（model:merge-pairs）。それは人が判断するのでここではやらない。
 */
return new class extends Migration
{
    /** 直す対象（id => 正しい型式） */
    private const FIXES = [
        3503 => 'ホンダ・MC22',
        3504 => 'ホンダ・MC51',
    ];

    private const WRONG = 'ホンダ・JBK-MC41';

    public function up(): void
    {
        foreach (self::FIXES as $id => $correct) {
            DB::table('bike_models')
                ->where('id', $id)
                // 誤った値のままの行だけ直す（人が別の値に直していたら触らない）
                ->where('model_code', self::WRONG)
                ->update(['model_code' => $correct]);
        }
    }

    public function down(): void
    {
        foreach (self::FIXES as $id => $correct) {
            DB::table('bike_models')
                ->where('id', $id)
                ->where('model_code', $correct)
                ->update(['model_code' => self::WRONG]);
        }
    }
};
