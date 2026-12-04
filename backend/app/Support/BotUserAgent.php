<?php

declare(strict_types=1);

namespace App\Support;

/**
 * ボットのUA判定。
 *
 * ★ UAは判定に使うだけで保存しない（クリック記録に個人を特定する情報を残さないため）。
 * ★ 判定表は BikeService の閲覧数カウントと同じ考え方（bot/crawler/spider…）で、
 *   こちらはプレビュー系（Slack・Discord 等）も足している。
 */
final class BotUserAgent
{
    private const PATTERN = '/bot|crawler|spider|slurp|bingpreview|facebook|twitter|line\/|discord|slack|telegram|embedly|curl|wget|python-requests|httpclient|headless|phantomjs|puppeteer|playwright|insomnia|postman/i';

    public static function isBot(?string $userAgent): bool
    {
        $ua = trim((string) $userAgent);

        // UAが空のリクエストもボット扱い（通常のブラウザは必ず送る）
        if ($ua === '') {
            return true;
        }

        return preg_match(self::PATTERN, $ua) === 1;
    }
}
