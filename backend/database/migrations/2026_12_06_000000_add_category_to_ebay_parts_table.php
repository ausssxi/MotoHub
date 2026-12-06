<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * eBay品番の分類を3つにする。
 *
 *   genuine        … 純正（Brandが車種のメーカー＋品番がそのメーカーの純正品番の形）
 *   aftermarket    … 社外（社外メーカー名がある／純正の形でない）
 *   genuine_format … 純正品番の形だが、ブランドが分からないもの
 *
 * ★ これまでの kind（oem / aftermarket）は category に置き換える。
 *   oem は「ブランドがメーカー名」だけの判定で、社外品の互換表記を拾っていた。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ebay_parts', function (Blueprint $table) {
            $table->string('category', 16)->default('aftermarket')->after('brand')
                ->comment('genuine（純正）/ aftermarket（社外）/ genuine_format（純正品番・ブランド不明）');
        });

        // 既存行のとりあえずの振り分け（このあと parts:ebay-recheck で付け直す）
        DB::table('ebay_parts')->where('kind', 'oem')->update(['category' => 'genuine']);

        Schema::table('ebay_parts', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }

    public function down(): void
    {
        Schema::table('ebay_parts', function (Blueprint $table) {
            $table->string('kind', 16)->default('aftermarket')->after('brand');
        });

        DB::table('ebay_parts')->where('category', 'genuine')->update(['kind' => 'oem']);

        Schema::table('ebay_parts', function (Blueprint $table) {
            $table->dropColumn('category');
        });
    }
};
