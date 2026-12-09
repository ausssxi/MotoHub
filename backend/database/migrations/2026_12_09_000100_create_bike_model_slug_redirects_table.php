<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 車種ページの旧URL（旧slug）→ 今の車種 の対応表。
 *
 * slug を直すと /bikes/{メーカーslug}/{車種slug} が変わる。旧URLが404になると
 * 検索エンジンの評価と外部リンクを失うので、旧slugを覚えておいて301で転送する。
 *
 * ★ 1行＝1つの旧URL。同じ車種のslugを何度直しても、過去のslugが全部残る。
 * ★ メーカーが違えば同じ slug があり得るので、unique は (manufacturer_id, old_slug)。
 * ★ 車種が消えたら対応表も消す（onDelete cascade）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bike_model_slug_redirects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('manufacturer_id')->constrained()->cascadeOnDelete();
            $table->string('old_slug', 191);
            $table->foreignId('bike_model_id')->constrained('bike_models')->cascadeOnDelete();
            // 誰がいつ作ったか（棚卸し用。コマンド名を入れる）
            $table->string('source', 50)->nullable();
            $table->timestamps();

            $table->unique(['manufacturer_id', 'old_slug']);
            $table->index('bike_model_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bike_model_slug_redirects');
    }
};
