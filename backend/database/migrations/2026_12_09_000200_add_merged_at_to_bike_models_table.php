<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * bike_models.merged_at（統合した日時）を追加する。
 *
 * 提携先API `/api/v1/models/merged` が「いつ統合されたか」を返すために必要。
 * merged_into_id だけでは、相手が前回取得した後に増えたぶんだけを拾えない。
 *
 * ★ 既存の統合済みレコードには merged_at が無いので、updated_at で埋める（当時の統合処理が
 *   merged_into_id を書いた時刻＝その行の最終更新。統合後に触っていなければ統合日時と同じ）。
 *   厳密な統合日ではないため、提携先ドキュメントにも「過去ぶんは目安」と書いてある。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bike_models', function (Blueprint $table) {
            $table->timestamp('merged_at')->nullable()->after('merged_into_id')
                ->comment('統合された日時。既存ぶんは updated_at で埋めた目安値');
        });

        // 既存の統合済みを埋める（統合されていない行は null のまま）
        DB::table('bike_models')
            ->whereNotNull('merged_into_id')
            ->whereNull('merged_at')
            ->update(['merged_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('bike_models', function (Blueprint $table) {
            $table->dropColumn('merged_at');
        });
    }
};
