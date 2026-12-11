<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\Manufacturer;
use App\Models\ModelPart;
use App\Models\PartCompanion;
use App\Models\PartManualInfo;
use App\Models\PartPhoto;
use App\Services\Parts\PartNumberPageService;
use App\Services\Parts\PartPhotoStore;
use App\Support\PartCategory;
use App\Support\PartNumber;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * 品番の写真をまとめてアップロードする画面。
 *
 * ★ 紐付けはファイル名。「59100-35820.jpg」「59100-35820_2.jpg」のように品番で名前を付ける。
 *   読めなかったファイルは保存せず、理由つきで一覧に出す（取り違いを作らない）。
 * ★ 画像は WebP に変換して長辺をそろえる（PartPhotoStore）。元ファイルは保存しない。
 * ★ ここに入れるのは「自分で撮った写真」だけ。モール（楽天・Yahoo!・eBay）の画像は
 *   商品カードの中で参照するだけなので、ここには入れない。
 */
final class PartPhotos extends Page
{
    use WithFileUploads;

    protected static ?string $navigationIcon = 'heroicon-o-camera';

    protected static ?string $navigationGroup = 'パーツ';

    protected static ?string $navigationLabel = '品番の写真';

    protected static ?string $title = '品番の写真（まとめてアップロード）';

    protected static ?int $navigationSort = 4;

    protected static string $view = 'filament.pages.part-photos';

    private const PER_PAGE = 60;

    /** @var array<int, TemporaryUploadedFile> */
    public array $uploads = [];

    /** 品番での絞り込み */
    public string $search = '';

    /** 品番ごとの情報（任意）。品番からメーカーは決められないので手で入れる */
    public string $maker = '';

    public string $partName = '';

    public string $note = '';

    /** 分類（config/parts_systems.php のキー）。空なら品番の前半から判定する */
    public string $category = '';

    /** 「あとから直す」対象の品番（正規化キー）。空なら編集していない */
    public string $editCode = '';

    public string $editMaker = '';

    public string $editPartName = '';

    public string $editNote = '';

    public string $editCategory = '';

    /** 編集中の品番の表示用の形 */
    public string $editDisplayCode = '';

    /** 品番を直接入れて編集する（写真が無い品番にも情報を入れられる） */
    public string $editTarget = '';

    /** 一緒に交換する部品の紐付け（入力欄と、いまの紐付け） */
    public string $companionTarget = '';

    public string $companionNote = '';

    /** @var array<int, array<string, mixed>> */
    public array $companions = [];

    /** 直前のアップロード結果（ファイル名 => 結果） */
    /** @var array<int, array<string, mixed>> */
    public array $results = [];

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    public int $total = 0;

    public function mount(): void
    {
        $this->load();
    }

    public function updatedSearch(): void
    {
        $this->load();
    }

    /** アップロードされたファイルを保存する。 */
    public function save(): void
    {
        if ($this->uploads === []) {
            Notification::make()->title('ファイルが選ばれていません')->warning()->send();

            return;
        }

        $store = app(PartPhotoStore::class);
        $page = app(PartNumberPageService::class);

        $meta = ['maker' => $this->maker, 'part_name' => $this->partName, 'note' => $this->note, 'category' => $this->category];

        $results = [];
        $saved = 0;

        foreach ($this->uploads as $upload) {
            $name = (string) $upload->getClientOriginalName();
            $result = $store->store($upload->getRealPath(), $name, $meta);

            // ★ 写真が1枚でもあれば品番ページは出る（pageUrls＝適合車種があるか では見ない）。
            //   開けるかどうかは page() で確かめる（結果はキャッシュされる）
            $url = $result['ok'] && $page->page((string) $result['code']) !== null
                ? route('parts.number', ['code' => $result['code']])
                : null;

            $results[] = [
                'name' => $name,
                'ok' => $result['ok'],
                'code' => $result['code'],
                'reason' => $result['reason'],
                'page_url' => $url,
            ];

            if ($result['ok']) {
                $saved++;
            }
        }

        $this->uploads = [];
        $this->results = $results;
        $this->load();

        Notification::make()
            ->title($saved.'枚を保存しました'.($saved === count($results) ? '' : '（'.(count($results) - $saved).'枚は保存していません）'))
            ->{$saved > 0 ? 'success' : 'warning'}()
            ->send();
    }

