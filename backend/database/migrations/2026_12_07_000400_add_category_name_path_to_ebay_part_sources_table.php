<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 出品のカテゴリの「名前の並び」を持つ（eBayの categoryPath）。
 *
 * 例: 「eBay Motors|Parts & Accessories|Motorcycle & Scooter Parts|Brakes & Brake Parts|Brake Pads」
 *
 * ★ 判定に使うのは今までどおりIDの並び（category_path）。名前はIDだけでは何のカテゴリか
 *   分からないので、対応表（config/ebay_part_zones.php）を作るときに読むためだけに持つ。
 *   parts:ebay-zone-coverage が「ID・名前・件数・対応表にあるか」を並べて出す。
 *
 * ★ 入るのはeBayのカテゴリ名（eBayの分類）だけ。出品者が書いた文章ではない。
 * ★ 既存の行は空のまま入り、refresh（6時間ごと）が確認のついでに埋める。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ebay_part_sources', function (Blueprint $table) {
            $table->string('category_name_path', 255)->nullable()->after('category_path')
                ->comment('eBayの categoryPath（カテゴリ名の並び）。対応表を作るときに読む');
        });
    }

    public function down(): void
    {
        Schema::table('ebay_part_sources', function (Blueprint $table) {
            $table->dropColumn('category_name_path');
        });
    }
};
