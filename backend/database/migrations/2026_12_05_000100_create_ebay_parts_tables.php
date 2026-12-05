<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eBayで出品中の品番（自動取り込み・自動削除）。
 *
 * ★ eBay API License Agreement に合わせた作り：
 *   8.1(b)(1) 公開されなくなった eBay Content は削除する
 *     → 根拠の出品が0件になった品番は行ごと消す
 *   8.1(c) 出品情報は6時間より古くしない
 *     → checked_at を持ち、6時間以内のものだけ表示する
 *   8.1(d) 平均販売価格などの統計は事前許可が必要
 *     → 価格は「その出品の価格」を出すだけ。平均・最安・相場は出さない（列も作らない）
 *   出品者名・購入者・個人情報は保存しない（列そのものを作らない）
 *
 * ★ 前の候補テーブル（24時間でitem_idを消す方式）はやめて作り直す。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 旧テーブル（候補＋24時間で消す根拠）は使わない
        Schema::dropIfExists('ebay_candidate_evidence');
        Schema::dropIfExists('ebay_part_candidates');

        Schema::create('ebay_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bike_model_id')->constrained()->cascadeOnDelete();

            $table->string('mpn', 40)->comment('正規化した品番（英数字のみ大文字）');
            $table->string('mpn_raw', 60)->comment('表記のまま（13370-31010）');
            $table->string('brand', 50)->nullable();
            $table->string('kind', 16)->comment('oem（純正）/ aftermarket（社外）');
            $table->string('source', 16)->comment('品番の出どころ mpn / aspects / title');

            $table->unsignedInteger('live_count')->default(0)->comment('根拠の出品のうち、出品中の数');

            // 誤った品番を管理画面から隠す（消さずに隠す。次の収集で戻らないように）
            $table->boolean('is_hidden')->default(false);

            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['bike_model_id', 'mpn'], 'ebay_parts_unique_row');
            $table->index(['bike_model_id', 'live_count']);
        });

        Schema::create('ebay_part_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ebay_part_id')->constrained()->cascadeOnDelete();

            $table->string('item_id', 60);
            $table->string('title', 255)->nullable()->comment('表示用。要約や再加工はしない');
            // ★ 画像はeBayのURLをそのまま使う。ダウンロードも保存もしない
            $table->string('image_url', 500)->nullable();
            $table->string('item_web_url', 500)->nullable();
            $table->string('item_affiliate_web_url', 500)->nullable();

            // ★ その出品の表示用だけ。集計・平均は出さない
            $table->decimal('price_value', 10, 2)->nullable();
            $table->string('price_currency', 8)->nullable();

            $table->timestamp('item_end_date')->nullable();
            $table->timestamp('checked_at')->nullable()->comment('最後にeBayで確認した時刻（表示は6時間以内のみ）');
            $table->boolean('is_live')->default(true);

            $table->timestamps();

            $table->unique(['ebay_part_id', 'item_id'], 'ebay_part_sources_unique_row');
            $table->index(['is_live', 'checked_at']);
        });

        // 車種ごとの収集状況（毎晩N車種ずつ、順に回すため）
        Schema::create('ebay_sync_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bike_model_id')->constrained()->cascadeOnDelete();
            $table->timestamp('last_collected_at')->nullable();
            $table->unsignedInteger('last_found_parts')->default(0);
            $table->timestamps();

            $table->unique('bike_model_id');
            $table->index('last_collected_at');
        });

        // 実行結果（管理画面に出す）
        Schema::create('ebay_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16)->comment('collect / refresh');
            $table->boolean('dry_run')->default(true);
            $table->unsignedInteger('models')->default(0);
            $table->unsignedInteger('new_parts')->default(0);
            $table->unsignedInteger('removed_parts')->default(0);
            $table->unsignedInteger('ended_sources')->default(0);
            $table->unsignedInteger('api_calls')->default(0);
            $table->text('note')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['kind', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ebay_sync_runs');
        Schema::dropIfExists('ebay_sync_states');
        Schema::dropIfExists('ebay_part_sources');
        Schema::dropIfExists('ebay_parts');
    }
};
