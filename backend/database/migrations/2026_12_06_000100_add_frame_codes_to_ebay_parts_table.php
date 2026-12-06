<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 品番ごとに「どの型式向けの出品か」を持つ。
 *
 * ★ 出品タイトルに書かれている型式（JA59 / RG95J / RH16J など）を拾って入れる。
 *   MotoHubの1つの車種ページが複数の世代をまたぐことがあるため、
 *   読み手が「どの世代向けの品番か」を判断できるようにする。
 * ★ 書かれていない出品もある（その場合は空＝「型式の記載なし」と出す）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ebay_parts', function (Blueprint $table) {
            $table->json('frame_codes')->nullable()->after('source')
                ->comment('出品タイトルに書かれていた型式（JA59 等）。無ければ null');
        });
    }

    public function down(): void
    {
        Schema::table('ebay_parts', function (Blueprint $table) {
            $table->dropColumn('frame_codes');
        });
    }
};
