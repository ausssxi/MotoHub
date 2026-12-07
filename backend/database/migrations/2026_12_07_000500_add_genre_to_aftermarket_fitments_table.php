<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 社外品の適合に、モールのジャンル（楽天 genreId / Yahoo! カテゴリID）を持つ。
 *
 * ★ ジャンルは「その商品がどの分類に置かれているか」という事実で、
 *   商品名・説明文のような出品者の書いたものではない（保存してよい線引きの中）。
 *   使い道は config/mall_part_zones.php（ジャンル → パーツマップの部品）の対応づけ。
 *
 * ★ 行は「車種×品番×型式」で1つにまとめてあるので、モールごとに列を分ける
 *   （shop_count_rakuten / shop_count_yahoo と同じ形）。
 *
 * ★ Yahoo!はジャンル名も返すので持つ（yahoo_category_name）。IDだけでは何のジャンルか
 *   分からず、対応表を書けないため。楽天の商品検索APIはジャンル名を返さないので
 *   IDだけ（名前が要るときは楽天のジャンル検索APIを別に引く）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('aftermarket_fitments', function (Blueprint $table) {
            $table->string('rakuten_genre_id', 20)->nullable()->after('shop_count_yahoo')
                ->comment('楽天の genreId（商品が置かれているジャンル）');
            $table->string('yahoo_category_id', 20)->nullable()->after('rakuten_genre_id')
                ->comment('Yahoo!ショッピングの genreCategory.id');
            $table->string('yahoo_category_name', 60)->nullable()->after('yahoo_category_id')
                ->comment('Yahoo!の genreCategory.name。対応表を書くときに読む');

            $table->index('rakuten_genre_id');
            $table->index('yahoo_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('aftermarket_fitments', function (Blueprint $table) {
            $table->dropIndex(['rakuten_genre_id']);
            $table->dropIndex(['yahoo_category_id']);
            $table->dropColumn(['rakuten_genre_id', 'yahoo_category_id', 'yahoo_category_name']);
        });
    }
};
