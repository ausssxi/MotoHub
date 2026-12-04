<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * パーツマップの「見る」ボタン・検索リンクのクリック記録。
 *
 * ★ 個人を特定する情報は持たない（IP・ユーザーIDは保存しない。ボット判定にだけ使う）。
 * ★ 90日より古い行は parts:rollup-clicks で part_click_daily に寄せて消す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('part_clicks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bike_model_id');
            $table->string('zone_key', 30);   // config/part_zones.php の部位キー
            $table->string('part_key', 40);   // 同・部品キー
            $table->string('mall', 20);       // rakuten / yahoo / amazon / motohub
            $table->unsignedSmallInteger('position')->nullable(); // 商品の並び順（検索リンクは null）
            $table->timestamp('created_at')->nullable();

            // 集計（車種×部品の多い順）と、古い行の掃除に使う
            $table->index(['created_at']);
            $table->index(['bike_model_id', 'part_key']);
        });

        Schema::create('part_click_daily', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->unsignedBigInteger('bike_model_id');
            $table->string('zone_key', 30);
            $table->string('part_key', 40);
            $table->string('mall', 20);
            $table->unsignedInteger('clicks')->default(0);
            $table->timestamps();

            $table->unique(['date', 'bike_model_id', 'part_key', 'mall'], 'part_click_daily_unique');
            $table->index(['bike_model_id', 'part_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('part_click_daily');
        Schema::dropIfExists('part_clicks');
    }
};
