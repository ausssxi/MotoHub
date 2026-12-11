<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 品番ページに出す「自分で撮った写真」。
 *
 * ★ 紐付けは品番の正規化キー（記号を落とした形）で行う。車種には紐付けない
 *   （同じ品番が複数の車種に付くため。品番ページが表示の単位）。
 * ★ 画像そのものはディスクに置く（config('filesystems.part_photo_disk')）。
 *   DBに入れるのは相対パスと寸法だけ。楽天・Yahoo!・eBayの画像とは別物で、混ぜない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('part_photos', function (Blueprint $table) {
            $table->id();

            // 表示・リンク用の品番（「59100-35820」）と、照合用の正規化キー（「5910035820」）
            $table->string('code', 64);
            $table->string('code_normalized', 64);

            // "parts/{先頭2桁}/{正規化キー}/{連番}.webp"（相対パス）
            $table->string('path', 255);
            $table->string('thumb_path', 255)->nullable();

            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->unsignedInteger('bytes')->nullable();

            // 並び（小さいほど先。1枚目が og:image とページ最上部に出る）
            $table->unsignedSmallInteger('sort')->default(0);

            // 元のファイル名（取り違いの追跡用）と撮影者・出典のメモ
            $table->string('original_name', 255)->nullable();
            $table->string('credit', 120)->nullable();

            $table->timestamps();

            $table->index(['code_normalized', 'sort']);
            $table->unique('path');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('part_photos');
    }
};
