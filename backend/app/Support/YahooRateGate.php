<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Yahoo!ショッピング商品検索APIのレート保護（ブレーカーのみ）を1か所に集約する共有ゲート。
 *
 * 楽天は {@see RakutenRateGate} に切り出され全経路で共有されているが、Yahoo は同じ役割の
 * コードが ProductSearchService の中に閉じており、PartsController::compare() から使えず
 * 迂回になっていた（本番で ProductSearchService が Yahoo を休止させたのと同じ秒に
 * compare() が Yahoo を叩いて429を受けた）。ここへ移して両経路で同じブレーカーを共有する。
 *
 * ★2026-11-30 追記：間隔制御（acquireSlot）を追加した。
 *   Yahoo!ショッピング 商品検索(v3) の公式上限は「アプリケーションIDごとに1分間で30リクエスト」
 *   （2022-06-21 変更。超過は429）＝実質2秒に1回。ブレーカーだけでは「429を受けてから止める」
 *   後追いにしかならず、パーツ収集のようにまとめて叩く用途では先に制限へぶつかる。
 *   Web経路の待ち上限は 0.5 秒（楽天と同じ考え方＝ページを詰まらせるより商品枠が消えるほうがまし）、
 *   CLI は 60 秒。待てない場合は枠を取らず false を返し、呼び出し側は Yahoo を叩かない。
 *
 * 状態は共有キャッシュ（本番は file ストア）に持つので、php-fpm ワーカー間でも
 * Artisan コマンドとの間でも同じ休止状態・同じ順番待ちを共有する。インスタンスはステートレス。
 *
 * 提供するプリミティブ（RakutenRateGate と同形）:
 *   - acquireSlot()      … 2秒間隔の枠を取る（取れなければ false）
 *   - isPaused()         … 429後の休止中か（ブレーカー）
 *   - pausedReason()     … 休止中である旨のメッセージ
 *   - waitExceededReason() … 順番待ちが上限を超えて中止した旨のメッセージ
 *   - pause()            … 429を受けたので休止させる（ブレーカーを立てる）
 *   - logErrorResponse() … エラー応答を統一書式でログに残す
 */
final class YahooRateGate
{
    /**
     * 429 を受けたあと Yahoo への呼び出しを止めるブレーカーの共有キー。
     * ★ProductSearchService が使っていたキー名（'parts:breaker:yahoo'）をそのまま引き継ぐ。
     *   変えると本番で作動中のブレーカー状態が失われるため不可侵。
     */
    private const BREAKER_KEY = 'parts:breaker:yahoo';

    /**
     * 429 を受けたあと Yahoo を止める時間（秒）。楽天側（RakutenRateGate::BREAKER_TTL）と揃える。
     */
    private const BREAKER_TTL = 30;

    /**
     * Yahoo への最小リクエスト間隔（秒）。
     * 公式上限はアプリIDごとに1分30リクエスト＝2.0秒に1回。境界で弾かれないよう少し余裕を持たせる。
     */
    private const MIN_INTERVAL = 2.1;

    /**
     * 順番待ちの上限（秒）。楽天（RakutenRateGate）と同じ考え方で経路によって分ける。
     *   Web  … 0.5秒。render の中で同期的に呼ばれるため、待ち行列がページの応答時間になる。
     *           枠が取れなければ Yahoo の商品枠が消えるだけで、ページは詰まらせない。
     *   CLI  … 60秒。バッチは応答時間の制約が無いので、待ってでも枠を取りに行く。
     * config('services.yahoo_shopping.gate_max_wait_web' / '..._cli') で上書き可能。
     */
    private const MAX_WAIT_WEB = 0.5;

    private const MAX_WAIT_CLI = 60.0;

    /** 「次に Yahoo を叩いてよい時刻」（UNIX秒・float）を置く共有キー。 */
    private const GATE_NEXT_KEY = 'parts:yahoo:next_call_at';

    /** 上のキーを read-modify-write するあいだだけ持つ短命ミューテックス。 */
    private const GATE_MUTEX_KEY = 'parts:yahoo:gate_mutex';