    /**
     * 品番の情報（メーカー・部品名・説明）を直す画面を開く。
     *
     * ★ 品番ごとの情報なので、その品番の写真すべてに同じ値を入れる。
     *   画面側は「値が入っている最初の写真」を読むので、どれに入っていても同じだが、
     *   あとで1枚消しても残るように全部に入れる。
     */
    public function edit(string $code): void
    {
        $key = ModelPart::normalizePartNumber($code);
        if ($key === '') {
            Notification::make()->title('品番として読めません')->warning()->send();

            return;
        }

        $this->editCode = $key;
        $this->editDisplayCode = PartPhoto::where('code_normalized', $key)->value('code')
            ?? PartManualInfo::forCode($key)?->code
            ?? PartNumber::normalize($code);

        $info = PartManualInfo::forCode($key);

        $this->editMaker = (string) ($info?->maker ?? '');
        $this->editPartName = (string) ($info?->part_name ?? '');
        $this->editNote = (string) ($info?->note ?? '');
        $this->editCategory = (string) ($info?->category ?? '');

        $this->loadCompanions();
    }

    /** 品番を直接入れて編集する（写真が無い品番にも情報を入れられる）。 */
    public function editByCode(): void
    {
        $this->edit($this->editTarget);
        $this->editTarget = '';
    }

    public function cancelEdit(): void
    {
        $this->editCode = '';
        $this->editDisplayCode = '';
        $this->editMaker = '';
        $this->editPartName = '';
        $this->editNote = '';
        $this->editCategory = '';
        $this->companionTarget = '';
        $this->companionNote = '';
        $this->companions = [];
    }

    /** 品番の情報を保存する（part_manual_info に1行）。 */
    public function saveInfo(): void
    {
        if ($this->editCode === '') {
            return;
        }

        $code = $this->editDisplayCode !== '' ? $this->editDisplayCode : $this->editCode;

        app(PartPhotoStore::class)->updateInfo($this->editCode, [
            'code' => $code,
            'maker' => $this->editMaker,
            'part_name' => $this->editPartName,
            'note' => $this->editNote,
            'category' => $this->editCategory,
        ]);

        $this->cancelEdit();
        $this->load();

        Notification::make()
            ->title($code.' の情報を直しました')
            ->body('品番ページの見出し・分類は最長30分で入れ替わります（キャッシュ）。')
            ->success()
            ->send();
    }

    /**
     * 一緒に交換する部品を紐付ける（手入力だけ・双方向）。
     *
     * ★ 組は1行で持ち、両方のページに出る（PartCompanion）。
     * ★ 自動推定はしない。ここで入れたものだけが画面に出る。
     */
    public function addCompanion(): void
    {
        if ($this->editCode === '') {
            return;
        }

        $target = trim($this->companionTarget);
        if ($target === '') {
            Notification::make()->title('紐付ける品番を入れてください')->warning()->send();

            return;
        }

        [$pair, $error] = PartCompanion::pair(
            $this->editDisplayCode !== '' ? $this->editDisplayCode : $this->editCode,
            $target,
            $this->companionNote,
        );

        if ($pair === null) {
            Notification::make()->title($error ?? '紐付けられません')->warning()->send();

            return;
        }

        $other = $pair->otherCode($this->editCode);
        $openable = app(PartNumberPageService::class)->pageUrls([$other]) !== [];

        $this->companionTarget = '';
        $this->companionNote = '';
        $this->loadCompanions();

        Notification::make()
            ->title($other.' と紐付けました')
            ->body($openable
                ? '両方の品番ページに出ます（キャッシュのため最長30分）。'
                : '★ '.$other.' の品番ページはまだ中身がありません。開けるようになるまで画面には出ません。')
            ->success()
            ->send();
    }

