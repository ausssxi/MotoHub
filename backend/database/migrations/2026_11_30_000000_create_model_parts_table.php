<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 車種ごとの「確認済み部品」。内田が実物・パーツリストで確かめた事実だけを手入力で持つ。
 *
 * ★ モール（楽天/Yahoo!）由来のデータは1列も持たない。
 *   楽天ウェブサービス規約 第10条1項7号（目的外の複製・改変の禁止）／9号（多数が共有できる場所への
 *   保存の禁止）を踏まえ、価格・在庫・商品URL・画像・モールの商品IDは保存しない方針。
 *   購入導線は表示時に「品番＋車種名」でモールを検索するリンクで出す。
 *
 * ★ model_fitments（battery/plug/oil）とは別テーブル。あちらは「1車種×1作業＝1推奨品番」の形で、
 *   キャブのように1車種に多数の部品がぶら下がる形を表せないため。既存表示には触らない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('model_parts', function (Blueprint $table) {
            $table->id();

            $table->foreignId('bike_model_id')->constrained()->cascadeOnDelete();

            // 系統。config/parts_systems.php のキー（carburetor / engine / brake ...）
            $table->string('system', 32)->comment('系統。config/parts_systems.php のキー');

            $table->string('name_ja', 100)->comment('部品名（フロートバルブ 等）');
            $table->string('name_en', 100)->nullable()->comment('英語名。eBay承認後の照合用');

            $table->string('maker', 50)->comment('スズキ / ミクニ / NTB 等');
            $table->string('kind', 16)->comment('oem（純正）/ aftermarket（社外）/ standard（規格品）');

            $table->string('part_number', 40)->comment('表記のまま（13370-31010）');
            $table->string('part_number_normalized', 40)->comment('英数字のみ大文字。検索と重複防止用');

            $table->unsignedSmallInteger('quantity')->default(1)->comment('1台あたりの必要数（3連キャブなら3）');

            // 適合の限定。粒度は model_fitments に合わせる（空文字＝限定なし）
            $table->string('frame_code', 30)->default('');
            $table->string('year_range', 30)->default('');

            $table->json('spec')->nullable()->comment('番手・サイズ等（例: メインジェット #110）');

            // 根拠（パーツリスト・サービスマニュアル等）。model_fitments と同じ形
            $table->string('source_1_name', 100)->nullable();
            $table->string('source_1_url', 500)->nullable();
            $table->string('source_2_name', 100)->nullable();
            $table->string('source_2_url', 500)->nullable();

            // 作業記録（ブログ記事）との紐付け。記事が消えても部品行は残すので nullOnDelete。
            $table->foreignId('blog_post_id')->nullable()->constrained('blog_posts')->nullOnDelete()
                ->comment('この部品を使った作業記録の記事');

            $table->text('note_public')->nullable();
            $table->text('note_internal')->nullable();

            $table->unsignedSmallInteger('display_order')->default(0);

            // 公開ゲート。NULL の行は一切表示しない（model_fitments と同じ運用）
            $table->date('verified_at')->nullable();
            $table->string('verified_by', 50)->nullable();

            $table->timestamps();

            $table->unique(
                ['bike_model_id', 'part_number_normalized', 'frame_code', 'year_range'],
                'model_parts_unique_row'
            );
            $table->index(['bike_model_id', 'system', 'display_order'], 'model_parts_listing_idx');
            $table->index('part_number_normalized');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('model_parts');
    }
};
