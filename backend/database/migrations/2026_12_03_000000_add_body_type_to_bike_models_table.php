<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 車種の「見た目のタイプ」。パーツマップの側面図（SVG）をどれで描くかを決めるためだけの列。
 *
 * ★ 値は config/bike_silhouettes.php のキー（classic / naked / sport / scooter /
 *   offroad / american / generic）。null は generic 扱いで描く。
 * ★ 分類の自動割り当ては bikes:assign-body-type（既定 dry-run）。元の category / category_id は触らない。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bike_models', function (Blueprint $table) {
            $table->string('body_type', 20)->nullable()->after('category_id')
                ->comment('側面図の種類。null は generic 扱い');
            $table->index('body_type');
        });
    }

    public function down(): void
    {
        Schema::table('bike_models', function (Blueprint $table) {
            $table->dropIndex(['body_type']);
            $table->dropColumn('body_type');
        });
    }
};
