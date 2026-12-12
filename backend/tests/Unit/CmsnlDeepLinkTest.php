<?php

declare(strict_types=1);

use App\Support\MallSearchLink;

uses(Tests\TestCase::class);

/*
 * CMSNL（海外の純正パーツ店）への CJ経由ディープリンクの組み立て。
 *
 * 見張ること:
 *   1. 設定（.env）が揃っていないあいだは null（＝画面に出さない・偽リンクを置かない）
 *   2. URLの形は自分で作らない。.env のひな形の {pid}/{advertiser}/{url} を置換するだけ
 *   3. 遷移先（CMSNLの品番検索URL）は rawurlencode してからひな形に差し込む
 */

function setCjConfig(array $overrides = []): void
{
    config()->set('services.cj', array_merge([
        'pid' => '1234567',
        'cmsnl_advertiser_id' => '1769310',
        'cmsnl_deeplink' => 'https://www.anrdoezrs.net/links/{pid}/type/dlg/{url}',
        'cmsnl_search_url' => 'https://www.cmsnl.com/search/?q={code}',
    ], $overrides));
}

it('設定が揃っていなければ null（出さない）', function () {
    config()->set('services.cj', [
        'pid' => '',
        'cmsnl_advertiser_id' => '',
        'cmsnl_deeplink' => '',
        'cmsnl_search_url' => '',
    ]);

    expect(MallSearchLink::cmsnl('16211-KAZ-000'))->toBeNull();
    expect(MallSearchLink::overseasForPartNumber('16211-KAZ-000'))->toBe([]);
});

it('PIDだけ・ひな形だけでも、どれか欠けていれば null', function () {
    setCjConfig(['cmsnl_search_url' => '']);
    expect(MallSearchLink::cmsnl('16211-KAZ-000'))->toBeNull();

    setCjConfig(['cmsnl_deeplink' => '']);
    expect(MallSearchLink::cmsnl('16211-KAZ-000'))->toBeNull();

    setCjConfig(['pid' => '  ']);
    expect(MallSearchLink::cmsnl('16211-KAZ-000'))->toBeNull();
});

it('揃っていれば CJのひな形に差し込んだディープリンクを返す', function () {
    setCjConfig();

    $url = MallSearchLink::cmsnl('16211-KAZ-000');

    // 遷移先は rawurlencode 済み（二重エンコードされる）
    $destination = rawurlencode('https://www.cmsnl.com/search/?q='.rawurlencode('16211-KAZ-000'));

    expect($url)->toBe('https://www.anrdoezrs.net/links/1234567/type/dlg/'.$destination);
});

it('ひな形の {advertiser} も置換される', function () {
    setCjConfig([
        'cmsnl_deeplink' => 'https://www.example.net/{pid}/{advertiser}?url={url}',
    ]);

    $url = MallSearchLink::cmsnl('ABC-123');

    expect($url)
        ->toContain('/1234567/1769310?url=')
        ->toContain(rawurlencode('https://www.cmsnl.com/search/?q='.rawurlencode('ABC-123')));
});

it('overseasForPartNumber は CMSNL の1件を返す', function () {
    setCjConfig();

    $links = MallSearchLink::overseasForPartNumber('16211-KAZ-000');

    expect($links)->toHaveCount(1);
    expect($links[0]['key'])->toBe('cmsnl');
    expect($links[0]['url'])->toBe(MallSearchLink::cmsnl('16211-KAZ-000'));
});
