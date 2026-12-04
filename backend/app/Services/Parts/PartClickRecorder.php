<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\PartClick;
use App\Support\BotUserAgent;
use Illuminate\Support\Facades\Cache;

/**
 * パーツマップのクリックを記録する。
 *
 * ★ 残すのは「車種・部位・部品・モール・並び順・日時」だけ。
 *   IP・ユーザーIDは保存しない（ボット判定と連打よけに使うだけ）。
 * ★ 同じ人の連打は1分に1件まで（セッション単位）。
 * ★ 記録に失敗しても画面側は何も変わらない（リンクはそのまま外部へ飛ぶ）。
 */
final class PartClickRecorder
{
    /** 同じ「セッション×車種×部品×モール」をこの秒数のあいだ1件だけ数える */
    private const DEDUPE_SECONDS = 60;

    private const CACHE_PREFIX = 'part_click:v1:';

    /**
     * 記録したら true、ボット・連打で見送ったら false。
     *
     * @param  array{bike_model_id:int, zone_key:string, part_key:string, mall:string, position:?int}  $click
     */
    public function record(array $click, ?string $userAgent, ?string $sessionId): bool
    {
        if (BotUserAgent::isBot($userAgent)) {
            return false;
        }

        // セッションが無いリクエスト（Cookieを持たない＝多くはボット）は数えない
        $sessionId = trim((string) $sessionId);
        if ($sessionId === '') {
            return false;
        }

        $key = self::CACHE_PREFIX.sha1(implode('|', [
            $sessionId,
            $click['bike_model_id'],
            $click['part_key'],
            $click['mall'],
        ]));

        // Cache::add は「無ければ入れて true」。既にあれば false＝1分以内の連打
        if (! Cache::add($key, 1, self::DEDUPE_SECONDS)) {
            return false;
        }

        PartClick::create([
            'bike_model_id' => $click['bike_model_id'],
            'zone_key' => $click['zone_key'],
            'part_key' => $click['part_key'],
            'mall' => $click['mall'],
            'position' => $click['position'],
            'created_at' => now(),
        ]);

        return true;
    }
}
