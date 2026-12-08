<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * rental_garages に「どのレベルまで住所を解決できたか」を残す2列を追加する。
 *
 *   geocode_level … 'street'（番地まで）/ 'oaza'（町字まで）/ 'city'（市区町村まで）/ null（未判定）
 *   geocode_title … 判定の根拠にした国土地理院 AddressSearch の title（例「群馬県太田市古戸町」）
 *
 * これまでは geocode_status（ok / approximate / …）しか持たず、
 *   (a) 市区町村の代表点に丸まったもの
 *   (b) 町字の代表点まで解決できたもの
 * を保存後に区別できなかった（どちらも approximate）。地図で (b) を「おおよその位置」として
 * 出し、(a) は出さない、という出し分けのために精度そのものを持たせる。
 *
 * ★ geocode_status と違って enum にしない。
 *   enum は値を足すたびに生の ALTER TABLE ... MODIFY が必要で（2026_08_02_000003 / 000004 が実例）、
 *   精度の段階は今後増える可能性があるため、長さ制限付きの文字列にしておく。
 *   取りうる値はこのコメントと GeocodeRentalGarages::LEVEL_* が正。
 * ★ geocode_title は根拠の記録用（画面には出さない）。あとから人が棚卸しできるようにする。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_garages', function (Blueprint $table): void {
            $table->string('geocode_level', 10)->nullable()->after('geocode_status');
            $table->string('geocode_title', 255)->nullable()->after('geocode_level');
        });
    }

    public function down(): void
    {
        Schema::table('rental_garages', function (Blueprint $table): void {
            $table->dropColumn(['geocode_level', 'geocode_title']);
        });
    }
};
