<?php

declare(strict_types=1);

namespace App\Services\Parts;

use App\Models\ModelPart;
use App\Models\PartManualInfo;
use App\Models\PartPhoto;
use App\Support\PartNumber;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * 品番の写真を受け取り、WebPに変換して保存する。
 *
 * ■ 紐付け
 *   ファイル名が品番なら、その品番の写真として保存する。
 *     59100-35820.jpg    → 59100-35820
 *     59100-35820_2.jpg  → 59100-35820（_2 / -2 / (2) の連番は落とす）
 *     5910035820.jpg     → 5910035820（記号なしでも照合キーは同じ）
 *   ★ 品番として読めないファイル名は保存しない（取り違いを作らない）。
 *     どのファイルがなぜ入らなかったかは、呼び出し側（Filamentの画面）に返す。
 *   ★ 車種には紐付けない。同じ品番が複数の車種に付くので、表示の単位は品番ページ。
 *
 * ■ 変換
 *   長辺 1200px の WebP（本体）と 600px の WebP（一覧用）にそろえる。
 *   元のファイルは保存しない（容量と、取り違いの元を残さないため）。
 *   拡大はしない（小さい写真はそのまま）。
 *
 * ■ 置き場所
 *   config('filesystems.part_photo_disk')（既定 public）に
 *   parts/{先頭2桁}/{正規化キー}/{連番}.webp で置く。
 *   公開URLは part_photo_url()（public / r2_images の切替口）を通す。
 */
final class PartPhotoStore
{
    /** 本体の長辺 */
    private const MAX_SIDE = 1200;

    /** 一覧用の長辺 */
    private const THUMB_SIDE = 600;

    /** WebPの品質 */
    private const QUALITY = 82;

    public function __construct(
        private readonly EbayPartClassifier $classifier,
        private readonly PartNumberPageService $pageService,
    ) {}

    /**
     * ファイル名から品番を読む。読めなければ null。
     *
     * ■ 品番として通すのは次のどちらか
     *   1. 純正品番の形（EbayPartClassifier::looksLikeOemNumber＝config('ebay.oem_number_formats')）
     *   2. MotoHubが既に知っている品番（PartNumberPageService::pageUrls が返す＝適合車種がある）
     *
     * ★ 2つめが要るのは、プラグ（BPR6ES）やバッテリー（YT7B-BS）、記号なしの品番（5910035820）が
     *   純正品番の形に当たらないため。
     * ★ 形だけで通すと「IMG_0001.jpg」「DSC1234.jpg」のようなカメラのファイル名まで
     *   品番になってしまう（isSinglePartNumber はこれらを通す）。判定を2段にしてそれを防ぐ。
     * ★ 新しい判定の正規表現はここに持たない。既存の2つの判断に乗せる。
     */
    public function codeFromFilename(string $filename): ?string
    {
        // 拡張子とディレクトリを落とす
        $base = pathinfo($filename, PATHINFO_FILENAME);

        // 連番のサフィックス（_2 / -2 / (2) のような末尾）を落とす
        $base = (string) preg_replace('/[\s_(-]+\d{1,2}\)?$/u', '', trim($base));

        $code = PartNumber::normalize($base);
        $key = ModelPart::normalizePartNumber($base);

        if ($code === '' || $key === '') {
            return null;
        }

        if ($this->classifier->looksLikeOemNumber($code)) {
            return $code;
        }

        // MotoHubが知っている品番なら通す（プラグ・バッテリーの型番や記号なしの表記）
        return $this->pageService->pageUrls([$code]) !== [] ? $code : null;
    }

    /**
     * 1枚保存する。
     *
     * @param  string  $sourcePath  アップロードされたファイルの実パス
     * @param  string  $originalName  元のファイル名（ここから品番を読む）
     * @param  array{maker?: ?string, part_name?: ?string, note?: ?string}  $meta  手で入れる品番の情報
     * @return array{ok: bool, code: ?string, photo: ?PartPhoto, reason: ?string}
     */
    public function store(string $sourcePath, string $originalName, array $meta = []): array
    {
        $code = $this->codeFromFilename($originalName);
        if ($code === null) {
            return ['ok' => false, 'code' => null, 'photo' => null,
                'reason' => 'ファイル名が品番として読めません（純正品番の形でなく、MotoHubのデータにもありません）'];
        }

        $key = ModelPart::normalizePartNumber($code);

        try {
            $manager = new ImageManager(new Driver);

            $main = $manager->read($sourcePath)->scaleDown(self::MAX_SIDE, self::MAX_SIDE);
            $thumb = $manager->read($sourcePath)->scaleDown(self::THUMB_SIDE, self::THUMB_SIDE);

            $mainBody = (string) $main->toWebp(self::QUALITY);
            $thumbBody = (string) $thumb->toWebp(self::QUALITY);
        } catch (Throwable $e) {
            return ['ok' => false, 'code' => $code, 'photo' => null, 'reason' => '画像として読めません（'.class_basename($e).'）'];
        }

        $disk = Storage::disk((string) config('filesystems.part_photo_disk', 'public'));
        $dir = 'parts/'.substr($key, 0, 2).'/'.$key;

        // ★ ファイル名に sort を使わない。消して入れ直すと番号が空くので、
        //   ファイル名は重複しない札（uniqid）にして、並びは sort で持つ
        $token = bin2hex(random_bytes(4));
        $path = $dir.'/'.$token.'.webp';
        $thumbPath = $dir.'/'.$token.'-thumb.webp';

        $disk->put($path, $mainBody);
        $disk->put($thumbPath, $thumbBody);

        // 品番ごとの情報（メーカー・部品名・説明）は part_manual_info に入れる。
        // ★ 空で上書きしない（アップロードのたびに消えないように）
        $this->fillInfo($code, $key, $meta);

        $photo = PartPhoto::create([
            'code' => $code,
            'code_normalized' => $key,
            'path' => $path,
            'thumb_path' => $thumbPath,
            'width' => $main->width(),
            'height' => $main->height(),
            'bytes' => strlen($mainBody),
            // いまある枚数の次（＝末尾）に置く。並びは下の renumber で 1 から詰め直す
            'sort' => PartPhoto::where('code_normalized', $key)->count() + 1,
            'original_name' => mb_substr($originalName, 0, 255),
        ]);

        $this->renumber($key);

        return ['ok' => true, 'code' => $code, 'photo' => $photo->refresh(), 'reason' => null];
    }