    /** この経路で許容する順番待ちの上限（秒）。Web/CLI で切り替わる。 */
    public function maxWaitSeconds(): float
    {
        return app()->runningInConsole()
            ? (float) config('services.yahoo_shopping.gate_max_wait_cli', self::MAX_WAIT_CLI)
            : (float) config('services.yahoo_shopping.gate_max_wait_web', self::MAX_WAIT_WEB);
    }

    /**
     * Yahoo を叩く「枠」を1つ取る。取れたら true、待ち時間の上限を超えたら false。
     *
     * 方式は {@see RakutenRateGate::acquireSlot} と同じ：共有キャッシュに「次に叩いてよい時刻」を持ち、
     * Cache::add() の原子性（file ストアでは flock）で read-modify-write を直列化する。
     * Cache::lock() を使わないのは、TTL が整数秒しか取れず 2.1 秒を表現できないため。
     *
     * $maxWaitSeconds を渡したときだけ、Web/CLI の既定（0.5秒／60秒）ではなくその値で待つ
     * （画面の裏で動く取得用。既定の0.5秒では2.1秒間隔の枠を一度も取れない）。
     */
    public function acquireSlot(?float $maxWaitSeconds = null): bool
    {
        $deadline = microtime(true) + ($maxWaitSeconds ?? $this->maxWaitSeconds());

        while (true) {
            $waitUntil = null;

            if (Cache::add(self::GATE_MUTEX_KEY, 1, 1)) {
                try {
                    $now = microtime(true);
                    $nextAt = (float) Cache::get(self::GATE_NEXT_KEY, 0.0);

                    if ($nextAt <= $now) {
                        Cache::put(self::GATE_NEXT_KEY, $now + self::MIN_INTERVAL, 60);

                        return true;
                    }

                    $waitUntil = $nextAt;
                } finally {
                    Cache::forget(self::GATE_MUTEX_KEY);
                }
            }

            // ミューテックスを取れなかった＝他ワーカーが更新中。少しだけ空けて取り直す。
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

    /** 順番待ちが上限を超えて中止した旨のメッセージ（呼び出し側の lastErrors / ログ用）。 */
    public function waitExceededReason(): string
    {
        return '間隔制御の順番待ちが'.$this->maxWaitSeconds().'秒を超えたため中止';
    }

    /** 429後の休止中なら true。 */
    public function isPaused(): bool
    {
        return (bool) Cache::get(self::BREAKER_KEY, false);
    }

    /** 休止中である旨のメッセージ（呼び出し側の lastErrors / ログ用）。 */
    public function pausedReason(): string
    {
        return '休止中（429を受けたため'.self::BREAKER_TTL.'秒間の休止）';
    }

    /**
     * 429 を受けたので Yahoo を BREAKER_TTL 秒だけ休止させる。
     * 立てるときだけログに残す（休止中のスキップまでログすると、抑えたはずの行数が戻ってしまう）。
     * $context は呼び出し元の識別子（'ProductSearchService' / 'PartsController' 等）。
     *
     * ★ログ文言は ProductSearchService::tripBreaker() が出していた
     *   「{context} yahoo を30秒休止します（レート制限）」を一字一句そのまま維持する。
     */
    public function pause(string $keyword, string $context): void
    {
        Cache::put(self::BREAKER_KEY, true, self::BREAKER_TTL);
        Log::warning($context.' yahoo を'.self::BREAKER_TTL.'秒休止します（レート制限）', [
            'keyword' => $keyword,
        ]);
    }

    /**
     * Yahoo のエラー応答を統一書式でログに残す（RakutenRateGate::logErrorResponse と同形）。
     * status・keyword・本文先頭200文字を必ず同じ形で残す（障害時の切り分けに必須）。
     */
    public function logErrorResponse(string $context, int $status, string $keyword, string $body): void
    {
        Log::warning($context.' yahoo がエラー応答', [
            'status' => $status,
            'keyword' => $keyword,
            'body' => mb_substr($body, 0, 200),
        ]);
    }
}
