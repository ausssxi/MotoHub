<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 社外品の適合を、車種ごとに「最後にいつ見たか」。
 *
 * ★ 毎晩N車種ずつ回すために要る（別名表の201車種を順に回す）。
 *   長く見ていない車種から先に回すので、これが無いと同じ車種ばかり見ることになる。
 * ★ eBayの ebay_sync_states と同じ形にそろえた。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mall_fitment_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bike_model_id')->constrained()->cascadeOnDelete();
            $table->timestamp('last_collected_at')->nullable();
            $table->unsignedInteger('last_found_rows')->default(0)->comment('そのとき採用した適合の数');
            $table->timestamps();

            $table->unique('bike_model_id');
            $table->index('last_collected_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mall_fitment_states');
    }
};
