<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 出品のカテゴリを持つ。
 *
 * ★ 検索は 10063（Motorcycle & Scooter Parts & Accessories）に絞っているが、
 *   出品そのもののカテゴリは末端（10063 の子）で返ってくる。
 *   「本当にバイクの部品か」を後からでも判断できるように、出品側のカテゴリを残す。
 *
 * ★ category_path は eBay の categoryIdPath（「6000|6028|10063|177925」のようなIDの並び）。
 *   名前の並び（categoryPath）ではなくIDを持つのは、判定に使うため（名前は表記が変わる）。
 *   親をたどって 10063 が含まれているかで「バイクの部品か」を判断する。
 *
 * ★ 既存の行は空のまま入る。refresh（parts:ebay-sync --refresh）が出品を確認するときに埋める。
 *   空のあいだは「判断できない」として扱い、品番を消したりはしない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ebay_part_sources', function (Blueprint $table) {
            $table->string('category_id', 20)->nullable()->after('title')
                ->comment('出品の末端カテゴリID（177925 等）');
            $table->string('category_path', 255)->nullable()->after('category_id')
                ->comment('eBayの categoryIdPath。「6000|6028|10063|177925」のようなIDの並び');
        });
    }

    public function down(): void
    {
        Schema::table('ebay_part_sources', function (Blueprint $table) {
            $table->dropColumn(['category_id', 'category_path']);
        });
    }
};