    /**
     * 品番の情報（メーカー・部品名・説明・カテゴリ）をあとから直す。
     *
     * ★ 置き場所は part_manual_info（品番ごとに1行）。写真が無い品番にも作れる。
     * ★ ここは渡した値で**そのまま上書き**する（空文字＝消す）。
     *   アップロードのときは fillInfo（空で消さない）を使う。
     *
     * @param  array{code?: ?string, maker?: ?string, part_name?: ?string, note?: ?string, category?: ?string}  $meta
     */
    public function updateInfo(string $normalizedCode, array $meta): PartManualInfo
    {
        $info = PartManualInfo::forCode($normalizedCode) ?? new PartManualInfo([
            'code' => $this->trimmed($meta['code'] ?? null, 64) ?? $normalizedCode,
            'code_normalized' => $normalizedCode,
        ]);

        $info->fill([
            'maker' => $this->trimmed($meta['maker'] ?? null, 40),
            'part_name' => $this->trimmed($meta['part_name'] ?? null, 80),
            'note' => $this->trimmed($meta['note'] ?? null, 255),
            'category' => $this->trimmed($meta['category'] ?? null, 24),
        ]);

        $info->save();

        return $info;
    }

    /**
     * 品番の情報を、入っている値だけ足す（空では消さない）。
     *
     * 写真のアップロードのときに使う。メーカーだけ入れて何度も上げても、
     * 前に入れた部品名・説明が消えないようにするため。
     *
     * @param  array{maker?: ?string, part_name?: ?string, note?: ?string, category?: ?string}  $meta
     */
    public function fillInfo(string $code, string $normalizedCode, array $meta): ?PartManualInfo
    {
        $values = array_filter([
            'maker' => $this->trimmed($meta['maker'] ?? null, 40),
            'part_name' => $this->trimmed($meta['part_name'] ?? null, 80),
            'note' => $this->trimmed($meta['note'] ?? null, 255),
            'category' => $this->trimmed($meta['category'] ?? null, 24),
        ], fn ($value) => $value !== null);

        if ($values === []) {
            return PartManualInfo::forCode($normalizedCode);
        }

        $info = PartManualInfo::forCode($normalizedCode) ?? new PartManualInfo([
            'code' => $code,
            'code_normalized' => $normalizedCode,
        ]);

        $info->fill($values)->save();

        return $info;
    }

    /** 1枚消す（ファイルも消す）。残りの並びは詰め直す。 */
    public function delete(PartPhoto $photo): void
    {
        $disk = Storage::disk((string) config('filesystems.part_photo_disk', 'public'));
        $key = (string) $photo->code_normalized;

        foreach ([$photo->path, $photo->thumb_path] as $path) {
            if (is_string($path) && $path !== '' && $disk->exists($path)) {
                $disk->delete($path);
            }
        }

        $photo->delete();
        $this->renumber($key);
    }

    /**
     * その品番の写真の並びを 1 から詰め直す。
     *
     * ★ 「1枚目」が無くならないようにするため。max(sort)+1 で付けていたときは、
     *   途中を消すと番号が空き、画面の「N枚目」が実態と合わなくなっていた
     *   （2026-12-11 本番で「2枚目・3枚目」と出た）。
     */
    private function renumber(string $normalizedCode): void
    {
        $photos = PartPhoto::query()
            ->where('code_normalized', $normalizedCode)
            ->orderBy('sort')
            ->orderBy('id')
            ->get();

        foreach ($photos->values() as $index => $photo) {
            $sort = $index + 1;
            if ((int) $photo->sort !== $sort) {
                $photo->update(['sort' => $sort]);
            }
        }
    }

    private function trimmed(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
