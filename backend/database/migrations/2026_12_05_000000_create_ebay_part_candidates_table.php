<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * eBay Browse API から集めた「品番の候補」。
 *
 * ★ これは候補であって、確認済みデータではない。公開はしない。
 *   内田が確かめたものだけを parts:promote-candidate で model_parts へ移す
 *   （model_parts は verified_at のある行だけが表示される）。
 *
 * ★ 持つのは事実だけ：品番・ブランド・車種・年式・根拠になった出品の件数・取得日時。
 *   タイトル・価格・商品URL・画像・出品者は1列も作らない。
 *   根拠は ebay_candidate_evidence に item_id だけを短期間（既定24時間）置いて消す。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ebay_part_candidates', function (Blueprint $table) {
            $table->id();

            $table->foreignId('bike_model_id')->constrained()->cascadeOnDelete();

            $table->string('part_number', 40)->comment('表記のまま（13370-31010）');
            $table->string('part_number_normalized', 40)->comment('英数字のみ大文字。重複防止と照合用');

            $table->string('brand', 50)->nullable()->comment('出品の Brand（Suzuki / NTB 等）');
            $table->string('kind', 16)->comment('oem（純正候補）/ aftermarket（それ以外）');

            // 適合年式（検索に使った範囲／出品の適合から取れた範囲）。分からなければ null
            $table->unsignedSmallInteger('year_from')->nullable();
            $table->unsignedSmallInteger('year_to')->nullable();

            // 何件の「異なる出品」で見たか。3件以上で multi 扱い（しきい値は config/ebay.php）
            $table->unsignedInteger('evidence_count')->default(0);

            // 品番をどこから取ったか。mpn / aspects / title
            $table->string('source_field', 16)->comment('mpn / aspects / title');

            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();

            $table->timestamps();

            $table->unique(['bike_model_id', 'part_number_normalized'], 'ebay_part_candidates_unique_row');
            $table->index(['bike_model_id', 'evidence_count']);
        });

        Schema::create('ebay_candidate_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ebay_part_candidate_id')->constrained()->cascadeOnDelete();
            // 「異なる出品で見た」を数えるためだけの値。ここ以外の出品データは持たない
            $table->string('item_id', 60);
            $table->timestamp('seen_at');

            $table->unique(['ebay_part_candidate_id', 'item_id'], 'ebay_candidate_evidence_unique_row');
            $table->index('seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ebay_candidate_evidence');
        Schema::dropIfExists('ebay_part_candidates');
    }
};
