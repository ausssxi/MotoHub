<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * eBay Browse API のレート保護。RakutenRateGate / YahooRateGate と同じ方式。
 *
 * eBayの枠は「アプリ単位の日次コール数」で、秒単位の明示的な上限は公開されていない。
 * それでも間隔を空けるのは、
 *   - 短時間に固めて叩くと 429（Too Many Requests）を返されることがある
 *   - 承認直後のアプリは枠が小さい（1日5,000コール程度）ので、暴発で1日分を焼かない
 * ため。状態は共有キャッシュに置くので、プロセスをまたいで効く。
 *
 * ★ 429 を受けたらブレーカーを立てて一定時間止める。キー名は parts:breaker:ebay。
 *   （parts:breaker:yahoo のキー名は変えない決まりなので、別キーにしてある）
 */
final class EbayRateGate
{
    /** eBayへの最小リクエスト間隔（秒）。外部サイトへの作法（2秒）に合わせる。 */
    private const MIN_INTERVAL = 2.0;

    /** 順番待ちの上限（秒）。コレクターはバッチなので待ってよい。 */
    private const MAX_WAIT = 60.0;

    private const GATE_NEXT_KEY = 'parts:ebay:next_call_at';

    private const GATE_MUTEX_KEY = 'parts:ebay:gate_mutex';

    /** 429後に止める。キー名は変えないこと（運用で参照する）。 */
    private const BREAKER_KEY = 'parts:breaker:ebay';

    /** 429後に止める時間（秒）。日次枠を焦がさないよう、楽天（30秒）より長くとる。 */
    private const BREAKER_TTL = 300;

    public function isPaused(): bool
    {
        return (bool) Cache::get(self::BREAKER_KEY, false);
    }

    public function pausedReason(): string
    {
        return '休止中（429を受けたため'.self::BREAKER_TTL.'秒間の休止）';
    }

    /** 次の呼び出し枠を1つ取る。取れたら true、待ちが上限を超えたら false。 */
    public function acquireSlot(?float $maxWaitSeconds = null): bool
    {
        $deadline = microtime(true) + ($maxWaitSeconds ?? self::MAX_WAIT);

        while (true) {
            $waitUntil = null;

            // Cache::add の原子性で「次に叩いてよい時刻」の読み書きを直列化する
            // （Cache::lock は整数秒しか扱えず、ストアによっては使えないため）
            if (Cache::add(self::GATE_MUTEX_KEY, 1, 1)) {
                try {
                    $now = microtime(true);
                    $nextAt = (float) Cache::get(self::GATE_NEXT_KEY, 0.0);

                    if ($nextAt <= $now) {
                        Cache::put(self::GATE_NEXT_KEY, $now + self::MIN_INTERVAL, 300);

                        return true;
                    }

                    $waitUntil = $nextAt;
                } finally {
                    Cache::forget(self::GATE_MUTEX_KEY);
                }
            }

            $waitUntil ??= microtime(true) + 0.02;

            if ($waitUntil >= $deadline) {
                return false;
            }

            $sleepMicros = (int) (($waitUntil - microtime(true)) * 1_000_000);
            if ($sleepMicros > 0) {
                usleep($sleepMicros);
            }
        }
    }

    /** 429 を受けたので止める。 */
    public function pause(string $context, string $detail = ''): void
    {
        Cache::put(self::BREAKER_KEY, true, self::BREAKER_TTL);
        Log::warning($context.' eBayを'.self::BREAKER_TTL.'秒休止します（レート制限）', [
            'detail' => mb_substr($detail, 0, 200),
        ]);
    }

    public function logErrorResponse(string $context, int $status, string $what, string $body): void
    {
        Log::warning($context.' eBay がエラー応答', [
            'status' => $status,
            'request' => $what,
            'body' => mb_substr($body, 0, 200),
        ]);
    }
}
