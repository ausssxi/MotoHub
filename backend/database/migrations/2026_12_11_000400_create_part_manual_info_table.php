<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 品番ごとに手で入れる情報（メーカー・部品名・説明・カテゴリ）。
 *
 * ■ なぜ part_photos から移すか
 *   これまで part_photos の列に持っていたが、品番ごとの情報なので置き場所が合わない。
 *   とくにカテゴリ（分類）の上書きは、**写真が無い品番**にも必要になる。
 *   （部品の数のほうが写真よりずっと多い）
 *
 * ★ 既にある値は移してから、part_photos の列を落とす（二重の正を作らない）。
 * ★ 1品番につき1行（code_normalized は unique）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('part_manual_info', function (Blueprint $table) {
            $table->id();

            // 表示用の品番（「59100-35820」）と照合用の正規化キー（「5910035820」）
            $table->string('code', 64);
            $table->string('code_normalized', 64)->unique();

            // 品番からメーカーは決められない形があるので手で入れる
            // （5桁-5桁＝スズキ・ヤマハ・カワサキが同じ形を使う）
            $table->string('maker', 40)->nullable();
            $table->string('part_name', 80)->nullable();
            $table->string('note', 255)->nullable();

            // 分類（config/parts_systems.php のキー）。品番からの判定を上書きする
            $table->string('category', 24)->nullable();

            $table->timestamps();
        });

        if (! Schema::hasColumn('part_photos', 'maker')) {
            return;
        }

        // 既に写真に入れてあった値を移す（品番ごとに、値が入っている最初のもの）
        $rows = DB::table('part_photos')
            ->whereNotNull('code_normalized')
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['code', 'code_normalized', 'maker', 'part_name', 'note']);

        $moved = [];
        foreach ($rows as $row) {
            $key = (string) $row->code_normalized;
            $moved[$key] ??= ['code' => (string) $row->code, 'maker' => null, 'part_name' => null, 'note' => null];

            foreach (['maker', 'part_name', 'note'] as $field) {
                $value = trim((string) ($row->{$field} ?? ''));
                if ($value !== '' && $moved[$key][$field] === null) {
                    $moved[$key][$field] = $value;
                }
            }
        }

        foreach ($moved as $key => $values) {
            // 何も入っていない品番は行を作らない
            if ($values['maker'] === null && $values['part_name'] === null && $values['note'] === null) {
                continue;
            }

            DB::table('part_manual_info')->insert([
                'code' => $values['code'],
                'code_normalized' => $key,
                'maker' => $values['maker'],
                'part_name' => $values['part_name'],
                'note' => $values['note'],
                'category' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Schema::table('part_photos', function (Blueprint $table) {
            $table->dropColumn(['maker', 'part_name', 'note']);
        });
    }

    public function down(): void
    {
        Schema::table('part_photos', function (Blueprint $table) {
            $table->string('maker', 40)->nullable()->after('code_normalized');
            $table->string('part_name', 80)->nullable()->after('maker');
            $table->string('note', 255)->nullable()->after('part_name');
        });

        // 値を写真側へ戻す（1品番の全部の写真に同じ値を入れる）
        foreach (DB::table('part_manual_info')->get() as $row) {
            DB::table('part_photos')
                ->where('code_normalized', $row->code_normalized)
                ->update([
                    'maker' => $row->maker,
                    'part_name' => $row->part_name,
                    'note' => $row->note,
                ]);
        }

        Schema::dropIfExists('part_manual_info');
    }
};
