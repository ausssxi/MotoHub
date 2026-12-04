<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 確認待ちリスト（管理画面）の車種ごとの状態。
 *
 * 「あとで」＝ snoozed_until まで下へ回す／「対象外」＝ excluded_at を入れて外す。
 * ★ 適合そのものは model_fitments 側。ここは並べ方の覚え書きだけを持つ。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verify_queue_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bike_model_id');
            $table->string('part_type', 20);           // config/verify_queue.php のキー（tire など）
            $table->date('snoozed_until')->nullable(); // 「あとで」
            $table->timestamp('excluded_at')->nullable();
            $table->text('exclude_reason')->nullable();
            $table->timestamps();

            $table->unique(['bike_model_id', 'part_type']);
            $table->index(['part_type', 'excluded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verify_queue_states');
    }
};