    /** 紐付けを外す。 */
    public function removeCompanion(int $id): void
    {
        PartCompanion::where('id', $id)->delete();
        $this->loadCompanions();

        Notification::make()->title('紐付けを外しました')->success()->send();
    }

    /** 1枚消す（ファイルも消す）。 */
    public function remove(int $id): void
    {
        $photo = PartPhoto::find($id);
        if ($photo === null) {
            return;
        }

        app(PartPhotoStore::class)->delete($photo);
        $this->load();

        Notification::make()->title('写真を消しました')->success()->send();
    }

    /**
     * メーカーの入力補助（既にDBにあるメーカー名）。
     *
     * @return array<int, string>
     */
    public function getMakerOptionsProperty(): array
    {
        return Manufacturer::query()->orderBy('id')->pluck('name')->filter()->values()->all();
    }

    /**
     * 分類の選択肢（config/parts_systems.php）。
     *
     * @return array<string, string>
     */
    public function getCategoryOptionsProperty(): array
    {
        $out = [];
        foreach ((array) config('parts_systems', []) as $key => $row) {
            $out[(string) $key] = (string) ($row['label'] ?? $key);
        }

        return $out;
    }

    /** 編集中の品番の紐付けを読む（品番ページが開けるかも併せて出す）。 */
    private function loadCompanions(): void
    {
        if ($this->editCode === '') {
            $this->companions = [];

            return;
        }

        $pairs = PartCompanion::query()->forCode($this->editCode)->orderBy('id')->get();
        $codes = $pairs->map(fn (PartCompanion $pair) => $pair->otherCode($this->editCode))->filter()->unique();
        $urls = app(PartNumberPageService::class)->pageUrls($codes->all());

        $this->companions = $pairs->map(function (PartCompanion $pair) use ($urls): array {
            $code = $pair->otherCode($this->editCode);

            return [
                'id' => $pair->id,
                'code' => $code,
                'note' => $pair->note,
                // 品番ページが開けないものは、画面には出ない（データが増えたら出る）
                'page_url' => $urls[$code] ?? null,
            ];
        })->all();
    }

    private function load(): void
    {
        $search = trim($this->search);

        $query = PartPhoto::query()
            ->when($search !== '', fn ($q) => $q->where('code', 'like', '%'.$search.'%')
                ->orWhere('code_normalized', 'like', '%'.preg_replace('/[^0-9A-Za-z]/', '', $search).'%'))
            ->orderByDesc('id');

        $this->total = PartPhoto::count();

        $photos = $query->limit(self::PER_PAGE)->get();

        // 品番ごとの手入力（メーカー・部品名・分類）をまとめて引く
        $infos = PartManualInfo::query()
            ->whereIn('code_normalized', $photos->pluck('code_normalized')->unique()->all())
            ->get()
            ->keyBy('code_normalized');

        $this->rows = $photos
            ->map(function (PartPhoto $photo) use ($infos): array {
                $info = $infos->get((string) $photo->code_normalized);

                return [
                    'id' => $photo->id,
                    'code' => $photo->code,
                    'code_normalized' => $photo->code_normalized,
                    'thumb' => $photo->thumbUrl(),
                    'url' => $photo->url(),
                    'size' => $photo->width !== null ? $photo->width.'×'.$photo->height : '-',
                    'kb' => $photo->bytes !== null ? number_format((int) round($photo->bytes / 1024)).' KB' : '-',
                    'sort' => $photo->sort,
                    'maker' => $info?->maker,
                    'part_name' => $info?->part_name,
                    'category_label' => $info?->category !== null ? PartCategory::label((string) $info->category) : null,
                    'original_name' => $photo->original_name,
                    'uploaded_at' => $photo->created_at?->format('Y/m/d H:i'),
                ];
            })
            ->all();
    }
}
