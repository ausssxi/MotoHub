<?php

declare(strict_types=1);

use App\Support\PartNumber;

/*
 * 価格比較ページへのリンクで使う「品番かどうか」の判定。
 *
 * 見張ること:
 *   1. 自前データ（model_parts.part_number / ebay_parts.mpn / model_fitments.recommended_part_no）の値は
 *      ハイフンの無いプラグ型番（CR6HSA）も品番として扱う
 *   2. オイルの銘柄名・「要確認(...)」・粘度は品番として扱わない（keyword で送る）
 *   3. 人が検索窓に入れた文字列の判定（looksLike）は、きつめのまま変えない
 */

it('自前データの品番は partnum で送る', function () {
    foreach (['16211-KAZ-000', 'CR6HSA', 'YTX7L-BS', 'GT4B-5', 'CPR6EA-9S', '5YR-H5540-00'] as $code) {
        expect(PartNumber::isCodeLike($code))->toBeTrue();
        expect(PartNumber::compareParams($code))->toHaveKey('partnum');
    }

    expect(PartNumber::compareParams('ytx7l-bs', ['ref' => 'fitment']))
        ->toBe(['partnum' => 'YTX7L-BS', 'ref' => 'fitment']);
});

it('銘柄名・注記・粘度は keyword のまま送る', function () {
    $notCodes = [
        'ヤマルーブ プレミアムシンセティック',
        '要確認(カワサキ純正 MA適合油)',
        'ECSTAR R9000 (10W-40 MA2)',
        'HONDA純正 ウルトラG1 (10W-30)',
        'バイク エンジンオイル ヤマルーブ',
        '10W-40',
        'ECSTAR',
    ];

    foreach ($notCodes as $value) {
        expect(PartNumber::isCodeLike($value))->toBeFalse();
        expect(PartNumber::compareParams($value))->toHaveKey('keyword');
    }

    expect(PartNumber::compareParams('ヤマルーブ プレミアム', ['ref' => 'fitment']))
        ->toBe(['keyword' => 'ヤマルーブ プレミアム', 'ref' => 'fitment']);
});

it('検索窓の判定（looksLike）はきついまま', function () {
    // 自前データなら品番として扱うが、人が入れた文字列としては品番と見なさない
    expect(PartNumber::isCodeLike('CR6HSA'))->toBeTrue()
        ->and(PartNumber::looksLike('CR6HSA'))->toBeFalse();

    // 車種名は両方とも品番ではない
    expect(PartNumber::isCodeLike('YZF-R25'))->toBeTrue()   // 形だけ見れば品番に見える
        ->and(PartNumber::looksLike('YZF-R25'))->toBeFalse(); // 検索窓からは車種名として扱う
});
