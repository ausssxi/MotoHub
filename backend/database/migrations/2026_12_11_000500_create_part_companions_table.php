<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 「一緒に交換することが多い部品」の紐付け（手入力だけ）。
 *
 * ■ 作り
 *   ★ 1組につき1行。**双方向**に使う（Aのページに B、Bのページに A が出る）。
 *     2行持つと片方だけ消えて食い違うので、正規化キーの小さい側を code_normalized に
 *     そろえて1行だけ持ち、読むときに「どちらかが自分」で引く。
 *   ★ 置き場所は part_manual_info と同じ考え方で **品番単位**（車種には紐付けない。
 *     同じ品番が複数の車種に付くため）。
 *   ★ 自動推定はしない。入るのは人が管理画面で紐付けたものだけ。
 *
 * ■ メモ
 *   理由や一言（「OH時に同時交換推奨」など）を組に対して1つ持つ。両方のページに同じ文が出る。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('part_companions', function (Blueprint $table) {
            $table->id();

            // 正規化キーの小さい側（照合用）と、その表示用の形
            $table->string('code_normalized', 64);
            $table->string('code', 64);

            // もう片方
            $table->string('companion_code_normalized', 64);
            $table->string('companion_code', 64);

            // 理由・一言（任意）。組に対して1つ
            $table->string('note', 255)->nullable();

            $table->timestamps();

            $table->unique(['code_normalized', 'companion_code_normalized'], 'part_companions_pair_unique');
            $table->index('companion_code_normalized');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('part_companions');
    }
};
