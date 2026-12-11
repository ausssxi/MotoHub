<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 写真をアップロードするときに、手で入れる品番の情報（メーカー・部品名・説明）。
 *
 * ★ なぜ手入力が要るか: 5桁-5桁の品番（59100-35820 など）は
 *   スズキ・ヤマハ・カワサキが同じ形を使うので、品番からメーカーを決められない
 *   （config('ebay.oem_number_formats') の該当する形は unique=false）。
 * ★ 品番ごとの情報だが、置き場所は part_photos にする（写真と同じ流れで入れられるため）。
 *   画面では「その品番の写真のうち、値が入っている最初のもの」を使う。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('part_photos', function (Blueprint $table) {
            $table->string('maker', 40)->nullable()->after('code_normalized');
            $table->string('part_name', 80)->nullable()->after('maker');
            $table->string('note', 255)->nullable()->after('part_name');
        });
    }

    public function down(): void
    {
        Schema::table('part_photos', function (Blueprint $table) {
            $table->dropColumn(['maker', 'part_name', 'note']);
        });
    }
};
