<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 品番ごとの価格取得結果（1日1行）。
 *
 * 同じ品番のページを再訪したときにモールAPIを叩かないための保存場所。
 * 1品番×1日×1世代で1行。unique で二重取得を防ぐ。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('part_price_snapshots', function (Blueprint $table) {
            $table->id();
            // 正規化済みの品番 or JAN（App\Support\PartNumber::normalize）
            $table->string('code', 64);
            // 取得条件の世代（config/part_price_compare.php の version）
            $table->string('version', 16)->default('v1');
            $table->date('snapshot_date');
            // 正規化した商品の配列（送料無料フラグ・ショップ・URLなど）
            $table->json('payload');
            $table->unsignedSmallInteger('rakuten_count')->default(0);
            $table->unsignedSmallInteger('yahoo_count')->default(0);
            // 当日の最安価格（円）。0件なら null
            $table->unsignedInteger('cheapest_price')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->timestamps();

            $table->unique(['code', 'version', 'snapshot_date'], 'part_price_snapshots_code_unique');
            // 古い行の掃除用
            $table->index('snapshot_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('part_price_snapshots');
    }
};
