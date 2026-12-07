<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 社外品の適合（楽天・Yahoo!のショップが商品説明に書いていたもの）。
 *
 * ★ MotoHubが確認した適合ではない。画面では必ず「適合（ショップ記載）」と名乗り、
 *   「ショップの商品説明に書かれた適合です。MotoHubは確認していません。」と添える。
 *   model_fitments / model_parts（内田が確かめた事実）とは別のテーブル・別のラベルにする。
 *
 * ★ 保存するのは事実だけ：
 *     車種・型式・年式の範囲・メーカー名・メーカー品番・JAN・
 *     モール名（楽天/Yahoo!）・記載していたショップの「数」・取得日。
 *
 *   商品名・ショップ名・商品URL・モールの商品ID・説明文の抜粋は1列も持たない。
 *   楽天ウェブサービス規約 第10条1項7号（目的外の複製・改変の禁止）／
 *   9号（多数が共有できる場所への保存の禁止）を踏まえた線引きで、
 *   model_parts テーブルと同じ方針。詳細は docs/mall-fitments-terms.md。
 *
 *   購入導線は表示時に「メーカー品番＋車種名」でモールを検索するリンク（App\Support\MallSearchLink）。
 *   画面に出す商品名も「メーカー名＋メーカー品番」で、モールの商品名は使わない。
 *
 * ★ 行はモールごとに持つ（同じ品番×型式が楽天とYahoo!の両方にあれば2行）。
 *   mall は1行につき1つの事実なので、集合として持たない。
 *   「複数ショップ記載」は、同じ品番×型式の shop_count をモールをまたいで合計して判断する。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('aftermarket_fitments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('bike_model_id')->constrained()->cascadeOnDelete();

            // 型式（裸の型式。DS11A / JA59 / RH16J）。規制記号（2BK-）は落として持つ
            $table->string('frame_code', 20)->comment('裸の型式。大文字');

            // 説明文に書かれていた年式の範囲。書かれていなければ両方 null
            $table->unsignedSmallInteger('year_start')->nullable();
            $table->unsignedSmallInteger('year_end')->nullable();

            $table->string('maker', 50)->nullable()->comment('キタコ 等。分からなければ null（商品名から推測しない）');
            $table->string('part_number', 40)->comment('メーカー品番。表記のまま');
            $table->string('part_number_normalized', 40)->comment('英数字のみ大文字。照合と重複防止用');
            $table->string('jan', 13)->nullable();

            $table->string('mall', 8)->comment('rakuten / yahoo');

            // 記載していたショップの「数」。ショップ名は保存しない
            $table->unsignedSmallInteger('shop_count')->default(1)
                ->comment('取得日時点で、同じ品番×型式を書いていたショップの数');

            // 誤りを管理画面から隠す（消さずに隠す。次の取得で戻らないように）
            $table->boolean('is_hidden')->default(false);

            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['bike_model_id', 'part_number_normalized', 'frame_code', 'mall'],
                'aftermarket_fitments_unique_row'
            );
            $table->index(['bike_model_id', 'is_hidden'], 'aftermarket_fitments_listing_idx');
            $table->index('part_number_normalized');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aftermarket_fitments');
    }
};
